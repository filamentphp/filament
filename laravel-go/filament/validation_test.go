package filamentlaravel_test

import (
	"context"
	"errors"
	"testing"

	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
)

func TestRulesRunAfterBuiltInChecksWithTheFieldsAttribute(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("username").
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

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("nickname").
			Required(true).
			ValidationAttribute("handle").
			ValidationMessages(map[string]string{"required": "We need your :attribute."}),
		filamentlaravel.NewTextInput("contact").
			Email().
			MaxLength(func(*filamentlaravel.Context) (int, error) { return 12, nil }).
			ValidationMessages(func(*filamentlaravel.Context) (map[string]string, error) {
				return map[string]string{"email": "Check the :attribute.", "max_length": "Keep :attribute under :max."}, nil
			}),
		filamentlaravel.NewSelect("plan").
			Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("free", "Free")}).
			ValidationMessages(map[string]string{"in": "Pick a real :attribute."}),
	}))

	errors := assertErrors(t, submit(client, map[string]any{
		"nickname": " ", "contact": "nope", "plan": "gold",
	}), "nickname", "contact", "plan")
	assertJSONEqual(t, errors, map[string]any{
		"nickname": "We need your handle.",
		"contact":  "Check the contact.",
		"plan":     "Pick a real plan.",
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

		client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
			filamentlaravel.NewSelect("role").
				Label(test.label).
				Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("member", "Member")}).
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

	isCompany := filamentlaravel.State("type").Is("company")

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("type"),
		filamentlaravel.NewTextInput("name").
			Required(true).
			MaxLength(5).
			ValidationAttribute(filamentlaravel.When(isCompany, "company name", "full name")).
			ValidationMessages(filamentlaravel.When(isCompany,
				map[string]string{"max_length": "Shorten the :attribute."},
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

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("plan"),
		filamentlaravel.NewTextInput("seats").Rules(func(ctx *filamentlaravel.Context) ([]validation.Rule, error) {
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

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("email"),
		filamentlaravel.NewRepeater("members").Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("email"),
			filamentlaravel.NewTextInput("confirm_email").Rules([]validation.Rule{matching}),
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

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewRepeater("members").Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("email"),
		}),
		filamentlaravel.NewTextInput("lead").Rules([]validation.Rule{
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

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("country"),
		filamentlaravel.NewTextInput("address.city").Required(true).Rules([]validation.Rule{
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

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("code").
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

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("code").Rules([]validation.Rule{rule.Func(func(context.Context, validation.Field) error {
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

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("token").Submitted(false).Validated(false).Required(true).Rules([]validation.Rule{rule.Min(10)}),
		filamentlaravel.NewTextInput("pin").Submitted(false).Rules([]validation.Rule{rule.Min(4)}),
		filamentlaravel.NewRepeater("drafts").Submitted(false).Validated(false).Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("body").Required(true),
		}),
		// Validated(false) doesn't affect a field that's submitted.
		filamentlaravel.NewTextInput("name").Validated(false).Rules([]validation.Rule{rule.Min(3)}),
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

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("password").Rules([]validation.Rule{sameAs("password_confirmation")}),
		filamentlaravel.NewTextInput("password_confirmation").Submitted(false),
		filamentlaravel.NewTextInput("owner").Default("ada").Disabled(true),
		filamentlaravel.NewTextInput("claimed_owner").Rules([]validation.Rule{sameAs("owner")}),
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

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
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

	client := newRawInputPage(t, filamentlaravel.NewForm("form").
		Binding(filamentlaravel.NewBinding[persistedArticle]().RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
			record, err := model.Find[persistedArticle](ctx, selected)
			return &record, err
		})).
		SubmitUsing(func(*filamentlaravel.Context, map[string]any) error { return nil }).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("title").Rules(func(ctx *filamentlaravel.Context) ([]validation.Rule, error) {
				record, err := ctx.Record[persistedArticle]()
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
