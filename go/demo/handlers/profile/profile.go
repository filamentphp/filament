package profile

import (
	"log/slog"

	"go.laravel.com/inertia"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"
)

type UpdateProfile struct {
	Name    string  `json:"name"`
	Email   string  `json:"email"`
	Website *string `json:"website"`
}

func (f *UpdateProfile) Rules() validation.Rules {
	return validation.For(f,
		rule.Field(&f.Name, rule.Required, rule.Max(255)),
		rule.Field(&f.Email, rule.Required, rule.Email),
		rule.Field(&f.Website, rule.Max(255)),
	)
}

func Edit(r *web.Request) *web.Response {
	return inertia.Render("Profile", inertia.Props{})
}

func Update(r *web.Request) *web.Response {
	profile, err := r.Validate[UpdateProfile]()
	if err != nil {
		return web.Fail(err)
	}

	// The demo doesn't store profiles; it only shows Filament's fields round-tripping validation.
	slog.Info("Profile saved", "name", profile.Name, "email", profile.Email)

	return web.Back()
}
