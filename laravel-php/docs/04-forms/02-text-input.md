---
title: Text input
---

## Introduction

The text input allows you to interact with a string. It submits `null` when empty:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('site_name');
```

See [forms](01-overview.md) for filling, submitting, visibility, labels and callbacks.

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

Email and HTTP/HTTPS URLs use Laravel's native validation rules. [Numeric and integer inputs](#accepting-numbers) hold a number instead of text.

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

Switching between text and numbers converts the existing value. Invalid decimal text stays editable.

## Setting the HTML input mode

You may set the [`inputmode` attribute](https://developer.mozilla.org/en-US/docs/Web/HTML/Element/input#inputmode) of the input using the `inputMode()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('verification_code')
    ->inputMode('numeric');
```

Without one, numeric and integer inputs choose a number keyboard that suits their step and minimum value.

<DynamicSetting language="php" methods="inputMode()" expressions="browser" />

## Accepting numbers

`numeric()` accepts only numbers and `integer()` only whole numbers:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('quantity')
    ->integer();
```

A numeric input submits its number as decimal text, such as `'19.99'`. Store it in a `decimal` column or pass it to a decimal library. An integer input submits an `int`. Either submits `null` when empty. A filled number or decimal text, such as `'19.90'`, becomes the number the input holds; other values stay as they are and fail validation.

The browser holds the value as a JavaScript number. Filament rejects a numeric value whose shortest decimal representation has more than 15 significant digits and an integer beyond ±9007199254740991, so don't use a numeric input when you need arbitrary-precision decimal text. A numeric value submits as the shortest text that reads back as its number, so `19.90` submits `'19.9'`.

These checks use Laravel's translated `numeric`, `integer`, `between`, `min`, `max` and `multiple_of` messages, and [`validationMessages()`](01-overview.md#adding-validation-rules) replaces them by those rule names. Two messages are in English only: `significant_digits` for too many digits, with `:max`, and the step message when `minValue()` isn't 0, "The :attribute field must be :min plus a multiple of :value.", which `multiple_of` replaces too.

## Setting the numeric step

You may set the step of a numeric or integer input using the `step()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('price')
    ->numeric()
    ->minValue(0)
    ->step(0.01);
```

With a step, the input has buttons and arrow keys that step the value up and down, a typed number snaps to the nearest step when the user leaves the input, and Filament validates that the value lands on a step, counted from `minValue()`, or from 0 without one. Without a step, a numeric input accepts any decimal and has no step buttons, and an integer input steps by `1`. `'any'`, `null` or a step that isn't positive removes it.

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

You may suggest values as the user types using the `datalist()` method. An empty array or `null` suggests nothing:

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

Suggestions don't limit the value: the user can still type anything, and Filament doesn't validate the value against them. Use a [select](03-select.md) if the value must be one of a list. The whole list is sent to the browser, so only include values the user may see.

Browsers decide how suggestions look and which of them match, and password inputs show none. Some screen reader and browser pairs, such as NVDA with Firefox, don't announce them, so use a placeholder or helper text to tell users what to type.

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

You may show text while the input is empty using the `placeholder()` method. Empty text or `null` removes it:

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

## Revealable password inputs

When using `password()`, you can also make the input `revealable()`, so that the user can see a plain text version of the password they're typing by clicking a button:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('password')
    ->password()
    ->revealable();
```

Masking doesn't protect a value sent to the browser: leave existing passwords out of the fill and hash new ones in your submit handler or with the field's `submitUsing()`.

<DynamicSetting language="php" methods="revealable()" expressions="browser" />

## Allowing the text to be copied to the clipboard

You may make the text copyable, such that clicking on a button next to the input copies the text to the clipboard, and optionally specify a custom confirmation message and duration in milliseconds:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('api_key')
    ->label('API key')
    ->copyable(copyMessage: 'Copied!', copyMessageDuration: 1500);
```

The message defaults to "Copied" and shows for 2000 milliseconds, and is announced to assistive technology. The button copies the displayed text, including unsaved edits, without the prefix or suffix. Disabled inputs can't be copied, and a password must be revealed first. Each `copyable()` call replaces all three settings, including omitted defaults.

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

Not to be confused with [disabling the field](01-overview.md#disabling-a-field), you may make the field "read-only" using the `readOnly()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('reference')
    ->readOnly();
```

A read-only field is still focusable and can be copied, has no disabled styling, and is still submitted, so the browser can change its value. Use [`submitted(false)`](01-overview.md#leaving-a-field-out-of-the-submission) to leave it out.

<DynamicSetting language="php" methods="readOnly()" expressions="browser" />

## Text input validation

As well as all rules listed in [validating fields](01-overview.md#validating-fields), there are additional rules that are specific to text inputs.

### Length validation

You may limit the length of the input by setting the `minLength()` and `maxLength()` methods. They're validated when the form submits, and the maximum also stops the user typing past it:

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

On a numeric or integer input, these count digits instead of characters. `null` removes a limit.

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

On an integer input, or a numeric input with a step, the step buttons stop at them, and a typed number outside them moves to the nearest one when the user leaves the input. `null` removes a limit.

<DynamicSetting language="php" methods="minValue() maxValue()" expressions="browser" />

### Phone number validation

When using a `tel()` field, the value will be validated using `/^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\t\n\f\r .\/0-9]*$/D`. This checks syntax, not whether the number exists.

If you wish to change that, then you can use the `telRegex()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('phone')
    ->tel()
    ->telRegex('/^\+[0-9]{8,15}$/D');
```

<DynamicSetting language="php" methods="telRegex()" expressions="none" />
