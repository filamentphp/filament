package filament

import (
	"cmp"
	"errors"
	"fmt"
	"maps"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/auth"
	"go.laravel.com/rate"
)

// Action is the builder shared by actions.NewAction and account page links.
type Action struct {
	ActionBase[*Action]
	registered            bool
	bulkHandler           string
	sort                  Prop[int]
	tenantPage            func(*Panel) *tenantScreen
	userMenuDefault       string
	lookup                *actionLookup
	parentRun             *parentRun
	mutateRecordDataUsing func(*Context, map[string]any) (map[string]any, error)
	linkViewEditToPage    bool
	export                *exportSettings
	imports               *importSettings
	replicate             *replicateSettings
}

type actionLookup struct {
	source     ActionSource
	name       string
	template   *Action
	standalone bool
}

// Retryable enables durable attempts for a registered handler with result authorization.
func (a *Action) Retryable(enabled bool) *Action {
	a.checkReceiptSettings()
	a.retryable = enabled

	return a
}

// IsRetryable reports whether the action opts into durable attempts.
func (a *Action) IsRetryable() bool { return a.retryable }

func (a *Action) checkReceiptSettings() {
	if a.registered {
		panic("filament: configure receipts before registering the action")
	}
}

// Sort orders menu actions. Negative values come before the tenant switcher,
// or with the profile link in the user menu.
func (a *Action) Sort[V int | func(*Context) (int, error)](sort V) *Action {
	a.sort = NewProp[int](sort)

	return a
}

// NewAction uses its local key as the source of its default label.
func NewAction(key string) *Action {
	action := &Action{}
	action.ActionBase = NewActionBase(action, key, NewAction)

	return action
}

// WithoutModal clears the dialog without changing the action's schema, fill,
// operation or confirmation condition.
func (a *Action) WithoutModal() *Action { return a.WithoutSurface("modal") }

// Modal replaces the dialog, or immediately customizes a copy of the current
// or default dialog. Returning nil keeps that copy.
func (a *Action) Modal[V *Modal | func(*Modal) *Modal | func(*Modal)](modal V) *Action {
	return a.configureModal(modal, a.newFooter)
}

func (a *ActionBase[Self]) configureModal[V *Modal | func(*Modal) *Modal | func(*Modal)](modal V, build footerBuilder[*Action]) Self {
	if replacement, ok := any(modal).(*Modal); ok {
		return a.Modal(replacement)
	}

	current := &Modal{}
	current.ModalBase = actionModalBase(current, a.configuredModal(), build)
	switch configure := any(modal).(type) {
	case func(*Modal) *Modal:
		current = cmp.Or(configure(current), current)
	case func(*Modal):
		configure(current)
	}

	return a.Modal(current)
}

type actionComponent interface {
	ActionGroupItem
	pageSubject() *Subject
	bindActionSubject(*Context, string) (*Context, error)
	authorizer() func(*Context) error
	isWriting() bool
	validatesParent() bool
	formToRefresh() any
	formComponentToSave() string
	requiresEnabledOwner() bool
	configuredSurfaces() (surfaceSet, error)
}

type actionBuilder[Self any] interface {
	comparable
	actionComponent
	actionBase() *ActionBase[Self]
}

// ActionBase shares an action's trigger, execution and modal behaviour.
type ActionBase[Self any] struct {
	ComponentBase[Self]
	ActionTriggerBase[Self]
	newFooter                                       footerBuilder[Self]
	authorize, before, after                        func(*Context) error
	limits                                          []rate.Limit
	transaction, validateParent                     bool
	accessTableFilters                              Prop[bool]
	enabledOwnerRequired                            bool
	label                                           anyProp
	modalLabel                                      string
	cancelParentActions, cancelParentActionsOnClose any
	icon, url, page                                 Prop[string]
	dispatch                                        string
	dispatchData                                    map[string]any
	markAsRead, markAsUnread                        bool
	color                                           *Prop[Color]
	handler                                         Method
	isRegistered                                    func(*Context) bool
	recordBinding                                   *recordBinding
	resourceAction                                  *resourceAction
	requiresRecordLock                              bool
	api                                             *ActionAPI
	requiresReadIdentifier                          bool
	retryable                                       bool
	receipts                                        *receiptMethods
	approval                                        *Approval
	approvals                                       *approvalMethods
	submit                                          any
	refreshForm                                     any
	refreshOnly                                     []string
	close                                           bool
	parentForm                                      *string
	hiddenTrigger                                   bool
	requiresConfirmation                            *Prop[bool]
	actionSchema                                    *Prop[*Schema]
	wizard                                          *Wizard
	wizardStart                                     *Prop[int]
	wizardSkippable                                 Prop[bool]
	modifyWizard                                    func(*Wizard) *Wizard
	save                                            *saveSettings
	create                                          *createSettings
	fill                                            map[string]any
	fillUsing                                       func(*Context) (any, error)
	fillFromArgument                                *string
}

// NewActionBase binds an action to its key and the builder for its modal controls.
func NewActionBase[Self actionBuilder[Self]](self Self, key string, newAction func(string) Self) ActionBase[Self] {
	action := ActionBase[Self]{
		ComponentBase: NewComponentBase(self), ActionTriggerBase: ActionTriggerBase[Self]{owner: self},
		label: fixed(defaultLabel(key)), newFooter: footerActions(newAction),
	}
	action.key = key

	return action
}

// Validate rejects layout and state settings inherited from ComponentBase.
func (a *ActionBase[Self]) Validate() error {
	if action, ok := any(a.self).(*Action); ok && action.imports != nil && (a.resourceAction == nil || a.retryable || a.resourceAction.using != nil) {
		return errors.New("filament: an import action requires Importer and cannot use Retryable or Using")
	}

	return a.validateActionSettings()
}

func (c *componentSettings) validateActionSettings() error {
	switch {
	case c.childLayout.configured():
		return errors.New("actions and action groups cannot set Columns, Gap or Dense")
	case c.statePathSet:
		return errors.New("actions and action groups cannot set StatePath")
	case c.afterUpdatedSet:
		return errors.New("actions and action groups cannot register or clear AfterStateUpdated hooks")
	case c.relationship != nil || c.relationshipBinding.hasCondition || c.relationshipBinding.hasPersistence || c.relationshipBinding.relatedModel != nil:
		return errors.New("actions and action groups cannot configure a Relationship")
	}

	return nil
}

// RequiresEnabledOwner makes all methods, including opening a modal,
// unavailable when the action or one of its ancestors is disabled.
func (a *ActionBase[Self]) RequiresEnabledOwner(condition bool) Self {
	a.enabledOwnerRequired = condition

	return a.self
}

// Label also supplies the accessible name of an icon button.
func (a *ActionBase[Self]) Label[V string | func(ctx *Context) (string, error) | Expression[string]](label V) Self {
	a.label = NewProp[string](label)
	a.modalLabel = ""

	return a.self
}

// Icon names the icon shown alongside or instead of the label.
func (a *ActionBase[Self]) Icon[V string | func(ctx *Context) (string, error) | Expression[string]](icon V) Self {
	a.icon = NewProp[string](icon)

	return a.self
}

// Color sets the action color using a [Color], a callback or a browser expression.
func (a *ActionBase[Self]) Color[V Color | func(ctx *Context) (Color, error) | Expression[Color]](color V) Self {
	setting := NewProp[Color](color)
	a.color = &setting

	return a.self
}

// WithoutColor restores the default color for this action's context.
func (a *ActionBase[Self]) WithoutColor() Self { a.color = nil; return a.self }

type actionOptions map[string]any

func (o actionOptions) props(ctx *Context, label anyProp, disabled Prop[bool]) map[string]any {
	props := map[string]any{"label": label}
	maps.Copy(props, o)
	// Opt into the tree's inherited disabled state only when needed.
	if disabled.dynamic() || disabled.value || ctx.where.disabled || len(ctx.where.disabledWhen) > 0 {
		props["disabled"] = false
	}

	return props
}

func (o *actionOptions) set(name string, value any) {
	if *o == nil {
		*o = actionOptions{}
	}
	(*o)[name] = value
}

type textSetting interface {
	string | func(ctx *Context) (string, error) | Expression[string]
}
type flagSetting interface {
	bool | func(ctx *Context) (bool, error) | Expression[bool]
}

type actionChoice[T ~string] struct {
	Prop[T]
	choices []T
}

func (c actionChoice[T]) resolveProp(ctx *Context) (any, *expressionNode, error) {
	unsupported := func(value any) error {
		return fmt.Errorf("filament: unsupported action setting %q, expected one of %v", value, c.choices)
	}

	// Check every result an expression could send to the browser.
	expression := c.exprAt(ctx.where.container)
	if expression != nil {
		if _, err := expression.mapResults(func(value any) (any, error) {
			if text, ok := value.(string); value == nil || ok && slices.Contains(c.choices, T(text)) {
				return value, nil
			}

			return nil, unsupported(value)
		}); err != nil {
			return nil, nil, err
		}
	}

	value, err := c.Resolve(ctx)
	if err == nil && !slices.Contains(c.choices, value) {
		return nil, nil, unsupported(value)
	}

	return value, expression, err
}

// Arguments supplies untrusted defaults to the browser, not server-side overrides.
func (a *ActionBase[Self]) Arguments(arguments map[string]any) Self {
	a.options.set("arguments", maps.Clone(arguments))
	if arguments == nil {
		delete(a.options, "arguments")
	}

	return a.self
}

// KeyBindings replaces the keyboard shortcuts for the action.
func (a *ActionBase[Self]) KeyBindings(bindings ...string) Self {
	a.options.set("keyBindings", slices.Clone(bindings))
	if bindings == nil {
		delete(a.options, "keyBindings")
	}

	return a.self
}

// OpenURLInNewTab targets a new browsing context for URL navigation.
func (a *ActionBase[Self]) OpenURLInNewTab[V flagSetting](open V) Self {
	a.options.set("openUrlInNewTab", NewProp[bool](open))
	return a.self
}

// PostToURL submits a POST to the same-origin URL instead of following a link.
func (a *ActionBase[Self]) PostToURL[V flagSetting](post V) Self {
	a.options.set("postToUrl", NewProp[bool](post))
	return a.self
}

// ResetFormAfterSubmit restores the opening state after success, retaining the
// listed field paths.
func (a *ActionBase[Self]) ResetFormAfterSubmit(retain ...string) Self {
	a.options.set("resetFormAfterSubmit", append([]string{}, retain...))

	return a.self
}

// HiddenTrigger hides only the button, so another action can still open the
// dialog, or a notification button can still run the action.
func (a *ActionBase[Self]) HiddenTrigger(hidden bool) Self {
	a.hiddenTrigger = hidden
	return a.self
}

// OpenFromURL permits opening the dialog by its absolute key in the action query parameter.
func (a *ActionBase[Self]) OpenFromURL[V flagSetting](open V) Self {
	a.options.set("openFromUrl", NewProp[bool](open))
	return a.self
}

// SuccessNotification displays this notification after successful execution, replacing the success notification title.
func (a *ActionBase[Self]) SuccessNotification[V notificationSetting](notification V) Self {
	delete(a.options, "successNotificationTitle")
	a.options.set("successNotification", notificationProp(notification))

	return a.self
}

// FailureNotification displays this notification after failed execution, replacing the failure notification title.
func (a *ActionBase[Self]) FailureNotification[V notificationSetting](notification V) Self {
	delete(a.options, "failureNotificationTitle")
	a.options.set("failureNotification", notificationProp(notification))

	return a.self
}

// SuccessNotificationTitle displays a notification after successful execution.
func (a *ActionBase[Self]) SuccessNotificationTitle[V textSetting](title V) Self {
	delete(a.options, "successNotification")
	a.options.set("successNotificationTitle", MapProp(NewProp[string](title), wire.TextOrNull))

	return a.self
}

// WithoutSuccessNotificationTitle disables the action's success notification.
func (a *ActionBase[Self]) WithoutSuccessNotificationTitle() Self {
	delete(a.options, "successNotificationTitle")
	delete(a.options, "successNotification")

	return a.self
}

// FailureNotificationTitle displays a notification when execution fails.
func (a *ActionBase[Self]) FailureNotificationTitle[V textSetting](title V) Self {
	delete(a.options, "failureNotification")
	a.options.set("failureNotificationTitle", MapProp(NewProp[string](title), wire.TextOrNull))

	return a.self
}

// SuccessRedirectURL navigates to a trusted URL after success.
func (a *ActionBase[Self]) SuccessRedirectURL[V textSetting](url V) Self {
	a.options.set("successRedirectUrl", MapProp(NewProp[string](url), wire.TextOrNull))
	return a.self
}

// WithoutSuccessRedirectURL disables navigation even when the page supplies a default.
func (a *ActionBase[Self]) WithoutSuccessRedirectURL() Self {
	return a.SuccessRedirectURL("")
}

// FailureRedirectURL navigates to a trusted URL after a failure other than invalid input.
func (a *ActionBase[Self]) FailureRedirectURL[V textSetting](url V) Self {
	a.options.set("failureRedirectUrl", MapProp(NewProp[string](url), wire.TextOrNull))
	return a.self
}

// Action replaces the operation. Use NewWriteMethod for a draft edit, NewMethod
// for a read. A form requires a write.
func (a *ActionBase[Self]) Action(handler Method) Self {
	if a.options["bulk"] == true {
		panic("filament: a bulk action must run its registered record handler")
	}
	a.handler, a.url, a.page, a.dispatch, a.submit, a.close = handler, Prop[string]{}, Prop[string]{}, "", nil, false
	if a.isView() {
		// Keep the read-only binding so modal validation rejects operations.
		return a.self
	}
	if a.isRegistered != nil {
		// A replaced operation on a copy no longer reaches the shared handler.
		a.retryable = false
		a.approval = nil
	}
	a.isRegistered = nil
	a.recordBinding = nil
	a.receipts = nil
	a.approvals = nil
	a.resourceAction = nil
	a.requiresRecordLock = false

	return a.self
}

// WithoutAction clears the operation, including navigation, submission, refresh or dismissal.
func (a *ActionBase[Self]) WithoutAction() Self {
	a.refreshForm, a.refreshOnly = nil, nil

	return a.Action(Method{})
}

// URL replaces the operation with navigation to a trusted destination.
func (a *ActionBase[Self]) URL[V string | func(ctx *Context) (string, error) | Expression[string]](url V) Self {
	if a.resourceAction == nil {
		a.replaceNavigation()
	}
	a.page, a.dispatch = Prop[string]{}, ""
	a.url = NewProp[string](url)

	return a.self
}

// Page runs the action with this button's key, or the full key, on the page
// at the URL. Only notification buttons can run page actions.
func (a *ActionBase[Self]) Page[V string | func(ctx *Context) (string, error)](url V) Self {
	a.replaceNavigation()
	a.page = NewProp[string](url)

	return a.self
}

// Dispatch dispatches a browser event on `window`. Only notification buttons
// can dispatch events.
func (a *ActionBase[Self]) Dispatch(event string) Self {
	if event == "" {
		panic("filament: a dispatched event needs a name")
	}
	a.replaceNavigation()
	a.dispatch = event

	return a.self
}

// DispatchData sets the `detail` of the event the button dispatches.
func (a *ActionBase[Self]) DispatchData(data map[string]any) Self {
	a.dispatchData, _ = cloneValue(data).(map[string]any)

	return a.self
}

// MarkAsRead marks a stored notification as read after its button is used.
func (a *ActionBase[Self]) MarkAsRead(condition bool) Self {
	a.markAsRead = condition

	return a.self
}

// MarkAsUnread marks a stored notification as unread after its button is used.
func (a *ActionBase[Self]) MarkAsUnread(condition bool) Self {
	a.markAsUnread = condition

	return a.self
}

// replaceNavigation clears the operation but keeps Close, which a
// notification button combines with where it leads.
func (a *ActionBase[Self]) replaceNavigation() {
	closes := a.close
	a.Action(Method{})
	a.close = closes
}

// Submit submits the enclosing form, or the primary form or opening
// operation in a modal footer.
func (a *ActionBase[Self]) Submit() Self {
	a.Action(Method{})
	a.submit = true

	return a.self
}

// SubmitForm submits the local form with this exact key.
func (a *ActionBase[Self]) SubmitForm(form string) Self {
	a.Action(Method{})
	a.submit = form

	return a.self
}

// SaveFormComponentOnly validates and saves the field or layout with this
// key relative to the enclosing form. Target an entire repeater, not an item.
func (a *ActionBase[Self]) SaveFormComponentOnly(key string) Self {
	if strings.TrimSpace(key) == "" {
		panic("filament: a form component key is required")
	}

	method := NewWriteMethod(func(ctx *Context, _ struct{}) (any, error) {
		if ctx.saveFormComponent == nil {
			return nil, errors.New("filament: saving a form component requires an action inside a form")
		}

		return nil, ctx.saveFormComponent(ctx, key)
	}).SettleUpdates(true)
	method.formComponentToSave = key

	return a.Action(method)
}

// Refresh refreshes the enclosing form or the modal's primary form, on its own
// or after a successful action. Pass state paths to limit the refresh.
func (a *ActionBase[Self]) Refresh(only ...string) Self {
	a.refreshForm, a.refreshOnly = true, slices.Clone(only)

	return a.self
}

// RefreshForm refreshes the protected local form with this exact key.
// Pass state paths to refresh only those fields and their descendants.
func (a *ActionBase[Self]) RefreshForm(form string, only ...string) Self {
	a.refreshForm, a.refreshOnly = form, slices.Clone(only)

	return a.self
}

// Close dismisses the enclosing surface, subject to its discard guard, or
// closes the notification after its button opens a URL, dispatches an event
// or runs a page action.
func (a *ActionBase[Self]) Close() Self {
	url, page, dispatch := a.url, a.page, a.dispatch
	a.Action(Method{})
	a.url, a.page, a.dispatch, a.close = url, page, dispatch, true

	return a.self
}

// ParentForm selects a local form for a modal footer action. Pass false for
// an independent action or true to inherit the primary form again.
func (a *ActionBase[Self]) ParentForm[V bool | string](target V) Self {
	a.parentForm = parentFormTarget(target)
	return a.self
}

// RequiresConfirmation controls whether a simple operation opens its modal.
// It never bypasses a schema or removes presentation settings.
func (a *ActionBase[Self]) RequiresConfirmation[V bool | func(ctx *Context) (bool, error) | Expression[bool]](required V) Self {
	if a.save != nil && a.resourceAction.ability != abilityReplicate {
		panic("filament: create and edit actions always open their form, so they cannot require confirmation")
	}
	condition := NewProp[bool](required)
	a.requiresConfirmation = &condition

	return a.self
}

// Modal replaces the opening surface without changing the schema or confirmation condition.
func (a *ActionBase[Self]) Modal(modal Surface) Self { return a.Surface("modal", modal) }

// CancelParentActions discards ancestor drafts on success, through the named
// local action or all ancestors for true. Pass false to clear it.
func (a *ActionBase[Self]) CancelParentActions[V bool | string](target V) Self {
	a.cancelParentActions = parentActionTarget(target)

	return a.self
}

// CancelParentActionsOnClose applies the same targeting on explicit dismissal instead.
func (a *ActionBase[Self]) CancelParentActionsOnClose[V bool | string](target V) Self {
	a.cancelParentActionsOnClose = parentActionTarget(target)

	return a.self
}

// Schema sets read-only modal content or a required form for a writing action.
// A callback reads the opening owner's draft when the modal mounts.
func (a *ActionBase[Self]) Schema[V SchemaContent](schema V) Self {
	setting := schemaSetting(schema)
	a.actionSchema = &setting
	a.wizard = nil

	return a.self
}

// WithoutSchema removes the modal schema without changing the operation.
func (a *ActionBase[Self]) WithoutSchema() Self {
	a.actionSchema = nil
	a.wizard = nil
	if a.save != nil && a.save.schema != nil {
		a.Schema(a.save.schema())
	}

	return a.self
}

// FillForm replaces browser bindings or loads initial values through the normal
// form fill pipeline. The callback reads the opening owner's draft.
func (a *ActionBase[Self]) FillForm[V map[string]any | func(ctx *Context) (any, error) | func(ctx *Context) (map[string]any, error)](fill V) Self {
	a.WithoutFillForm()
	switch fill := any(fill).(type) {
	case map[string]any:
		a.fill = maps.Clone(fill)
	case func(*Context) (any, error):
		a.fillUsing = fill
	case func(*Context) (map[string]any, error):
		if fill != nil {
			a.fillUsing = func(ctx *Context) (any, error) { return fill(ctx) }
		}
	}

	return a.self
}

// FillFormFromArgument opens the action form with untrusted submitted values
// from a named mount argument. Only editable fields accept these values.
func (a *ActionBase[Self]) FillFormFromArgument(name string) Self {
	if a.save != nil || a.isView() {
		panic("filament: create, edit and view actions load their own record forms and cannot use FillFormFromArgument")
	}
	a.WithoutFillForm()
	a.fillFromArgument = &name

	return a.self
}

// WithoutFillForm clears the fill source without changing the schema.
func (a *ActionBase[Self]) WithoutFillForm() Self {
	a.fill, a.fillUsing, a.fillFromArgument = nil, nil, nil

	return a.self
}

// HasActionSchema distinguishes an explicit form, even an empty one, from a
// confirmation dialog that has no settings to edit.
func (a *Action) HasActionSchema() bool { return a.actionSchema != nil }

// GetActionFormModal resolves a field's embedded action. The boolean reports
// availability; a nil modal on an available action means it needs no dialog.
// Startup checks pass nil for ctx to resolve only fixed declarations.
func (a *Action) GetActionFormModal(ctx *Context) (*Modal, bool, error) {
	if a.validateParent {
		return nil, false, errors.New("filament: an embedded action cannot use ValidateParentForm")
	}
	if ctx != nil {
		if authorize := a.authorizer(); authorize != nil {
			err := authorize(ctx.Clone())
			if _, denied := errors.AsType[*auth.Denial](err); denied {
				return nil, false, nil
			}
			if err != nil {
				return nil, false, err
			}
		}
		for _, setting := range []Prop[bool]{a.hidden, a.disabled} {
			unavailable, err := setting.Resolve(ctx)
			if err != nil || unavailable {
				return nil, false, err
			}
		}
	}
	if !a.HasActionSchema() {
		if a.requiresConfirmation == nil {
			return nil, true, nil
		}
		required, fixed := a.requiresConfirmation.Value()
		if !fixed && ctx != nil {
			var err error
			required, err = a.requiresConfirmation.Resolve(ctx)
			if err != nil {
				return nil, false, err
			}
		}
		if !required {
			return nil, true, nil
		}
		// Use the same submit path without changing the shared action.
		a = new(*a)
		a.actionSchema = new(schemaSetting(NewSchema()))
	}
	if !a.handler.writes {
		return nil, false, errors.New("filament: an embedded action form requires a writing action")
	}
	surfaces, err := a.configuredSurfaces()
	if err != nil {
		return nil, false, err
	}
	settings := surfaces["modal"]
	if settings == nil || !settings.hasActionForm {
		return nil, false, errors.New("filament: an embedded action form requires a modal action")
	}
	modal := &Modal{}
	modal.ModalBase = actionModalBase(modal, *settings, a.newFooter)

	return modal, true, nil
}

// Node selects the shared button renderer.
func (a *ActionBase[Self]) Node() Node { return Node{Type: "button"} }

// Methods never exposes a direct route around validation of a required form.
func (a *ActionBase[Self]) Methods() map[string]Method {
	methods := map[string]Method{}
	if a.resourceAction != nil && (a.url.dynamic() || a.url.value != "") {
		return methods
	}
	if a.receipts != nil {
		methods["actionResult"] = a.receipts.result
	}
	if a.validateParent && a.handler.writes && a.opensModal() {
		// The form runs validation before invoking the method, without executing the action.
		methods["validateParentForm"] = Method{writes: true, call: func(*Context, map[string]any) (any, error) { return nil, nil }}
	}
	if a.actionSchema == nil && a.handler.call != nil {
		method := a.handler
		method.call = func(ctx *Context, arguments map[string]any) (any, error) {
			ctx.mount = arguments
			// Only a modal form supplies validated input to a shared handler.
			if a.isRegistered != nil {
				arguments = map[string]any{}
			}

			return a.execute(ctx, arguments)
		}
		methods["action"] = method
	}

	return methods
}

// Render prepares presentation separately from the operation descriptor.
func (a *ActionBase[Self]) Render(ctx *Context) (Node, error) {
	presentation, err := a.triggerPresentation(ctx)
	if err != nil {
		return Node{}, err
	}
	props := a.options.props(ctx, a.label, a.disabled)
	if a.resourceAction != nil && a.resourceAction.defaults != nil {
		if err := a.resourceAction.defaults(ctx, props); err != nil {
			return Node{}, err
		}
	}
	if a.recordBinding != nil && a.recordBinding.required {
		identifier, err := a.recordBinding.identifier(ctx)
		if err != nil {
			return Node{}, err
		}
		arguments := map[string]any{}
		defaults, _ := props["arguments"].(map[string]any)
		maps.Copy(arguments, defaults)
		arguments["readIdentifier"] = identifier
		props["arguments"] = arguments
	}
	if a.retryable && a.receipts != nil {
		props["retryable"] = true
	}
	maps.Copy(props, presentation)
	if a.url.dynamic() || a.url.value != "" {
		props["url"] = MapProp(a.url, wire.TextOrNull)
	} else if a.actionSchema == nil && a.handler.call != nil {
		operation := map[string]any{"method": "action", "writing": a.handler.writes}
		if a.handler.formComponentToSave != "" {
			operation["savesFormComponent"] = true
		}
		if a.handler.repeaterOperation != "" {
			operation["repeaterOperation"] = a.handler.repeaterOperation
		}
		props["action"] = operation
	} else if a.actionSchema != nil && a.handler.writes {
		// Explicitly withhold the direct method when validation is required.
		props["action"] = nil
	}
	if a.opensModal() || strings.Contains(a.key, ".") {
		props["actionName"] = a.key
	}
	if a.validateParent && a.handler.writes {
		props["validateParentForm"] = true
	}
	// A URL-only action has nothing for another trigger to open or run.
	if a.hiddenTrigger && (a.opensModal() || props["action"] != nil) {
		props["hiddenTrigger"] = true
	}
	if a.opensModal() {
		props["surface"] = "modal"
		modal := a.surfaces["modal"]
		if a.requiresConfirmation != nil && a.hasOperation() && a.actionSchema == nil && (modal == nil || (!modal.hasBody() && modal.apply == nil)) {
			props["requiresConfirmation"] = *a.requiresConfirmation
		}
	}
	if a.modalLabel != "" {
		props["modalLabel"] = a.modalLabel
	}
	if a.cancelParentActions != nil {
		props["cancelParentActions"] = a.cancelParentActions
	}
	if a.cancelParentActionsOnClose != nil {
		props["cancelParentActionsOnClose"] = a.cancelParentActionsOnClose
	}
	if a.submit != nil {
		props["submit"] = a.submit
	}
	if a.refreshForm != nil {
		refresh := map[string]any{"form": a.refreshForm}
		if a.refreshOnly != nil {
			refresh["only"] = a.refreshOnly
		}
		props["refreshForm"] = refresh
	}
	if a.close {
		props["close"] = true
	}

	return Node{Type: "button", Props: props}, nil
}

func (a *ActionBase[Self]) triggerPresentation(ctx *Context) (map[string]any, error) {
	icon, err := a.icon.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	trigger, err := a.resolveTrigger(ctx, false)
	if err != nil {
		return nil, err
	}
	if _, iconButton := trigger.(*IconButton); iconButton && icon == "" {
		return nil, errors.New("filament: an icon button needs an icon")
	}
	props := triggerProps(trigger)
	if a.icon.dynamic() || icon != "" {
		props["icon"] = MapProp(Prop[string]{value: icon, expr: a.icon.expr, resolved: true}, wire.TextOrNull)
	}
	if a.color != nil {
		color, err := ColorProp(ctx, *a.color, "action")
		if err != nil {
			return nil, err
		}
		props["color"] = color
	}

	return props, nil
}

func (a *ActionBase[Self]) footerForm(primary string) string {
	if a.submit != nil || a.close {
		return ""
	}
	if a.parentForm != nil {
		return *a.parentForm
	}

	return primary
}

func parentActionTarget[V bool | string](target V) any {
	switch any(target) {
	case "":
		panic("filament: a parent action key cannot be empty")
	case false:
		return nil
	}

	return target
}

func (a *ActionBase[Self]) hasOperation() bool {
	return a.handler.call != nil || a.url.dynamic() || a.url.value != "" || a.page.dynamic() || a.page.value != "" || a.dispatch != "" || a.submit != nil || a.refreshForm != nil || a.close
}

// A callback or expression may open the dialog, so only a fixed false rules it out.
func (a *ActionBase[Self]) opensFromURL() bool {
	open, ok := a.options["openFromUrl"].(Prop[bool])
	value, fixed := open.Value()

	return ok && (value || !fixed)
}

// isURLAction reports a plain link, with nothing to run or open.
func (a *ActionBase[Self]) isURLAction() bool {
	return (a.url.dynamic() || a.url.value != "") && a.handler.call == nil && len(a.surfaces) == 0 && !a.opensModal()
}

func (a *ActionBase[Self]) formToRefresh() any { return a.refreshForm }

func (a *ActionBase[Self]) formComponentToSave() string { return a.handler.formComponentToSave }

func (a *ActionBase[Self]) opensModal() bool {
	if a.resourceAction != nil && (a.url.dynamic() || a.url.value != "") {
		return false
	}

	return a.isView() || a.actionSchema != nil || a.surfaces["modal"] != nil || a.canRequireConfirmation()
}

func (a *ActionBase[Self]) canRequireConfirmation() bool {
	return a.requiresConfirmation != nil && (a.requiresConfirmation.dynamic() || a.requiresConfirmation.value)
}

func (a *ActionBase[Self]) actionBase() *ActionBase[Self] { return a }

func (a *ActionBase[Self]) isWriting() bool {
	return a.handler.writes || a.submit != nil || a.surfaces["modal"] != nil && a.surfaces["modal"].apply != nil
}

func (a *ActionBase[Self]) pageSubject() *Subject {
	if a.resourceAction != nil {
		return a.resourceAction.subject
	}

	return nil
}

func (a *ActionBase[Self]) authorizer() func(*Context) error {
	if a.resourceAction == nil && a.recordBinding == nil {
		return a.authorize
	}

	return func(ctx *Context) error {
		if (a.recordBinding != nil || a.isView()) && ctx.subject != nil && ctx.subject.explicitConnection {
			return auth.DenyAsNotFound()
		}
		if a.resourceAction != nil {
			if err := a.resourceAction.authorize(ctx); err != nil {
				return err
			}
		}
		if a.authorize != nil {
			return a.authorize(ctx)
		}

		return nil
	}
}

func (a *ActionBase[Self]) validatesParent() bool { return a.validateParent }

func (a *ActionBase[Self]) requiresEnabledOwner() bool { return a.enabledOwnerRequired }

// A modal can be shared by several actions and concurrent requests.
func (a *ActionBase[Self]) configuredModal() modalSettings {
	if configured := a.surfaces["modal"]; configured != nil {
		return *configured
	}

	return defaultModalSettings(a.newFooter)
}

func (a *ActionBase[Self]) modalWithHeading(label anyProp) modalSettings {
	modal := a.configuredModal()
	if modal.heading == nil {
		modal.heading = label
		if a.resourceAction != nil && a.resourceAction.heading != nil {
			modal.heading = a.resourceAction.heading
		}
	}

	return modal
}

func (a *ActionBase[Self]) configuredSurfaces() (surfaceSet, error) {
	if a.save != nil && a.resourceAction == nil {
		return nil, errors.New("filament: use Using to customize how the action saves the record")
	}
	if a.resourceAction != nil && a.resourceAction.authorize == nil {
		return nil, errors.New("filament: provide a model, record or host for the action")
	}
	if a.key == "" {
		return nil, errors.New("filament: an action needs a key")
	}
	if a.refreshForm != nil {
		if a.submit != nil || a.close || a.url.dynamic() || a.url.value != "" {
			return nil, errors.New("filament: RefreshForm cannot be combined with Submit, Close or URL")
		}
		if slices.ContainsFunc(a.refreshOnly, func(path string) bool { return strings.TrimSpace(path) == "" }) {
			return nil, errors.New("filament: RefreshForm requires nonempty state paths")
		}
	}
	if a.page.dynamic() || a.page.value != "" || a.dispatch != "" || len(a.dispatchData) > 0 || a.markAsRead || a.markAsUnread {
		return nil, errors.New("filament: Page, Dispatch, DispatchData, MarkAsRead and MarkAsUnread only work on notification buttons")
	}
	if a.close && (a.url.dynamic() || a.url.value != "") {
		return nil, errors.New("filament: Close cannot be combined with URL outside a notification")
	}
	if a.options["resetFormAfterSubmit"] != nil && a.submit == nil {
		return nil, errors.New("filament: ResetFormAfterSubmit requires a submit action")
	}
	if (a.before != nil || a.after != nil) && a.handler.call == nil {
		return nil, errors.New("filament: Before and After require an action handler")
	}
	if a.validateParent && !a.handler.writes {
		return nil, errors.New("filament: ValidateParentForm requires a writing action")
	}
	if a.cancelParentActions != nil && (a.submit != nil || a.close || a.url.dynamic() || a.url.value != "") {
		return nil, errors.New("filament: only an independent action can cancel parent actions on success")
	}
	if a.schema.dynamic() || len(a.schema.value.children()) > 0 || len(a.slots) > 0 {
		return nil, errors.New("filament: an action cannot contain child components or slots")
	}
	if !a.isView() && (a.fill != nil || a.fillUsing != nil) && (a.actionSchema == nil || !a.handler.writes) {
		return nil, errors.New("filament: FillForm requires an action schema and a writing action")
	}
	if a.fillFromArgument != nil && (strings.TrimSpace(*a.fillFromArgument) == "" || a.actionSchema == nil || !a.handler.writes || a.approvals != nil && a.approvals.form != nil) {
		return nil, errors.New("filament: FillFormFromArgument requires an argument name, an action schema and a writing action")
	}
	if !a.opensModal() {
		if a.resourceAction != nil && (a.url.dynamic() || a.url.value != "") {
			return nil, nil
		}

		return a.surfaces, nil
	}
	if slices.Contains(browserOperations, a.handler.repeaterOperation) {
		return nil, fmt.Errorf("filament: the %s action runs in the browser, so it can't open a modal", a.handler.repeaterOperation)
	}

	modal := a.modalWithHeading(a.label)
	if a.isView() {
		if err := a.resourceAction.viewModal(any(a.self).(*Action), &modal); err != nil {
			return nil, err
		}
	} else if a.actionSchema != nil {
		if a.hasOperation() && !a.handler.writes {
			return nil, errors.New("filament: an action form requires a writing action")
		}
		if modal.apply != nil || modal.fill != nil || modal.hasBody() {
			return nil, errors.New("filament: configure the schema, fill and handler on the action or the modal, not both")
		}
		modal.schema = *a.getActionSchema()
		if a.handler.writes {
			modal.hasActionForm = true
			modal.persistsForm = a.handler.persistsForm
			modal.fillUsing = a.fillUsing
			if a.fillFromArgument != nil {
				modal.lazy = new(true)
				modal.fillFromArgument = *a.fillFromArgument
			}
			modal.applyForm = "form"
			if a.approvals != nil && a.approvals.form != nil {
				modal.hasActionForm = false
				modal.lazy = new(true)
				modal.schema = schemaSetting(a.approvals.form)
			}
			if len(a.fill) > 0 {
				modal.fill = map[string]map[string]any{"form": a.fill}
			}
			if a.save != nil {
				if err := a.saveModal(&modal); err != nil {
					return nil, err
				}
			} else {
				if a.resourceAction != nil && a.resourceAction.picker != nil {
					a.resourceAction.configureRelationshipModal(&modal, a.color)
				}
				modal.apply = func(ctx *Context, data *FormState, _ any) (any, error) {
					return a.execute(ctx, data.All())
				}
			}
		}
	} else {
		modal.operation = a.hasOperation()
		if modal.operation && modal.apply != nil {
			return nil, errors.New("filament: configure the operation on the action or the modal form, not both")
		}
	}
	if a.approvals != nil && modal.submitActionLabel == nil {
		submit, _ := modal.defaultLabels()
		modal.submitActionLabel = a.approvals.submitLabel(cmp.Or(modal.defaultSubmitActionLabel, submit))
	}
	surfaces := surfaceSet{}
	maps.Copy(surfaces, a.surfaces)
	surfaces["modal"] = &modal

	return surfaces, nil
}
