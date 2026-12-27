// Package filament is Filament for Laravel Go applications.
//
// Install each [Panel] with laravel.Options.Packages. Its pages render with
// Inertia, so the app needs inertia.Middleware. Load assets in the root view
// with the filamentVite template function:
//
//	{{filamentVite "resources/js/app.tsx"}}
//
// It loads the current panel's theme and page component, the app entry point,
// and the React refresh script during development. For non-panel pages, pass
// optional app styles after the entry point; panel pages load their theme instead.
//
// Callbacks, such as a select's options, receive one [*Context], which is the
// request's context.Context and holds the form's current values in
// ctx.State, so they can depend on the logged-in user, through
// auth.User[U](ctx), and on other fields. Protect a panel with [Panel.CanAccessPanel],
// [Panel.Login] and [PanelLogin.CanAccessPanel], or [Panel.Middleware].
//
// # Schemas
//
// A [Schema] combines components from the same module. Use the schemas
// package for layout and content, such as schemas.NewSection, or embed
// [ComponentBase] in your own component.
//
// # Forms
//
// Use forms.NewForm to load, validate and submit values from fields such as
// forms.NewTextInput. Embed [FieldBase] to build a custom field or
// [CollectionBase] for a field with a schema per item.
//
// # Infolists
//
// Build an infolist by placing read-only entries directly in a [Schema],
// on a page or alongside form fields. Use infolists.NewTextEntry to display a
// labelled value or embed [EntryBase] to build a custom entry. Entries can
// read data bound with [Schema.Subject] or preview fields with
// [Schema.FromState] without adding values to the form submission.
package filament
