// Package collaboration supplies interactive discussion sources for timelines.
package collaboration

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"html"
	"net/http"
	"net/url"

	"go.laravel.com/auth"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/audience"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
)

// Discussion is a timeline source for the session user model U.
type Discussion[U auth.Authenticatable] struct {
	forRecord                       bool
	named                           bool
	name                            string
	authorize                       func(*filament.Context, *U) error
	search                          func(*filament.Context, *U, string) ([]U, error)
	readOnly, replyable, resolvable func(*filament.Context, *U) (bool, error)
	allowAgentParticipation         func(*filament.Context, *U) (bool, error)
}

// ForRecord shares the conversation across pages displaying the same model.
func ForRecord[U auth.Authenticatable]() *Discussion[U] {
	return &Discussion[U]{forRecord: true}
}

// ForPage shares the conversation across visits to the current page.
func ForPage[U auth.Authenticatable]() *Discussion[U] { return &Discussion[U]{} }

// Name separates discussions on the same target and sets the source key.
func (d *Discussion[U]) Name(name string) *Discussion[U] {
	d.name, d.named = name, true

	return d
}

// WithoutName restores the unnamed discussion and its default source key.
func (d *Discussion[U]) WithoutName() *Discussion[U] {
	d.name, d.named = "", false

	return d
}

// AuthorizeUsing must allow each participant, including mentioned users.
func (d *Discussion[U]) AuthorizeUsing(check func(ctx *filament.Context, participant *U) error) *Discussion[U] {
	d.authorize = check

	return d
}

// MentionableUsersUsing supplies candidate users, not an access decision.
func (d *Discussion[U]) MentionableUsersUsing(search func(ctx *filament.Context, participant *U, search string) ([]U, error)) *Discussion[U] {
	d.search = search

	return d
}

// WithoutMentionableUsers disables mention search and selection.
func (d *Discussion[U]) WithoutMentionableUsers() *Discussion[U] {
	d.search = nil

	return d
}

// ReadOnly disables posting and resolution but not following or read receipts.
func (d *Discussion[U]) ReadOnly[V bool | func(*filament.Context, *U) (bool, error)](condition V) *Discussion[U] {
	d.readOnly = flag[U](condition)

	return d
}

// Replyable controls whether a message may refer to an earlier message.
func (d *Discussion[U]) Replyable[V bool | func(*filament.Context, *U) (bool, error)](condition V) *Discussion[U] {
	d.replyable = flag[U](condition)

	return d
}

// AllowAgentParticipation lets participants ask the page's agent for a reply everyone here can read.
func (d *Discussion[U]) AllowAgentParticipation[V bool | func(*filament.Context, *U) (bool, error)](condition V) *Discussion[U] {
	d.allowAgentParticipation = flag[U](condition)

	return d
}

// Resolvable controls resolving and reopening the conversation.
func (d *Discussion[U]) Resolvable[V bool | func(*filament.Context, *U) (bool, error)](condition V) *Discussion[U] {
	d.resolvable = flag[U](condition)

	return d
}

// Key identifies the source in links and component methods.
func (d *Discussion[U]) Key() string {
	if d.named {
		return d.name
	}

	return "discussion"
}

// Type selects the timeline's discussion renderer.
func (*Discussion[U]) Type() string { return "discussion" }

// Page returns the messages and controls available to the current participant.
func (d *Discussion[U]) Page(ctx *filament.Context, cursor, focus *string) (*filament.TimelinePage, error) {
	conversation, err := d.conversation(ctx)
	if err != nil || conversation == nil {
		return nil, err
	}

	return conversation.page(ctx, cursor, focus)
}

// ResolveDatabaseNotification rebuilds the link only for a current participant.
func (d *Discussion[U]) ResolveDatabaseNotification(ctx *filament.Context, componentKey, sourceKey string, reference json.RawMessage) (*filament.Notification, error) {
	var message messageReference
	if sourceKey != d.Key() || json.Unmarshal(reference, &message) != nil || !validID(message.ID) {
		return nil, nil
	}
	conversation, err := d.conversation(ctx)
	if err != nil || conversation == nil {
		return nil, err
	}
	if message.Scope != conversation.store.key {
		return nil, nil
	}
	found, err := conversation.store.hasMessage(ctx, message.ID)
	if err != nil || !found {
		return nil, err
	}
	link := d.url(ctx, componentKey) + "&entry=" + message.ID

	return filament.NewNotification().Title(localization.Get(ctx, "filament-panels::collaboration.notifications.message.title")).Body(filament.HTMLString(`<a href="` + html.EscapeString(link) + `">` + html.EscapeString(localization.Get(ctx, "filament-panels::collaboration.notifications.message.actions.view.label")) + `</a>`)), nil
}

// Methods exposes participant-scoped operations under the source key.
func (d *Discussion[U]) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"searchMentions": filament.NewMethod(d.request((*conversation[U]).searchMentions)),
		"post":           filament.NewWriteMethod(d.request((*conversation[U]).post)),
		"askAgent":       filament.NewWriteMethod(d.request((*conversation[U]).askAgent)),
		"follow":         filament.NewWriteMethod(d.request((*conversation[U]).follow)),
		"resolve":        filament.NewWriteMethod(d.request((*conversation[U]).resolve)),
		"markRead":       filament.NewWriteMethod(d.request((*conversation[U]).markRead)),
	}
}

func (d *Discussion[U]) url(ctx *filament.Context, componentKey string) string {
	return ctx.Request().URL.EscapedPath() + "#timeline=" + url.QueryEscape(componentKey) + "&source=" + url.QueryEscape(d.Key())
}

func (d *Discussion[U]) destination(ctx *filament.Context, origin discussionOrigin, scope string, resolveTitle func(bool) (string, error)) (*destination, error) {
	conversation, err := d.conversation(ctx)
	if err != nil || conversation == nil || conversation.store.key != scope {
		return nil, err
	}
	title, err := resolveTitle(d.forRecord)
	if err != nil {
		return nil, err
	}
	if d.named {
		title += " · " + d.name
	}

	return &destination{store: conversation.store, title: title, url: d.url(ctx, origin.Component)}, nil
}

func flag[U any, V bool | func(*filament.Context, *U) (bool, error)](condition V) func(*filament.Context, *U) (bool, error) {
	if value, ok := any(condition).(bool); ok {
		return func(*filament.Context, *U) (bool, error) { return value, nil }
	}

	return any(condition).(func(*filament.Context, *U) (bool, error))
}

func (d *Discussion[U]) request(run func(*conversation[U], *filament.Context, map[string]any) (any, error)) func(*filament.Context, map[string]any) (any, error) {
	return func(ctx *filament.Context, arguments map[string]any) (any, error) {
		conversation, err := d.conversation(ctx)
		if err != nil {
			return nil, err
		}
		scope, _ := arguments["scope"].(string)
		if conversation == nil || !hmac.Equal([]byte(scope), []byte(conversation.scope)) {
			return nil, web.Errorf(http.StatusNotFound, "%s", localization.Get(ctx, "filament-schemas::components.discussion.errors.not_found"))
		}

		return run(conversation, ctx, arguments)
	}
}

type conversation[U auth.Authenticatable] struct {
	discussion                      *Discussion[U]
	authorize                       func(*filament.Context, *U) error
	participant                     *U
	store                           messageStore
	scope                           string
	readOnly, replyable, resolvable bool
}

func (d *Discussion[U]) conversation(ctx *filament.Context) (*conversation[U], error) {
	if !d.forRecord && d.authorize == nil {
		return nil, errors.New("filament: a page discussion requires AuthorizeUsing")
	}
	if auth.ID(ctx) == "" {
		return nil, nil
	}
	key, err := ctx.CollaborationScope(d.forRecord, d.name)
	if err != nil || key == "" {
		return nil, err
	}
	authorize, err := ctx.CollaborationAuthorization(d.forRecord, d.name, d.authorize)
	if err != nil || authorize == nil {
		return nil, err
	}
	identity := audience.Identity(*auth.User[U](ctx))
	participant, err := ctx.CollaborationParticipant(identity, authorize)
	if err != nil || participant == nil {
		return nil, err
	}
	scope, err := subjects.Digest(ctx, "discussion", key, identity)
	if err != nil {
		return nil, err
	}
	current := &conversation[U]{
		discussion: d, authorize: authorize, participant: participant, scope: scope, replyable: true, resolvable: true,
		store: messageStore{key: key, identity: identity, participant: fmt.Sprintf("%x", sha256.Sum256([]byte(identity)))},
	}
	if d.readOnly != nil {
		current.readOnly, err = d.readOnly(ctx.Clone(), participant)
		if err != nil {
			return nil, err
		}
	}
	if current.readOnly {
		current.replyable, current.resolvable = false, false
	} else {
		if d.replyable != nil {
			current.replyable, err = d.replyable(ctx.Clone(), participant)
			if err != nil {
				return nil, err
			}
		}
		if d.resolvable != nil {
			current.resolvable, err = d.resolvable(ctx.Clone(), participant)
		}
	}

	return current, err
}
