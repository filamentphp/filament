package filament

import (
	"errors"
	"fmt"
	"maps"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/rate"
)

type actionComponent interface {
	FooterAction
	authorizer() func(*Context) error
	validatesParent() bool
	configuredSurfaces() (surfaceSet, error)
}

type actionBuilder[Self any] interface {
	comparable
	actionComponent
	actionBase() *ActionBase[Self]
}

// ActionBase shares button presentation, execution and modal behaviour.
type ActionBase[Self any] struct {
	ComponentBase[Self]
	newFooter                                       footerBuilder[Self]
	options                                         actionOptions
	authorize, before, after                        func(*Context) error
	limits                                          []rate.Limit
	transaction, validateParent                     bool
	label                                           anyProp
	modalLabel                                      string
	cancelParentActions, cancelParentActionsOnClose any
	icon, url                                       Prop[string]
	color                                           *Prop[Color]
	presentation                                    string
	handler                                         Method
	submit                                          any
	close                                           bool
	parentForm                                      *string
	withoutTrigger                                  bool
	requiresConfirmation                            *Prop[bool]
	actionSchema                                    *Schema
	fill                                            map[string]any
	fillUsing                                       func(*Context) (any, error)
}

// NewActionBase binds an action to its key and the builder for its modal controls.
func NewActionBase[Self actionBuilder[Self]](self Self, key string, newAction func(string) Self) ActionBase[Self] {
	action := ActionBase[Self]{ComponentBase: NewComponentBase(self), label: fixed(defaultLabel(key)), newFooter: footerActions(newAction)}
	action.key = key

	return action
}

// Label also supplies the accessible name of an icon button.
func (a *ActionBase[Self]) Label[V string | func(*Context) (string, error) | Expression[string]](label V) Self {
	a.label = NewProp[string](label)
	a.modalLabel = ""

	return a.self
}

// Icon names the icon shown alongside or instead of the label.
func (a *ActionBase[Self]) Icon[V string | func(*Context) (string, error) | Expression[string]](icon V) Self {
	a.icon = NewProp[string](icon)

	return a.self
}

// Color sets the action color using a [Color], a callback or a browser expression.
func (a *ActionBase[Self]) Color[V Color | func(*Context) (Color, error) | Expression[Color]](color V) Self {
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
	string | func(*Context) (string, error) | Expression[string]
}
type flagSetting interface {
	bool | func(*Context) (bool, error) | Expression[bool]
}

type actionChoice[T ~string] struct {
	Prop[T]
	choices []T
}

func (c actionChoice[T]) resolveProp(ctx *Context) (any, *expressionNode, error) {
	value, err := c.Resolve(ctx)
	if err == nil && !slices.Contains(c.choices, value) {
		return nil, nil, fmt.Errorf("filament: unsupported action setting %q, expected one of %v", value, c.choices)
	}

	return value, c.exprAt(ctx.where.container), err
}

// Arguments supplies untrusted defaults to the browser, not server-side overrides.
func (a *ActionBase[Self]) Arguments(arguments map[string]any) Self {
	a.options.set("arguments", maps.Clone(arguments))
	if arguments == nil {
		delete(a.options, "arguments")
	}

	return a.self
}

// Size selects sm, md or lg.
func (a *ActionBase[Self]) Size[V textSetting](size V) Self {
	a.options.set("size", actionChoice[string]{NewProp[string](size), []string{"sm", "md", "lg"}})
	return a.self
}

// Outlined uses a border instead of a solid background.
func (a *ActionBase[Self]) Outlined[V flagSetting](outlined V) Self {
	a.options.set("outlined", NewProp[bool](outlined))
	return a.self
}

// IconPosition places the icon before or after the label.
func (a *ActionBase[Self]) IconPosition[V textSetting](position V) Self {
	a.options.set("iconPosition", actionChoice[string]{NewProp[string](position), []string{"before", "after"}})
	return a.self
}

// LabeledFrom shows the label from the specified breakpoint upwards.
func (a *ActionBase[Self]) LabeledFrom[V textSetting](breakpoint V) Self {
	a.options.set("labeledFrom", actionChoice[string]{NewProp[string](breakpoint), []string{"sm", "md", "lg"}})
	return a.self
}

// Tooltip supplements the accessible label with a hint.
func (a *ActionBase[Self]) Tooltip[V textSetting](tooltip V) Self {
	a.options.set("tooltip", MapProp(NewProp[string](tooltip), wire.TextOrNull))
	return a.self
}

// Badge displays short status text alongside the label.
func (a *ActionBase[Self]) Badge[V textSetting](badge V) Self {
	a.options.set("badge", MapProp(NewProp[string](badge), wire.TextOrNull))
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

// ExtraAttributes supplies additional attributes from the UI's allowlist.
func (a *ActionBase[Self]) ExtraAttributes(attributes map[string]string) Self {
	a.options.set("extraAttributes", maps.Clone(attributes))
	if attributes == nil {
		delete(a.options, "extraAttributes")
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

// CreateAnother resets the submitted editor except for the listed paths. Pass nil to clear.
func (a *ActionBase[Self]) CreateAnother(retain []string) Self {
	a.options.set("createAnother", slices.Clone(retain))
	if retain == nil {
		delete(a.options, "createAnother")
	}

	return a.self
}

// Trigger controls whether a dialog action renders its own button. Unlike
// Hidden, disabling the trigger leaves the dialog available to other actions.
func (a *ActionBase[Self]) Trigger(enabled bool) Self {
	a.withoutTrigger = !enabled
	return a.self
}

// OpenFromURL permits opening the dialog by its absolute key in the action query parameter.
func (a *ActionBase[Self]) OpenFromURL[V flagSetting](open V) Self {
	a.options.set("openFromUrl", NewProp[bool](open))
	return a.self
}

// SuccessNotificationTitle displays a notification after successful execution.
func (a *ActionBase[Self]) SuccessNotificationTitle[V textSetting](title V) Self {
	a.options.set("successNotificationTitle", MapProp(NewProp[string](title), wire.TextOrNull))
	return a.self
}

// FailureNotificationTitle displays a notification when execution fails.
func (a *ActionBase[Self]) FailureNotificationTitle[V textSetting](title V) Self {
	a.options.set("failureNotificationTitle", MapProp(NewProp[string](title), wire.TextOrNull))
	return a.self
}

// SuccessRedirectURL navigates to a trusted URL after success.
func (a *ActionBase[Self]) SuccessRedirectURL[V textSetting](url V) Self {
	a.options.set("successRedirectUrl", MapProp(NewProp[string](url), wire.TextOrNull))
	return a.self
}

// Dispatch sends a browser event with the action result after success.
func (a *ActionBase[Self]) Dispatch[V textSetting](event V) Self {
	a.options.set("dispatch", MapProp(NewProp[string](event), wire.TextOrNull))
	return a.self
}

// Button restores the default presentation without changing the operation.
func (a *ActionBase[Self]) Button() Self { a.presentation = "button"; return a.self }

// Link styles the action as a text link, even for server operations.
func (a *ActionBase[Self]) Link() Self { a.presentation = "link"; return a.self }

// IconButton shows only the icon and requires Icon.
func (a *ActionBase[Self]) IconButton() Self { a.presentation = "icon"; return a.self }

// Action replaces the operation. Use NewWriteMethod for a draft edit, NewMethod
// for a read, or the zero Method to clear it. A form requires a write.
func (a *ActionBase[Self]) Action(handler Method) Self {
	a.handler, a.url, a.submit, a.close = handler, Prop[string]{}, nil, false

	return a.self
}

// URL replaces the operation with navigation to a trusted destination.
func (a *ActionBase[Self]) URL[V string | func(*Context) (string, error) | Expression[string]](url V) Self {
	a.Action(Method{})
	a.url = NewProp[string](url)

	return a.self
}

// Submit targets a local form, or the enclosing surface's primary operation.
func (a *ActionBase[Self]) Submit(form ...string) Self {
	if len(form) > 1 {
		panic("filament: Submit takes at most one local form key")
	}
	a.Action(Method{})
	a.submit = true
	if len(form) == 1 {
		a.submit = form[0]
	}

	return a.self
}

// Close dismisses the enclosing surface, subject to its discard guard.
func (a *ActionBase[Self]) Close() Self {
	a.Action(Method{})
	a.close = true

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
func (a *ActionBase[Self]) RequiresConfirmation[V bool | func(*Context) (bool, error) | Expression[bool]](required V) Self {
	condition := NewProp[bool](required)
	a.requiresConfirmation = &condition

	return a.self
}

// Modal replaces the opening surface without changing the schema or confirmation condition.
func (a *ActionBase[Self]) Modal(modal Surface) Self { return a.Surface("modal", modal) }

// ModalHeading sets the dialog title in the opening action's scope.
func (a *ActionBase[Self]) ModalHeading[V string | func(*Context) (string, error) | Expression[string]](heading V) Self {
	return a.updateModal().Heading(heading)
}

// ModalDescription adds supporting text below the heading.
func (a *ActionBase[Self]) ModalDescription[V string | func(*Context) (string, error) | Expression[string]](description V) Self {
	return a.updateModal().Description(description)
}

// ModalSubmitActionLabel sets the default submit button's label.
func (a *ActionBase[Self]) ModalSubmitActionLabel[V string | func(*Context) (string, error) | Expression[string]](label V) Self {
	return a.updateModal().SubmitActionLabel(label)
}

// ModalCancelActionLabel sets the default cancel button's label.
func (a *ActionBase[Self]) ModalCancelActionLabel[V string | func(*Context) (string, error) | Expression[string]](label V) Self {
	return a.updateModal().CancelActionLabel(label)
}

// ExtraModalFooterActions replaces the actions between the default controls.
func (a *ActionBase[Self]) ExtraModalFooterActions(actions ...FooterAction) Self {
	return a.updateModal().ExtraFooterActions(actions...)
}

// ModalSubmitActionUsing customizes or removes the default submit action.
func (a *ActionBase[Self]) ModalSubmitActionUsing(configure func(Self) Self) Self {
	return a.updateModal().SubmitActionUsing(configure)
}

// ModalCancelActionUsing customizes or removes the default cancel action.
func (a *ActionBase[Self]) ModalCancelActionUsing(configure func(Self) Self) Self {
	return a.updateModal().CancelActionUsing(configure)
}

// SlideOver presents the modal at the end edge of the screen.
func (a *ActionBase[Self]) SlideOver[V bool | func(*Context) (bool, error) | Expression[bool]](slideOver V) Self {
	return a.updateModal().SlideOver(slideOver)
}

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
// A typed nil removes the schema without changing FillForm.
func (a *ActionBase[Self]) Schema[V []Component | *Schema](schema V) Self {
	a.actionSchema = nil
	if schema != nil {
		a.actionSchema = fixedSchema(schema)
	}

	return a.self
}

// FillForm replaces browser bindings or loads initial values through the normal
// form fill pipeline. The callback reads the opening owner's draft.
func (a *ActionBase[Self]) FillForm[V map[string]any | func(*Context) (any, error) | func(*Context) (map[string]any, error)](fill V) Self {
	a.fill, a.fillUsing = nil, nil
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

// Node selects the shared button renderer.
func (a *ActionBase[Self]) Node() Node { return Node{Type: "button"} }

// Methods never exposes a direct route around validation of a required form.
func (a *ActionBase[Self]) Methods() map[string]Method {
	methods := map[string]Method{}
	if a.validateParent && a.handler.writes && a.opensModal() {
		// The form runs validation before invoking the method, without executing the action.
		methods["validateParentForm"] = Method{writes: true, call: func(*Context, map[string]any) (any, error) { return nil, nil }}
	}
	if a.actionSchema == nil && a.handler.call != nil {
		method := a.handler
		method.call = func(ctx *Context, arguments map[string]any) (any, error) {
			ctx.mount = arguments

			return a.execute(ctx, arguments)
		}
		methods["action"] = method
	}

	return methods
}

// Render prepares presentation separately from the operation descriptor.
func (a *ActionBase[Self]) Render(ctx *Context) (Node, error) {
	icon, err := a.icon.Resolve(ctx)
	if err != nil {
		return Node{}, err
	}
	if a.presentation == "icon" && icon == "" {
		return Node{}, errors.New("filament: an icon button needs an icon")
	}
	props := a.options.props(ctx, a.label, a.disabled)
	if a.presentation != "" {
		props["presentation"] = a.presentation
	}
	if a.icon.dynamic() || icon != "" {
		props["icon"] = MapProp(Prop[string]{value: icon, expr: a.icon.expr, resolved: true}, wire.TextOrNull)
	}
	if a.url.dynamic() || a.url.value != "" {
		props["url"] = MapProp(a.url, wire.TextOrNull)
	}
	if a.color != nil {
		color, err := ColorProp(ctx, *a.color, "action")
		if err != nil {
			return Node{}, err
		}
		props["color"] = color
	}
	if a.actionSchema == nil && a.handler.call != nil {
		operation := map[string]any{"method": "action", "writing": a.handler.writes}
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
	if a.opensModal() {
		props["surface"] = "modal"
		if a.validateParent && a.handler.writes {
			props["validateParentForm"] = true
		}
		if a.withoutTrigger {
			props["trigger"] = false
		}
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
	if a.close {
		props["close"] = true
	}

	return Node{Type: "button", Props: props}, nil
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
	return a.handler.call != nil || a.url.dynamic() || a.url.value != "" || a.submit != nil || a.close
}

func (a *ActionBase[Self]) opensModal() bool {
	return a.actionSchema != nil || a.surfaces["modal"] != nil || (a.requiresConfirmation != nil && (a.requiresConfirmation.dynamic() || a.requiresConfirmation.value))
}

func (a *ActionBase[Self]) actionBase() *ActionBase[Self] { return a }

func (a *ActionBase[Self]) authorizer() func(*Context) error { return a.authorize }

func (a *ActionBase[Self]) validatesParent() bool { return a.validateParent }

func (a *ActionBase[Self]) updateModal() *ModalBase[Self, Self] {
	modal := a.modalCopy()
	a.Modal(modal)

	return modal
}

// A modal can be shared by several actions and concurrent requests.
func (a *ActionBase[Self]) modalCopy() *ModalBase[Self, Self] {
	modal := newModalBase(a.self, a.newFooter)
	if original := a.surfaces["modal"]; original != nil {
		modal.modalSettings = *original
		modal.options = maps.Clone(original.options)
	}

	return &modal
}

func (a *ActionBase[Self]) configuredSurfaces() (surfaceSet, error) {
	if a.key == "" {
		return nil, errors.New("filament: an action needs a key")
	}
	if a.options["createAnother"] != nil && a.submit == nil {
		return nil, errors.New("filament: CreateAnother requires a submit action")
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
	if (a.fill != nil || a.fillUsing != nil) && (a.actionSchema == nil || !a.handler.writes) {
		return nil, errors.New("filament: FillForm requires an action schema and a writing action")
	}
	if !a.opensModal() {
		return a.surfaces, nil
	}
	modal := a.modalCopy().modalBase()
	if a.actionSchema != nil {
		if a.hasOperation() && !a.handler.writes {
			return nil, errors.New("filament: an action form requires a writing action")
		}
		if modal.apply != nil || modal.fill != nil || modal.hasBody() {
			return nil, errors.New("filament: configure the schema, fill and handler on the action or the modal, not both")
		}
		if label, ok := a.label.(Prop[string]); ok && !label.dynamic() && !modal.heading.dynamic() && modal.heading.value == "" {
			modal.heading = label
		}
		if a.handler.writes {
			modal.schema = Prop[*Schema]{}
			modal.actionForm = a.actionSchema
			modal.fillUsing = a.fillUsing
			modal.applyForm = "form"
			modal.apply = func(ctx *Context, data *FormState, _ any) (any, error) {
				return a.execute(ctx, data.All())
			}
			if len(a.fill) > 0 {
				modal.fill = map[string]map[string]any{"form": a.fill}
			}
		} else {
			modal.schema = fixed(a.actionSchema)
		}
	} else {
		modal.operation = a.hasOperation()
		if modal.operation && modal.apply != nil {
			return nil, errors.New("filament: configure the operation on the action or the modal form, not both")
		}
	}
	surfaces := surfaceSet{}
	maps.Copy(surfaces, a.surfaces)
	surfaces["modal"] = modal

	return surfaces, nil
}
