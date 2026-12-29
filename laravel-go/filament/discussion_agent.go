package filament

import (
	"context"
	"errors"
	"reflect"
	"strings"
	"sync/atomic"
	"unicode/utf8"

	"go.laravel.com/ai"
)

// DiscussionAgent is internal to Filament components. It has no conversation or page data.
type DiscussionAgent struct {
	Key          string
	origin       ComponentOrigin
	source       string
	query        string
	advisor      ai.Definition[string]
	instructions string
}

// DiscussionAgent resolves the page's registration independently of the timeline's subject.
func (c *Context) DiscussionAgent(scope, source string) (*DiscussionAgent, error) {
	origin := CaptureComponentOrigin(c)
	if origin == nil {
		return nil, nil
	}
	memo := memoOf(c)
	registration, err := resolveAgentRegistration(c.Context, memo.panel, memo.page)
	if err != nil || registration == nil {
		return nil, err
	}
	instructions, ok := discussionInstructions(registration.agent.advisor)
	if !ok {
		return nil, nil
	}

	return &DiscussionAgent{
		Key: agentHash(scope, origin.Component, source, registration.location.Key), origin: *origin, source: source,
		query: registration.location.Query, advisor: registration.agent.advisor, instructions: instructions,
	}, nil
}

// Resolve reloads the caller before running the original page's policies and component callbacks.
// The source must still verify its audience and the current registration.
func (a *DiscussionAgent) Resolve(ctx *Context) (*Context, TimelineSource, error) {
	memo := memoOf(ctx)
	login, ok := memo.panel.auth.(agentLogin)
	if !ok {
		return nil, nil, nil
	}
	caller, err := login.agentParticipant(ctx, login.agentIdentity(ctx), allowAgentParticipant)
	if err != nil || caller == nil {
		return nil, nil, err
	}
	request := memo.request.WithContext(caller.as(memo.request.Context()))
	if memo.panel.HasTenancy() {
		// The original membership check closes over the tenant as it was at request start.
		original, _ := ctx.Value(tenantKey{}).(*identifiedTenant)
		current, err := memo.panel.tenancy.identify(request, memo.panel, memo.panel.auth.currentUser(request), request.PathValue("tenant"))
		if err != nil || original == nil || current == nil || !sameSelector(current.key, original.key) {
			return nil, nil, originError(err)
		}
		current.signature = original.signature
		request = request.WithContext(context.WithValue(request.Context(), tenantKey{}, current))
	}
	bound, err := a.origin.bindWithQuery(memo.panel.withMemo(request, memo.page), memo.panel, a.query)
	if err != nil || bound == nil || bound.disabled {
		return nil, nil, err
	}
	timeline, ok := bound.component.(interface{ TimelineSource(string) TimelineSource })
	if !ok {
		return nil, nil, nil
	}

	return bound.ctx, timeline.TimelineSource(a.source), nil
}

// Prompt runs a single text-only step, without SDK conversation storage or tool approvals.
func (a *DiscussionAgent) Prompt(ctx context.Context, question string) (string, error) {
	restrict := func(_ context.Context, step *ai.PendingStep) error {
		if !withoutTargetOptions(reflect.ValueOf(step.Provider), 0) {
			return errors.New("filament: discussion agents require provider targets without request options")
		}
		step.Instructions = a.instructions
		step.Messages = []ai.Message{ai.UserMessage(question)}
		step.Tools = nil
		step.ToolChoice = ai.ToolChoiceNone
		step.ProviderOptions = nil

		return nil
	}
	pending := guardedPrompt(a.advisor, question, restrict, func(context.Context, ai.ToolCall, ai.NextTool) (ai.ToolResult, error) {
		return ai.ToolResult{}, errAgentToolUnavailable
	})

	// A middleware can skip the provider entirely or rewrite its answer on the way out.
	var completed atomic.Pointer[string]
	verify := ai.Middleware{Step: func(ctx context.Context, step *ai.PendingStep, next ai.NextStep) (ai.StepOutcome, error) {
		outcome, err := next(ctx, step)
		if err == nil && outcome.Step.FinishReason == ai.FinishStop && len(outcome.Step.ToolCalls) == 0 {
			completed.Store(new(outcome.Step.Text))
		}

		return outcome, err
	}}
	response, err := pending.Use(verify).MaxSteps(1).Run(ctx)
	if err != nil || response == nil {
		return "", err
	}
	answer := completed.Load()
	if answer == nil || *answer != response.Text || len(response.Steps) != 1 || response.StoppedBy != ai.StoppedNatural || response.FinishReason != ai.FinishStop ||
		len(response.Steps[0].ToolCalls) != 0 || len(response.Steps[0].ToolResults) != 0 || len(response.PendingApprovals) != 0 ||
		response.ConversationID != "" || utf8.RuneCountInString(response.Text) > 5000 {
		return "", nil
	}

	return strings.TrimSpace(response.Text), nil
}

// The SDK has no instructions getter and runs preparation hooks before our first guard.
// Read the immutable definition, excluding structured output whose repair bypasses middleware.
func discussionInstructions(advisor ai.Definition[string]) (string, bool) {
	definition := reflect.ValueOf(advisor)
	if definition.Kind() != reflect.Struct {
		return "", false
	}
	configuration, schema := definition.FieldByName("cfg"), definition.FieldByName("schema")
	if configuration.Kind() != reflect.Struct || schema.Kind() != reflect.Pointer || schema.Type() != reflect.TypeFor[*ai.Schema]() || !schema.IsNil() {
		return "", false
	}
	if !withoutTargetOptions(configuration.FieldByName("provider"), 0) {
		return "", false
	}
	instructions := configuration.FieldByName("instructions")

	return instructions.String(), instructions.Kind() == reflect.String
}

// The SDK merges target options after step middleware, allowing them to replace input,
// history or tools. It exposes no getter. Check every failover target without reading
// credentials or changing providers, and fail closed if the SDK layout changes.
func withoutTargetOptions(target reflect.Value, depth int) bool {
	if depth > 8 || target.Kind() != reflect.Struct || target.Type() != reflect.TypeFor[ai.ProviderTarget]() {
		return false
	}
	options, failover := target.FieldByName("options"), target.FieldByName("failover")
	if !options.IsValid() || options.Type() != reflect.TypeFor[map[string]any]() || options.Len() != 0 ||
		!failover.IsValid() || failover.Type() != reflect.TypeFor[[]ai.ProviderTarget]() {
		return false
	}
	for index := range failover.Len() {
		if !withoutTargetOptions(failover.Index(index), depth+1) {
			return false
		}
	}

	return true
}
