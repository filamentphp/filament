package filament

import (
	"context"
	"encoding/json"
	"encoding/json/jsontext"
	"maps"
	"regexp"
	"slices"
	"strings"
	"sync"

	"go.laravel.com/ai"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
)

// AgentView describes a live view or an agent's saved analysis.
type AgentView struct {
	name   string
	result bool
	inputs map[string][]string
}

var numericAgentViewName = regexp.MustCompile(`^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$`)

// NewAgentView offers a live view backed by application data.
func NewAgentView(name string) *AgentView {
	if trimmed := strings.TrimSpace(name); trimmed == "" || numericAgentViewName.MatchString(trimmed) {
		panic("filament: give the agent view a non-numeric name")
	}

	return &AgentView{name: name, inputs: map[string][]string{}}
}

// NewAgentResult offers a saved analysis supplied by the agent.
func NewAgentResult(name string) *AgentView {
	view := NewAgentView(name)
	view.result = true

	return view
}

// Input requires a string from the given options, or free text when there are no options.
func (v *AgentView) Input(name string, options ...string) *AgentView {
	if trimmed := strings.TrimSpace(name); trimmed == "" || numericAgentViewName.MatchString(trimmed) {
		panic("filament: give the agent view input a non-numeric name")
	}
	v.inputs[name] = append([]string{}, options...)

	return v
}

func (v *AgentView) accepts(inputs map[string]any) bool {
	if inputs == nil || len(inputs) != len(v.inputs) {
		return false
	}
	for name, options := range v.inputs {
		value, ok := inputs[name].(string)
		if !ok || len(value) > 8000 || (len(options) > 0 && !slices.Contains(options, value)) {
			return false
		}
	}

	return true
}

type agentViewRequest struct {
	Name   string         `json:"name"`
	Inputs map[string]any `json:"inputs"`
	Result bool           `json:"result"`
}

func (s *agentSource) available(request *agentViewRequest) bool {
	view := s.views[request.Name]

	return view != nil && view.result == request.Result && view.accepts(request.Inputs)
}

const showViewName = "showView"

type showView struct {
	ai.DynamicTool
	views    map[string]*AgentView
	mu       sync.Mutex
	requests map[string]*agentViewRequest
}

func newShowView(ctx context.Context, views map[string]*AgentView) (*showView, error) {
	definitions := make(map[string]any, len(views))
	for name, view := range views {
		definitions[name] = map[string]any{"result": view.result, "inputs": view.inputs}
	}
	encoded, err := json.Marshal(definitions)
	if err != nil {
		return nil, err
	}
	description := localization.Get(ctx, "filament-panels::agent.view.tool", "views", string(encoded))
	show := &showView{views: views, requests: map[string]*agentViewRequest{}}
	show.DynamicTool = ai.Dynamic(showViewName, description, ai.Schema{Raw: map[string]any{"type": "object"}}, show.handle)

	return show, nil
}

// Give the provider a strict schema, but check the arguments in handle so an invalid
// request returns an unavailable acknowledgement instead of failing the entire turn.
func (s *showView) Spec() ai.ToolSpec {
	// Strict providers require every property, so each view needs its own closed input object.
	names := slices.Sorted(maps.Keys(s.views))
	inputs := make([]any, 0, len(names))
	for _, name := range names {
		view := s.views[name]
		properties := make(map[string]any, len(view.inputs))
		required := make([]string, 0, len(view.inputs))
		for field, options := range view.inputs {
			property := map[string]any{"type": "string"}
			if len(options) > 0 {
				property["enum"] = options
			}
			properties[field] = property
			required = append(required, field)
		}
		slices.Sort(required)
		inputs = append(inputs, map[string]any{
			"type": "object", "properties": properties, "required": required, "additionalProperties": false,
		})
	}
	spec := s.DynamicTool.Spec()
	spec.Schema.Raw = map[string]any{
		"type": "object",
		"properties": map[string]any{
			"view":   map[string]any{"type": "string", "enum": names},
			"inputs": map[string]any{"anyOf": inputs},
		},
		"required":             []string{"view", "inputs"},
		"additionalProperties": false,
	}

	return spec
}

func (s *showView) handle(ctx context.Context, raw jsontext.Value) (any, error) {
	var arguments map[string]any
	if err := json.Unmarshal(raw, &arguments); err != nil || len(arguments) != 2 {
		return localization.Get(ctx, "filament-panels::agent.view.not_shown"), nil
	}
	name, _ := arguments["view"].(string)
	inputs, _ := arguments["inputs"].(map[string]any)
	view := s.views[name]
	if view == nil || !view.accepts(inputs) {
		return localization.Get(ctx, "filament-panels::agent.view.not_shown"), nil
	}
	call, _ := ai.ToolContextFrom(ctx)
	s.mu.Lock()
	s.requests[call.CallID] = &agentViewRequest{Name: name, Inputs: inputs, Result: view.result}
	s.mu.Unlock()

	return localization.Get(ctx, "filament-panels::agent.view.requested"), nil
}

// Parallel tools can finish out of order. Keep the last valid call for each name
// in the position of its first valid call.
func (s *showView) collected(calls []ai.ToolCall) []*agentViewRequest {
	if s == nil {
		return nil
	}
	var views []*agentViewRequest
	positions := map[string]int{}
	for _, call := range calls {
		request := s.requests[call.ID]
		if call.Name != showViewName || request == nil {
			continue
		}
		if index, seen := positions[request.Name]; seen {
			views[index] = request
		} else {
			positions[request.Name] = len(views)
			views = append(views, request)
		}
	}

	return views
}
