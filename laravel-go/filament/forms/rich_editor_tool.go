package forms

import (
	"maps"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/str"
)

type toolbarItem[Self any] struct {
	self       Self
	name       string
	icon       filament.Prop[string]
	attributes []filament.Prop[map[string]string]
}

// Name sets the tool name or dropdown label.
func (i *toolbarItem[Self]) Name(name string) Self {
	i.name = name

	return i.self
}

// Icon sets the toolbar icon.
func (i *toolbarItem[Self]) Icon[V string | func(*filament.Context) (string, error) | filament.Expression[string]](icon V) Self {
	i.icon = filament.NewProp[string](icon)

	return i.self
}

// ExtraAttributes replaces the attributes for the toolbar button.
func (i *toolbarItem[Self]) ExtraAttributes[V map[string]string | func(*filament.Context) (map[string]string, error)](attributes V) Self {
	i.attributes = nil

	return i.MergeExtraAttributes(attributes)
}

// MergeExtraAttributes joins classes and replaces other attributes by name.
func (i *toolbarItem[Self]) MergeExtraAttributes[V map[string]string | func(*filament.Context) (map[string]string, error)](attributes V) Self {
	setting := filament.NewProp[map[string]string](attributes)
	if values, fixed := setting.Value(); fixed {
		setting = filament.NewProp[map[string]string](maps.Clone(values))
	}
	i.attributes = append(i.attributes, setting)

	return i.self
}

func (i *toolbarItem[Self]) props(ctx *filament.Context) (map[string]any, error) {
	props := map[string]any{}
	icon, err := i.icon.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if icon != "" {
		props["icon"] = icon
	}
	attributes := map[string]any{}
	for _, setting := range i.attributes {
		values, err := setting.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		for name, value := range values {
			if previous, ok := attributes[name].(string); name == "class" && ok {
				value = previous + " " + value
			}
			attributes[name] = value
			if value == "" {
				attributes[name] = true
			}
		}
	}
	if len(attributes) > 0 {
		props["extraAttributes"] = attributes
	}

	return props, nil
}

// RichEditorTool configures a named command registered in the browser.
type RichEditorTool struct {
	toolbarItem[*RichEditorTool]
	label, iconAlias, activeKey                               filament.Prop[string]
	action                                                    *filament.Prop[string]
	activeOptions                                             filament.Prop[map[string]any]
	toggle, disabledWhenNotActive, activeStyling, hiddenLabel filament.Prop[bool]
}

// NewRichEditorTool creates a tool with a label derived from its name.
func NewRichEditorTool(name string) *RichEditorTool {
	tool := &RichEditorTool{}
	tool.self = tool

	return tool.Name(name).HiddenLabel(true).ActiveStyling(true)
}

// Label sets the accessible label. HTML labels use their plain text.
func (t *RichEditorTool) Label[V string | filament.HTMLString | func(*filament.Context) (string, error) | func(*filament.Context) (filament.HTMLString, error)](label V) *RichEditorTool {
	switch value := any(label).(type) {
	case filament.HTMLString:
		t.label = filament.NewProp[string](value.Plain())
	case func(*filament.Context) (filament.HTMLString, error):
		t.label = filament.NewProp[string](func(ctx *filament.Context) (string, error) {
			text, err := value(ctx)
			return text.Plain(), err
		})
	default:
		t.label = filament.NewProp[string](value)
	}

	return t
}

// IconAlias selects a registered icon alias.
func (t *RichEditorTool) IconAlias[V string | func(*filament.Context) (string, error)](alias V) *RichEditorTool {
	t.iconAlias = filament.NewProp[string](alias)

	return t
}

// Action opens a named modal before running the command.
func (t *RichEditorTool) Action[V string | func(*filament.Context) (string, error)](action V) *RichEditorTool {
	t.action = new(filament.NewProp[string](action))

	return t
}

// ActiveKey checks a different mark or node for active formatting.
func (t *RichEditorTool) ActiveKey[V string | func(*filament.Context) (string, error)](key V) *RichEditorTool {
	t.activeKey = filament.NewProp[string](key)

	return t
}

// ActiveOptions restricts the active check to matching attributes.
func (t *RichEditorTool) ActiveOptions[V map[string]any | func(*filament.Context) (map[string]any, error)](options V) *RichEditorTool {
	t.activeOptions = filament.NewProp[map[string]any](options)

	return t
}

// Toggle exposes the tool's pressed state.
func (t *RichEditorTool) Toggle[V bool | func(*filament.Context) (bool, error)](condition V) *RichEditorTool {
	t.toggle = filament.NewProp[bool](condition)

	return t
}

// DisabledWhenNotActive limits the tool to matching selections.
func (t *RichEditorTool) DisabledWhenNotActive[V bool | func(*filament.Context) (bool, error)](condition V) *RichEditorTool {
	t.disabledWhenNotActive = filament.NewProp[bool](condition)

	return t
}

// ActiveStyling highlights the tool while active.
func (t *RichEditorTool) ActiveStyling[V bool | func(*filament.Context) (bool, error)](condition V) *RichEditorTool {
	t.activeStyling = filament.NewProp[bool](condition)

	return t
}

// HiddenLabel hides the visible label when the tool has an icon.
func (t *RichEditorTool) HiddenLabel[V bool | func(*filament.Context) (bool, error)](condition V) *RichEditorTool {
	t.hiddenLabel = filament.NewProp[bool](condition)

	return t
}

func (t *RichEditorTool) props(ctx *filament.Context) (map[string]any, error) {
	props, err := t.toolbarItem.props(ctx)
	if err != nil {
		return nil, err
	}
	props["name"] = t.name
	label, err := t.label.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if strings.TrimSpace(label) == "" {
		label = str.UpperFirst(strings.ToLower(str.Headline(t.name)))
	}
	props["label"] = label
	for _, item := range []struct {
		name    string
		setting *filament.Prop[string]
	}{
		{"iconAlias", &t.iconAlias}, {"action", t.action}, {"activeKey", &t.activeKey},
	} {
		if item.setting == nil {
			continue
		}
		value, err := item.setting.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if item.name == "action" && value == "" {
			value = t.name
		}
		if value != "" && (item.name != "activeKey" || value != t.name) {
			props[item.name] = value
		}
	}
	options, err := t.activeOptions.Resolve(ctx)
	if err != nil {
		return nil, err
	}
	if len(options) != 0 {
		props["activeOptions"] = options
	}
	for _, flag := range []struct {
		name     string
		setting  filament.Prop[bool]
		fallback bool
	}{
		{"toggle", t.toggle, false},
		{"disabledWhenNotActive", t.disabledWhenNotActive, false},
		{"activeStyling", t.activeStyling, true},
		{"hiddenLabel", t.hiddenLabel, true},
	} {
		value, err := flag.setting.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if value != flag.fallback {
			props[flag.name] = value
		}
	}

	return props, nil
}

// Tools registers additional tools. A plugin may override a tool by name.
func (r *RichEditor) Tools[V []*RichEditorTool | func(*filament.Context) ([]*RichEditorTool, error) | func(*filament.Context) (*RichEditorTool, error)](tools V) *RichEditor {
	if single, ok := any(tools).(func(*filament.Context) (*RichEditorTool, error)); ok {
		return r.Tools(func(ctx *filament.Context) ([]*RichEditorTool, error) {
			tool, err := single(ctx)
			if err != nil || tool == nil {
				return nil, err
			}

			return []*RichEditorTool{tool}, nil
		})
	}
	r.tools = append(r.tools, filament.NewProp[[]*RichEditorTool](tools))

	return r
}

func (r *RichEditor) addTools(ctx *filament.Context, props map[string]any, plugins []RichContentPlugin) error {
	var tools []*RichEditorTool
	for _, registration := range r.tools {
		resolved, err := registration.Resolve(ctx)
		if err != nil {
			return err
		}
		tools = append(tools, resolved...)
	}
	var extensions []string
	for _, plugin := range plugins {
		tools = append(tools, plugin.EditorTools()...)
		extensions = append(extensions, plugin.TipTapJSExtensions()...)
	}
	if len(extensions) > 0 {
		props["extensions"] = extensions
	}
	var names []string
	byName := map[string]*RichEditorTool{}
	for _, tool := range tools {
		if _, exists := byName[tool.name]; !exists {
			names = append(names, tool.name)
		}
		byName[tool.name] = tool
	}
	if len(names) > 0 {
		resolved := make([]map[string]any, len(names))
		for index, name := range names {
			item, err := byName[name].props(ctx)
			if err != nil {
				return err
			}
			resolved[index] = item
		}
		props["tools"] = resolved
	}

	return nil
}
