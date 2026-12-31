package filament

import (
	"context"
	"crypto/hmac"
	"errors"
	"fmt"
	"net/http"
	"strings"

	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/broadcast"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
)

type realtimeSubscription struct {
	Channel broadcast.Channel `json:"channel"`
	Scope   string            `json:"scope"`
}

func (t *tree) callRealtime(ctx context.Context, request *methodRequest) (response methodResponse, ok bool, err error) {
	index := t.indexOf(request.Component)
	if index < 0 || request.Form != nil && *request.Form != "" {
		return response, false, nil
	}
	state := NewFormState(nil)
	if usable, _, err := t.usable(ctx, index, state, false); !usable {
		return response, false, err
	}
	updates, err := t.subscription(t.contextFor(ctx, index, state), index)
	if err != nil || !updates.matches(request) {
		return response, false, err
	}

	if request.Method == "filament:refreshSubject" {
		response.Result, err = t.render(ctx, index, state, &targetRead{updates: updates})
	} else {
		response.Result, err = updates.authorize(ctx, request)
	}

	return response, true, err
}

func (s *realtimeSubscription) matches(request *methodRequest) bool {
	scope, _ := request.Arguments["scope"].(string)

	return s != nil && hmac.Equal([]byte(scope), []byte(s.Scope))
}

func (s *realtimeSubscription) authorize(ctx context.Context, request *methodRequest) (any, error) {
	socket, _ := request.Arguments["socketId"].(string)
	if len(socket) > 128 || broadcast.ValidateSocket(socket) != nil {
		return nil, auth.Allow(false)
	}

	return broadcast.From(ctx).Authorize(socket, s.Channel, nil)
}

func (c *componentSettings) hasRealtimeConfiguration() bool {
	if c == nil {
		return false
	}
	enabled, fixed := c.realtime.Value()

	return enabled || !fixed || c.realtimeList != ""
}

// realtimeListProblem reports a RealtimeList that can't follow its resource's
// list, or "" when it can.
func (c *componentSettings) realtimeListProblem(component Component, panel *Panel) string {
	if _, table := component.(*Table); table || c.subjectKey != nil {
		return "use RealtimeList on a read-only component without SubjectKey; tables follow their own resource list"
	}
	resource := panel.resources[c.realtimeList]
	if resource == nil {
		return fmt.Sprintf("RealtimeList names no resource with slug %q", c.realtimeList)
	}
	if resource.sourceBacked() {
		return fmt.Sprintf("RealtimeList needs a model-backed resource, not data source %q; poll the component instead", c.realtimeList)
	}

	return ""
}

func (t *tree) subscription(ctx *Context, index int) (*realtimeSubscription, error) {
	entry := &t.entries[index]
	settings := settingsOf(entry.component)
	if !settings.hasRealtimeConfiguration() {
		return nil, nil
	}
	if memoOf(ctx).owner != nil || !t.realtimeTarget(index) {
		return nil, errors.New("filament: real-time updates require a keyed, read-only page component")
	}
	if settings.realtimeList != "" {
		return realtimeListSubscription(ctx, entry.key, entry.kind(), settings, entry.component)
	}

	return subscription(ctx, entry.key, entry.kind(), settings.realtime, settings.subjectKey, entry.component)
}

func subscription(ctx *Context, key, kind string, realtime Prop[bool], subjectKey *Prop[string], component Component) (*realtimeSubscription, error) {
	enabled, err := realtime.Resolve(ctx)
	if err != nil || !enabled {
		return nil, err
	}

	subject := ctx.subjectInstance()
	if component == nil && subject == nil {
		return nil, errors.New("filament: real-time updates require a resolved subject")
	}
	var resource ResourceReader
	if table, ok := component.(*Table); ok && table.resource != nil {
		resource, err = table.resource(ctx)
		if err != nil {
			return nil, err
		}
	}
	if subjectKey != nil {
		subject, err = subjectKey.Resolve(ctx)
		if err != nil {
			return nil, err
		}
	}

	registry := laravel.ServicesOf[*subjects.Registry[Context]](ctx)
	var channel broadcast.Channel
	if resource != nil && subjectKey == nil {
		channel, err = listChannel(ctx, registry, resource)
	} else {
		channel, err = registry.Channel(ctx, subject)
	}
	if err != nil {
		return nil, err
	}
	if memo := memoOf(ctx); memo.owner != nil {
		key = fingerprint(with(memo.surfacePath, key))
	}

	return bindSubscription(ctx, registry, channel, key, kind)
}

// realtimeListSubscription follows the list of the resource that
// RealtimeList names. A viewer who can't view the list gets no subscription.
func realtimeListSubscription(ctx *Context, key, kind string, settings *componentSettings, component Component) (*realtimeSubscription, error) {
	panel := memoOf(ctx).panel
	if problem := settings.realtimeListProblem(component, panel); problem != "" {
		return nil, errors.New("filament: " + problem)
	}
	resource := panel.resources[settings.realtimeList]
	// A list signal reveals when its model changes, so only viewers of the list may join.
	allowed, err := resource.CanViewAny(ctx)
	if err != nil || !allowed {
		return nil, err
	}
	registry := laravel.ServicesOf[*subjects.Registry[Context]](ctx)
	channel, err := listChannel(ctx, registry, resource)
	if web.StatusOf(err) == http.StatusForbidden {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}

	return bindSubscription(ctx, registry, channel, key, kind)
}

// bindSubscription binds a private channel to the viewer, page and target, so
// the browser can only join it through the same read.
func bindSubscription(ctx *Context, registry *subjects.Registry[Context], channel broadcast.Channel, target ...string) (*realtimeSubscription, error) {
	viewer := auth.ID(ctx)
	var scope string
	if registry.Scope != nil {
		var err error
		scope, err = registry.Scope(ctx.Clone())
		if err != nil {
			return nil, err
		}
	}
	if (registry.Scope != nil || viewer == "") && strings.TrimSpace(scope) == "" {
		return nil, auth.Allow(false)
	}
	memo := memoOf(ctx)
	for memo.owner != nil {
		memo = memoOf(memo.owner)
	}
	values := append([]string{"viewer", viewer, tenantSignature(ctx), scope, memo.panel.id, ctx.Request().FullURL()}, target...)
	binding, err := subjects.Digest(ctx, append(values, channel.String())...)
	if err != nil {
		return nil, err
	}

	return &realtimeSubscription{Channel: channel, Scope: binding}, nil
}

func listChannel(ctx *Context, registry *subjects.Registry[Context], resource ResourceReader) (broadcast.Channel, error) {
	panel := memoOf(ctx).panel
	record, field, err := resource.listOwner(panel)
	if err != nil {
		return broadcast.Channel{}, err
	}
	var owner string
	if field.Column != "" {
		tenant, ok := ctx.Value(tenantKey{}).(*identifiedTenant)
		if !ok || tenant.panel != panel {
			return broadcast.Channel{}, auth.Allow(false)
		}
		owner, err = keys.Model(tenant.key)
		if err != nil {
			return broadcast.Channel{}, err
		}
	}

	return registry.ListChannel(ctx, record, field.Column, owner)
}

func (t *tree) realtimeTarget(index int) bool {
	entry := &t.entries[index]
	if len(t.rootKeys) != 0 || t.source != nil || entry.entryScope.displayItem || strings.TrimSpace(entry.key) == "" {
		return false
	}
	for parent := entry.parent; parent >= 0; parent = t.entries[parent].parent {
		if !t.entries[parent].allowsAutomaticRefresh() {
			return false
		}
	}

	return t.readOnlyBranch(index)
}

func (t *tree) readOnlyBranch(index int) bool {
	entry := &t.entries[index]
	if !entry.allowsAutomaticRefresh() {
		return false
	}
	for _, children := range [][]int{entry.children, entry.slots, entry.buttons} {
		for _, child := range children {
			if !t.readOnlyBranch(child) {
				return false
			}
		}
	}

	return true
}

func (e *entry) allowsAutomaticRefresh() bool {
	_, action := e.component.(ActionGroupItem)
	if action || e.form() != nil || e.field != nil || e.upload != nil || len(e.surfaces) > 0 {
		return false
	}
	for _, method := range e.methods() {
		if method.writes || method.isolated {
			return false
		}
	}

	return true
}
