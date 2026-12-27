package schemas

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/collaboration"
)

// CollaborationCenter lists the viewer's discussions, unread messages and mentions.
type CollaborationCenter struct {
	filament.ComponentBase[*CollaborationCenter]
}

// NewCollaborationCenter returns a center keyed "collaborationCenter".
func NewCollaborationCenter() *CollaborationCenter {
	center := &CollaborationCenter{}
	center.ComponentBase = filament.NewLeafComponentBase(center, "collaboration-center")

	return center.Key("collaborationCenter")
}

// Node identifies the center without reading discussion activity.
func (*CollaborationCenter) Node() filament.Node { return filament.Node{Type: "collaboration-center"} }

// Render starts on the first page of joined discussions.
func (c *CollaborationCenter) Render(ctx *filament.Context) (filament.Node, error) {
	node := c.Node()
	props, err := collaboration.DiscussionPage(ctx, "joined", 1)
	node.Props = props

	return node, err
}

// Methods exposes the same discussion listing for each tab and page.
func (*CollaborationCenter) Methods() map[string]filament.Method {
	type arguments struct {
		Tab  string `json:"tab"`
		Page int    `json:"page"`
	}

	return map[string]filament.Method{
		"getDiscussions": filament.NewMethod(func(ctx *filament.Context, input arguments) (map[string]any, error) {
			return collaboration.DiscussionPage(ctx, input.Tab, input.Page)
		}),
	}
}
