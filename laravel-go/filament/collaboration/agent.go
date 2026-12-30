package collaboration

import (
	"encoding/json"
	"net/http"

	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
)

func (c *conversation[U]) agent(ctx *filament.Context) (*filament.DiscussionAgent, error) {
	if !c.replyable || c.discussion.allowAgentParticipation == nil {
		return nil, nil
	}
	allowed, err := c.discussion.allowAgentParticipation(ctx.Clone(), c.participant)
	if err != nil || !allowed {
		return nil, err
	}

	return ctx.DiscussionAgent(c.scope, c.discussion.Key())
}

func (c *conversation[U]) askAgent(ctx *filament.Context, arguments map[string]any) (any, error) {
	agent, err := c.agent(ctx)
	if err != nil {
		return nil, err
	}
	if agent == nil || arguments["agent"] != agent.Key {
		return nil, auth.Deny(localization.Get(ctx, "filament-panels::agent.errors.unavailable"))
	}
	if selected, exists := arguments["mentions"]; exists {
		if items, ok := selected.([]any); !ok || len(items) != 0 {
			return nil, web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Get(ctx, "filament-schemas::components.discussion.validation.mentions"))
		}
	}
	question, err := c.post(ctx, arguments)
	if err != nil {
		return nil, err
	}

	// The question is already saved. Never ask the browser to retry it when only the answer failed.
	replyTo, _ := arguments["replyTo"].(string)
	posted, err := c.answer(ctx, agent, question.(string), replyTo)
	if err != nil {
		laravel.Report(ctx, err)
	}

	return posted, nil
}

func (c *conversation[U]) answer(ctx *filament.Context, agent *filament.DiscussionAgent, question, replyTo string) (bool, error) {
	here, current, err := c.reauthorize(ctx, agent)
	if err != nil || current == nil {
		return false, err
	}
	prompt, err := current.store.body(here, question)
	if err != nil {
		return false, err
	}
	if replyTo != "" {
		parent, err := current.store.body(here, replyTo)
		if err != nil {
			return false, err
		}
		encoded, err := json.Marshal(struct {
			ReplyTo  string `json:"replyTo"`
			Question string `json:"question"`
		}{parent, prompt})
		if err != nil {
			return false, err
		}
		prompt = string(encoded)
	}
	answer, err := agent.Prompt(here, prompt)
	if err != nil || answer == "" {
		return false, err
	}

	here, current, err = c.reauthorize(ctx, agent)
	if err != nil || current == nil {
		return false, err
	}
	_, err = current.save(here, agentAuthor, answer, question, []string{})

	return err == nil, err
}

func (c *conversation[U]) reauthorize(ctx *filament.Context, agent *filament.DiscussionAgent) (*filament.Context, *conversation[U], error) {
	here, source, err := agent.Resolve(ctx)
	discussion, ok := source.(*Discussion[U])
	if err != nil || !ok {
		return nil, nil, err
	}
	current, err := discussion.conversation(here)
	if err != nil || current == nil || current.scope != c.scope {
		return nil, nil, err
	}
	registration, err := current.agent(here)
	if err != nil || registration == nil || registration.Key != agent.Key {
		return nil, nil, err
	}
	if resolved, err := current.store.resolved(here); err != nil || resolved {
		return nil, nil, err
	}

	return here, current, nil
}
