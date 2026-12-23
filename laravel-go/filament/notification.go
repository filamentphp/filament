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

func NewNotification() *Notification { return &Notification{} }

func (n *Notification) ID(id string) *Notification {
	n.message.ID = id
	if strings.TrimSpace(id) == "" {
		n.message.ID = ""
	}
	return n
}

func (n *Notification) Title[T string | HTMLString](title T) *Notification {
	n.message.Title = title
	return n
}
func (n *Notification) Body[T string | HTMLString](body T) *Notification {
	n.message.Body = body
	return n
}
func (n *Notification) Status(status string) *Notification  { n.message.Status = status; return n }
func (n *Notification) Success() *Notification              { return n.Status("success") }
func (n *Notification) Info() *Notification                 { return n.Status("info") }
func (n *Notification) Warning() *Notification              { return n.Status("warning") }
func (n *Notification) Danger() *Notification               { return n.Status("danger") }
func (n *Notification) Icon(icon string) *Notification      { n.message.Icon = icon; return n }
func (n *Notification) IconColor(color Color) *Notification { n.message.IconColor = color; return n }
func (n *Notification) Color(color Color) *Notification     { n.message.Color = color; return n }
func (n *Notification) Persistent(persistent bool) *Notification {
	n.message.Persistent = persistent
	return n
}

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
