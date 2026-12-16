---
title: Text input
---

## Introduction

The text input allows you to interact with a string. It submits `null` when empty:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('site_name');
```

See [forms](overview) for filling, submitting, visibility, labels and callbacks.

## Setting the HTML input type

You may set the type of string using a set of methods. Some, such as `email()`, also provide validation:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('support_email')
    ->email(); // or
    // ->numeric()
    // ->integer()
    // ->password()
    // ->tel()
    // ->url()
```

[Numeric and integer inputs](#accepting-numbers) hold a number instead of text.

You may instead use the `type()` method, which accepts `text`, `email`, `password`, `tel`, `url`, `numeric` or `integer`:

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;

TextInput::make('contact')
    ->type(Expression::when(Expression::state('contact_by')->is('phone'), then: 'tel', otherwise: 'email'));
```

<DynamicSetting language="php" methods="type()" expressions="browser" />

The individual type methods also accept a condition. While it's true, the input has that type, and otherwise it's `text`:

```php
use Filament\Expression;
use Filament\Forms\Components\TextInput;

TextInput::make('contact')
    ->email(Expression::state('contact_by')->is('email'));
```

<DynamicSetting language="php" methods="email() numeric() integer() password() tel() url()" expressions="browser" />

## Setting the HTML input mode

You may set the [`inputmode` attribute](https://developer.mozilla.org/en-US/docs/Web/HTML/Element/input#inputmode) of the input using the `inputMode()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('verification_code')
    ->inputMode('numeric');
```

<DynamicSetting language="php" methods="inputMode()" expressions="browser" />

## Accepting numbers

`numeric()` accepts only numbers and `integer()` only whole numbers:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('quantity')
    ->integer();
```

A numeric input submits decimal text, such as `'19.99'`, which you may store in a `decimal` column. An integer input submits an `int`.

The browser holds the value as a JavaScript number, so a numeric value may have up to 15 significant digits and an integer may be up to ±9007199254740991. Trailing zeros are dropped, so `19.90` submits `'19.9'`.

[`validationMessages()`](validation#validation-messages) replaces these checks' messages by rule name, such as `numeric`, `multiple_of` or `significant_digits`.

## Setting the numeric step

You may set the step of a numeric or integer input using the `step()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('price')
    ->numeric()
    ->minValue(0)
    ->step(0.01);
```

The input gets step buttons, and Filament validates that the value lands on a step, counted from `minValue()` or 0. A step that isn't positive, `'any'` or `null` removes it.

If stepping would require more than 15 digits, Filament hides the step buttons so you can edit the value without rounding it.

<DynamicSetting language="php" methods="step()" expressions="browser" />

## Autocompleting text

You may allow the text to be [autocompleted by the browser](https://developer.mozilla.org/en-US/docs/Web/HTML/Element/input#autocomplete) using the `autocomplete()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('password')
    ->password()
    ->autocomplete('new-password');
```

As a shortcut for `autocomplete="off"`, you may use `autocomplete(false)`:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('password')
    ->password()
    ->autocomplete(false);
```

<DynamicSetting language="php" methods="autocomplete()" expressions="browser" />

### Autocompleting text with a datalist

You may suggest values as the user types using the `datalist()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('manufacturer')
    ->datalist([
        'BMW',
        'Ford',
        'Mercedes-Benz',
        'Porsche',
        'Toyota',
        'Volkswagen',
    ]);
```

The user may still type any value, so use a [select](select) if it must be one of a list. The whole list is sent to the browser, so only include values the user may see.

Some screen readers don't announce suggestions, so tell users what to type with a placeholder or helper text.

<DynamicSetting language="php" methods="datalist()" expressions="browser" />

## Autocapitalizing text

You may allow the text to be [autocapitalized by the browser](https://developer.mozilla.org/en-US/docs/Web/HTML/Element/input#autocapitalize) using the `autocapitalize()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('name')
    ->autocapitalize('words');
```

`autocapitalize(false)` sets `off`.

<DynamicSetting language="php" methods="autocapitalize()" expressions="browser" />

## Setting a placeholder

You may show text while the input is empty using the `placeholder()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('site_name')
    ->placeholder('Acme Studio');
```

<DynamicSetting language="php" methods="placeholder()" expressions="browser" />

## Adding affix text aside the field

You may place text before and after the input using the `prefix()` and `suffix()` methods, without adding it to the value:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('domain')
    ->prefix('https://')
    ->suffix('.com');
```

Pass `isInline: true`, or use `inlinePrefix()` and `inlineSuffix()`, to show an affix inside the input instead of beside it:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('price')
    ->numeric()
    ->prefix('€', isInline: true);
```

<DynamicSetting language="php" methods="prefix() suffix() inlinePrefix() inlineSuffix()" expressions="browser" />

### Using icons as affixes

You may place an icon before and after the input using the `prefixIcon()` and `suffixIcon()` methods:

```php
use Filament\Forms\Components\TextInput;
use Filament\Heroicon;

TextInput::make('domain')
    ->url()
    ->suffixIcon(Heroicon::GlobeAlt);
```

<DynamicSetting language="php" methods="prefixIcon() suffixIcon()" expressions="browser" />

Affix icons use the input's icon size and are decorative. If the icon conveys information, include it in the label, helper text or visible affix text.

#### Setting the affix icon's color

Affix icons are gray by default, but you may set a different color using the `prefixIconColor()` and `suffixIconColor()` methods:

```php
use Filament\Forms\Components\TextInput;
use Filament\Heroicon;

TextInput::make('domain')
    ->url()
    ->suffixIcon(Heroicon::CheckCircle)
    ->suffixIconColor('success');
```

<DynamicSetting language="php" methods="prefixIconColor() suffixIconColor()" expressions="browser" />

### Using actions as affixes

Prefix and suffix actions default to small icon buttons. Give each action an icon or choose another trigger. Pass an `ActionGroup` to show several actions in a menu.

Suffix actions appear in the order you add them, before the built-in password reveal, copy and number step buttons.

Use `prefixAction()` or `suffixAction()` to place an [action](../actions/overview) before or after the input. Each call adds another action. Use `prefixActions()` or `suffixActions()` to add several at once:

```php
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Heroicon;

TextInput::make('sku')
    ->suffixAction(
        Action::make('viewProducts')
            ->icon(Heroicon::MagnifyingGlass)
            ->url('/admin/products'),
    );
```

<DynamicSetting language="php" methods="prefixAction() suffixAction()" expressions="none" />

## Revealable password inputs

When using `password()`, you can also make the input `revealable()`, so that the user can see a plain text version of the password they're typing by clicking a button:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('password')
    ->password()
    ->revealable();
```

The browser receives the value even while it's masked, so don't fill existing passwords, and hash new ones in your submit handler or `submitUsing()`.

<DynamicSetting language="php" methods="revealable()" expressions="browser" />

## Allowing the text to be copied to the clipboard

You may make the text copyable, such that clicking on a button next to the input copies the text to the clipboard, and optionally specify a custom confirmation message and duration in milliseconds:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('api_key')
    ->label('API key')
    ->copyable(copyMessage: 'Copied!', copyMessageDuration: 1500);
```

The button copies the text in the input, without its affixes. A password must be revealed first.

<DynamicSetting language="php" methods="copyable()" expressions="browser" />

> [!WARNING]
> Copying only works in a secure context, such as HTTPS.

## Trimming whitespace

You can automatically trim whitespace from the beginning and end of the input value using the `trim()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('name')
    ->trim();
```

Trimming applies to validation and the submitted value, without changing the browser value.

<DynamicSetting language="php" methods="trim()" expressions="none" />

## Making the field read-only

Not to be confused with [disabling the field](overview#disabling-a-field), you may make the field "read-only" using the `readOnly()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('reference')
    ->readOnly();
```

A read-only field is still focusable and submitted, so the browser can change its value. Use [`submitted(false)`](overview#leaving-a-field-out-of-the-submission) to leave it out.

<DynamicSetting language="php" methods="readOnly()" expressions="browser" />

## Text input validation

As well as all rules listed in [validating fields](overview#validating-fields), there are additional rules that are specific to text inputs.

### Length validation

You may limit the length of the input by setting the `minLength()` and `maxLength()` methods. The maximum also stops the user typing past it:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('name')
    ->minLength(2)
    ->maxLength(255);
```

You can also specify the exact length of the input by setting the `length()`:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('code')
    ->length(8);
```

On a numeric or integer input, these count digits instead of characters.

<DynamicSetting language="php" methods="minLength() maxLength() length()" expressions="browser" />

### Size validation

You may validate the minimum and maximum value of a numeric input by setting the `minValue()` and `maxValue()` methods:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('quantity')
    ->integer()
    ->minValue(1)
    ->maxValue(100);
```

<DynamicSetting language="php" methods="minValue() maxValue()" expressions="browser" />

### Phone number validation

When using a `tel()` field, the value will be validated using `/^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\t\n\f\r .\/0-9]*$/D`.

If you wish to change that, then you can use the `telRegex()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('phone')
    ->tel()
    ->telRegex('/^\+[0-9]{8,15}$/D');
```

<DynamicSetting language="php" methods="telRegex()" expressions="none" />
