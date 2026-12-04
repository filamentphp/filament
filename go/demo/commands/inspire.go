package commands

import (
	"context"

	"go.laravel.com/console"
	"go.laravel.com/inspiring"
)

// Inspire prints an inspiring quote.
type Inspire struct{}

func (*Inspire) Name() string        { return "inspire" }
func (*Inspire) Description() string { return "Display an inspiring quote" }

func (*Inspire) Run(ctx context.Context, c *console.Console) error {
	c.Line(inspiring.Quote())

	return nil
}
