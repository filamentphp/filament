// Package uploads lets the forms package reach upload behaviour that isn't
// part of the public API.
package uploads

import "context"

// IsFilled reports whether the form filled the current component with the
// existing reference itself, rather than the browser sending it alone. Package
// filament sets it.
var IsFilled func(ctx context.Context, reference string) (bool, error)
