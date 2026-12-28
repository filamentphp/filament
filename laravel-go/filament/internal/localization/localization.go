// Package localization resolves Filament's built-in text for the current request.
package localization

import (
	"context"
	"embed"
	"encoding/json"
	"io/fs"
	"net/http"
	"strconv"
	"strings"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/lang"
	"go.laravel.com/view"
	"go.laravel.com/web"
)

//go:embed lang/*.json dates/*.json browser.json
var files embed.FS

var (
	english = readCatalog("en")
	browser = readBrowser()
)

// Translations registers Filament's catalogues once even when an application has several panels.
type Translations struct{}

// Register loads built-in messages and generated date translations before application overrides.
func (Translations) Register(app *laravel.Registrar) error {
	for _, directory := range []string{"lang", "dates"} {
		translations, err := fs.Sub(files, directory)
		if err != nil {
			return err
		}
		app.Translations(translations)
	}

	return nil
}

// Laravel's template translator also supports schema inspection without an
// application scope. lang.Get intentionally panics in that context.
func translate(ctx context.Context, key string, pairs ...any) string {
	lookup := view.Funcs(ctx)["__"].(func(string, ...any) (string, error))
	text, err := lookup(key, pairs...)
	if err != nil {
		panic(err)
	}

	return text
}

// Replace fills placeholders in a template that's already translated.
func Replace(text string, pairs ...any) string {
	return translate(context.Background(), text, pairs...)
}

// Get keeps the package's English defaults even when the application's
// configured fallback has no translation of a package ID.
func Get(ctx context.Context, key string, pairs ...any) string {
	if ctx == nil {
		ctx = context.Background()
	}
	if text := translate(ctx, key, pairs...); text != key {
		return text
	}
	if source, exists := english[key]; exists {
		return Replace(source, pairs...)
	}

	return key
}

// Abort responds with the localized HTTP status text.
func Abort(ctx context.Context, status int) *web.Response {
	return web.Abortf(status, "%s", Status(ctx, status))
}

// Status falls back to Laravel's translation of the standard HTTP status text.
func Status(ctx context.Context, status int) string {
	key := "filament::errors.http." + strconv.Itoa(status)
	if text := Get(ctx, key); text != key {
		return text
	}
	if text := http.StatusText(status); text != "" {
		return Get(ctx, text)
	}

	return Get(ctx, "filament::errors.error")
}

// Props carries only the translations rendered by browser controls.
type Props struct {
	Locale        string            `json:"locale"`
	Direction     string            `json:"direction"`
	Translations  map[string]string `json:"translations"`
	PluralLocales map[string]string `json:"pluralLocales,omitempty"`
}

// ForRequest resolves the locale, direction and browser controls together.
func ForRequest(ctx context.Context) Props {
	props := Props{Locale: lang.Locale(ctx), Direction: "ltr", Translations: map[string]string{}}
	if lang.Get(ctx, "filament-panels::layout.direction") == "rtl" {
		props.Direction = "rtl"
	}
	fallback := config.From(ctx).App.FallbackLocale
	fallbackContext := lang.WithLocale(ctx, fallback)
	props.PluralLocales = map[string]string{}
	for _, key := range browser {
		if text := lang.Get(ctx, key); text != key && text != english[key] {
			props.Translations[key] = text
			// Laravel returns the resolved text without the locale that supplied it.
			if fallback != props.Locale && strings.Contains(text, "|") && text == lang.Get(fallbackContext, key) {
				props.PluralLocales[key] = fallback
			}
		}
	}

	return props
}

func readCatalog(locale string) map[string]string {
	data, err := files.ReadFile("lang/" + locale + ".json")
	if err != nil {
		panic(err)
	}
	var lines map[string]string
	if err := json.Unmarshal(data, &lines); err != nil {
		panic(err)
	}

	return lines
}

func readBrowser() []string {
	data, err := files.ReadFile("browser.json")
	if err != nil {
		panic(err)
	}
	var keys []string
	if err := json.Unmarshal(data, &keys); err != nil {
		panic(err)
	}

	return keys
}
