package schemas

import "github.com/filamentphp/filament-laravel-go"

// InboxItem describes one outstanding task and its available actions.
type InboxItem struct {
	filament.ComponentBase[*InboxItem]

	title    string
	assignee *inboxAssignee
}

type inboxAssignee struct {
	Type  string `json:"type"`
	ID    string `json:"id"`
	Label string `json:"label"`
	Mine  bool   `json:"mine"`
}

// NewInboxItem uses the item's key as its default title.
func NewInboxItem(key string) *InboxItem {
	item := &InboxItem{title: key}
	item.ComponentBase = filament.NewComponentBase(item)

	return item.Key(key)
}

// Title sets the task's display text.
func (i *InboxItem) Title(title string) *InboxItem {
	i.title = title

	return i
}

// AssignedTo identifies the person responsible and whether they are the current user.
func (i *InboxItem) AssignedTo(id, label string, mine bool) *InboxItem {
	i.assignee = &inboxAssignee{Type: "person", ID: id, Label: label, Mine: mine}

	return i
}

// AssignedToGroup identifies the responsible group and whether the current user belongs to it.
func (i *InboxItem) AssignedToGroup(id, label string, mine bool) *InboxItem {
	i.assignee = &inboxAssignee{Type: "group", ID: id, Label: label, Mine: mine}

	return i
}

// Actions sets the actions available on this item.
func (i *InboxItem) Actions(actions ...*filament.Action) *InboxItem {
	components := make([]filament.Component, len(actions))
	for index, action := range actions {
		components[index] = action
	}

	return i.Schema(components)
}

// Node returns the item's title and assignment.
func (i *InboxItem) Node() filament.Node {
	return filament.Node{Type: "inbox-item", Props: map[string]any{"title": i.title, "assignee": i.assignee}}
}
