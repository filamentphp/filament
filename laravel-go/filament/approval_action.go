package filament

import (
	"context"
	"encoding/json"
	"errors"
	"maps"
	"net/http"
	"reflect"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/web"
)

// RequestApproval records a request to run the action on key with input.
func (h *recordHandler[T, Input, Result]) RequestApproval(ctx context.Context, resource *Resource[T], key any, input Input) (*ApprovalRequest, error) {
	return requestRecordApproval(ctx, resource, h.template, key, input, nil, nil)
}

// ReviseApproval replaces an unused request for the same record.
func (h *recordHandler[T, Input, Result]) ReviseApproval(ctx context.Context, resource *Resource[T], key any, input Input, previous *ApprovalRequest) (*ApprovalRequest, error) {
	if previous == nil {
		return nil, errApprovalUnavailable(ctx)
	}

	return requestRecordApproval(ctx, resource, h.template, key, input, nil, &previous.ID)
}

// RequestApprovalWithReadIdentifier also binds the request to a previous read of the record.
func (h *recordHandler[T, Input, Result]) RequestApprovalWithReadIdentifier(ctx context.Context, resource *Resource[T], key any, input Input, identifier string) (*ApprovalRequest, error) {
	return requestRecordApproval(ctx, resource, h.template, key, input, &identifier, nil)
}

// ReviseApprovalWithReadIdentifier binds the replacement request to a read of the same record.
func (h *recordHandler[T, Input, Result]) ReviseApprovalWithReadIdentifier(ctx context.Context, resource *Resource[T], key any, input Input, identifier string, previous *ApprovalRequest) (*ApprovalRequest, error) {
	if previous == nil {
		return nil, errApprovalUnavailable(ctx)
	}

	return requestRecordApproval(ctx, resource, h.template, key, input, &identifier, &previous.ID)
}

// RequestBulkApproval records a request covering exactly the selected records.
func (h *recordHandler[T, Input, Result]) RequestBulkApproval(ctx context.Context, resource *Resource[T], selection *RecordSelection[T], input Input) (*ApprovalRequest, error) {
	return h.requestBulkApproval(ctx, resource, selection, input, nil)
}

// ReviseBulkApproval replaces an unused request for the same selection.
func (h *recordHandler[T, Input, Result]) ReviseBulkApproval(ctx context.Context, resource *Resource[T], selection *RecordSelection[T], input Input, previous *ApprovalRequest) (*ApprovalRequest, error) {
	if previous == nil {
		return nil, errApprovalUnavailable(ctx)
	}

	return h.requestBulkApproval(ctx, resource, selection, input, &previous.ID)
}

// RunWithApproval runs the action once as the original requester of an approved round.
func (h *recordHandler[T, Input, Result]) RunWithApproval(ctx context.Context, resource *Resource[T], key any, input Input, approval *ApprovalRequest) (Result, error) {
	var zero Result
	approved, err := h.directApproval(ctx, resource, key, input, approval)
	if err != nil {
		return zero, err
	}

	return h.run(ctx, resource, key, approved.snapshot.ReadIdentifier, nil, approved, func(context.Context, *T) (Input, error) { return input, nil })
}

// AttemptWithApproval claims requestID for an approved run, or returns the stored result.
func (h *recordHandler[T, Input, Result]) AttemptWithApproval(ctx context.Context, resource *Resource[T], key any, input Input, requestID string, approval *ApprovalRequest) (ActionReceipt, error) {
	bound, err := h.approval(ctx, resource)
	if err != nil {
		return ActionReceipt{}, err
	}
	if approval == nil || approval.ID == "" {
		return ActionReceipt{}, errApprovalRequired(ctx)
	}
	stored, err := bound.rounds.snapshot(ctx, approval.ID)
	if err != nil {
		return ActionReceipt{}, err
	}

	return h.binding(resource).attempt(ctx, key, ActionRequest[Input]{ID: requestID, Input: &input}, stored.ReadIdentifier, approval.ID)
}

// FindApproval returns a request for this action by ID without reading it.
func (h *recordHandler[T, Input, Result]) FindApproval(resource *Resource[T], id string) *ApprovalRequest {
	return &ApprovalRequest{ID: id, approval: bindApproval(h.template, resource)}
}

func (h *recordOnlyHandler[T, Result]) RequestApproval(ctx context.Context, resource *Resource[T], key any) (*ApprovalRequest, error) {
	return h.recordHandler.RequestApproval(ctx, resource, key, struct{}{})
}

func (h *recordOnlyHandler[T, Result]) ReviseApproval(ctx context.Context, resource *Resource[T], key any, previous *ApprovalRequest) (*ApprovalRequest, error) {
	return h.recordHandler.ReviseApproval(ctx, resource, key, struct{}{}, previous)
}

func (h *recordOnlyHandler[T, Result]) RequestApprovalWithReadIdentifier(ctx context.Context, resource *Resource[T], key any, identifier string) (*ApprovalRequest, error) {
	return h.recordHandler.RequestApprovalWithReadIdentifier(ctx, resource, key, struct{}{}, identifier)
}

func (h *recordOnlyHandler[T, Result]) ReviseApprovalWithReadIdentifier(ctx context.Context, resource *Resource[T], key any, identifier string, previous *ApprovalRequest) (*ApprovalRequest, error) {
	return h.recordHandler.ReviseApprovalWithReadIdentifier(ctx, resource, key, struct{}{}, identifier, previous)
}

func (h *recordOnlyHandler[T, Result]) RequestBulkApproval(ctx context.Context, resource *Resource[T], selection *RecordSelection[T]) (*ApprovalRequest, error) {
	return h.recordHandler.RequestBulkApproval(ctx, resource, selection, struct{}{})
}

func (h *recordOnlyHandler[T, Result]) ReviseBulkApproval(ctx context.Context, resource *Resource[T], selection *RecordSelection[T], previous *ApprovalRequest) (*ApprovalRequest, error) {
	return h.recordHandler.ReviseBulkApproval(ctx, resource, selection, struct{}{}, previous)
}

func (h *recordOnlyHandler[T, Result]) RunWithApproval(ctx context.Context, resource *Resource[T], key any, approval *ApprovalRequest) (Result, error) {
	return h.recordHandler.RunWithApproval(ctx, resource, key, struct{}{}, approval)
}

func (h *recordOnlyHandler[T, Result]) AttemptWithApproval(ctx context.Context, resource *Resource[T], key any, requestID string, approval *ApprovalRequest) (ActionReceipt, error) {
	return h.recordHandler.AttemptWithApproval(ctx, resource, key, struct{}{}, requestID, approval)
}

// invoke is the only way to the handler. An approval-required handler runs
// only in a context that a round checked inside this write.
func (h *recordHandler[T, Input, Result]) invoke(ctx context.Context, record *T, input Input) (Result, error) {
	if h.template.approval != nil {
		attributed, end, err := checkApprovedRun(ctx, h.template)
		if err != nil {
			var zero Result

			return zero, err
		}
		defer end()
		ctx = attributed
	}

	return h.call(ctx, record, input)
}

func (h *recordHandler[T, Input, Result]) approval(ctx context.Context, resource *Resource[T]) (*boundApproval, error) {
	if err := checkAction(ctx, resource, h.template); err != nil {
		return nil, err
	}
	approval := bindApproval(h.template, resource)
	if approval == nil {
		return nil, errApprovalNotRequired(ctx)
	}

	return approval, nil
}

func (h *recordHandler[T, Input, Result]) requestBulkApproval(ctx context.Context, resource *Resource[T], selection *RecordSelection[T], input Input, previousID *string) (*ApprovalRequest, error) {
	approval, err := h.approval(ctx, resource)
	if err != nil {
		return nil, err
	}
	if h.bulk != nil && selection != nil && len(selection.targets) > maxBulkRecords {
		return nil, selectionLimitError(ctx, maxBulkRecords)
	}
	snapshot, err := bulkApprovalSnapshot(ctx, resource, selection, input)
	if err != nil {
		return nil, err
	}

	return approval.request(ctx, snapshot, previousID)
}

// requestRecordApproval checks a required read in a transaction before recording the request.
func requestRecordApproval[T any](ctx context.Context, resource *Resource[T], template *Action, key, input any, identifier, previousID *string) (*ApprovalRequest, error) {
	if err := checkAction(ctx, resource, template); err != nil {
		return nil, err
	}
	if template.bulkHandler != "" && resource.action(template.GetKey()).method.call == nil {
		return nil, errors.New("filament: use RequestBulkApproval with a record selection for this action")
	}
	approval := bindApproval(template, resource)
	if approval == nil {
		return nil, errApprovalNotRequired(ctx)
	}
	mapped, err := approvalInput(ctx, input)
	if err != nil {
		return nil, err
	}
	snapshot := approvalSnapshot{Input: mapped, ReadIdentifier: identifier}
	if key != nil {
		target, err := keys.Model(key)
		if err != nil {
			return nil, err
		}
		snapshot.Target = &target
	}
	if !template.requiresReadIdentifier && identifier == nil {
		return approval.request(ctx, snapshot, previousID)
	}
	if template.requiresReadIdentifier && resource.version == nil {
		return nil, errors.New("filament: configure ReadIdentifierUsing on the resource")
	}

	return runActionTransaction(ctx, func(ctx context.Context) (*ApprovalRequest, error) {
		if _, err := resource.actionRecord(ctx, key, template, identifier); err != nil {
			return nil, err
		}

		return approval.request(ctx, snapshot, previousID)
	})
}

// directApproval reuses the round's read identifier, so the record must still match the read it covers.
func (h *recordHandler[T, Input, Result]) directApproval(ctx context.Context, resource *Resource[T], key any, input Input, request *ApprovalRequest) (*approvedRun, error) {
	approval, err := h.approval(ctx, resource)
	if err != nil {
		return nil, err
	}
	if request == nil {
		return nil, errApprovalRequired(ctx)
	}
	target, err := keys.Model(key)
	if err != nil {
		return nil, err
	}
	stored, err := approval.rounds.snapshot(ctx, request.ID)
	if err != nil {
		return nil, err
	}

	return approval.prepareTarget(ctx, request.ID, &target, input, stored.ReadIdentifier)
}

func (h *recordHandler[T, Input, Result]) apiApproval(ctx context.Context, resource *Resource[T], key string, identifier *string, approvalID string) (*approvedRun, error) {
	approval := bindApproval(h.template, resource)
	switch {
	case approval == nil && approvalID != "":
		return nil, errApprovalNotRequired(ctx)
	case approval == nil:
		return nil, nil
	case approvalID == "":
		return approval.directRun(ctx, &key, identifier)
	}
	if err := checkAction(ctx, resource, h.template); err != nil {
		return nil, err
	}

	return approval.prepareTarget(ctx, approvalID, &key, nil, identifier)
}

// approvalMethods carry a page modal through the request and the approved run.
type approvalMethods struct {
	bound  *boundApproval
	target func(*Context) (any, error)
	place  func(*Action)
	form   func(*Context) ([]Component, error)
	apply  func(*Context, any, map[string]any) (any, error)
	// request records a request for a submission without an approval ID.
	request Method
	// prepare checks the submitted round before the write transaction.
	prepare Method
	// checked loads the locked record inside the transaction and returns the guarded handler.
	checked func(*Context, *approvedRun) (Method, error)
	// run executes a record's approved round with its snapshot. It is nil without a record.
	run func(ctx context.Context, key string, request *ApprovalRequest) error
}

func (m *approvalMethods) submitLabel(directLabel string) anyProp {
	const requestLabel = "filament-actions::approval.actions.request.label"
	if m.bound.definition.authorizeDirectRun.call == nil {
		return NewProp[string](translated(requestLabel))
	}

	return NewProp[string](func(ctx *Context) (string, error) {
		var key string
		if m.target != nil {
			target, err := m.target(ctx)
			if err != nil {
				return "", err
			}
			if target != nil {
				key, err = keys.Model(target)
				if err != nil {
					return "", err
				}
			}
		}
		direct, err := approvalAllows(func() error { return m.bound.checkDirect(ctx, key) })
		if err != nil || direct {
			return localization.Get(ctx, directLabel), err
		}

		return localization.Get(ctx, requestLabel), nil
	})
}

func (h *recordHandler[T, Input, Result]) approvalMethods(resource *Resource[T]) *approvalMethods {
	approval := bindApproval(h.template, resource)
	if approval == nil {
		return nil
	}

	methods := &approvalMethods{
		bound:  approval,
		target: resource.actionSubjectKey,
		apply: func(ctx *Context, record any, data map[string]any) (any, error) {
			method := NewWriteMethod(func(ctx *Context, input Input) (any, error) {
				typed := record.(*T)
				key := resource.key.Value(reflect.ValueOf(typed).Elem()).Interface()

				return pageHandlerResult(h.binding(resource).invoke(ctx.Context, key, "", func(ctx context.Context) (Result, error) { return h.invoke(ctx, typed, input) }))
			})

			return method.call(ctx, data)
		},
		request: NewMethod(func(ctx *Context, input Input) (any, error) {
			key, err := resource.actionSubjectKey(ctx)
			if err != nil {
				return nil, err
			}
			previousID, err := mountedPreviousApproval(ctx, approval, key)
			if err != nil {
				return nil, err
			}
			_, err = requestRecordApproval(ctx.Context, resource, h.template, key, input, mountedReadIdentifier(ctx), previousID)

			return nil, err
		}),
		prepare: NewMethod(func(ctx *Context, input Input) (*approvedRun, error) {
			if err := checkAction(ctx, resource, h.template); err != nil {
				return nil, err
			}
			key, err := resource.actionSubjectKey(ctx)
			if err != nil {
				return nil, err
			}
			target, err := keys.Model(key)
			if err != nil {
				return nil, err
			}

			return approval.prepareMounted(ctx, &target, input)
		}),
		checked: func(ctx *Context, approved *approvedRun) (Method, error) {
			// An approved run targets the approved record, not the page's subject.
			record, err := resource.actionRecord(ctx, *approved.snapshot.Target, h.template, approved.snapshot.ReadIdentifier)
			if err != nil {
				return Method{}, err
			}

			return NewWriteMethod(func(ctx *Context, input Input) (any, error) {
				approvedContext, err := approved.authorize(ctx.Context, &record, input)
				if err != nil {
					return nil, err
				}

				return pageHandlerResult(h.binding(resource).invoke(approvedContext, *approved.snapshot.Target, "", func(ctx context.Context) (Result, error) {
					return h.invoke(ctx, &record, input)
				}))
			}), nil
		},
		run: func(ctx context.Context, key string, request *ApprovalRequest) error {
			snapshot, err := approval.rounds.snapshot(ctx, request.ID)
			if err != nil {
				return err
			}
			raw, err := json.Marshal(snapshot.Input)
			if err != nil {
				return err
			}
			var input Input
			if err := json.Unmarshal(raw, &input); err != nil {
				return err
			}
			_, err = h.RunWithApproval(ctx, resource, key, input, request)

			return err
		},
	}
	if approval.definition.appliedByReviewer {
		h.bindReviewer(resource, approval, methods)
	}

	return methods
}

func (b *boundApproval) prepareMounted(ctx *Context, target *string, input any) (*approvedRun, error) {
	if id, supplied := ctx.mount["approvalId"]; supplied {
		return b.prepareTarget(ctx.Context, id.(string), target, input, mountedReadIdentifier(ctx))
	}
	approved, err := b.directRun(ctx, target, mountedReadIdentifier(ctx))
	if err != nil {
		return nil, err
	}
	record, err := approved.precheck(ctx)
	if err != nil {
		return nil, err
	}
	if condition := b.definition.requiredWhen.call; condition != nil {
		if required, err := condition(ctx, record, input); err != nil || required {
			return nil, err
		}
	}

	return approved, nil
}

func (a *Action) checkApprovalInput(input reflect.Type) {
	if a.approval != nil && a.approval.requiredWhen.input != nil && a.approval.requiredWhen.input != input {
		panic("filament: RequiredWhen must take the handler's input type")
	}
}

func (b *boundApproval) checkInput(ctx context.Context, record, input any) error {
	if condition := b.definition.requiredWhen.call; condition != nil {
		required, err := condition(ctx, record, input)
		if err != nil {
			return err
		}
		if required {
			return errApprovalRequired(ctx)
		}
	}

	return nil
}

func mountedReadIdentifier(ctx *Context) *string {
	value, supplied := ctx.mount["readIdentifier"]
	if !supplied {
		return nil
	}
	text, _ := value.(string)

	return &text
}

// mountedPreviousApproval returns the round a page request revises: previousApprovalId, or else the
// requester's open round for the record, so an earlier approval stops being current. Without a key, nothing.
func mountedPreviousApproval(ctx *Context, approval *boundApproval, key any) (*string, error) {
	value, supplied := ctx.mount["previousApprovalId"]
	if !supplied {
		id, err := approval.openRequest(ctx, key)
		if err != nil || id == "" {
			return nil, err
		}

		return &id, nil
	}
	previous, ok := value.(string)
	if !ok {
		return nil, web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-actions::approval.validation.invalid_previous_id"))
	}

	return &previous, nil
}

func bulkApprovalSnapshot[T, Input any](ctx context.Context, resource *Resource[T], selection *RecordSelection[T], input Input) (approvalSnapshot, error) {
	if selection == nil {
		return approvalSnapshot{}, InvalidSelection("scope")
	}
	if _, err := selection.validate(ctx, resource, selection.request); err != nil {
		return approvalSnapshot{}, err
	}
	mapped, err := approvalInput(ctx, input)
	if err != nil {
		return approvalSnapshot{}, err
	}
	snapshot := approvalSnapshot{Targets: [][2]*string{}, Input: mapped}
	for _, key := range slices.Sorted(maps.Keys(selection.targets)) {
		var identifier *string
		if value := selection.targets[key]; value != "" {
			identifier = &value
		}
		snapshot.Targets = append(snapshot.Targets, [2]*string{&key, identifier})
	}

	return snapshot, nil
}

// RequestApproval records a request to run the action with input.
func (h *inputHandler[Input, Result]) RequestApproval(ctx context.Context, source ActionSource, input Input) (*ApprovalRequest, error) {
	return h.requestApproval(ctx, source, input, nil)
}

// ReviseApproval replaces an unused request for this action.
func (h *inputHandler[Input, Result]) ReviseApproval(ctx context.Context, source ActionSource, input Input, previous *ApprovalRequest) (*ApprovalRequest, error) {
	if previous == nil {
		return nil, errApprovalUnavailable(ctx)
	}

	return h.requestApproval(ctx, source, input, &previous.ID)
}

func (h *inputHandler[Input, Result]) requestApproval(ctx context.Context, source ActionSource, input Input, previousID *string) (*ApprovalRequest, error) {
	approval, err := h.approval(ctx, source)
	if err != nil {
		return nil, err
	}
	mapped, err := approvalInput(ctx, input)
	if err != nil {
		return nil, err
	}

	return approval.request(ctx, approvalSnapshot{Input: mapped}, previousID)
}

// RunWithApproval runs the action once as the original requester of an approved round.
func (h *inputHandler[Input, Result]) RunWithApproval(ctx context.Context, source ActionSource, input Input, request *ApprovalRequest) (Result, error) {
	var result Result
	approval, err := h.approval(ctx, source)
	if err != nil {
		return result, err
	}
	if request == nil {
		return result, errApprovalRequired(ctx)
	}
	approved, err := approval.prepareTarget(ctx, request.ID, nil, input, nil)
	if err != nil {
		return result, err
	}
	err = approved.run(ctx, func(ctx context.Context) error {
		var err error
		result, err = runActionTransaction(ctx, func(ctx context.Context) (Result, error) {
			approvedContext, err := approved.authorize(ctx, nil, input)
			if err != nil {
				var zero Result

				return zero, err
			}

			resource, _ := source.(ResourceReader)

			return h.binding(resource).invoke(approvedContext, nil, "", func(ctx context.Context) (Result, error) {
				return h.invoke(ctx, input)
			})
		})

		return err
	}, func() string { return acceptedOutcome(result) })

	return result, err
}

// AttemptWithApproval claims requestID for an approved run, or returns the stored result.
func (h *inputHandler[Input, Result]) AttemptWithApproval(ctx context.Context, resource ResourceReader, input Input, requestID string, approval *ApprovalRequest) (ActionReceipt, error) {
	if approval == nil || approval.ID == "" {
		return ActionReceipt{}, errApprovalRequired(ctx)
	}

	return h.binding(resource).attempt(ctx, nil, ActionRequest[Input]{ID: requestID, Input: &input}, nil, approval.ID)
}

// FindApproval returns a request for this action by ID without reading it.
func (h *inputHandler[Input, Result]) FindApproval(source ActionSource, id string) *ApprovalRequest {
	return &ApprovalRequest{ID: id, approval: bindKeylessApproval(h.template, source)}
}

func (h *contextHandler[Result]) RequestApproval(ctx context.Context, source ActionSource) (*ApprovalRequest, error) {
	return h.inputHandler.RequestApproval(ctx, source, struct{}{})
}

func (h *contextHandler[Result]) ReviseApproval(ctx context.Context, source ActionSource, previous *ApprovalRequest) (*ApprovalRequest, error) {
	return h.inputHandler.ReviseApproval(ctx, source, struct{}{}, previous)
}

func (h *contextHandler[Result]) RunWithApproval(ctx context.Context, source ActionSource, approval *ApprovalRequest) (Result, error) {
	return h.inputHandler.RunWithApproval(ctx, source, struct{}{}, approval)
}

func (h *contextHandler[Result]) AttemptWithApproval(ctx context.Context, resource ResourceReader, requestID string, approval *ApprovalRequest) (ActionReceipt, error) {
	return h.inputHandler.AttemptWithApproval(ctx, resource, struct{}{}, requestID, approval)
}

// invoke is the only way to the handler. An approval-required handler runs
// only in a context that a round checked inside this write.
func (h *inputHandler[Input, Result]) invoke(ctx context.Context, input Input) (Result, error) {
	if h.template.approval != nil {
		attributed, end, err := checkApprovedRun(ctx, h.template)
		if err != nil {
			var zero Result

			return zero, err
		}
		defer end()
		ctx = attributed
	}

	return h.call(ctx, input)
}

func (h *inputHandler[Input, Result]) approval(ctx context.Context, source ActionSource) (*boundApproval, error) {
	if err := checkAction(ctx, source, h.template); err != nil {
		return nil, err
	}
	approval := bindKeylessApproval(h.template, source)
	if approval == nil {
		return nil, errApprovalNotRequired(ctx)
	}

	return approval, nil
}

func (h *inputHandler[Input, Result]) approvalMethods(source ActionSource) *approvalMethods {
	approval := bindKeylessApproval(h.template, source)
	if approval == nil {
		return nil
	}

	return &approvalMethods{
		bound: approval,
		request: NewMethod(func(ctx *Context, input Input) (any, error) {
			previousID, err := mountedPreviousApproval(ctx, approval, nil)
			if err != nil {
				return nil, err
			}
			_, err = h.requestApproval(ctx.Context, source, input, previousID)

			return nil, err
		}),
		prepare: NewMethod(func(ctx *Context, input Input) (*approvedRun, error) {
			return approval.prepareMounted(ctx, nil, input)
		}),
		checked: func(_ *Context, approved *approvedRun) (Method, error) {
			return NewWriteMethod(func(ctx *Context, input Input) (any, error) {
				approvedContext, err := approved.authorize(ctx.Context, nil, input)
				if err != nil {
					return nil, err
				}
				resource, _ := source.(ResourceReader)

				return pageHandlerResult(h.binding(resource).invoke(approvedContext, nil, "", func(ctx context.Context) (Result, error) {
					return h.invoke(ctx, input)
				}))
			}), nil
		},
	}
}
