package filament

import (
	"cmp"
	"fmt"
	"maps"
	"slices"
)

// Modal presents an independently mounted schema as a dialog or slideover.
type Modal struct {
	key                                                        string
	schema                                                     Prop[*Schema]
	actionForm                                                 *Action
	footer                                                     *Schema
	extraFooterActions                                         []*Action
	submitActionUsing, cancelActionUsing                       func(*Action) *Action
	fill                                                       map[string]map[string]any
	lazy                                                       *bool
	operation, unsavedChangesAlert, keepOpen                   bool
	applyForm                                                  string
	apply                                                      func(*Context, *FormState, any) (any, error)
	slideOver                                                  Prop[bool]
	heading, description, submitActionLabel, cancelActionLabel Prop[string]
}

// NewModal defaults to a centered dialog that closes on successful submission.
func NewModal() *Modal { return &Modal{} }

// Key invalidates existing instances when the value changes. The default is
// the surface name. An explicitly supplied key must not be empty.
func (m *Modal) Key(key string) *Modal {
	if key == "" {
		panic("filament: a surface key cannot be empty")
	}
	m.key = key

	return m
}

// Schema configures the body. A callback reads a copy of the owner's draft.
func (m *Modal) Schema[V []Component | *Schema | func(*Context) ([]Component, error) | func(*Context) (*Schema, error)](schema V) *Modal {
	m.schema = schemaSetting(schema)

	return m
}

// Footer replaces the default controls with a fixed local schema.
func (m *Modal) Footer[V []Component | *Schema](schema V) *Modal {
	m.footer = fixedSchema(schema)

	return m
}

// ExtraFooterActions replaces the actions between the default cancel and submit controls.
func (m *Modal) ExtraFooterActions(actions ...*Action) *Modal {
	m.extraFooterActions = slices.Clone(actions)

	return m
}

// SubmitActionUsing customizes the default submit action. Return nil to remove it.
func (m *Modal) SubmitActionUsing(configure func(*Action) *Action) *Modal {
	m.submitActionUsing = configure

	return m
}

// CancelActionUsing customizes the default cancel action. Return nil to remove it.
func (m *Modal) CancelActionUsing(configure func(*Action) *Action) *Modal {
	m.cancelActionUsing = configure

	return m
}

// Fill overlays browser values at opening, by exact local form key and field path.
func (m *Modal) Fill(forms map[string]map[string]any) *Modal {
	m.fill = maps.Clone(forms)
	for key, fields := range forms {
		m.fill[key] = maps.Clone(fields)
	}

	return m
}

// Lazy overrides the default of preparing body schemas on opening.
func (m *Modal) Lazy(lazy bool) *Modal { m.lazy = &lazy; return m }

// CloseAfterSubmit controls dismissal on success. Pass false to keep the normalized draft.
func (m *Modal) CloseAfterSubmit(close bool) *Modal { m.keepOpen = !close; return m }

// UnsavedChangesAlert asks before discarding dirty drafts, including nested edits.
func (m *Modal) UnsavedChangesAlert(confirm bool) *Modal { m.unsavedChangesAlert = confirm; return m }

// ApplyUsing hands the local form's validated input and result to its immediate
// owner. Return a web.InputError to reject the owner's draft changes.
func (m *Modal) ApplyUsing[T, Result any](form string, apply func(ctx *Context, data T, result any) (Result, error)) *Modal {
	m.applyForm = form
	m.apply = func(ctx *Context, data *FormState, result any) (any, error) {
		var values T
		if err := data.decode(&values); err != nil {
			return nil, fmt.Errorf("filament: the form's state doesn't fit its apply handler's type: %w", err)
		}

		return apply(ctx, values, result)
	}

	return m
}

// SlideOver presents the same dialog at the end edge of the screen.
func (m *Modal) SlideOver[V bool | func(*Context) (bool, error) | Expression[bool]](slideOver V) *Modal {
	m.slideOver = NewProp[bool](slideOver)

	return m
}

// Heading sets the dialog title in the owner's state scope.
func (m *Modal) Heading[V string | func(*Context) (string, error) | Expression[string]](heading V) *Modal {
	m.heading = NewProp[string](heading)

	return m
}

// Description adds supporting text below the heading.
func (m *Modal) Description[V string | func(*Context) (string, error) | Expression[string]](description V) *Modal {
	m.description = NewProp[string](description)

	return m
}

// SubmitActionLabel replaces Confirm or Apply in the default footer.
func (m *Modal) SubmitActionLabel[V string | func(*Context) (string, error) | Expression[string]](label V) *Modal {
	m.submitActionLabel = NewProp[string](label)

	return m
}

// CancelActionLabel replaces Cancel or Close in the default footer.
func (m *Modal) CancelActionLabel[V string | func(*Context) (string, error) | Expression[string]](label V) *Modal {
	m.cancelActionLabel = NewProp[string](label)

	return m
}

func (m *Modal) hasBody() bool {
	return m.actionForm != nil || m.schema.dynamic() || len(m.schema.value.children()) > 0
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

func (m *Modal) defaultLabels() (heading, confirm, cancel string) {
	if m.operation {
		return "Are you sure?", "Confirm", "Cancel"
	}
	if m.applyForm != "" {
		return "Details", "Apply", "Cancel"
	}

	return "Details", "Confirm", "Close"
}

func (m *Modal) footerSchema() *Schema {
	if m.footer != nil {
		return m.footer
	}
	actions := make([]Component, 0, len(m.extraFooterActions)+2)
	add := func(action *Action, configure func(*Action) *Action) {
		key := action.key
		action.modalLabel = key
		if configure != nil {
			configured := configure(action)
			if configured == nil {
				return
			}
			// Keep the local key without mutating a shared replacement action.
			*action = *configured
			action.self = action
			action.key = key
		}
		actions = append(actions, action)
	}
	_, confirm, cancel := m.defaultLabels()
	add(NewAction("cancel").Label(cancel).Close(), m.cancelActionUsing)
	for _, action := range m.extraFooterActions {
		actions = append(actions, action)
	}
	if m.operation || m.applyForm != "" {
		add(NewAction("submit").Label(confirm).Submit(), m.submitActionUsing)
	}

	return NewSchema(actions)
}

func (m *Modal) definition(ctx *Context, name string) (modalDefinition, error) {
	heading, confirm, cancel := m.defaultLabels()
	fallback := func(setting Prop[string], value string) Prop[string] {
		if !setting.dynamic() && setting.value == "" {
			return fixed(value)
		}

		return setting
	}
	props, expressions, err := resolveProps(ctx, map[string]any{
		"heading": fallback(m.heading, heading), "description": MapProp(m.description, textOrNull), "slideOver": m.slideOver,
		"submitActionLabel": fallback(m.submitActionLabel, confirm), "cancelActionLabel": fallback(m.cancelActionLabel, cancel),
	})
	if err != nil {
		return modalDefinition{}, err
	}
	if expressions == nil {
		expressions = map[string]*expressionNode{}
	}
	definition := modalDefinition{
		Key:                 cmp.Or(m.key, name),
		Props:               props,
		Expressions:         expressions,
		ApplyForm:           textOrNull(m.applyForm),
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
		definition.Content, err = m.prepare(ctx, nil)
	}

	return definition, err
}
