package filament

import (
	"context"
	"errors"
	"maps"
	"reflect"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/history"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
)

func (r *Resource[T]) inspectionFacts(run *inspectionRun, placements *inspectionPlacements) map[string]any {
	access := map[string]any{
		"viewAny": noneFact(),
		"view":    noneFact(),
		"query":   noneFact(),
	}
	if r.authorizeResource != nil {
		access["viewAny"] = allowedFact(run, "AuthorizeResourceUsing() callback", r.AuthorizeViewAny)
	}
	if r.authorizeRecord != nil {
		access["view"] = run.dynamic("AuthorizeRecordUsing() callback", nil)
	}
	if len(r.modifiers) > 0 {
		access["query"] = run.dynamic("ModifyQueryUsing() callback", nil)
	}
	if run.panel.HasTenancy() {
		access["tenant"] = noneFact()
		if r.isScopedToTenant {
			access["tenant"] = fixedFact("scoped")
		}
	}

	facts := map[string]any{
		"model":          reflect.TypeFor[T]().String(),
		"access":         access,
		"reads":          r.inspectReads(run, placements),
		"readIdentifier": noneFact(),
		"liveUpdates":    noneFact(),
		"history":        noneFact(),
	}
	if r.version != nil {
		facts["readIdentifier"] = run.dynamic("ReadIdentifierUsing() callback", nil)
	}
	if registry, found := optionalServices[*subjects.Registry[Context]](run.ctx); found {
		if _, observed := registry.Models[reflect.TypeFor[T]()]; observed {
			facts["liveUpdates"] = fixedFact(true)
		}
	}
	if registry, found := optionalServices[history.Registry](run.ctx); found {
		if tracking := registry[reflect.TypeFor[T]()]; tracking != nil {
			when := noneFact()
			if history.HasCondition(tracking) {
				when = run.dynamic("When() callback", nil)
			}
			facts["history"] = map[string]any{
				"fields":        append([]string{}, tracking.GetFields()...),
				"withoutValues": append([]string{}, tracking.GetFieldsWithoutValues()...),
				"when":          when,
			}
		}
	}

	return facts
}

// inspectReads describes the record read, the default list and each named
// list, with the pages that show them and their API route.
func (r *Resource[T]) inspectReads(run *inspectionRun, placements *inspectionPlacements) map[string]any {
	var api API
	for _, registered := range run.panel.apis {
		if registered.resource == r {
			api = registered.API
			break
		}
	}
	reader := r.withoutTable()
	read := func(ui map[string]any, embedded map[string]any, route string, attributes func(context.Context) (map[string]resourceField, error), modifier func(context.Context, *RecordList) (*RecordList, error), modifierSource string) map[string]any {
		facts := map[string]any{}
		if embedded != nil {
			if ui == nil {
				ui = map[string]any{}
			}
			ui["embedded"] = embedded
		}
		if ui != nil {
			facts["ui"] = ui
		}
		if route == "" {
			return facts
		}

		exposed := map[string]any{"route": route, "attributes": reader.inspectAttributes(run, attributes)}
		if modifierSource != "" && r.source.dynamicDefaultList() {
			exposed["modifyList"] = run.dynamic("data source list callback", nil)
		} else if modifier != nil {
			exposed["modifyList"] = run.dynamic(modifierSource, nil)
		}
		facts["api"] = exposed

		return facts
	}

	// Record pages come from routes, so callbacks can't add more.
	recordUI := placements.uiFact(nil)
	if recordPages := placements.records[r]; recordPages != nil {
		recordUI = map[string]any{"pages": recordPages}
	}
	slug := r.resourceSlug()
	reads := map[string]any{
		"record": withData(read(recordUI, nil, run.routes.route(slug+".show"), func(ctx context.Context) (map[string]resourceField, error) {
			return reader.inspectedFields(ctx, intersectAllowed(api.only, api.recordOnly))
		}, nil, ""), r.inspectData(run, true, "")),
	}
	// Agent tools use the panel's API settings whether or not its routes are enabled.
	tools := placements.agentTools[slug]
	if r.attributes == nil {
		tools = nil
	}
	toolAPI := run.panel.toolAPIs[slug]
	agent := func(facts any, operation, list string, attributes func(context.Context) (map[string]resourceField, error)) {
		read, _ := facts.(map[string]any)
		if read == nil || len(tools[operation]) == 0 {
			return
		}
		read["agent"] = map[string]any{"tool": resourceToolName(slug, operation, list), "agents": tools[operation], "attributes": reader.inspectAttributes(run, attributes)}
	}
	agent(reads["record"], "read", "", func(ctx context.Context) (map[string]resourceField, error) {
		return reader.inspectedFields(ctx, intersectAllowed(toolAPI.only, toolAPI.recordOnly))
	})
	if r.source != nil && !r.source.supportsLists() {
		return reads
	}
	// The attributes a list read may return, without resolving the list, whose
	// sizes, sort and filters may run callbacks. Only a fixed DefaultList list
	// applies, since it runs no application code.
	listAttributes := func(api API, name string) func(context.Context) (map[string]resourceField, error) {
		return func(ctx context.Context) (map[string]resourceField, error) {
			read := api.listRead(name)
			definition := reader.listDefinition(name)
			if definition == nil {
				return nil, errors.New("filament: unknown resource list")
			}
			if name == "" && api.defaultFixed {
				override, err := read.override(ctx, NewRecordList())
				if err != nil {
					return nil, err
				}
				read.only = intersectAllowed(read.only, override.only)
			}

			only, err := reader.source.inspectedListOnly(ctx, intersectAllowed(definition.only, read.only))
			if err != nil {
				return nil, err
			}

			return reader.inspectedFields(ctx, only)
		}
	}
	if r.list != nil {
		modifier := api.defaultOverride
		if api.defaultFixed {
			modifier = nil
		}
		reads["list"] = withData(read(placements.uiFact(placements.reads[slug][""]), r.inspectEmbedded(run), run.routes.route(slug+".index"), listAttributes(api, ""), modifier, "DefaultList() callback"), r.inspectData(run, false, ""))
	}
	lists := map[string]any{}
	for _, name := range slices.Sorted(maps.Keys(r.lists)) {
		lists[name] = withData(read(placements.uiFact(placements.reads[slug][name]), nil, run.routes.route(slug+".lists."+name), listAttributes(api, name), api.listModifiers[name], "ModifyListUsing() callback"), r.inspectData(run, false, name))
	}
	if len(lists) > 0 {
		reads["lists"] = lists
	}

	agent(reads["list"], "list", "", listAttributes(toolAPI, ""))
	for _, name := range toolAPI.lists {
		agent(lists[name], "list", name, listAttributes(toolAPI, name))
	}

	return reads
}

func (s *DataSource) dynamicDefaultList() bool {
	return s != nil && s.defaultOverride != nil && !s.defaultFixed
}

// Provider limits apply to the default and named lists on both interfaces.
// Inspection may read a fixed snapshot, never a caller's callback.
func (s *DataSource) inspectedListOnly(ctx context.Context, only []string) ([]string, error) {
	if s == nil {
		return only, nil
	}
	if s.list != nil {
		only = intersectAllowed(only, s.list.only)
	}
	if s.defaultFixed {
		override, err := s.defaultOverride(ctx, NewRecordList())
		if err != nil {
			return nil, err
		}
		only = intersectAllowed(only, override.only)
	}

	return only, nil
}

// inspectEmbedded describes the route that serves the resource's table for
// embedding without a page, or returns nil when there's none.
func (r *Resource[T]) inspectEmbedded(run *inspectionRun) map[string]any {
	route := run.routes.route("embedded." + r.resourceSlug())
	table := r.embeddedTable()
	if route == "" || table == nil {
		return nil
	}

	when := noneFact()
	switch embeddable, fixed := table.embeddable.Value(); {
	case !fixed:
		when = run.dynamic("Embeddable() callback", nil)
	case !embeddable:
		return nil
	}

	return map[string]any{"route": route, "when": when}
}

// inspectAttributes describes the readable restriction of each attribute a
// read may return, listing callbacks without running them.
func (r *Resource[T]) inspectAttributes(run *inspectionRun, read func(context.Context) (map[string]resourceField, error)) any {
	if r.attributes == nil {
		return map[string]any{}
	}
	if r.attributesUsing {
		return unknownFact("Attributes() builds the attributes in a callback.")
	}

	fields, err := recovered(func() (map[string]resourceField, error) {
		return read(context.WithValue(run.ctx, inspectingReadability{}, true))
	})
	if err != nil {
		return unknownFact("Filament can't list the attributes: " + err.Error())
	}

	return r.declaredReadableFacts(run, func(name string) bool {
		_, readable := fields[name]

		return readable && isJSONAPIAttribute(name)
	})
}

// declaredReadableFacts describes the readable restriction of each declared
// attribute that keep accepts, leaving out those that are never readable.
func (r *Resource[T]) declaredReadableFacts(run *inspectionRun, keep func(string) bool) map[string]any {
	var definitions []ResourceAttribute
	if r.attributes != nil {
		definitions, _ = r.attributes(run.ctx)
	}
	facts := map[string]any{}
	for _, definition := range definitions {
		members := []*Attribute{}
		group := noneFact()
		switch definition := definition.(type) {
		case *Attribute:
			members = append(members, definition)
		case *AttributeGroup:
			members = definition.attributes
			group = readableFact(run, definition.readable, definition.readableUsing)
		}
		for _, attribute := range members {
			if !keep(attribute.name) {
				continue
			}
			if fact := combineReadable(group, readableFact(run, attribute.readable, attribute.readableUsing)); fact != nil {
				facts[attribute.name] = map[string]any{"readable": fact}
			}
		}
	}

	return facts
}

// readableFact describes a readable setting, or returns nil when it's never
// readable. A fixed setting ignores its context.
func readableFact(run *inspectionRun, readable func(context.Context) (bool, error), using bool) map[string]any {
	if !using {
		if allowed, err := isReadable(run.ctx, readable, false); err == nil && !allowed {
			return nil
		}

		return noneFact()
	}

	return run.dynamic("Readable() callback", func(ctx context.Context) (any, error) { return readable(ctx) })
}

// combineReadable combines a group's and an attribute's readable facts, since
// both must allow the read.
func combineReadable(group, attribute map[string]any) map[string]any {
	switch {
	case group == nil || attribute == nil:
		return nil
	case group["state"] == "none":
		return attribute
	case attribute["state"] == "none":
		return group
	}

	source, _ := group["source"].(string)
	if other, _ := attribute["source"].(string); other != "" {
		source += " and " + other
	}
	fact := map[string]any{"state": "dynamic", "source": source}
	groupResolved, groupOK := group["resolved"]
	attributeResolved, attributeOK := attribute["resolved"]
	if groupOK && attributeOK {
		fact["resolved"] = groupResolved == true && attributeResolved == true
	}

	return fact
}

// inspectPolicy describes the policy of a built-in resource action.
func (r *Resource[T]) inspectPolicy(run *inspectionRun, ability resourceAbility) map[string]any {
	switch {
	case ability == abilityRelationship:
		return run.dynamic("AuthorizeOptionUsing() callback", nil)
	case ability == abilityEdit && r.authorizeEdit != nil:
		return run.dynamic("AuthorizeEditUsing() callback", nil)
	case ability == abilityView && r.authorizeRecord != nil:
		return run.dynamic("AuthorizeRecordUsing() callback", nil)
	case ability == abilityDelete && r.authorizeDelete != nil:
		return run.dynamic("AuthorizeDeleteUsing() callback", nil)
	case ability == abilityReplicate && r.authorizeReplicate != nil:
		return run.dynamic("AuthorizeReplicateUsing() callback", nil)
	case ability == abilityCreate && r.authorizeCreate != nil:
		return allowedFact(run, "AuthorizeCreateUsing() callback", r.AuthorizeCreate)
	}

	return noneFact()
}

// inspectedFields is [Resource.fields] without attribute access decisions,
// which run the caller's callbacks.
func (r *Resource[T]) inspectedFields(ctx context.Context, only []string) (map[string]resourceField, error) {
	attributes, err := r.readableAttributes(ctx, only)
	if err != nil {
		return nil, err
	}

	return r.modelFields(ctx, slices.DeleteFunc(attributes, func(attribute *Attribute) bool {
		return strings.Contains(attribute.name, ".")
	}))
}
