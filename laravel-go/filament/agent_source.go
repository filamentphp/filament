package filament

import (
	"cmp"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"net/url"
	"slices"
	"strings"

	"go.laravel.com/ai"
	"go.laravel.com/auth"
	"go.laravel.com/str"

	"github.com/filamentphp/filament-laravel-go/internal/audience"
)

type agentChoice struct {
	Key       string `json:"key"`
	Kind      string `json:"kind"`
	Field     string `json:"field"`
	Label     string `json:"label"`
	Component string `json:"component,omitempty"`
	Editable  bool   `json:"editable,omitzero"`
	Changes   bool   `json:"changes,omitzero"`
}

// agentTarget is a setting the agent may suggest, and the suggestion once it has a value.
type agentTarget struct {
	Kind string `json:"kind"`
	// Choice is the draft choice the suggestion belongs to, including its subject identity.
	Choice    string          `json:"choice,omitempty"`
	Component string          `json:"component"`
	Field     string          `json:"field"`
	Label     string          `json:"label"`
	Filter    string          `json:"filter,omitempty"`
	Original  json.RawMessage `json:"original,omitzero"`
	Value     *string         `json:"value,omitzero"`
}

func (t agentTarget) name() string {
	if t.Filter != "" {
		return t.Kind + ":" + t.Component + ":" + t.Filter + ":" + t.Field
	}

	return t.Kind + ":" + t.Component + ":" + t.Field
}

type agentMember struct {
	hash, identity, id, name string
	as                       func(context.Context) context.Context
}

// agentLogin reloads participants as the panel's user type.
type agentLogin interface {
	agentIdentity(ctx context.Context) string
	agentParticipant(ctx *Context, identity string, check func(*Context, any) error) (*agentMember, error)
}

func (l *PanelLogin[U]) agentIdentity(ctx context.Context) string {
	if auth.ID(ctx) == "" {
		return ""
	}

	return audience.Identity(*auth.User[U](ctx))
}

func (l *PanelLogin[U]) agentParticipant(ctx *Context, identity string, check func(*Context, any) error) (*agentMember, error) {
	user, err := ctx.CollaborationParticipant(identity, func(here *Context, participant *U) error { return check(here, participant) })
	if err != nil || user == nil {
		return nil, err
	}

	return &agentMember{
		hash: agentHash(identity), identity: identity, id: (*user).AuthIdentifier(), name: audience.DisplayName(ctx, user),
		as: func(ctx context.Context) context.Context { return auth.WithUser(ctx, user) },
	}, nil
}

func agentHash(parts ...any) string {
	sum := sha256.Sum256(fmt.Appendf(nil, "%q", parts))

	return hex.EncodeToString(sum[:])
}

type agentLocation struct {
	Key     string            `json:"key"`
	Page    string            `json:"page"`
	Record  string            `json:"record"`
	Parents map[string]string `json:"parents,omitempty"`
	Query   string            `json:"query,omitempty"`
	Used    []string          `json:"used"`
}

// agentSource is what one page offers an agent, resolved for the current viewer.
type agentSource struct {
	agent        *Agent
	key, title   string
	location     agentLocation
	choices      []agentChoice
	defaults     []string
	values       map[string]any
	targets      map[string]func() (map[string]agentTarget, error)
	tools        map[string]ai.Tool
	views        map[string]*AgentView
	participants agentMembers
	tasks        *taskSource
}

func (s *agentSource) choice(key string) (agentChoice, bool) {
	index := slices.IndexFunc(s.choices, func(choice agentChoice) bool { return choice.Key == key })
	if index < 0 {
		return agentChoice{}, false
	}

	return s.choices[index], true
}

type agentMembers []*agentMember

func (m agentMembers) hashes() []string {
	hashes := make([]string, len(m))
	for index, participant := range m {
		hashes[index] = participant.hash
	}

	return hashes
}

func (m agentMembers) find(hash string) *agentMember {
	for _, participant := range m {
		if participant.hash == hash {
			return participant
		}
	}

	return nil
}

func (s *agentSource) add(kind, field string, value any, component string, preselected bool) string {
	return s.addFor(kind, field, value, component, "", preselected)
}

// addFor binds the choice to a logical subject, such as a draft's record, so a changed subject fails closed.
func (s *agentSource) addFor(kind, field string, value any, component, subject string, preselected bool) string {
	var owner any
	if component != "" {
		owner = component
	}
	key := agentHash(s.key, kind, owner, field)
	if subject != "" {
		key = agentHash(s.key, kind, owner, field, subject)
	}
	s.choices = append(s.choices, agentChoice{Key: key, Kind: kind, Field: field, Label: str.Headline(field), Component: component})
	s.values[key] = value
	if preselected {
		s.defaults = append(s.defaults, key)
	}

	return key
}

// agentQuery keeps the page's own query without the method continuation signature.
func agentQuery(raw string) string {
	var kept []string
	for part := range strings.SplitSeq(raw, "&") {
		name, _, _ := strings.Cut(part, "=")
		if unescaped, err := url.QueryUnescape(name); part == "" || (err == nil && unescaped == "_filament") {
			continue
		}
		kept = append(kept, part)
	}

	return strings.Join(kept, "&")
}

func allowAgentParticipant(*Context, any) error { return nil }

func resolveAgentSetting[T any](ctx *Context, setting func(*Context) (T, error)) (T, error) {
	if setting == nil {
		var zero T

		return zero, nil
	}

	return setting(ctx.Clone())
}

func (f agentFields) resolve(ctx *Context) ([]string, map[string]bool, error) {
	defaults, err := resolveAgentSetting(ctx, f.defaults)
	if err != nil {
		return nil, nil, err
	}
	optional, err := resolveAgentSetting(ctx, f.optional)
	if err != nil {
		return nil, nil, err
	}

	var fields []string
	preselected := make(map[string]bool, len(defaults)+len(optional))
	for index, group := range [][]string{defaults, optional} {
		for _, field := range group {
			if _, seen := preselected[field]; !seen {
				preselected[field] = index == 0
				fields = append(fields, field)
			}
		}
	}

	return fields, preselected, nil
}

type resolvedAgent struct {
	agent    *Agent
	ctx      *Context
	location agentLocation
	login    agentLogin
	current  *agentMember
	resource agentResource
	record   *agentRecord
}

// Resolve access without loading a private conversation's audience, data or tools.
func resolveAgentRegistration(ctx context.Context, panel *Panel, page *Page) (*resolvedAgent, error) {
	agent, level := panel.agentFor(page)
	login, ok := panel.auth.(agentLogin)
	if agent == nil || page.simple || !ok {
		return nil, nil
	}
	here := newContext(ctx, nil)
	resource, _ := page.resource.(agentResource)
	request := memoOf(ctx).request
	var record *agentRecord
	if resource != nil && strings.Contains(page.slug, "{record}") {
		var err error
		record, err = resource.agentRecord(here, page)
		if err != nil || record == nil {
			return nil, err
		}
		here = record.ctx
	}
	if directory, err := here.CollaborationDirectory(); err != nil || directory == "" {
		return nil, err
	}
	check := agent.authorize
	if check == nil {
		check = allowAgentParticipant
	}
	current, err := login.agentParticipant(here, login.agentIdentity(here), check)
	if err != nil || current == nil {
		return nil, err
	}

	location := agentLocation{Page: panel.pageRouteName(page), Record: request.PathValue("record"), Query: agentQuery(request.URL.RawQuery)}
	if parents := routeParents(request); len(parents) > 0 {
		location.Parents = parents
	}
	var model, identity string
	if resource != nil {
		model = resource.agentModel().PkgPath() + "." + resource.agentModel().Name()
	}
	if record != nil {
		identity = record.identity
	}
	parts := []any{location.Page, location.Record, location.Query, level, agent.advisor.Name(), model, identity}
	if location.Parents != nil {
		parts = append(parts, fmt.Sprint(location.Parents))
	}
	location.Key = agentHash(parts...)

	return &resolvedAgent{agent: agent, ctx: here, location: location, login: login, current: current, resource: resource, record: record}, nil
}

// Tasks never need the browser's drafts or table controls. Resolving their tree
// would also render the inbox while the inbox is resolving a task on this page.
func resolveAgentSource(ctx context.Context, panel *Panel, page *Page, browser bool) (*agentSource, error) {
	registration, err := resolveAgentRegistration(ctx, panel, page)
	if err != nil || registration == nil {
		return nil, err
	}
	agent, here, resource, record := registration.agent, registration.ctx, registration.resource, registration.record
	source := &agentSource{
		agent: agent, location: registration.location, key: registration.location.Key,
		values: map[string]any{}, targets: map[string]func() (map[string]agentTarget, error){}, tools: map[string]ai.Tool{},
	}
	if source.participants, err = registration.participants(agent.audience); err != nil {
		return nil, err
	}
	if source.tasks, err = registration.taskSource(); err != nil {
		return nil, err
	}
	source.title = page.localizedTitle(ctx)
	if record != nil {
		source.title += " #" + source.location.Record
	}
	if source.views, err = agent.agentViews(here); err != nil {
		return nil, err
	}
	tools, err := agent.agentTools(here)
	if err != nil {
		return nil, err
	}
	for _, tool := range tools {
		source.tools[source.add("tool", tool.Spec().Name, nil, "", false)] = tool.Tool
		choice := &source.choices[len(source.choices)-1]
		choice.Label = cmp.Or(tool.label, choice.Label)
		choice.Changes = tool.changes
	}

	settings := page.agentContext
	if settings == nil {
		return source, nil
	}
	defaults, err := resolveAgentSetting(here, settings.defaultPage)
	if err != nil {
		return nil, err
	}
	values, err := resolveAgentSetting(here, settings.page)
	if err != nil {
		return nil, err
	}
	for _, field := range slices.Sorted(maps.Keys(defaults)) {
		source.add("page", field, defaults[field], "", true)
	}
	for _, field := range slices.Sorted(maps.Keys(values)) {
		if _, preselected := defaults[field]; !preselected {
			source.add("page", field, values[field], "", false)
		}
	}
	if record != nil {
		attributes, preselected, err := settings.record.resolve(here)
		if err != nil {
			return nil, err
		}
		if len(attributes) > 0 {
			read, err := record.read(attributes)
			if err != nil {
				return nil, err
			}
			for _, attribute := range attributes {
				if read == nil {
					break
				}
				if value, ok := read.Attributes[attribute]; ok {
					source.add("record", attribute, value, "", preselected[attribute])
				}
			}
		}
	}
	if resource != nil && settings.selection != nil {
		keys, err := settings.selection(here.Clone())
		if err != nil {
			return nil, err
		}
		if len(keys) > 0 {
			attributes, err := settings.selectionAttributes(here.Clone())
			if err != nil {
				return nil, err
			}
			selected, err := resource.agentSelection(here, keys, attributes)
			if err != nil {
				return nil, err
			}
			for _, record := range selected {
				var names []string
				for _, attribute := range attributes {
					if _, ok := record.Attributes[attribute]; ok && !slices.Contains(names, attribute) {
						names = append(names, attribute)
					}
				}
				if len(names) > 0 {
					source.add("selection", fmt.Sprintf("#%v: %s", record.Key, strings.Join(names, ", ")), record.Attributes, "", false)
				}
			}
		}
	}
	if !browser || settings.table == "" && len(settings.drafts) == 0 {
		return source, nil
	}

	state := NewFormState(nil)
	resolved, err := page.tree(ctx, state)
	if err != nil {
		return nil, err
	}
	if key := settings.table; key != "" {
		if index := resolved.indexOf(key); index >= 0 {
			if table, ok := resolved.entries[index].component.(*Table); ok {
				if hidden, disabled, _, err := resolved.hiddenDisabled(ctx, index, state); err != nil {
					return nil, err
				} else if !hidden && !disabled {
					choice := source.add("table", key, nil, key, settings.isTableDefault)
					source.targets[choice] = func() (map[string]agentTarget, error) {
						// Only the controls resolve. Records never load for the agent.
						controls, err := table.controls(resolved.contextFor(ctx, index, state))
						if err != nil {
							return nil, err
						}
						encoded, err := json.Marshal(controls)
						if err != nil {
							return nil, err
						}
						var props map[string]any
						if err := json.Unmarshal(encoded, &props); err != nil {
							return nil, err
						}

						return agentTableTargets(key, props), nil
					}
				}
			}
		}
	}
	for _, draft := range settings.drafts {
		if err := source.addDraft(ctx, here, resolved, state, draft); err != nil {
			return nil, err
		}
	}

	return source, nil
}

// addDraft evaluates the field list with the page's own record context, here, and
// reads the fields through the form's own binding.
func (s *agentSource) addDraft(ctx context.Context, here *Context, resolved *tree, pageState *FormState, draft agentDraft) error {
	index := resolved.indexOf(draft.form)
	if index < 0 {
		return nil
	}
	form := resolved.entries[index].form()
	if form == nil || resolved.entries[index].key != draft.form {
		return nil
	}
	if hidden, disabled, _, err := resolved.hiddenDisabled(ctx, index, pageState); err != nil || hidden || disabled {
		return err
	}
	_, preselected, err := draft.resolve(here)
	if err != nil {
		return err
	}
	fields, err := resolveAgentSetting(here, draft.editable)
	if err != nil {
		return err
	}
	editable := make(map[string]bool, len(fields))
	for _, field := range fields {
		editable[field] = true
	}

	bound, err := form.bound(ctx, draft.form)
	if err != nil {
		return err
	}
	subject, ok, err := agentFormSubject(bound, form)
	if err != nil || !ok {
		return err
	}
	state, err := form.initialState(bound, draft.form)
	if err != nil {
		return err
	}
	formTree, err := form.tree(bound, draft.form, state)
	if err != nil {
		return err
	}
	for _, field := range formTree.fields() {
		entry := &formTree.entries[field]
		isDefault, offered := preselected[entry.path]
		if (!offered && !editable[entry.path]) || entry.itemSchema() != nil || entry.upload != nil {
			continue
		}
		if hidden, disabled, _, err := formTree.hiddenDisabled(bound, field, state); err != nil || hidden || disabled {
			if err != nil {
				return err
			}

			continue
		}
		fieldContext := formTree.contextFor(bound, field, state)
		share, suggest, err := agentFieldAccess(entry.component, fieldContext)
		if err != nil {
			return err
		}
		if !share {
			continue
		}
		label, err := entry.field.label.resolve(fieldContext, state)
		if err != nil {
			return err
		}
		choice := s.addFor("draft", entry.path, nil, draft.form, subject, isDefault)
		s.choices[len(s.choices)-1].Label = label
		if suggest {
			s.choices[len(s.choices)-1].Editable = editable[entry.path]
			target := agentTarget{Kind: "draft", Choice: choice, Component: draft.form, Field: entry.path, Label: label}
			s.targets[choice] = func() (map[string]agentTarget, error) {
				return map[string]agentTarget{"draft:" + draft.form + ":" + entry.path: target}, nil
			}
		}
	}

	return nil
}

func agentFieldAccess(component Component, ctx *Context) (share, suggest bool, err error) {
	switch input := component.(type) {
	case interface {
		AgentDraft(*Context) (bool, bool, error)
	}:
		return input.AgentDraft(ctx)
	case interface{ CanPreserveValue(*Context) (bool, error) }:
		share, err = input.CanPreserveValue(ctx)
		return share, false, err
	}

	return true, false, nil
}

// agentFormSubject identifies the form's saved record and its explicit subject key.
// It declines a blank subject key, and a bound subject that has neither a model
// identity nor a subject key, so drafts never attach to an unidentified subject.
func agentFormSubject(ctx *Context, form *formSettings) (string, bool, error) {
	record, err := ctx.CollaborationScope(true, "")
	if err != nil {
		return "", false, err
	}
	var parts []string
	if record != "" {
		parts = append(parts, "record:"+record)
	}
	if form.subjectKey != nil {
		key, err := form.subjectKey.Resolve(ctx)
		if err != nil {
			return "", false, err
		}
		if strings.TrimSpace(key) == "" {
			return "", false, nil
		}
		parts = append(parts, "key:"+key)
	} else if record == "" && ctx.subjectInstance() != nil {
		return "", false, nil
	}
	if len(parts) > 0 && ctx.subject != nil {
		parts = append([]string{"type:" + ctx.subject.subjectType.PkgPath() + "." + ctx.subject.subjectType.Name()}, parts...)
	}

	return strings.Join(parts, "\x00"), true, nil
}

func agentTableTargets(component string, table map[string]any) map[string]agentTarget {
	targets := map[string]agentTarget{}
	for _, group := range []string{"columns", "sorts"} {
		controls, _ := table[group].([]any)
		for _, value := range controls {
			control, _ := value.(map[string]any)
			name, named := control["name"].(string)
			label, labelled := control["label"].(string)
			if sortable, _ := control["sortable"].(bool); (group == "sorts" || sortable) && named && labelled {
				targets["sort:"+component+":"+name] = agentTarget{Kind: "sort", Component: component, Field: name, Label: label}
			}
		}
	}
	forms := map[string]any{"": table["filters"]}
	filterForms, _ := table["filterForms"].(map[string]any)
	for filter, fields := range filterForms {
		if filter != "" {
			forms[filter] = fields
		}
	}
	for filter, value := range forms {
		fields, _ := value.([]any)
		for _, value := range fields {
			field, _ := value.(map[string]any)
			props, _ := field["props"].(map[string]any)
			name, named := props["name"].(string)
			label, labelled := props["label"].(string)
			kind, _ := field["type"].(string)
			hidden, _ := field["hidden"].(bool)
			disabled, _ := props["disabled"].(bool)
			readOnly, _ := props["readOnly"].(bool)
			if !named || !labelled || hidden || disabled || readOnly {
				continue
			}
			// Only the inputs the browser can apply are suggested, as in `ui/react/agent-table.ts`.
			switch kind {
			case "text-input":
				if slices.Contains([]any{"password", "integer", "numeric"}, props["type"]) {
					continue
				}
			case "select":
				multiple, _ := props["multiple"].(bool)
				searchesServer, _ := props["searchesServer"].(bool)
				searchesPages, _ := props["searchesPages"].(bool)
				if multiple || searchesServer || searchesPages {
					continue
				}
			default:
				continue
			}
			key := "filter:" + component + ":" + name
			if filter != "" {
				key = "filter:" + component + ":" + filter + ":" + name
			}
			targets[key] = agentTarget{Kind: "filter", Component: component, Field: name, Label: label, Filter: filter}
		}
	}

	return targets
}

// participants returns the whole fixed audience, or none when anyone in it lacks access.
func (r *resolvedAgent) participants(membersUsing func(*Context) ([]string, error)) (agentMembers, error) {
	if membersUsing == nil {
		return nil, nil
	}
	ctx, agent, login, resource, record := r.ctx, r.agent, r.login, r.resource, r.record
	if agent.authorize == nil {
		return nil, errors.New("filament: sharing answers requires a participant check with AuthorizeUsing")
	}
	identities, err := membersUsing(ctx.Clone())
	if err != nil {
		return nil, err
	}
	var instance any
	if record != nil {
		instance = record.instance
	}
	members := map[string]*agentMember{}
	for _, identity := range identities {
		member, err := login.agentParticipant(ctx, identity, agent.authorize)
		if err != nil || member == nil {
			return nil, err
		}
		if resource != nil {
			allowed, err := resource.agentAllows(member.as(ctx), instance)
			if err != nil || !allowed {
				return nil, err
			}
		}
		members[member.hash] = member
	}
	participants := make([]*agentMember, 0, len(members))
	for _, hash := range slices.Sorted(maps.Keys(members)) {
		participants = append(participants, members[hash])
	}

	return participants, nil
}
