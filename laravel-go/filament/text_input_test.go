package filament_test

import (
	"strings"
	"testing"

	gocmp "github.com/google/go-cmp/cmp"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func TestATextInputSendsItsProps(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("siteName"),
		forms.NewTextInput("website").
			Label("Website").
			Placeholder("example.com").
			HelperText("Your public site.").
			Prefix("https://").
			Suffix(".com").
			SuffixIcon(filament.HeroiconGlobeAlt).
			SuffixIconColor(filament.ColorSuccess).
			InlineSuffix(true).
			Required(true).
			Disabled(true).
			MaxLength(100).
			Datalist([]string{"example.com", "example.org"}),
		forms.NewTextInput("contact.email_address").Email().Placeholder("").MaxLength(0),
	}))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.schema.0", map[string]any{"type": "text-input", "key": "form.siteName", "props": map[string]any{
			"name": "siteName", "live": nil, "label": "Site name", "type": "text",
			"placeholder": nil, "helperText": nil, "prefix": nil, "suffix": nil,
			"prefixIcon": nil, "suffixIcon": nil, "prefixIconColor": "gray", "suffixIconColor": "gray", "inlinePrefix": false, "inlineSuffix": false,
			"required": false, "disabled": false, "maxLength": nil, "datalist": []any{}, "revealable": false, "minValue": nil, "maxValue": nil, "step": nil,
			"minLength": nil, "mask": nil, "inputMode": nil, "autocomplete": nil, "autocapitalize": nil, "readOnly": false,
			"copyable": false, "copyMessage": "Copied",
		}}).
		AssertProp("page.schema.0.schema.1.props", map[string]any{
			"name": "website", "live": nil, "label": "Website", "type": "text",
			"placeholder": "example.com", "helperText": "Your public site.", "prefix": "https://", "suffix": ".com",
			"prefixIcon": nil, "suffixIcon": "heroicon-globe-alt", "prefixIconColor": "gray", "suffixIconColor": "success", "inlinePrefix": false, "inlineSuffix": true,
			"required": true, "disabled": true, "maxLength": 100, "datalist": []any{"example.com", "example.org"}, "revealable": false, "minValue": nil, "maxValue": nil, "step": nil,
			"minLength": nil, "mask": nil, "inputMode": nil, "autocomplete": nil, "autocapitalize": nil, "readOnly": false,
			"copyable": false, "copyMessage": "Copied",
		}).
		AssertProp("page.schema.0.schema.2.props.label", "Email address").
		AssertProp("page.schema.0.schema.2.props.type", "email").
		AssertProp("page.schema.0.schema.2.props.placeholder", nil).
		AssertProp("page.schema.0.schema.2.props.maxLength", nil)
}

func TestNumericBoundsCanBeSetAndRemovedByCallbacks(t *testing.T) {
	var submitted map[string]any

	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("plan"),
		forms.NewTextInput("quantity").Integer().
			MinValue(func(ctx *filament.Context) (*float64, error) {
				if ctx.String("plan") == "trial" {
					return new(1.0), nil
				}

				return nil, nil
			}).
			MaxValue(func(ctx *filament.Context) (*float64, error) {
				if ctx.String("plan") == "trial" {
					return new(10.0), nil
				}

				return nil, nil
			}),
	}))

	for _, quantity := range []int{0, 11} {
		assertErrors(t, submit(client, map[string]any{"plan": "trial", "quantity": quantity}), "quantity")
		assertSubmitted(t, submit(client, map[string]any{"plan": "paid", "quantity": quantity}))
	}

	assertSubmitted(t, submit(client, map[string]any{"plan": "trial", "quantity": 5}))
}

// submitText posts value as the field "Site name" of a form whose input is
// configured by configure, and returns the field's error message, or "". The
// app doesn't trim or convert the value first.
func submitText(t *testing.T, configure func(input *forms.TextInput) *forms.TextInput, value any) string {
	t.Helper()

	client := newRawInputPage(t, forms.NewForm("form").Schema([]filament.Component{configure(forms.NewTextInput("site_name"))}))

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
	required := func(input *forms.TextInput) *forms.TextInput { return input.Required(true) }
	optional := func(input *forms.TextInput) *forms.TextInput { return input }
	maxLength := func(input *forms.TextInput) *forms.TextInput { return input.MaxLength(3) }
	length := func(input *forms.TextInput) *forms.TextInput { return input.Length(3) }
	numericLength := func(input *forms.TextInput) *forms.TextInput { return input.Numeric().Length(3) }
	email := func(input *forms.TextInput) *forms.TextInput { return input.Email() }
	tel := func(input *forms.TextInput) *forms.TextInput { return input.Tel() }
	url := func(input *forms.TextInput) *forms.TextInput { return input.URL() }
	password := func(input *forms.TextInput) *forms.TextInput { return input.Password() }
	label := func(input *forms.TextInput) *forms.TextInput {
		return input.Label("URL slug").Required(true)
	}

	for _, test := range []struct {
		name      string
		configure func(input *forms.TextInput) *forms.TextInput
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
		{"exact length", length, "été", ""},
		{"not the exact length", length, "ab", "The site name field must be 3 characters."},
		{"length that isn't positive", func(input *forms.TextInput) *forms.TextInput { return input.Length(0) }, "abcd", ""},
		{"exact digits", numericLength, 123, ""},
		{"not the exact digits", numericLength, 12, "The site name field must be 3 digits."},
		{"decimal with the exact digits", numericLength, 1.5, "The site name field must be 3 digits."},
		{"over max digits", func(input *forms.TextInput) *forms.TextInput { return input.Integer().MaxLength(2) }, 123, "The site name field must not have more than 2 digits."},
		{"under min digits", func(input *forms.TextInput) *forms.TextInput { return input.Integer().MinLength(2) }, 1, "The site name field must have at least 2 digits."},
		{"any decimal without a step", func(input *forms.TextInput) *forms.TextInput { return input.Numeric() }, 19.995, ""},
		{"trimmed under min length", func(input *forms.TextInput) *forms.TextInput { return input.MinLength(2).Trim(true) }, "  a  ", "The site name field must be at least 2 characters."},
		{"untrimmed min length", func(input *forms.TextInput) *forms.TextInput { return input.MinLength(2) }, "  a  ", ""},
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

func TestFieldCleanupRunsOnceOnDefaultsAndHookWritesBeforeValidation(t *testing.T) {
	var submitted map[string]any
	stripCalls, trimCalls := 0, 0
	literals := []string{"-", "USD"}
	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("mode").Live(true).AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("name", "# Ada #")

			return nil
		}),
		forms.NewTextInput("name").StripCharacters(func(ctx *filament.Context) (string, error) {
			stripCalls++
			if ctx.String("mode") == "on" {
				return "#", nil
			}

			return "-", nil
		}).Trim(true).Length(3).SubmitUsing(func(ctx *filament.Context, value any) (any, error) {
			return value.(string) + ":" + ctx.String("name"), nil
		}),
		forms.NewTextInput("copy").Default(" Ada ").Trim(func(ctx *filament.Context) (bool, error) {
			trimCalls++

			return ctx.String("name") == "# Ada #", nil
		}).Same("name"),
		forms.NewTextInput("code").Default("U-SD AB-CD ").StripCharacters(literals).Trim(true).Length(4),
	}))
	literals[0] = "A"

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.code", "U-SD AB-CD ").
		AssertProp("page.schema.0.schema.1.props.hasStateCleanup", true).
		AssertProp("page.schema.0.schema.2.props.hasStateCleanup", true)
	response := client.PostJSON(methodsURL, map[string]any{
		"component": "form", "method": "submit", "state": map[string]any{"mode": "on"},
		"updated": []string{"mode"}, "old": map[string]any{"mode": "off"},
	})
	assertSubmitted(t, response)
	response.AssertJSONPath("state.name", "# Ada #")
	assertJSONEqual(t, submitted, map[string]any{"mode": "on", "name": "Ada:# Ada #", "copy": "Ada", "code": "ABCD"})
	if stripCalls != 1 || trimCalls != 1 {
		t.Fatalf("got %d strip and %d trim calls, want one each", stripCalls, trimCalls)
	}
}

func TestTextInputSettingsCanBeReplacedAndRemovedWithoutRunningCallbacks(t *testing.T) {
	var submitted map[string]any
	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("literal").
			StripCharacters(func(*filament.Context) ([]string, error) { panic("replaced strip") }).WithoutStripCharacters().
			Trim(func(*filament.Context) (bool, error) { panic("replaced trim") }).Trim(false).
			Length(func(*filament.Context) (int, error) { panic("replaced length") }).Length(0),
		forms.NewTextInput("phone").Tel().TelRegex(func(*filament.Context) (string, error) { panic("replaced regex") }).TelRegex("").
			StripCharacters("1").StripCharacters("#"),
	}))

	client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.schema.0.props.hasStateCleanup").
		AssertProp("page.schema.0.schema.0.props.maxLength", nil).AssertProp("page.schema.0.schema.0.props.minLength", nil).
		AssertProp("page.schema.0.schema.1.props.hasStateCleanup", true)
	assertSubmitted(t, submit(client, map[string]any{"literal": " # ", "phone": "#123"}))
	assertJSONEqual(t, submitted, map[string]any{"literal": " # ", "phone": "123"})
	assertErrors(t, submit(client, map[string]any{"phone": "letters"}), "phone")
}

func TestTheLastMaskReplacesEarlierPatternsAndDynamicMasks(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("pattern").Mask(func(*filament.Context) (string, error) { panic("replaced mask") }).Mask("99"),
		forms.NewTextInput("dynamic").Mask("99").Mask(forms.NewMask("cardNumber").Arguments(map[string]any{})),
		forms.NewTextInput("empty").Mask(forms.NewMask("cardNumber")).Mask(""),
		forms.NewTextInput("money").Mask(forms.NewMoneyMask().MoneyThousandsSeparator(" ").MoneyDecimalSeparator(",")),
	}))

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.mask", "99").
		AssertProp("page.schema.0.schema.1.props.mask", map[string]any{"name": "cardNumber"}).
		AssertProp("page.schema.0.schema.2.props.mask", nil).
		AssertProp("page.schema.0.schema.3.props.mask", map[string]any{"name": "money", "arguments": map[string]any{
			"decimalSeparator": ",", "thousandsSeparator": " ",
		}})
}

func TestFormattedNumbersKeepTheirDigitsOrFailValidation(t *testing.T) {
	var submitted map[string]any
	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("amount").Numeric().Default("00019.90").StripCharacters([]string{"$", ","}).Step(0.01),
		forms.NewTextInput("quantity").Integer().StripCharacters(",").Trim(true),
	}))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.amount", "00019.90")
	assertSubmitted(t, submit(client, map[string]any{"quantity": " 9,007,199,254,740,991 "}))
	assertJSONEqual(t, submitted, map[string]any{"amount": "19.9", "quantity": 9007199254740991})
	assertSubmitted(t, submit(client, map[string]any{"amount": "$-1,234.50", "quantity": " , "}))
	assertJSONEqual(t, submitted, map[string]any{"amount": "-1234.5", "quantity": nil})

	for _, amount := range []string{"$1,000.001", "$1e2", "$1,000.00000000000001", "$0." + strings.Repeat("0", 330) + "1", "$1,234,567,890,123,456"} {
		assertErrors(t, submit(client, map[string]any{"amount": amount}), "amount")
	}
	for _, quantity := range []string{"9,007,199,254,740,992", "1,000.00000000000001", "1,000.2"} {
		assertErrors(t, submit(client, map[string]any{"quantity": quantity}), "quantity")
	}
}

func TestAnInvalidTelRegexCallbackFailsTheRequestEvenForAnEmptyPhone(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("phone").Tel().TelRegex(func(*filament.Context) (string, error) { return "(", nil }),
	}))
	client.Get(editPage).AssertOK()
	submit(client, map[string]any{}).AssertInternalServerError()
	submit(client, map[string]any{"phone": "123"}).AssertInternalServerError()
}

func TestATextInputSubmitsAnEmptyValueAsNull(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, forms.NewForm("form").
		SubmitUsing(func(_ *filament.Context, values map[string]any) error {
			state := values

			submitted = state

			return nil
		}).
		Schema([]filament.Component{forms.NewTextInput("name"), forms.NewTextInput("email")}))

	assertSubmitted(t, submit(client, map[string]any{"name": "Dan", "email": ""}))

	if diff := gocmp.Diff(map[string]any{"name": "Dan", "email": nil}, submitted); diff != "" {
		t.Fatalf("submitted (-want +got):\n%s", diff)
	}
}

func TestATextInputFilledWithANumberOrABoolHoldsItAsTextAndSubmitsItUnchanged(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"flag": true, "off": false, "count": 3}, nil
		}).
		Schema([]filament.Component{forms.NewTextInput("flag"), forms.NewTextInput("off"), forms.NewTextInput("count")}))

	state := map[string]any{"flag": "true", "off": "false", "count": "3"}

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", state)

	assertSubmitted(t, submit(client, state))
	assertJSONEqual(t, submitted, state)
}

func TestADisabledTextInputIsntSubmitted(t *testing.T) {
	var submitted map[string]any

	client := newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"slug": "acme"}, nil }).
		SubmitUsing(func(_ *filament.Context, values map[string]any) error {
			state := values

			submitted = state

			return nil
		}).
		Schema([]filament.Component{
			forms.NewTextInput("name"),
			forms.NewTextInput("slug").Disabled(true).Required(true).MaxLength(2),
		}))

	// The disabled field's rules don't run, so its forged value isn't
	// reported either.
	assertSubmitted(t, submit(client, map[string]any{"name": "Dan", "slug": strings.Repeat("x", 10)}))

	if diff := gocmp.Diff(map[string]any{"name": "Dan"}, submitted); diff != "" {
		t.Fatalf("submitted (-want +got):\n%s", diff)
	}
}

func TestATextInputsTypeAndDefaultCanComeFromCallbacks(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("method"),
		forms.NewTextInput("contact").
			Default(func(ctx *filament.Context) (string, error) {
				return "+1 " + ctx.String("method"), nil
			}).
			Type(func(ctx *filament.Context) (forms.InputType, error) {
				switch ctx.String("method") {
				case "email":
					return forms.InputTypeEmail, nil
				case "phone":
					return forms.InputTypeTel, nil
				default:
					return forms.InputTypeText, nil
				}
			}),
		forms.NewTextInput("secret").Password().Revealable(true),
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
