package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"maps"
	"net/http"
	"reflect"
	"regexp"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	"go.laravel.com/web"
)

// Surface is separately mounted content built with schemas.NewModal().
type Surface interface {
	modalBase() *modalSettings
}

// A surface is owned by one component. Its forms have local keys, not paths
// in the owner's schema, and their caches must not be shared with the owner.
type surfaceSet map[string]*modalSettings

var surfaceName = regexp.MustCompile(`^[A-Za-z][A-Za-z0-9_-]*$`)

func validateSurfaceName(name string) {
	if !surfaceName.MatchString(name) {
		panic("filament: invalid surface name")
	}
}

func (s surfaceSet) remove(name string) {
	validateSurfaceName(name)
	delete(s, name)
}

func (s *surfaceSet) set(name string, modal Surface) {
	validateSurfaceName(name)
	if modal == nil || reflect.ValueOf(modal).IsNil() {
		panic("filament: a surface cannot be nil; use WithoutSurface")
	}
	if *s == nil {
		*s = surfaceSet{}
	}
	(*s)[name] = modal.modalBase()
}

func surfacesOf(component Component) (surfaceSet, error) {
	switch owner := component.(type) {
	case actionComponent:
		return owner.configuredSurfaces()
	case formComponent:
		return owner.formBase().surfaces, nil
	case Field:
		if provider, ok := owner.(HasDefaultActions); ok {
			return fieldSurfaces(nil, provider)
		}

		return owner.base().surfaces, nil
	case baseComponent:
		return withProvidedSurfaces(component, owner.componentBase().surfaces)
	}

	return nil, nil
}

// HasDefaultActions supplies default modals based on the current form state.
// A nil context requests only fixed definitions for startup checks.
type HasDefaultActions interface {
	Field
	DefaultActions(*Context) (map[string]Surface, error)
}

func fieldSurfaces(ctx *Context, field HasDefaultActions) (surfaceSet, error) {
	if ctx != nil {
		ctx = ctx.Clone()
	}
	provided, err := field.DefaultActions(ctx)
	if err != nil || len(provided) == 0 {
		return field.base().surfaces, err
	}
	merged := maps.Clone(field.base().surfaces)
	for name, modal := range provided {
		if merged[name] == nil {
			merged.set(name, modal)
		}
	}

	return merged, nil
}

// A component such as a timeline may add surfaces its parts provide, under names of their own.
func withProvidedSurfaces(component Component, surfaces surfaceSet) (surfaceSet, error) {
	provider, ok := component.(interface {
		ProvidedSurfaces() (map[string]Surface, error)
	})
	if !ok {
		return surfaces, nil
	}
	provided, err := provider.ProvidedSurfaces()
	if err != nil || len(provided) == 0 {
		return surfaces, err
	}
	merged := maps.Clone(surfaces)
	for name, modal := range provided {
		if merged[name] != nil {
			return nil, fmt.Errorf("filament: the surface %q is already registered", name)
		}
		merged.set(name, modal)
	}

	return merged, nil
}

func (s surfaceSet) render(ctx *Context) (map[string]modalDefinition, error) {
	if len(s) == 0 {
		return nil, nil
	}
	definitions := make(map[string]modalDefinition, len(s))
	for _, name := range slices.Sorted(maps.Keys(s)) {
		definition, err := s[name].definition(ctx, name)
		if err != nil {
			return nil, err
		}
		definitions[name] = definition
	}

	return definitions, nil
}

type surfaceContent struct {
	Heading           *string                               `json:"heading,omitempty"`
	SubmitActionLabel *string                               `json:"submitActionLabel,omitempty"`
	Schema            []wireNode                            `json:"schema"`
	SchemaLayout      schemaLayout                          `json:"schemaLayout,omitzero"`
	Fill              map[string]map[string]*expressionNode `json:"fill,omitempty"`
}

type footerActionReference struct {
	ComponentBase[*footerActionReference]
	form string
}

func (r *footerActionReference) Node() Node {
	return Node{Type: "footer-action", Props: map[string]any{"form": r.form, "action": r.form + ".modalFooter." + r.key}}
}

func (m *modalSettings) resolve(schema *Schema, owner *Context, mode resolveMode) (*tree, error) {
	if owner != nil && owner.where.tree != nil {
		if index := owner.where.tree.indexOf(owner.where.key); index >= 0 {
			mode.readOnlyRelation = owner.where.tree.entries[index].readOnlyRelation
		}
	}
	body := schema.snapshot()
	if m.viewDetails != nil {
		var err error
		body, err = m.viewDetails(owner, body)
		if err != nil {
			return nil, err
		}
	} else if m.hasActionForm {
		var fillUsing func(*Context) (any, error)
		if m.fillUsing != nil && owner != nil {
			fillUsing = func(*Context) (any, error) {
				here := owner.Clone()
				here.actionFields = schema.children()

				return m.fillUsing(here)
			}
		}
		var form *Form
		if m.saveAction != nil {
			button := *m.saveAction
			button.fillUsing = fillUsing
			form = button.saveForm("form", owner, &m.schema)
		} else {
			form = NewForm("form").Schema(schema).FillUsing(fillUsing)
			if m.actionSubject != nil && owner != nil {
				subject := *m.actionSubject
				subject.resolve = func(*Context) (any, error) { return owner.subjectInstance(), nil }
				form.Subject(&subject)
			}
		}
		form.openingArgument = m.fillFromArgument
		body = NewSchema(form.SubmitAction(false))
	}

	// Leave only references in the footer so each action is resolved, rendered
	// and called exclusively in its form's state and subject scope.
	footer := m.footerSchema()
	bound := map[string][]Component{}
	for index, component := range footer.components {
		action, ok := component.(ActionGroupItem)
		if !ok {
			continue
		}
		key := action.footerForm(m.applyForm)
		if key == "" {
			continue
		}
		bound[key] = append(bound[key], action)
		reference := &footerActionReference{form: key}
		reference.ComponentBase = NewComponentBase(reference)
		if placement := action.componentBase().placement; !placement.hasCallbacks() {
			reference.placement = placement
		}
		footer.components[index] = reference.Key(action.componentBase().key)
	}
	body.components = append(body.components, footerSlot("footer", footer))
	mode.modal = m
	resolved, err := resolveTree(body, nil, mode)
	if err != nil {
		return nil, err
	}
	// A section callback can introduce the first field only after its
	// visibility and subject have resolved. Reuse the authorized projection.
	if mode.live && m.viewDetails != nil && body.subject.value.view != nil && len(resolved.fields()) != 0 {
		body = viewFormSchema(schema, body.subject.value)
		body.components = append(body.components, footerSlot("footer", footer))
		resolved, err = resolveTree(body, nil, mode)
		if err != nil {
			return nil, err
		}
	}

	for _, key := range slices.Sorted(maps.Keys(bound)) {
		index := resolved.indexOf(key)
		if index < 0 && !mode.live && (m.schema.dynamic() || resolved.mayBeDynamic(key)) {
			// Check the fixed actions at startup without calling a dynamic body.
			index = resolved.push(entry{component: NewForm(key), key: key, parent: -1, fromDynamicSchema: true})
		}
		if index < 0 || resolved.entries[index].form() == nil {
			return nil, fmt.Errorf("filament: ParentForm must address a local form: %q", key)
		}
		projected := footerSlot("modalFooter", NewSchema(bound[key]...))
		form := resolved.entries[index].editForm()
		form.schema = form.schema.snapshot()
		form.schema.components = append(form.schema.components, projected)
		// Live trees enter each form separately, but startup has already walked it.
		if !mode.live {
			if err := resolved.walk(NewSchema(projected), levels(key), nil, index, mode); err != nil {
				return nil, err
			}
		}
	}
	if !mode.live && len(bound) > 0 {
		resolved.index()
		if err := resolved.checkFormTargets(resolved, mode); err != nil {
			return nil, err
		}
	}

	return resolved, nil
}

// A footer slot namespaces keys but not state paths.
func footerSlot(name string, schema *Schema) *slot {
	child := &slot{name: name}
	child.ComponentBase = NewComponentBase(child)

	return child.Key(name).Schema(schema)
}

// A form owns the root of its tree. Inside it, browser item keys aren't part
// of the definition of the component that owns a surface.
func (w where) surfaceOwnerKey() string {
	key := w.key
	if key == "" {
		return strings.Join(w.tree.rootKeys, ".")
	}
	for index := w.tree.indexOf(key); index >= 0; index = w.tree.entries[index].parent {
		entry := &w.tree.entries[index]
		if entry.item != "" {
			end := len(entry.key)
			key = key[:end-len(entry.item)] + "*" + key[end:]
		}
	}

	return key
}

func (m *modalSettings) mount(ctx *Context, name string, mount map[string]any) (*Context, *tree, *Schema, error) {
	owner := *ctx
	owner.mount = mount
	schema, err := m.schema.Resolve(&owner)
	if err != nil {
		return nil, nil, nil, err
	}
	local := newContext(withMemo(ctx.Context), nil)
	memo := memoOf(local)
	memo.request = ctx.Request()
	memo.panel = memoOf(ctx).panel
	memo.owner = ctx
	memo.surfacePath = append(slices.Clip(memoOf(ctx).surfacePath), ctx.where.surfaceOwnerKey(), name)
	// A callback can build the whole dialog or its owner, leaving only literal defaults at validation.
	memo.dynamicSurfaceSchema = m.schema.dynamic() || memoOf(ctx).dynamicSurfaceSchema
	if index := ctx.where.tree.indexOf(ctx.where.key); index >= 0 && ctx.where.tree.entries[index].fromDynamicSchema {
		memo.dynamicSurfaceSchema = true
	}
	local.mount = mount
	targets := memoOf(ctx).formTargets
	resolved, err := m.resolve(schema, &owner, resolveMode{live: true, protectsEditors: targets != nil && targets.protectsEditors, ctx: local, state: local.State})
	if err != nil {
		return nil, nil, nil, err
	}
	if len(resolved.fields()) != 0 {
		return nil, nil, nil, errors.New("filament: surface fields must belong to an explicit form")
	}
	if index := resolved.indexOf(m.applyForm); m.apply != nil && (index < 0 || resolved.entries[index].form() == nil) {
		return nil, nil, nil, errors.New("filament: ApplyUsing must address a local form")
	}
	if m.viewDetails != nil {
		for index := range resolved.entries {
			if form := resolved.entries[index].form(); form != nil {
				if !form.isViewForm() {
					return nil, nil, nil, errors.New("filament: a view action cannot contain a separate form")
				}

				return local, resolved, nil, nil
			}
		}
	}
	if m.hasActionForm {
		return local, resolved, nil, nil
	}

	return local, resolved, schema, nil
}

func (m *modalSettings) prepare(ctx *Context, name string, mount map[string]any) (*surfaceContent, error) {
	local, resolved, schema, err := m.mount(ctx, name, mount)
	if err != nil {
		return nil, err
	}
	layout, err := schema.wireLayout(local)
	if err != nil {
		return nil, err
	}
	content := &surfaceContent{SchemaLayout: layout, Fill: map[string]map[string]*expressionNode{}}
	// Only refresh callbacks on mount, without overriding browser expressions.
	if mount != nil {
		owner := *ctx
		owner.mount = mount
		label := func(setting anyProp) (*string, error) {
			prop, ok := setting.(Prop[string])
			if !ok || !prop.hasCallback() || prop.expr != nil {
				return nil, nil
			}
			value, err := prop.Resolve(&owner)

			return &value, err
		}
		if content.Heading, err = label(m.heading); err != nil {
			return nil, err
		}
		if content.SubmitActionLabel, err = label(m.submitActionLabel); err != nil {
			return nil, err
		}
	}
	for _, key := range slices.Sorted(maps.Keys(m.fill)) {
		index := resolved.indexOf(key)
		if index < 0 || resolved.entries[index].form() == nil {
			return nil, fmt.Errorf("filament: Fill must address a local form: %q", key)
		}
		hidden, _, _, err := resolved.hiddenDisabled(local, index, local.State)
		if err != nil {
			return nil, err
		}
		if hidden {
			return nil, fmt.Errorf("filament: Fill cannot address a hidden form: %q", key)
		}
		if len(m.fill[key]) > 0 {
			resolved.revealLazyAncestors(index, nil)
		}
		fields := map[string]*expressionNode{}
		for path, value := range m.fill[key] {
			var node *expressionNode
			if expression, ok := value.(interface{ binding() *expressionNode }); ok {
				node = expression.binding()
			} else {
				node = literal(value)
			}
			if node == nil {
				return nil, fmt.Errorf("filament: missing binding expression for %q", path)
			}
			fields[path] = node.absolute(ctx.where.container)
		}
		content.Fill[key] = fields
	}
	resolved.fillTargets = m.fill
	content.Schema, err = resolved.renderRoots(local, local.State)

	return content, err
}

// Opening a modal checks field editability both before and after applying the bindings.
func (t *tree) checkFill(ctx *Context, fields map[string]any) error {
	for _, path := range slices.Sorted(maps.Keys(fields)) {
		editable := -1
		for _, index := range t.fieldsAt(path) {
			hidden, disabled, _, err := t.hiddenDisabled(ctx, index, ctx.State)
			if err != nil {
				return err
			}
			_, identity := t.itemIdentities(index, ctx.State)[path]
			if !hidden && !disabled && !identity && t.entries[index].itemSchema() == nil {
				editable = index
			}
		}
		if editable < 0 {
			return fmt.Errorf("filament: surface fill target %q must be an existing editable leaf field", path)
		}
		t.revealLazyAncestors(editable, nil)
	}

	return nil
}

type surfaceCall struct {
	modal    *modalSettings
	owner    *Context
	applying bool
}

type completion struct {
	Close bool `json:"close"`
}

func (s surfaceSet) method(method string) (Method, bool) {
	if len(s) == 0 {
		return Method{}, false
	}

	return surfaceMethod(method, func(*Context) (surfaceSet, error) { return s, nil })
}

func surfaceMethod(method string, resolve func(*Context) (surfaceSet, error)) (Method, bool) {
	switch method {
	case "prepareSurface", "readSurface", "surface", "applySurface":
	default:
		return Method{}, false
	}

	return Method{writes: method == "applySurface", isolated: method == "surface", call: func(ctx *Context, arguments map[string]any) (any, error) {
		surfaces, err := resolve(ctx)
		if err != nil {
			return nil, err
		}
		name, _ := arguments["surface"].(string)
		modal := surfaces[name]
		if modal == nil {
			return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.http.404"))
		}
		key, hasKey := arguments["key"].(string)
		if method != "prepareSurface" && (!hasKey || key == "") {
			return nil, badSurfaceArguments(ctx)
		}
		if arguments["key"] != nil && key != cmp.Or(modal.key, name) {
			return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.http.404"))
		}
		mount, ok := arguments["mount"].(map[string]any)
		if !ok && arguments["mount"] != nil {
			return nil, badSurfaceArguments(ctx)
		}
		if mount == nil {
			mount = map[string]any{}
		}
		if method == "prepareSurface" {
			return modal.prepare(ctx, name, mount)
		}
		request, err := nestedRequest(ctx, arguments["request"])
		if err != nil {
			return nil, err
		}
		local, resolved, _, err := modal.mount(ctx, name, mount)
		if err != nil {
			return nil, err
		}
		owner := *ctx
		owner.mount = mount
		request.readOnly = method == "readSurface"
		surface := &surfaceCall{modal: modal, owner: &owner, applying: method == "applySurface"}
		memoOf(ctx).method.nested = request
		response, found, err := resolved.dispatch(local, request, surface)
		if err != nil {
			return nil, err
		}
		if !found {
			return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament::errors.http.404"))
		}

		return &response, nil
	}}, true
}

func badSurfaceArguments(ctx context.Context) error {
	return wire.InvalidArguments("arguments", localization.Get(ctx, "filament-forms::validation.items.invalid_arguments"))
}

// Decode directly from the bounded request, preserving number precision and
// rejecting nulls and case-folded aliases in protocol fields.
func nestedRequest(ctx context.Context, value any) (*methodRequest, error) {
	input, _ := value.(map[string]any)
	component, _ := input["component"].(string)
	method, _ := input["method"].(string)
	state, _ := input["state"].(map[string]any)
	arguments, _ := input["arguments"].(map[string]any)
	if component == "" || len(component) > maxNameBytes || method == "" || len(method) > maxNameBytes || state == nil || arguments == nil {
		return nil, badSurfaceArguments(ctx)
	}
	request := &methodRequest{Component: component, Method: method, State: state, Arguments: arguments}
	request.Table, _ = input["table"].(map[string]any)
	if raw, exists := input["form"]; exists && raw != nil {
		form, ok := raw.(string)
		if !ok || len(form) > maxNameBytes {
			return nil, badSurfaceArguments(ctx)
		}
		request.Form = &form
	}
	request.EditBaseline, _ = input["editBaseline"].(string)
	request.Resolutions, _ = input["resolutions"].(map[string]any)
	var ok bool
	request.loadedSchemas, ok = parseLoadedSchemas(input["loadedSchemas"])
	if !ok {
		return nil, badSurfaceArguments(ctx)
	}
	if raw, exists := input["old"]; exists {
		old, ok := raw.(map[string]any)
		if !ok {
			return nil, badSurfaceArguments(ctx)
		}
		request.Old = old
	}
	if raw, exists := input["updated"]; exists {
		updated, ok := raw.([]any)
		if !ok {
			return nil, badSurfaceArguments(ctx)
		}
		for _, value := range updated {
			path, ok := value.(string)
			if !ok {
				return nil, badSurfaceArguments(ctx)
			}
			request.Updated = append(request.Updated, path)
		}
	}

	return request, nil
}
