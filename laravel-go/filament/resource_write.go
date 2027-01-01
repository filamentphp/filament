package filament

import (
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"reflect"
	"slices"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"
)

// writeInput returns a write's attributes. A related write may also send
// values for the link to the parent in data.meta.pivot.
func (a resourceAPI) writeInput(r *web.Request, document map[string]any, related bool) (map[string]any, *pivotInput, int) {
	if r.Method == http.MethodDelete && len(document) == 0 {
		return map[string]any{}, nil, 0
	}
	data, _ := document["data"].(map[string]any)
	slug, typed := data["type"].(string)
	input, object := data["attributes"].(map[string]any)
	if r.Method == http.MethodDelete || len(document) != 1 || !typed || !object {
		return nil, nil, http.StatusBadRequest
	}
	if slug != a.resource.resourceSlug() {
		return nil, nil, http.StatusConflict
	}
	if r.Method == http.MethodPatch {
		id, ok := data["id"].(string)
		if !ok {
			return nil, nil, http.StatusBadRequest
		}
		if id != r.PathValue("key") {
			return nil, nil, http.StatusConflict
		}
		delete(data, "id")
	}
	var pivot *pivotInput
	if meta, present := data["meta"]; present && related {
		settings, _ := meta.(map[string]any)
		var ok bool
		if pivot, ok = apiPivotInput(settings[pivotState]); !ok || len(settings) != 1 {
			return nil, nil, http.StatusBadRequest
		}
		delete(data, "meta")
	}
	if len(data) != 2 {
		return nil, nil, http.StatusBadRequest
	}
	for name := range input {
		if !validAPIInputName(name) {
			return nil, nil, http.StatusBadRequest
		}
	}

	return input, pivot, 0
}

// apiPivotInput reads the values that a related write sends for the link to
// the parent in meta.pivot, which agent tools share with the API. It reports
// false unless they are an object of valid names.
func apiPivotInput(value any) (*pivotInput, bool) {
	values, ok := value.(map[string]any)
	if !ok {
		return nil, false
	}
	pivot := &pivotInput{values: values, supplied: true, direct: true}
	for name := range values {
		if !validAPIInputName(name) {
			return nil, false
		}
		pivot.paths = append(pivot.paths, relatedPivotPath(name))
	}

	return pivot, true
}

func validAPIInputName(name string) bool {
	_, err := strconv.ParseInt(name, 10, 64)

	return err != nil && strings.TrimSpace(name) != ""
}

func (a resourceAPI) write(ctx context.Context, registered registeredAction, key string, input map[string]any, identifier *string, requestID, approvalID string) *web.Response {
	var attempt *actionAttempt
	var approved *approvedRun
	var err error
	if requestID != "" {
		var target any
		if registered.template.requiresRecordLock {
			target = key
		}
		request := ActionRequest[map[string]any]{ID: requestID, APIInput: input}
		attempt, err = registered.receipts.prepareWrite(ctx, target, request, identifier, approvalID)
		if err != nil {
			return web.Fail(err)
		}
		if attempt.previous.Outcome != "" {
			return a.receipt(attempt.previous, nil)
		}
		approved = attempt.approved
		ctx = context.WithValue(ctx, receiptIDKey{}, attempt.id)
	} else if methods := registered.approvals; methods != nil {
		var target *string
		if registered.template.requiresRecordLock {
			target = &key
		}
		if approvalID == "" {
			approved, err = methods.bound.directRun(ctx, target, identifier)
		} else {
			approved, err = methods.bound.prepareTarget(ctx, approvalID, target, nil, identifier)
		}
		if err != nil {
			return web.Fail(err)
		}
	}
	if approved != nil {
		identifier = approved.snapshot.ReadIdentifier
	}

	var saved any
	var feedback actionOutcome
	started := false
	execute := func(ctx context.Context) error {
		var failure error
		saved, failure = registered.template.resourceAction.run(ctx, func(transaction context.Context) (any, error) {
			here := newContext(transaction, nil)
			if registered.template.create != nil {
				here.subject = &subjectScope{subjectType: a.resource.resourceModel()}
			}
			if err := registered.template.resourceAction.prepareFor(here, key, identifier, true); err != nil {
				return nil, err
			}
			here.State = NewFormState(input)
			here.actionFeedback = &feedback

			return a.processWrite(here.writing(), registered, approved, &started)
		})

		return failure
	}
	if approved == nil {
		err = execute(ctx)
	} else {
		err = approved.run(ctx, execute, func() string { return feedback.outcome })
	}
	response, wrapped := errors.AsType[*web.Error](err)
	_, unconfirmed := errors.AsType[unconfirmedSourceWrite](err)
	if unconfirmed || uncertainActionError(err) || (wrapped && response.Status >= http.StatusInternalServerError) {
		return web.Fail(&web.Error{Status: http.StatusInternalServerError, Err: err})
	}
	if attempt != nil && err != nil {
		// Once the handler starts, only a confirmed refusal rules out an external effect.
		refused := errors.Is(err, ErrActionFailed)
		if !started {
			refused = rejectedStaleRecord(err) || approvalOutcome(err) != ""
		}
		if !refused {
			return web.Fail(&web.Error{Status: http.StatusInternalServerError, Err: err})
		}
		if failure := attempt.finish(ctx, "failure"); failure != nil {
			return web.Fail(failure)
		}
	}
	switch {
	case rejectedStaleRecord(err):
		return web.Fail(&web.Error{Status: http.StatusConflict, Err: err})
	case errors.Is(err, ErrActionFailed), errors.Is(err, ErrHalt), errors.Is(err, ErrCancel):
		halt, _ := errors.AsType[actionHalt](err)
		message := cmp.Or(string(halt), feedback.message, localization.Get(ctx, registered.template.resourceAction.failure))

		return web.Fail(wire.InvalidArguments("", message))
	case err != nil:
		return web.Fail(err)
	}

	if attempt != nil {
		if err := attempt.finish(ctx, "success"); err != nil {
			return web.Fail(err)
		}
	}
	document := map[string]any{"meta": map[string]string{"outcome": "success"}}
	if saved != nil {
		// A projection failure must not change the receipt for a committed write.
		data, err := a.savedRecord(ctx, saved)
		if err != nil {
			return web.Fail(&web.Error{Status: http.StatusInternalServerError, Err: err})
		}
		if data != nil {
			document["data"] = data
		}
	}
	if registered.template.create != nil {
		return web.Created(document)
	}

	return web.JSON(document)
}

func (a resourceAPI) processWrite(ctx *Context, registered registeredAction, approved *approvedRun, started *bool) (any, error) {
	action := *registered.template
	handler := registered.method
	var saved any
	if action.save != nil {
		only := a.updateOnly
		if action.create != nil {
			only = a.createOnly
		}
		if err := a.resource.validateAPIAttributes(ctx, only); err != nil {
			return nil, err
		}
		action.prepareSave(ctx, nil, nil, func(writing *Context) { saved = writing.subjectInstance() })
		handler = action.handler
	}
	if approved != nil {
		attributed, err := approved.authorize(ctx.Context, ctx.subjectInstance(), ctx.State.All())
		if err != nil {
			return nil, err
		}
		if action.save != nil {
			// The save handler replaces the guarded method after validation.
			var end func()
			attributed, end, err = checkApprovedRun(attributed, registered.template)
			if err != nil {
				return nil, err
			}
			defer end()
		}
		ctx.Context = attributed
	}
	call := handler.call
	handler.call = func(ctx *Context, arguments map[string]any) (any, error) {
		*started = true
		result, err := call(ctx, arguments)
		if query, direct := err.(*db.QueryError); direct && action.resourceAction.using == nil { //nolint:errorlint // A hook or transaction failure can wrap a rejected query.
			switch query.Failure {
			case db.UniqueViolation, db.ForeignKeyViolation, db.CheckViolation, db.InvalidValue:
				return nil, resourceActionFailure{cause: err}
			}
		}

		return result, err
	}
	// `process()` also maps query errors from custom handlers and hooks to failures.
	if _, err := action.callWithHooks(ctx, handler, nil); err != nil {
		return nil, err
	}
	switch ctx.actionFeedback.outcome {
	case "":
		return saved, nil
	case "failure":
		if action.resourceAction.source != nil {
			return nil, unconfirmedSourceWrite{ErrActionFailed}
		}

		return nil, ErrActionFailed
	default:
		return nil, errors.New("filament: could not confirm the action outcome")
	}
}

func (a resourceAPI) savedRecord(ctx context.Context, saved any) (*apiObject, error) {
	if owner, ok := a.resource.(*Resource[Record]); ok && owner.source != nil {
		record := saved.(*Record)
		if allowed, err := owner.CanViewAny(ctx); err != nil || !allowed {
			return nil, err
		}
		if allowed, err := owner.CanView(ctx, record); err != nil || !allowed {
			return nil, err
		}
		row, err := owner.projectSourceRecord(ctx, record, intersectAllowed(a.only, a.recordOnly))
		if err != nil {
			return nil, err
		}
		data, err := a.object(*row, nil, nil)

		return &data, err
	}
	field, err := model.KeyField(a.resource.resourceModel())
	if err != nil {
		return nil, err
	}
	key, err := reflect.ValueOf(saved).Elem().FieldByIndexErr(field.Index)
	if err != nil {
		return nil, err
	}
	reader := a.resource.apiReader()
	record, err := reader.Find(db.Writer(ctx), key.Interface(), intersectAllowed(a.only, a.recordOnly)...)
	if err != nil || record == nil {
		return nil, err
	}
	// Return the saved link's pivot values, so a client sees what it wrote.
	pivot, err := a.pivotValues(db.Writer(ctx), reader, *record)
	if err != nil {
		return nil, err
	}
	data, err := a.object(*record, nil, pivot)

	return &data, err
}

func (r *Resource[T]) validateAPIAttributes(ctx *Context, only []string) error {
	if r.attributes == nil {
		return auth.DenyAsNotFound()
	}
	input := ctx.State.values()
	attributes, writable, err := r.writableAPIAttributes(ctx, only, input, ctx.subjectInstance())
	if err != nil {
		return err
	}
	var target any
	if r.source == nil {
		target = new(T)
	}
	var invalid validation.Errors
	for name := range input {
		if writable[name] == nil {
			invalid.Add(name, localization.Get(ctx, "filament-actions::action.validation.unexpected_input"))
		}
	}
	if len(invalid) != 0 {
		return &web.InputError{Fields: invalid}
	}
	for _, attribute := range attributes {
		if writable[attribute.name] == nil {
			continue
		}
		if err := attribute.validateInput(ctx.Clone(), target, &invalid); err != nil {
			return err
		}
	}
	if len(invalid) != 0 {
		return &web.InputError{Fields: invalid}
	}

	return nil
}

// writableAPIAttributes returns the declared attributes and, by name, those
// the caller may write. With a record, only the supplied attributes count.
func (r *Resource[T]) writableAPIAttributes(ctx *Context, only []string, input map[string]any, record any) ([]*Attribute, map[string]*Attribute, error) {
	definitions, err := r.attributes(ctx)
	if err != nil {
		return nil, nil, err
	}
	attributes, err := r.source.resolveAttributes(ctx, definitions, nil, false)
	if err != nil {
		return nil, nil, err
	}
	var ownership, resourceOwnership *tenantOwnership[T]
	if r.source == nil {
		ownership, err = scopedOwnership[T](ctx)
		if err != nil {
			return nil, nil, err
		}
		resourceOwnership, err = r.tenantOwnership(ctx)
		if err != nil {
			return nil, nil, err
		}
	} else if record != nil {
		record = record.(*Record).Attributes
	}
	writable := map[string]*Attribute{}
	for _, attribute := range attributes {
		name := attribute.name
		if _, supplied := input[name]; !supplied && record != nil {
			continue
		}
		if !isJSONAPIAttribute(name) || name == r.key.Column || ownership.ownsColumn(name) || resourceOwnership.ownsColumn(name) {
			continue
		}
		if only != nil && !slices.Contains(only, name) {
			continue
		}
		if r.source == nil {
			if _, err := persistenceColumn[T](name); err != nil {
				continue
			}
		}
		allowed, err := resourceAllowed(attribute.UpdateAuthorization(ctx, record))
		if err != nil {
			return nil, nil, err
		}
		if allowed {
			writable[name] = attribute
		}
	}

	return attributes, writable, nil
}

// apiWritableProperties describes the attributes the caller may write without
// a record, as the API's OpenAPI document describes them, for an agent tool.
func (r *Resource[T]) apiWritableProperties(ctx *Context, api API, create bool) (map[string]any, error) {
	only := api.updateOnly
	if create {
		only = api.createOnly
	}
	attributes, writable, err := r.writableAPIAttributes(ctx, only, nil, nil)
	if err != nil {
		return nil, err
	}
	attributes = slices.DeleteFunc(attributes, func(attribute *Attribute) bool { return writable[attribute.name] == nil })
	fields, err := r.modelFields(ctx, attributes)
	if err != nil {
		return nil, err
	}
	properties := map[string]any{}
	for name, field := range fields {
		if properties[name], err = api.openAPIProperty(ctx, field); err != nil {
			return nil, err
		}
	}

	return properties, nil
}

func (a *Attribute) validateInput(ctx *Context, model any, invalid *validation.Errors) error {
	rules, err := a.GetRules(ctx)
	if err != nil {
		return err
	}
	if len(rules) != 0 {
		target, pointer, _, err := ruleTarget(a.name, 0)
		if err != nil {
			return err
		}
		var validator validation.Validator
		failures, err := validator.Validate(ctx, validation.Input{
			Target: target, Data: ctx.State.values(), Fields: []validation.FieldRules{rule.Field(pointer, rules...).Label(pathLabel(a.name))},
		})
		if err != nil {
			return err
		}
		if len(failures) != 0 {
			*invalid = append(*invalid, failures...)
			return nil
		}
	}
	value, supplied := ctx.State.values()[a.name]
	if !supplied {
		return nil
	}
	if model != nil {
		field := a.fieldType(model)
		raw, err := json.Marshal(value)
		if err != nil {
			return err
		}
		if value == nil && field.Kind() != reflect.Pointer || json.Unmarshal(raw, reflect.New(field).Interface()) != nil {
			invalid.Add(a.name, localization.Get(ctx, "filament-forms::validation.invalid_type"))
			return nil
		}
	}
	if value != nil {
		options, err := a.GetOptions(ctx, model)
		if err != nil {
			return err
		}
		// A list column, as a checkbox list saves, must hold only enabled
		// options. Any other column compares the whole value with them.
		items := []any{value}
		if list, isList := value.([]any); isList && listColumn(a.fieldType(model)) {
			items = list
		}
		if (a.options != nil || options != nil) && slices.ContainsFunc(items, func(item any) bool { return !enabledAttributeOption(options, fmt.Sprint(item)) }) {
			invalid.Add(a.name, localization.Get(ctx, "filament-forms::validation.select.invalid_option"))
		}
	}

	return nil
}

// listColumn reports whether field, a model's type for a column, holds a
// list: a slice, an array or a [db.JSON] column.
func listColumn(field reflect.Type) bool {
	for field != nil && field.Kind() == reflect.Pointer {
		field = field.Elem()
	}
	if field == nil {
		return false
	}
	if field.Kind() == reflect.Slice || field.Kind() == reflect.Array {
		return true
	}

	return field.PkgPath() == "go.laravel.com/db" && strings.HasPrefix(field.Name(), "JSON[")
}

func enabledAttributeOption(options []SelectOption, value string) bool {
	return slices.ContainsFunc(options, func(option SelectOption) bool {
		if option.Disabled {
			return false
		}
		if option.Options != nil {
			return enabledAttributeOption(option.Options, value)
		}

		return option.Value == value
	})
}
