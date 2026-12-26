package filament

import (
	"encoding/json"
	"errors"
	"reflect"
	"slices"
	"strings"
	"uuid"

	"github.com/filamentphp/filament-laravel-go/internal/history"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/db"
)

// RecordHistory reads the changes a viewer can see through a registered resource.
type RecordHistory[T any] struct {
	resource  *Resource[T]
	authorize func(*Context, *T) error
}

// NewRecordHistory binds the source to the resource, not to a browser-provided record ID.
func NewRecordHistory[T any](resource *Resource[T]) *RecordHistory[T] {
	if resource == nil {
		panic("filament: record history requires a resource")
	}

	return &RecordHistory[T]{resource: resource}
}

// Key identifies the history source within the timeline.
func (*RecordHistory[T]) Key() string { return "history" }

// Type selects the history entry renderer.
func (*RecordHistory[T]) Type() string { return "history" }

// Methods returns no methods because history is read-only.
func (*RecordHistory[T]) Methods() map[string]Method { return nil }

// AuthorizeUsing sets an additional check on the freshly loaded record.
func (h *RecordHistory[T]) AuthorizeUsing(authorize func(*Context, *T) error) *RecordHistory[T] {
	h.authorize = authorize

	return h
}

// Authorize returns the additional history decision, preserving denials and failures.
func (h *RecordHistory[T]) Authorize(ctx *Context, record *T) error {
	if h.authorize == nil {
		return nil
	}

	return h.authorize(ctx, record)
}

// Page resolves access again for initial, paginated and focused reads.
func (h *RecordHistory[T]) Page(ctx *Context, cursor, focus *string) (*TimelinePage, error) {
	memo := memoOf(ctx)
	for memo != nil && memo.owner != nil {
		memo = memoOf(memo.owner)
	}
	if memo == nil || memo.panel == nil || memo.panel.resources[h.resource.slug] != h.resource || ctx.SubjectType() != reflect.TypeFor[T]() {
		return nil, nil
	}
	subject, err := ctx.Subject[T]()
	if err != nil || subject == nil {
		return nil, err
	}
	key, err := reflect.ValueOf(subject).Elem().FieldByIndexErr(h.resource.key.Index)
	if err != nil || key.IsZero() {
		return nil, nil
	}

	reader := ctx.Clone()
	reader.Context = db.Writer(ctx)
	record, err := h.resource.findViewableRecord(reader, key.Interface())
	if err != nil || record == nil {
		return nil, err
	}
	if !reflect.DeepEqual(key.Interface(), h.resource.key.Value(reflect.ValueOf(record).Elem()).Interface()) {
		return nil, nil
	}
	reader = recordContext(reader, record)
	if allowed, err := resourceAllowed(h.Authorize(reader, record)); err != nil || !allowed {
		return nil, err
	}
	tracking := laravel.ServicesOf[history.Registry](reader)[reflect.TypeFor[T]()]
	if tracking == nil {
		return nil, nil
	}
	// Each field's view decision gets this record, so read the fields without
	// the decision for no record, which lists use.
	attributes, err := h.resource.readableAttributes(reader, nil)
	if err != nil {
		return nil, err
	}
	fields, err := h.resource.modelFields(reader, slices.DeleteFunc(attributes, func(attribute *Attribute) bool {
		return strings.Contains(attribute.name, ".")
	}))
	if err != nil {
		return nil, err
	}
	var readable []string
	for _, name := range tracking.GetFields() {
		field, ok := fields[name]
		if !ok {
			continue
		}
		allowed, err := resourceAllowed(field.attribute.ViewAuthorization(reader, record))
		if err != nil {
			return nil, err
		}
		if allowed {
			readable = append(readable, name)
		}
	}
	redacted := tracking.GetFieldsWithoutValues()
	identity, err := history.Identity(reader, record)
	if err != nil {
		return nil, err
	}
	scope, err := subjects.Digest(reader, "history", identity, tenantSignature(reader), auth.ID(reader), fingerprint(readable), fingerprint(redacted))
	if err != nil {
		return nil, err
	}
	page := &TimelinePage{Props: map[string]any{"scope": scope}}
	if len(readable) == 0 {
		return page, nil
	}

	return loadHistory(reader, page, identity, cursor, focus, readable, redacted)
}

func loadHistory(ctx *Context, page *TimelinePage, identity string, cursor, focus *string, readable, redacted []string) (*TimelinePage, error) {
	// tenantquery:allow db.Table: The resource just authorized the current tenant's record on this connection.
	query := db.Table("filament_history").WhereEq("subject", identity)
	if focus != nil {
		if id, err := uuid.Parse(*focus); err != nil || id.String() != *focus {
			return page, nil
		}
		query = query.WhereEq("id", *focus)
	}
	var afterID, afterTime string
	if focus == nil && cursor != nil {
		if id, err := uuid.Parse(*cursor); err != nil || id.String() != *cursor {
			return page, nil
		}
		afterID = *cursor
		stamp, err := query.WhereEq("id", afterID).Value[string](ctx, "occurred_at")
		if _, missing := errors.AsType[*db.NotFoundError](err); missing {
			return page, nil
		}
		if err != nil {
			return nil, err
		}
		afterTime = stamp
	}

	query = query.Select("id", "occurred_at", "payload").OrderByDesc("occurred_at").OrderBy("id").Limit(100)
	for {
		batch := query
		if afterID != "" {
			batch = query.WhereGroup(func(group *db.Query) *db.Query {
				return group.WhereLt("occurred_at", afterTime).OrWhereGroup(func(tied *db.Query) *db.Query {
					return tied.WhereEq("occurred_at", afterTime).WhereGt("id", afterID)
				})
			})
		}
		rows, err := batch.Get[struct {
			ID         string
			OccurredAt string
			Payload    string
		}](ctx)
		if err != nil {
			return nil, err
		}
		for _, row := range rows {
			var data map[string]any
			decoder := json.NewDecoder(strings.NewReader(row.Payload))
			decoder.UseNumber()
			if err := decoder.Decode(&data); err != nil {
				return nil, err
			}
			var visible []map[string]any
			for _, raw := range data["fields"].([]any) {
				field := raw.(map[string]any)
				name := field["name"].(string)
				if !slices.Contains(readable, name) {
					continue
				}
				if slices.Contains(redacted, name) {
					field = map[string]any{"name": name}
				}
				visible = append(visible, field)
			}
			if len(visible) == 0 {
				continue
			}
			if len(page.Entries) == 50 {
				page.NextCursor = &page.Entries[49].ID

				return page, nil
			}
			data["fields"] = visible
			page.Entries = append(page.Entries, TimelineEntry{ID: row.ID, OccurredAt: row.OccurredAt, Data: data})
		}
		if len(rows) < 100 {
			return page, nil
		}
		last := rows[len(rows)-1]
		afterID, afterTime = last.ID, last.OccurredAt
	}
}
