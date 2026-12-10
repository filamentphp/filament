---
title: Select
---

## Introduction

A select lets the user choose from a list of options. Pass a value-to-label array to `options()`:

```php
use Filament\Forms\Components\Select;

Select::make('status')
    ->options(['draft' => 'Draft', 'review' => 'In review']);
```

The form submits the value as a string, or `null` when nothing is chosen. It rejects any value that is not among the current enabled options. See [forms](01-overview.md) for labels, validation, filling, submitting and callbacks.

## Disabling an option

Use a list of `SelectOption` instances when you need to disable individual options. The form also rejects disabled options on submission. If several options share a value, the first enabled option supplies its label:

```php
use Filament\Forms\Components\Select;
use Filament\Forms\SelectOption;

Select::make('status')
    ->options([
        SelectOption::make('draft', 'Draft'),
        SelectOption::make('published', 'Published')->disabled(),
    ]);
```

## Working out the options from the form's state

<DynamicSetting language="php" methods="options()" expressions="browser" />

Use `Get` in a callback to read another field in the same scope:

```php
use Filament\Forms\Components\Select;
use Filament\Forms\Get;

Select::make('city')
    ->options(static fn (Get $get): array => match ($get('country')) {
        'fr' => ['paris' => 'Paris', 'lyon' => 'Lyon'],
        'gb' => ['london' => 'London', 'edinburgh' => 'Edinburgh'],
        default => [],
    });
```

Make the fields the callback reads `live()` so the options follow changes. When the new options no longer include the chosen value, the browser clears it.

The form's state comes from the browser unvalidated. Authorize the user through the request before using that state to query records; another editable field is not an authorization boundary.

For a few fixed lists, an [expression](../03-schemas/02-expressions.md) changes the options locally without a live request. Expression branches must contain lists of `SelectOption` instances, which serialize to the shared option format, rather than value-to-label arrays:

```php
use Filament\Expression;
use Filament\Forms\Components\Select;
use Filament\Forms\SelectOption;

Select::make('city')
    ->options(Expression::when(
        Expression::state('country')->is('fr'),
        then: [SelectOption::make('paris', 'Paris')],
        otherwise: [SelectOption::make('london', 'London')],
    ));
```

Every branch reaches the browser. Do not include options the user must not see in an expression.

## Searching the options

`searchable()` lets the user filter the loaded options by typing:

```php
use Filament\Forms\Components\Select;

Select::make('country')
    ->options(['fr' => 'France', 'gb' => 'United Kingdom', 'us' => 'United States'])
    ->searchable();
```

### Searching the server

Use `searchUsing()` to load matching options as the user types. Its `$search` argument is injected separately from the form's state. You must also provide `optionLabelUsing()` to label and validate chosen values, including values loaded by the form:

```php
use Filament\Forms\Components\Select;

$people = ['1' => 'Ada Lovelace', '2' => 'Alan Turing'];

Select::make('owner')
    ->searchUsing(static fn (string $search): array => array_filter(
        $people,
        static fn (string $name): bool => str_contains(strtolower($name), strtolower($search)),
    ))
    ->optionLabelUsing(static fn (string $value): ?string => $people[$value] ?? null);
```

The label callback receives the chosen string as `$value`. Return `null` for an invalid or unauthorized value. This callback is the remote select's membership validation: it must accept only values that the search can return to this user, using the same authorization scope. Both callbacks can inject the request, `Context`, `Get` and application services. Writes to the state during searches and label lookups do not update the form.

<DynamicSetting language="php" methods="searchUsing() optionLabelUsing()" expressions="none" />

The search text and form state come from the browser unvalidated. Apply authorization and bound your database query in the application; Filament does not add a result limit to the search callback. Remote selects always allow searching, ignore `options()` and send no initial options. They look up at most 100 unique chosen labels per render. A remote multiple select rejects more than 100 values or repeated values before running label callbacks, and stops at the first invalid value.

## Choosing several options

`multiple()` changes the value to a list of strings. A filled `null` holds no options and submits an empty list:

```php
use Filament\Forms\Components\Select;

Select::make('topics')
    ->multiple()
    ->options(['guides' => 'Guides', 'news' => 'News', 'releases' => 'Releases']);
```

<DynamicSetting language="php" methods="multiple() searchable()" expressions="browser" />

A filled number or boolean becomes text; filled lists remove duplicate values. A single value becomes a one-item list for a multiple select, and a list keeps its first item for a single select. Browser submissions must already have the correct shape: numbers, objects, duplicate values and nested lists are rejected rather than silently converted.

## Setting the default value

Use `default('draft')` to choose a value when the form has none. Multiple selects start empty, ignore default callbacks and expressions, and cannot have a nonempty fixed default. Fill the form to supply initial multiple values.

<DynamicSetting language="php" methods="default()" expressions="server" />

## Setting a placeholder

`placeholder('Choose a country')` shows text when nothing is chosen. Empty text or `null` removes it.

<DynamicSetting language="php" methods="placeholder()" expressions="browser" />

For a single select, this text appears in the select button. For a multiple select, it appears in the inline input only while no options are chosen and the input is empty. It does not set the placeholder of a single select's separate search input; use [`searchPlaceholder()`](#customizing-the-messages) for that.

## Clearing the value

The user can clear a single select back to nothing chosen with the button beside its value. You may remove the button using `clearable(false)`:

```php
use Filament\Forms\Components\Select;

Select::make('status')
    ->options(['draft' => 'Draft', 'published' => 'Published'])
    ->clearable(false);
```

Clearing is separate from [`required()`](01-overview.md#configuring-fields): a required select that the user clears fails validation when the form submits. A multiple select ignores `clearable()`, since each chosen option has its own remove button.

<DynamicSetting language="php" methods="clearable()" expressions="browser" />

## Customizing the messages

You may replace the select's messages and search input placeholder, such as to translate them:

```php
use Filament\Forms\Components\Select;

Select::make('status')
    ->noOptionsMessage('No statuses yet.')
    ->noSearchResultsMessage('No matching statuses.')
    ->searchPrompt('Start typing a status.')
    ->searchingMessage('Looking for statuses…')
    ->searchFailedMessage("The statuses didn't load.")
    ->searchPlaceholder('Find a status');
```

Messages appear in the open options panel, outside the input. Each setting describes a different state:

| Method | When the text appears | Default |
| --- | --- | --- |
| `noOptionsMessage()` | A local select has no options and no search text. | `No options available.` |
| `noSearchResultsMessage()` | A nonempty search has no matching options, for either local or server search. | `No options match your search.` |
| `searchPrompt()` | A select that searches the server has an empty search input, both before typing and after clearing the search. | `Start typing to search.` |
| `searchingMessage()` | A server search is loading. | `Searching…` |
| `searchFailedMessage()` | A server search failed. | `The search failed. Try again.` |
| `searchResultsMessage()` | A server search has results; the status announces their count. See [counting search results](#counting-search-results). | `1 result` or `:count results` |

The search prompt is a panel message for both single and multiple selects. It is independent of whether an option is chosen. An empty search does not call the server; clearing the search removes the previous results and restores the prompt without clearing the chosen value.

`searchPlaceholder()` instead sets the hint inside a single select's empty search input, which appears in its open panel when local or server search is enabled. It defaults to `Search…` and disappears as the user types. A remote single select can show this placeholder and the search prompt at the same time. A local select does not use `searchPrompt()`.

<DynamicSetting language="php" methods="noOptionsMessage() noSearchResultsMessage() searchPrompt() searchingMessage() searchFailedMessage() searchPlaceholder()" expressions="browser" />

You may also replace the accessible labels of the search field, of the button that removes a chosen option from a multiple select, and of the clear button. `:label` is the field's label, or the option's in `removeOptionActionLabel()`:

```php
use Filament\Forms\Components\Select;

Select::make('status')
    ->searchable()
    ->searchInputLabel('Find :label')
    ->clearActionLabel('Empty :label');
```

`searchPlaceholder()` and `searchInputLabel()` apply only to a single select. A multiple select searches in its inline input beside the chosen options, uses the field's label as its accessible name, and uses [`placeholder()`](#setting-a-placeholder) when no options are chosen. It ignores `searchPlaceholder()` and `searchInputLabel()`. Use `removeOptionActionLabel()` to label its remove buttons:

```php
use Filament\Forms\Components\Select;

Select::make('tags')
    ->multiple()
    ->removeOptionActionLabel('Drop :label');
```

<DynamicSetting language="php" methods="searchInputLabel() clearActionLabel() removeOptionActionLabel()" expressions="browser" />

Empty text or `null` restores the English fallback for messages, the search placeholder and accessible labels. This differs from `placeholder()`, where empty text or `null` removes the hint.

### Counting search results

A select that searches the server announces a positive result count. `searchResultsMessage()` takes translated forms for the language's Unicode cardinal plural categories (`zero`, `one`, `two`, `few`, `many` and `other`), with `:count` as the localized number. Include `other` in every nonempty map:

```php
use Filament\Forms\Components\Select;

Select::make('owner')
    ->searchResultsMessage([
        'locale' => 'pl',
        'one' => ':count wynik',
        'few' => ':count wyniki',
        'many' => ':count wyników',
        'other' => ':count wyniku',
    ]);
```

The optional `locale` entry names the language of these forms, including when your translator falls back to another language. Without it, or when it is empty, the browser uses `<html lang>`, then `en` if the page has no language. Use tags such as `en-GB`; PHP-style `en_GB` is also accepted. Invalid or unsupported locales use `other` and unformatted digits rather than the browser's default language.

<DynamicSetting language="php" methods="searchResultsMessage()" expressions="browser" />

The browser selects a form using [`Intl.PluralRules`](https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Intl/PluralRules) and formats `:count` with `Intl.NumberFormat`. The category names describe grammar, not exact values: French puts 0 in `one`, while Chinese uses only `other`. Empty searches show `noSearchResultsMessage()`, not the `zero` form.

Use Laravel's translation helpers to retrieve the text. Store the map, including its own `locale`, in a PHP language file so that Laravel's fallback lookup preserves the message's language:

```php
// lang/en/select.php
return [
    'empty' => 'No options available.',
    'results' => ['locale' => 'en', 'one' => ':count result', 'other' => ':count results'],
];
```

```php
use Filament\Forms\Components\Select;

Select::make('owner')
    ->noOptionsMessage(fn () => __('select.empty'))
    ->searchResultsMessage(fn () => trans('select.results'));
```

`__()` and `trans()` resolve your application's translations; Filament only selects a form and substitutes the browser's count. `trans_choice()` needs a count on the server and returns one string, so it cannot supply this map. Laravel's pipe-separated plural strings and interval rules are not converted to category maps. Ensure the key exists: Laravel returns the key itself for a missing translation.

The panel rejects a fixed map with an unknown key, or a nonempty map without `other`, when it registers. Maps returned by callbacks or expressions should also include `other`; if neither the chosen category nor `other` is available, the browser uses the English fallback with English number formatting and plural rules.

Empty scalar text, an empty map or `null` keeps the English fallback. A selected plural form set to `''` stays empty; it does not fall through to `other` or English.
