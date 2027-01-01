package filament_test

import (
	"testing"

	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func TestTagsInputSettingsResolveFromCallbacksAndHTML(t *testing.T) {
	client := newPage(t, forms.NewForm("post").Schema([]filament.Component{
		forms.NewTagsInput("topics").
			Separator(func(*filament.Context) (string, error) { return ";", nil }).
			Suggestions(func(ctx *filament.Context) ([]string, error) {
				if keywords, isList := ctx.Get("keywords").([]any); isList && len(keywords) == 0 {
					return []string{"php", "go"}, nil
				}

				return []string{"none"}, nil
			}),
		forms.NewTagsInput("keywords").Separator(",").Separator("").
			LoadingPlaceholder(filament.HTMLString("<span>Loading tags…</span>")),
		forms.NewTagsInput("sizes"),
	}).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"topics": "php;laravel", "keywords": "a,b", "sizes": []any{12, "large", 1.5, nil, true}}, nil
	}))

	client.Get(editPage).AssertOK().
		AssertProp(formState, map[string]any{"topics": []string{"php", "laravel"}, "keywords": []string{}, "sizes": []string{"12", "large", "1.5"}}).
		AssertProp("page.schema.0.schema.0.props.suggestions", []string{"php", "go"}).
		AssertProp("page.schema.0.schema.1.props.suggestions", []string{}).
		AssertProp("page.schema.0.schema.1.props.loadingPlaceholder", "<span>Loading tags…</span>")

	client.PostJSON(editPage, map[string]any{"component": "post", "method": "submit", "state": map[string]any{"topics": []string{"go", "php"}, "keywords": []string{"a"}, "sizes": []string{}}}).
		AssertOK().
		AssertJSONMissingPath("errors")
}

func TestATagsInputShowsEveryFailingTagRuleWithShowAllValidationMessages(t *testing.T) {
	client := newPage(t, forms.NewForm("post").Schema([]filament.Component{
		forms.NewTagsInput("topics").
			Rule(rule.Max(1)).
			NestedRecursiveRules([]validation.Rule{rule.Min(3), rule.Alpha}).
			ShowAllValidationMessages(true),
	}))

	client.PostJSON(editPage, map[string]any{"component": "post", "method": "submit", "state": map[string]any{"topics": []string{"a1", "ok"}}}).
		AssertOK().
		AssertJSONPath("errors.topics", []string{
			"The topics field must not have more than 1 items.",
			"The topics field must be at least 3 characters.",
			"The topics field must only contain letters.",
		})
}

func TestATagsInputShowsTheFirstFailingTagInListOrder(t *testing.T) {
	tags := make([]string, 11)
	for index := range tags {
		tags[index] = "fine"
	}
	tags[2], tags[10] = "a1b", "x"

	newPage(t, forms.NewForm("post").Schema([]filament.Component{
		forms.NewTagsInput("topics").
			NestedRecursiveRule(rule.Min(3)).
			NestedRecursiveRule(rule.Alpha).
			ValidationMessages(map[string]string{"*.alpha": "Each of the :attribute needs letters only."}),
	})).PostJSON(editPage, map[string]any{"component": "post", "method": "submit", "state": map[string]any{"topics": tags}}).
		AssertOK().
		AssertJSONPath("errors.topics", "Each of the topics needs letters only.")
}

func TestATagsInputKeepsFieldMessagesOffItsTagsAndLeavesOutTagsThatCleanToNothing(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, forms.NewForm("post").Schema([]filament.Component{
		forms.NewTagsInput("topics").
			StripCharacters("#").
			Trim(true).
			NestedRecursiveRule(rule.Max(5)),
		forms.NewTagsInput("labels").
			NestedRecursiveRule(rule.Max(5)).
			ValidationMessages(map[string]string{"max": "Too many labels."}),
	}).SubmitUsing(func(_ *filament.Context, data map[string]any) error {
		submitted = data

		return nil
	}))

	client.PostJSON(editPage, map[string]any{"component": "post", "method": "submit", "state": map[string]any{"topics": []string{}, "labels": []string{"laravel"}}}).
		AssertOK().
		AssertJSONPath("errors.labels", "The labels field must not be greater than 5 characters.")
	client.PostJSON(editPage, map[string]any{"component": "post", "method": "submit", "state": map[string]any{"topics": []string{" # ", "php"}, "labels": []string{}}}).
		AssertOK().
		AssertJSONMissingPath("errors")
	if topics, _ := submitted["topics"].([]any); len(topics) != 1 || topics[0] != "php" {
		t.Fatalf("submitted topics = %#v, want [php]", submitted["topics"])
	}
}
