package filament

import (
	"context"
	"crypto/hmac"
	"encoding/json"
	"errors"
	"maps"
	"math"
	"reflect"
	"slices"
	"strings"
	"time"
	"uuid"

	"github.com/filamentphp/filament-laravel-go/internal/history"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/db"
)

type recovery struct {
	action      registeredAction
	user        auth.Authenticatable
	identifier  string
	fields      map[string]resourceField
	labels      map[string]string
	current     map[string]any
	writable    bool
	record      approvalRecord
	retained    map[string]bool
	approval    *boundApproval
	mode        string
	approved    *approvedRun
	requesterID string
	failure     error
}

type recoveryArguments struct {
	ID          string   `json:"id"`
	Scope       string   `json:"scope"`
	Token       string   `json:"token,omitempty"`
	Restore     []string `json:"restore,omitempty"`
	ApprovalID  *string  `json:"approvalId,omitempty"`
	Explanation any      `json:"explanation,omitempty"`
}

type recoveryPreview struct {
	Fields   []recoveryField `json:"fields"`
	Token    string          `json:"token"`
	Approval string          `json:"approval,omitempty"`
}

type recoveryField struct {
	Name     string `json:"name"`
	Label    string `json:"label"`
	Previous any    `json:"previous"`
	Current  any    `json:"current"`
	Conflict bool   `json:"conflict"`
}

func tracksRecovery[T any](ctx context.Context, record *T) (bool, error) {
	tracking, ok := laravel.ServicesOf[history.Registry](ctx)[reflect.TypeFor[T]()].(interface {
		ShouldTrack(context.Context, *T) (bool, error)
	})
	if !ok {
		return false, nil
	}

	return tracking.ShouldTrack(ctx, record)
}

func (h *RecordHistory[T]) recovery(target *historyTarget, record *T, panel *Panel, fields map[string]resourceField) (*recovery, error) {
	ctx := target.ctx
	action := h.resource.action(h.recoveryAction)
	if action.binding == nil || action.binding.input == nil || action.owner != h.resource {
		return nil, errors.New("filament: recovery requires a registered record handler with input")
	}
	schema := action.template.actionSchema
	if schema == nil || schema.dynamic() || schema.value == nil || schema.value.subject.set || len(schema.value.components) == 0 {
		return nil, errors.New("filament: recovery requires a fixed action schema")
	}
	if allowed, err := tracksRecovery(ctx, record); err != nil || !allowed {
		return nil, err
	}
	user, err := receiptRequester(ctx, panel.auth)
	if err != nil {
		return nil, err
	}
	r := &recovery{action: action, user: user.(auth.Authenticatable), fields: fields, current: map[string]any{}, labels: map[string]string{}}
	if action.approvals != nil {
		key, err := h.resource.recordKey(record)
		if err != nil {
			return nil, err
		}
		r.record = approvalRecord{key: key, record: record}
		// A recovery must never be visible or usable as an ordinary action approval.
		r.approval = bindApproval(action.template, h.resource)
		r.approval.rounds.name = "recovery:" + r.approval.rounds.name
	}
	r.retained = map[string]bool{}
	for _, component := range schema.value.components {
		field, ok := component.(Field)
		if !ok || field.ItemSchema() != nil || associationOf(field) != nil {
			return nil, errors.New("filament: recovery requires direct fields")
		}
		base := field.base()
		name := base.name
		_, duplicate := r.retained[name]
		uploader, upload := field.(UploadComponent)
		if duplicate || upload && uploader.UploadPolicy() != nil || base.relationship != nil || base.subject.set || strings.Contains(name, ".") || base.attribute != "" && base.attribute != name {
			return nil, errors.New("filament: recovery requires one field per record attribute")
		}
		r.retained[name] = slices.Contains(target.readable, name) && !slices.Contains(target.redacted, name)
	}

	// Reviewers may decide a retained suggestion without access to write the full action input.
	for name := range r.retained {
		column, ok := fields[name]
		if !ok || name == h.resource.key.Column {
			return r, nil
		}
		if allowed, err := column.attribute.allowsHistory(ctx, false); err != nil || !allowed {
			return r, err
		}
		value, err := normalize(column.Value(reflect.ValueOf(record).Elem()).Interface())
		if err != nil || !recoveryScalar(value) {
			return r, err
		}
		r.current[name] = value
	}
	input := action.binding.input
	for input.Kind() == reflect.Pointer {
		input = input.Elem()
	}
	if input.Kind() == reflect.Struct {
		names := map[string]bool{}
		for _, argument := range argumentFields(input) {
			key := strings.ToLower(argument.name)
			if names[key] {
				return nil, errors.New("filament: ambiguous recovery handler input")
			}
			names[key] = true
		}
		for name := range r.current {
			key := strings.ToLower(name)
			if !names[key] {
				return nil, errors.New("filament: recovery field has no matching handler input")
			}
			delete(names, key)
		}
		if len(names) != 0 {
			return nil, errors.New("filament: recovery requires one field per handler input")
		}
	} else if input.Kind() != reflect.Map || input.Key().Kind() != reflect.String {
		return nil, errors.New("filament: recovery requires a struct or string-keyed map input")
	}

	ctx = newContext(ctx, NewFormState(r.current))
	if r.writable, err = r.available(ctx); err != nil || !r.writable {
		return r, err
	}
	if r.approval != nil {
		direct, err := approvalAllows(func() error { return r.approval.direct(ctx, record, r.record.key) })
		if err != nil {
			return nil, err
		}
		if !direct {
			r.mode = "request"
			if r.approval.definition.appliedByReviewer {
				if r.writable, err = approvalAllows(func() error { return r.approval.requireFields(ctx, record) }); err != nil || !r.writable {
					return r, err
				}
			}
		}
	}
	if action.binding.required {
		r.identifier, err = action.binding.identifier(ctx)
	}

	return r, err
}

func (r *recovery) available(ctx *Context) (bool, error) {
	action := r.action.template
	if authorize := action.authorizer(); authorize != nil {
		if allowed, err := resourceAllowed(authorize(ctx.Clone())); err != nil || !allowed {
			return false, err
		}
	}
	if hidden, err := action.hidden.resolve(ctx, ctx.State); err != nil || hidden {
		return false, err
	}
	if disabled, err := action.disabled.resolve(ctx, ctx.State); err != nil || disabled {
		return false, err
	}
	for _, component := range action.actionSchema.value.components {
		field := component.(Field).base()
		attribute := r.fields[field.name].attribute
		if allowed, err := attribute.allowsHistory(ctx, false); err != nil || !allowed {
			return false, err
		}
		if allowed, err := attribute.allowsHistory(ctx, true); err != nil || !allowed {
			return false, err
		}
		resolved, err := field.resolve(ctx, ctx.State)
		if err != nil || resolved.hidden || resolved.disabled {
			return false, err
		}
		if protected, ok := component.(interface{ CanPreserveValue(*Context) (bool, error) }); ok {
			if allowed, err := protected.CanPreserveValue(ctx.Clone()); err != nil || !allowed {
				return false, err
			}
		}
		if submitted, err := field.submitted.resolve(ctx, ctx.State); err != nil || !submitted {
			return false, err
		}
		r.labels[field.name] = resolved.Label()
	}

	return true, nil
}

func recoveryScalar(value any) bool {
	switch value := value.(type) {
	case nil, string, bool:
		return true
	case json.Number:
		number, err := value.Float64()
		return err == nil && math.Abs(number) <= wire.MaxSafeInteger
	}

	return false
}

func (r *recovery) eligible(field map[string]any) bool {
	current, included := r.current[field["name"].(string)]
	previous, retained := field["before"]

	return included && retained && recoveryScalar(previous) && recoveryScalar(field["after"]) && current != previous
}

func (r *recovery) canRecover(ctx *Context, fields []map[string]any) (bool, error) {
	if r.mode != "request" {
		return slices.ContainsFunc(fields, r.eligible), nil
	}
	changes := map[string]any{}
	for _, field := range fields {
		if r.eligible(field) {
			changes[field["name"].(string)] = field["before"]
		}
	}
	if len(changes) == 0 {
		return false, nil
	}

	return approvalAllows(func() error { return r.authorizeRequest(ctx, changes) })
}

func (h *RecordHistory[T]) previewRecovery(ctx *Context, arguments recoveryArguments) (*recoveryPreview, error) {
	_, preview, err := h.comparison(ctx, arguments, false)
	return preview, err
}

func (h *RecordHistory[T]) comparison(ctx *Context, arguments recoveryArguments, lock bool) (*historyTarget, *recoveryPreview, error) {
	if id, err := uuid.Parse(arguments.ID); err != nil || id.String() != arguments.ID {
		return nil, nil, wire.InvalidArguments("id", localization.Get(ctx, "filament-schemas::components.history.recovery.validation.invalid_entry"))
	}
	target, err := h.target(ctx, lock)
	if err != nil {
		return nil, nil, err
	}
	if target == nil || target.recovery == nil || !target.recovery.writable || !hmac.Equal([]byte(arguments.Scope), []byte(target.scope)) {
		return nil, nil, auth.DenyAsNotFound()
	}
	page, err := target.entries(nil, &arguments.ID, false)
	if err != nil {
		return nil, nil, err
	}
	if len(page.Entries) != 1 {
		return nil, nil, auth.DenyAsNotFound()
	}
	r := target.recovery
	fields := page.Entries[0].Data["fields"].([]map[string]any)
	if arguments.ApprovalID == nil && r.mode == "request" {
		if allowed, err := r.canRecover(target.ctx, fields); err != nil {
			return nil, nil, err
		} else if !allowed {
			return nil, nil, auth.DenyAsNotFound()
		}
	}
	preview := &recoveryPreview{Fields: []recoveryField{}}
	seen := map[string]bool{}
	for _, field := range fields {
		if !r.eligible(field) {
			continue
		}
		name := field["name"].(string)
		if seen[name] {
			return nil, nil, invalidRecovery(ctx)
		}
		seen[name] = true
		current, previous := r.current[name], field["before"]
		original, known := field["after"]
		preview.Fields = append(preview.Fields, recoveryField{
			Name: name, Label: r.labels[name], Current: current, Previous: previous,
			Conflict: !known || original != current && !keepSavedField(original, previous, current, false),
		})
	}
	var approvalID string
	if arguments.ApprovalID != nil {
		approvalID = *arguments.ApprovalID
		if err := target.forApproval(approvalID, arguments.ID, preview, lock); err != nil {
			return nil, nil, err
		}
	}
	preview.Approval = r.mode
	preview.Token, err = subjects.Digest(ctx, "recovery", target.scope, arguments.ID, fingerprint(preview.Fields), r.identifier, r.mode, approvalID)

	return target, preview, err
}

func (h *RecordHistory[T]) recover(ctx *Context, arguments recoveryArguments) (any, error) {
	if arguments.Token == "" || len(arguments.Restore) == 0 {
		return nil, wire.InvalidArguments("restore", localization.Get(ctx, "filament-schemas::components.history.recovery.validation.confirm"))
	}

	var failure error
	result, err := runActionTransaction(ctx.Context, func(transaction context.Context) (any, error) {
		here := ctx.Clone()
		here.Context = transaction
		target, preview, err := h.comparison(here, arguments, true)
		if err != nil || !hmac.Equal([]byte(arguments.Token), []byte(preview.Token)) {
			return preview, err
		}

		if err := h.applyRecovery(target, preview, arguments); err != nil {
			return nil, err
		}
		if preview.Approval == "request" {
			return map[string]bool{"requested": true}, nil
		}
		failure = target.recovery.failure

		return nil, nil
	})
	if err != nil {
		return nil, err
	}

	return result, failure
}

func (h *RecordHistory[T]) applyRecovery(target *historyTarget, preview *recoveryPreview, arguments recoveryArguments) error {
	ctx, r := target.ctx, target.recovery
	record, err := ctx.Subject[T]()
	if err != nil {
		return err
	}
	values := maps.Clone(r.current)
	expected := map[string]map[string]any{}
	for _, field := range preview.Fields {
		if slices.Contains(arguments.Restore, field.Name) {
			values[field.Name] = field.Previous
			expected[field.Name] = map[string]any{"name": field.Name, "before": field.Current, "after": field.Previous}
		}
	}
	if len(expected) != len(arguments.Restore) {
		return wire.InvalidArguments("restore", localization.Get(ctx, "filament-schemas::components.history.recovery.validation.unknown_field"))
	}
	if r.mode == "run" && len(expected) != len(preview.Fields) {
		return errApprovalUnavailable(ctx)
	}
	ctx = newContext(ctx, NewFormState(values))
	if allowed, err := r.available(ctx); err != nil {
		return err
	} else if !allowed {
		return invalidRecovery(ctx)
	}

	// Keep the synthetic form separate from the timeline's parent form and its draft.
	validation := withMemo(ctx.Context)
	memoOf(validation).request, memoOf(validation).owner = ctx.Request(), ctx
	var data map[string]any
	form := NewForm("recovery").Subject(NewSubject[T]().ResolveUsing(func(*Context) (*T, error) { return record, nil })).
		Schema(r.action.template.actionSchema.value).SubmitDirectly(true).
		SubmitUsing(func(_ *Context, submitted map[string]any) error {
			data = submitted
			return nil
		})
	if err := form.submitOnce(validation, "recovery", values); err != nil {
		return err
	}
	if changedValue(data, values) {
		return invalidRecovery(ctx)
	}
	if r.mode == "request" {
		return target.requestRecovery(arguments.ID, data, expected)
	}

	// An ordinary read can return an earlier repeatable-read snapshot, even after locking the row.
	report := &history.Recovery{
		Subject: target.identity, ID: uuid.NewV7().String(),
		Requested: history.Requested{Group: arguments.ID, PerformedBy: r.user, RequesterID: r.requesterID},
	}
	if r.approved != nil {
		locked, err := h.resource.actionRecord(ctx, r.record.key, r.action.template, r.readIdentifier())
		if err != nil {
			return err
		}

		return r.runApproved(ctx, &locked, data, arguments.Explanation, func(writing *Context) error {
			writing.Context = history.WithChange(writing.Context, report)
			result, err := r.action.approvals.apply(writing, &locked, data)
			if err != nil {
				return err
			}

			return h.verifyRecovery(writing, target, record, report, result, values, expected)
		})
	}
	method, err := r.action.binding.locked(ctx, r.readIdentifier())
	if err != nil {
		return err
	}
	writing := ctx.Clone()
	writing.Context = history.WithChange(ctx.Context, report)
	result, err := method.call(writing, data)
	if err != nil {
		return err
	}

	return h.verifyRecovery(writing, target, record, report, result, values, expected)
}

func (r *recovery) readIdentifier() *string {
	if r.action.binding.required {
		return &r.identifier
	}

	return nil
}

func invalidRecovery(ctx context.Context) error {
	return wire.InvalidArguments("recovery", localization.Get(ctx, "filament-schemas::components.history.recovery.validation.unavailable"))
}

func (h *RecordHistory[T]) verifyRecovery(ctx *Context, target *historyTarget, record *T, report *history.Recovery, result any, values map[string]any, expected map[string]map[string]any) error {
	// A handler may have caught an observer error or deferred the work.
	if result != nil || report.Reports.Load() != 1 {
		return invalidRecovery(ctx)
	}

	// Also reject muted writes to unrelated columns, including untracked ones.
	before := reflect.ValueOf(record).Elem()
	saved, err := h.resource.findModel(ctx, h.resource.key.Value(before).Interface(), true)
	if err != nil {
		return err
	}
	tracked, err := tracksRecovery(ctx, &saved)
	if err != nil {
		return err
	}
	if !tracked {
		return invalidRecovery(ctx)
	}
	var timestamp string
	for _, column := range db.Fields(reflect.TypeFor[T]()) {
		want, supplied := values[column.Column]
		if !supplied {
			previous := column.Value(before)
			// Laravel updates only time-valued updated_at columns automatically.
			if column.Column == "updated_at" {
				switch previous.Type() {
				case reflect.TypeFor[time.Time](), reflect.TypeFor[*time.Time]():
					timestamp = column.Column
					continue
				}
			}
			want = previous.Interface()
		}
		if changedValue(column.Value(reflect.ValueOf(saved)).Interface(), want) {
			return invalidRecovery(ctx)
		}
	}

	return target.verifyRecoveryReport(ctx, report.ID, timestamp, expected)
}

func (t *historyTarget) verifyRecoveryReport(ctx *Context, id, timestamp string, expected map[string]map[string]any) error {
	// The handler may have rolled back the history insert to a savepoint.
	// tenantquery:allow db.Table: Scoped to the authorized record and entry inserted by this action.
	payload, err := db.Table("filament_history").WhereEq("subject", t.identity).WhereEq("id", id).Value[string](ctx, "payload")
	if _, missing := errors.AsType[*db.NotFoundError](err); missing {
		return invalidRecovery(ctx)
	}
	if err != nil {
		return err
	}
	var entry struct {
		Fields []map[string]any `json:"fields"`
	}
	decoder := json.NewDecoder(strings.NewReader(payload))
	decoder.UseNumber()
	if err := decoder.Decode(&entry); err != nil {
		return err
	}
	for _, field := range entry.Fields {
		name, _ := field["name"].(string)
		if timestamp != "" && name == timestamp {
			continue
		}
		if expected[name] == nil || changedValue(field, expected[name]) {
			return invalidRecovery(ctx)
		}
		delete(expected, name)
	}
	if len(expected) != 0 {
		return invalidRecovery(ctx)
	}

	return nil
}
