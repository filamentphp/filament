package filament

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"slices"
	"strings"

	"go.laravel.com/str"
	"go.laravel.com/web"
)

const notificationMailbox = "filament.notifications"

type notificationSettings struct {
	Duration          *int              `json:"duration,omitempty"`
	Alignment         Alignment         `json:"alignment,omitempty"`
	VerticalAlignment VerticalAlignment `json:"verticalAlignment,omitempty"`
}

type notificationContent struct {
	Title     any    `json:"title"`
	Body      any    `json:"body,omitempty"`
	Status    string `json:"status,omitempty"`
	Icon      string `json:"icon,omitempty"`
	IconColor Color  `json:"iconColor,omitempty"`
	Color     Color  `json:"color,omitempty"`
	// Actions are the resolved buttons, as `NotificationAction` in `ui/core/contract.ts` types them.
	Actions []map[string]any `json:"actions,omitempty"`
}

type popup struct {
	notificationContent
	ID         string `json:"id,omitempty"`
	Persistent bool   `json:"persistent,omitzero"`
}

// Notification describes a message independently of where it is delivered.
type Notification struct {
	message popup
	actions []*Action
	panel   *Panel
	tenant  any
}

// NewNotification creates an empty notification.
func NewNotification() *Notification { return &Notification{} }

// ID sets the notification's ID. A blank ID is ignored.
func (n *Notification) ID(id string) *Notification {
	n.message.ID = id
	if strings.TrimSpace(id) == "" {
		n.message.ID = ""
	}

	return n
}

// Title sets the heading. An HTMLString renders as HTML.
func (n *Notification) Title[T string | HTMLString](title T) *Notification {
	n.message.Title = title

	return n
}

// Body sets the text below the title. An HTMLString renders as HTML.
func (n *Notification) Body[T string | HTMLString](body T) *Notification {
	n.message.Body = body

	return n
}

// Status sets the status, such as "success" or "danger", which picks the default icon and color.
func (n *Notification) Status(status string) *Notification {
	n.message.Status = status

	return n
}

// Success sets the "success" status.
func (n *Notification) Success() *Notification { return n.Status("success") }

// Info sets the "info" status.
func (n *Notification) Info() *Notification { return n.Status("info") }

// Warning sets the "warning" status.
func (n *Notification) Warning() *Notification { return n.Status("warning") }

// Danger sets the "danger" status.
func (n *Notification) Danger() *Notification { return n.Status("danger") }

// Icon replaces the status icon.
func (n *Notification) Icon(icon string) *Notification {
	n.message.Icon = icon

	return n
}

// IconColor replaces the status icon color.
func (n *Notification) IconColor(color Color) *Notification {
	n.message.IconColor = color

	return n
}

// Color tints the notification.
func (n *Notification) Color(color Color) *Notification {
	n.message.Color = color

	return n
}

// Persistent keeps the popup open until the user closes it.
func (n *Notification) Persistent(persistent bool) *Notification {
	n.message.Persistent = persistent

	return n
}

// IsPersistent reports whether the popup stays open until dismissed.
func (n *Notification) IsPersistent() bool { return n.message.Persistent }

// Actions replaces the buttons below the content, which render as small links
// by default. A button opens a URL, runs an action on a page or dispatches a
// browser event, and never runs code of its own. Hidden buttons are left out
// when the notification is sent.
func (n *Notification) Actions(actions ...*Action) *Notification {
	if slices.Contains(actions, nil) {
		panic("filament: a notification button cannot be nil")
	}
	n.actions = slices.Clone(actions)

	return n
}

// MarshalJSON encodes only the reusable content, without popup state. Button
// callbacks run without a request; sending the notification resolves them for one.
func (n *Notification) MarshalJSON() ([]byte, error) {
	message, err := n.resolve(context.Background())
	if err != nil {
		return nil, err
	}

	return json.Marshal(message.notificationContent)
}

// Send queues a popup for the method response or next panel page.
func (n *Notification) Send(request *web.Request) error {
	message, err := n.resolve(request)
	if err != nil {
		return err
	}
	if !request.HasSession() {
		return errors.New("filament: notifications require a session")
	}
	if message.ID == "" {
		message.ID = str.Random(32)
	}
	session := request.Session()
	messages, _ := session.Value[[]popup](notificationMailbox)
	session.Put(notificationMailbox, append(messages, message))

	return nil
}

func (n *Notification) validate() error {
	if n == nil || n.message.Title == nil {
		return errors.New("filament: a notification requires a title")
	}
	switch n.message.Status {
	case "", "success", "info", "warning", "danger":
	default:
		return errors.New("filament: invalid notification status")
	}
	for _, color := range []Color{n.message.Color, n.message.IconColor} {
		if color != "" && !colorName.MatchString(string(color)) {
			return errors.New("filament: invalid notification color")
		}
	}

	return nil
}

// resolve validates the notification and resolves its buttons for ctx.
// Visibility is checked once, when sending. Using a button checks access again.
func (n *Notification) resolve(ctx context.Context) (popup, error) {
	if err := n.validate(); err != nil {
		return popup{}, err
	}
	message := n.message
	if len(n.actions) == 0 {
		return message, nil
	}

	here := at(ctx, where{triggers: slotTriggers{action: (&Link{}).Size(SizeSmall)}}, copyState(nil))
	names := map[string]bool{}
	for _, action := range n.actions {
		hidden, err := action.hidden.Resolve(here)
		if err != nil {
			return popup{}, err
		}
		if authorize := action.authorizer(); !hidden && authorize != nil {
			allowed, err := resourceAllowed(authorize(here.Clone()))
			if err != nil {
				return popup{}, err
			}
			hidden = !allowed
		}
		if hidden {
			continue
		}
		if names[action.key] {
			return popup{}, fmt.Errorf("filament: a notification has more than one button named %q", action.key)
		}
		names[action.key] = true
		props, err := action.notificationProps(here)
		if err != nil {
			return popup{}, err
		}
		message.Actions = append(message.Actions, props)
	}

	return message, nil
}

// notificationProps resolves a notification button, which only names where it leads.
func (a *ActionBase[Self]) notificationProps(ctx *Context) (map[string]any, error) {
	if a.handler.call != nil || a.submit != nil || a.refreshForm != nil || a.opensModal() || len(a.surfaces) > 0 || a.resourceAction != nil || a.recordBinding != nil {
		return nil, fmt.Errorf("filament: notification button %q can open a URL, dispatch a browser event or run an action on a page, but can't run its own handler or open a modal", a.key)
	}
	if a.markAsRead && a.markAsUnread {
		return nil, fmt.Errorf("filament: notification button %q can't mark the notification as both read and unread", a.key)
	}
	if len(a.dispatchData) > 0 && a.dispatch == "" {
		return nil, fmt.Errorf("filament: notification button %q sets event data without Dispatch", a.key)
	}

	settings, err := a.triggerPresentation(ctx)
	if err != nil {
		return nil, err
	}
	settings["label"], settings["disabled"], settings["url"], settings["page"] = a.label, a.disabled, a.url, a.page
	for _, name := range []string{"openUrlInNewTab", "postToUrl"} {
		if option, ok := a.options[name]; ok {
			settings[name] = option
		}
	}
	props, expressions, err := resolveProps(ctx, settings)
	if err != nil {
		return nil, err
	}
	if len(expressions) > 0 {
		return nil, fmt.Errorf("filament: notification button %q can't use expressions", a.key)
	}

	props["name"] = a.key
	if props["url"] == "" {
		delete(props, "url")
	}
	if page := props["page"]; page == "" {
		delete(props, "page")
	} else {
		props["page"] = map[string]string{"url": page.(string), "action": a.key}
	}
	if a.dispatch != "" {
		dispatch := map[string]any{"event": a.dispatch}
		if len(a.dispatchData) > 0 {
			dispatch["data"] = a.dispatchData
		}
		props["dispatch"] = dispatch
	}
	for name, enabled := range map[string]bool{"close": a.close, "markAsRead": a.markAsRead, "markAsUnread": a.markAsUnread, "openUrlInNewTab": props["openUrlInNewTab"] == true, "postToUrl": props["postToUrl"] == true} {
		if enabled {
			props[name] = true
		} else {
			delete(props, name)
		}
	}

	return props, nil
}

func pullNotifications(request *web.Request) []popup {
	if !request.HasSession() {
		return nil
	}
	messages, _ := request.Session().Pull[[]popup](notificationMailbox)

	return messages
}

type notificationSetting interface {
	*Notification | func(*Context) (*Notification, error)
}

func notificationProp[V notificationSetting](setting V) Prop[popup] {
	notification := NewProp[*Notification](setting)

	return NewProp[popup](func(ctx *Context) (popup, error) {
		value, err := notification.Resolve(ctx)
		if err != nil {
			return popup{}, err
		}

		return value.resolve(ctx)
	})
}
