package filament_test

import (
	"encoding/json"
	"os"
	"strings"
	"testing"
	"testing/fstest"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/inertia"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/routing"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"
)

const localizationRootView = `<!DOCTYPE html><html><head>{{.Head}}</head><body>{{.Body}}</body></html>`

func TestLocalizationResolvesSharedSchemasAndBrowserMessagesForEachHTTPRequest(t *testing.T) {
	data, err := os.ReadFile("../../conformance/localization.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases []struct {
		Locale, Direction, Dashboard string
		Translations                 map[string]string
	}
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}
	locale := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request.Context(), request.Header.Get("X-Locale"))))
	})
	schema := filament.NewSchema(forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"saved": "Dashboard"}, nil
	}).Schema(filament.NewSchema(
		forms.NewSelect("enabled").Boolean(),
		forms.NewSelect("custom").Boolean().BooleanTrueLabel("Yes").BooleanFalseLabel(""),
		forms.NewTextInput("saved").Label("Dashboard"),
		schemas.NewWizard([]*schemas.Step{schemas.NewStep("الطلب"), schemas.NewStep("التوصيل")}).Label("الشراء"),
	))).Name("settings")
	client := laraveltest.New(t, laravel.Options{
		Packages:   []laravel.Package{filament.NewPanel("admin").Middleware(locale).Pages(filament.NewPage("dashboard").Content(schema)).EmbeddableSchemas(schema)},
		Middleware: func(stack *laravel.Middleware, _ *config.Config) { stack.Web.Append(inertia.Middleware{}) },
		Views:      fstest.MapFS{"app.html": {Data: []byte(localizationRootView)}},
	}, laraveltest.Env(map[string]string{"DATABASE_URL": ""}))
	for range 2 {
		for _, test := range cases {
			response := client.WithHeader("X-Locale", test.Locale).Get("/admin/dashboard").AssertOK().
				AssertProp("page.title", test.Dashboard).
				AssertProp("panel.navigation.0.items.0.label", test.Dashboard).
				AssertProp("localization.locale", test.Locale).
				AssertProp("localization.direction", test.Direction).
				AssertProp("page.schema.0.schema.1.props.options.0.label", "Yes").
				AssertProp("page.schema.0.schema.1.props.options.1.label", "").
				AssertProp("page.schema.0.schema.2.props.label", "Dashboard").
				AssertProp("page.schema.0.props.state.saved", "Dashboard")
			trueLabel, falseLabel := "Yes", "No"
			previous, next := "Previous", "Next"
			if test.Locale == "ar" {
				trueLabel, falseLabel = "نعم", "لا"
				previous, next = "الخطوة السابقة", "الخطوة التالية"
			}
			response.AssertProp("page.schema.0.schema.0.props.options.0.label", trueLabel).
				AssertProp("page.schema.0.schema.0.props.options.1.label", falseLabel).
				AssertProp("page.schema.0.schema.3.key", "form.الشراء::wizard").
				AssertProp("page.schema.0.schema.3.schema.0.schema.0.props.label", previous).
				AssertProp("page.schema.0.schema.3.schema.1.schema.0.props.label", next)
			translations := response.Prop[map[string]string]("localization.translations")
			if len(test.Translations) == 0 && len(translations) != 0 {
				t.Fatal("the response duplicated the browser's English defaults")
			}
			for key, want := range test.Translations {
				if got := translations[key]; got != want {
					t.Fatalf("%s %s: got %q, want %q", test.Locale, key, got, want)
				}
			}
			if _, leaked := translations["filament-panels::auth/pages/login.messages.failed"]; leaked {
				t.Fatal("a server-only translation was exposed")
			}
			if text := translations["filament::components/pagination.overview"]; test.Locale == "ar" && (!strings.Contains(text, ":first") || !strings.Contains(text, ":last") || !strings.Contains(text, ":total")) {
				t.Fatalf("named placeholders were lost: %q", text)
			}
			client.WithHeader("X-Locale", test.Locale).GetJSON("/admin/_schemas/settings").AssertOK().
				AssertJSONPath("localization.locale", test.Locale).AssertJSONPath("localization.direction", test.Direction).
				AssertJSONPath("schema.0.schema.0.props.options.0.label", trueLabel)
		}
	}
}

func TestLocalizationUsesNativeApplicationOverridesAndUnsupportedFallbackKeepsEnglish(t *testing.T) {
	locale := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request.Context(), request.Header.Get("X-Locale"))))
	})
	form := forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewTextInput("name").Required(true),
		forms.NewTextInput("city").Rule(rule.Required),
		forms.NewTextInput("custom").Required(true).ValidationMessages(map[string]string{"required": "Keep :attribute as written."}),
	))
	client := laraveltest.New(t, laravel.Options{
		Packages: []laravel.Package{filament.NewPanel("admin").Middleware(locale).Pages(filament.NewPage("dashboard").Content(filament.NewSchema(form)))},
		Translations: fstest.MapFS{"ar.json": {Data: []byte(`{
			"filament-panels::pages/dashboard.title":"لوحتي",
			"filament-tables::table.actions.filter.label":"مرشحاتي",
			"name":"project name",
			"city":"project city",
			"The :attribute field is required.":":Attribute / :ATTRIBUTE مطلوب"
		}`)}},
		Middleware: func(stack *laravel.Middleware, _ *config.Config) { stack.Web.Append(inertia.Middleware{}) },
		Views:      fstest.MapFS{"app.html": {Data: []byte(localizationRootView)}},
	}, laraveltest.Env(map[string]string{"DATABASE_URL": "", "APP_FALLBACK_LOCALE": "zz"}))
	response := client.WithHeader("X-Locale", "ar").Get("/admin/dashboard").AssertOK().AssertProp("page.title", "لوحتي")
	if got := response.Prop[map[string]string]("localization.translations")["filament-tables::table.actions.filter.label"]; got != "مرشحاتي" {
		t.Fatalf("got %q, want native override", got)
	}
	client.WithHeader("X-Locale", "zz").Get("/admin/dashboard").AssertOK().AssertProp("page.title", "Dashboard").AssertProp("localization.direction", "ltr")
	client.WithHeader("X-Locale", "en").Get("/admin/dashboard").AssertOK().AssertProp("page.title", "Dashboard")
	request := map[string]any{"component": "form", "method": "submit", "state": map[string]any{}}
	client.WithHeader("X-Locale", "ar").PostJSON("/admin/dashboard", request).AssertOK().
		AssertJSONPath("errors.name", "Project name / PROJECT NAME مطلوب").
		AssertJSONPath("errors.city", "Project city / PROJECT CITY مطلوب").
		AssertJSONPath("errors.custom", "Keep custom as written.")
	for _, locale := range []string{"zz", "en"} {
		client.WithHeader("X-Locale", locale).PostJSON("/admin/dashboard", request).AssertOK().
			AssertJSONPath("errors.name", "The name field is required.").
			AssertJSONPath("errors.city", "The city field is required.").
			AssertJSONPath("errors.custom", "Keep custom as written.")
	}
}

func TestLocalizationUsesTheFallbackLanguageForPluralForms(t *testing.T) {
	client := laraveltest.New(t, laravel.Options{
		Packages:   []laravel.Package{filament.NewPanel("admin")},
		Middleware: func(stack *laravel.Middleware, _ *config.Config) { stack.Web.Append(inertia.Middleware{}) },
		Views:      fstest.MapFS{"app.html": {Data: []byte(localizationRootView)}},
	}, laraveltest.Env(map[string]string{"DATABASE_URL": "", "APP_LOCALE": "fr", "APP_FALLBACK_LOCALE": "ar"}))
	response := client.Get("/admin/dashboard").AssertOK().AssertProp("localization.locale", "fr")
	if got := response.Prop[map[string]string]("localization.pluralLocales")["filament-schemas::components.inbox.outstanding"]; got != "ar" {
		t.Fatalf("got plural locale %q, want ar", got)
	}
}

func TestLocalizationKeepsNativeValidationOverridesAndEveryJoinedFailure(t *testing.T) {
	locale := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request.Context(), request.Header.Get("X-Locale"))))
	})
	form := forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewTextInput("username").MinLength(5),
		forms.NewTextInput("password").Rule(rule.Password.Min(12).MixedCase().Numbers()).ShowAllValidationMessages(true),
		forms.NewTextInput("custom").Rule(rule.Message(rule.Alpha, "Keep this rule message.")),
	))
	client := laraveltest.New(t, laravel.Options{
		Packages: []laravel.Package{filament.NewPanel("admin").Middleware(locale).Pages(filament.NewPage("dashboard").Content(filament.NewSchema(form)))},
		Translations: fstest.MapFS{"ar.json": {Data: []byte(`{
			"The :attribute field must be at least :min characters.":"At least :min :attribute",
			"The :attribute field must contain at least one uppercase and one lowercase letter.":"Mixed :attribute",
			"The :attribute field must contain at least one number.":"Native :attribute number"
		}`)}},
		Middleware: func(stack *laravel.Middleware, _ *config.Config) { stack.Web.Append(inertia.Middleware{}) },
		Views:      fstest.MapFS{"app.html": {Data: []byte(localizationRootView)}},
	}, laraveltest.Env(map[string]string{"DATABASE_URL": ""}))
	request := map[string]any{"component": "form", "method": "submit", "state": map[string]any{"username": "abc", "password": "abcdefgh", "custom": "123"}}
	for range 2 {
		client.WithHeader("X-Locale", "ar").PostJSON("/admin/dashboard", request).AssertOK().
			AssertJSONPath("errors.username", "At least 5 username").
			AssertJSONPath("errors.password", []string{"At least 12 password", "Mixed password", "Native password number"}).
			AssertJSONPath("errors.custom", "Keep this rule message.")
		client.WithHeader("X-Locale", "en").PostJSON("/admin/dashboard", request).AssertOK().
			AssertJSONPath("errors.username", "The username field must be at least 5 characters.").
			AssertJSONPath("errors.password", []string{
				"The password field must be at least 12 characters.",
				"The password field must contain at least one uppercase and one lowercase letter.",
				"The password field must contain at least one number.",
			}).AssertJSONPath("errors.custom", "Keep this rule message.")
	}
}

func TestLocalizationKeepsLocalRepeaterTemplatesInTheCurrentRequestLocale(t *testing.T) {
	locale := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request.Context(), request.Header.Get("X-Locale"))))
	})
	form := forms.NewForm("form").Schema(filament.NewSchema(
		forms.NewRepeater("members").DefaultItems(0).Schema(filament.NewSchema(
			forms.NewTextInput("name").Copyable(true),
			forms.NewSelect("enabled").Boolean(),
			forms.NewKeyValue("metadata"),
		)),
	))
	client := laraveltest.New(t, laravel.Options{
		Packages: []laravel.Package{filament.NewPanel("admin").Middleware(locale).Pages(filament.NewPage("dashboard").Content(filament.NewSchema(form)))},
		Translations: fstest.MapFS{"ar.json": {Data: []byte(`{
			"filament-forms::components.select.placeholder":"اختر طلبك",
			"filament-forms::components.text_input.actions.copy.message":"نُسخ الطلب"
		}`)}},
		Middleware: func(stack *laravel.Middleware, _ *config.Config) { stack.Web.Append(inertia.Middleware{}) },
		Views:      fstest.MapFS{"app.html": {Data: []byte(localizationRootView)}},
	}, laraveltest.Env(map[string]string{"DATABASE_URL": ""}))
	const local = "page.schema.0.props.localItems."
	const fields = local + "schema.0.schema.0.schema."
	for range 2 {
		for _, test := range []struct{ locale, copied, placeholder, yes, keyLabel string }{
			{"ar", "نُسخ الطلب", "اختر طلبك", "نعم", "المفتاح"},
			{"en", "Copied", "Select an option", "Yes", "Key"},
		} {
			response := client.WithHeader("X-Locale", test.locale).Get("/admin/dashboard").AssertOK().
				AssertProp(fields+"0.props.copyMessage", test.copied).
				AssertProp(fields+"1.props.placeholder", test.placeholder).
				AssertProp(fields+"1.props.options.0.label", test.yes).
				AssertProp(fields+"2.props.keyLabel", test.keyLabel).
				AssertProp(fields+"2.schema.0.schema.0.props.label", test.keyLabel)
			collections := response.Prop[map[string]struct {
				Mode string `json:"mode"`
			}](local + "fields")
			for _, path := range []string{"members", "members.__fi__.metadata"} {
				if got := collections[path].Mode; got != "create" {
					t.Fatalf("%s %s mode: got %q, want create", test.locale, path, got)
				}
			}
		}
	}
}

func TestLocalizationRegistersStandaloneSchemasThroughTheNativeApplicationRegistrar(t *testing.T) {
	locale := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request.Context(), request.Header.Get("X-Locale"))))
	})
	client := laraveltest.New(t, laravel.Options{
		Register: filament.RegisterTranslations,
		Routes: laravel.Routes{Web: func(route *routing.Router, _ *config.Config) {
			filament.NewSchema(forms.NewForm("form").Schema(filament.NewSchema(forms.NewSelect("enabled").Boolean()))).
				Name("settings").Register(route.Middleware(locale))
		}},
		Translations: fstest.MapFS{
			"ar.json": {Data: []byte(`{"filament-forms::components.select.boolean.true":"نعم للتطبيق","filament-tables::table.actions.filter.label":"عوامل التطبيق"}`)},
			"en.json": {Data: []byte(`{"filament-tables::table.actions.filter.label":"Refine"}`)},
		},
	}, laraveltest.Env(map[string]string{"DATABASE_URL": ""}))
	for range 2 {
		client.WithHeader("X-Locale", "ar").GetJSON("/_schemas/settings").AssertOK().
			AssertJSONPath("localization.locale", "ar").AssertJSONPath("localization.direction", "rtl").
			AssertJSON(map[string]any{"localization": map[string]any{"translations": map[string]string{
				"filament-tables::table.actions.filter.label": "عوامل التطبيق",
			}}}).
			AssertJSONPath("schema.0.schema.0.props.options.0.label", "نعم للتطبيق")
		client.WithHeader("X-Locale", "en").GetJSON("/_schemas/settings").AssertOK().
			AssertJSONPath("localization.locale", "en").AssertJSONPath("localization.direction", "ltr").
			AssertJSON(map[string]any{"localization": map[string]any{"translations": map[string]string{
				"filament-tables::table.actions.filter.label": "Refine",
			}}}).
			AssertJSONPath("schema.0.schema.0.props.options.0.label", "Yes")
	}
}
