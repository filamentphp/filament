package filament

import (
	"cmp"
	"context"
	"encoding/json"
	"net/http"
	"time"
	"uuid"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/broadcast"
	"go.laravel.com/cache"
	"go.laravel.com/db"
	"go.laravel.com/web"
)

// Broadcasting controls whether authenticated panel pages receive live notifications.
func (p *Panel) Broadcasting[V bool | func(*Context) (bool, error)](condition V) *Panel {
	p.broadcasting = NewProp[bool](condition)

	return p
}

// Broadcast sends a popup to each recipient's open pages after commit.
func (n *Notification) Broadcast[U auth.Authenticatable](ctx context.Context, users ...U) error {
	if err := n.validate(); err != nil || len(users) == 0 {
		return err
	}
	scopes, err := n.scopes(ctx, users)
	if err != nil {
		return err
	}
	message := n.message

	return signalNotifications(ctx, scopes, &message)
}

func notificationChannel(token string) broadcast.Channel {
	return broadcast.Private("filament.notifications." + token)
}

func signalNotifications(ctx context.Context, scopes []string, message *popup) error {
	return db.AfterCommit(ctx, func(ctx context.Context) error {
		for _, scope := range scopes {
			if err := signalNotification(ctx, scope, message); err != nil {
				// A delivery failure must not invite a retry of a committed write.
				laravel.Report(ctx, err)
			}
		}

		return nil
	})
}

func signalNotification(ctx context.Context, scope string, message *popup) error {
	token, err := notificationToken(ctx, scope)
	if err != nil {
		return err
	}
	channel := notificationChannel(token)
	payload := map[string]string{}
	if message != nil {
		id := uuid.New().String()
		content := *message
		content.ID = cmp.Or(content.ID, id)
		if err := cache.Put(ctx, channel.String()+":"+id, content, time.Minute); err != nil {
			return err
		}
		payload["popup"] = id
	}

	return broadcast.SendNow(ctx, channel, "filament.subject.changed", payload)
}

func (p *Panel) broadcastSubscription(ctx context.Context) (*realtimeSubscription, error) {
	if memoOf(ctx).page.simple {
		return nil, nil
	}
	center, err := p.notificationsFor(ctx, p.broadcasting)
	if err != nil || center == nil {
		return nil, err
	}

	return &realtimeSubscription{Channel: notificationChannel(center.token), Scope: center.token}, nil
}

func (p *Panel) callBroadcastNotifications(ctx context.Context, request *methodRequest) *web.Response {
	subscription, err := p.broadcastSubscription(ctx)
	if err != nil {
		return web.Fail(err)
	}
	if !subscription.matches(request) {
		return localization.Abort(ctx, http.StatusNotFound)
	}
	if request.Method == "filament:authorizeRealtime" {
		grant, err := subscription.authorize(ctx, request)
		if err != nil {
			return web.Fail(err)
		}

		return web.JSON(map[string]any{"result": grant})
	}

	id, _ := request.Arguments["id"].(string)
	if _, err := uuid.Parse(id); request.Method != "getBroadcastNotification" || len(id) != 36 || err != nil {
		return localization.Abort(ctx, http.StatusNotFound)
	}
	// Each open tab may fetch the same popup until it expires.
	message, _, err := cache.Get[json.RawMessage](ctx, subscription.Channel.String()+":"+id)
	if err != nil {
		return web.Fail(err)
	}

	return web.JSON(map[string]any{"result": message})
}
