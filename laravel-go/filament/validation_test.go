package filament_test

import (
	"context"
	"errors"
	"testing"
	"time"

	"go.laravel.com/date"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestRulesRunAfterBuiltInChecksWithTheFieldsAttribute(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("username").
			Required(true).
			MaxLength(20).
			Rules([]validation.Rule{rule.Message(rule.AlphaDash, "Use letters, numbers, dashes or underscores."), rule.Min(3)}).
			ValidationAttribute("login name"),
	}))

	errors := assertErrors(t, submit(client, map[string]any{"username": "a b!"}), "username")
	assertJSONEqual(t, errors["username"], "Use letters, numbers, dashes or underscores.")

	// The built-in check runs first, and names the field by its attribute.
	errors = assertErrors(t, submit(client, map[string]any{"username": "a b c d e f g h i j k l"}), "username")
	assertJSONEqual(t, errors["username"], "The login name field must not be greater than 20 characters.")

	// So do the host's own messages.
	errors = assertErrors(t, submit(client, map[string]any{"username": "ab"}), "username")
	assertJSONEqual(t, errors["username"], "The login name field must be at least 3 characters.")

	errors = assertErrors(t, submit(client, map[string]any{"username": ""}), "username")
	assertJSONEqual(t, errors["username"], "The login name field is required.")

	assertSubmitted(t, submit(client, map[string]any{"username": "ada-lovelace"}))
	assertJSONEqual(t, submitted, map[string]any{"username": "ada-lovelace"})

	// The visible label doesn't change.
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.label", "Username")
}

func TestValidationMessagesReplaceBuiltInMessages(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("nickname").
			Required(true).
			ValidationAttribute("handle").
			ValidationMessages(map[string]string{"required": "We need your :attribute."}),
		forms.NewTextInput("contact").
			Email().
			MaxLength(func(*filament.Context) (int, error) { return 12, nil }).
			ValidationMessages(func(*filament.Context) (map[string]string, error) {
				return map[string]string{"email": "Check the :attribute.", "max": "Keep :attribute under :max."}, nil
			}),
		forms.NewSelect("plan").
			Options([]forms.SelectOption{forms.NewSelectOption("free", "Free")}).
			ValidationMessages(map[string]string{"in": "Pick a real :attribute."}),
		forms.NewTextInput("price").
			Numeric().
			MinValue(5).
			Step(0.5).
			ValidationMessages(map[string]string{"multiple_of": "Charge :min plus steps of :value."}),
	}))

	errors := assertErrors(t, submit(client, map[string]any{
		"nickname": " ", "contact": "nope", "plan": "gold", "price": 5.2,
	}), "nickname", "contact", "plan", "price")
	assertJSONEqual(t, errors, map[string]any{
		"nickname": "We need your handle.",
		"contact":  "Check the contact.",
		"plan":     "Pick a real plan.",
		"price":    "Charge 5 plus steps of 0.5.",
	})

	errors = assertErrors(t, submit(client, map[string]any{
		"nickname": "ada", "contact": "ada@example.org", "plan": nil,
	}), "contact")
	assertJSONEqual(t, errors["contact"], "Keep contact under 12.")
}

func TestAnEmptyValidationMessageKeepsTheConstraint(t *testing.T) {
	for _, test := range []struct {
		label   string
		message string
		want    string
	}{
		{label: "Role", message: "", want: "The selected role is invalid."},
		{label: "Role", message: "  ", want: "The selected role is invalid."},
		{label: "", message: ":attribute", want: "The selected  is invalid."},
		{label: "", message: " :attribute ", want: "The selected  is invalid."},
	} {
		var submitted map[string]any

		client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
			forms.NewSelect("role").
				Label(test.label).
				Options([]forms.SelectOption{forms.NewSelectOption("member", "Member")}).
				ValidationMessages(map[string]string{"in": test.message}),
		}))

		errors := assertErrors(t, submit(client, map[string]any{"role": "admin"}), "role")
		assertJSONEqual(t, errors["role"], test.want)

		if submitted != nil {
			t.Fatalf("the handler received %v, want no submission", submitted)
		}

		assertSubmitted(t, submit(client, map[string]any{"role": "member"}))
		assertJSONEqual(t, submitted, map[string]any{"role": "member"})
	}
}

func TestExpressionValidationSettingsFollowTheState(t *testing.T) {
	var submitted map[string]any

	isCompany := filament.State("type").Is("company")

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("type"),
		forms.NewTextInput("name").
			Required(true).
			MaxLength(5).
			ValidationAttribute(filament.When(isCompany, "company name", "full name")).
			ValidationMessages(filament.When(isCompany,
				map[string]string{"max": "Shorten the :attribute."},
				map[string]string{},
			)),
	}))

	errors := assertErrors(t, submit(client, map[string]any{"type": "company", "name": ""}), "name")
	assertJSONEqual(t, errors["name"], "The company name field is required.")

	errors = assertErrors(t, submit(client, map[string]any{"type": "person", "name": ""}), "name")
	assertJSONEqual(t, errors["name"], "The full name field is required.")

	errors = assertErrors(t, submit(client, map[string]any{"type": "company", "name": "Acme Inc"}), "name")
	assertJSONEqual(t, errors["name"], "Shorten the company name.")

	errors = assertErrors(t, submit(client, map[string]any{"type": "person", "name": "Ada Lovelace"}), "name")
	assertJSONEqual(t, errors["name"], "The full name field must not be greater than 5 characters.")
}

func TestARulesCallbackWorksOutConditionalRules(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("plan"),
		forms.NewTextInput("seats").Rules(func(ctx *filament.Context) ([]validation.Rule, error) {
			return []validation.Rule{rule.When(ctx.Get("plan") == "team", rule.Required)}, nil
		}),
	}))

	errors := assertErrors(t, submit(client, map[string]any{"plan": "team", "seats": ""}), "seats")
	assertJSONEqual(t, errors["seats"], "The seats field is required.")

	assertSubmitted(t, submit(client, map[string]any{"plan": "solo", "seats": ""}))
	assertSubmitted(t, submit(client, map[string]any{"plan": "team", "seats": "5"}))
}

func TestRulesInARepeaterItemReadTheItemsSiblings(t *testing.T) {
	var submitted map[string]any

	matching := rule.Func(func(_ context.Context, field validation.Field) error {
		if field.Value != field.Other("email").Value {
			return field.Fail("The emails must match.")
		}

		return nil
	})

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("email"),
		forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{
			forms.NewTextInput("email"),
			forms.NewTextInput("confirm_email").Rules([]validation.Rule{matching}),
		}),
	}))

	// The root's email differs from the item's, so reading the root would
	// fail the first item and pass the second.
	errors := assertErrors(t, submit(client, map[string]any{
		"email":                   "root@example.org",
		"members":                 []string{"a", "b"},
		"members.a.email":         "ada@example.org",
		"members.a.confirm_email": "ada@example.org",
		"members.b.email":         "grace@example.org",
		"members.b.confirm_email": "root@example.org",
	}), "members.b.confirm_email")
	assertJSONEqual(t, errors["members.b.confirm_email"], "The emails must match.")

	assertSubmitted(t, submit(client, map[string]any{
		"email":                   "",
		"members":                 []string{"a"},
		"members.a.email":         "ada@example.org",
		"members.a.confirm_email": "ada@example.org",
	}))
}

func TestRulesReadARepeaterItemByItsKey(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewRepeater("members").DefaultItems(0).Schema([]filament.Component{
			forms.NewTextInput("email"),
		}),
		forms.NewTextInput("lead").Rules([]validation.Rule{
			rule.Func(func(_ context.Context, field validation.Field) error {
				if field.Value != field.Other("members.k1.email").Value {
					return field.Fail("The lead must match the first member.")
				}

				return nil
			}),
		}),
	}))

	// Read from a list of items, `k1` would be missing, failing the matching lead.
	state := map[string]any{
		"members":          []string{"k0", "k1"},
		"members.k0.email": "grace@example.org",
		"members.k1.email": "ada@example.org",
	}

	errors := assertErrors(t, submit(client, holding(state, map[string]any{"lead": "grace@example.org"})), "lead")
	assertJSONEqual(t, errors["lead"], "The lead must match the first member.")

	assertSubmitted(t, submit(client, holding(state, map[string]any{"lead": "ada@example.org"})))
	assertJSONEqual(t, submitted["lead"], "ada@example.org")
}

func TestRulesCheckAFieldWhoseNameHasDots(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("country"),
		forms.NewTextInput("address.city").Required(true).Rules([]validation.Rule{
			rule.Min(3),
			rule.Func(func(_ context.Context, field validation.Field) error {
				// Other reads the container, the form here, as ctx.Get does.
				if field.Other("country").Value == "FR" && field.Value != "Paris" {
					return field.Fail(":attribute must be Paris.")
				}

				return nil
			}),
		}),
	}))

	errors := assertErrors(t, submit(client, map[string]any{"country": "", "address.city": "Yo"}), "address.city")
	assertJSONEqual(t, errors["address.city"], "The city field must be at least 3 characters.")

	errors = assertErrors(t, submit(client, map[string]any{"country": "FR", "address.city": "Lyon"}), "address.city")
	assertJSONEqual(t, errors["address.city"], "city must be Paris.")

	errors = assertErrors(t, submit(client, map[string]any{"country": "", "address.city": ""}), "address.city")
	assertJSONEqual(t, errors["address.city"], "The city field is required.")

	assertSubmitted(t, submit(client, map[string]any{"country": "FR", "address.city": "Paris"}))
	assertJSONEqual(t, submitted, map[string]any{"country": "FR", "address": map[string]any{"city": "Paris"}})
}

func TestACustomRuleNamesTheFieldByItsLabel(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("code").
			Label("Code").
			Email().
			Rules([]validation.Rule{rule.Func(func(_ context.Context, field validation.Field) error {
				if field.Value == "admin@example.org" {
					return field.Fail(":attribute can't be admin.")
				}

				return nil
			})}),
	}))

	errors := assertErrors(t, submit(client, map[string]any{"code": "admin@example.org"}), "code")
	assertJSONEqual(t, errors["code"], "code can't be admin.")

	// The built-in email check still runs, before the rule.
	errors = assertErrors(t, submit(client, map[string]any{"code": "admin"}), "code")
	assertJSONEqual(t, errors["code"], "The code field must be a valid email address.")
}

func TestARuleErrorFailsTheRequest(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("code").Rules([]validation.Rule{rule.Func(func(context.Context, validation.Field) error {
			return errors.New("the database is down")
		})}),
	}))

	submit(client, map[string]any{"code": "x"}).AssertStatus(500)

	if submitted != nil {
		t.Fatalf("the handler received %v, want no submission", submitted)
	}
}

func TestValidatedFalseSkipsAFieldLeftOutOfTheSubmission(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("token").Submitted(false).Validated(false).Required(true).Rules([]validation.Rule{rule.Min(10)}),
		forms.NewTextInput("pin").Submitted(false).Rules([]validation.Rule{rule.Min(4)}),
		forms.NewRepeater("drafts").DefaultItems(0).Submitted(false).Validated(false).Schema([]filament.Component{
			forms.NewTextInput("body").Required(true),
		}),
		// Validated(false) doesn't affect a field that's submitted.
		forms.NewTextInput("name").Validated(false).Rules([]validation.Rule{rule.Min(3)}),
	}))

	state := map[string]any{"token": "", "pin": "1234", "drafts": []string{"a"}, "drafts.a.body": "", "name": "Ada"}

	assertSubmitted(t, submit(client, holding(state, map[string]any{"token": "short"})))
	assertJSONEqual(t, submitted, map[string]any{"name": "Ada"})

	errors := assertErrors(t, submit(client, holding(state, map[string]any{"pin": "12", "name": "Al"})), "pin", "name")
	assertJSONEqual(t, errors, map[string]any{
		"pin":  "The pin field must be at least 4 characters.",
		"name": "The name field must be at least 3 characters.",
	})
}

func TestRulesSeeUnsubmittedAndProtectedValues(t *testing.T) {
	var submitted map[string]any

	sameAs := func(other string) validation.Rule {
		return rule.Func(func(_ context.Context, field validation.Field) error {
			if field.Value != field.Other(other).Value {
				return field.Fail(":attribute must match " + other + ".")
			}

			return nil
		})
	}

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("password").Rules([]validation.Rule{sameAs("password_confirmation")}),
		forms.NewTextInput("password_confirmation").Submitted(false),
		forms.NewTextInput("owner").Default("ada").Disabled(true),
		forms.NewTextInput("claimed_owner").Rules([]validation.Rule{sameAs("owner")}),
	}))

	state := map[string]any{"password": "secret", "password_confirmation": "secret", "owner": "ada", "claimed_owner": "ada"}

	assertSubmitted(t, submit(client, state))

	errors := assertErrors(t, submit(client, holding(state, map[string]any{"password_confirmation": "other"})), "password")
	assertJSONEqual(t, errors["password"], "password must match password_confirmation.")

	// A disabled field's value is the server's, whatever the browser sends.
	errors = assertErrors(t, submit(client, holding(state, map[string]any{"owner": "grace", "claimed_owner": "grace"})), "claimed_owner")
	assertJSONEqual(t, errors["claimed_owner"], "claimed owner must match owner.")
}

func TestACustomFieldTakesRulesAndItsAttribute(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		newRating("score").
			Required(true).
			ValidationAttribute("review score").
			ValidationMessages(map[string]string{"required": "Rate it, please."}).
			Rules([]validation.Rule{rule.Func(func(_ context.Context, field validation.Field) error {
				// The rule sees the submitted int that SubmittedState returns.
				if field.Value == 3 {
					return field.Fail("A :attribute of 3 says nothing.")
				}

				return nil
			})}),
	}))

	errors := assertErrors(t, submit(client, map[string]any{"score": nil}), "score")
	assertJSONEqual(t, errors["score"], "Rate it, please.")

	errors = assertErrors(t, submit(client, map[string]any{"score": 9}), "score")
	assertJSONEqual(t, errors["score"], "The review score field must be between 1 and 5 stars.")

	errors = assertErrors(t, submit(client, map[string]any{"score": 3}), "score")
	assertJSONEqual(t, errors["score"], "A review score of 3 says nothing.")

	assertSubmitted(t, submit(client, map[string]any{"score": 4}))
}

func TestAUniqueRuleIgnoresTheBoundRecord(t *testing.T) {
	var selected int64

	client := newRawInputPage(t, forms.NewForm("form").
		Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
			record, err := model.Find[persistedArticle](ctx, selected)
			return &record, err
		})).
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			forms.NewTextInput("title").Rules(func(ctx *filament.Context) ([]validation.Rule, error) {
				record, err := ctx.Subject[persistedArticle]()
				if err != nil {
					return nil, err
				}

				return []validation.Rule{rule.Unique("persisted_articles", "title").Where("owner", record.Owner).Ignore(record.ID)}, nil
			}),
		}))

	articles := []persistedArticle{{Title: "Mine", Owner: "ada"}, {Title: "Taken", Owner: "ada"}, {Title: "Elsewhere", Owner: "grace"}}
	for index := range articles {
		if err := model.Create(client.Context(), &articles[index]); err != nil {
			t.Fatal(err)
		}
	}

	selected = articles[0].ID

	// Its own title passes, and a forged ID in the state changes nothing.
	assertSubmitted(t, submit(client, map[string]any{"title": "Mine", "id": articles[1].ID}))

	errors := assertErrors(t, submit(client, map[string]any{"title": "Taken", "id": articles[1].ID}), "title")
	assertJSONEqual(t, errors["title"], "The title has already been taken.")

	// Another owner's title is outside the scope.
	assertSubmitted(t, submit(client, map[string]any{"title": "Elsewhere"}))
}

func TestShortcutPathsResolveFromTheFieldsContainer(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("plan"),
		forms.NewTextInput("email"),
		schemas.NewSection("Billing").StatePath("billing").Schema([]filament.Component{
			forms.NewTextInput("phone"),
			forms.NewTextInput("contact").RequiredWith("phone"),
			forms.NewTextInput("company").RequiredIf("../plan", "team"),
			forms.NewTextInput("confirmation").Same("/email"),
		}),
	}))

	// The root's phone would satisfy `phone` if it read from the form.
	errors := assertErrors(t, submit(client, map[string]any{
		"plan": "team", "email": "ada@example.org", "phone": "",
		"billing.phone": "555", "billing.contact": "", "billing.company": "", "billing.confirmation": "grace@example.org",
	}), "billing.contact", "billing.company", "billing.confirmation")
	assertJSONEqual(t, errors, map[string]any{
		"billing.contact":      "The contact field is required when phone is present.",
		"billing.company":      "The company field is required when plan is team.",
		"billing.confirmation": "The confirmation field must match email.",
	})

	assertSubmitted(t, submit(client, map[string]any{
		"plan": "solo", "email": "ada@example.org",
		"billing.phone": "", "billing.contact": "", "billing.company": "", "billing.confirmation": "ada@example.org",
	}))
}

func TestValidationMessagesReplaceShortcutMessagesByRuleName(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("email"),
		forms.NewTextInput("confirmation").
			Same("email").
			StartsWith("ada").
			ValidationMessages(map[string]string{"same": "The :attribute must repeat the :other."}),
	}))

	errors := assertErrors(t, submit(client, map[string]any{"email": "ada@example.org", "confirmation": "ada@example.com"}), "confirmation")
	assertJSONEqual(t, errors["confirmation"], "The confirmation must repeat the email.")

	// A rule without a replacement keeps Laravel's message.
	errors = assertErrors(t, submit(client, map[string]any{"email": "grace@example.org", "confirmation": "grace@example.org"}), "confirmation")
	assertJSONEqual(t, errors["confirmation"], "The confirmation field must start with one of the following: ada.")
}

func TestUniqueIgnoresTheRecordThatItsSettingsChoose(t *testing.T) {
	var selected, taken int64

	cases := []struct {
		name      string
		configure func(*forms.TextInput) *forms.TextInput
		// Whether "Mine", the subject's own title, then "Taken", another
		// record's, pass.
		passes [2]bool
	}{
		{"default", func(field *forms.TextInput) *forms.TextInput { return field.Unique[persistedArticle]() }, [2]bool{true, false}},
		{"ignore record off", func(field *forms.TextInput) *forms.TextInput {
			return field.Unique[persistedArticle]().UniqueIgnoreRecord(false)
		}, [2]bool{false, false}},
		{"default off", func(field *forms.TextInput) *forms.TextInput {
			return field.Unique[persistedArticle]().UniqueValidationIgnoresRecordByDefault(false)
		}, [2]bool{false, false}},
		{"ignore record wins over the default, in either order", func(field *forms.TextInput) *forms.TextInput {
			return field.UniqueIgnoreRecord(true).UniqueValidationIgnoresRecordByDefault(false).Unique[persistedArticle]()
		}, [2]bool{true, false}},
		{"ignorable replaces the subject", func(field *forms.TextInput) *forms.TextInput {
			return field.Unique[persistedArticle]().UniqueIgnorable(func(ctx *filament.Context) (int64, error) { return taken, nil })
		}, [2]bool{false, true}},
		{"modify rule before unique", func(field *forms.TextInput) *forms.TextInput {
			return field.UniqueModifyRuleUsing(func(ctx *filament.Context, rule model.UniqueRule[persistedArticle]) (model.UniqueRule[persistedArticle], error) {
				return rule.Where("owner", "ada"), nil
			}).Unique[persistedArticle]()
		}, [2]bool{true, true}},
		{"column", func(field *forms.TextInput) *forms.TextInput {
			return field.Unique[persistedArticle]().UniqueColumn("owner")
		}, [2]bool{true, true}},
	}

	for _, test := range cases {
		t.Run(test.name, func(t *testing.T) {
			client := newRawInputPage(t, forms.NewForm("form").
				Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
					record, err := model.Find[persistedArticle](ctx, selected)
					return &record, err
				})).
				SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
				Schema([]filament.Component{test.configure(forms.NewTextInput("title"))}))

			articles := []persistedArticle{{Title: "Mine", Owner: "ada"}, {Title: "Taken", Owner: "grace"}}
			for index := range articles {
				if err := model.Create(client.Context(), &articles[index]); err != nil {
					t.Fatal(err)
				}
			}

			selected, taken = articles[0].ID, articles[1].ID

			for index, title := range []string{"Mine", "Taken"} {
				response := submit(client, map[string]any{"title": title})
				if test.passes[index] {
					assertSubmitted(t, response)
				} else {
					errors := assertErrors(t, response, "title")
					assertJSONEqual(t, errors["title"], "The title has already been taken.")
				}
			}
		})
	}
}

func TestExistsSearchesTheColumnItsSettingsChoose(t *testing.T) {
	client := newRawInputPage(t, forms.NewForm("form").
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			forms.NewTextInput("title").Exists[persistedArticle](),
			forms.NewTextInput("author").Exists[persistedArticle]().ExistsColumn("owner").
				ExistsModifyRuleUsing(func(ctx *filament.Context, rule model.ExistsRule[persistedArticle]) (model.ExistsRule[persistedArticle], error) {
					return rule.Where("title", "Mine"), nil
				}),
		}))

	articles := []persistedArticle{{Title: "Mine", Owner: "ada"}, {Title: "Theirs", Owner: "grace"}}
	for index := range articles {
		if err := model.Create(client.Context(), &articles[index]); err != nil {
			t.Fatal(err)
		}
	}

	assertSubmitted(t, submit(client, map[string]any{"title": "Theirs", "author": "ada"}))

	// The title column, not the ID, and only rows the modified rule keeps.
	errors := assertErrors(t, submit(client, map[string]any{"title": "1", "author": "grace"}), "title", "author")
	assertJSONEqual(t, errors["title"], "The selected title is invalid.")
	assertJSONEqual(t, errors["author"], "The selected author is invalid.")
}

func TestUniqueRejectsAModifyRuleUsingOfAnotherModel(t *testing.T) {
	client := newRawInputPage(t, forms.NewForm("form").
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{forms.NewTextInput("title").Unique[persistedArticle]().
			UniqueModifyRuleUsing(func(ctx *filament.Context, rule model.UniqueRule[persistedNote]) (model.UniqueRule[persistedNote], error) {
				return rule, nil
			})}))

	submit(client, map[string]any{"title": "New"}).AssertStatus(500)
}

func TestDistinctChecksTheSameFieldInTheRepeatersOtherItems(t *testing.T) {
	var submitted map[string]any

	roles := []forms.SelectOption{forms.NewSelectOption("admin", "Admin"), forms.NewSelectOption("editor", "Editor"), forms.NewSelectOption("viewer", "Viewer")}

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("email").Distinct(),
		forms.NewRepeater("members").Schema([]filament.Component{
			schemas.NewSection("Contact").StatePath("contact").Schema([]filament.Component{forms.NewTextInput("email").Distinct()}),
			forms.NewTextInput("seat").Distinct(),
			forms.NewSelect("roles").Multiple(true).Options(roles).Distinct().
				ValidationMessages(map[string]string{"distinct": "Each role belongs to one member."}),
		}),
	}))

	errors := assertErrors(t, submit(client, map[string]any{
		"email":                    "a@example.com",
		"members":                  []string{"k1", "k2", "k3"},
		"members.k1.contact.email": "a@example.com", "members.k1.roles": []string{"admin", "editor"}, "members.k1.seat": "1.0",
		"members.k2.contact.email": "b@example.com", "members.k2.roles": []string{"viewer"}, "members.k2.seat": "",
		"members.k3.contact.email": "a@example.com", "members.k3.roles": []string{"editor"}, "members.k3.seat": "1",
	}), "members.k1.contact.email", "members.k1.roles", "members.k1.seat", "members.k3.contact.email", "members.k3.roles", "members.k3.seat")
	// Seats compare as numbers, and the blank one is no one's duplicate.
	assertJSONEqual(t, errors, map[string]any{
		"members.k1.contact.email": "The email field has a duplicate value.",
		"members.k1.roles":         "Each role belongs to one member.",
		"members.k1.seat":          "The seat field has a duplicate value.",
		"members.k3.contact.email": "The email field has a duplicate value.",
		"members.k3.roles":         "Each role belongs to one member.",
		"members.k3.seat":          "The seat field has a duplicate value.",
	})

	assertSubmitted(t, submit(client, map[string]any{
		"email":                    "a@example.com",
		"members":                  []string{"k1", "k2"},
		"members.k1.contact.email": "a@example.com", "members.k1.roles": []string{"admin"}, "members.k1.seat": "",
		"members.k2.contact.email": "", "members.k2.roles": []string{}, "members.k2.seat": "",
	}))
}

func TestDistinctRequiresOneTrueBooleanOnlyForRequiredFieldsWithSiblings(t *testing.T) {
	var submitted map[string]any
	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewRepeater("members").Schema([]filament.Component{
			newConformanceBag("lead").Required(true).Distinct(),
			newConformanceBag("backup").Distinct(),
		}),
	}))

	assertSubmitted(t, submit(client, map[string]any{"members": []string{"one"}, "members.one.lead": false}))
	state := map[string]any{
		"members": []string{"one", "two"}, "members.one.lead": false, "members.two.lead": false,
		"members.one.backup": false, "members.two.backup": false,
	}
	errors := assertErrors(t, submit(client, state), "members.one.lead", "members.two.lead")
	assertJSONEqual(t, errors["members.one.lead"], "At least one lead field must be selected.")
	state["members.one.lead"] = true
	assertSubmitted(t, submit(client, state))
	state["members.one.backup"], state["members.two.backup"] = true, true
	errors = assertErrors(t, submit(client, state), "members.one.backup", "members.two.backup")
	assertJSONEqual(t, errors["members.two.backup"], "Only one backup field must be selected.")
}

func TestCurrentPasswordFailsWithoutASignedInUser(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("current_password").Password().CurrentPassword(),
	}))

	errors := assertErrors(t, submit(client, map[string]any{"current_password": "secret"}), "current_password")
	assertJSONEqual(t, errors["current_password"], "The password is incorrect.")
}

func TestInAndNotInPassAnEmptyMultipleSelect(t *testing.T) {
	var submitted map[string]any

	options := []forms.SelectOption{forms.NewSelectOption("draft", "Draft"), forms.NewSelectOption("admin", "Admin")}

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewSelect("statuses").Multiple(true).Options(options).In([]string{"draft"}).NotIn([]string{"admin"}),
	}))

	assertSubmitted(t, submit(client, map[string]any{"statuses": []string{}}))

	errors := assertErrors(t, submit(client, map[string]any{"statuses": []string{"admin"}}), "statuses")
	assertJSONEqual(t, errors["statuses"], "The selected statuses is invalid.")
}

func TestDateShortcutsCompareWithADateACallbackWorksOut(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("starts_on").After(func(ctx *filament.Context) (date.Date, error) {
			return date.Today(ctx).AddDays(1), nil
		}),
	}))

	tomorrow := date.Today(client.Context()).AddDays(1)

	errors := assertErrors(t, submit(client, map[string]any{"starts_on": tomorrow.String()}), "starts_on")
	assertJSONEqual(t, errors["starts_on"], "The starts on field must be a date after "+tomorrow.String()+".")

	assertSubmitted(t, submit(client, map[string]any{"starts_on": tomorrow.AddDays(1).String()}))
}

func TestDateShortcutsCompareWithAFieldOrAFixedDate(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("starts_on"),
		forms.NewTextInput("ends_on").After("starts_on"),
		forms.NewTextInput("sent_at").Before(date.Date{Year: 2027, Month: time.January, Day: 1}),
	}))

	errors := assertErrors(t, submit(client, map[string]any{"starts_on": "2026-05-02", "ends_on": "2026-05-01", "sent_at": "2027-01-01"}), "ends_on", "sent_at")
	assertJSONEqual(t, errors, map[string]any{
		"ends_on": "The ends on field must be a date after starts on.",
		"sent_at": "The sent at field must be a date before 2027-01-01.",
	})

	errors = assertErrors(t, submit(client, map[string]any{"starts_on": "", "ends_on": "", "sent_at": "soon"}), "sent_at")
	assertJSONEqual(t, errors["sent_at"], "The sent at field must be a date before 2027-01-01.")

	// A timestamp compares by its date in UTC.
	for _, sentAt := range []string{"2026-12-31T23:59:59Z", "2027-01-01T00:30:00+01:00", "2026-12-31"} {
		assertSubmitted(t, submit(client, map[string]any{"starts_on": "2026-05-01", "ends_on": "2026-05-02", "sent_at": sentAt}))
	}

	errors = assertErrors(t, submit(client, map[string]any{"starts_on": "", "ends_on": "", "sent_at": "2027-01-01T00:00:00Z"}), "sent_at")
	assertJSONEqual(t, errors["sent_at"], "The sent at field must be a date before 2027-01-01.")
}
