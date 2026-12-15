---
title: Expressions
---

## Introduction

An `Expression` describes a rule over form state. Supported settings follow the rule in the browser as the user types, without a request. The server evaluates the same rule when needed:

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Support')
    ->schema([
        TextInput::make('email')
            ->email(),
        TextInput::make('phone')
            ->tel()
            ->required()
            ->visible(Expression::state('email')->isBlank()),
    ]);
```

Neither field needs `live()`. The phone field appears when the email is blank, and the server validates it only while it is visible. Use an expression for settings that depend only on form values. Use a callback with [injected arguments](../forms/overview#field-callbacks) when a setting needs the request, permissions, database or time; make controlling fields [live](../forms/live-updates) when their changes need a server render.

> [!WARNING]
> The browser receives every value in an expression, including branches that aren't selected, and every component an expression hides, with everything inside it. Never put secrets in an expression or use one to authorize access, as [authorizing users](../security/authorizing-users) explains.

## Building expressions

`Expression::state('path')` reads a field's value relative to the component's container, like `Get`. Each leading `../` leaves one level, and a leading `/` starts at the form. A field hidden by a fixed value or a callback reads as `null`. In a repeater item, `Expression::state('_record')->isFilled()` tells an existing record from a new item, but the browser can change it, so never use it to authorize access.

`Expression::state()` and `Expression::value($value)`, which holds a literal value, are operands. Compare them to build an expression:

- `is($value)` compares without converting types, so `"1"` differs from `1`. Pass another operand to compare fields: `Expression::state('email')->is(Expression::state('email_confirmation'))`.
- `isNot($value)` is the opposite of `is()`.
- `isIn(['email', 'phone'])` checks that the value is one of a list of literal values. `isNotIn()` is its opposite.
- `isGreaterThan(10)` and `isLessThan(10)` compare numbers, including decimal text such as `"12.5"`.
- `isFilled()` and `isBlank()` check for `null`, whitespace-only text and empty lists. Zero and `false` count as filled.
- `isTrue()` checks for `true`.
- `not()` negates an expression.

Combine expressions with `and()` and `or()`, or use `Expression::all(...$expressions)` and `Expression::any(...$expressions)` for a group:

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;

TextInput::make('vat_number')
    ->visible(
        Expression::state('billing_type')->is('company')
            ->and(Expression::state('country')->isNotIn(['fr', 'gb'])),
    );
```

Chains group from left to right: `$first->or($second)->and($third)` means `($first OR $second) AND $third`. Write `$first->or($second->and($third))` to group the last two.

### Working out other values

`Expression::when($condition, then: $then, otherwise: $otherwise)` picks one of two literal values. `Expression::switch($subject, cases: $cases, otherwise: $otherwise)` picks the result of the first matching `[value, result]` pair, or the fallback. Results must be literal values of the type the setting expects, so a boolean setting needs a boolean in every branch:

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;

TextInput::make('contact')
    ->label(Expression::when(
        Expression::state('contact_by')->is('phone'),
        then: 'Phone number',
        otherwise: 'Email address',
    ))
    ->inputType(Expression::switch(
        Expression::state('contact_by'),
        cases: [
            ['phone', 'tel'],
        ],
        otherwise: 'email',
    ));
```

## Following expressions in the browser

The note beside each method says whether the browser follows its expressions, only the server evaluates them, or it doesn't accept them. A server-only setting, such as a field's default, evaluates its expression when the server needs the value. A custom component sends an expression to the browser with `Context::prop()`, as the [custom components documentation](custom-components#following-expressions) explains.

A [form](../forms/overview) inside a section that an expression disables doesn't follow that expression in the browser, since its fields read only their own form's values. Disable it with a callback, or put the expression on the inner form's fields.
