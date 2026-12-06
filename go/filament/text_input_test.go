package filament_test

import (
	"strings"
	"testing"

	"github.com/filamentphp/filament-go"
)

func TestATextInputSendsItsProps(t *testing.T) {
	client := newPage(t, filament.NewForm("form").WithSchema(
		filament.NewTextInput("siteName"),
		filament.NewTextInput("website").
			WithLabel("Website").
			WithPlaceholder("example.com").
			WithHelperText("Your public site.").
			WithPrefix("https://").
			WithSuffix(".com").
			Required().
			Disabled().
			WithMaxLength(100),
		filament.NewTextInput("contact.email_address").Email().WithPlaceholder("").WithMaxLength(0),
	))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.schema.0", map[string]any{"type": "text-input", "key": "siteName", "props": map[string]any{
			"name": "siteName", "afterStateUpdated": false, "live": nil, "label": "Site name", "type": "text",
			"placeholder": nil, "helperText": nil, "prefix": nil, "suffix": nil,
			"required": false, "disabled": false, "maxLength": nil,
		}}).
		AssertProp("page.schema.0.schema.1.props", map[string]any{
			"name": "website", "afterStateUpdated": false, "live": nil, "label": "Website", "type": "text",
			"placeholder": "example.com", "helperText": "Your public site.", "prefix": "https://", "suffix": ".com",
			"required": true, "disabled": true, "maxLength": 100,
		}).
		AssertProp("page.schema.0.schema.2.props.label", "Email address").
		AssertProp("page.schema.0.schema.2.props.type", "email").
		AssertProp("page.schema.0.schema.2.props.placeholder", nil).
		AssertProp("page.schema.0.schema.2.props.maxLength", nil)
}

// submitText posts value as the field "Site name" of a form whose input is
// configured by configure, and returns the field's error message, or "". The
// app doesn't trim or convert the value first.
func submitText(t *testing.T, configure func(input *filament.TextInput) *filament.TextInput, value any) string {
	t.Helper()

	client := newRawInputPage(t, filament.NewForm("form").WithSchema(configure(filament.NewTextInput("site_name"))))

	body := map[string]any{}
	if value != missing {
		body["site_name"] = value
	}

	response := client.From(editPage).PostJSON(formAction, body)
	if response.Status < 400 {
		return ""
	}

	return response.AssertUnprocessable().JSON[map[string]any]()["errors"].(map[string]any)["site_name"].([]any)[0].(string)
}

// missing stands for a value the request leaves out.
const missing = "<missing>"

func TestATextInputValidatesItsValue(t *testing.T) {
	required := func(input *filament.TextInput) *filament.TextInput { return input.Required() }
	optional := func(input *filament.TextInput) *filament.TextInput { return input }
	maxLength := func(input *filament.TextInput) *filament.TextInput { return input.WithMaxLength(3) }
	email := func(input *filament.TextInput) *filament.TextInput { return input.Email() }
	label := func(input *filament.TextInput) *filament.TextInput { return input.WithLabel("URL slug").Required() }

	for _, test := range []struct {
		name      string
		configure func(input *filament.TextInput) *filament.TextInput
		value     any
		want      string
	}{
		{"required text", required, "Acme", ""},
		{"required empty", required, "", "The site name field is required."},
		{"required whitespace", required, "   ", "The site name field is required."},
		{"required null", required, nil, "The site name field is required."},
		{"required missing", required, missing, "The site name field is required."},
		{"optional empty", optional, "", ""},
		{"optional whitespace", optional, "   ", ""},
		{"optional null", optional, nil, ""},
		{"number", optional, 12, "The site name field must be a string."},
		{"list", optional, []string{"a"}, "The site name field must be a string."},
		{"object", optional, map[string]any{"a": "b"}, "The site name field must be a string."},
		{"max length in characters", maxLength, "été", ""},
		{"over max length", maxLength, "abcd", "The site name field must not be greater than 3 characters."},
		{"email", email, "taylor@example.com", ""},
		{"email with unicode", email, "josé@example.com", ""},
		{"not an email", email, "taylor", "The site name field must be a valid email address."},
		{"email without a domain", email, "taylor@", "The site name field must be a valid email address."},
		{"email with a space", email, "tay lor@example.com", "The site name field must be a valid email address."},
		{"email with a control character", email, "taylor\x00@example.com", "The site name field must be a valid email address."},
		{"email with a line break", email, "taylor@example.com\nBcc: x@example.com", "The site name field must be a valid email address."},
		{"email with a comment", email, "a(b)@example.com", "The site name field must be a valid email address."},
		{"email with an empty domain label", email, "a@.com", "The site name field must be a valid email address."},
		{"email with a trailing dot", email, "a@example.com.", "The site name field must be a valid email address."},
		{"email with consecutive dots", email, "a..b@example.com", "The site name field must be a valid email address."},
		{"email without a top-level domain", email, "a@b", ""},
		{"empty email", email, "", ""},
		{"label lowercases its first letter only", label, "", "The uRL slug field is required."},
	} {
		t.Run(test.name, func(t *testing.T) {
			if got := submitText(t, test.configure, test.value); got != test.want {
				t.Errorf("got %q, want %q", got, test.want)
			}
		})
	}
}

func TestATextInputSubmitsAnEmptyValueAsNull(t *testing.T) {
	var submitted filament.FormState

	client := newRawInputPage(t, filament.NewForm("form").
		WithSubmit(func(ctx *filament.Context) error {
			state := ctx.State

			submitted = state

			return nil
		}).
		WithSchema(filament.NewTextInput("name"), filament.NewTextInput("email")))

	client.From(editPage).PostJSON(formAction, map[string]any{"name": "Dan", "email": ""}).AssertRedirectBack()

	if want := (filament.FormState{"name": "Dan", "email": nil}); !equalState(submitted, want) {
		t.Fatalf("submitted %#v, want %#v", submitted, want)
	}
}

func TestADisabledTextInputIsntSubmitted(t *testing.T) {
	var submitted filament.FormState

	client := newPage(t, filament.NewForm("form").
		WithFill(func(*filament.Context) (any, error) { return map[string]any{"slug": "acme"}, nil }).
		WithSubmit(func(ctx *filament.Context) error {
			state := ctx.State

			submitted = state

			return nil
		}).
		WithSchema(
			filament.NewTextInput("name"),
			filament.NewTextInput("slug").Disabled().Required().WithMaxLength(2),
		))

	// The disabled field's rules don't run, so its forged value isn't
	// reported either.
	client.From(editPage).PostJSON(formAction, map[string]any{"name": "Dan", "slug": strings.Repeat("x", 10)}).AssertRedirectBack()

	if want := (filament.FormState{"name": "Dan"}); !equalState(submitted, want) {
		t.Fatalf("submitted %#v, want %#v", submitted, want)
	}
}
