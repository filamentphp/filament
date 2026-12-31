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

[Numeric and integer inputs](#accepting-numbers) hold a number instead of text unless you configure a [mask](#input-masking), [stripping or trimming](#stripping-characters).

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

A numeric value may have up to 15 significant digits and an integer may be up to ±9007199254740991. Trailing zeros are dropped, so `19.90` submits `'19.9'`.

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

Filament validates that the value lands on a step, counted from `minValue()` or 0. A step that isn't positive, `'any'` or `null` removes it.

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

Use `copyable()` to add a button next to the input that copies its text to the clipboard. You may customize the confirmation message using the `copyMessage` argument:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('api_key')
    ->label('API key')
    ->copyable(copyMessage: 'Copied!');
```

The button copies the text in the input, without its affixes. A password must be revealed first.

<DynamicSetting language="php" methods="copyable()" expressions="browser" />

> [!WARNING]
> Copying only works in a secure context, such as HTTPS.

## Input masking

You may use the `mask()` method to format the text as the user types:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('birthday')
    ->mask('99/99/9999')
    ->placeholder('MM/DD/YYYY');
```

In a pattern, `9` takes a digit, `a` takes a letter in any alphabet and `*` takes either. Other characters are added as the user reaches them, and characters that don't fit are dropped.

<DynamicSetting language="php" methods="mask()" expressions="browser" />

A closure returns a pattern, a `Mask` or `null` for no mask, and an expression returns a pattern.

The input holds the formatted text, such as `(555) 123-4567`, which is the field's [`$rawState`](overview#changing-a-fields-submitted-value). Use [`stripCharacters()`](#stripping-characters) to remove the mask's characters, so validation and your submit handler receive `5551234567`:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('phone')
    ->tel()
    ->mask('(999) 999-9999')
    ->stripCharacters(['(', ')', ' ', '-'])
    ->length(10);
```

The mask only guides typing, so the server validates whatever the browser submits with the field's rules. A value you fill shows formatted when formatting drops none of its characters, and is submitted unchanged until the user edits it.

### Using a dynamic mask

To change the pattern as the user types, [register a dynamic mask](../../../ui/docs/04-custom-fields.md#registering-dynamic-masks) in your frontend and pass its name to `Mask::make()`:

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TextInput\Mask;

TextInput::make('card_number')
    ->mask(Mask::make('cardNumber'))
    ->stripCharacters(' ');
```

You may pass JSON values to the registered mask using `arguments()`, such as `Mask::make('cardNumber')->arguments(['issuer' => 'amex'])`.

### Masking amounts

`Mask::money()` groups thousands and limits the decimals as the user types. On a numeric input, strip the thousands separator so the server can read the number:

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TextInput\Mask;

TextInput::make('amount')
    ->numeric()
    ->mask(Mask::money())
    ->stripCharacters(',');
```

`Mask::money()` accepts a `decimalSeparator` (`.` by default), a `thousandsSeparator` (`,`, or `.` when the decimal separator is `,`) and a `precision` (2 decimals by default).

A masked numeric input shows a text box instead of step buttons. Use a text input for a `,` decimal separator, because a numeric input can't read `1234,56`.

## Stripping characters

You may use `stripCharacters()` to remove a string or an array of strings before validation. For example, `$1,200` submits as `'1200'`:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('amount')
    ->numeric()
    ->stripCharacters(['$', ','])
    ->trim();
```

Filament removes each literal string in order. Pass `null` to stop stripping characters.

<DynamicSetting language="php" methods="stripCharacters()" expressions="none" />

## Trimming whitespace

You can automatically trim whitespace from the beginning and end of the input value using the `trim()` method:

```php
use Filament\Forms\Components\TextInput;

TextInput::make('name')
    ->trim();
```

Filament strips characters, then trims whitespace, then validates the result. Empty text becomes `null`. Neither setting changes what you type, and both are off by default, including on passwords. Pass `false` to turn trimming off.

Filament reads form state from the JSON request body, so Laravel's `TrimStrings` and `ConvertEmptyStringsToNull` middleware don't change it. A field's [`$rawState`](overview#changing-a-fields-submitted-value) holds the value before field cleanup, including changes made by hooks.

With either setting, numeric inputs use a text box instead of step buttons so you can enter formatted amounts. The server cleans the text before parsing the number and checking the step, range and precision.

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

You may limit the length of the input by setting the `minLength()` and `maxLength()` methods:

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

Use a positive integer, or `null` to remove a limit. Text lengths count Unicode code points: `🙂` and `é` each count as one, while `e` followed by a combining accent counts as two. The browser limits typing and pasting unless you configure stripping or trimming, in which case the server checks the cleaned text.

On a numeric or integer input, the converted number must contain only digits, without a minus sign or decimal point. Use a text input for codes where leading zeros matter.

You can [customize the messages](validation#validation-messages) with `min`, `max` and `size` for text or `min_digits`, `max_digits` and `digits` for numbers.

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

Pass a delimited PHP regular expression, or `null` to restore the default. An invalid pattern raises a configuration error at registration or when the callback runs. Use the `regex` key in `validationMessages()` to change the message for a number that doesn't match.

<DynamicSetting language="php" methods="telRegex()" expressions="none" />
