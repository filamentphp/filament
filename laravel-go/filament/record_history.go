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
	resource       *Resource[T]
	authorize      func(*Context, *T) error
	recoveryAction string
	realtime       Prop[bool]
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

// RecoveryAction enables confirmed reversals through a registered record handler.
func (h *RecordHistory[T]) RecoveryAction(name string) *RecordHistory[T] {
	h.recoveryAction = name

	return h
}

// WithoutRecoveryAction restores read-only history.
func (h *RecordHistory[T]) WithoutRecoveryAction() *RecordHistory[T] {
	h.recoveryAction = ""

	return h
}

// Realtime refreshes open timelines after a committed change to the record's
// history. A callback's ctx holds the freshly loaded record as its subject.
// Install realtime.Realtime and observe the model.
func (h *RecordHistory[T]) Realtime[V bool | func(ctx *Context) (bool, error)](condition V) *RecordHistory[T] {
	h.realtime = NewProp[bool](condition)

	return h
}

// Methods exposes joining only on live sources, and review and confirmation
// only on sources that enable recovery.
func (h *RecordHistory[T]) Methods() map[string]Method {
	methods := map[string]Method{}
	if enabled, fixed := h.realtime.Value(); enabled || !fixed {
		methods["authorizeRealtime"] = NewMethod(h.authorizeRealtime)
	}
	if h.recoveryAction != "" {
		methods["previewRecovery"] = NewMethod(h.previewRecovery)
		methods["recover"] = NewWriteMethod(h.recover)
		methods["decide"] = NewWriteMethod(h.decideRecovery)
	}

	return methods
}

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
	target, err := h.target(ctx, false)
	if err != nil || target == nil {
		return nil, err
	}
	page, err := h.read(target, cursor, focus)
	if err != nil {
		return nil, err
	}
	subscription, err := h.subscription(ctx, target)
	if err != nil {
		return nil, err
	}
	if subscription != nil {
		page.Props["realtime"] = subscription
	}

	return page, nil
}

type realtimeArguments struct {
	Scope    string `json:"scope,omitempty"`
	SocketID string `json:"socketId,omitempty"`
}

func (h *RecordHistory[T]) authorizeRealtime(ctx *Context, arguments realtimeArguments) (any, error) {
	target, err := h.target(ctx, false)
	if err != nil {
		return nil, err
	}
	var subscription *realtimeSubscription
	if target != nil {
		subscription, err = h.subscription(ctx, target)
		if err != nil {
			return nil, err
		}
	}
	request := &methodRequest{Arguments: map[string]any{"scope": arguments.Scope, "socketId": arguments.SocketID}}
	if !subscription.matches(request) {
		return nil, auth.DenyAsNotFound()
	}

	return subscription.authorize(ctx, request)
}

// subscription binds the record's own channel to this source's history scope.
func (h *RecordHistory[T]) subscription(ctx *Context, target *historyTarget) (*realtimeSubscription, error) {
	enabled, err := h.realtime.Resolve(target.reader)
	if err != nil || !enabled {
		return nil, err
	}
	registry := laravel.ServicesOf[*subjects.Registry[Context]](ctx)
	channel, err := registry.Channel(ctx, target.record)
	if err != nil {
		return nil, err
	}

	return bindSubscription(ctx, registry, channel, "history", h.resource.slug, target.scope)
}

func (h *RecordHistory[T]) read(target *historyTarget, cursor, focus *string) (*TimelinePage, error) {
	r := target.recovery
	if r == nil || r.approval == nil {
		return target.entries(cursor, focus, true)
	}

	// Either stream can run out before the other. An empty half means it is exhausted.
	var historyCursor, approvalCursor *string
	if cursor != nil && focus == nil {
		entries, requests, _ := strings.Cut(*cursor, "~")
		historyCursor, approvalCursor = &entries, &requests
	}
	page := &TimelinePage{Props: map[string]any{"scope": target.scope}}
	if historyCursor == nil || *historyCursor != "" {
		var err error
		page, err = target.entries(historyCursor, focus, true)
		if err != nil {
			return nil, err
		}
	}
	var next string
	if approvalCursor == nil || *approvalCursor != "" {
		approvals := &Approvals[T]{resource: h.resource, recovery: r}
		requests, err := approvals.page(target.ctx, r.record.record.(*T), r.record.key, target.identity, approvalCursor, focus)
		if err != nil {
			return nil, err
		}
		page.Entries = append(requests.Entries, page.Entries...)
		slices.SortStableFunc(page.Entries, func(left, right TimelineEntry) int {
			return strings.Compare(right.OccurredAt, left.OccurredAt)
		})
		if requests.NextCursor != nil {
			next = *requests.NextCursor
		}
	}
	if page.NextCursor != nil {
		page.NextCursor = new(*page.NextCursor + "~" + next)
	} else if next != "" {
		page.NextCursor = new("~" + next)
	}

	return page, nil
}

type historyTarget struct {
	ctx, reader        *Context
	record             any
	identity, scope    string
	readable, redacted []string
	recovery           *recovery
}

func (a *Attribute) allowsHistory(ctx *Context, update bool) (bool, error) {
	// Inferred table columns retain the case separately from their own policies.
	if denial, err := attributeDenial(ctx, a.attributeCase, update, ctx.subject); err != nil || denial != nil {
		return false, err
	}
	authorize := a.view
	if update {
		authorize = a.update
	}

	return resourceAllowed(authorizeAttribute(ctx, authorize, ctx.subject))
}

func (h *RecordHistory[T]) target(ctx *Context, lock bool) (*historyTarget, error) {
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
	reader.Context = db.Writer(ctx.Context)
	record, err := h.resource.viewableRecord(reader, key.Interface(), lock)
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
		allowed, err := field.attribute.allowsHistory(reader, false)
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
	scope, err := subjects.Digest(reader, "history", memo.panel.id, h.resource.slug, h.recoveryAction, identity, tenantSignature(reader), auth.ID(reader), fingerprint(readable), fingerprint(redacted))
	if err != nil {
		return nil, err
	}
	target := &historyTarget{ctx: reader, reader: reader, record: record, identity: identity, scope: scope, readable: readable, redacted: redacted}
	if h.recoveryAction != "" && memo.panel.auth != nil && auth.ID(reader) != "" && len(readable) > 0 {
		// Only the action is independent of the timeline's surrounding form and subject.
		target.ctx = recordContext(newContext(reader.Context, nil), record)
		target.recovery, err = h.recovery(target, record, memo.panel, fields)
	}

	return target, err
}

func (t *historyTarget) entries(cursor, focus *string, offerRecovery bool) (*TimelinePage, error) {
	page := &TimelinePage{Props: map[string]any{"scope": t.scope}}
	if len(t.readable) == 0 {
		return page, nil
	}
	ctx := t.ctx
	// tenantquery:allow db.Table: The resource just authorized the current tenant's record on this connection.
	query := db.Table("filament_history").WhereEq("subject", t.identity)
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
			fields, ok := data["fields"].([]any)
			if !ok {
				return nil, errors.New("filament: invalid history fields")
			}
			for _, raw := range fields {
				field, _ := raw.(map[string]any)
				name, ok := field["name"].(string)
				if !ok {
					return nil, errors.New("filament: invalid history field")
				}
				if !slices.Contains(t.readable, name) {
					continue
				}
				if slices.Contains(t.redacted, name) {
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
			delete(data, "canRecover")
			if offerRecovery && t.recovery != nil && t.recovery.writable {
				if allowed, err := t.recovery.canRecover(ctx, visible); err != nil {
					return nil, err
				} else if allowed {
					data["canRecover"] = true
				}
			}
			page.Entries = append(page.Entries, TimelineEntry{ID: row.ID, OccurredAt: row.OccurredAt, Data: data})
		}
		if len(rows) < 100 {
			return page, nil
		}
		last := rows[len(rows)-1]
		afterID, afterTime = last.ID, last.OccurredAt
	}
}
