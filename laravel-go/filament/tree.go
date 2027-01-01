package filament

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"reflect"
	"slices"
	"strconv"
	"strings"

	"go.laravel.com/auth"
)

// A tree is a schema resolved for one request: each component with its
// absolute key, its state path and the components inside it, including those
// that a [ComponentBase.Schema] callback returns and each repeater
// item's. Rendering, method calls, hooks, validation and the startup checks
// all walk it, so they agree on where every component is.
type tree struct {
	protectsEditors bool
	menuRoots       bool
	entries         []entry
	fillTargets     map[string]map[string]any
	// Display rows resolve separately but preview fields from the original tree.
	source *tree
	// Separately resolved display rows inherit an automatic refresh's read-only boundary.
	requiresReadOnly bool
	// Only the synthetic tree annotates previews with their editable source.
	template *itemTemplate
	// rootKeys is the levels of the absolute key that the tree's keys start
	// from, which a relative key with a leading `/` starts from.
	rootKeys []string
	// roots are the components at the top, outside the others, and
	// fieldIndexes the fields, in definition order.
	roots          []int
	fieldIndexes   []int
	derivedIndexes []int
	linkedFills    []linkedFill
	// values are the values the components were resolved for.
	values *FormState
	// Schema callbacks can inspect ancestors before the tree is complete.
	// Keep that cache separate until the walk has settled.
	resolvingValues *FormState
	// flags are whether each field is hidden, and whether it's disabled, by
	// its own settings, for values, once worked out, and hiddenUsing whether
	// each one a callback hides is hidden.
	flags       map[int]ownFlags
	hiddenUsing map[int]bool
	// shown holds the field and selector paths sent to the browser for values.
	shown *browserPaths
	// byKey is the first component with each absolute key, and byPath the
	// fields at each state path, in definition order. Lookups run once per
	// field in a request, so they don't scan the entries each time.
	byKey  map[string]int
	byPath map[string][]int
	// same is whether the state last compared held values, and stale
	// whether the state may have changed since, so a sweep over every field
	// compares the state once. [formSettings.tree] forgets it each time it hands the
	// tree out, and so does whatever changes the state in place while it
	// uses the tree, such as a hook, so every state compared between two
	// forgets holds the same values.
	same  bool
	stale bool
}

// holds reports whether state holds the values the tree was resolved for.
func (t *tree) holds(state *FormState) bool {
	if t.values == nil {
		return false
	}

	if t.stale {
		t.same, t.stale = state.sameValues(t.values), false
	}

	return t.same
}

// forget makes [tree.holds] compare the state again.
func (t *tree) forget() { t.stale = true }

// entry is one component of a [tree], or one repeater item.
type entry struct {
	readOnlyRelation bool
	surfaces         surfaceSet
	slots            []int
	buttons          []int
	position         int
	// component is nil for a repeater item, and field is how a form uses a
	// field, or nil.
	component Component
	field     *formField
	localForm *formSettings
	upload    *Upload
	// item is a repeater item's key.
	item string
	// key is the absolute key, or "" for a component without one.
	key string
	// keys is the levels of the absolute key of the keyed components around
	// it, which its relative keys start from.
	keys []string
	// container is the levels of the state path of its container, which its
	// callbacks' relative paths start from.
	container []string
	// path is the state path of a field or a repeater item, or that a
	// component's StatePath nests the components inside it under.
	path string
	// location is where it is among the components, such as `0/2/k3f9/1`,
	// which finds it again in a tree resolved after the values change.
	location     string
	parent       int
	children     []int
	schemaLayout layoutSettings
	lazySchema   *Schema
	entryScope   entryScope
	// A callback anywhere above this component can replace it on a live update.
	fromDynamicSchema bool
	// Direct-submit forms have no component-method endpoint.
	direct bool
	// A row must still be enabled when preparing a surface, even for a read.
	recordAction *recordActionTarget
	// dynamic is whether the components inside it come from a
	// [ComponentBase.Schema] callback.
	dynamic     bool
	subject     *subjectScope
	owner       *subjectScope
	itemIndexes map[string]int
	// pageStateReads is the page state that resolving it read, such as a
	// visibility callback reading page filters, which it claims when it renders.
	pageStateReads []string
	// Hidden refreshes follow visibility, not schema or disabled dependencies.
	visibilityPageStateReads []string
}

func (e *entry) form() *formSettings {
	if e.localForm != nil {
		return e.localForm
	}
	if form, ok := e.component.(formComponent); ok {
		return form.formBase()
	}

	return nil
}

// Keep the declared component, including any custom builder, intact across resolutions.
func (e *entry) editForm() *formSettings {
	if e.localForm == nil {
		local := *e.form()
		e.localForm = &local
	}

	return e.localForm
}

func (e *entry) itemSchema() *Prop[*Schema] {
	if e.field != nil {
		return e.field.ItemSchema()
	}

	return nil
}

// hook returns the component's after-state-updated hook: a field's, or one
// of a component that runs when a field inside it changes.
func (e *entry) hook() func(ctx *Context) error {
	if e.field != nil {
		return e.field.afterUpdated
	}

	if settings := settingsOf(e.component); settings != nil {
		return settings.afterUpdated
	}

	return nil
}

// methods returns the methods the component's React component calls, by
// name. A form's are afterStateUpdated and submit, which send the user's
// changes, and which the form runs itself.
func (e *entry) methods() map[string]Method {
	switch component := e.component.(type) {
	case formComponent:
		nothing := Method{call: func(*Context, map[string]any) (any, error) { return nil, nil }, writes: true}

		return map[string]Method{afterStateUpdated: nothing, submit: nothing}
	case MethodComponent:
		return component.Methods()
	}

	return nil
}

func (e *entry) method(name string) (Method, bool) {
	if provider, ok := e.component.(HasDefaultActions); ok {
		if method, found := surfaceMethod(name, func(ctx *Context) (surfaceSet, error) { return fieldSurfaces(ctx, provider) }); found {
			return method, true
		}
	} else if method, ok := e.surfaces.method(name); ok {
		return method, true
	}
	method, ok := e.methods()[name]

	return method, ok
}

func (t *tree) itemIdentities(index int, state *FormState) map[string]any {
	var identities map[string]any
	for ancestor := t.entries[index].parent; ancestor >= 0; ancestor = t.entries[ancestor].parent {
		item := &t.entries[ancestor]
		if item.item == "" {
			continue
		}
		if identity := t.entries[item.parent].field.ItemIdentity(); identity != "" {
			if identities == nil {
				identities = map[string]any{}
			}
			path := join(item.path, identity)
			identities[path] = state.Get(path)
		}
	}

	return identities
}

// kind returns the frontend type of the component, which problems name it by.
func (e *entry) kind() string {
	if e.component == nil {
		return "collection-item"
	}

	return e.component.Node().Type
}

// resolveMode is how a walk finds the components inside others: for the
// startup checks, when live is false, dynamic components aren't resolved,
// each repeater has one item, `*`, and forms are entered; for a request, with
// the values state of the form being walked, forms aren't entered, since each
// holds its own values. dynamic is whether a [ComponentBase.Schema]
// callback returned the components, which the startup checks couldn't check.
type resolveMode struct {
	readOnlyRelation bool
	usesLinkKeys     bool
	protectsEditors  bool
	live             bool
	page             bool // Only the page schema can contain forms that submit directly.
	viewing          bool // Only Filament's disabled display form can occur in a record view.
	actionPage       *Page
	actionTable      *Table
	recordActions    bool // A reused action or group must not replace the row selected by the table.
	modal            *modalSettings
	direct           bool
	dynamic          bool
	ctx              context.Context
	state            *FormState
	draftEdits       map[string]draftEdit
	entryScope       entryScope
	// Descendants inherit this restriction until another form owns their state.
	fieldRestriction error
	// Only the persistent form and mapped relationships change the owner.
	// A plain layout can override or clear its callbacks' subject independently.
	owner        *subjectScope
	canRead      func(*Context, string) (bool, error)
	missingMorph *linkedLayout
}

func (m *resolveMode) bindRelationship(ctx *Context, relationship *relationshipSetting, address string, collection bool) (*Context, error) {
	if ctx.subject != nil && ctx.subject.view != nil {
		if collection {
			m.entryScope.subjectPath = ""
			row := ctx.subject.view.rows[ctx.where.path]
			if row == nil || row.subjectType != relationship.subject.subjectType || row.parent != ctx.subject {
				row = &subjectScope{subjectType: relationship.subject.subjectType, parent: ctx.subject}
			}
			ctx.subject = row

			return ctx, nil
		}
		m.entryScope.subjectPath = join(m.entryScope.subjectPath, relationship.name)
		read, err := ctx.subject.view.relationship(ctx, relationship.name)
		if err != nil {
			return nil, err
		}
		if read == nil || read.many || read.model != relationship.subject.subjectType {
			ctx.subject = &subjectScope{subjectType: relationship.subject.subjectType, parent: ctx.subject}

			return ctx, nil
		}
	}
	ctx.subject = cmp.Or(m.owner, ctx.subject)
	if m.missingMorph != nil {
		// The choice runs only on creation. A nested relationship can already
		// resolve against its declared parent type, without a record to query.
		for _, target := range m.missingMorph.models {
			if target.typeOf == relationship.parent {
				ctx.subject = &subjectScope{subjectType: relationship.parent, parent: ctx.subject.parent}
				break
			}
		}
		m.missingMorph = nil
	}
	if relationship.link != nil && m.canRead != nil {
		if err := relationship.link.checkRead(ctx, m.canRead); err != nil {
			return nil, err
		}
	}
	bound, err := (subjectSetting{set: true, value: relationship.subject}).context(ctx, address+"/relationship")
	if err != nil {
		return nil, err
	}
	if relationship.link != nil {
		bound.subject.subjectType = relationship.subject.subjectType
		if bound.subject.instance != nil {
			bound.subject.subjectType = reflect.TypeOf(bound.subject.instance).Elem()
		} else if bound.subject.subjectType.Kind() == reflect.Interface && m.owner != nil {
			m.missingMorph = relationship.link
		}
	}
	if ctx.subject != nil && ctx.subject.view != nil {
		// Keep projecting values through the root resource, not the related model.
		if bound.subject.instance != nil {
			bound.subject.view = ctx.subject.view
		}
	} else {
		m.entryScope.subjectPath = ""
	}
	if m.owner != nil {
		m.owner = bound.subject
		m.canRead = nil
	}

	return bound, nil
}

// resolveTree resolves components, inside components whose absolute key has
// the levels keys.
func resolveTree(schema *Schema, keys []string, mode resolveMode) (*tree, error) {
	resolved := &tree{rootKeys: keys, flags: map[int]ownFlags{}, hiddenUsing: map[int]bool{}, stale: true}
	resolved.protectsEditors = mode.protectsEditors

	if err := resolved.settle(schema, keys, mode); err != nil {
		return nil, err
	}

	resolved.index()
	resolved.keepCollections(mode.ctx)
	if err := resolved.appendSuffixActions(mode); err != nil {
		return nil, err
	}
	for index := range resolved.entries {
		entry := &resolved.entries[index]
		if settings := settingsOf(entry.component); settings.hasLazyLoadingConfiguration() && (strings.TrimSpace(settings.ownKey()) == "" || entry.direct || !resolved.readOnlyBranch(index)) {
			return nil, errors.New("filament: lazy loading requires a keyed, read-only component in an ordinary page or form")
		}
		// At startup the page tree contains all forms. Check paths within each form's own tree.
		if entry.field != nil && entry.field.deriveUsing != nil && (mode.live || len(keys) > 0) {
			if entry.itemSchema() != nil {
				return nil, errors.New("filament: use DeriveUsing on fields inside an item, not on the collection")
			}
			if len(resolved.fieldsAt(entry.path)) > 1 {
				return nil, fmt.Errorf("filament: the derived field at %q needs its own state path", entry.path)
			}
			resolved.derivedIndexes = append(resolved.derivedIndexes, index)
		}
	}
	targets := resolved
	if mode.live {
		if memo := memoOf(mode.ctx); memo != nil {
			if mode.page || mode.modal != nil {
				memo.formTargets = resolved
			} else if len(keys) > 0 {
				targets = memo.formTargets
			}
		}
	}
	if len(keys) == 0 || mode.live && targets != nil {
		if err := resolved.checkFormTargets(targets, mode); err != nil {
			return nil, err
		}
	}
	if mode.live {
		if repeated := resolved.duplicateKeys(); len(repeated) > 0 {
			return nil, fmt.Errorf("filament: more than one component has the key %q", repeated[0])
		}

		for path, indexes := range resolved.byPath {
			for _, index := range indexes[1:] {
				if resolved.entries[index].field.BrowserStateFormat() != resolved.entries[indexes[0]].field.BrowserStateFormat() {
					return nil, fmt.Errorf("filament: the fields at %q use different browser state formats; give them separate state paths", path)
				}
			}

			for parent := path; strings.Contains(parent, "."); {
				parent = parent[:strings.LastIndex(parent, ".")]
				owners := resolved.byPath[parent]
				if len(owners) > 0 && !slices.ContainsFunc(owners, func(index int) bool {
					return resolved.entries[index].field.ItemSchema() != nil
				}) {
					return nil, fmt.Errorf("filament: the field paths %q and %q overlap", parent, path)
				}
			}
		}
	}

	return resolved, nil
}

// Startup enters forms in place. Live form trees resolve separately but
// their actions still address only forms on the same page or surface.
func (t *tree) checkFormTargets(targets *tree, mode resolveMode) error {
	dynamicModal := mode.modal != nil && mode.modal.schema.dynamic()
	for index := range t.entries {
		entry := &t.entries[index]
		action, ok := entry.component.(actionComponent)
		if !ok {
			continue
		}
		if component := action.formComponentToSave(); !mode.live && component != "" {
			form := t.enclosingForm(entry.parent)
			if form == "" {
				return errors.New("filament: SaveFormComponentOnly requires an enclosing form")
			}
			target := join(form, component)
			if t.indexOf(target) < 0 && !dynamicModal && !t.mayBeDynamic(target) {
				return fmt.Errorf("filament: SaveFormComponentOnly must target a component in the form: %q", target)
			}
		}
		if action.formToRefresh() == nil {
			continue
		}
		key, explicit := action.formToRefresh().(string)
		if !explicit {
			key = t.enclosingForm(entry.parent)
			if key == "" && mode.modal != nil {
				key = mode.modal.applyForm
			}
		}
		if strings.TrimSpace(key) == "" {
			return errors.New("filament: RefreshForm requires a local form key, an enclosing form or a primary modal form")
		}
		target := targets.indexOf(key)
		if !mode.live && target < 0 && (dynamicModal || targets.mayBeDynamic(key)) {
			continue
		}
		if target < 0 || targets.entries[target].form() == nil {
			return fmt.Errorf("filament: RefreshForm must address a local form: %q", key)
		}
		if !mode.live && targets.entries[target].fromDynamicSchema {
			continue
		}
		if !targets.entries[target].form().protectAgainstConflicts {
			return fmt.Errorf("filament: RefreshForm requires ProtectAgainstConflicts on form %q", key)
		}
	}

	return nil
}

// Resolve built-in suffix actions after indexing: their availability can
// depend on the field's ancestors, sibling items and expressions over fields
// that appear later in the schema.
func (t *tree) appendSuffixActions(mode resolveMode) error {
	before := len(t.entries)
	for _, index := range t.fieldIndexes {
		owner := &t.entries[index]
		actions := owner.field.suffixActions
		if len(actions) == 0 {
			continue
		}
		parent := t.indexOf(owner.key + ".@suffixActions")
		child := resolveMode{live: mode.live, dynamic: mode.live, state: mode.state, entryScope: owner.entryScope}
		if mode.live {
			// The browser can reveal or enable the slot without a server render.
			slot, err := t.contextAround(mode.ctx, parent, mode.state)
			if err != nil {
				return err
			}
			if slot.where.rendersHidden || slot.where.locked {
				continue
			}
			ctx := t.contextFor(mode.ctx, index, copyState(mode.state))
			actions, err = owner.field.resolveSuffix(ctx)
			if err != nil {
				return err
			}
			child.ctx = ctx
		}
		if err := t.walk(NewSchema(actions...), levels(t.entries[parent].key), owner.container, parent, child); err != nil {
			return err
		}
	}
	if len(t.entries) != before {
		t.index()
	}

	return nil
}

func (t *tree) index() {
	t.roots = nil
	t.fieldIndexes = nil
	t.byKey = map[string]int{}
	t.byPath = map[string][]int{}

	for index, entry := range t.entries {
		if entry.parent < 0 {
			t.roots = append(t.roots, index)
		}

		if _, ok := t.byKey[entry.key]; entry.key != "" && !ok {
			t.byKey[entry.key] = index
		}

		if entry.field != nil {
			t.fieldIndexes = append(t.fieldIndexes, index)
			t.byPath[entry.path] = append(t.byPath[entry.path], index)
		}
	}
}

// keepCollections lets callbacks read the fields with items through
// [Field.CallbackState]. Different types of field can share a path, where
// callbacks read the stored items.
func (t *tree) keepCollections(ctx context.Context) {
	here, ok := ctx.(*Context)
	if !ok || here.collections == nil {
		return
	}

	for path, indexes := range t.byPath {
		field := t.entries[indexes[0]].field
		differs := func(index int) bool {
			return reflect.TypeOf(t.entries[index].field.Field) != reflect.TypeOf(field.Field)
		}
		if field.ItemSchema() != nil && !slices.ContainsFunc(indexes, differs) {
			here.collections[path] = field.Field
		} else {
			delete(here.collections, path)
		}
	}
}

// expectCollections lets a schema or visibility callback read a field with
// items that comes after it.
func expectCollections(ctx context.Context, schema *Schema, container []string) {
	here, ok := ctx.(*Context)
	if !ok || here.collections == nil {
		return
	}

	for _, component := range schema.children() {
		if field, ok := component.(Field); ok {
			path := strings.Join(with(container, field.base().name), ".")
			if here.collections[path] == nil && field.ItemSchema() != nil {
				here.collections[path] = field
			}

			continue
		}
		settings := settingsOf(component)
		if settings == nil {
			continue
		}
		if children, fixed := settings.schema.Value(); fixed {
			inner := container
			if settings.statePath != "" {
				inner = with(container, settings.statePath)
			}
			expectCollections(ctx, children, inner)
		}
	}
}

// settle walks components and keeps the values they were walked for. A walk
// keys items a callback set, which a dynamic component before them read
// unkeyed, so the components are walked again until the values stop
// changing, as keyed items can show components that hold more. Values are
// compared as copies, which turn a nil map into an empty one.
func (t *tree) settle(schema *Schema, keys []string, mode resolveMode) error {
	if !mode.live {
		return t.walk(schema, keys, nil, -1, mode)
	}

	before := copyState(mode.state)

	for range resolveLimit {
		t.entries = nil
		t.values = nil
		t.resolvingValues = nil
		clear(t.hiddenUsing)
		if err := t.walk(schema, keys, nil, -1, mode); err != nil {
			return err
		}

		after := copyState(mode.state)
		if before.sameValues(after) {
			if !t.resolvingValues.sameValues(after) {
				clear(t.hiddenUsing)
			}
			t.resolvingValues = nil
			t.values = after

			return nil
		}

		before = after
	}

	return errors.New("filament: the components kept changing as their items were keyed")
}

func (t *tree) push(entry entry) int {
	index := len(t.entries)
	if entry.parent >= 0 {
		t.entries[entry.parent].children = append(t.entries[entry.parent].children, index)
	}

	t.entries = append(t.entries, entry)

	return index
}

// Startup walks into forms; live form trees already have root keys.
func (t *tree) enclosingForm(parent int) string {
	for ancestor := parent; ancestor >= 0; ancestor = t.entries[ancestor].parent {
		if t.entries[ancestor].form() != nil {
			return t.entries[ancestor].key
		}
	}

	return strings.Join(t.rootKeys, ".")
}

func (t *tree) walk(schema *Schema, keys, statePath []string, parent int, inherited resolveMode, slots ...*slot) error {
	if schema != nil && schema.usesPageKeys {
		keys = nil
	}
	item := parent >= 0 && t.entries[parent].item != ""
	itemRoot := statePath
	if item {
		if path := t.entries[t.entries[parent].parent].field.ItemDataPath(); path != "" {
			statePath = with(statePath, path)
		}
	}
	if schema.hasLazyLoadingConfiguration() {
		var owner *componentSettings
		if parent >= 0 {
			owner = settingsOf(t.entries[parent].component)
		}
		if !item && (owner == nil || strings.TrimSpace(owner.ownKey()) == "") || inherited.direct || inherited.entryScope.displayItem {
			return errors.New("filament: a lazy child schema requires a keyed owner in an ordinary page or form")
		}
		t.entries[parent].lazySchema = schema
	}
	if inherited.live {
		expectCollections(inherited.ctx, schema, statePath)
	}
	body := inherited
	// A dynamic body doesn't build its owner's independently declared slots.
	if parent >= 0 && t.entries[parent].dynamic {
		body.dynamic = true
	}
	body.entryScope = schema.entryScope(inherited.entryScope)
	if inherited.live && !inherited.recordActions && schema != nil && schema.subject.set {
		location := ""
		if parent >= 0 {
			location = t.entries[parent].location
		}
		source := at(inherited.ctx, where{container: statePath, entryScope: inherited.entryScope}, inherited.state)
		bound, err := schema.subject.context(source, strings.Join(keys, ".")+"/schema/"+location)
		if err != nil {
			return err
		}
		if item {
			// The selectors belong to the item schema, not its descendants.
			bound.itemKey, bound.itemIndex = "", 0
		}
		body.ctx = bound
	}
	if item {
		// Item props and method guards run in the same scope as the item's children.
		t.entries[parent].entryScope = body.entryScope
		if bound, ok := body.ctx.(*Context); ok {
			t.entries[parent].subject = bound.subject
		}
	}

	components := schema.children()
	for position := range len(slots) + len(components) {
		mode := body
		var component Component
		if position < len(slots) {
			// Slots precede the body but inherit from the owner, not its body.
			component = slots[position]
			mode = inherited
		} else {
			component = components[position-len(slots)]
		}
		if table, ok := component.(*Table); ok {
			mode.actionTable = table
			mode.readOnlyRelation = mode.readOnlyRelation || table.relationshipReadOnly
			mode.usesLinkKeys = table.usesLinkKeys()
		}
		if mode.usesLinkKeys && isBulkAction(component) {
			continue
		}
		if button, ok := component.(interface{ recordActionDefinition() *Action }); ok {
			if action := button.recordActionDefinition(); action.resourceAction != nil {
				bound, err := action.bindDefaults(mode, keys)
				if err != nil {
					return err
				}
				component = bound
			}
		}
		if mode.readOnlyRelation {
			if action, ok := component.(actionComponent); ok && action.isWriting() {
				continue
			}
			if form, ok := component.(formComponent); ok && !form.formBase().isViewForm() {
				continue
			}
		}
		statePath := statePath
		if _, button := component.(*slot); item && button {
			statePath = itemRoot
		}
		location := strconv.Itoa(position)
		if parent >= 0 {
			location = t.entries[parent].location + "/" + location
		}

		here := entry{component: component, keys: keys, container: statePath, location: location, parent: parent, entryScope: mode.entryScope, direct: mode.direct, fromDynamicSchema: mode.dynamic, readOnlyRelation: mode.readOnlyRelation}
		if child, ok := component.(*slot); ok && (child.name == "beforeLabel" || child.name == "afterLabel") {
			if owner := settingsOf(t.entries[parent].component); owner != nil && owner.slotLabel != nil {
				// Visibility reads the owner's scope. The slot schema still reads the child scope.
				local := *child
				local.hidden = isBlank(*owner.slotLabel)
				component, here.component = &local, &local
				here.container = t.entries[parent].container
			}
		}
		// The startup checks report these for the components they reach. A
		// component that a Schema callback returns is checked here instead, as
		// each request resolves it.
		if validated, ok := component.(ValidatedComponent); ok && mode.live {
			if problems := validationProblems(validated.Validate()); len(problems) > 0 {
				return fmt.Errorf("filament: a %q component: %s", here.kind(), problems[0])
			}
		}
		if action, ok := component.(actionComponent); ok && action.validatesParent() && t.enclosingForm(parent) == "" {
			return errors.New("filament: ValidateParentForm requires a surrounding form")
		}
		surfaces, err := surfacesOf(component)
		if err != nil {
			return err
		}
		here.surfaces = surfaces
		if len(surfaces) > 0 {
			for _, modal := range surfaces {
				if modal.footer == nil && slices.ContainsFunc(modal.extraFooterActions, func(action ActionGroupItem) bool { return action.componentBase().key == "submit" }) {
					return errors.New("filament: the default footer reserves the submit key for its primary action")
				}
			}
			for name := range here.methods() {
				if _, reserved := surfaces.method(name); reserved {
					return errors.New("filament: a surface owner cannot override surface transport methods")
				}
			}
		}
		if uploader, ok := component.(UploadComponent); ok {
			here.upload = uploader.UploadPolicy()
			if mode.live {
				if err := here.checkUpload(mode.ctx); err != nil {
					return err
				}
			}
		}
		place := where{container: statePath, entryScope: mode.entryScope}
		if mode.entryScope.displayItem {
			if settingsOf(component).hasLazyLoadingConfiguration() {
				return errors.New("filament: lazy load the display collection instead of an individual display item")
			}
			if settingsOf(component).hasPollingConfiguration() {
				return errors.New("filament: poll the display collection instead of an individual display item")
			}
			methods, hasMethods := component.(MethodComponent)
			switch component.(type) {
			case Field, formComponent, ActionGroupItem:
				hasMethods = true
			default:
				// A chart exposes methods only when it has filters.
				hasMethods = hasMethods && len(methods.Methods()) > 0
			}
			if hasMethods {
				return errors.New("filament: display items cannot contain fields, forms, actions or component methods")
			}
			if len(surfaces) > 0 {
				return errors.New("filament: display items cannot contain surfaces")
			}
		}
		var relationship *relationshipSetting
		var association *Association
		if field, ok := component.(Field); ok {
			if mode.fieldRestriction != nil {
				return mode.fieldRestriction
			}
			relationship = field.base().relationship
			association = associationOf(field)
			if mode.live && field.SimpleItem() != "" && (relationship != nil || field.ItemIdentity() != "") {
				return errors.New("filament: a simple collection cannot have item identity, which needs items that are maps")
			}
		} else if settings := settingsOf(component); settings != nil {
			relationship = settings.relationship
		}
		if relationship != nil || association != nil {
			if _, display := component.(DisplayItemComponent); display || mode.entryScope.displayItem {
				return errors.New("filament: display items cannot map relationships")
			}
			if relationship != nil && relationship.err != nil {
				return relationship.err
			}
			for ancestor := parent; ancestor >= 0; ancestor = t.stateParent(ancestor) {
				if t.entries[ancestor].form() != nil {
					break
				}
				if field := t.entries[ancestor].field; field != nil && field.ItemSchema() != nil && field.relationship == nil {
					return errors.New("filament: relationships cannot be nested inside a collection without its own relationship")
				}
			}
		}
		if mode.live {
			if bound, ok := mode.ctx.(*Context); ok {
				mode.ctx = bound.forSchemaComponent(component)
			}
			here.owner = mode.owner
			setting := subjectSetting{}
			ownKey := ""
			if field, ok := component.(Field); ok {
				setting = field.base().subject
				ownKey = field.base().fieldKey()
			} else if settings := settingsOf(component); settings != nil {
				setting = settings.subject
				ownKey = settings.ownKey()
				if relationship != nil && (!setting.set || mode.owner != nil) {
					source := at(mode.ctx, place, copyState(mode.state))
					bound, err := mode.bindRelationship(source, relationship, strings.Join(keys, ".")+"/"+location+"/"+ownKey, false)
					if err != nil {
						return err
					}
					if !setting.set {
						mode.ctx = bound
					}
				}
			}
			action, _ := component.(actionComponent)
			if _, ok := component.(*slot); ok && parent >= 0 {
				// A header action has no row, even on a self-relationship.
				if table, ok := t.entries[parent].component.(*Table); ok && table.relationship != nil {
					setting = subjectSetting{set: true}
				}
			}
			if mode.recordActions {
				setting = subjectSetting{}
			}
			if setting.set || action != nil && action.pageSubject() != nil {
				address := strings.Join(keys, ".") + "/" + location + "/" + ownKey
				bound, err := setting.context(at(mode.ctx, place, copyState(mode.state)), address)
				if err != nil {
					return err
				}
				if action != nil && action.pageSubject() != nil {
					bound, err = action.bindActionSubject(bound, address+"/record")
					if err != nil {
						return err
					}
				}
				mode.ctx = bound
				mode.entryScope.subjectPath = ""
			}
			here.entryScope = mode.entryScope
			place.entryScope = mode.entryScope
			if bound, ok := mode.ctx.(*Context); ok {
				here.subject = bound.subject
			}
		}

		switch component := component.(type) {
		case formComponent:
			if mode.fieldRestriction != nil && t.enclosingForm(parent) != "" {
				return errors.New("filament: a form cannot be nested inside another form")
			}
			form := component.formBase()
			if mode.viewing && !form.isViewForm() {
				return errors.New("filament: a record view cannot contain a separate form")
			}
			if form.submitDirectly && !mode.page {
				return errors.New("filament: only page forms can use SubmitDirectly")
			}
			if form.protectAgainstConflicts {
				if err := form.checkConflictProtection(); err != nil {
					return err
				}
			} else if t.protectsEditors && !form.conflictProtectionSet && form.subject.value != nil &&
				form.subject.value.resolve != nil && form.checkConflictProtection() == nil {
				form = here.editForm()
				form.protectAgainstConflicts = true
			}
			if form.submitDirectly && form.saveAction != nil && form.saveAction.retryable {
				return errors.New("filament: a create page form requires a request ID and cannot use SubmitDirectly")
			}
			if !form.protectAgainstConflicts && (form.realtime.dynamic() || form.realtime.value) {
				return errors.New("filament: real-time forms require ProtectAgainstConflicts")
			}
			if len(surfaces) > 0 && form.key == "" {
				return errors.New("filament: a surface owner needs a key")
			}
			innerKeys := keys
			if form.key != "" {
				innerKeys = with(keys, form.key)
				here.key = strings.Join(innerKeys, ".")
			}

			index := t.push(here)

			if !mode.live {
				mode.page = false
				mode.direct = form.submitDirectly
				mode.entryScope = entryScope{}
				mode.fieldRestriction = nil
				if err := t.walk(form.schemaWithActions(), innerKeys, nil, index, mode); err != nil {
					return err
				}
			}
		case Field:
			itemSchema := component.ItemSchema()
			if itemSchema != nil {
				if !mode.live {
					if err := validateFixedItemSchema(component, itemSchema); err != nil {
						return err
					}
				}
				setting := *itemSchema
				if schema, fixed := setting.Value(); fixed {
					setting.value = schema.snapshot()
				}
				itemSchema = &setting
			}
			here.field = &formField{Field: component, fieldSettings: component.base(), itemSchema: itemSchema, itemsResolved: true}
			fieldKeys := with(keys, component.base().fieldKey())
			fieldState := with(statePath, component.base().name)
			here.key = strings.Join(fieldKeys, ".")
			here.path = strings.Join(fieldState, ".")
			if mode.direct && (itemSchema != nil || here.upload != nil) {
				return fmt.Errorf("filament: field %q needs an ordinary form for uploads or collections; remove SubmitDirectly", here.key)
			}
			index := t.push(here)
			// A field that lists every option checks its limit even without a
			// saved parent or persistence, so it never shows or submits a partial list.
			if association := associationOf(component); mode.live && association != nil && association.ForeignKey == "" {
				persisted := here.owner != nil && here.owner.instance != nil
				if persisted || association.CanListOptions != nil {
					owner := t.contextFor(mode.ctx, index, mode.state)
					if here.owner != nil {
						owner.subject = here.owner
					}
					if err := association.bindSelection(owner, here.field, persisted); err != nil {
						return err
					}
				}
			}
			// Content slots read the field's siblings, as the field's own callbacks do.
			if slots := slices.Concat(component.base().contentSlots, component.base().hints.hintSlots("")); len(slots) > 0 {
				if err := t.walk(nil, fieldKeys, statePath, index, mode, slots...); err != nil {
					return err
				}
				t.entries[index].slots, t.entries[index].children = t.entries[index].children, nil
			}
			buttons := component.base().buttons
			if slots := buttons.slots(index, "", -1, 0); len(slots) > 0 {
				if err := t.walk(NewSchema(slots...), fieldKeys, fieldState, index, mode); err != nil {
					return err
				}
				t.entries[index].buttons, t.entries[index].children = t.entries[index].children, nil
			}

			if itemSchema == nil {
				continue
			}

			_, fixed := itemSchema.Value()
			t.entries[index].dynamic = !fixed

			items := []string{"*"}
			var alternatives []*Schema
			if variants, ok := component.(interface{ FixedItemSchemas() []*Schema }); ok && !mode.live && !fixed {
				alternatives = variants.FixedItemSchemas()
				items = make([]string, len(alternatives))
				for position := range alternatives {
					items[position] = "*" + strconv.Itoa(position)
				}
			}
			if _, supplied := mode.draftEdits[here.path]; supplied {
				// A sibling may have replaced a scalar or tightened the row limit.
				// Leave the field for fillMissing to reproject or reject before
				// resolving any item callbacks under the new declaration.
				value, _ := getPath(mode.state, here.path)
				rows, _ := value.(Items)
				if len(rows) == 0 {
					continue
				}
				limit, err := here.field.maxItemsForProcessing.resolve(t.contextFor(mode.ctx, index, nil), nil)
				if err != nil {
					return err
				}
				if len(rows) > limit {
					continue
				}
				items = itemKeys(rows)
			} else if mode.live {
				// Items a callback set as a list or an object of their values
				// get keys, so their fields find their values.
				set, ok, err := setItems(component, mode.state.Get(here.path))
				if err != nil {
					return err
				}
				if ok {
					mode.state.set(here.path, set)
				}

				items = itemKeys(mode.state.Get(here.path))
			}

			// Keep the rows and their identities even when the server withholds
			// the dynamic schema. Fixed children still supply protected values.
			hidden := false
			if mode.live && !fixed && len(items) > 0 {
				var err error
				hidden, err = t.schemaHidden(mode.ctx, index, mode.state)
				if err != nil {
					return err
				}
				hidden = hidden && !t.maySubmitWhenHidden(index)
			}

			for position, item := range items {
				itemKeys := with(fieldKeys, item)
				itemState := with(fieldState, item)
				itemMode := mode
				if relationship == nil {
					// Plain items inherit the callback subject, but their fields
					// aren't attributes of the record containing the list.
					itemMode.owner = nil
				} else if mode.live {
					source := at(mode.ctx, where{container: fieldState, path: strings.Join(itemState, "."), entryScope: mode.entryScope}, mode.state)
					bound, err := itemMode.bindRelationship(source, relationship, strings.Join(itemKeys, "."), true)
					if err != nil {
						return err
					}
					itemMode.ctx = bound
				}
				schema, fixed := itemSchema.Value()
				if !fixed && !mode.live {
					if len(alternatives) == 0 {
						continue
					}
					schema = alternatives[position]
				}
				if mode.live && !hidden && (!fixed || schema != nil && schema.subject.set) {
					callback := at(itemMode.ctx, where{container: itemState, entryScope: itemMode.entryScope}, nil)
					callback.itemKey, callback.itemIndex = item, position
					if !fixed {
						resolved, err := itemSchema.resolve(callback, mode.state)
						if err != nil {
							return err
						}
						schema = resolved
					}
					if schema != nil && schema.subject.set {
						itemMode.ctx = callback
					}
				}
				schema = schema.snapshot()
				itemIndex := t.push(entry{
					item:         item,
					position:     position,
					key:          strings.Join(itemKeys, "."),
					keys:         fieldKeys,
					container:    fieldState,
					path:         strings.Join(itemState, "."),
					location:     location + "/" + item,
					parent:       index,
					dynamic:      !fixed,
					schemaLayout: here.field.itemLayout.apply(schema),
				})
				if t.entries[index].itemIndexes == nil {
					t.entries[index].itemIndexes = make(map[string]int, len(items))
				}
				t.entries[index].itemIndexes[item] = itemIndex

				var buttonCount int
				if len(buttons) > 0 {
					// Unlike a layout's slots, item actions inherit the item's schema subject.
					itemButtons := buttons.slots(index, item, position, len(items))
					buttonCount = len(itemButtons)
					schema.components = append(itemButtons, schema.components...)
				}
				if err := t.walk(schema, itemKeys, itemState, itemIndex, itemMode); err != nil {
					return err
				}
				if buttonCount > 0 {
					// Operation buttons are not table cells or persisted item components.
					row := &t.entries[itemIndex]
					row.buttons, row.children = row.children[:buttonCount], row.children[buttonCount:]
				}
			}
		default:
			settings := settingsOf(component)
			if settings == nil && (!mode.live || mode.dynamic) && reflect.PointerTo(reflect.TypeOf(component)).Implements(reflect.TypeFor[baseComponent]()) {
				return fmt.Errorf("filament: a %q component embeds ComponentBase but isn't a pointer, so its settings would be lost; pass a %T", component.Node().Type, reflect.New(reflect.TypeOf(component)).Interface())
			}

			if settings == nil {
				t.push(here)

				continue
			}

			innerKeys := keys
			ownKey := settings.ownKey()
			if len(surfaces) > 0 && ownKey == "" {
				return errors.New("filament: a surface owner needs a key")
			}
			if ownKey != "" {
				innerKeys = with(keys, ownKey)
				here.key = strings.Join(innerKeys, ".")
			}
			if mode.direct && settings.hasPollingConfiguration() {
				return errors.New("filament: polling requires a keyed, read-only component in an ordinary page or form")
			}
			if mode.direct && settings.lazyState.configured() {
				return errors.New("filament: lazy-loaded entry state requires an ordinary page or form")
			}
			if mode.direct && here.upload != nil {
				return fmt.Errorf("filament: component %q needs an ordinary form for uploads; remove SubmitDirectly", here.key)
			}

			innerState := statePath
			if settings.statePath != "" {
				innerState = with(statePath, settings.statePath)
				here.path = strings.Join(innerState, ".")
			}

			here.dynamic = settings.schema.dynamic()
			index := t.push(here)
			if relationship != nil && relationship.link != nil && mode.owner != nil && mode.owner.instance != nil {
				for _, target := range relationship.link.models {
					if target.mutatesFill && target.typeOf == mode.owner.subjectType {
						t.linkedFills = append(t.linkedFills, linkedFill{index, target, mode.owner.instance})
					}
				}
			}

			children, _ := settings.schema.Value()
			mode.fieldRestriction = cmp.Or(settings.fieldRestriction, mode.fieldRestriction)
			childMode := mode
			if table, ok := component.(*Table); ok && !mode.live && len(table.rowActions()) > 0 {
				if err := t.walk(NewSchema(table.rowActions()...), with(innerKeys, "recordActions-*"), innerState, index, mode); err != nil {
					return err
				}
			}
			if _, display := component.(DisplayItemComponent); display {
				if !mode.live && !here.dynamic {
					if err := validateFixedItemSchema(component, &settings.schema); err != nil {
						return err
					}
					childMode.entryScope.displayItem = true
					if err := t.walk(children, with(innerKeys, location+"/*"), innerState, index, childMode); err != nil {
						return err
					}
				}
				mode.entryScope = mode.entryScope.nested(settings)
				if err := t.walk(nil, innerKeys, innerState, index, mode, slotsOf(component, settings)...); err != nil {
					return err
				}

				continue
			}

			if here.dynamic {
				children = nil

				if mode.live {
					hidden, err := t.schemaHidden(mode.ctx, index, mode.state)
					if err != nil {
						return err
					}
					if !hidden || resolvesHiddenItem(component) {
						// A table's area callbacks read the table's own scope, before its StatePath.
						if position < len(slots) && parent >= 0 {
							if _, table := t.entries[parent].component.(*Table); table {
								place.container = t.entries[parent].container
							}
						}
						callback := at(mode.ctx, place, nil)
						if _, action := component.(ActionGroupItem); action {
							callback.itemKey, callback.itemIndex = t.actionItem(parent)
						}
						err := t.recordPageState(mode.ctx, index, false, func() (err error) {
							children, err = settings.schema.resolve(callback, mode.state)

							return err
						})
						if err != nil {
							return err
						}
					}
				} else if child, ok := component.(*slot); ok {
					children = child.fixedActions
				}
			}

			children = children.snapshot()
			// Layout callbacks need the settled state, including fields later in the schema.
			t.entries[index].schemaLayout = settings.childLayout.apply(children)
			if _, group := component.(interface{ actionGroup() }); group {
				if settings.key == "" {
					return errors.New("filament: an action group needs a key")
				}
				if len(settings.slots) > 0 {
					return errors.New("filament: an action group cannot contain slots")
				}
				for _, child := range children.components {
					if _, ok := child.(ActionGroupItem); !ok {
						return errors.New("filament: an action group can contain only actions and action groups")
					}
				}
			}
			childMode.entryScope = mode.entryScope.nested(settings)
			if err := t.walk(children, innerKeys, innerState, index, childMode, slotsOf(component, settings)...); err != nil {
				return err
			}
		}
	}

	return nil
}

// An opt-in needs the same protected fields during fill, updates and submission.
func (t *tree) maySubmitWhenHidden(index int) bool {
	for ancestor := index; ancestor >= 0; ancestor = t.entries[ancestor].parent {
		if field := t.entries[ancestor].field; field != nil && field.maySubmitWhenHidden() {
			return true
		}
	}

	return false
}

func (t *tree) schemaHidden(ctx context.Context, index int, state *FormState) (bool, error) {
	if t.values == nil && !t.resolvingValues.sameValues(state) {
		t.resolvingValues = copyState(state)
		clear(t.hiddenUsing)
	}
	for ancestor := index; ancestor >= 0; ancestor = t.entries[ancestor].parent {
		if hidden, err := t.hiddenByCallback(ctx, ancestor, state); err != nil || hidden {
			return hidden, err
		}
	}

	return false, nil
}

// with returns levels with one more level, name, in a slice of its own.
func with(levels []string, name string) []string {
	return append(slices.Clip(levels), name)
}

func (t *tree) indexOf(key string) int {
	if index, ok := t.byKey[key]; ok {
		return index
	}

	return -1
}

func (t *tree) fields() []int { return t.fieldIndexes }

func (t *tree) fieldsAt(path string) []int {
	return t.byPath[path]
}

// A field wraps its slots for visibility and hooks, but only its items belong to its data.
func (t *tree) stateParent(index int) int {
	parent := t.entries[index].parent
	if _, slot := t.entries[index].component.(*slot); slot && parent >= 0 && t.entries[parent].field != nil {
		return t.entries[parent].parent
	}

	return parent
}

func (t *tree) inItem(index int) bool {
	for parent := t.stateParent(index); parent >= 0; parent = t.stateParent(parent) {
		if t.entries[parent].itemSchema() != nil {
			return true
		}
	}

	return false
}

func (t *tree) inComponent(index, owner int) bool {
	for current := index; current >= 0; current = t.entries[current].parent {
		if current == owner {
			return true
		}
	}

	return false
}

// ancestors returns the components around the entry index, innermost first.
func (t *tree) ancestors(index int) []int {
	var ancestors []int

	for parent := t.entries[index].parent; parent >= 0; parent = t.entries[parent].parent {
		ancestors = append(ancestors, parent)
	}

	return ancestors
}

// hasHooks reports whether a change to the entry index runs a hook: its
// own, or one of the components around it, to which hooks bubble.
func (t *tree) hasHooks(index int) bool {
	for _, at := range append([]int{index}, t.ancestors(index)...) {
		if t.entries[at].hook() != nil {
			return true
		}
	}

	return false
}

// Only actions inherit selectors through ordinary components and slots.
func (t *tree) actionItem(parent int) (string, int) {
	for ; parent >= 0; parent = t.entries[parent].parent {
		item := &t.entries[parent]
		if item.field != nil && item.field.ItemSchema() != nil {
			// A nested collection's add button doesn't belong to an item.
			break
		}
		if item.item != "" {
			return item.item, item.position
		}
	}

	return "", -1
}

// contextFor returns the context of the entry index for state, as it is,
// without a copy: where it is in the form, and whether a component around
// the form disables it, which ctx's place holds.
func (t *tree) contextFor(ctx context.Context, index int, state *FormState) *Context {
	entry := &t.entries[index]
	outside := whereOf(ctx)

	here := at(ctx, where{container: entry.container, path: entry.path, disabled: outside.disabled, locked: outside.locked, tree: cmp.Or(t.source, t)}, state)
	if t.source != nil {
		here.where.disabledWhen = slices.Clip(outside.disabledWhen)
	}
	here.where.key = entry.key
	here.where.entryScope = entry.entryScope
	here.subject = entry.subject
	here.recordAction = entry.recordAction
	if !entry.entryScope.displayItem {
		here.itemKey, here.itemIndex = entry.item, entry.position
		if _, action := entry.component.(ActionGroupItem); action {
			here.itemKey, here.itemIndex = t.actionItem(entry.parent)
		}
	}
	here.itemIndexes = entry.itemIndexes
	here.repeater = t.parentRepeater(index)
	// Defaults reach only the components directly inside their owner, and
	// a shared schema is never changed to mark actions as menu items.
	if entry.parent >= 0 {
		if settings := settingsOf(t.entries[entry.parent].component); settings != nil && settings.triggers != (slotTriggers{}) {
			here = here.withDefaultTriggers(settings.triggers.action, settings.triggers.group)
		}
	}
	here.where.inMenu = t.inMenu(index)

	return here
}

// inMenu reports whether an action group's dropdown menu draws the entry
// index: a group draws the actions and groups directly inside it as menu
// items when it is a menu item itself, or when it opens a dropdown.
func (t *tree) inMenu(index int) bool {
	parent := t.entries[index].parent
	if parent < 0 {
		return t.menuRoots
	}
	group, ok := t.entries[parent].component.(interface{ opensMenu() bool })

	return ok && (group.opensMenu() || t.inMenu(parent))
}

// parentRepeater returns the nearest field with items whose item holds the
// entry index, which doesn't include an item itself.
func (t *tree) parentRepeater(index int) parentRepeater {
	for item := t.entries[index].parent; item >= 0; item = t.entries[item].parent {
		parent := t.entries[item].parent
		if t.entries[item].item == "" || parent < 0 || t.entries[parent].field == nil {
			continue
		}

		return parentRepeater{field: t.entries[parent].field.Field, index: parent, path: t.entries[parent].path, itemKey: t.entries[item].item, itemIndex: t.entries[item].position}
	}

	return parentRepeater{}
}

// contextAround returns the context of the entry index for state, as
// contextFor does, with whether the components around it, such as a
// repeater, hide or disable it.
func (t *tree) contextAround(ctx context.Context, index int, state *FormState) (*Context, error) {
	here := t.contextFor(ctx, index, state)

	for _, ancestor := range t.ancestors(index) {
		if here.where.table == nil {
			here.where.table, _ = t.entries[ancestor].component.(*Table)
		}
		flags, err := t.own(ctx, ancestor, state)
		if err != nil {
			return nil, err
		}

		here.where.hidden = here.where.hidden || flags.hidden
		here.where.rendersHidden = here.where.rendersHidden || flags.hidden && flags.hiddenWhen == nil
		here.where.inheritDisabled(flags)
	}

	return here, nil
}

func (w *where) inheritDisabled(flags ownFlags) {
	w.disabled = w.disabled || flags.disabled
	if flags.disabledWhen != nil {
		w.disabledWhen = append(w.disabledWhen, flags.disabledWhen)
	} else if flags.disabled {
		w.locked = true
	}
}

// ownFlags is whether a component is hidden, and whether it's disabled, by
// its own settings, and the Expressions of those the browser follows, with
// absolute state paths.
type ownFlags struct {
	hidden, disabled         bool
	hiddenWhen, disabledWhen *expressionNode
}

// settings returns the entry's own hidden and disabled settings: a field's,
// a [ComponentBase]'s or a form's, or neither for a repeater item.
func (e *entry) settings() (hidden, disabled Prop[bool]) {
	if e.field != nil {
		return e.field.hidden, e.field.disabled
	}

	if settings := settingsOf(e.component); settings != nil {
		return settings.hidden, settings.disabled
	}

	if form := e.form(); form != nil {
		return form.hidden, form.disabled
	}

	return hidden, disabled
}

// attributeCase returns the case a field or entry was built from, whose
// decisions apply to it, or nil.
func (e *entry) attributeCase() HasAttribute {
	if e.field != nil {
		// A pivot field's case keeps its decisions on the parent.
		return e.field.attributeCase
	}
	if attributed, ok := e.component.(interface{ AttributeCase() HasAttribute }); ok {
		return attributed.AttributeCase()
	}

	return nil
}

// hiddenByCallback reports whether the entry index is hidden by its
// attribute's view decision or its own fixed value or callback, for state,
// which an Expression never is.
func (t *tree) hiddenByCallback(ctx context.Context, index int, state *FormState) (bool, error) {
	if attributeCase := t.entries[index].attributeCase(); attributeCase != nil {
		denial, err := componentAttributeDenial(t.contextFor(ctx, index, state), attributeCase, false)
		if err != nil || denial != nil {
			return denial != nil, err
		}
	}

	return t.hiddenBySetting(ctx, index, state)
}

// hiddenBySetting reports whether the entry index is hidden by its own fixed
// value or callback, for state. A callback's result is worked out once for
// the values the tree was resolved for.
func (t *tree) hiddenBySetting(ctx context.Context, index int, state *FormState) (bool, error) {
	entry := &t.entries[index]

	hidden, _ := entry.settings()

	switch {
	case hidden.expr != nil:
		return false, nil
	case hidden.using == nil:
		return hidden.value, nil
	}

	remembered := t.holds(state) || (t.resolvingValues != nil && t.resolvingValues.sameValues(state))
	if value, ok := t.hiddenUsing[index]; ok && remembered {
		return value, nil
	}

	// The withheld paths depend on this callback, so the Expressions it evaluates
	// read every value, without the tree, and can't come back here.
	here := t.contextFor(ctx, index, state)
	here.where.tree = nil
	var value bool
	err := t.recordPageState(ctx, index, true, func() (err error) {
		value, err = hidden.resolve(here, state)

		return err
	})
	if err == nil && remembered {
		t.hiddenUsing[index] = value
	}

	return value, err
}

type browserPaths struct {
	fields    map[string]bool
	selectors map[string]itemSelector
}

type itemSelector struct {
	itemPath string
	identity string
}

// Only fixed settings and callbacks withhold values from the browser.
// Expressions can reveal a component again without a server render.
func (t *tree) browserPaths(ctx context.Context, state *FormState) (*browserPaths, error) {
	remembered := t.holds(state)
	if t.shown != nil && remembered {
		return t.shown, nil
	}

	hidden := map[int]bool{}
	shown := &browserPaths{fields: map[string]bool{}, selectors: map[string]itemSelector{}}

	for _, index := range t.fieldIndexes {
		withheld := false

		for _, at := range append([]int{index}, t.ancestors(index)...) {
			byCallback, known := hidden[at]
			if !known {
				var err error
				if byCallback, err = t.hiddenByCallback(ctx, at, state); err != nil {
					return nil, err
				}

				hidden[at] = byCallback
			}

			if withheld = byCallback; withheld {
				break
			}
		}

		if withheld {
			continue
		}

		entry := &t.entries[index]
		shown.fields[entry.path] = true
		if entry.subject != nil && entry.subject.view != nil {
			continue // Display-only rows never need a persistence selector.
		}
		// A plain collection can share the path of a hidden collection
		// without exposing the hidden collection's selectors.
		if identity := entry.field.ItemIdentity(); identity != "" {
			for _, item := range entry.itemIndexes {
				path := t.entries[item].path
				shown.selectors[path+"."+identity] = itemSelector{itemPath: path, identity: identity}
			}
		}
	}

	if remembered {
		t.shown = shown
	}

	return shown, nil
}

// own returns whether the entry index is hidden, and whether it's disabled,
// by its own settings, for state: a field's or a [ComponentBase]'s, worked
// out once for the values the tree was resolved for, or neither for a form or
// a repeater item.
func (t *tree) own(ctx context.Context, index int, state *FormState) (ownFlags, error) {
	entry := &t.entries[index]

	hidden, disabled := entry.settings()
	action, _ := entry.component.(actionComponent)
	checksAccess := action != nil && action.authorizer() != nil
	attributeCase := entry.attributeCase()

	// Fixed settings need no callback, so no comparison of the state.
	if !checksAccess && attributeCase == nil && !hidden.dynamic() && !disabled.dynamic() {
		return ownFlags{hidden: hidden.value, disabled: disabled.value}, nil
	}

	remembered := t.holds(state)
	if flags, ok := t.flags[index]; ok && remembered {
		return flags, nil
	}

	around := t.contextFor(ctx, index, state)
	if checksAccess {
		err := action.authorizer()(newContext(around, state))
		if _, denied := errors.AsType[*auth.Denial](err); denied {
			return ownFlags{hidden: true}, nil
		}
		if err != nil {
			return ownFlags{}, err
		}
	}

	// An attribute's denial hides or disables the component whatever its own
	// settings, including an Expression, say. Only a field can be updated.
	viewDenial, err := componentAttributeDenial(around, attributeCase, false)
	if err != nil {
		return ownFlags{}, err
	}
	var updateDenial error
	if entry.field != nil {
		if updateDenial, err = componentAttributeDenial(around, attributeCase, true); err != nil {
			return ownFlags{}, err
		}
	}

	var flags ownFlags

	switch {
	case viewDenial != nil:
		flags.hidden = true
	case hidden.expr == nil:
		flags.hidden, err = t.hiddenBySetting(ctx, index, state)
	default:
		flags.hidden, err = hidden.resolve(around, state)
		flags.hiddenWhen = hidden.exprAt(entry.container)
	}

	if err != nil {
		return ownFlags{}, err
	}

	if updateDenial != nil {
		flags.disabled = true
	} else if err = t.recordPageState(ctx, index, false, func() (err error) {
		flags.disabled, err = disabled.resolve(around, state)

		return err
	}); err != nil {
		return ownFlags{}, err
	} else {
		flags.disabledWhen = disabled.exprAt(entry.container)
	}

	if remembered {
		t.flags[index] = flags
	}

	return flags, nil
}

// hiddenDisabled reports whether the component at index is hidden, and
// whether it's disabled, for state: by its own settings, or those of a
// component around it. fixed is whether it's hidden by a fixed value or a
// callback, its own or a component's around it, rather than by an Expression the
// browser follows.
func (t *tree) hiddenDisabled(ctx context.Context, index int, state *FormState) (hidden, disabled, fixed bool, err error) {
	here, err := t.contextAround(ctx, index, state)
	if err != nil {
		return false, false, false, err
	}

	flags, err := t.own(ctx, index, state)
	if err != nil {
		return false, false, false, err
	}

	fixed = here.where.rendersHidden || flags.hidden && flags.hiddenWhen == nil

	return here.where.hidden || flags.hidden, here.where.disabled || flags.disabled, fixed, nil
}

// usable reports whether the component at index can run a method. Hidden
// components and disabled actions requiring an enabled owner return 404. Other disabled
// components reject writes with a 403.
func (t *tree) usable(ctx context.Context, index int, state *FormState, writes bool) (usable, disabled bool, err error) {
	hidden, disabled, _, err := t.hiddenDisabled(ctx, index, state)
	action, isAction := t.entries[index].component.(actionComponent)

	switch {
	case err != nil || hidden || disabled && isAction && action.requiresEnabledOwner():
		return false, false, err
	case disabled && (writes || t.entries[index].recordAction != nil):
		return false, true, errDisabledComponent(ctx)
	}

	return true, disabled, nil
}

// pathLocked reports whether the user can't change the value at the state
// path path for state: whether every field there that's shown is disabled,
// or every field there when none is, counting a field hidden by a fixed
// value or a callback as disabled, since the browser never shows it. One
// hidden by an Expression may show in the browser, which changes its value. Fields
// share a state path when only one of them shows at a time.
func (t *tree) pathLocked(ctx context.Context, path string, state *FormState) (bool, error) {
	var all, shown []bool

	indexes := t.fieldsAt(path)

	for _, index := range indexes {
		hidden, disabled, fixed, err := t.hiddenDisabled(ctx, index, state)
		if err != nil {
			return false, err
		}

		all = append(all, disabled || fixed)

		// A field alone at its path is locked or not, whether it shows.
		if len(indexes) > 1 && !hidden {
			shown = append(shown, disabled)
		}
	}

	if len(shown) > 0 {
		all = shown
	}

	return len(all) > 0 && !slices.Contains(all, false), nil
}

// submittedAnyway reports whether the field at index, hidden or disabled as
// fieldResolved says, is submitted anyway: for each, whether it or a field
// around it, such as a repeater, opts in.
func (t *tree) submittedAnyway(ctx context.Context, index int, state *FormState, fieldResolved ResolvedField) (bool, error) {
	hidden, disabled := !fieldResolved.hidden, !fieldResolved.disabled

	for _, at := range append([]int{index}, t.ancestors(index)...) {
		field := t.entries[at].field
		if field == nil {
			continue
		}

		here := t.contextFor(ctx, at, state)

		var err error

		if !hidden {
			if hidden, err = field.submittedHidden.resolve(here, state); err != nil {
				return false, err
			}
		}

		if !disabled {
			if disabled, err = field.submittedDisabled.resolve(here, state); err != nil {
				return false, err
			}
		}

		if hidden && disabled {
			return true, nil
		}
	}

	return false, nil
}

// duplicateKeys returns the absolute keys that more than one component has,
// once each, without those inside a component that is already reported,
// whose keys repeat with it.
func (t *tree) duplicateKeys() []string {
	seen := map[string]bool{}

	var repeated []string

	for _, entry := range t.entries {
		key := entry.key
		if key == "" {
			continue
		}

		inside := slices.ContainsFunc(repeated, func(parent string) bool {
			return key == parent || strings.HasPrefix(key, parent+".")
		})

		if seen[key] && !inside {
			repeated = append(repeated, key)
		}

		seen[key] = true
	}

	return repeated
}

// mayBeDynamic reports whether a component with the absolute key key may be
// among those that a [ComponentBase.Schema] callback returns, which a
// static tree doesn't hold.
func (t *tree) mayBeDynamic(key string) bool {
	target := strings.Split(key, ".")
	for _, entry := range t.entries {
		if !entry.dynamic {
			continue
		}

		scope := cmp.Or(entry.key, strings.Join(entry.keys, "."))
		parts := strings.Split(scope, ".")

		// Static repeater items use `*` for any one item key.
		if scope == "" || len(target) > len(parts) && slices.EqualFunc(parts, target[:len(parts)], func(part, value string) bool {
			return part == "*" || part == value
		}) {
			return true
		}
	}

	return false
}

// A sibling can submit under the same state path without participating in
// this relationship. Only fields inside the relationship count. A linked
// layout also needs input, not just the fields restored during validation.
func (t *tree) hasSubmittedField(index int, submitted map[int]bool, linked bool) bool {
	for _, slot := range t.entries[index].slots {
		if t.hasSubmittedField(slot, submitted, linked) {
			return true
		}
	}
	for _, child := range t.entries[index].children {
		sent, participates := submitted[child]
		if participates && (!linked || sent) || t.hasSubmittedField(child, submitted, linked) {
			return true
		}
	}

	return false
}

// Snapshot the schema that was validated, before projection or transformations
// can remove a helper value or change a dynamic branch. Each item has its own
// snapshot; the original item schema remains available for recursive deletion.
func (t *tree) persistenceSchema(ctx context.Context, state *FormState, indexes []int, submitted map[int]bool) ([]Component, error) {
	components := []Component{}
	for _, index := range indexes {
		entry := &t.entries[index]
		if entry.field != nil {
			if len(entry.slots) > 0 {
				slots, err := t.persistenceSchema(ctx, state, entry.slots, submitted)
				if err != nil {
					return nil, err
				}
				components = append(components, slots...)
			}
			if _, participates := submitted[index]; !participates {
				continue
			}
			field := &persistenceField{Field: entry.field.Field, settings: *entry.field.fieldSettings, source: t.contextFor(ctx, index, copyState(state))}
			field.settings.contentSlots = nil
			if schema := entry.field.ItemSchema(); schema != nil {
				setting := *schema
				field.schema = &setting
			}
			if relationship := field.settings.relationship; relationship != nil {
				// Matched rows use their own snapshot, detached from the enclosing
				// fields. Keep their visibility and opt-ins for schema discovery only.
				hidden, err := t.schemaHidden(ctx, index, state)
				if err != nil {
					return nil, err
				}
				field.settings.hidden = fixed(hidden)
				local := *relationship
				local.source = field.source
				local.inheritedOptIn = t.maySubmitWhenHidden(entry.parent)
				local.itemSchemas = make([][]Component, 0, len(entry.children))
				local.itemSelectors = make([]any, 0, len(entry.children))
				for _, item := range entry.children {
					schema, err := t.persistenceSchema(ctx, state, t.entries[item].children, submitted)
					if err != nil {
						return nil, err
					}
					local.itemSchemas = append(local.itemSchemas, schema)
					local.itemSelectors = append(local.itemSelectors, state.Get(join(t.entries[item].path, "_record")))
				}
				field.settings.relationship = &local
			}
			components = append(components, field)
		} else if settings := settingsOf(entry.component); settings != nil {
			local := *settings
			hidden, err := t.hiddenByCallback(ctx, index, state)
			if err != nil {
				return nil, err
			}
			local.hidden = fixed(hidden)
			condition := true
			if local.relationship != nil {
				relationship := *local.relationship
				relationship.source = t.contextFor(ctx, index, copyState(state))
				local.relationship = &relationship
				relationship.excluded = !t.hasSubmittedField(index, submitted, relationship.link != nil)
				if relationship.link != nil && !relationship.excluded {
					hidden, disabled, _, err := t.hiddenDisabled(ctx, index, state)
					if err != nil {
						return nil, err
					}
					relationship.excluded = hidden || disabled
				}
				if !relationship.excluded {
					condition, err = local.relationshipCondition.resolve(relationship.source, state)
					if err != nil {
						return nil, err
					}
					if edit := editing(ctx); !condition && edit != nil && edit.changedChildren[t.editSingularPath(index, state, relationship.name)] != "" {
						return nil, errEditStructure
					}
				}
				local.relationshipCondition = fixed(condition)
				if !condition || relationship.excluded {
					// Removal reconstructs the original child schema independently of
					// write conditions and participation, including owned descendants.
					components = append(components, &persistenceGroup{componentSettings: local, source: t.contextFor(ctx, index, copyState(state))})
					continue
				}
			}
			schema, err := t.persistenceSchema(ctx, state, entry.children, submitted)
			if err != nil {
				return nil, err
			}
			local.schema = fixed(NewSchema(schema...))
			local.slots = nil
			components = append(components, &persistenceGroup{componentSettings: local, source: t.contextFor(ctx, index, copyState(state))})
		}
	}

	return components, nil
}
