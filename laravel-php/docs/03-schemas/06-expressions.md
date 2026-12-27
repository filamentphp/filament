---
title: Expressions
---

## Introduction

An `Expression` is a rule over form state. Settings that support it follow it in the browser as the user types, without a request, and the server evaluates the same rule:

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

The phone field appears when the email is blank, without `live()`, and the server validates it only while it's visible. For a setting that needs the request, permissions, database or time, use a callback with [injected arguments](../forms/overview#field-callbacks), and make the fields it reads [live](../forms/live-updates).

> [!WARNING]
> The browser receives every value in an expression, including branches that aren't selected, and every component an expression hides, with everything inside it. Never put secrets in an expression or use one to authorize access, as [authorizing users](../security/authorizing-users) explains.

## Building expressions

`Expression::state('path')` reads a field's value relative to the component's container, like `Get`, where each leading `../` leaves one level and a leading `/` starts at the form. A field hidden by a fixed value or a callback reads as `null`.

In a repeater item with `recordIdentity()` or a `relationship()`, `Expression::state('_record')->isFilled()` tells an existing record from a new item. The browser can change it, so never use it to authorize access.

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

`Expression::when($condition, then: $then, otherwise: $otherwise)` picks one of two literal values. `Expression::switch($subject, cases: $cases, otherwise: $otherwise)` picks the result of the first matching `[value, result]` pair, or the fallback. Every result must be a literal value of the type the setting expects:

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;

TextInput::make('contact')
    ->label(Expression::when(
        Expression::state('contact_by')->is('phone'),
        then: 'Phone number',
        otherwise: 'Email address',
    ))
    ->type(Expression::switch(
        Expression::state('contact_by'),
        cases: [
            ['phone', 'tel'],
        ],
        otherwise: 'email',
    ));
```

## Following expressions in the browser

The note beside each method says whether the browser follows its expressions, only the server evaluates them, or it doesn't accept them. A custom component sends an expression to the browser with `Context::prop()`, as the [custom components documentation](custom-components#following-expressions) explains.

A [form](../forms/overview) inside a section that an expression disables doesn't follow that expression in the browser. Disable it with a callback, or put the expression on the inner form's fields.
