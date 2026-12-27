package schemas

import "github.com/filamentphp/filament-laravel-go"

// Link draws a trigger as a text link.
type Link = filament.Link

// NewLink returns a trigger drawn as a text link, even when it runs a server
// action.
func NewLink() *Link { return &Link{} }
