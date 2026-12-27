package history

import (
	"context"
	"reflect"
	"strings"

	store "github.com/filamentphp/filament-laravel-go/internal/history"
	"go.laravel.com/auth"
)

// Actor identifies a user, agent or process without serializing the user's attributes.
type Actor struct {
	Kind  string  `json:"kind"`
	Name  string  `json:"name"`
	Guard *string `json:"guard"`
	Type  *string `json:"type"`
}

// User identifies a user by concrete type and authentication ID under the web guard.
func User(user auth.Authenticatable) Actor {
	typeOf := reflect.Indirect(reflect.ValueOf(user)).Type()
	id := user.AuthIdentifier()
	if strings.TrimSpace(id) == "" {
		panic("filament: a user needs an identifier")
	}

	return Actor{Kind: "user", Name: id, Guard: new("web"), Type: new(typeOf.PkgPath() + "." + typeOf.Name())}
}

// WithGuard identifies a user authenticated by a different guard.
func (a Actor) WithGuard(guard string) Actor {
	if a.Kind != "user" || strings.TrimSpace(guard) == "" {
		panic("filament: WithGuard requires a user and a nonempty guard")
	}
	a.Guard = &guard

	return a
}

// Process identifies an automated process.
func Process(name string) Actor { return Actor{Kind: "process", Name: name} }

// Agent identifies an agent.
func Agent(name string) Actor { return Actor{Kind: "agent", Name: name} }

// Change describes writes performed within Run.
type Change struct {
	source           string
	requester, actor *Actor
	guard            string
	group, reason    *string
}

// NewChange starts a change with unknown requester and performer.
func NewChange(source string) *Change {
	if strings.TrimSpace(source) == "" {
		panic("filament: a change needs a source")
	}

	return &Change{source: source}
}

// RequestedBy records the user who initiated the work.
func (c *Change) RequestedBy(user auth.Authenticatable) *Change {
	c.requester = new(User(user))

	return c
}

// RequestedByGuard replaces the requesting user's default web guard.
func (c *Change) RequestedByGuard(guard string) *Change {
	if strings.TrimSpace(guard) == "" {
		panic("filament: a user needs a guard")
	}
	c.guard = guard

	return c
}

// PerformedBy records the actor that executed the write.
func (c *Change) PerformedBy(actor Actor) *Change {
	if strings.TrimSpace(actor.Name) == "" {
		panic("filament: an actor needs an identifier")
	}
	c.actor = &actor

	return c
}

// Group associates related changes by ID.
func (c *Change) Group(id string) *Change {
	c.group = &id

	return c
}

// Reason describes why the change was made.
func (c *Change) Reason(reason string) *Change {
	c.reason = &reason

	return c
}

// Run passes a context carrying this change to the callback. Nested calls leave the caller's context intact.
func (c *Change) Run(ctx context.Context, callback func(context.Context) error) error {
	change := *c
	if change.requester != nil && change.guard != "" {
		change.requester = new(change.requester.WithGuard(change.guard))
	}

	return callback(store.WithChange(ctx, change))
}
