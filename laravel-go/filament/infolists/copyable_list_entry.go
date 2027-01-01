package infolists

import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/internal/fields"
)

// copyableListEntry holds the separator and per-swatch copy settings.
type copyableListEntry[Self any] struct {
	owner            Self
	separator        filament.Prop[string]
	copyable         filament.Prop[bool]
	copyableState    filament.Prop[string]
	hasCopyableState bool
	copyMessage      filament.Prop[string]
}

// Separator splits text state into a list. Empty text removes the separator.
func (e *copyableListEntry[Self]) Separator[V string | func(ctx *filament.Context) (string, error)](separator V) Self {
	e.separator = filament.NewProp[string](separator)

	return e.owner
}

// Copyable lets the user copy each value to the clipboard.
func (e *copyableListEntry[Self]) Copyable[V bool | func(ctx *filament.Context) (bool, error) | filament.Expression[bool]](copyable V) Self {
	e.copyable = filament.NewProp[bool](copyable)

	return e.owner
}

// CopyableState sets the text copied instead of each displayed value. The
// callback runs for each value.
func (e *copyableListEntry[Self]) CopyableState[V string | func(ctx *filament.Context) (string, error)](state V) Self {
	e.copyableState = filament.NewProp[string](state)
	e.hasCopyableState = true

	return e.owner
}

// CopyMessage sets the message shown after copying, "Copied" by default. Blank text restores it.
func (e *copyableListEntry[Self]) CopyMessage[V string | func(ctx *filament.Context) (string, error) | filament.Expression[string]](message V) Self {
	e.copyMessage = filament.NewProp[string](message)

	return e.owner
}

func (e *copyableListEntry[Self]) hasSeparator() bool {
	value, fixed := e.separator.Value()

	return !fixed || value != ""
}

func (e *copyableListEntry[Self]) separateState(ctx *filament.Context, state any) (any, error) {
	if text, ok := state.(string); ok && e.hasSeparator() {
		separator, err := e.separator.Resolve(ctx)
		if err != nil {
			return nil, err
		}
		if separator != "" {
			state = strings.Split(text, separator)
		}
	}

	return state, nil
}

func (e *copyableListEntry[Self]) copyProps(ctx *filament.Context, props map[string]any) (bool, error) {
	copyable, err := optional(ctx, props, "copyable", e.copyable, false)
	if err != nil {
		return false, err
	}
	// The message is only needed while copying can be on, including in the browser.
	if !copyable && fields.PropExpression(e.copyable) == nil {
		return false, nil
	}
	props["copyMessage"] = orTranslated(e.copyMessage, "filament::components/copyable.messages.copied")

	return true, nil
}
