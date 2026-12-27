package filament

import (
	"encoding/json"
	"errors"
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
}

type popup struct {
	notificationContent
	ID         string `json:"id,omitempty"`
	Persistent bool   `json:"persistent,omitzero"`
}

// Notification describes a message independently of where it is delivered.
type Notification struct {
	message popup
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

// MarshalJSON encodes only the reusable content, without popup state.
func (n *Notification) MarshalJSON() ([]byte, error) {
	if err := n.validate(); err != nil {
		return nil, err
	}

	return json.Marshal(n.message.notificationContent)
}

// Send queues a popup for the method response or next panel page.
func (n *Notification) Send(request *web.Request) error {
	if err := n.validate(); err != nil {
		return err
	}
	if !request.HasSession() {
		return errors.New("filament: notifications require a session")
	}
	message := n.message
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
		if err := value.validate(); err != nil {
			return popup{}, err
		}

		return value.message, nil
	})
}
