package filament

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strings"

	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/routing"
	"go.laravel.com/web"
)

// Inspection describes which interfaces expose a panel's reads and actions,
// and the restrictions each one applies, without running an action or
// reading a record. Make one with [Panel.Inspect].
type Inspection struct {
	panel    *Panel
	user     any
	withUser func(context.Context) context.Context
	state    map[string]any
}

// InspectionFacts are an inspection's facts, nested in groups, as JSON
// decodes them, so a saved inspection compares equal to a fresh one.
type InspectionFacts map[string]any

// InspectionChange is a fact, or a whole group of facts, that differs
// between two inspections. A group that appears or disappears is one change.
type InspectionChange struct {
	Path   string `json:"path"`
	Before any    `json:"before"`
	After  any    `json:"after"`
}

// Inspect returns an inspection of the panel. Its facts are available once
// the panel is registered.
func (p *Panel) Inspect() *Inspection {
	return &Inspection{panel: p}
}

// As returns a copy that resolves dynamic settings for user. Inspection runs
// their callbacks, which may query the database, but never loads a record, so
// a setting that needs one stays unresolved.
func (i *Inspection) As[U auth.Authenticatable](user *U) *Inspection {
	inspection := *i
	inspection.user = user
	inspection.withUser = func(ctx context.Context) context.Context { return auth.WithUser(ctx, user) }

	return &inspection
}

// State returns a copy that resolves form field settings with this form
// state, used with [Inspection.As].
func (i *Inspection) State(state map[string]any) *Inspection {
	inspection := *i
	inspection.state = maps.Clone(state)

	return &inspection
}

// Facts returns the facts for the application in ctx. It fails unless the
// panel is registered in that application.
func (i *Inspection) Facts(ctx context.Context) (InspectionFacts, error) {
	registry, found := optionalServices[*inspectedPanels](ctx)
	if !found || registry.panels[i.panel.id] != i.panel {
		return nil, fmt.Errorf("filament: register panel %q before inspecting it", i.panel.id)
	}

	run := &inspectionRun{ctx: ctx, panel: i.panel, routes: registry.routes[i.panel], state: i.state}
	if i.withUser != nil {
		run.ctx, run.user, run.resolved = i.withUser(ctx), i.user, true
	}

	encoded, err := json.Marshal(i.panel.inspectionFacts(run))
	if err != nil {
		return nil, err
	}
	var facts InspectionFacts

	return facts, json.Unmarshal(encoded, &facts)
}

// Compare lists each fact or group of facts that differs in after, in path
// order. Either side may be an inspection saved as JSON.
func (f InspectionFacts) Compare(after InspectionFacts) []InspectionChange {
	var changes []InspectionChange
	compareFacts(map[string]any(f), map[string]any(after), "", &changes)

	return changes
}

func compareFacts(before, after any, path string, changes *[]InspectionChange) {
	beforeGroup, beforeIsGroup := inspectionGroup(before)
	afterGroup, afterIsGroup := inspectionGroup(after)
	if beforeIsGroup && afterIsGroup {
		keys := slices.Sorted(maps.Keys(beforeGroup))
		for key := range afterGroup {
			if _, shared := beforeGroup[key]; !shared {
				keys = append(keys, key)
			}
		}
		slices.Sort(keys)
		for _, key := range keys {
			compareFacts(beforeGroup[key], afterGroup[key], strings.TrimPrefix(path+"."+key, "."), changes)
		}

		return
	}

	if !reflect.DeepEqual(before, after) {
		*changes = append(*changes, InspectionChange{Path: path, Before: before, After: after})
	}
}

// inspectionGroup returns value when it groups more facts, rather than being
// a fact or a list.
func inspectionGroup(value any) (map[string]any, bool) {
	group, ok := value.(map[string]any)
	_, fact := group["state"]

	return group, ok && len(group) > 0 && !fact
}

// inspectedPanels holds the panels each application registers and their API
// routes, by panel.
type inspectedPanels struct {
	panels map[string]*Panel
	routes map[*Panel]*inspectedRoutes
}

// inspectedRoutes holds a panel's API routes by name, such as
// `projects.show` or `projects.actions.rename`, and the path they start with,
// each embedded resource table's route, such as `embedded.projects`, and
// each resource data source's route, such as `data.projects`.
type inspectedRoutes struct {
	base   string
	byName map[string]*routing.Route
}

// add records an API route, whose path follows the API's base path.
func (r *inspectedRoutes) add(name, path string, route *routing.Route) {
	r.byName[name] = route
	if r.base == "" {
		_, target, _ := strings.Cut(routeString(route), " ")
		r.base = strings.TrimSuffix(target, path)
	}
}

// route returns the route's methods and path, such as
// `GET /api/staff/projects/{key}`, or "" when there's none.
func (r *inspectedRoutes) route(name string) string {
	if route := r.byName[name]; route != nil {
		return routeString(route)
	}

	return ""
}

// routeString formats a route as its methods and path, without the host of a
// domain-bound route, whose pattern holds no slash.
func routeString(route *routing.Route) string {
	methods, target, _ := strings.Cut(route.String(), " ")
	if index := strings.Index(target, "/"); index > 0 {
		target = target[index:]
	}

	return methods + " " + target
}

// optionalServices returns the application's services of type T, when a
// package registered them.
func optionalServices[T any](ctx context.Context) (services T, found bool) {
	defer func() {
		if recover() != nil {
			found = false
		}
	}()

	return laravel.ServicesOf[T](ctx), true
}

// inspectionRun is one inspection of a panel, resolved for a user when
// resolved is true.
type inspectionRun struct {
	ctx      context.Context
	panel    *Panel
	routes   *inspectedRoutes
	resolved bool
	user     any
	state    map[string]any
}

var errInspectedUserType = errors.New("filament: the inspected user isn't the panel's user type")

func noneFact() map[string]any { return map[string]any{"state": "none"} }

func fixedFact(value any) map[string]any { return map[string]any{"state": "fixed", "value": value} }

func unknownFact(reason string) map[string]any {
	return map[string]any{"state": "unknown", "reason": reason}
}

// dynamic describes a setting that a callback or expression decides, named
// by source, and resolves it for the user with resolve, unless it's nil.
// Only on/off and numeric results are reported, which can't carry record data,
// and a failure leaves the fact unresolved.
func (r *inspectionRun) dynamic(source string, resolve func(context.Context) (any, error)) map[string]any {
	fact := map[string]any{"state": "dynamic", "source": source}
	if !r.resolved || resolve == nil {
		return fact
	}

	resolved, err := recovered(func() (any, error) { return resolve(r.ctx) })
	if err != nil {
		return fact
	}
	switch reflect.ValueOf(resolved).Kind() {
	case reflect.Bool, reflect.Int, reflect.Int8, reflect.Int16, reflect.Int32, reflect.Int64,
		reflect.Uint, reflect.Uint8, reflect.Uint16, reflect.Uint32, reflect.Uint64, reflect.Float32, reflect.Float64:
		fact["resolved"] = resolved
	}

	return fact
}

// recovered runs application code for inspection, which reports a panic as
// a setting it can't resolve or describe.
func recovered[T any](call func() (T, error)) (result T, err error) {
	defer func() {
		if caught := recover(); caught != nil {
			err = fmt.Errorf("filament: an inspected callback panicked: %v", caught)
		}
	}()

	return call()
}

// context returns a [Context] holding the inspection's form state, for the
// callbacks of fields and actions.
func (r *inspectionRun) context(ctx context.Context) *Context {
	return newContext(ctx, NewFormState(r.state))
}

// settingFact describes a setting named after its setter, such as
// RequiresConfirmation, that may be a callback or an [Expression].
func settingFact[T any](run *inspectionRun, setting Prop[T], name string) map[string]any {
	resolve := func(ctx context.Context) (any, error) { return setting.Resolve(run.context(ctx)) }
	switch {
	case setting.using != nil:
		return run.dynamic(name+"() callback", resolve)
	case setting.expr != nil:
		return run.dynamic(name+"() expression", resolve)
	case reflect.ValueOf(&setting.value).Elem().IsZero():
		return noneFact()
	}

	return fixedFact(setting.value)
}

// allowedFact describes an authorization callback, resolving its decision as
// true or false. A failure other than a denial leaves it unresolved.
func allowedFact(run *inspectionRun, source string, authorize func(context.Context) error) map[string]any {
	return run.dynamic(source, func(ctx context.Context) (any, error) { return resourceAllowed(authorize(ctx)) })
}

func (p *Page) inspectAccess(run *inspectionRun) map[string]any {
	if p.authorizeAccess != nil {
		// A record page's own check receives its record, which inspection doesn't have.
		if p.bindsRecord() {
			return run.dynamic("AuthorizeAccess() callback", nil)
		}

		return allowedFact(run, "AuthorizeAccess() callback", p.AccessAuthorization)
	}
	if p.fixedAccess == nil {
		return noneFact()
	}
	allowed, err := p.CanAccess(run.ctx)
	if err != nil {
		return unknownFact("The page access check failed.")
	}

	return fixedFact(allowed)
}

// inspectionPlacements are the pages that place each registered action and
// resource list, and the pages that build part of their content in a callback.
type inspectionPlacements struct {
	panel *Panel
	// agentTools lists, by resource slug and operation, where agents offer resource tools.
	agentTools map[string]map[string][]string
	pageAccess map[string]map[string]any
	records    map[ResourceReader][]string
	actions    map[actionLookup]actionPlacements
	reads      map[string]map[string][]string
	unknown    []string
}

type actionPlacements struct {
	pages   []string
	actions []actionPlacement
}

type actionPlacement interface {
	inspectPlacement(*inspectionRun) map[string]any
}

func (s *inspectionPlacements) addAction(lookup actionLookup, page string, action actionPlacement) {
	found := s.actions[lookup]
	found.pages = appendPage(found.pages, page)
	found.actions = append(found.actions, action)
	s.actions[lookup] = found
}

func (p *Panel) findPlacements(run *inspectionRun) *inspectionPlacements {
	placements := &inspectionPlacements{
		panel:      p,
		pageAccess: map[string]map[string]any{}, records: map[ResourceReader][]string{},
		actions: map[actionLookup]actionPlacements{}, reads: map[string]map[string][]string{},
	}
	for _, page := range p.pages {
		fact := page.inspectAccess(run)
		placements.pageAccess[page.slug] = fact
		if run.resolved && (fact["resolved"] == false || fact["value"] == false) {
			continue
		}
		if page.resource != nil && strings.Contains(page.slug, "{record}") {
			placements.records[page.resource] = appendPage(placements.records[page.resource], page.slug)
		}
		resolved, err := resolveTree(page.pageSchema(), nil, resolveMode{page: true, actionPage: page, protectsEditors: page.protectsEditors})
		if err != nil {
			placements.markUnknown(page.slug)

			continue
		}
		placements.walk(resolved, page.slug)
	}
	// Embedded schemas place components outside any page.
	for _, schema := range p.embeddableSchemas {
		name := "_schemas/" + schema.name
		resolved, err := resolveTree(schema, nil, resolveMode{page: true})
		if err != nil {
			placements.markUnknown(name)

			continue
		}
		placements.walk(resolved, name)
	}

	return placements
}

func (s *inspectionPlacements) walk(resolved *tree, page string) {
	for index := range resolved.entries {
		entry := &resolved.entries[index]
		switch component := entry.component.(type) {
		case *Action:
			if component.lookup != nil {
				s.addAction(*component.lookup, page, component)
			}
		case *BulkAction:
			table, _ := resolved.actionTable(index)
			if table == nil || table.list == nil {
				break
			}
			resource := s.panel.resources[table.list.slug]
			// A delete bulk action without its own callback runs the resource's registered delete.
			template, err := component.registeredDelete(resource)
			if err != nil {
				s.markUnknown(page)

				break
			}
			if template != nil {
				s.addAction(actionLookup{source: resource, name: template.GetKey(), template: template}, page, component)

				break
			}
			if component.template == nil {
				break
			}
			name := component.template.GetKey()
			if resource != nil && resource.action(name).template == component.template {
				s.addAction(actionLookup{source: resource, name: name, template: component.template}, page, component)
			}
		case *Table:
			if list := component.list; list != nil {
				if s.reads[list.slug] == nil {
					s.reads[list.slug] = map[string][]string{}
				}
				s.reads[list.slug][list.name] = appendPage(s.reads[list.slug][list.name], page)
				for _, tab := range component.tabs {
					s.reads[list.slug][tab.list] = appendPage(s.reads[list.slug][tab.list], page)
				}
			}
		}

		if entry.dynamic && !resolved.isDefaultEmptyState(index) {
			s.markUnknown(page)
		}

		for _, name := range slices.Sorted(maps.Keys(entry.surfaces)) {
			modal := entry.surfaces[name]
			content, fixed := modal.schema.Value()
			if !fixed {
				s.markUnknown(page)

				continue
			}
			components := slices.Clone(content.children())
			components = append(components, modal.footer.children()...)
			for _, action := range modal.extraFooterActions {
				components = append(components, action)
			}
			surface, err := resolveTree(NewSchema(components...), nil, resolveMode{modal: modal, protectsEditors: resolved.protectsEditors})
			if err != nil {
				s.markUnknown(page)

				continue
			}
			s.walk(surface, page)
		}
	}
}

// isDefaultEmptyState reports whether the entry is a table's default empty
// state, whose callback only builds an empty state component.
func (t *tree) isDefaultEmptyState(index int) bool {
	entry := &t.entries[index]
	child, slotted := entry.component.(*slot)
	if !slotted || child.name != "emptyState" || entry.parent < 0 {
		return false
	}
	table, ok := t.entries[entry.parent].component.(*Table)

	return ok && table.emptyState == nil
}

func (s *inspectionPlacements) markUnknown(page string) {
	s.unknown = appendPage(s.unknown, page)
}

func appendPage(pages []string, page string) []string {
	if slices.Contains(pages, page) {
		return pages
	}

	return append(pages, page)
}

// uiFact lists the pages that place a read or action, or explains why
// Filament can't tell. A page built in a callback may also place it, so a list
// of other pages is incomplete. It returns nil when no page places it.
func (s *inspectionPlacements) uiFact(pages []string) map[string]any {
	var unknown []string
	for _, page := range s.unknown {
		if !slices.Contains(pages, page) {
			unknown = append(unknown, page)
		}
	}
	if len(unknown) == 0 {
		if pages == nil {
			return nil
		}

		return map[string]any{"pages": pages}
	}

	reason := "Pages [" + strings.Join(unknown, ", ") + "] build part of their content in a callback."
	if len(unknown) == 1 {
		reason = "Page [" + unknown[0] + "] builds part of its content in a callback."
	}
	if pages != nil {
		reason = "Placed on [" + strings.Join(pages, ", ") + "]. " + reason
	}

	return map[string]any{"pages": unknownFact(reason)}
}

func (p *Panel) inspectionFacts(run *inspectionRun) map[string]any {
	placements := p.findPlacements(run)

	access, authentication := noneFact(), noneFact()
	if p.auth != nil {
		access, authentication = p.auth.inspectAccess(run), fixedFact("user")
	}
	ui := map[string]any{
		"path":           p.path,
		"authentication": authentication,
		"access":         access,
		"pageAccess":     placements.pageAccess,
		"middleware":     middlewareFact(p.uiMiddleware()),
	}
	interfaces := map[string]any{"ui": ui}
	if p.hasAPIRoutes() {
		interfaces["api"] = map[string]any{
			"path":           run.routes.base,
			"authentication": fixedFact("user"),
			"access":         access,
			"middleware":     middlewareFact(slices.Concat(p.apiMiddleware, p.middleware)),
			"openApi":        p.hasOpenAPI,
		}
	}
	if p.verification && p.auth != nil {
		verification := p.auth.inspectEmailVerification(run)
		ui["emailVerification"] = verification
		if api, ok := interfaces["api"].(map[string]any); ok {
			api["emailVerification"] = verification
		}
	}

	if locations := p.inspectAgentTools(run, placements); len(locations) > 0 {
		interfaces["agent"] = map[string]any{"resourceTools": locations}
	}

	facts := map[string]any{"panel": p.id, "interfaces": interfaces}
	resources := map[string]any{}
	for _, resource := range p.orderedResources {
		slug := resource.resourceSlug()
		resourceFacts := resource.inspectionFacts(run, placements)
		actions := map[string]any{}
		for name, action := range resource.registeredActions() {
			var api map[string]string
			if route := run.routes.route(slug + ".actions." + name); route != "" {
				api = map[string]string{"route": route, "results": run.routes.route(slug + ".results." + name)}
			}
			actions[name] = action.inspectionFacts(run, resource, placements, api)
			var operation string
			if write := action.template.resourceAction; write != nil {
				switch {
				case name == "create" && write.ability == abilityCreate:
					operation = "create"
				case name == "edit" && write.ability == abilityEdit:
					operation = "update"
				}
			}
			if agents := placements.agentTools[slug][operation]; operation != "" && len(agents) > 0 {
				// Writable attributes depend on access, as for API writes.
				actions[name].(map[string]any)["agent"] = map[string]any{"tool": slug + "_" + operation, "agents": agents, "input": action.template.inspectInput(run)}
			}
		}
		if len(actions) > 0 {
			resourceFacts["actions"] = actions
		}
		resources[slug] = resourceFacts
	}
	if len(resources) > 0 {
		facts["resources"] = resources
	}

	actions := map[string]any{}
	for name, action := range p.actionRegistry {
		actions[name] = action.inspectionFacts(run, nil, placements, nil)
	}
	if len(actions) > 0 {
		facts["actions"] = actions
	}

	return facts
}

// inspectAgentTools lists where agents offer resource tools, by location, and
// records them by resource and operation, without running ResourceTools()
// callbacks.
func (p *Panel) inspectAgentTools(run *inspectionRun, placements *inspectionPlacements) map[string]any {
	type owner struct {
		location string
		agent    *Agent
	}
	owners := []owner{{"panel", p.agent}}
	for _, resource := range p.orderedResources {
		if agent, ok := resource.(agentResource); ok {
			owners = append(owners, owner{"resources." + resource.resourceSlug(), agent.agentRegistration().agent})
		}
	}
	for _, page := range p.pages {
		if fact := placements.pageAccess[page.slug]; run.resolved && (fact["resolved"] == false || fact["value"] == false) {
			continue
		}
		owners = append(owners, owner{"pages." + page.slug, page.agent.agent})
	}

	locations := map[string]any{}
	placements.agentTools = map[string]map[string][]string{}
	for _, owner := range owners {
		if owner.agent == nil || owner.agent.resources == nil {
			continue
		}
		fixed := owner.agent.fixedResources
		if fixed == nil {
			locations[owner.location] = unknownFact("ResourceTools() lists the tools in a callback.")

			continue
		}
		if len(fixed.resources) == 0 {
			continue
		}
		value := map[string][]string{}
		for _, selection := range fixed.resources {
			value[selection.slug] = slices.Clone(selection.operations)
			if placements.agentTools[selection.slug] == nil {
				placements.agentTools[selection.slug] = map[string][]string{}
			}
			for _, operation := range selection.operations {
				placements.agentTools[selection.slug][operation] = append(placements.agentTools[selection.slug][operation], owner.location)
			}
		}
		locations[owner.location] = fixedFact(value)
	}

	return locations
}

// uiMiddleware is the middleware of the panel's pages beyond the app's web
// group: a custom middleware group's, then the panel's own.
func (p *Panel) uiMiddleware() []web.Middleware {
	if p.middlewareGroup == nil {
		return p.middleware
	}

	return slices.Concat(*p.middlewareGroup, p.middleware)
}

func middlewareFact(middleware []web.Middleware) map[string]any {
	if len(middleware) == 0 {
		return noneFact()
	}

	return unknownFact("Filament can't tell what [" + strings.Join(web.Stack(middleware).Names(), ", ") + "] checks.")
}

func (r actionRegistry) registeredActions() actionRegistry { return r }
