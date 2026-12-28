package filament

import (
	"context"
	"regexp"
	"time"

	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/broadcast"
	"go.laravel.com/cache"
	"go.laravel.com/date"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/presence"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

type presenceComponent interface {
	PresenceAudience() presence.Audience[Context]
}

type presenceSession struct {
	audience            presence.Audience[Context]
	key, page, identity string
	subscription        realtimeSubscription
}

func presenceFor(ctx *Context, audience presence.Audience[Context]) (*presenceSession, error) {
	key, err := ctx.CollaborationScope(audience.ForRecord, audience.Name)
	if err != nil || key == "" {
		return nil, err
	}
	if audience.ForRecord {
		if registered := ctx.registeredParticipantCheck(audience.Name); registered != nil {
			if audience.Participant != nil {
				return nil, errRegisteredParticipantCheck
			}
			audience.Participant = registered.participant
		}
	}
	if audience.Participant == nil {
		return nil, nil
	}
	page, err := ctx.CollaborationScope(false, "")
	if err != nil {
		return nil, err
	}
	session := &presenceSession{audience: audience, key: key, page: page}
	identity, _, err := audience.Participant(ctx, "")
	if err != nil || identity == "" {
		return session, err
	}
	digest, err := subjects.Digest(ctx, "presence", key)
	if err != nil {
		return nil, err
	}
	channel := broadcast.Private("filament.presence." + digest)
	scope, err := subjects.Digest(ctx, channel.String(), session.page, ctx.where.key, identity)
	if err != nil {
		return nil, err
	}
	session.identity = identity
	session.subscription = realtimeSubscription{Channel: channel, Scope: scope}

	return session, nil
}

type presenceTree struct {
	ctx   *Context
	state *FormState
	*tree
}

type presencePage struct {
	presenceTree
	forms map[string]*presenceTree
}

func (p *presencePage) form(key string) (*presenceTree, error) {
	if form, ok := p.forms[key]; ok {
		return form, nil
	}
	index := p.indexOf(key)
	if index < 0 || p.entries[index].form() == nil {
		return nil, nil
	}
	if usable, _, err := p.usable(p.ctx, index, p.state, false); !usable {
		return nil, err
	}
	// Presence never takes a draft or field visibility from the browser.
	settings := p.entries[index].form()
	bound, err := settings.bound(p.ctx, key)
	if err != nil {
		return nil, err
	}
	state, err := settings.initialState(bound, key)
	if err != nil {
		return nil, err
	}
	resolved, err := settings.tree(bound, key, state)
	if err != nil {
		return nil, err
	}
	p.forms[key] = &presenceTree{ctx: bound, state: state, tree: resolved}

	return p.forms[key], nil
}

var presenceTab = regexp.MustCompile(`^[a-f0-9-]{36}$`)

func (t *tree) callPresence(ctx context.Context, request *methodRequest) (response methodResponse, ok bool, err error) {
	page := presencePage{presenceTree{ctx: newContext(ctx, nil), state: NewFormState(nil), tree: t}, map[string]*presenceTree{}}
	target := &page.presenceTree
	if request.Form != nil {
		target, err = page.form(*request.Form)
		if err != nil || target == nil {
			return response, false, err
		}
	}
	index := target.indexOf(request.Component)
	if index < 0 {
		return response, false, nil
	}
	component, ok := target.entries[index].component.(presenceComponent)
	if !ok {
		return response, false, nil
	}
	if usable, _, err := target.usable(target.ctx, index, target.state, false); !usable {
		return response, false, err
	}
	here := target.contextFor(target.ctx, index, target.state)
	session, err := presenceFor(here, component.PresenceAudience())
	if err != nil {
		return response, true, err
	}
	if session == nil {
		return response, false, nil
	}
	if session.identity == "" || !session.subscription.matches(request) {
		return response, true, auth.Allow(false)
	}
	if request.Arguments["socketId"] != nil {
		response.Result, err = session.subscription.authorize(ctx, request)

		return response, true, err
	}
	tab, _ := request.Arguments["tab"].(string)
	if !presenceTab.MatchString(tab) {
		return response, true, wire.InvalidArguments("tab", localization.Get(ctx, "filament-schemas::validation.presence_tab"))
	}
	input, _ := request.Arguments["focus"].(map[string]any)
	form, _ := input["form"].(string)
	path, _ := input["path"].(string)
	focus, err := session.focus(&page, presenceField{form, path})
	if err != nil {
		return response, true, err
	}
	leave, _ := request.Arguments["leave"].(bool)
	members, err := session.update(ctx, tab, focus, leave)
	if err != nil {
		return response, true, err
	}
	response.Result, err = session.people(here, &page, members)

	return response, true, err
}

type presenceField struct {
	Form string `json:"form"`
	Path string `json:"path"`
}

type presenceFocus struct {
	Field presenceField
	Page  string
}

func (s *presenceSession) focus(page *presencePage, field presenceField) (presenceFocus, error) {
	if field.Form == "" || field.Path == "" {
		return presenceFocus{}, nil
	}
	form, err := page.form(field.Form)
	if err != nil || form == nil {
		return presenceFocus{}, err
	}
	bound := form.ctx
	if s.audience.ForRecord {
		key, err := bound.CollaborationScope(true, s.audience.Name)
		if err != nil || key != s.key {
			return presenceFocus{}, err
		}
	} else if bound.SubjectType() != nil {
		// Only a record subscription proves which subject the browser opened.
		return presenceFocus{}, nil
	}
	for _, index := range form.fieldsAt(field.Path) {
		if form.entries[index].kind() == "hidden" {
			continue
		}
		// Repeated item positions can refer to different rows across sessions.
		for parent := form.entries[index].parent; parent >= 0; parent = form.entries[parent].parent {
			if form.entries[parent].item != "" {
				return presenceFocus{}, nil
			}
		}
		usable, _, err := form.usable(bound, index, form.state, false)
		if err != nil {
			return presenceFocus{}, err
		}
		if !usable {
			continue
		}

		return presenceFocus{field, s.page}, nil
	}

	return presenceFocus{}, nil
}

type presenceMember struct {
	Identity, Tab string
	Focus         presenceFocus
	Expires       time.Time
	Left          bool
}

const presenceLease = 30 * time.Second

func (s *presenceSession) update(ctx context.Context, tab string, focus presenceFocus, leave bool) ([]presenceMember, error) {
	channel := s.subscription.Channel
	key := channel.String()
	var members []presenceMember
	var changed bool
	// Only the read-modify-write needs the lock, not authorization or broadcasting.
	err := cache.Lock(key+":lock", 5*time.Second).BlockRun(ctx, 2*time.Second, func(ctx context.Context) error {
		previous, _, err := cache.Get[[]presenceMember](ctx, key)
		if err != nil {
			return err
		}
		now := date.Now(ctx)
		current := presenceMember{s.identity, tab, focus, now.Add(presenceLease), leave}
		found := false
		for _, member := range previous {
			if !member.Expires.After(now) {
				changed = true

				continue
			}
			if member.Identity == s.identity && member.Tab == tab {
				found = true
				// Don't let a late heartbeat restore a departed tab.
				if !member.Left {
					changed = changed || leave || member.Focus != focus
					member = current
				}
			}
			members = append(members, member)
		}
		if !found {
			members = append(members, current)
			changed = changed || !leave
		}

		return cache.Put(ctx, key, members, presenceLease)
	})
	if err != nil {
		return nil, err
	}
	if changed {
		if err := broadcast.SendNow(ctx, channel, "filament.subject.changed", struct{}{}); err != nil {
			laravel.Report(ctx, err)
		}
	}
	if leave {
		return nil, nil
	}

	return members, nil
}

type presencePerson struct {
	Name   string          `json:"name"`
	Fields []presenceField `json:"fields"`
}

func (s *presenceSession) people(ctx *Context, page *presencePage, members []presenceMember) ([]*presencePerson, error) {
	people := []*presencePerson{}
	seen := map[string]*presencePerson{s.identity: nil}
	for _, member := range members {
		if member.Left {
			continue
		}
		person, checked := seen[member.Identity]
		if !checked {
			identity, name, err := s.audience.Participant(ctx, member.Identity)
			if err != nil {
				return nil, err
			}
			if identity != "" {
				person = &presencePerson{name, []presenceField{}}
				people = append(people, person)
			}
			seen[member.Identity] = person
		}
		if person == nil || member.Focus.Page != s.page {
			continue
		}
		focus, err := s.focus(page, member.Focus.Field)
		if err != nil {
			return nil, err
		}
		if focus == member.Focus {
			person.Fields = append(person.Fields, focus.Field)
		}
	}

	return people, nil
}
