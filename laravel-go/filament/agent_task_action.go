package filament

import (
	"context"
	"encoding/json"
	"encoding/json/jsontext"
	"errors"
	"reflect"
	"strings"
	"uuid"

	"go.laravel.com/auth"
	"go.laravel.com/web"
)

type taskActionBinding struct {
	request func(*agentThread, *agentSource, map[string]any) (string, string, error)
	result  func(context.Context, string) (ActionReceipt, error)
}

type taskConfirmation struct {
	Action, Target, Version string
	Input                   json.RawMessage
	// A reviewer applies a proposal, so the task never runs it.
	Proposal bool `json:",omitempty"`
}

func (s *taskSource) registeredAction(name string) registeredAction {
	resource, ok := s.resource.(ResourceReader)
	if !ok || s.record == nil || memoOf(s.ctx).panel.resources[resource.resourceSlug()] != resource {
		return registeredAction{}
	}

	return resource.action(name)
}

func (s *taskSource) resolveAction(name string, raw map[string]any) (registeredAction, error) {
	action := s.registeredAction(name)
	template := action.template
	if action.binding == nil || action.binding.task == nil || !template.retryable || template.subject.set {
		return registeredAction{}, nil
	}
	if action.approvals != nil && action.approvals.place != nil {
		// As on a page, a reviewer-applied action needs its fields and permission to request or run it.
		template = template.snapshot()
		action.approvals.place(template)
	}
	if hidden, err := template.hidden.Resolve(s.ctx); err != nil || hidden {
		return registeredAction{}, err
	}
	if disabled, err := template.disabled.Resolve(s.ctx); err != nil || disabled {
		return registeredAction{}, err
	}
	if template.authorize != nil {
		if allowed, err := approvalAllows(func() error { return template.authorize(s.ctx) }); err != nil || !allowed {
			return registeredAction{}, err
		}
	}
	// Use the fixed form's validation and transforms, never API aliases or callbacks.
	template = template.snapshot()
	template.api = &ActionAPI{}
	if template.inputJSONSchema() == nil || template.checkAPI() != nil {
		return registeredAction{}, nil
	}
	action.template = template
	if template.actionSchema == nil {
		if action.binding.input != reflect.TypeFor[struct{}]() {
			return registeredAction{}, nil
		}

		return action, nil
	}
	state := NewFormState(raw)
	for _, component := range template.actionSchema.value.components {
		field := component.(Field).base()
		here := at(s.ctx, where{path: field.name}, state)
		if field.subject.set {
			return registeredAction{}, nil
		}
		if submitted, err := field.submitted.resolve(here, state); err != nil || !submitted {
			return registeredAction{}, err
		}
		if hidden, err := field.isHidden(here, state); err != nil || hidden {
			return registeredAction{}, err
		}
		if disabled, err := field.isDisabled(here, state); err != nil || disabled {
			return registeredAction{}, err
		}
		if share, _, err := agentFieldAccess(component, here); err != nil || !share {
			return registeredAction{}, err
		}
	}

	return action, nil
}

func (t *agentThread) snapshot(source *agentSource) (string, error) {
	values := map[string]any{}
	for _, key := range t.Choices {
		values[key] = source.values[key]
	}
	var record, identifier string
	if len(t.Task.Actions) > 0 {
		record = recordFingerprint(source.tasks.record.instance)
		var err error
		identifier, err = source.tasks.resource.actionIdentifier(source.tasks.ctx)
		if err != nil {
			return "", err
		}
	}

	return fingerprint([]any{record, identifier, values}), nil
}

func (t *agentThread) requestAction(source *agentSource, name, input string) (string, string, error) {
	if t.Task.Decision == "decline" {
		return "", "declined", nil
	}
	// A record change can hide or disable the action, so the agent reconsiders.
	action, allowed := source.tasks.actions[name]
	if t.Task.proposalResume() {
		// Applying a proposal can hide or disable the action, so only its registration matters.
		action = source.tasks.registeredAction(name)
		allowed = action.binding != nil && action.binding.task != nil
	}
	if !allowed {
		return "", "", ErrStaleRecord
	}
	var raw map[string]any
	decoder := json.NewDecoder(strings.NewReader(input))
	decoder.UseNumber()
	if !jsontext.Value(input).IsValid() || decoder.Decode(&raw) != nil || raw == nil {
		return "", "", errAgentToolUnavailable
	}

	return action.binding.task.request(t, source, raw)
}

func (h *recordHandler[T, Input, Result]) taskBinding(resource *Resource[T]) *taskActionBinding {
	if h.guard == nil {
		return nil
	}

	return &taskActionBinding{
		result: h.binding(resource).result,
		request: func(t *agentThread, source *agentSource, raw map[string]any) (string, string, error) {
			return h.requestTaskAction(resource, t, source, raw)
		},
	}
}

type taskChange[Input any] struct {
	confirmation taskConfirmation
	key          string
	input        Input
	identifier   *string
	approval     *boundApproval
}

func (h *recordHandler[T, Input, Result]) prepareTaskAction(resource *Resource[T], t *agentThread, source *agentSource, raw map[string]any) (*taskChange[Input], error) {
	name := h.template.GetKey()
	if _, allowed := source.tasks.actions[name]; !allowed {
		return nil, ErrStaleRecord
	}
	snapshot, err := t.snapshot(source)
	if err != nil || snapshot != t.Task.Snapshot {
		return nil, cmpError(err, ErrStaleRecord)
	}
	action, err := source.tasks.resolveAction(name, raw)
	if err != nil || action.template == nil {
		return nil, cmpError(err, errAgentToolUnavailable)
	}
	ctx := source.tasks.ctx
	record := source.tasks.record.instance.(*T)
	key, err := resource.recordKey(record)
	if err != nil {
		return nil, err
	}
	title, err := resource.recordTitle(ctx)
	if err != nil {
		return nil, err
	}
	input, err := actionInput[T, Input](ctx, record, action.template, raw)
	if err != nil {
		if _, invalid := errors.AsType[*web.InputError](err); invalid && t.Task.Confirmation != nil {
			return nil, ErrStaleRecord
		}

		return nil, err
	}
	mapped, err := approvalInput(ctx, input)
	if err != nil {
		return nil, err
	}
	encoded, err := json.Marshal(mapped)
	var decoded Input
	if err != nil || json.Unmarshal(encoded, &decoded) != nil || !reflect.DeepEqual(decoded, input) {
		return nil, errAgentToolUnavailable
	}
	change := &taskChange[Input]{key: key, input: input, approval: bindApproval(h.template, resource)}
	if resource.hasReadIdentifier() {
		identifier, err := resource.readIdentifier(ctx, record)
		if err != nil {
			return nil, err
		}
		change.identifier = &identifier
	}
	if bound := change.approval; bound != nil {
		if bound.definition.authorizeDirectRun.call != nil && t.Task.Approval == "" {
			direct, err := approvalAllows(func() error { return bound.direct(ctx, record, key) })
			if err != nil {
				return nil, err
			}
			if condition := bound.definition.requiredWhen.call; direct && condition != nil {
				required, err := condition(ctx, record, input)
				if err != nil {
					return nil, err
				}
				direct = !required
			}
			if direct {
				change.approval = nil
			}
		}
		if change.approval != nil {
			if err := bound.authorizeRequest(ctx, record, key, mapped); err != nil {
				return nil, err
			}
		}
	}
	proposal := change.approval != nil && change.approval.definition.appliedByReviewer
	change.confirmation = taskConfirmation{
		Action: name, Target: title + " #" + key, Input: encoded, Proposal: proposal,
		Version: fingerprint([]any{t.Owner, t.Origin, t.Task.Directory, action.handler, key, snapshot, raw, change.identifier, change.approval != nil}),
	}
	if previous := t.Task.Confirmation; previous != nil && !reflect.DeepEqual(*previous, change.confirmation) {
		return nil, ErrStaleRecord
	}

	return change, nil
}

// reviewTaskAction returns the requester's round decision, "pending", or for an applied proposal how applying it ended.
func reviewTaskAction(ctx context.Context, bound *boundApproval, id string) (string, error) {
	row, err := bound.rounds.get(ctx, id, false)
	if err != nil {
		return "", err
	}
	if owner, err := isRequester(ctx, row); err != nil || !owner || row.Origin != approvalOrigin(ctx) {
		return "", cmpError(err, auth.DenyAsNotFound())
	}
	if row.SupersededAt != nil {
		return "", ErrStaleRecord
	}
	if row.Decision == nil {
		return "pending", nil
	}
	if *row.Decision == "approved" && bound.definition.appliedByReviewer {
		if row.Outcome == nil {
			return "unknown", nil
		}

		return *row.Outcome, nil
	}

	return *row.Decision, nil
}

func (h *recordHandler[T, Input, Result]) requestTaskAction(resource *Resource[T], t *agentThread, source *agentSource, raw map[string]any) (string, string, error) {
	// Applying a proposal changes the record, so report the review without rechecking the record or running anything.
	if t.Task.proposalResume() {
		bound := bindApproval(h.template, resource)
		if bound == nil {
			return "", "", auth.DenyAsNotFound()
		}
		review, err := reviewTaskAction(source.tasks.ctx, bound, t.Task.Approval)
		switch {
		case err != nil:
			return "", "", err
		case review == "pending":
			return "review", "", nil
		}

		return "", review, nil
	}
	change, err := h.prepareTaskAction(resource, t, source, raw)
	if err != nil {
		return "", "", err
	}
	task, ctx := t.Task, source.tasks.ctx
	if task.Confirmation == nil {
		task.Confirmation = &change.confirmation

		return "confirming", "", nil
	}
	if task.Decision != "confirm" && (task.Decision != "resume" || task.Approval == "") {
		return "", "", errAgentToolUnavailable
	}
	check := func(ctx context.Context, record *T, input Input) (func(context.Context) context.Context, error) {
		current, err := t.taskSource(ctx)
		if err != nil {
			return nil, err
		}
		ownership, err := resource.tenantOwnership(current.tasks.ctx)
		if err != nil {
			return nil, err
		}
		if err := ownership.check(current.tasks.ctx, record, true); err != nil {
			return nil, err
		}
		if recordFingerprint(record) != recordFingerprint(current.tasks.record.instance) {
			return nil, ErrStaleRecord
		}
		prepared, err := h.prepareTaskAction(resource, t, current, raw)
		if err != nil {
			return nil, err
		}
		// The result guard received a pointer to the attempted input before the lock.
		if !reflect.DeepEqual(input, prepared.input) {
			return nil, ErrStaleRecord
		}

		return current.tasks.current.as, nil
	}
	if bound := change.approval; bound != nil {
		if task.Approval == "" {
			request, err := runActionTransaction(ctx, func(ctx context.Context) (*ApprovalRequest, error) {
				record, err := resource.actionRecord(ctx, change.key, h.template, change.identifier)
				if err != nil {
					return nil, err
				}
				asRequester, err := check(ctx, &record, change.input)
				if err != nil {
					return nil, err
				}
				identifier := change.identifier
				if change.confirmation.Proposal {
					// A reviewer compares a proposal with the record's current values instead of a read identifier.
					identifier = nil
				}

				return requestRecordApproval(context.WithValue(asRequester(ctx), approvalAgentKey{}, source.agent.advisor.Name()), resource, h.template, change.key, change.input, identifier, nil)
			})
			// As when preparing, input the record no longer accepts, such as a proposal it already matches, is stale.
			if _, invalid := errors.AsType[*web.InputError](err); invalid {
				return "", "", ErrStaleRecord
			}
			if err != nil {
				return "", "", err
			}
			task.Approval = request.ID
		}
		review, err := reviewTaskAction(ctx, bound, task.Approval)
		switch {
		case err != nil:
			return "", "", err
		case review == "pending":
			return "review", "", nil
		case review != "approved" || change.confirmation.Proposal:
			return "", review, nil
		}
	}
	// Persist the ID before crossing the write boundary. Later reads only consult Result.
	id := uuid.NewV7().String()
	task.Operations = append(task.Operations, taskOperation{Action: change.confirmation.Action, RequestID: id, Reserved: true})
	if err := t.saveTask(ctx, "running"); err != nil {
		return "", "", err
	}
	receipt, err := h.checkedBinding(resource, check).attempt(ctx, change.key, ActionRequest[Input]{ID: id, Input: &change.input}, change.identifier, task.Approval)
	if err != nil {
		return "", "", err
	}
	// Bind all subsequent SDK history to result access before releasing the outcome.
	task.Operations[len(task.Operations)-1].Reserved = false

	return "", receipt.Outcome, t.saveTask(ctx, "running")
}
