package filamentlaravel_test

import (
	"strings"
	"testing"

	gocmp "github.com/google/go-cmp/cmp"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
)

func TestATextInputSendsItsProps(t *testing.T) {
	client := newPage(t, filamentlaravel.NewForm("form").Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("siteName"),
		filamentlaravel.NewTextInput("website").
			Label("Website").
			Placeholder("example.com").
			HelperText("Your public site.").
			Prefix("https://").
			Suffix(".com").
			Required(true).
			Disabled(true).
			MaxLength(100).
			Datalist([]string{"example.com", "example.org"}),
		filamentlaravel.NewTextInput("contact.email_address").Email().Placeholder("").MaxLength(0),
	}))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.schema.0", map[string]any{"type": "text-input", "key": "form.siteName", "props": map[string]any{
			"name": "siteName", "live": nil, "label": "Site name", "type": "text",
			"placeholder": nil, "helperText": nil, "prefix": nil, "suffix": nil,
			"required": false, "disabled": false, "maxLength": nil, "datalist": []any{}, "revealable": false,
		}}).
		AssertProp("page.schema.0.schema.1.props", map[string]any{
			"name": "website", "live": nil, "label": "Website", "type": "text",
			"placeholder": "example.com", "helperText": "Your public site.", "prefix": "https://", "suffix": ".com",
			"required": true, "disabled": true, "maxLength": 100, "datalist": []any{"example.com", "example.org"}, "revealable": false,
		}).
		AssertProp("page.schema.0.schema.2.props.label", "Email address").
		AssertProp("page.schema.0.schema.2.props.type", "email").
		AssertProp("page.schema.0.schema.2.props.placeholder", nil).
		AssertProp("page.schema.0.schema.2.props.maxLength", nil)
}

// submitText posts value as the field "Site name" of a form whose input is
// configured by configure, and returns the field's error message, or "". The
// app doesn't trim or convert the value first.
func submitText(t *testing.T, configure func(input *filamentlaravel.TextInput) *filamentlaravel.TextInput, value any) string {
	t.Helper()

	client := newRawInputPage(t, filamentlaravel.NewForm("form").Schema([]filamentlaravel.Component{configure(filamentlaravel.NewTextInput("site_name"))}))

	body := map[string]any{}
	if value != missing {
		body["site_name"] = value
	}

	errors, _ := submit(client, body).AssertOK().JSON[map[string]any]()["errors"].(map[string]any)
	message, _ := errors["site_name"].(string)

	return message
}

// missing stands for a value the request leaves out.
const missing = "<missing>"

func TestATextInputValidatesItsValue(t *testing.T) {
	required := func(input *filamentlaravel.TextInput) *filamentlaravel.TextInput { return input.Required(true) }
	optional := func(input *filamentlaravel.TextInput) *filamentlaravel.TextInput { return input }
	maxLength := func(input *filamentlaravel.TextInput) *filamentlaravel.TextInput { return input.MaxLength(3) }
	email := func(input *filamentlaravel.TextInput) *filamentlaravel.TextInput { return input.Email() }
	tel := func(input *filamentlaravel.TextInput) *filamentlaravel.TextInput { return input.Tel() }
	url := func(input *filamentlaravel.TextInput) *filamentlaravel.TextInput { return input.URL() }
	password := func(input *filamentlaravel.TextInput) *filamentlaravel.TextInput { return input.Password() }
	label := func(input *filamentlaravel.TextInput) *filamentlaravel.TextInput {
		return input.Label("URL slug").Required(true)
	}

	for _, test := range []struct {
		name      string
		configure func(input *filamentlaravel.TextInput) *filamentlaravel.TextInput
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
		{"phone number", tel, "+44 20 7946-0958", ""},
		{"phone number with an area code", tel, "(020) 7946.0958", ""},
		{"not a phone number", tel, "call me", "The site name field must be a valid phone number."},
		{"phone number with brackets later", tel, "+44 (20) 7946", "The site name field must be a valid phone number."},
		{"empty phone number", tel, "", ""},
		{"phone number with a non-breaking space", tel, "+44\u00a020 7946", "The site name field must be a valid phone number."},
		{"url", url, "https://example.com/a?b=c", ""},
		{"url without a scheme", url, "example.com", "The site name field must be a valid URL."},
		{"url with another scheme", url, "ftp://example.com", "The site name field must be a valid URL."},
		{"password", password, "anything at all", ""},
		{"label lowercases its first letter only", label, "", "The URL slug field is required."},
	} {
		t.Run(test.name, func(t *testing.T) {
			if got := submitText(t, test.configure, test.value); got != test.want {
				t.Errorf("got %q, want %q", got, test.want)
			}
		})
	}
}

func TestATextInputSubmitsAnEmptyValueAsNull(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, filamentlaravel.NewForm("form").
		SubmitUsing(func(_ *filamentlaravel.Context, values map[string]any) error {
			state := values

			submitted = state

			return nil
		}).
		Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name"), filamentlaravel.NewTextInput("email")}))

	assertSubmitted(t, submit(client, map[string]any{"name": "Dan", "email": ""}))

	if diff := gocmp.Diff(map[string]any{"name": "Dan", "email": nil}, submitted); diff != "" {
		t.Fatalf("submitted (-want +got):\n%s", diff)
	}
}

func TestATextInputFilledWithANumberOrABoolHoldsItAsTextAndSubmitsItUnchanged(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"flag": true, "off": false, "count": 3}, nil
		}).
		Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("flag"), filamentlaravel.NewTextInput("off"), filamentlaravel.NewTextInput("count")}))

	state := map[string]any{"flag": "true", "off": "false", "count": "3"}

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", state)

	assertSubmitted(t, submit(client, state))
	assertJSONEqual(t, submitted, state)
}

func TestADisabledTextInputIsntSubmitted(t *testing.T) {
	var submitted map[string]any

	client := newPage(t, filamentlaravel.NewForm("form").
		FillUsing(func(*filamentlaravel.Context) (any, error) { return map[string]any{"slug": "acme"}, nil }).
		SubmitUsing(func(_ *filamentlaravel.Context, values map[string]any) error {
			state := values

			submitted = state

			return nil
		}).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("name"),
			filamentlaravel.NewTextInput("slug").Disabled(true).Required(true).MaxLength(2),
		}))

	// The disabled field's rules don't run, so its forged value isn't
	// reported either.
	assertSubmitted(t, submit(client, map[string]any{"name": "Dan", "slug": strings.Repeat("x", 10)}))

	if diff := gocmp.Diff(map[string]any{"name": "Dan"}, submitted); diff != "" {
		t.Fatalf("submitted (-want +got):\n%s", diff)
	}
}

func TestATextInputsTypeAndDefaultCanComeFromCallbacks(t *testing.T) {
	client := newPage(t, filamentlaravel.NewForm("form").Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("method"),
		filamentlaravel.NewTextInput("contact").
			Default(func(ctx *filamentlaravel.Context) (string, error) {
				return "+1 " + ctx.String("method"), nil
			}).
			InputType(func(ctx *filamentlaravel.Context) (filamentlaravel.InputType, error) {
				switch ctx.String("method") {
				case "email":
					return filamentlaravel.InputTypeEmail, nil
				case "phone":
					return filamentlaravel.InputTypeTel, nil
				default:
					return filamentlaravel.InputTypeText, nil
				}
			}),
		filamentlaravel.NewTextInput("secret").Password().Revealable(true),
	}))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.props.state.contact", "+1 ").
		AssertProp("page.schema.0.schema.1.props.type", "text").
		AssertProp("page.schema.0.schema.2.props.type", "password").
		AssertProp("page.schema.0.schema.2.props.revealable", true)

	errors := assertErrors(t, submit(client, map[string]any{"method": "email", "contact": "0123", "secret": ""}), "contact")
	assertJSONEqual(t, errors["contact"], "The contact field must be a valid email address.")

	assertSubmitted(t, submit(client, map[string]any{"method": "phone", "contact": "0123", "secret": ""}))
}
