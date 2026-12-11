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

The form submits the chosen value, or `null` when nothing is chosen. It rejects any value that is not among the current enabled options. See [forms](01-overview.md) for labels, validation, filling, submitting and callbacks.

## Using typed values

An option's value may be a string, an integer, a float, a boolean or a backed enum case. The browser holds each value as text, and the form submits the chosen option's own value:

```php
use Filament\Forms\Components\Select;
use Filament\Forms\SelectOption;

Select::make('priority')
    ->options([
        SelectOption::make(1, 'Low'),
        SelectOption::make(2, 'High'),
    ]);
```

### Using an enum

Pass a backed enum class to list every case, or a list of cases to show some of them. Implement `Filament\Contracts\HasLabel` for the labels; otherwise each case's name is its label. The form submits the chosen case:

```php
use Filament\Contracts\HasLabel;
use Filament\Forms\Components\Select;

enum OrderStatus: string implements HasLabel
{
    case Pending = 'pending';
    case Shipped = 'shipped';

    public function getLabel(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Shipped => 'Shipped',
        };
    }
}

Select::make('status')
    ->options(OrderStatus::class);
```

### Choosing yes or no

Use `boolean()` to offer `true` and `false` with your own labels. The form submits a boolean, or `null` when nothing is chosen, so `false` stays distinct from no answer:

```php
use Filament\Forms\Components\Select;

Select::make('is_public')
    ->boolean('Public', 'Private')
    ->placeholder('Choose visibility');
```

`boolean()` replaces the options, like `options()`. Options returned by an [expression](../03-schemas/02-expressions.md) submit their text.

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

To apply one rule across the list, use `disableOptionWhen()`. It receives the option's string `$value` and `$label`, alongside the usual [injected arguments](01-overview.md#field-callbacks):

<DynamicSetting language="php" methods="disableOptionWhen()" expressions="none" />

```php
use Filament\Forms\Components\Select;
use Filament\Forms\Get;

Select::make('status')
    ->options(['draft' => 'Draft', 'published' => 'Published'])
    ->disableOptionWhen(static fn (Get $get, string $value): bool =>
        $value === 'published' && $get('reviewed') !== 'yes');
```

The predicate adds to explicit disabled flags; it cannot re-enable an explicitly disabled option. Explicit flags skip the predicate. Calling `disableOptionWhen()` again replaces the previous predicate; pass `null` to remove it. It applies to fixed, callback and expression options, remote search results, and resolved remote selections. Each call receives isolated state, so writes do not affect other options or the form.

Make each field it reads `live()`. While a predicate is configured, an options expression resolves only on the server, so its dependencies also need live requests. The server checks eligibility again on submission with the current scope. A selected option that becomes disabled keeps its label and value so the user can clear or remove it, but cannot be submitted. Another editable field is not an authorization boundary; use the request's authenticated user and authorized records for access decisions.

This callback avoids constructing `SelectOption` objects in application code solely to set flags. Filament still normalizes and serializes each option; it does not remove per-option memory or callback work. Keep expensive queries outside the per-option predicate.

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

Use `searchOptionsUsing()` to load matching options as the user types. Its `$search` argument is injected separately from the form's state. You must also provide `resolveOptionsUsing()` to return canonical options for chosen IDs, including values loaded by the form:

```php
use Filament\Forms\Components\Select;

$people = ['1' => 'Ada Lovelace', '2' => 'Alan Turing'];

Select::make('owner')
    ->searchOptionsUsing(static fn (string $search): array => array_filter(
        $people,
        static fn (string $name): bool => str_contains(strtolower($name), strtolower($search)),
    ))
    ->resolveOptionsUsing(static fn (array $values): array => array_intersect_key($people, array_fill_keys($values, true)));
```

The resolver receives a list of exact string IDs as `$values`, even for a single select. Return a value-to-label array, `SelectOption` instances, or option records, using the same authorization scope as the search. Include explicit disabled flags where applicable, and omit unknown or unauthorized IDs. The resolver runs once per nonempty batch, allowing one scoped database query. An empty selection needs no lookup. It runs again on submission; Filament does not reuse an earlier search or render result for validation.

<DynamicSetting language="php" methods="searchOptionsUsing() resolveOptionsUsing()" expressions="none" />

Return options in any order: Filament matches exact returned IDs and preserves selected order. `"01"` is distinct from `"1"`. Unrequested results are ignored, identical duplicate results coalesce, and conflicting labels or disabled flags for the same ID raise an error. Missing results retain the selected state with a raw-ID display fallback during hydration, but fail submission. Disabled results retain their labels and fail submission too. Callback errors propagate rather than being treated as missing results.

Both callbacks can inject the request, `Context`, `Get` and application services. Source and predicate writes are isolated from each other and the form. The search text and form state come from the browser unvalidated. Apply authorization and bound your database query in the application; Filament does not add a result limit to the search callback. Remote selects always allow searching, ignore `options()` and send no initial options. They resolve at most 100 unique chosen IDs per render. Submission rejects wrong shapes, repeated IDs and more than 100 remote values before calling the resolver. Search-result flags alone cannot validate a forged submission: the resolver must return the canonical eligibility, or use `disableOptionWhen()` for the shared rule.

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

The browser selects a form using [`Intl.PluralRules`](https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Intl/PluralRules) and formats `:count` with `Intl.NumberFormat`. The category names describe grammar, not exact values: French puts 0 in `one`, while Chinese uses only `other`. Searches with no matching options show `noSearchResultsMessage()`, not the `zero` form.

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
