// Package filament is Filament for Laravel Go applications.
//
// Callbacks, such as a select's options, receive the request as their ctx
// argument and the form's current values as a [FormState] argument, so they
// can depend on the logged-in user, through auth.User[U](ctx), and on other
// fields. Panels have no access control of their own: protect them with
// [Panel.WithMiddleware].
package filament
