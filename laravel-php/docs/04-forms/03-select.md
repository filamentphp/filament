---
title: Select
---

## Introduction

A select lets the user choose from a list of options. Pass a value-to-label array to `options()`:

```php
use Filament\Laravel\Forms\Select;

Select::make('status')
    ->options(['draft' => 'Draft', 'review' => 'In review']);
```

The form submits the value as a string, or `null` when nothing is chosen. It rejects any value that is not among the current enabled options. See [forms](01-overview.md) for labels, validation, filling, submitting and callbacks.

## Disabling an option

Use a list of `SelectOption` instances when you need to disable individual options. The form also rejects disabled options on submission. If several options share a value, the first enabled option supplies its label:

```php
use Filament\Laravel\Forms\Select;
use Filament\Laravel\Forms\SelectOption;

Select::make('status')
    ->options([
        SelectOption::make('draft', 'Draft'),
        SelectOption::make('published', 'Published')->disabled(),
    ]);
```

## Working out the options from the form's state

`options()` also accepts a callback with [injected arguments](01-overview.md#field-callbacks). Use `Get` to read another field in the same scope:

```php
use Filament\Laravel\Forms\Get;
use Filament\Laravel\Forms\Select;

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
use Filament\Laravel\Expression;
use Filament\Laravel\Forms\Select;
use Filament\Laravel\Forms\SelectOption;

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
use Filament\Laravel\Forms\Select;

Select::make('country')
    ->options(['fr' => 'France', 'gb' => 'United Kingdom', 'us' => 'United States'])
    ->searchable();
```

### Searching the server

Use `searchUsing()` to load matching options as the user types. Its `$search` argument is injected separately from the form's state. You must also provide `optionLabelUsing()` to label and validate chosen values, including values loaded by the form:

```php
use Filament\Laravel\Forms\Select;

$people = ['1' => 'Ada Lovelace', '2' => 'Alan Turing'];

Select::make('owner')
    ->searchUsing(static fn (string $search): array => array_filter(
        $people,
        static fn (string $name): bool => str_contains(strtolower($name), strtolower($search)),
    ))
    ->optionLabelUsing(static fn (string $value): ?string => $people[$value] ?? null);
```

The label callback receives the chosen string as `$value`. Return `null` for an invalid or unauthorized value. This callback is the remote select's membership validation: it must accept only values that the search can return to this user, using the same authorization scope. Both callbacks can inject the request, `Context`, `Get` and application services. Writes to the state during searches and label lookups do not update the form.

The search text and form state come from the browser unvalidated. Apply authorization and bound your database query in the application; Filament does not add a result limit to the search callback. Remote selects always allow searching, ignore `options()` and send no initial options. They look up at most 100 unique chosen labels per render. A remote multiple select rejects more than 100 values or repeated values before running label callbacks, and stops at the first invalid value.

## Choosing several options

`multiple()` changes the value to a list of strings. A filled `null` holds no options and submits an empty list:

```php
use Filament\Laravel\Forms\Select;

Select::make('topics')
    ->multiple()
    ->options(['guides' => 'Guides', 'news' => 'News', 'releases' => 'Releases']);
```

`multiple()` and `searchable()` accept a boolean, callback or expression. A filled number or boolean becomes text; filled lists remove duplicate values. A single value becomes a one-item list for a multiple select, and a list keeps its first item for a single select. Browser submissions must already have the correct shape: numbers, objects, duplicate values and nested lists are rejected rather than silently converted.

## Setting the default value

Use `default('draft')` to choose a value when the form has none. It also accepts a callback or expression. Multiple selects start empty, ignore default callbacks and cannot have a nonempty fixed default. Fill the form to supply initial multiple values.

## Setting a placeholder

`placeholder('Choose a country')` shows text when nothing is chosen. It accepts a fixed string, callback or expression. Empty text or `null` removes it.
