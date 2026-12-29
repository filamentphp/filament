package filament

import (
	"cmp"
	"fmt"
	"maps"
	"slices"

	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// ActionGroupItem is an action or group, such as one in a modal footer or table toolbar.
type ActionGroupItem interface {
	baseComponent
	pageHeaderItem
	footerForm(primary string) string
}

// Modal is the dialog builder shared by schemas.NewModal and Action.Modal.
type Modal struct{ ModalBase[*Modal, *Action] }

// ModalBase shares the presentation, schema and footer of a mounted dialog.
type ModalBase[Self, Button any] struct {
	modalSettings
	self      Self
	newFooter footerBuilder[Button]
}

type modalSettings struct {
	options                                  actionOptions
	alignment                                *Prop[Alignment]
	key                                      string
	schema                                   Prop[*Schema]
	hasActionForm                            bool
	persistsForm                             bool
	saveAction                               *Action
	viewDetails                              func(*Context, *Schema) (*Schema, error)
	actionSubject                            *Subject
	fillUsing                                func(*Context) (any, error)
	fillFromArgument                         string
	footer                                   *Schema
	extraFooterActions                       []ActionGroupItem
	submitButton, cancelButton               func(label string) ActionGroupItem
	fill                                     map[string]map[string]any
	lazy                                     *bool
	operation, unsavedChangesAlert, keepOpen bool
	applyForm                                string
	apply                                    func(*Context, *FormState, any) (any, error)
	defaultSubmitActionLabel                 string
	// Text settings are nil until set, so the defaults apply.
	heading, description, submitActionLabel, cancelActionLabel anyProp
}

// NewModalBase uses newAction to build fresh controls for each footer.
func NewModalBase[Self any, Button actionBuilder[Button]](self Self, newAction func(string) Button) ModalBase[Self, Button] {
	build := footerActions(newAction)
	return ModalBase[Self, Button]{modalSettings: defaultModalSettings(build), self: self, newFooter: build}
}

// NewActionModalBase copies the action's current or default modal for customization.
func NewActionModalBase[Self, Button any](self Self, action *ActionBase[Button]) ModalBase[Self, Button] {
	return actionModalBase(self, action.configuredModal(), action.newFooter)
}

func actionModalBase[Self, Button any](self Self, settings modalSettings, build footerBuilder[Button]) ModalBase[Self, Button] {
	// Modal setters replace other settings but update this map in place.
	settings.options = maps.Clone(settings.options)

	return ModalBase[Self, Button]{modalSettings: settings, self: self, newFooter: build}
}

func defaultModalSettings[Button any](build footerBuilder[Button]) modalSettings {
	return modalSettings{submitButton: build("submit", nil), cancelButton: build("cancel", nil)}
}

func (m *ModalBase[Self, Button]) modalBase() *modalSettings { return &m.modalSettings }

// Key invalidates existing instances when the value changes. The default is
// the surface name. An explicitly supplied key must not be empty.
func (m *ModalBase[Self, Button]) Key(key string) Self {
	if key == "" {
		panic("filament: a surface key cannot be empty")
	}
	m.key = key

	return m.self
}

// Schema configures the body. A callback reads a copy of the owner's draft.
func (m *ModalBase[Self, Button]) Schema[V SchemaContent](schema V) Self {
	m.schema = schemaSetting(schema)

	return m.self
}

// FooterActions replaces the default controls with a fixed local schema.
func (m *ModalBase[Self, Button]) FooterActions[V fixedSchemaContent](schema V) Self {
	m.footer = fixedSchema(schema)

	return m.self
}

// ExtraFooterActions replaces the actions between the default submit and cancel controls.
func (m *ModalBase[Self, Button]) ExtraFooterActions(actions ...ActionGroupItem) Self {
	m.extraFooterActions = slices.Clone(actions)

	return m.self
}

// SubmitAction customizes a fresh default submit action. The callback returns
// the action or a replacement; nil keeps the action it modified. Pass false to
// remove the action, or true to restore the default.
func (m *ModalBase[Self, Button]) SubmitAction[V func(Button) Button | bool](action V) Self {
	m.submitButton = footerButton(m.newFooter, "submit", action)

	return m.self
}

func (m *modalSettings) primarySubmitForGrayTrigger(triggerColor *Prop[Color]) {
	if triggerColor == nil || triggerColor.value != ColorGray {
		return
	}
	build := m.submitButton
	m.submitButton = func(label string) ActionGroupItem {
		button := build(label)
		if action, ok := button.(*Action); ok && action.color == nil {
			action.Color(ColorPrimary)
		}

		return button
	}
}

// CancelAction customizes the default cancel or close action like [ModalBase.SubmitAction].
func (m *ModalBase[Self, Button]) CancelAction[V func(Button) Button | bool](action V) Self {
	m.cancelButton = footerButton(m.newFooter, "cancel", action)

	return m.self
}

// Fill replaces the browser values one local form gets at opening, by its
// exact key and then field path. Other forms keep theirs.
func (m *ModalBase[Self, Button]) Fill(form string, fields map[string]any) Self {
	m.fill = maps.Clone(m.fill)
	if m.fill == nil {
		m.fill = map[string]map[string]any{}
	}
	m.fill[form] = maps.Clone(fields)

	return m.self
}

// Lazy overrides the default of preparing body schemas on opening.
func (m *ModalBase[Self, Button]) Lazy(lazy bool) Self { m.lazy = &lazy; return m.self }

// CloseAfterSubmit controls dismissal on success. Pass false to keep the normalized draft.
func (m *ModalBase[Self, Button]) CloseAfterSubmit(close bool) Self {
	m.keepOpen = !close
	return m.self
}

// UnsavedChangesAlert asks before discarding dirty drafts, including nested edits.
func (m *ModalBase[Self, Button]) UnsavedChangesAlert(confirm bool) Self {
	m.unsavedChangesAlert = confirm
	return m.self
}

// ApplyUsing hands the local form's validated input and result to its immediate
// owner. Return a web.InputError to reject the owner's draft changes.
func (m *ModalBase[Self, Button]) ApplyUsing[T, Result any](form string, apply func(ctx *Context, data T, result any) (Result, error)) Self {
	m.applyForm = form
	m.apply = func(ctx *Context, data *FormState, result any) (any, error) {
		var values T
		if err := data.decode(&values); err != nil {
			return nil, fmt.Errorf("filament: the form's state doesn't fit its apply handler's type: %w", err)
		}

		return apply(ctx, values, result)
	}

	return m.self
}

// SlideOver presents the same dialog at the end edge of the screen.
func (m *ModalBase[Self, Button]) SlideOver[V bool | func(ctx *Context) (bool, error) | Expression[bool]](slideOver V) Self {
	m.options.set("slideOver", NewProp[bool](slideOver))

	return m.self
}

// Width sets the maximum width of the modal.
func (m *ModalBase[Self, Button]) Width[V Width | func(ctx *Context) (Width, error) | Expression[Width]](width V) Self {
	m.options.set("width", actionChoice[Width]{NewProp[Width](width), widths})
	return m.self
}

// Alignment positions the modal heading and controls.
func (m *ModalBase[Self, Button]) Alignment[V Alignment | func(ctx *Context) (Alignment, error) | Expression[Alignment]](alignment V) Self {
	m.alignment = new(NewProp[Alignment](alignment))
	return m.self
}

// SlideOverPosition selects the start or end edge of the screen.
func (m *ModalBase[Self, Button]) SlideOverPosition[V SlideOverPosition | func(ctx *Context) (SlideOverPosition, error) | Expression[SlideOverPosition]](position V) Self {
	m.options.set("slideOverPosition", actionChoice[SlideOverPosition]{NewProp[SlideOverPosition](position), []SlideOverPosition{SlideOverPositionStart, SlideOverPositionEnd}})
	return m.self
}

// StickyHeader keeps the heading visible while scrolling.
func (m *ModalBase[Self, Button]) StickyHeader[V flagSetting](sticky V) Self {
	m.options.set("stickyHeader", NewProp[bool](sticky))
	return m.self
}

// StickyFooter keeps the footer actions visible while scrolling.
func (m *ModalBase[Self, Button]) StickyFooter[V flagSetting](sticky V) Self {
	m.options.set("stickyFooter", NewProp[bool](sticky))
	return m.self
}

// CloseButton shows a dismissal button in the header.
func (m *ModalBase[Self, Button]) CloseButton[V flagSetting](show V) Self {
	m.options.set("closeButton", NewProp[bool](show))
	return m.self
}

// CloseByClickingAway allows clicking outside the dialog to dismiss it.
func (m *ModalBase[Self, Button]) CloseByClickingAway[V flagSetting](close V) Self {
	m.options.set("closeByClickingAway", NewProp[bool](close))
	return m.self
}

// CloseByEscaping allows the Escape key to dismiss the dialog.
func (m *ModalBase[Self, Button]) CloseByEscaping[V flagSetting](close V) Self {
	m.options.set("closeByEscaping", NewProp[bool](close))
	return m.self
}

// Autofocus controls initial focus when opening the dialog.
func (m *ModalBase[Self, Button]) Autofocus[V flagSetting](focus V) Self {
	m.options.set("autofocus", NewProp[bool](focus))
	return m.self
}

// Icon adds an icon to the modal header.
func (m *ModalBase[Self, Button]) Icon[V textSetting](icon V) Self {
	m.options.set("icon", MapProp(NewProp[string](icon), wire.TextOrNull))
	return m.self
}

// Eyebrow adds a short label above the heading.
func (m *ModalBase[Self, Button]) Eyebrow[V textSetting](eyebrow V) Self {
	m.options.set("eyebrow", MapProp(NewProp[string](eyebrow), wire.TextOrNull))

	return m.self
}

// Heading sets the dialog title in the owner's state scope.
func (m *ModalBase[Self, Button]) Heading[V string | func(ctx *Context) (string, error) | Expression[string]](heading V) Self {
	m.heading = NewProp[string](heading)

	return m.self
}

// Description adds supporting text below the heading.
func (m *ModalBase[Self, Button]) Description[V string | func(ctx *Context) (string, error) | Expression[string]](description V) Self {
	m.description = NewProp[string](description)

	return m.self
}

// SubmitActionLabel replaces Confirm or Submit in the default footer.
func (m *ModalBase[Self, Button]) SubmitActionLabel[V string | func(ctx *Context) (string, error) | Expression[string]](label V) Self {
	m.submitActionLabel = NewProp[string](label)

	return m.self
}

// CancelActionLabel replaces Cancel or Close in the default footer.
func (m *ModalBase[Self, Button]) CancelActionLabel[V string | func(ctx *Context) (string, error) | Expression[string]](label V) Self {
	m.cancelActionLabel = NewProp[string](label)

	return m.self
}

func (m *modalSettings) hasBody() bool {
	return m.hasActionForm || m.schema.dynamic() || len(m.schema.value.children()) > 0
}

func parentFormTarget[V bool | string](target V) *string {
	if key, ok := any(target).(string); ok {
		if key == "" {
			panic("filament: a parent form key cannot be empty")
		}

		return &key
	}
	if any(target) == false {
		return new(string)
	}

	return nil
}

type modalDefinition struct {
	Key                 string                     `json:"key"`
	Props               map[string]any             `json:"props"`
	Expressions         map[string]*expressionNode `json:"expressions"`
	ApplyForm           any                        `json:"applyForm"`
	UnsavedChangesAlert bool                       `json:"unsavedChangesAlert"`
	Action              bool                       `json:"action"`
	DefaultFooter       bool                       `json:"defaultFooter"`
	CloseAfterSubmit    bool                       `json:"closeAfterSubmit"`
	Content             *surfaceContent            `json:"content,omitempty"`
}

type footerBuilder[Button any] func(key string, configure func(Button) Button) func(label string) ActionGroupItem

func footerActions[Button actionBuilder[Button]](newAction func(string) Button) footerBuilder[Button] {
	return func(key string, configure func(Button) Button) func(label string) ActionGroupItem {
		return func(label string) ActionGroupItem {
			action := newAction(key)
			base := action.actionBase()
			base.Label(translated(label))
			base.modalLabel = key
			if key == "submit" {
				base.Submit()
			} else {
				base.Close()
			}

			return configureFooterAction(action, configure)
		}
	}
}

func configureFooterAction[Button actionBuilder[Button]](action Button, configure func(Button) Button) Button {
	if configure == nil {
		return action
	}
	base := action.actionBase()
	key := base.key
	configured := cmp.Or(configure(action), action)
	// Keep the local key without mutating a shared replacement action.
	*base = *configured.actionBase()
	base.self, base.owner, base.key = action, action, key

	return action
}

func footerButton[Button any, V func(Button) Button | bool](build footerBuilder[Button], key string, action V) func(label string) ActionGroupItem {
	if any(action) == false {
		return func(string) ActionGroupItem { return nil }
	}
	configure, _ := any(action).(func(Button) Button)

	return build(key, configure)
}

func (m *modalSettings) footerSchema() *Schema {
	if m.footer != nil {
		return m.footer.snapshot()
	}
	actions := make([]Component, 0, len(m.extraFooterActions)+2)
	submit, cancel := m.defaultLabels()
	if m.operation || m.applyForm != "" {
		if action := m.submitButton(submit); action != nil {
			actions = append(actions, action)
		}
	}
	for _, action := range m.extraFooterActions {
		actions = append(actions, action)
	}
	if action := m.cancelButton(cancel); action != nil {
		actions = append(actions, action)
	}

	return NewSchema(actions...)
}

func (m *modalSettings) defaultLabels() (submit, cancel string) {
	switch {
	case m.applyForm != "":
		return "filament-actions::modal.actions.submit.label", "filament-actions::modal.actions.cancel.label"
	case m.operation:
		return "filament-actions::modal.actions.confirm.label", "filament-actions::modal.actions.cancel.label"
	default:
		return "filament-actions::modal.actions.confirm.label", "filament-actions::view.single.modal.actions.close.label"
	}
}

func (m *modalSettings) textSettings(submit anyProp, cancel string, description anyProp) map[string]any {
	return map[string]any{
		"heading": cmp.Or(m.heading, anyProp(NewProp[string](translated("filament::components/modal.details")))), "description": cmp.Or(m.description, description),
		"submitActionLabel": cmp.Or(m.submitActionLabel, submit), "cancelActionLabel": cmp.Or(m.cancelActionLabel, anyProp(NewProp[string](translated(cancel)))),
	}
}

func (m *modalSettings) presentation(ctx *Context) (map[string]any, map[string]*expressionNode, error) {
	submit, cancel := m.defaultLabels()
	var description anyProp = fixed[*string](nil)
	if m.operation {
		description = NewProp[string](translated("filament-actions::modal.confirmation"))
	}
	settings := m.textSettings(NewProp[string](translated(cmp.Or(m.defaultSubmitActionLabel, submit))), cancel, description)
	maps.Copy(settings, m.options)
	if m.alignment != nil {
		alignment, err := AlignmentProp(ctx, *m.alignment)
		if err != nil {
			return nil, nil, err
		}
		settings["alignment"] = alignment
	}
	props, expressions, err := resolveProps(ctx, settings)
	if expressions == nil {
		expressions = map[string]*expressionNode{}
	}

	return props, expressions, err
}

func (m *modalSettings) definition(ctx *Context, name string) (modalDefinition, error) {
	props, expressions, err := m.presentation(ctx)
	if err != nil {
		return modalDefinition{}, err
	}
	definition := modalDefinition{
		Key:                 cmp.Or(m.key, name),
		Props:               props,
		Expressions:         expressions,
		ApplyForm:           wire.TextOrNull(m.applyForm),
		UnsavedChangesAlert: m.unsavedChangesAlert,
		Action:              m.operation,
		DefaultFooter:       m.footer == nil,
		CloseAfterSubmit:    !m.keepOpen,
	}
	lazy := m.hasBody()
	if m.lazy != nil {
		lazy = *m.lazy
	}
	if !lazy {
		definition.Content, err = m.prepare(ctx, name, nil)
	}

	return definition, err
}
