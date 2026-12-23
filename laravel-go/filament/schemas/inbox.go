package schemas

import (
	"errors"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
)

// Inbox lists outstanding work from application-defined sources.
type Inbox struct {
	filament.ComponentBase[*Inbox]
}

// NewInbox returns an empty inbox keyed "inbox".
func NewInbox() *Inbox {
	inbox := &Inbox{}
	inbox.ComponentBase = filament.NewComponentBase(inbox)

	return inbox.Key("inbox")
}

// Sources resolves items in declaration order on each request, including action requests.
func (i *Inbox) Sources(sources ...func(ctx *filament.Context) ([]*InboxItem, error)) *Inbox {
	return i.Schema(func(ctx *filament.Context) ([]filament.Component, error) {
		var components []filament.Component
		seen := make(map[string]bool)
		for _, source := range sources {
			items, err := source(ctx)
			if err != nil {
				return nil, err
			}

			for _, item := range items {
				key := item.GetKey()
				if strings.TrimSpace(key) == "" || strings.Contains(key, ".") || seen[key] {
					return nil, errors.New("filament: inbox items need distinct, non-empty keys without dots")
				}
				seen[key] = true
				components = append(components, item)
			}
		}

		return components, nil
	})
}

// Node returns the inbox's type.
func (i *Inbox) Node() filament.Node { return filament.Node{Type: "inbox"} }
