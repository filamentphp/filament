package filament_test

import (
	"encoding/json"
	"strconv"
	"testing"
	"testing/fstest"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/inertia"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/web"
)

func TestAccountPagesResolveTheirOwnHeadingSubmitAndFieldTranslationsForEachRequest(t *testing.T) {
	locale := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request.Context(), request.Header.Get("X-Locale"))))
	})
	pages := []struct {
		path, prefix, submit, login string
		fields                      []string
	}{
		{"login", "login", "authenticate", "", []string{"email", "password", "remember"}},
		{"register", "register", "register", "register", []string{"name", "email", "password", "password_confirmation"}},
		{"password-reset/request", "password-reset/request-password-reset", "request", "password-reset/request-password-reset", []string{"email"}},
		{"password-reset/reset/example", "password-reset/reset-password", "reset", "password-reset/request-password-reset", []string{"email", "password", "password_confirmation", "token"}},
	}
	files := fstest.MapFS{}
	for _, locale := range []string{"ar", "en"} {
		translations := map[string]string{}
		for _, page := range pages {
			prefix := "filament-panels::auth/pages/" + page.prefix
			translations[prefix+".title"] = locale + " " + page.prefix + " title"
			translations[prefix+".heading"] = locale + " " + page.prefix + " heading"
			translations[prefix+".form.actions."+page.submit+".label"] = locale + " " + page.prefix + " submit"
			for _, field := range page.fields {
				translations[prefix+".form."+field+".label"] = locale + " " + page.prefix + " " + field
			}
			if page.login != "" {
				translations["filament-panels::auth/pages/"+page.login+".actions.login.label"] = locale + " " + page.login + " login"
			}
		}
		data, err := json.Marshal(translations)
		if err != nil {
			t.Fatal(err)
		}
		files[locale+".json"] = &fstest.MapFile{Data: data}
	}
	client := laraveltest.New(t, laravel.Options{
		Packages:     []laravel.Package{loginPanel("admin").CanAccessPanel(true).Registration().PasswordReset().Middleware(locale)},
		Translations: files,
		Middleware:   func(stack *laravel.Middleware, _ *config.Config) { stack.Web.Append(inertia.Middleware{}) },
		Views:        fstest.MapFS{"app.html": {Data: []byte(localizationRootView)}},
	}, laraveltest.Env(map[string]string{"DATABASE_URL": ""}))
	for range 2 {
		for _, locale := range []string{"ar", "en"} {
			for _, page := range pages {
				response := client.WithHeader("X-Locale", locale).Get("/admin/"+page.path).AssertOK().
					AssertProp("page.title", locale+" "+page.prefix+" title").
					AssertProp(authHeader+".props.heading", locale+" "+page.prefix+" heading").
					AssertProp(authForm+".props.submitActionLabel", locale+" "+page.prefix+" submit")
				for index, field := range page.fields {
					response.AssertProp(authForm+".schema."+strconv.Itoa(index)+".props.label", locale+" "+page.prefix+" "+field)
				}
				if page.login != "" {
					response.AssertProp(authHeader+".schema.0.props.label", locale+" "+page.login+" login")
				}
			}
		}
	}
}
