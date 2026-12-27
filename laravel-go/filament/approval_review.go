package filament

import (
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"maps"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/history"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/str"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

func (b *boundApproval) directRun(target, identifier *string) (*approvedRun, error) {
	if b.definition.authorizeDirectRun.call == nil {
		return nil, errApprovalRequired()
	}
	if b.definition.appliedByReviewer && identifier != nil {
		return nil, errApprovalUnavailable()
	}

	return &approvedRun{approval: b, direct: true, snapshot: approvalSnapshot{Target: target, ReadIdentifier: identifier}}, nil
}

func (b *boundApproval) checkDirect(ctx context.Context, key string) error {
	record, err := b.target(ctx, key)
	if err != nil {
		return err
	}

	return b.direct(ctx, record, key)
}

func (b *boundApproval) direct(ctx context.Context, record any, key string) error {
	if err := b.check(ctx); err != nil {
		return err
	}
	if err := b.rounds.checkRegistration(approvalPanel(ctx)); err != nil {
		return err
	}
	if b.view != nil {
		if err := b.view(ctx, record); err != nil {
			return err
		}
	}
	if b.definition.appliedByReviewer {
		if err := b.requireFields(ctx, record); err != nil {
			return err
		}
	}

	return b.definition.authorizeDirectRun.authorize(ctx, record, ApprovalTarget{Key: key})
}

func (b *boundApproval) requireFields(ctx context.Context, record any) error {
	if record == nil {
		return auth.Allow(false)
	}
	readable, err := b.readable(ctx, record, b.definition.fields, true)
	if err != nil {
		return err
	}

	return auth.Allow(len(readable) == len(b.definition.fields))
}

func (b *boundApproval) captureChanges(ctx context.Context, record any, snapshot *approvalSnapshot) error {
	if err := b.requireFields(ctx, record); err != nil {
		return err
	}
	names := b.definition.fields
	snapshot.Original = approvalValues(record, names)
	for name, value := range snapshot.Input {
		original, known := snapshot.Original[name]
		if !known {
			return errApprovalUnavailable()
		}
		if looselyEqual(value, original, slices.Contains(b.definition.numericFields, name)) {
			delete(snapshot.Input, name)
		}
	}
	if len(snapshot.Input) == 0 {
		var invalid validation.Errors
		invalid.Add(names[0], "Change at least one value.")

		return &web.InputError{Fields: invalid}
	}

	return nil
}

func (h *recordHandler[T, Input, Result]) bindReviewer(resource *Resource[T], approval *boundApproval, methods *approvalMethods) {
	template := h.template
	if template.requiresReadIdentifier {
		panic("filament: an action with AppliedByReviewer can't require a read identifier")
	}
	schema := template.actionSchema
	if schema == nil || schema.dynamic() || schema.value == nil || len(schema.value.components) == 0 || reflect.TypeFor[Input]() == reflect.TypeFor[struct{}]() {
		panic("filament: AppliedByReviewer needs a fixed schema and a record handler with input")
	}
	var names, numeric []string
	for _, component := range schema.value.components {
		field, ok := component.(Field)
		if !ok || field.base().name == "" || slices.Contains(names, field.base().name) {
			panic("filament: AppliedByReviewer needs one field per resource attribute")
		}
		if describe := field.base().input.schema; describe != nil {
			switch describe(false)["type"] {
			case "number", "integer":
				numeric = append(numeric, field.base().name)
			}
		}
		names = append(names, field.base().name)
	}
	approval.definition.fields = names
	approval.definition.numericFields = numeric
	open := func(ctx *Context) (*T, error) {
		key, err := resource.actionSubjectKey(ctx)
		if err != nil {
			return nil, auth.Allow(false)
		}
		record, err := resource.findViewableRecord(ctx, key)
		if err != nil || record == nil {
			return nil, cmp.Or(err, auth.Allow(false))
		}
		if err := approval.requireFields(ctx, record); err != nil {
			return nil, err
		}
		target, err := keys.Model(key)
		if err != nil {
			return nil, err
		}
		direct, err := approvalAllows(func() error {
			return approval.definition.authorizeDirectRun.authorize(ctx, record, ApprovalTarget{Key: target})
		})
		if err != nil || direct {
			return record, err
		}

		return record, approval.authorizeRequest(ctx, record, target, nil)
	}
	methods.place = func(action *Action) {
		action.authorize = func(ctx *Context) error {
			if template.authorize != nil {
				if err := template.authorize(ctx); err != nil {
					return err
				}
			}
			_, err := open(ctx)

			return err
		}
	}
	methods.form = func(ctx *Context) ([]Component, error) {
		record, err := open(ctx)
		if err != nil {
			return nil, err
		}
		form, err := reviewForm(ctx, resource, template, record, "form", "")
		if err != nil {
			return nil, err
		}
		form.submittedByAction = true

		return []Component{form}, nil
	}
	methods.apply = func(ctx *Context, record any, data map[string]any) (any, error) {
		method := NewWriteMethod(func(ctx *Context, input Input) (any, error) {
			typed := record.(*T)
			key := resource.key.Value(reflect.ValueOf(typed).Elem()).Interface()

			return pageHandlerResult(h.binding(resource).invoke(ctx.Context, key, "", func(ctx context.Context) (Result, error) { return h.invoke(ctx, typed, input) }))
		})

		return method.call(ctx, data)
	}
}

func reviewForm[T any](ctx *Context, resource *Resource[T], template *Action, record *T, name, id string) (*Form, error) {
	key := resource.key.Value(reflect.ValueOf(record).Elem()).Interface()
	bound := resource.action(template.GetKey()).approvals.bound
	scope, err := bound.rounds.scope(ctx)
	if err != nil {
		return nil, err
	}
	identity, err := bound.identity(ctx, record)
	if err != nil {
		return nil, err
	}

	return NewForm(name).
		Subject(NewSubject[T]().ResolveUsing(func(ctx *Context) (*T, error) {
			current, err := resource.findViewableRecord(ctx, key)
			if err != nil || current == nil {
				return nil, cmp.Or(err, auth.Allow(false))
			}

			return current, bound.requireFields(ctx, current)
		})).
		SubjectKey("approvals." + scope + "." + identity + "." + id).
		FillUsing(func(ctx *Context) (map[string]any, error) {
			subject, err := ctx.Subject[T]()
			if err != nil {
				return nil, err
			}

			return approvalValues(subject, template.approval.fields), nil
		}).ProtectAgainstConflicts(true).Schema(template.actionSchema.value).SubmitAction(false), nil
}

func (a *Approvals[T]) reviewFields(ctx *Context, record *T, row approvalTimelineRow, snapshot approvalSnapshot, data map[string]any, canDecide bool) error {
	action := row.action
	var reviewed map[string]any
	if row.round.Reviewed != nil {
		decoder := json.NewDecoder(strings.NewReader(*row.round.Reviewed))
		decoder.UseNumber()
		if err := decoder.Decode(&reviewed); err != nil {
			return err
		}
	}
	names := action.approval.definition.fields
	attributes, err := a.resource.readableAttributes(ctx, names)
	if err != nil {
		return err
	}
	readable := map[string]*Attribute{}
	for _, attribute := range attributes {
		allowed, err := resourceAllowed(attribute.ViewAuthorization(ctx, record))
		if err != nil {
			return err
		}
		if allowed {
			readable[attribute.name] = attribute
		}
	}
	fields := []map[string]any{}
	current := approvalValues(record, names)
	for _, name := range names {
		suggested, changed := snapshot.Input[name]
		if !changed || readable[name] == nil {
			continue
		}
		label, found, err := action.template.approvalInputLabel(recordContext(ctx, record), name)
		if err != nil {
			return err
		}
		if !found {
			label = str.Headline(name)
		}
		field := map[string]any{"name": name, "label": label, "original": snapshot.Original[name], "suggested": suggested, "current": current[name]}
		if value, ok := reviewed[name]; ok {
			field["reviewed"] = value
		}
		fields = append(fields, field)
	}
	hidden := len(snapshot.Input) - len(fields)
	data["fields"], data["hiddenFields"], data["canApply"] = fields, hidden, false
	if canDecide && hidden == 0 && len(readable) == len(names) {
		data["canApply"], err = approvalAllows(func() error { return action.template.reviewGuard(recordContext(ctx, record)) })
	}

	return err
}

func (a *Action) reviewGuard(ctx *Context) error {
	if a.authorize != nil {
		if err := a.authorize(ctx); err != nil {
			return err
		}
	}
	for _, guard := range []Prop[bool]{a.hidden, a.disabled} {
		if blocked, err := guard.resolve(ctx, ctx.State); err != nil || blocked {
			return cmp.Or(err, auth.Allow(false))
		}
	}

	return nil
}

// Surfaces provides the protected form for a reviewer-applied request.
func (a *Approvals[T]) Surfaces() map[string]Surface {
	modal := &Modal{}
	modal.ModalBase = NewModalBase(modal, NewAction)
	modal.Heading("Review changes").SubmitActionLabel("Approve and apply").Lazy(true).
		ApplyUsing("approval", func(*Context, map[string]any, any) (any, error) { return nil, nil }).Schema(a.applyForm)

	return map[string]Surface{"applyApproval": modal}
}

func (a *Approvals[T]) applyForm(ctx *Context) ([]Component, error) {
	arguments := ctx.MountArguments()
	id, _ := arguments["id"].(string)
	action, request, target, err := a.find(ctx, id)
	if err != nil {
		return nil, err
	}
	key := target.key
	bound := action.approval
	row, snapshot, records, err := request.load(ctx, false)
	if err != nil {
		return nil, err
	}
	if !bound.definition.appliedByReviewer || row.Decision != nil || row.SupersededAt != nil || snapshot.Target == nil || *snapshot.Target != key || len(snapshot.Input) == 0 {
		return nil, errApprovalUnavailable()
	}
	record := records[0].record.(*T)
	if err := action.template.reviewGuard(recordContext(ctx, record)); err != nil {
		return nil, err
	}
	if err := bound.requireFields(ctx, record); err != nil {
		return nil, err
	}
	form, err := reviewForm(ctx, a.resource, action.template, record, "approval", id)
	if err != nil {
		return nil, err
	}
	names := bound.definition.fields
	baseline := approvalValues(record, names)
	draft := maps.Clone(baseline)
	// Compare only requested changes with what the requester saw.
	for name, value := range snapshot.Input {
		if !slices.Contains(names, name) {
			return nil, errApprovalUnavailable()
		}
		baseline[name], draft[name] = snapshot.Original[name], value
	}
	form.openedFrom = &[2]map[string]any{baseline, draft}
	explanation, err := approvalExplanation(arguments["explanation"])
	if err != nil {
		return nil, err
	}
	form.SubmitUsing(func(ctx *Context, data map[string]any) error {
		subject, err := ctx.Subject[T]()
		if err != nil {
			return err
		}
		var failure error
		err = db.Transaction(ctx, func(transaction context.Context) error {
			locked, err := a.resource.findModel(transaction, key, true)
			if err != nil {
				return err
			}
			if err := bound.checkTarget(transaction, row, snapshot, &locked); err != nil {
				return err
			}
			if fingerprint(approvalValues(&locked, names)) != fingerprint(approvalValues(subject, names)) {
				return ErrEditConflict
			}
			here := recordContext(ctx, &locked)
			here.Context = transaction
			if err := bound.check(here); err != nil {
				return err
			}
			if err := bound.view(here, &locked); err != nil {
				return err
			}
			if err := bound.requireFields(here, &locked); err != nil {
				return err
			}
			if err := action.template.reviewGuard(here); err != nil {
				return err
			}
			if err := bound.authorizeReview(here, snapshot, []approvalRecord{{key: key, record: &locked}}); err != nil {
				return err
			}
			if err := bound.authorizeReview(here, approvalSnapshot{Input: data}, []approvalRecord{{key: key, record: &locked}}); err != nil {
				return err
			}
			if err := bound.rounds.decide(here, id, "approved", explanation, data); err != nil {
				return err
			}
			// A failed handler rolls back its writes, not the decision or reviewed input.
			var result any
			failure = db.Transaction(here, func(write context.Context) error {
				var requester []string
				if err := json.Unmarshal([]byte(row.Requester), &requester); err != nil {
					return err
				}
				applying := *here
				applying.Context = history.WithChange(write, history.Requested{Group: id, RequesterID: requester[1], PerformedBy: bound.performer(here)})
				applying.Context = context.WithValue(applying.Context, approvedRunKey{}, &approvedMark{template: action.template, id: id, performer: bound.performer(here)})
				result, err = a.resource.action(action.template.GetKey()).approvals.apply(&applying, &locked, data)

				return err
			})
			outcome := approvalOutcome(failure)
			if outcome == "" {
				// The decision already reserved an unknown outcome, as for a requester-run approval.
				return nil
			}
			if failure == nil {
				outcome = cmp.Or(acceptedOutcome(result), outcome)
			}

			return bound.rounds.finish(here, id, &outcome)
		})
		if err != nil {
			return err
		}
		if errors.Is(failure, ErrActionFailed) {
			return NewNotification().Title("The action did not complete.").Danger().Send(ctx.Request())
		}
		if failure != nil {
			return failure
		}

		return NewNotification().Title("Changes applied").Success().Send(ctx.Request())
	})

	return []Component{form}, nil
}
