// Package filament is Filament for Laravel Go applications.
//
// Install each [Panel] with laravel.Options.Packages. Its pages render with
// Inertia, so the app needs inertia.Middleware, and its root view loads the
// panel's assets from the view data that every panel page passes: the theme's
// CSS in .Data.filament.theme and the page component in .Data.filament.page,
// as in {{vite .Data.filament.theme "resources/js/app.tsx" .Data.filament.page}}.
//
// Callbacks, such as a select's options, receive the request's context as
// their ctx argument and the form's current values as a [FormState]
// argument, so they can depend on the logged-in user, through
// auth.User[U](ctx), and on other fields. Panels have no access control of
// their own: protect them with [Panel.WithMiddleware].
package filament
