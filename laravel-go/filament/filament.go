// Package filament is Filament for Laravel Go applications.
//
// Install each [Panel] with laravel.Options.Packages. Its pages render with
// Inertia, so the app needs inertia.Middleware. Load assets in the root view
// with the filamentVite template function:
//
//	{{filamentVite . "resources/js/app.tsx"}}
//
// It loads the current panel's theme and page component, the app entry point,
// and the React refresh script during development. For non-panel pages, pass
// optional app styles after the entry point; panel pages load their theme instead.
//
// Callbacks, such as a select's options, receive one [*Context], which is the
// request's context.Context and holds the form's current values in
// ctx.State, so they can depend on the logged-in user, through
// auth.User[U](ctx), and on other fields. Panels have no access control of
// their own: protect them with [Panel.Middleware].
package filament
