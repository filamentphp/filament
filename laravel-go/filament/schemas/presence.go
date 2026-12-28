package schemas

import (
	"errors"
	"strings"

	"go.laravel.com/auth"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/audience"
	"github.com/filamentphp/filament-laravel-go/internal/collaboration"
	"github.com/filamentphp/filament-laravel-go/internal/presence"
)

// Presence shows other participants and the fields they have in focus.
type Presence struct {
	filament.ComponentBase[*Presence]
	audience presence.Audience[filament.Context]
}

// PresenceForPage shares presence on the current panel page.
func PresenceForPage() *Presence {
	component := &Presence{}
	component.ComponentBase = filament.NewLeafComponentBase(component, "presence")

	return component.Key("presence")
}

// PresenceForRecord shares presence across pages showing the same record.
func PresenceForRecord() *Presence {
	component := PresenceForPage()
	component.audience.ForRecord = true

	return component
}

// Name separates groups sharing the same page or record.
func (p *Presence) Name(name string) *Presence {
	p.audience.Name = name

	return p
}

// AuthorizeUsing checks each participant, including the viewer, on every request.
func (p *Presence) AuthorizeUsing[U auth.Authenticatable](check func(ctx *filament.Context, participant *U) error) *Presence {
	if check == nil {
		panic("filament: AuthorizeUsing takes a callback, not nil")
	}
	p.audience.Participant = func(ctx *filament.Context, identity string) (string, string, error) {
		if identity == "" {
			if auth.ID(ctx) == "" {
				return "", "", nil
			}
			identity = audience.Identity(*auth.User[U](ctx))
		}
		participant, err := collaboration.Participant(ctx, identity, check)
		if participant == nil || err != nil {
			return "", "", err
		}

		return identity, audience.DisplayName(ctx, participant), nil
	}

	return p
}

// Validate requires an addressable component and an explicit access decision.
func (p *Presence) Validate() error {
	if strings.TrimSpace(p.GetKey()) == "" || p.audience.Participant == nil {
		return errors.New("presence requires a key and an AuthorizeUsing callback")
	}

	return p.ComponentBase.Validate()
}

// Node selects the presence renderer.
func (p *Presence) Node() filament.Node { return filament.Node{Type: "presence"} }

// PresenceAudience supplies the page handler with this component's checks.
func (p *Presence) PresenceAudience() presence.Audience[filament.Context] { return p.audience }
