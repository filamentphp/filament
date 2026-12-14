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

Neither field needs `live()`. The phone field appears when the email is blank, and the server validates it only while it is visible. Use an expression for settings that depend only on form values. Use a callback with [injected arguments](../04-forms/01-overview.md#field-callbacks) when a setting needs the request, permissions, database or time; make controlling fields [live](../04-forms/05-live-updates.md) when their changes need a server render.

> [!WARNING]
> When a setting sends an expression to the browser, every operand and branch reaches it, including unselected `when()` branches and `switch()` cases. Expression-hidden components, their props, children and values reach the browser too. Never put secrets in browser expressions or use browser-controlled state for authorization. Use request-based callbacks to withhold content and authorize every operation in your application.

## Building expressions

`Expression::state('path')` reads a field's value relative to the component's container, like `Get`. Each leading `../` leaves one state-path level; a leading `/` starts at the current form. Container paths and undeclared paths within field values read as `null` on both server and browser. A server-hidden field also reads as `null` unless a non-server-hidden field shares its path.

Expressions can also read a rendered repeater item's record selector. For example, `Expression::state('_record')->isFilled()` distinguishes an item with a selector from a new one. The browser can change this value. Never use it to authorize access.

`Expression::state()` and `Expression::value($value)`, which embeds a JSON-serializable literal, return operands for comparisons. They are not settings by themselves. Use a comparison such as `Expression::state('enabled')->isTrue()` to produce an expression. The following methods return boolean expressions:

- `is($value)` compares JSON values without converting types, so `"1"` differs from `1`. Numbers compare by value using browser floating-point precision. Pass another operand to compare fields: `Expression::state('email')->is(Expression::state('email_confirmation'))`. Completed expressions are not comparison arguments and raise `InvalidArgumentException`.
- `isNot($value)` negates the same comparison and also accepts a literal or another operand.
- `isIn(['email', 'phone'])` checks membership in a list of literal JSON values, not operands or expressions. For a list value, it checks whether any item belongs to the supplied list. `isNotIn()` is true only when no item matches.
- `isGreaterThan(10)` and `isLessThan(10)` compare numbers, including decimal text such as `"12.5"`. Exponents, surrounding whitespace and other non-decimal text do not count as numbers.
- `isFilled()` and `isBlank()` check for `null`, whitespace-only text, and empty lists or objects. Zero and `false` count as filled.
- `isTrue()` checks for literal `true`.
- `not()` negates a boolean expression.

Combine boolean expressions with `and()` and `or()`, or use `Expression::all(...$expressions)` and `Expression::any(...$expressions)` for a group. Each method returns a new expression without changing the original. Logic treats only literal `true` as true:

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;

TextInput::make('vat_number')
    ->visible(
        Expression::state('billing_type')->is('company')
            ->and(Expression::state('country')->isNotIn(['fr', 'gb'])),
    );
```

Mixed chains group from left to right: `$first->or($second)->and($third)` means `($first OR $second) AND $third`. Use `$first->or($second->and($third))` when the second and third expressions should form their own group. These are expression methods, not PHP's `and` and `or` operators.

### Working out other values

`Expression::when($condition, then: $then, otherwise: $otherwise)` selects a literal value. `Expression::switch($subject, cases: $cases, otherwise: $otherwise)` selects the first matching `[value, result]` pair, or the fallback. Named arguments let you list cases before the fallback. Branch results and case keys must be literal JSON values, not state operands or nested expressions. Choose results of the type the setting expects. Boolean settings require boolean results in every branch, including unselected branches, and reject other result types instead of converting them to booleans:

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

## Evaluating expressions in the browser and on the server

An expression updates in the browser only when the component sends the rule with its props. A server callback sends its resolved result, not executable PHP. Fields read by a callback need [live updates](../04-forms/05-live-updates.md) when their changes should trigger a new server result.

Some settings accept expressions but evaluate them only on the server, at the point the setting is needed. A field default, for example, supplies a value when filling; it does not keep overwriting the user's edits. Server-only evaluation still uses the same state as the browser: server-hidden fields read as `null`. Use a callback when you need protected values or server services.

The support note beside each method states whether expressions update in the browser, run only on the server, or are unsupported. It also links to callback injection. Fixed values, callbacks and expressions share a setter where supported; the last call replaces the previous setting.

A form inside a section that an expression disables does not follow that expression in the browser: its fields read only their own form's values. The server still disables the form and refuses submission. Use a callback for the outer setting, or put the expression on fields inside the form.

## Following expressions in custom components

Use `Context::prop()` in `getProps()` to resolve a setting and register its expression for the browser. Calling `evaluate()` alone resolves an expression only on the server:

```php
use Filament\Context;
use Filament\Expression;
use Filament\Schemas\Components\Component;

class ContactStatus extends Component
{
    public function getType(): string
    {
        return 'contact-status';
    }

    public function getProps(Context $context): array
    {
        return [
            'message' => $context->prop('message', Expression::when(
                Expression::state('email')->isFilled(),
                then: 'Email provided',
                otherwise: 'Email missing',
            ), $this),
        ];
    }
}
```

Register a renderer for the custom type through the [shared frontend](../../../ui/docs/03-custom-components.md). Filament sends the resolved prop and its expression through the same contract as built-in components.
