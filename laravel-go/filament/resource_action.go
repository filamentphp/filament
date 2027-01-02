package filament

import (
	"context"
	"errors"
	"fmt"
	"reflect"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
)

// Bind the native model type on a copy, so one definition can be placed on
// different hosts without sharing request state or defaults.
type resourceAction struct {
	source      *Resource[Record]
	definition  *Action
	model       actionRecordSource
	local       bool
	parent      *parentRelationship
	buildPicker func(*Action) (reflect.Type, *fields.RecordSelect)
	using       any
	resultGuard any
	subject     *Subject
	authorize   func(*Context) error
	prepareFor  func(*Context, any, *string, bool) error
	defaults    func(*Context, map[string]any) error
	viewModal   func(*Action, *modalSettings) error
	heading     anyProp
	failure     string
	file        *fileBinding
	picker      *fields.RecordSelect
	// pivotAttributes are the values on the link to the parent that a related create or edit may write.
	pivotAttributes []*Attribute
	// builtIn names the constructor of the built-in operation, for inspection.
	builtIn string
	// ability is the resource authorization the built-in operation checks.
	ability resourceAbility

	// authorizeRecord is a func(context.Context, *T) error that replaces the
	// record's delete access for a delete bulk action.
	authorizeRecord any
}

// resourceAbility is the resource authorization a built-in action checks.
type resourceAbility int

const (
	abilityCreate resourceAbility = iota + 1
	abilityEdit
	abilityDelete
	abilityView
	abilityRelationship
	abilityReplicate
)

func (a *resourceAction) usesParent() bool {
	return a.ability == abilityCreate || a.ability == abilityEdit || a.ability == abilityDelete || a.ability == abilityReplicate
}

// Using replaces a built-in operation without replacing its policy or hooks.
func (a *Action) Using[T any](using func(*Context, *T) error) *Action {
	if a.resourceAction == nil || a.isRegistered != nil || using == nil {
		panic("filament: set Using on the resource action definition with a non-nil callback")
	}
	a.resourceAction.using = using

	return a
}

// WithoutUsing restores the built-in operation.
func (a *Action) WithoutUsing() *Action {
	if a.resourceAction == nil || a.isRegistered != nil {
		panic("filament: set WithoutUsing on the resource action definition")
	}
	a.resourceAction.using = nil

	return a
}

// AuthorizeResultUsing checks each create or delete API attempt and receipt read.
// The record is nil for creation and after deletion.
func (a *Action) AuthorizeResultUsing[T any](guard func(context.Context, *T, ActionRequest[map[string]any]) error) *Action {
	a.checkReceiptSettings()
	if a.resourceAction == nil || (a.resourceAction.ability != abilityCreate && a.resourceAction.ability != abilityDelete) || a.isRegistered != nil {
		panic("filament: set AuthorizeResultUsing on the create or delete action definition")
	}
	a.resourceAction.resultGuard = guard

	return a
}

// Run invokes a registered, built-in record action without its UI.
func (a *Action) Run[T any](ctx context.Context, resource *Resource[T], key any) (bool, error) {
	registered, err := a.registeredResourceAction(resource, key)
	if err != nil {
		return false, err
	}

	return runResourceAction(a.runContext(ctx, registered.template), registered, key, nil, nil)
}

// RunWithReadIdentifier also requires the current record to match a previous read.
func (a *Action) RunWithReadIdentifier[T any](ctx context.Context, resource *Resource[T], key any, identifier string) (bool, error) {
	registered, err := a.registeredResourceAction(resource, key)
	if err != nil {
		return false, err
	}

	return runResourceAction(a.runContext(ctx, registered.template), registered, key, &identifier, nil)
}

// RequestApproval records a request to run a registered, built-in record action on key.
func (a *Action) RequestApproval[T any](ctx context.Context, resource *Resource[T], key any) (*ApprovalRequest, error) {
	return a.requestApproval(ctx, resource, key, nil, nil)
}

// ReviseApproval replaces an unused request for the same record.
func (a *Action) ReviseApproval[T any](ctx context.Context, resource *Resource[T], key any, previous *ApprovalRequest) (*ApprovalRequest, error) {
	if previous == nil {
		return nil, errApprovalUnavailable(ctx)
	}

	return a.requestApproval(ctx, resource, key, nil, &previous.ID)
}

// RequestApprovalWithReadIdentifier also binds the request to a previous read of the record.
func (a *Action) RequestApprovalWithReadIdentifier[T any](ctx context.Context, resource *Resource[T], key any, identifier string) (*ApprovalRequest, error) {
	return a.requestApproval(ctx, resource, key, &identifier, nil)
}

// ReviseApprovalWithReadIdentifier binds the replacement request to a read of the same record.
func (a *Action) ReviseApprovalWithReadIdentifier[T any](ctx context.Context, resource *Resource[T], key any, identifier string, previous *ApprovalRequest) (*ApprovalRequest, error) {
	if previous == nil {
		return nil, errApprovalUnavailable(ctx)
	}

	return a.requestApproval(ctx, resource, key, &identifier, &previous.ID)
}

func (a *Action) requestApproval[T any](ctx context.Context, resource *Resource[T], key any, identifier, previousID *string) (*ApprovalRequest, error) {
	registered, err := a.registeredResourceAction(resource, key)
	if err != nil {
		return nil, err
	}

	return requestRecordApproval(a.runContext(ctx, registered.template), resource, registered.template, key, map[string]any{}, identifier, previousID)
}

// RunWithApproval runs a built-in record action once as the original requester of an approved round.
func (a *Action) RunWithApproval[T any](ctx context.Context, resource *Resource[T], key any, request *ApprovalRequest) (bool, error) {
	registered, err := a.registeredResourceAction(resource, key)
	if err != nil {
		return false, err
	}
	ctx = a.runContext(ctx, registered.template)
	approval := bindApproval(registered.template, resource)
	switch {
	case approval == nil:
		return false, errApprovalNotRequired(ctx)
	case request == nil:
		return false, errApprovalRequired(ctx)
	}
	var target *string
	if key != nil {
		value, err := keys.Model(key)
		if err != nil {
			return false, err
		}
		target = &value
	}
	stored, err := approval.rounds.snapshot(ctx, request.ID)
	if err != nil {
		return false, err
	}
	approved, err := approval.prepareTarget(ctx, request.ID, target, map[string]any{}, stored.ReadIdentifier)
	if err != nil {
		return false, err
	}

	return runResourceAction(ctx, registered, key, stored.ReadIdentifier, approved)
}

// FindApproval returns a request for a built-in record action by ID without reading it.
func (a *Action) FindApproval[T any](resource *Resource[T], id string) *ApprovalRequest {
	template := resource.action(a.GetKey()).template
	if !a.matchesResourceAction(template) {
		return &ApprovalRequest{ID: id}
	}

	request := &ApprovalRequest{ID: id, approval: bindApproval(template, resource)}
	if a.parentRun != nil {
		request.parentKey = a.parentRun.key
	}

	return request
}

func (a *Action) matchesResourceAction(template *Action) bool {
	return template != nil && template.resourceAction != nil && a.resourceAction != nil &&
		(a.parentRun == nil || template.resourceAction.parent != nil) &&
		(template.resourceAction.definition == a.runSource() || a.lookup != nil && a.lookup.template == template)
}

func (a *Action) registeredResourceAction(source ActionSource, key any) (registeredAction, error) {
	registered := source.action(a.GetKey())
	template := registered.template
	if !a.matchesResourceAction(template) || registered.method.call == nil || template.requiresRecordLock != (key != nil) {
		return registeredAction{}, fmt.Errorf("filament: expected a registered record action and key for %q", a.GetKey())
	}

	return registered, nil
}

func runResourceAction(ctx context.Context, registered registeredAction, key any, identifier *string, approved *approvedRun) (bool, error) {
	completed, _, err := runCheckedResourceAction(ctx, registered, key, identifier, approved, nil)

	return completed, err
}

// runCheckedResourceAction also runs check first in the record's transaction and returns the outcome the action reported.
func runCheckedResourceAction(ctx context.Context, registered registeredAction, key any, identifier *string, approved *approvedRun, check func(context.Context) error) (bool, string, error) {
	template := registered.template
	if template.approval != nil && approved == nil {
		var target *string
		if key != nil {
			value, err := keys.Model(key)
			if err != nil {
				return false, "", err
			}
			target = &value
		}
		var err error
		if approved, err = registered.approvals.bound.directRun(ctx, target, identifier); err != nil {
			return false, "", err
		}
	}
	if approved != nil {
		if err := approved.reserve(ctx); err != nil {
			return false, "", err
		}
	}
	reported := ""
	completed, err := template.resourceAction.run(ctx, func(ctx context.Context) (bool, error) {
		if check != nil {
			if err := check(ctx); err != nil {
				return false, err
			}
		}
		here := newContext(ctx, nil)
		here.actionFeedback = &actionOutcome{}
		if err := template.resourceAction.prepareRun(here, key, identifier, approved); err != nil {
			return false, err
		}
		if template.resourceAction.source != nil && template.lookup != nil && template.authorize != nil {
			if err := template.authorize(here); err != nil {
				return false, err
			}
		}
		_, err := template.process(here, registered.method, nil)
		reported = here.actionFeedback.outcome

		return err == nil && reported == "", err
	})
	if approved != nil {
		if settled := approved.finish(ctx, reported, err); settled != nil {
			err = errors.Join(err, settled)
		}
	}

	return completed, reported, err
}

func (a *resourceAction) prepare(ctx *Context, key any, identifier *string) error {
	return a.prepareFor(ctx, key, identifier, false)
}

func (a *resourceAction) run[R any](ctx context.Context, run func(context.Context) (R, error)) (R, error) {
	if a.source != nil {
		return run(ctx)
	}

	return runActionTransaction(ctx, run)
}

func (a *resourceAction) prepareRun(ctx *Context, key any, identifier *string, approved *approvedRun) error {
	if approved == nil {
		return a.prepare(ctx, key, identifier)
	}

	// Database rows may still read the context used to lock the record after prepare returns.
	preparing := *ctx
	if err := a.prepare(&preparing, key, identifier); err != nil {
		return err
	}
	approvedContext, err := approved.authorize(preparing.Context, preparing.subjectInstance(), struct{}{})
	if err != nil {
		return err
	}
	ctx.subject = preparing.subject
	ctx.Context = approvedContext

	return nil
}

func (a *Action) registerResourceAction(source ActionSource) registeredAction {
	if a.api != nil && a.resourceAction.ability != abilityRelationship {
		panic("filament: API requires a shared record handler")
	}
	if a.parentRelationship() != nil {
		panic("filament: configure a registered action's parent on its child resource")
	}
	template := a.snapshot()
	template.resourceAction = new(*a.resourceAction)
	template.resourceAction.definition = a
	resource, ok := source.(ResourceReader)
	if !ok {
		panic("filament: register a record action on a resource")
	}
	if a.resourceAction.usesParent() {
		template.resourceAction.parent = resource.parentForActions()
	}

	return resource.bindRecordAction(template)
}

func (r *modelRecords[T]) bindResourceAction(template *Action, policy func(context.Context, *T) error, handler Method) registeredAction {
	action := template.resourceAction
	host := r.host
	if host != nil && host.source != nil {
		if action.parent != nil || action.using != nil || action.resultGuard != nil || template.approval != nil || template.transaction || template.retryable {
			panic("filament: a source action cannot use model persistence, transactions, receipts or approvals")
		}
		if !host.source.supports(action.ability) {
			panic("filament: the data source does not support this resource action")
		}
		action.source = host.sourceResource()
	}
	if action.parent != nil {
		action.parent = r.bindParent(action.parent)
		action.parent.reauthorize = func(ctx context.Context, key any) error {
			if err := r.authorizeViewAny(ctx); err != nil {
				return err
			}
			fresh, err := r.findModel(ctx, key, true)
			if err != nil {
				return err
			}

			return policy(ctx, &fresh)
		}
	}
	if template.approval != nil {
		template.checkApprovalInput(reflect.TypeFor[struct{}]())
		// Every path to the built-in operation or Using passes through this check.
		call := handler.call
		handler.call = func(ctx *Context, arguments map[string]any) (any, error) {
			attributed, end, err := checkApprovedRun(ctx.Context, template)
			if err != nil {
				return nil, err
			}
			defer end()
			here := *ctx
			here.Context = attributed
			result, err := call(&here, arguments)
			ctx.actionReplacement = here.actionReplacement

			return result, err
		}
	}
	registered := registeredAction{template: template, method: handler}
	if host != nil {
		registered.owner = host
		registered.approvals = host.resourceApprovalMethods(template, handler)
	}
	if action.resultGuard != nil {
		guard, ok := action.resultGuard.(func(context.Context, *T, ActionRequest[map[string]any]) error)
		if !ok || guard == nil {
			panic("filament: AuthorizeResultUsing must match the resource's model type")
		}
		binding := receiptBinding[map[string]any, any]{template: template, resource: host}
		if registered.approvals != nil {
			binding.approval = registered.approvals.bound
		}
		if template.create != nil {
			binding.guard = func(ctx context.Context, request ActionRequest[map[string]any]) (bool, error) {
				return false, guard(ctx, nil, request)
			}
		} else {
			binding.guard = recordReceiptGuard(host, func(ctx context.Context, record *T, request ActionRequest[map[string]any]) error {
				// A deleted target can still replay its scoped receipt. A surviving target must still belong to the parent.
				if action.parent != nil && record != nil {
					if err := action.parent.check(ctx, record, false); err != nil {
						return err
					}
				}

				return guard(ctx, record, request)
			})
		}
		registered.receipts = &receiptMethods{read: binding.apiResult, prepareWrite: binding.prepare}
		if template.create != nil && template.approval == nil {
			registered.receipts.prepare = claimCreateForm(binding)
			registered.receipts.result = binding.methods(nil).result
		}
	}
	if template.requiresRecordLock {
		registered.binding = &recordBinding{required: template.requiresReadIdentifier}
		if host != nil {
			registered.binding.identifier = host.actionIdentifier
		}
	}
	if template.requiresRecordLock || template.isView() {
		action.subject = NewSubject[T]()
		action.subject.resolverType = reflect.TypeFor[T]()
		action.subject.resolve = func(ctx *Context) (any, error) {
			if auth.ID(ctx) == "" {
				return nil, nil
			}
			if action.source != nil {
				if ctx.subject != nil && ctx.subject.resource == host {
					return ctx.subjectInstance(), nil
				}
				key, err := r.actionSubjectKey(ctx)
				if err != nil {
					return nil, nil
				}
				record, err := action.source.findSourceRecord(ctx, key, action.ability != abilityDelete)
				if record == nil {
					return nil, err
				}

				return record, err
			}
			if action.local || action.parent != nil || action.ability == abilityEdit || action.ability == abilityReplicate || action.ability == abilityRelationship || template.isView() {
				if template.isView() && !action.local && (memoOf(ctx).panel.resources[host.slug] != host || !registered.isRegistered(ctx)) {
					return nil, nil
				}
				if allowed, err := resourceAllowed(r.authorizeViewAny(ctx)); err != nil || !allowed {
					return nil, err
				}
				if ctx.subject != nil {
					// A self-link still needs a selected child. Record and table rows have their own scopes.
					if memo := memoOf(ctx); action.parent != nil && memo != nil && ctx.subject == ctx.Value(pageRecordKey{memo.page}) {
						return nil, nil
					}
					if action.parent == nil && host != nil && ctx.subject.resource == host {
						return ctx.subjectInstance(), nil
					}
					key, err := r.actionSubjectKey(ctx)
					if err != nil {
						return nil, nil
					}
					record, err := r.findModel(ctx, key, false)
					if db.IsNotFound(err) {
						return nil, nil
					}

					return &record, err
				}
			}
			if action.parent != nil || host == nil {
				return nil, nil
			}

			return host.resolvePageRecord(ctx)
		}
	}
	action.authorize = func(ctx *Context) error {
		if auth.ID(ctx) == "" {
			return auth.Allow(false)
		}
		if !template.isView() || action.local {
			if err := r.authorizeViewAny(ctx); err != nil {
				return err
			}
			if action.parent != nil {
				var record any
				if template.requiresRecordLock {
					if _, err := r.actionSubjectKey(ctx); err != nil {
						return auth.DenyAsNotFound()
					}
					record = ctx.subjectInstance()
				}
				owner, err := action.parent.checkedOwner(ctx, record, false)
				if err != nil {
					if db.IsNotFound(err) {
						return auth.DenyAsNotFound()
					}

					return err
				}
				// The page or table may share the original subject with other actions.
				ctx.subject = &subjectScope{subjectType: r.resourceModel(), instance: record}
				action.parent.bindScope(ctx, owner)
			}
			if !template.requiresRecordLock && !template.isView() {
				return policy(ctx, nil)
			}
		}
		if _, err := r.actionSubjectKey(ctx); err != nil {
			return auth.Allow(false)
		}
		if template.replicate != nil {
			rememberReplicaSource(ctx)
		}

		return policy(ctx, ctx.subjectInstance().(*T))
	}
	action.prepareFor = func(ctx *Context, key any, identifier *string, apiWrite bool) error {
		if auth.ID(ctx) == "" {
			return auth.ErrUnauthenticated
		}
		if !action.local {
			if err := checkAction(ctx, host, template); err != nil {
				return err
			}
		}
		if err := r.authorizeViewAny(ctx); err != nil {
			return err
		}
		var parent any
		if action.parent != nil {
			var err error
			parent, err = action.parent.resolve(ctx, true)
			if err != nil {
				return err
			}
			if !template.requiresRecordLock {
				ctx.subject = recordContext[T](ctx, nil).subject
				action.parent.bindScope(ctx, parent)
			}
		}
		if action.source != nil {
			if _, err := action.source.sourceContext(ctx); err != nil {
				return err
			}
		}
		if !template.requiresRecordLock {
			if err := policy(ctx, nil); err != nil || !apiWrite || template.authorize == nil {
				return err
			}

			return template.authorize(ctx)
		}
		if template.requiresReadIdentifier && (host == nil || host.version == nil) {
			return errors.New("filament: configure ReadIdentifierUsing on the resource")
		}
		if key == nil {
			var err error
			key, err = r.actionSubjectKey(ctx)
			if err != nil {
				return err
			}
		}
		var record T
		if action.source != nil {
			current, err := action.source.findSourceRecord(ctx, key, action.ability != abilityDelete)
			if err != nil {
				return err
			}
			if current == nil {
				return auth.DenyAsNotFound()
			}
			record = any(*current).(T)
		} else {
			var err error
			record, err = r.findModel(ctx, key, true)
			if err != nil {
				return err
			}
		}
		if action.parent != nil {
			if err := action.parent.member(ctx, action.parent.local(parent), action.parent.childKey(&record), true); err != nil {
				return err
			}
		}
		if apiWrite && action.source == nil {
			// A resource can share reads while the panel still scopes writes to this model.
			ownership, err := scopedOwnership[T](ctx)
			if err != nil {
				return err
			}
			if err := ownership.check(ctx, &record, true); err != nil {
				return err
			}
		}
		if err := policy(ctx, &record); err != nil {
			return err
		}
		if ctx.subject != nil {
			ctx.subject = ctx.subject.parent
		}
		ctx.subject = recordContext(ctx, &record).subject
		if action.parent != nil {
			action.parent.bindScope(ctx, parent)
		}
		if template.replicate != nil {
			rememberReplicaSource(ctx)
		}
		if (apiWrite || action.source != nil) && template.authorize != nil {
			if err := template.authorize(ctx); err != nil {
				return err
			}
		}
		if template.requiresReadIdentifier || identifier != nil {
			return host.checkReadIdentifier(ctx, &record, identifier)
		}

		return nil
	}

	return registered
}

func (r *Resource[T]) resolvePageRecord(ctx *Context) (any, error) {
	if !validResourceRouteKey(r.pageRecordKey(ctx)) {
		return nil, nil
	}
	query, err := r.query(ctx, nil, nil, PaginationModeDefault)
	if err != nil {
		return nil, err
	}
	record, err := query.FromRoute(ctx.Request(), "record")
	if db.IsNotFound(err) {
		return nil, nil
	}

	return &record, err
}

func (r *Resource[T]) pageRecordKey(ctx *Context) string {
	if resource, _ := ctx.ResourcePage(); resource == r && ctx.Request() != nil {
		return ctx.Request().PathValue("record")
	}

	return ""
}

type resourceActionFailure struct{ cause error }

func (e resourceActionFailure) Error() string        { return e.cause.Error() }
func (e resourceActionFailure) Unwrap() error        { return e.cause }
func (e resourceActionFailure) Is(target error) bool { return target == ErrActionFailed }

// isWriteRefusal reports whether err is the database refusing the record's own
// write because of its data, such as a taken unique value.
func (a *resourceAction) isWriteRefusal(err error) bool {
	query, direct := err.(*db.QueryError) //nolint:errorlint // A hook or transaction failure can wrap a rejected query.
	if !direct || a.using != nil {
		return false
	}
	switch query.Failure {
	case db.UniqueViolation, db.ForeignKeyViolation, db.CheckViolation, db.InvalidValue:
		return true
	}

	return false
}

// failWrite reports why the database rejected a write, then fails the action
// with its failure message.
func failWrite(ctx *Context, err error) error {
	laravel.Report(ctx, err)

	return resourceActionFailure{cause: err}
}

// bulkRecordKey marks a context running one record of a bulk action.
type bulkRecordKey struct{}

// surfacesWriteErrors reports whether debug mode lets a write error that
// isn't a refusal fail the request. A bulk action marks the record as failed
// instead.
func surfacesWriteErrors(ctx *Context) bool {
	return config.From(ctx).App.Debug && ctx.Value(bulkRecordKey{}) == nil
}

func (r *Resource[T]) resourceApprovalMethods(template *Action, handler Method) *approvalMethods {
	approval := bindApproval(template, r)
	if approval == nil {
		return nil
	}
	target := func(ctx *Context) (any, error) {
		if !template.requiresRecordLock {
			return nil, nil
		}

		return r.actionSubjectKey(ctx)
	}
	var run func(context.Context, string, *ApprovalRequest) error
	if template.requiresRecordLock {
		run = func(ctx context.Context, key string, request *ApprovalRequest) error {
			completed, err := template.resourceAction.definition.RunWithApproval(ctx, r, key, request)
			if err == nil && !completed {
				return resourceActionFailure{cause: errors.New(localization.Get(ctx, template.resourceAction.failure))}
			}

			return err
		}
	}

	return &approvalMethods{
		bound:  approval,
		target: target,
		run:    run,
		request: NewMethod(func(ctx *Context, _ struct{}) (any, error) {
			key, err := target(ctx)
			if err != nil {
				return nil, err
			}
			previousID, err := mountedPreviousApproval(ctx, approval, key)
			if err != nil {
				return nil, err
			}
			_, err = requestRecordApproval(ctx.Context, r, template, key, map[string]any{}, mountedReadIdentifier(ctx), previousID)

			return nil, err
		}),
		prepare: NewMethod(func(ctx *Context, _ struct{}) (*approvedRun, error) {
			key, err := target(ctx)
			if err != nil {
				return nil, err
			}
			var approvedKey *string
			if key != nil {
				value, err := keys.Model(key)
				if err != nil {
					return nil, err
				}
				approvedKey = &value
			}

			return approval.prepareMounted(ctx, approvedKey, struct{}{})
		}),
		checked: func(ctx *Context, approved *approvedRun) (Method, error) {
			// An approved run targets the approved record, not the page's subject.
			var key any
			if approved.snapshot.Target != nil {
				key = *approved.snapshot.Target
			}
			if err := template.resourceAction.prepareRun(ctx, key, approved.snapshot.ReadIdentifier, approved); err != nil {
				return Method{}, err
			}

			return handler, nil
		},
	}
}
