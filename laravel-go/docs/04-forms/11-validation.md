---
title: Validation
---

## Introduction

Validation rules may be added to any [field](overview). Filament includes many [dedicated validation methods](#available-rules), and you may also use any [other Laravel Go validation rules](#other-rules), including [custom validation rules](#custom-rules).

Validation runs on the server when the form submits. Each field shows its first failure under it and stops checking further rules, so put inexpensive rules before database rules to avoid unnecessary queries.

> [!WARNING]
> Rules see values from the browser. Scope database rules such as `Exists()` and `Unique()` to the records the user may access, as [authorizing users](../security/authorizing-users) explains.

## Available rules

### After (date)

The field value must be a date after a given date. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-after)

Pass a `date.Date`, a `time.Time`, or a callback that works one out each time the form submits, such as tomorrow:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/date"
)

forms.NewTextInput("start_date").
	After(func(ctx *filament.Context) (date.Date, error) {
		return date.Today(ctx).AddDays(1), nil
	})
```

Alternatively, you may pass the name of another field to compare against:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("end_date").
	After("start_date")
```

### After or equal to (date)

The field value must be a date after or equal to the given date. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-after-or-equal)

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/date"
)

forms.NewTextInput("start_date").
	AfterOrEqual(date.Date{Year: 2027, Month: time.January, Day: 1})
```

Alternatively, you may pass the name of another field to compare against:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("end_date").
	AfterOrEqual("start_date")
```

### Alpha

The field must be entirely alphabetic characters. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-alpha)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	Alpha()
```

### Alpha Dash

The field may have alphanumeric characters, as well as dashes and underscores. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-alpha-dash)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("username").
	AlphaDash()
```

### Alpha Numeric

The field must be entirely alphanumeric characters. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-alpha-num)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("username").
	AlphaNum()
```

### ASCII

The field must be entirely 7-bit ASCII characters. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-ascii)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("username").
	ASCII()
```

### Before (date)

The field value must be a date before a given date. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-before)

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/date"
)

forms.NewTextInput("start_date").
	Before(date.Date{Year: 2027, Month: time.January, Day: 1})
```

Alternatively, you may pass the name of another field to compare against:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("end_date").
	Before("start_date")
```

### Before or equal to (date)

The field value must be a date before or equal to the given date. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-before-or-equal)

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/date"
)

forms.NewTextInput("start_date").
	BeforeOrEqual(date.Date{Year: 2027, Month: time.January, Day: 1})
```

Alternatively, you may pass the name of another field to compare against:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("end_date").
	BeforeOrEqual("start_date")
```

### Confirmed

The field must have a matching field of `{field}_confirmation`. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-confirmed)

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

[]filament.Component{
	forms.NewTextInput("password").
		Confirmed(),
	forms.NewTextInput("password_confirmation"),
}
```

### Different

The field value must be different to another field. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-different)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("backup_email").
	Different("email")
```

### Doesn't Start With

The field must not start with one of the given values. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-doesnt-start-with)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("username").
	DoesntStartWith("admin")
```

### Doesn't End With

The field must not end with one of the given values. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-doesnt-end-with)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("username").
	DoesntEndWith("admin")
```

### Ends With

The field must end with one of the given values. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-ends-with)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("username").
	EndsWith("bot")
```

### Exists

The field value must exist in the database. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-exists)

Pass the model to search. By default, the rule searches the column with the field's name:

```go
import (
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewTextInput("title").
	Exists[models.Post]()
```

You may specify a custom column to search with `ExistsColumn()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewTextInput("post_id").
	Exists[models.Post]().
	ExistsColumn("id")
```

You may further customize the rule by passing a callback to `ExistsModifyRuleUsing()`, which receives the [context](overview#field-callbacks) and Laravel Go's `model.ExistsRule`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/model"

	"app/models"
)

forms.NewTextInput("post_id").
	Exists[models.Post]().
	ExistsColumn("id").
	ExistsModifyRuleUsing(func(ctx *filament.Context, rule model.ExistsRule[models.Post]) (model.ExistsRule[models.Post], error) {
		return rule.Where("is_active", true), nil
	})
```

Laravel Go models have no global scopes, so the rule checks every row of the table. To query the model through `ctx.NewQuery()`, which a [tenant panel](../panels/tenancy#querying-models-for-the-current-tenant) filters to the current tenant, use `ScopedExists()` instead. It searches the same column, and you may modify its query with `ScopedExistsModifyQueryUsing()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/model"

	"app/models"
)

forms.NewTextInput("title").
	ScopedExists[models.Post]().
	ScopedExistsModifyQueryUsing(func(ctx *filament.Context, query *model.Builder[models.Post]) *model.Builder[models.Post] {
		return query.WhereEq("is_active", true)
	})
```

### Filled

The field must not be empty when it is present. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-filled)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	Filled()
```

### Greater than

The field value must be greater than another field's. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-gt)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("max_price").
	Numeric().
	GT("min_price")
```

### Greater than or equal to

The field value must be greater than or equal to another field's. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-gte)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("max_price").
	Numeric().
	GTE("min_price")
```

### Hex color

The field value must be a valid color in hexadecimal format. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-hex-color)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("color").
	HexColor()
```

### In

The field must be included in the given list of values. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-in)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("status").
	In([]string{"draft", "published"})
```

To validate against typed constants, pass them directly to Laravel Go's `rule.In()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation/rule"
)

type Status string

const (
	StatusDraft     Status = "draft"
	StatusPublished Status = "published"
)

forms.NewTextInput("status").
	Rule(rule.In(StatusDraft, StatusPublished))
```

### Ip Address

The field must be an IP address. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-ip)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("ip_address").
	IP()
```

You may require an IPv4 or IPv6 address with `IPv4()` or `IPv6()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("ip_address").
	IPv4()
```

### JSON

The field must be a valid JSON string. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-json)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("settings").
	JSON()
```

### Less than

The field value must be less than another field's. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-lt)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("min_price").
	Numeric().
	LT("max_price")
```

### Less than or equal to

The field value must be less than or equal to another field's. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-lte)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("min_price").
	Numeric().
	LTE("max_price")
```

### Mac Address

The field must be a MAC address. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-mac-address)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("mac_address").
	MACAddress()
```

### Multiple Of

The field must be a multiple of the given value. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-multiple-of)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("quantity").
	Numeric().
	MultipleOf(5)
```

### Not In

The field must not be included in the given list of values. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-not-in)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("username").
	NotIn([]string{"admin", "root"})
```

### Not Regex

The field must not match the given [regular expression](#regex).

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("username").
	NotRegex(`^admin`)
```

### Nullable

The field value can be empty. It undoes `Required()`. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-nullable)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("nickname").
	Nullable()
```

### Prohibited

The field must be empty. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-prohibited)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("honeypot").
	Prohibited()
```

### Prohibited If

The field must be empty when another field has any of the given values. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-prohibited-if)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("company").
	ProhibitedIf("type", "personal")
```

### Prohibited Unless

The field must be empty unless another field has any of the given values. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-prohibited-unless)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("company").
	ProhibitedUnless("type", "business")
```

### Prohibits

If the field is not empty, all the other given fields must be empty. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-prohibits)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("phone").
	Prohibits("email")
```

### Required

The field value must not be empty. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-required)

<DynamicSetting language="go" methods="Required()" expressions="browser" />

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	Required(true)
```

Required fields show an asterisk after their label. You may hide it, or show it on a field that isn't required, using the `MarkAsRequired()` method. It doesn't change validation:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	Required(true).
	MarkAsRequired(false)
```

<DynamicSetting language="go" methods="MarkAsRequired()" expressions="browser" />

### Required If

The field value must not be empty when another field has any of the given values. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-required-if)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("company").
	RequiredIf("type", "business")
```

### Required If Accepted

The field value must not be empty when another field is accepted, such as `true`, `1`, `yes` or `on`. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-required-if-accepted)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("company").
	RequiredIfAccepted("is_business")
```

### Required If Declined

The field value must not be empty when another field is declined, such as `false`, `0`, `no` or `off`. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-required-if-declined)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("reason").
	RequiredIfDeclined("is_subscribed")
```

### Required Unless

The field value must not be empty unless another field has any of the given values. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-required-unless)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("company").
	RequiredUnless("type", "personal")
```

### Required With

The field value must not be empty only if any of the other given fields are not empty. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-required-with)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	RequiredWith("email", "phone")
```

### Required With All

The field value must not be empty only if all the other given fields are not empty. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-required-with-all)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	RequiredWithAll("email", "phone")
```

### Required Without

The field value must not be empty only when any of the other given fields are empty. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-required-without)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("email").
	RequiredWithout("phone")
```

### Required Without All

The field value must not be empty only when all the other given fields are empty. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-required-without-all)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("email").
	RequiredWithoutAll("phone", "address")
```

### Regex

The field must match the given regular expression. Write the pattern without delimiters, in [Go's regular expression syntax](https://pkg.go.dev/regexp/syntax), which has no lookarounds or backreferences.

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("code").
	Regex(`^[A-Z]{3}$`)
```

### Same

The field value must be the same as another field's. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-same)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("email_confirmation").
	Same("email")
```

### Starts With

The field must start with one of the given values. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-starts-with)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("username").
	StartsWith("user_")
```

### String

The field must be a string. Like Laravel's `string` rule, it rejects numbers. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-string)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	String()
```

### Unique

The field value must not exist in the database. [See the Laravel documentation.](https://laravel.com/docs/validation#rule-unique)

Pass the model to search. By default, the rule searches the column with the field's name:

```go
import (
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewTextInput("email").
	Unique[models.User]()
```

You may specify a custom column to search with `UniqueColumn()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewTextInput("email").
	Unique[models.User]().
	UniqueColumn("email_address")
```

When the form's [subject](subjects) is a saved record of that model, Filament ignores its row, so a user can keep their own email address. To check the subject's row too, pass `false` to `UniqueIgnoreRecord()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewTextInput("email").
	Unique[models.User]().
	UniqueIgnoreRecord(false)
```

Alternatively, to ignore a record of your choice, pass it, its ID or a callback that returns it to `UniqueIgnorable()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewTextInput("email").
	Unique[models.User]().
	UniqueIgnorable(func(ctx *filament.Context) (*models.User, error) {
		return models.CurrentUser(ctx), nil
	})
```

You may further customize the rule by passing a callback to `UniqueModifyRuleUsing()`, which receives the [context](overview#field-callbacks) and Laravel Go's `model.UniqueRule`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/model"

	"app/models"
)

forms.NewTextInput("email").
	Unique[models.User]().
	UniqueModifyRuleUsing(func(ctx *filament.Context, rule model.UniqueRule[models.User]) (model.UniqueRule[models.User], error) {
		return rule.Where("is_active", true), nil
	})
```

Laravel Go models have no global scopes, so the rule checks every row of the table, including soft-deleted ones unless you filter them out. To query the model through `ctx.NewQuery()`, which a [tenant panel](../panels/tenancy#querying-models-for-the-current-tenant) filters to the current tenant, use `ScopedUnique()` instead. It searches the same column and ignores the same record, and you may modify its query with `ScopedUniqueModifyQueryUsing()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/model"

	"app/models"
)

forms.NewTextInput("email").
	ScopedUnique[models.User]().
	ScopedUniqueModifyQueryUsing(func(ctx *filament.Context, query *model.Builder[models.User]) *model.Builder[models.User] {
		return query.WhereNull("deleted_at")
	})
```

Filament only counts the modified query's records that the tenant query also returns, so an `OrWhere()` or a union can't match another tenant's records.

### ULID

The field must be a valid [Universally Unique Lexicographically Sortable Identifier](https://github.com/ulid/spec) (ULID). [See the Laravel documentation.](https://laravel.com/docs/validation#rule-ulid)

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("identifier").
	ULID()
```

### UUID

The field must be a valid universally unique identifier (UUID).

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("identifier").
	UUID()
```

## Comparing with other fields

A rule that names another field, such as `Same()` or `RequiredIf()`, reads it relative to the object holding the field, as `ctx.Get()` does. Use `../` to go up a level, or a leading `/` to start from the form:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewSection("Billing").
	StatePath("billing").
	Schema([]filament.Component{
		forms.NewTextInput("company").
			RequiredIf("../type", "business"),
		forms.NewTextInput("email").
			Different("/email"),
	})
```

A `rule.Func` you add with `Rules()` reads plain names with `field.Other()` the same way, but can't reach a field outside that object. Read it with `ctx.Get()` in a `Rules()` callback instead. Laravel Go rules that point at a struct field, such as `rule.Same(&form.Email)`, can't be used, since the form has no struct.

Rules read values after each field's conversion, such as an empty text input to `null`, and before any `SubmitUsing()` callback. A disabled field, or one hidden by a fixed value or callback, holds its server value, and a repeater holds its items as an object keyed by item key.

## Other rules

You may add other validation rules to any field using the `Rules()` method. Pass a slice of rules from `go.laravel.com/validation/rule`:

```go
import (
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

forms.NewTextInput("slug").
	Rules([]validation.Rule{rule.AlphaDash, rule.Max(50)})
```

Calling `Rules()` again adds to the earlier rules, and `Rule()` adds one. Neither takes a condition; use `rule.When()` or a callback instead.

Every rule is in Laravel Go's `go.laravel.com/validation/rule` package.

Laravel Go has no exclusion rules, such as Laravel's `exclude_if`. To leave a field out of the submission and skip its validation under a condition, pass the condition to `Submitted()` and `false` to `Validated()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewTextInput("company").
	Submitted(filament.State("type").Is("business")).
	Validated(false)
```

## Custom rules

You may write a custom rule as a type with Laravel Go's `Validate()` method, and add it with `Rules()`:

```go
import (
	"context"
	"strings"

	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation"
)

type uppercase struct{}

func (uppercase) Validate(_ context.Context, field validation.Field) error {
	if value := field.String(); value != strings.ToUpper(value) {
		return field.Fail("The :attribute must be uppercase.")
	}

	return nil
}

var slug = forms.NewTextInput("slug").
	Rules([]validation.Rule{uppercase{}})
```

Laravel Go has no active URL rule. To check a URL's DNS records, use a custom rule.

You may also pass a callback to `Rules()`, which works out the rules when the form validates, such as for rules that depend on other fields:

<DynamicSetting language="go" methods="Rules()" expressions="none" />

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

forms.NewTextInput("seats").
	Rules(func(ctx *filament.Context) ([]validation.Rule, error) {
		return []validation.Rule{rule.When(ctx.Get("plan") == "team", rule.Required)}, nil
	})
```

## Customizing validation attributes

When fields fail validation, their label is used in the error message. To customize the label used in field error messages, use the `ValidationAttribute()` method:

<DynamicSetting language="go" methods="ValidationAttribute()" expressions="server" />

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("name").
	ValidationAttribute("full name")
```

Pass an empty string to name the field by its label again.

## Validation messages

By default, Laravel's validation error message is used. To customize the error messages, use the `ValidationMessages()` method, keyed by the rule that fails. `:attribute` in a message names the field:

<DynamicSetting language="go" methods="ValidationMessages()" expressions="server" />

```go
import (
	"github.com/filamentphp/filament-laravel-go/forms"

	"app/models"
)

forms.NewTextInput("title").
	Unique[models.Post]().
	ValidationMessages(map[string]string{
		"unique": "The :attribute has already been used.",
	})
```

The keys also replace the messages of a field's own checks, such as `max` for a text input's `MaxLength()`. They also replace the messages of rules you add with `Rules()`, unless a rule carries its own, such as `rule.Message(rule.AlphaDash, "...")`. Calling `ValidationMessages()` again replaces the previous messages.

### Showing every validation message

By default, a field shows the message of the first rule that fails. To show the message of every rule that fails, use the `ShowAllValidationMessages()` method:

<DynamicSetting language="go" methods="ShowAllValidationMessages()" expressions="server" />

```go
import (
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

forms.NewTextInput("slug").
	Rules([]validation.Rule{rule.AlphaDash, rule.Min(5)}).
	ShowAllValidationMessages(true)
```

If you [submit the form directly](../panels/pages#submitting-a-form-directly), also set `AllErrors: true` on the `inertia.Middleware` in your web middleware stack. On every page that uses this middleware, Inertia then sends each field's errors as an array instead of a single string.

### Allowing HTML in validation messages

By default, validation messages are rendered as plain text. To render them as HTML, such as to include a link, use the `AllowHtmlValidationMessages()` method:

<DynamicSetting language="go" methods="AllowHtmlValidationMessages()" expressions="server" />

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewTextInput("slug").
	AlphaDash().
	ValidationMessages(map[string]string{
		"alpha_dash": `Use <a href="/help/slugs">letters, numbers, dashes or underscores</a>.`,
	}).
	AllowHtmlValidationMessages(true)
```

> [!CAUTION]
> The browser sanitizes the HTML, but never put the user's input in a message that renders as HTML.

## Disabling validation when fields are not saved

A field that is [not submitted](overview#leaving-a-field-out-of-the-submission) is still validated. To disable validation for it, pass `false` to the `Validated()` method:

<DynamicSetting language="go" methods="Validated()" expressions="server" />

```go
import (
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

forms.NewTextInput("token").
	Submitted(false).
	Validated(false).
	Rules([]validation.Rule{rule.Min(10)})
```

`Validated(false)` only affects fields that aren't submitted, and [disabled](overview#disabling-a-field) and [hidden](overview#hiding-a-field) fields already skip validation, unless they submit the browser's value or are [file uploads](file-upload) that submit their server value. A repeater that skips validation skips its items' fields too.
