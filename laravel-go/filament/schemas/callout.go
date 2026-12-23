package schemas

import "github.com/filamentphp/filament-laravel-go"

// Callout highlights instructions or feedback alongside the content they concern.
type Callout = filament.Callout

// NewCallout returns a callout with the given [Callout.Heading].
func NewCallout[V filament.TextContent](heading V) *Callout {
	return filament.NewCallout(heading)
}
