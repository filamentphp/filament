package filament

import (
	"context"
	"encoding/json"
	"errors"

	"go.laravel.com/auth"
	"go.laravel.com/db"
)

type databaseNotificationResolver interface {
	ResolveDatabaseNotification(ctx *Context, componentKey, sourceKey string, reference json.RawMessage) (*Notification, error)
}

type notificationReference struct {
	ComponentOrigin
	Source    string          `json:"source"`
	Reference json.RawMessage `json:"reference"`
}

// CanStoreNotificationReference excludes transient locations and panels that never store notifications.
func CanStoreNotificationReference(ctx *Context) bool {
	return notificationOrigin(ctx) != nil
}

// StoreNotificationReference is internal to Filament components. Store selectors
// only; the component must authorize and rebuild the content for each read.
func StoreNotificationReference(ctx *Context, user auth.Authenticatable, sourceKey string, reference any) error {
	origin := notificationOrigin(ctx)
	if origin == nil {
		return nil
	}
	if sourceKey == "" {
		return errors.New("filament: a notification reference needs a source")
	}
	encoded, err := json.Marshal(reference)
	if err != nil {
		return err
	}

	return storeNotifications(ctx, NewNotification(), []auth.Authenticatable{user}, "reference", notificationReference{
		ComponentOrigin: *origin, Source: sourceKey, Reference: encoded,
	}, false)
}

func notificationOrigin(ctx *Context) *ComponentOrigin {
	origin := CaptureComponentOrigin(ctx)
	if origin == nil {
		return nil
	}
	// A callback decides access for the recipient, not the author.
	if enabled, fixed := memoOf(ctx).panel.databaseNotifications.Value(); fixed && !enabled {
		return nil
	}

	return origin
}

func (d *databaseNotifications) references(ctx context.Context, query *db.Query) (map[string]*Notification, error) {
	rows, err := query.WhereEq("kind", "reference").Select("id", "data").Get[notificationRow](ctx)
	if err != nil {
		return nil, err
	}
	visible := make(map[string]*Notification, len(rows))
	origins := make(map[string]*boundComponentOrigin)
	for _, row := range rows {
		var reference notificationReference
		if err := json.Unmarshal([]byte(row.Data), &reference); err != nil {
			return nil, err
		}
		// Parents make an origin incomparable, so key it by its encoding, which sorts them.
		key, err := json.Marshal(reference.ComponentOrigin)
		if err != nil {
			return nil, err
		}
		origin, ok := origins[string(key)]
		if !ok {
			origin, err = reference.bind(ctx, d.panel)
			if err != nil {
				return nil, err
			}
			// Remember missing and denied origins, never a message's authorization.
			origins[string(key)] = origin
		}
		if origin == nil {
			continue
		}
		resolver, ok := origin.component.(databaseNotificationResolver)
		if !ok {
			continue
		}
		notification, err := resolver.ResolveDatabaseNotification(origin.ctx, reference.Component, reference.Source, reference.Reference)
		if err != nil {
			if err := originError(err); err != nil {
				return nil, err
			}

			continue
		}
		if notification != nil {
			visible[row.ID] = notification
		}
	}

	return visible, nil
}
