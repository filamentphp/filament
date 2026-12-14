package filament

import (
	"errors"
	"fmt"
	"maps"
	"slices"
	"strings"

	"go.laravel.com/rate"
)

// Action is a keyed button. Its presentation, operation and modal are independent.
type Action struct {
	ComponentBase[*Action]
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

// NewAction uses its local key as the source of its default label.
func NewAction(key string) *Action {
	action := &Action{label: fixed(defaultLabel(key))}
	action.ComponentBase = NewComponentBase(action)

	return action.Key(key)
}

// Label also supplies the accessible name of an icon button.
func (a *Action) Label[V string | func(*Context) (string, error) | Expression[string]](label V) *Action {
	a.label = NewProp[string](label)
	a.modalLabel = ""

	return a
}

// Icon names the icon shown alongside or instead of the label.
func (a *Action) Icon[V string | func(*Context) (string, error) | Expression[string]](icon V) *Action {
	a.icon = NewProp[string](icon)

	return a
}

// Color sets the action color using a [Color], a callback or a browser expression.
func (a *Action) Color[V Color | func(*Context) (Color, error) | Expression[Color]](color V) *Action {
	setting := NewProp[Color](color)
	a.color = &setting

	return a
}

// WithoutColor restores the default color for this action's context.
func (a *Action) WithoutColor() *Action { a.color = nil; return a }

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
func (a *Action) Arguments(arguments map[string]any) *Action {
	a.options.set("arguments", maps.Clone(arguments))
	if arguments == nil {
		delete(a.options, "arguments")
	}

	return a
}

// Size selects sm, md or lg.
func (a *Action) Size[V textSetting](size V) *Action {
	a.options.set("size", actionChoice[string]{NewProp[string](size), []string{"sm", "md", "lg"}})
	return a
}

// Outlined uses a border instead of a solid background.
func (a *Action) Outlined[V flagSetting](outlined V) *Action {
	a.options.set("outlined", NewProp[bool](outlined))
	return a
}

// IconPosition places the icon before or after the label.
func (a *Action) IconPosition[V textSetting](position V) *Action {
	a.options.set("iconPosition", actionChoice[string]{NewProp[string](position), []string{"before", "after"}})
	return a
}

// LabeledFrom shows the label from the specified breakpoint upwards.
func (a *Action) LabeledFrom[V textSetting](breakpoint V) *Action {
	a.options.set("labeledFrom", actionChoice[string]{NewProp[string](breakpoint), []string{"sm", "md", "lg"}})
	return a
}

// Tooltip supplements the accessible label with a hint.
func (a *Action) Tooltip[V textSetting](tooltip V) *Action {
	a.options.set("tooltip", MapProp(NewProp[string](tooltip), textOrNull))
	return a
}

// Badge displays short status text alongside the label.
func (a *Action) Badge[V textSetting](badge V) *Action {
	a.options.set("badge", MapProp(NewProp[string](badge), textOrNull))
	return a
}

// KeyBindings replaces the keyboard shortcuts for the action.
func (a *Action) KeyBindings(bindings ...string) *Action {
	a.options.set("keyBindings", slices.Clone(bindings))
	if bindings == nil {
		delete(a.options, "keyBindings")
	}

	return a
}

// ExtraAttributes supplies additional attributes from the UI's allowlist.
func (a *Action) ExtraAttributes(attributes map[string]string) *Action {
	a.options.set("extraAttributes", maps.Clone(attributes))
	if attributes == nil {
		delete(a.options, "extraAttributes")
	}

	return a
}

// OpenURLInNewTab targets a new browsing context for URL navigation.
func (a *Action) OpenURLInNewTab[V flagSetting](open V) *Action {
	a.options.set("openUrlInNewTab", NewProp[bool](open))
	return a
}

// PostToURL submits a POST to the same-origin URL instead of following a link.
func (a *Action) PostToURL[V flagSetting](post V) *Action {
	a.options.set("postToUrl", NewProp[bool](post))
	return a
}

// CreateAnother resets the submitted editor except for the listed paths. Pass nil to clear.
func (a *Action) CreateAnother(retain []string) *Action {
	a.options.set("createAnother", slices.Clone(retain))
	if retain == nil {
		delete(a.options, "createAnother")
	}

	return a
}

// Trigger controls whether a dialog action renders its own button. Unlike
// Hidden, disabling the trigger leaves the dialog available to other actions.
func (a *Action) Trigger(enabled bool) *Action {
	a.withoutTrigger = !enabled
	return a
}

// OpenFromURL permits opening the dialog by its absolute key in the action query parameter.
func (a *Action) OpenFromURL[V flagSetting](open V) *Action {
	a.options.set("openFromUrl", NewProp[bool](open))
	return a
}

// SuccessNotificationTitle displays a notification after successful execution.
func (a *Action) SuccessNotificationTitle[V textSetting](title V) *Action {
	a.options.set("successNotificationTitle", MapProp(NewProp[string](title), textOrNull))
	return a
}

// FailureNotificationTitle displays a notification when execution fails.
func (a *Action) FailureNotificationTitle[V textSetting](title V) *Action {
	a.options.set("failureNotificationTitle", MapProp(NewProp[string](title), textOrNull))
	return a
}

// SuccessRedirectURL navigates to a trusted URL after success.
func (a *Action) SuccessRedirectURL[V textSetting](url V) *Action {
	a.options.set("successRedirectUrl", MapProp(NewProp[string](url), textOrNull))
	return a
}

// Dispatch sends a browser event with the action result after success.
func (a *Action) Dispatch[V textSetting](event V) *Action {
	a.options.set("dispatch", MapProp(NewProp[string](event), textOrNull))
	return a
}

// Button restores the default presentation without changing the operation.
func (a *Action) Button() *Action { a.presentation = "button"; return a }

// Link styles the action as a text link, even for server operations.
func (a *Action) Link() *Action { a.presentation = "link"; return a }

// IconButton shows only the icon and requires Icon.
func (a *Action) IconButton() *Action { a.presentation = "icon"; return a }

// Action replaces the operation. Use NewWriteMethod for a draft edit, NewMethod
// for a read, or the zero Method to clear it. A form requires a write.
func (a *Action) Action(handler Method) *Action {
	a.handler, a.url, a.submit, a.close = handler, Prop[string]{}, nil, false

	return a
}

// URL replaces the operation with navigation to a trusted destination.
func (a *Action) URL[V string | func(*Context) (string, error) | Expression[string]](url V) *Action {
	a.Action(Method{})
	a.url = NewProp[string](url)

	return a
}

// Submit targets a local form, or the enclosing surface's primary operation.
func (a *Action) Submit(form ...string) *Action {
	if len(form) > 1 {
		panic("filament: Submit takes at most one local form key")
	}
	a.Action(Method{})
	a.submit = true
	if len(form) == 1 {
		a.submit = form[0]
	}

	return a
}

// Close dismisses the enclosing surface, subject to its discard guard.
func (a *Action) Close() *Action {
	a.Action(Method{})
	a.close = true

	return a
}

// ParentForm selects a local form for a modal footer action. Pass false for
// an independent action or true to inherit the primary form again.
func (a *Action) ParentForm[V bool | string](target V) *Action {
	a.parentForm = parentFormTarget(target)
	return a
}

// RequiresConfirmation controls whether a simple operation opens its modal.
// It never bypasses a schema or removes presentation settings.
func (a *Action) RequiresConfirmation[V bool | func(*Context) (bool, error) | Expression[bool]](required V) *Action {
	condition := NewProp[bool](required)
	a.requiresConfirmation = &condition

	return a
}

// Modal replaces the opening surface without changing the schema or confirmation condition.
func (a *Action) Modal(modal *Modal) *Action { return a.Surface("modal", modal) }

// ModalHeading sets the dialog title in the opening action's scope.
func (a *Action) ModalHeading[V string | func(*Context) (string, error) | Expression[string]](heading V) *Action {
	return a.Modal(a.modalCopy().Heading(heading))
}

// ModalDescription adds supporting text below the heading.
func (a *Action) ModalDescription[V string | func(*Context) (string, error) | Expression[string]](description V) *Action {
	return a.Modal(a.modalCopy().Description(description))
}

// ModalSubmitActionLabel sets the default submit button's label.
func (a *Action) ModalSubmitActionLabel[V string | func(*Context) (string, error) | Expression[string]](label V) *Action {
	return a.Modal(a.modalCopy().SubmitActionLabel(label))
}

// ModalCancelActionLabel sets the default cancel button's label.
func (a *Action) ModalCancelActionLabel[V string | func(*Context) (string, error) | Expression[string]](label V) *Action {
	return a.Modal(a.modalCopy().CancelActionLabel(label))
}

// ExtraModalFooterActions replaces the actions between the default controls.
func (a *Action) ExtraModalFooterActions(actions ...FooterAction) *Action {
	return a.Modal(a.modalCopy().ExtraFooterActions(actions...))
}

// ModalSubmitActionUsing customizes or removes the default submit action.
func (a *Action) ModalSubmitActionUsing(configure func(*Action) *Action) *Action {
	return a.Modal(a.modalCopy().SubmitActionUsing(configure))
}

// ModalCancelActionUsing customizes or removes the default cancel action.
func (a *Action) ModalCancelActionUsing(configure func(*Action) *Action) *Action {
	return a.Modal(a.modalCopy().CancelActionUsing(configure))
}

// SlideOver presents the modal at the end edge of the screen.
func (a *Action) SlideOver[V bool | func(*Context) (bool, error) | Expression[bool]](slideOver V) *Action {
	return a.Modal(a.modalCopy().SlideOver(slideOver))
}

// CancelParentActions discards ancestor drafts on success, through the named
// local action or all ancestors for true. Pass false to clear it.
func (a *Action) CancelParentActions[V bool | string](target V) *Action {
	a.cancelParentActions = parentActionTarget(target)

	return a
}

// CancelParentActionsOnClose applies the same targeting on explicit dismissal instead.
func (a *Action) CancelParentActionsOnClose[V bool | string](target V) *Action {
	a.cancelParentActionsOnClose = parentActionTarget(target)

	return a
}

// Schema sets read-only modal content or a required form for a writing action.
// A typed nil removes the schema without changing FillForm.
func (a *Action) Schema[V []Component | *Schema](schema V) *Action {
	a.actionSchema = nil
	if schema != nil {
		a.actionSchema = fixedSchema(schema)
	}

	return a
}

// FillForm replaces browser bindings or loads initial values through the normal
// form fill pipeline. The callback reads the opening owner's draft.
func (a *Action) FillForm[V map[string]any | func(*Context) (any, error) | func(*Context) (map[string]any, error)](fill V) *Action {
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

	return a
}

// Node selects the shared button renderer.
func (a *Action) Node() Node { return Node{Type: "button"} }

// Methods never exposes a direct route around validation of a required form.
func (a *Action) Methods() map[string]Method {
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
func (a *Action) Render(ctx *Context) (Node, error) {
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
		props["icon"] = MapProp(Prop[string]{value: icon, expr: a.icon.expr, resolved: true}, textOrNull)
	}
	if a.url.dynamic() || a.url.value != "" {
		props["url"] = MapProp(a.url, textOrNull)
	}
	if a.color != nil {
		color, err := resolveColor(ctx, *a.color, "action")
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

func (a *Action) footerForm(primary string) string {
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

func (a *Action) hasOperation() bool {
	return a.handler.call != nil || a.url.dynamic() || a.url.value != "" || a.submit != nil || a.close
}

func (a *Action) opensModal() bool {
	return a.actionSchema != nil || a.surfaces["modal"] != nil || (a.requiresConfirmation != nil && (a.requiresConfirmation.dynamic() || a.requiresConfirmation.value))
}

// A modal can be shared by several actions and concurrent requests.
func (a *Action) modalCopy() *Modal {
	if original := a.surfaces["modal"]; original != nil {
		modal := *original
		modal.options = maps.Clone(original.options)

		return &modal
	}

	return NewModal()
}

func (a *Action) configuredSurfaces() (surfaceSet, error) {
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
	modal := a.modalCopy()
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
			modal.actionForm = a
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
