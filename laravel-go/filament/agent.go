package filament

import (
	"context"
	"errors"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strings"

	"go.laravel.com/ai"
	"go.laravel.com/auth"

	"github.com/filamentphp/filament-laravel-go/internal/audience"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
)

// Agent answers questions on panel pages with a Laravel AI SDK text agent.
type Agent struct {
	advisor      ai.Definition[string]
	tools        func(*Context) ([]ai.Tool, error)
	dynamicTools bool
	views        func(*Context) ([]*AgentView, error)
	resources    func(*Context) (*ResourceTools, error)
	// fixedResources is the fixed ResourceTools value, which inspection lists without running callbacks.
	fixedResources *ResourceTools
	authorize      func(*Context, any) error
	audience       func(*Context) ([]string, error)
	tasks          func(*Context) (bool, error)
	taskActions    func(*Context) ([]string, error)
	taskAudience   func(*Context) ([]string, error)
}

// NewAgent uses the advisor's model and instructions for each turn, without the advisor's own tools.
func NewAgent(advisor ai.Definition[string]) *Agent {
	if advisor.Name() == "" {
		panic("filament: NewAgent needs a named agent from ai.Agent")
	}

	return &Agent{advisor: advisor}
}

// Tools offers read-only application tools that users may add to a turn on the original page.
// A callback receives the original page's context, including its record. The advisor's own tools are never offered.
func (a *Agent) Tools[V []ai.Tool | func(ctx *Context) ([]ai.Tool, error)](tools V) *Agent {
	fixed, ok := any(tools).([]ai.Tool)
	a.dynamicTools = !ok
	if ok {
		tools = any(slices.Clone(fixed)).(V)
	}
	a.tools = agentSetting[[]ai.Tool](tools, "Tools")

	return a
}

// Views offers live views and saved results in private conversations on the original page.
func (a *Agent) Views[V []*AgentView | func(ctx *Context) ([]*AgentView, error)](views V) *Agent {
	if fixed, ok := any(views).([]*AgentView); ok {
		views = any(slices.Clone(fixed)).(V)
	}
	a.views = agentSetting[[]*AgentView](views, "Views")

	return a
}

// ResourceTools offers tools under Access that read, list, create or update
// resource records. A callback receives the original page's context.
// NewResourceTools() without resources removes them.
func (a *Agent) ResourceTools[V *ResourceTools | func(ctx *Context) (*ResourceTools, error)](tools V) *Agent {
	a.fixedResources = nil
	if fixed, ok := any(tools).(*ResourceTools); ok {
		if fixed == nil {
			panic("filament: use NewResourceTools() to remove the agent's resource tools")
		}
		a.fixedResources = fixed.clone()
		tools = any(a.fixedResources).(V)
	}
	a.resources = agentSetting[*ResourceTools](tools, "ResourceTools")

	return a
}

func (a *Agent) agentViews(ctx *Context) (map[string]*AgentView, error) {
	definitions, err := resolveAgentSetting(ctx, a.views)
	if err != nil || len(definitions) == 0 {
		return nil, err
	}
	views := make(map[string]*AgentView, len(definitions))
	for _, view := range definitions {
		if view == nil || view.name == "" || views[view.name] != nil {
			return nil, errors.New("filament: each agent view needs a unique name")
		}
		views[view.name] = view
	}

	return views, nil
}

// agentTool is a tool offered under Access, with its label when it isn't the tool's name.
type agentTool struct {
	ai.Tool
	label   string
	changes bool
}

// agentTools returns the application tools, then the resource tools the caller may use.
func (a *Agent) agentTools(ctx *Context) ([]agentTool, error) {
	var offered []agentTool
	names := map[string]bool{}
	if a.tools != nil {
		tools, err := a.tools(ctx.Clone())
		if err != nil {
			return nil, err
		}
		for _, tool := range tools {
			if tool == nil {
				return nil, errors.New("filament: agent tools can't be nil")
			}
			name := tool.Spec().Name
			// Tasks offer their own tools under the names `askUser` and `requestAction`.
			if strings.TrimSpace(name) == "" || isBuiltInAgentTool(name) || name == "askUser" || name == "requestAction" || names[name] {
				return nil, fmt.Errorf("filament: the agent tool name %q is empty, reserved or already in use", name)
			}
			names[name] = true
			offered = append(offered, agentTool{Tool: tool})
		}
	}
	resources, err := resolveAgentSetting(ctx, a.resources)
	if err != nil || resources == nil || len(resources.resources) == 0 {
		return offered, err
	}
	memo := memoOf(ctx)
	if memo == nil || memo.request == nil || memo.panel == nil {
		return nil, errors.New("filament: agent resource tools need a panel request")
	}
	tools, err := resources.resolve(memo.request.WithContext(ctx), memo.panel, nil)
	if err != nil {
		return nil, err
	}
	for _, tool := range tools {
		name := tool.tool.Spec().Name
		if names[name] {
			return nil, fmt.Errorf("filament: the agent tool name %q is already in use by a resource tool", name)
		}
		names[name] = true
		offered = append(offered, agentTool{Tool: tool.tool, label: tool.label, changes: tool.makesChanges()})
	}

	return offered, nil
}

// AuthorizeUsing checks the current account and every proposed reader against a freshly loaded user.
func (a *Agent) AuthorizeUsing[U auth.Authenticatable](check func(ctx *Context, participant *U) error) *Agent {
	if check == nil {
		panic("filament: use WithoutAuthorizeUsing to remove the participant check")
	}
	a.authorize = func(ctx *Context, participant any) error {
		user, ok := participant.(*U)
		if !ok || user == nil {
			return auth.Allow(false)
		}

		return check(ctx, user)
	}

	return a
}

// WithoutAuthorizeUsing removes the participant check. Sharing answers requires one.
func (a *Agent) WithoutAuthorizeUsing() *Agent {
	a.authorize = nil

	return a
}

// AudienceUsing offers a separate conversation whose answers these users, including the author, can read.
func (a *Agent) AudienceUsing[U auth.Authenticatable](members func(ctx *Context) ([]U, error)) *Agent {
	if members == nil {
		panic("filament: use WithoutAudienceUsing to offer only private conversations")
	}
	a.audience = agentAudience(members)

	return a
}

func agentAudience[U auth.Authenticatable](members func(*Context) ([]U, error)) func(*Context) ([]string, error) {
	return func(ctx *Context) ([]string, error) {
		users, err := members(ctx)
		if err != nil {
			return nil, err
		}
		identities := make([]string, len(users))
		for index, user := range users {
			identities[index] = audience.Identity(user)
		}

		return identities, nil
	}
}

// WithoutAudienceUsing offers only private conversations.
func (a *Agent) WithoutAudienceUsing() *Agent {
	a.audience = nil

	return a
}

// Tasks lets users delegate a separate request to the queue.
func (a *Agent) Tasks[V bool | func(*Context) (bool, error)](enabled V) *Agent {
	a.tasks = agentSetting[bool](enabled, "Tasks")

	return a
}

// TaskActions offers registered record actions for explicit selection and confirmation.
func (a *Agent) TaskActions[V []string | func(*Context) ([]string, error)](names V) *Agent {
	a.taskActions = agentSetting[[]string](cloneStrings(names), "TaskActions")

	return a
}

// TaskAudienceUsing offers separate shared tasks with these participants, including the requester.
func (a *Agent) TaskAudienceUsing[U auth.Authenticatable](members func(*Context) ([]U, error)) *Agent {
	if members == nil {
		panic("filament: use WithoutTaskAudienceUsing to offer only private tasks")
	}
	a.taskAudience = agentAudience(members)

	return a
}

// WithoutTaskAudienceUsing offers only private tasks.
func (a *Agent) WithoutTaskAudienceUsing() *Agent {
	a.taskAudience = nil

	return a
}

type agentRegistration struct {
	agent    *Agent
	disabled bool
}

func (r agentRegistration) set() bool { return r.agent != nil || r.disabled }

// Agent adds Ask assistant to the topbar of this panel's pages.
func (p *Panel) Agent(agent *Agent) *Panel {
	if agent == nil {
		panic("filament: use WithoutAgent to remove the panel agent")
	}
	p.agent = agent

	return p
}

// WithoutAgent removes the panel agent.
func (p *Panel) WithoutAgent() *Panel {
	p.agent = nil

	return p
}

// Agent sets the default agent for this resource's pages.
func (r *Resource[T]) Agent(agent *Agent) *Resource[T] {
	if agent == nil {
		panic("filament: use WithoutAgent or InheritAgent instead of nil")
	}
	r.agent = agentRegistration{agent: agent}

	return r
}

// WithoutAgent disables the panel agent on this resource's pages unless a page sets its own agent.
func (r *Resource[T]) WithoutAgent() *Resource[T] {
	r.agent = agentRegistration{disabled: true}

	return r
}

// InheritAgent uses the panel's agent again.
func (r *Resource[T]) InheritAgent() *Resource[T] {
	r.agent = agentRegistration{}

	return r
}

// Agent overrides the resource or panel agent for this page.
func (p *Page) Agent(agent *Agent) *Page {
	if agent == nil {
		panic("filament: use WithoutAgent or InheritAgent instead of nil")
	}
	p.agent = agentRegistration{agent: agent}

	return p
}

// WithoutAgent disables new conversations, context sharing and access to conversations that used this page.
func (p *Page) WithoutAgent() *Page {
	p.agent = agentRegistration{disabled: true}

	return p
}

// InheritAgent uses the resource's or panel's agent again.
func (p *Page) InheritAgent() *Page {
	p.agent = agentRegistration{}

	return p
}

// AgentContext sets the values users may choose to share with the agent on this page.
func (p *Page) AgentContext(context *AgentContext) *Page {
	if context == nil {
		panic("filament: use WithoutAgentContext to share nothing")
	}
	p.agentContext = context.clone()

	return p
}

// WithoutAgentContext offers no page data to the agent.
func (p *Page) WithoutAgentContext() *Page {
	p.agentContext = nil

	return p
}

// agentFor returns the page's agent and the level that registered it: the page, its resource or the panel.
func (p *Panel) agentFor(page *Page) (*Agent, string) {
	if page.agent.set() {
		return page.agent.agent, "page"
	}
	if resource, ok := page.resource.(agentResource); ok && resource.agentRegistration().set() {
		return resource.agentRegistration().agent, "resource"
	}
	if p.agent != nil {
		return p.agent, "panel"
	}

	return nil, ""
}

// AgentContext lists the values users may let the agent read on a page.
type AgentContext struct {
	page                func(*Context) (map[string]any, error)
	defaultPage         func(*Context) (map[string]any, error)
	record              agentFields
	selection           func(*Context) ([]any, error)
	selectionAttributes func(*Context) ([]string, error)
	drafts              []agentDraft
	table               string
	isTableDefault      bool
}

type agentFields struct {
	optional func(*Context) ([]string, error)
	defaults func(*Context) ([]string, error)
}

type agentDraft struct {
	agentFields
	form     string
	editable func(*Context) ([]string, error)
}

// NewAgentContext starts without any choices.
func NewAgentContext() *AgentContext { return &AgentContext{} }

func (c *AgentContext) clone() *AgentContext {
	clone := *c
	clone.drafts = slices.Clone(c.drafts)

	return &clone
}

func agentSetting[T any](setting any, method string) func(*Context) (T, error) {
	switch value := setting.(type) {
	case func(*Context) (T, error):
		if value == nil {
			panic("filament: " + method + " takes a callback, not nil")
		}

		return value
	case T:
		return func(*Context) (T, error) { return value, nil }
	}

	panic("unreachable")
}

// Page offers named values from this page.
func (c *AgentContext) Page[V map[string]any | func(*Context) (map[string]any, error)](values V) *AgentContext {
	c.page = agentPageValues(values, "Page")

	return c
}

// DefaultPage preselects named values for new private conversations, taking precedence over Page for the same name.
func (c *AgentContext) DefaultPage[V map[string]any | func(*Context) (map[string]any, error)](values V) *AgentContext {
	c.defaultPage = agentPageValues(values, "DefaultPage")

	return c
}

func agentPageValues[V map[string]any | func(*Context) (map[string]any, error)](values V, method string) func(*Context) (map[string]any, error) {
	if fixed, ok := any(values).(map[string]any); ok {
		values = any(maps.Clone(fixed)).(V)
	}

	return agentSetting[map[string]any](values, method)
}

// Record offers readable attributes of the resource record in the route.
func (c *AgentContext) Record[V []string | func(*Context) ([]string, error)](attributes V) *AgentContext {
	c.record.optional = agentSetting[[]string](cloneStrings(attributes), "Record")

	return c
}

// DefaultRecord preselects readable attributes of the route's record for new private conversations.
func (c *AgentContext) DefaultRecord[V []string | func(*Context) ([]string, error)](attributes V) *AgentContext {
	c.record.defaults = agentSetting[[]string](cloneStrings(attributes), "DefaultRecord")

	return c
}

// Selection offers the readable attributes of each permitted record from these keys as a separate choice.
func (c *AgentContext) Selection[K []int | []int64 | []string | func(*Context) ([]int, error) | func(*Context) ([]int64, error) | func(*Context) ([]string, error), A []string | func(*Context) ([]string, error)](keys K, attributes A) *AgentContext {
	switch value := any(keys).(type) {
	case []int:
		c.selection = agentKeys(agentSetting[[]int](slices.Clone(value), "Selection"))
	case []int64:
		c.selection = agentKeys(agentSetting[[]int64](slices.Clone(value), "Selection"))
	case []string:
		c.selection = agentKeys(agentSetting[[]string](slices.Clone(value), "Selection"))
	case func(*Context) ([]int, error):
		c.selection = agentKeys(agentSetting[[]int](value, "Selection"))
	case func(*Context) ([]int64, error):
		c.selection = agentKeys(agentSetting[[]int64](value, "Selection"))
	case func(*Context) ([]string, error):
		c.selection = agentKeys(agentSetting[[]string](value, "Selection"))
	}
	c.selectionAttributes = agentSetting[[]string](cloneStrings(attributes), "Selection")

	return c
}

func agentKeys[K any](keys func(*Context) ([]K, error)) func(*Context) ([]any, error) {
	return func(ctx *Context) ([]any, error) {
		resolved, err := keys(ctx)
		if err != nil {
			return nil, err
		}
		selection := make([]any, len(resolved))
		for index, key := range resolved {
			selection[index] = key
		}

		return selection, nil
	}
}

func cloneStrings[V []string | func(*Context) ([]string, error)](value V) V {
	if fixed, ok := any(value).([]string); ok {
		return any(slices.Clone(fixed)).(V)
	}

	return value
}

// Table lets the agent read applied filters and sorting and suggest changes to the table with this key.
func (c *AgentContext) Table(key string) *AgentContext {
	if key == "" {
		panic("filament: use WithoutTable to remove the table choice")
	}
	c.table = key
	c.isTableDefault = false

	return c
}

// DefaultTable replaces the table choice and preselects it for new private conversations.
func (c *AgentContext) DefaultTable(key string) *AgentContext {
	c.Table(key)
	c.isTableDefault = true

	return c
}

// WithoutTable removes the table choice.
func (c *AgentContext) WithoutTable() *AgentContext {
	c.table = ""
	c.isTableDefault = false

	return c
}

// Draft offers individual unsaved fields of the form with this key, by state path.
func (c *AgentContext) Draft[V []string | func(*Context) ([]string, error)](form string, fields V) *AgentContext {
	c.draft(form).optional = agentSetting[[]string](cloneStrings(fields), "Draft")

	return c
}

// EditableDraft offers unsaved fields and lets the agent request edits to selected text fields without saving the form.
func (c *AgentContext) EditableDraft[V []string | func(*Context) ([]string, error)](form string, fields V) *AgentContext {
	c.draft(form).editable = agentSetting[[]string](cloneStrings(fields), "EditableDraft")

	return c
}

// DefaultDraft preselects unsaved fields of the form for new private conversations.
func (c *AgentContext) DefaultDraft[V []string | func(*Context) ([]string, error)](form string, fields V) *AgentContext {
	c.draft(form).defaults = agentSetting[[]string](cloneStrings(fields), "DefaultDraft")

	return c
}

func (c *AgentContext) draft(form string) *agentDraft {
	if index := slices.IndexFunc(c.drafts, func(existing agentDraft) bool { return existing.form == form }); index >= 0 {
		return &c.drafts[index]
	}
	c.drafts = append(c.drafts, agentDraft{form: form})

	return &c.drafts[len(c.drafts)-1]
}

// agentResource is how agents read a resource without knowing its model type.
type agentResource interface {
	agentRegistration() agentRegistration
	agentModel() reflect.Type
	agentRecord(ctx *Context, page *Page) (*agentRecord, error)
	actionIdentifier(ctx *Context) (string, error)
	agentSelection(ctx *Context, keys []any, attributes []string) ([]Record, error)
	agentAllows(ctx context.Context, record any) (bool, error)
}

type agentRecord struct {
	ctx      *Context
	instance any
	identity string
	read     func(attributes []string) (*Record, error)
}

func (r *Resource[T]) agentRegistration() agentRegistration { return r.agent }

func (r *Resource[T]) agentModel() reflect.Type { return reflect.TypeFor[T]() }

func (r *Resource[T]) agentRecord(ctx *Context, page *Page) (*agentRecord, error) {
	var record *T
	var err error
	if page.bindsRecord() {
		// The route key can be another record's primary key.
		record, err = page.recordContext(ctx).Subject[T]()
	} else {
		record, err = r.findViewableRecord(ctx, ctx.Request().PathValue("record"))
	}
	if err != nil || record == nil {
		return nil, err
	}
	here := recordContext(ctx, record)
	identity, err := here.CollaborationScope(true, "")
	if err != nil || identity == "" {
		return nil, err
	}
	key, err := r.actionSubjectKey(here)
	if err != nil {
		return nil, err
	}

	return &agentRecord{ctx: here, instance: record, identity: identity, read: func(attributes []string) (*Record, error) {
		return r.Find(ctx, key, attributes...)
	}}, nil
}

func (r *Resource[T]) agentSelection(ctx *Context, requested []any, attributes []string) ([]Record, error) {
	selection, err := r.SelectRecords(ctx, requested)
	if err != nil {
		return nil, err
	}
	var records []Record
	seen := map[string]bool{}
	for _, value := range requested {
		key, err := keys.Model(value)
		if err != nil {
			return nil, err
		}
		if _, selected := selection.targets[key]; !selected || seen[key] {
			continue
		}
		seen[key] = true
		record, err := r.Find(ctx, key, attributes...)
		if err != nil {
			return nil, err
		}
		if record != nil {
			records = append(records, *record)
		}
	}

	return records, nil
}

func (r *Resource[T]) agentAllows(ctx context.Context, record any) (bool, error) {
	// Access to a nested record requires access to each of its parents. The
	// request verified them for its viewer, so check them again for this user.
	if r.parent != nil {
		parent, err := r.verifiedParent(ctx)
		if err != nil || parent == nil {
			return false, err
		}
		if allowed, err := r.parent.parent.(agentResource).agentAllows(ctx, parent); err != nil || !allowed {
			return false, err
		}
	}
	if allowed, err := r.CanViewAny(ctx); err != nil || !allowed {
		return false, err
	}
	if instance, ok := record.(*T); ok && instance != nil {
		return r.CanView(ctx, instance)
	}

	return true, nil
}
