package filament

import (
	"errors"
	"fmt"
	"maps"
	"reflect"
	"slices"
	"strings"

	"go.laravel.com/auth"

	"github.com/filamentphp/filament-laravel-go/internal/audience"
)

type participantAuthorization struct {
	user        reflect.Type
	check       func(*Context, any) error
	participant func(*Context, string) (string, string, error)
}

// participantAudience identifies a record audience in one panel.
type participantAudience struct {
	model reflect.Type
	name  string
}

// AuthorizeParticipantUsing checks participants of the default record audience for this resource's model,
// on every resource and custom page in each panel that registers the resource.
func (r *Resource[T]) AuthorizeParticipantUsing[U auth.Authenticatable](check func(ctx *Context, participant *U) error) *Resource[T] {
	return r.authorizeParticipantUsing("", check)
}

// AuthorizeNamedParticipantUsing checks participants of the record audience with this name, such as "staff".
func (r *Resource[T]) AuthorizeNamedParticipantUsing[U auth.Authenticatable](name string, check func(ctx *Context, participant *U) error) *Resource[T] {
	if strings.TrimSpace(name) == "" {
		panic("filament: use AuthorizeParticipantUsing for the default audience")
	}

	return r.authorizeParticipantUsing(name, check)
}

// WithoutAuthorizeParticipantUsing removes the default audience's participant check.
func (r *Resource[T]) WithoutAuthorizeParticipantUsing() *Resource[T] {
	delete(r.participants, "")

	return r
}

// WithoutAuthorizeNamedParticipantUsing removes the participant check of the audience with this name.
func (r *Resource[T]) WithoutAuthorizeNamedParticipantUsing(name string) *Resource[T] {
	delete(r.participants, name)

	return r
}

func (r *Resource[T]) authorizeParticipantUsing[U auth.Authenticatable](name string, check func(ctx *Context, participant *U) error) *Resource[T] {
	if check == nil {
		panic("filament: use WithoutAuthorizeParticipantUsing to remove a participant check")
	}
	if r.participants == nil {
		r.participants = map[string]*participantAuthorization{}
	}
	r.participants[name] = &participantAuthorization{
		user: reflect.TypeFor[U](),
		check: func(ctx *Context, participant any) error {
			user, ok := participant.(*U)
			if !ok || user == nil {
				return auth.Allow(false)
			}

			return check(ctx, user)
		},
		participant: func(ctx *Context, identity string) (string, string, error) {
			if _, ok := memoOf(ctx).panel.auth.(*PanelLogin[U]); !ok {
				return "", "", fmt.Errorf("filament: the participant check of this record audience expects a panel that logs in %s", reflect.TypeFor[U]())
			}
			if identity == "" {
				if auth.ID(ctx) == "" {
					return "", "", nil
				}
				identity = audience.Identity(*auth.User[U](ctx))
			}
			participant, err := ctx.CollaborationParticipant(identity, check)
			if err != nil || participant == nil {
				return "", "", err
			}

			return identity, audience.DisplayName(ctx, participant), nil
		},
	}

	return r
}

func (r *Resource[T]) participantChecks() (reflect.Type, map[string]*participantAuthorization) {
	return reflect.TypeFor[T](), r.participants
}

// registerParticipantChecks collects each resource's checks for this panel only.
func (p *Panel) registerParticipantChecks() error {
	p.participantChecks = map[participantAudience]*participantAuthorization{}
	for _, resource := range p.orderedResources {
		model, checks := resource.participantChecks()
		for _, name := range slices.Sorted(maps.Keys(checks)) {
			key := participantAudience{model, name}
			if p.participantChecks[key] != nil {
				return location{"panel", p.id}.problem(fmt.Sprintf("more than one participant check for %s and audience %q", model, name))
			}
			p.participantChecks[key] = checks[name]
		}
	}

	return nil
}

var errRegisteredParticipantCheck = errors.New("filament: this record audience already has a participant check. Remove AuthorizeUsing or use a separate Name")

// registeredParticipantCheck returns the check the current panel registered for the subject's model and audience name.
func (c *Context) registeredParticipantCheck(name string) *participantAuthorization {
	memo := memoOf(c)
	instance := reflect.ValueOf(c.subjectInstance())
	if memo == nil || memo.panel == nil || instance.Kind() != reflect.Pointer || instance.IsNil() {
		return nil
	}

	return memo.panel.participantChecks[participantAudience{instance.Type().Elem(), name}]
}

// CollaborationAuthorization is internal to Filament components. It returns a record audience's
// registered check, or the component's own check when none is registered. A nil check means no audience.
func (c *Context) CollaborationAuthorization[U auth.Authenticatable](forRecord bool, name string, local func(*Context, *U) error) (func(*Context, *U) error, error) {
	if !forRecord {
		return local, nil
	}
	registered := c.registeredParticipantCheck(name)
	if registered == nil {
		return local, nil
	}
	if local != nil {
		return nil, errRegisteredParticipantCheck
	}
	if registered.user != reflect.TypeFor[U]() {
		return nil, fmt.Errorf("filament: the participant check of this record audience expects %s, not %s", registered.user, reflect.TypeFor[U]())
	}

	return func(ctx *Context, participant *U) error { return registered.check(ctx, participant) }, nil
}
