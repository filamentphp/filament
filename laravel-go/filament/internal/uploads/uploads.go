// Package uploads lets the forms package reach upload behaviour that isn't
// part of the public API.
package uploads

import "context"

// IsFilled reports whether the form filled the current component with the
// existing reference itself, rather than the browser sending it alone. Package
// filament sets it.
var IsFilled func(ctx context.Context, reference string) (bool, error)

// CanSignEntryFile reports whether entry, an entry embedding
// filament.EntryBase, may sign a temporary URL for reference, a stored file
// in its state. An entry that reads its state from the server can. One that
// previews a form field only can on a page visit, which renders state the
// server filled, or for the file the server filled into that field. Package
// filament sets it.
var CanSignEntryFile func(ctx context.Context, entry any, reference string) (bool, error)

// PreviewsFormField reports whether entry, an entry embedding
// filament.EntryBase, previews a form field, whose value the browser can
// change. Package filament sets it.
var PreviewsFormField func(ctx context.Context, entry any) bool

// WithoutMinSize removes the minimum file size of policy, a *filament.Upload.
// Package filament sets it.
var WithoutMinSize func(policy any)
