---
title: Select
---

## Introduction

The select component allows you to select from a list of predefined options:

```php
use Filament\Forms\Components\Select;

Select::make('status')
    ->options([
        'draft' => 'Draft',
        'reviewing' => 'Reviewing',
        'published' => 'Published',
    ]);
```

<DynamicSetting language="php" methods="options()" expressions="browser" />

The form submits the chosen value as a string, or `null` when nothing is chosen.

## Searching options

You may enable a search input to allow easier access to many options, using the `searchable()` method:

```php
use App\Models\User;
use Filament\Forms\Components\Select;

Select::make('author_id')
    ->label('Author')
    ->options(User::query()->pluck('name', 'id'))
    ->searchable();
```

<DynamicSetting language="php" methods="searchable()" expressions="browser" />

By default, search matches option labels, ignoring case and accents. Use `searchValues()` to match option values too, or `searchLabels(false)` to match only values:

```php
use Filament\Forms\Components\Select;

Select::make('currency')
    ->options(['usd' => 'US dollar', 'eur' => 'Euro'])
    ->searchable()
    ->searchValues();
```

<DynamicSetting language="php" methods="searchLabels() searchValues()" expressions="browser" />

### Returning custom search results

If you have lots of options and want to populate them from a database search, use `getSearchResultsUsing()` and `getOptionLabelsUsing()` instead of `options()`. Both are required, and together they make the select searchable.

`getSearchResultsUsing()` receives the user's `$search` and returns matching options. `getOptionLabelsUsing()` receives the chosen `$values` as a list of strings and returns their labels, for a single select as well as a multiple one:

```php
use App\Models\User;
use Filament\Forms\Components\Select;

Select::make('author_id')
    ->getSearchResultsUsing(fn (string $search): array => User::query()
        ->where('name', 'like', "%{$search}%")
        ->limit(50)
        ->pluck('name', 'id')
        ->all())
    ->getOptionLabelsUsing(fn (array $values): array => User::query()
        ->whereKey($values)
        ->pluck('name', 'id')
        ->all());
```

<DynamicSetting language="php" methods="getSearchResultsUsing() getOptionLabelsUsing()" expressions="none" />

Filament rejects a submitted value whose label `getOptionLabelsUsing()` doesn't return, so return only the options the user may choose. It may return `SelectOption` instances that are [disabled](#disabling-specific-options). Apply the same authorization to both queries. A select that searches the server accepts at most 100 values.

To show a list before the user types, such as the newest records, also pass `options()`. Search results replace it while the search input has text.

### Setting a custom no search results message

You may change the message shown when no options match the search, using the `noSearchResultsMessage()` method:

```php
use Filament\Forms\Components\Select;

Select::make('author_id')
    ->searchable()
    ->noSearchResultsMessage('No authors found.');
```

### Setting a custom no options message

You may change the message shown when the select has no options, using the `noOptionsMessage()` method:

```php
use Filament\Forms\Components\Select;

Select::make('author_id')
    ->noOptionsMessage('No authors available.');
```

### Setting a custom search prompt

You may change the message shown before the user types into a select that searches the server and has no initial options, using the `searchPrompt()` method:

```php
use Filament\Forms\Components\Select;

Select::make('author_id')
    ->searchPrompt('Search authors by their name');
```

### Setting a custom searching message

You may change the message shown while search results load, using the `searchingMessage()` method:

```php
use Filament\Forms\Components\Select;

Select::make('author_id')
    ->searchingMessage('Searching authors...');
```

<DynamicSetting language="php" methods="noSearchResultsMessage() noOptionsMessage() searchPrompt() searchingMessage()" expressions="browser" />

### Tweaking the search debounce

By default, Filament waits 1000 milliseconds (1 second) after the user stops typing before it searches the server. You can change this using the `searchDebounce()` method:

```php
use Filament\Forms\Components\Select;

Select::make('author_id')
    ->getSearchResultsUsing(fn (string $search): array => [/* ... */])
    ->getOptionLabelsUsing(fn (array $values): array => [/* ... */])
    ->searchDebounce(500);
```

<DynamicSetting language="php" methods="searchDebounce()" expressions="none" />

## Multi-select

The `multiple()` method on the `Select` component allows you to select multiple values from the list of options:

```php
use Filament\Forms\Components\Select;

Select::make('technologies')
    ->multiple()
    ->options([
        'tailwind' => 'Tailwind CSS',
        'alpine' => 'Alpine.js',
        'laravel' => 'Laravel',
        'livewire' => 'Laravel Livewire',
    ]);
```

<DynamicSetting language="php" methods="multiple()" expressions="browser" />

The form submits the chosen values as a list of strings, or an empty list when nothing is chosen.

## Grouping options

You can group options together under a label, to organize them better. To do this, pass an array of groups to `options()`. The keys of the array are used as group labels, and the values are arrays of options in that group:

```php
use Filament\Forms\Components\Select;

Select::make('status')
    ->searchable()
    ->options([
        'In Process' => [
            'draft' => 'Draft',
            'reviewing' => 'Reviewing',
        ],
        'Reviewed' => [
            'published' => 'Published',
            'rejected' => 'Rejected',
        ],
    ]);
```

When you use `SelectOption` instances, such as in an [expression](#changing-the-options-in-the-browser), use `SelectOption::group()`:

```php
use Filament\Forms\Components\Select;
use Filament\Forms\SelectOption;

Select::make('status')
    ->options([
        SelectOption::group('In Process', [
            SelectOption::make('draft', 'Draft'),
            SelectOption::make('reviewing', 'Reviewing'),
        ]),
    ]);
```

## Using an enum for the options

You may pass an enum class to `options()`. Each case becomes an option, labelled by `getLabel()` when the enum implements the `Filament\Contracts\HasLabel` interface, or by the case's name otherwise:

```php
use App\Enums\Status;
use Filament\Forms\Components\Select;

Select::make('status')
    ->options(Status::class);
```

The form submits the case's value as a string. To offer only some cases while rejecting any value that isn't a case, pass the enum to `enum()` and the cases you want to `options()`:

```php
use App\Enums\Status;
use Filament\Forms\Components\Select;

Select::make('status')
    ->enum(Status::class)
    ->options([
        Status::Draft->value => 'Draft',
        Status::Reviewing->value => 'Reviewing',
    ]);
```

## Changing the options based on other fields

Use `Get` in an `options()` callback to read another field, and make that field [live](live-updates):

```php
use Filament\Forms\Components\Select;
use Filament\Forms\Get;

Select::make('city')
    ->options(fn (Get $get): array => match ($get('country')) {
        'fr' => ['paris' => 'Paris', 'lyon' => 'Lyon'],
        'gb' => ['london' => 'London', 'edinburgh' => 'Edinburgh'],
        default => [],
    });
```

When the options change, the select drops chosen values that aren't among them.

### Changing the options in the browser

An [expression](../schemas/expressions) changes the options without a request. Its branches are lists of `SelectOption` instances:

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

Every branch reaches the browser, so don't put options the user mustn't see in an expression.

## Wrap or truncate option labels

Labels that exceed the width of the select wrap onto multiple lines by default. Alternatively, you may choose to truncate overflowing labels:

```php
use Filament\Forms\Components\Select;

Select::make('truncate')
    ->wrapOptionLabels(false);
```

<DynamicSetting language="php" methods="wrapOptionLabels()" expressions="browser" />

## Disable placeholder selection

You can prevent the user from clearing a single select back to nothing chosen using the `selectablePlaceholder(false)` method:

```php
use Filament\Forms\Components\Select;

Select::make('status')
    ->options([
        'draft' => 'Draft',
        'reviewing' => 'Reviewing',
        'published' => 'Published',
    ])
    ->default('draft')
    ->selectablePlaceholder(false);
```

<DynamicSetting language="php" methods="selectablePlaceholder()" expressions="browser" />

## Setting a placeholder

By default, a select shows "Select an option" when nothing is chosen. You may change this text using the `placeholder()` method:

```php
use Filament\Forms\Components\Select;

Select::make('status')
    ->placeholder('Choose a status');
```

<DynamicSetting language="php" methods="placeholder()" expressions="browser" />

## Disabling specific options

You can disable specific options using the `disableOptionWhen()` method. It accepts a closure, in which you can check if the option with a specific `$value` should be disabled:

```php
use Filament\Forms\Components\Select;

Select::make('status')
    ->options([
        'draft' => 'Draft',
        'reviewing' => 'Reviewing',
        'published' => 'Published',
    ])
    ->default('draft')
    ->disableOptionWhen(fn (string $value): bool => $value === 'published');
```

<DynamicSetting language="php" methods="disableOptionWhen()" expressions="none" />

The callback also receives the option's `$label`. A disabled option shows but can't be chosen, and the form rejects it. You may also disable an option with `SelectOption::make('published', 'Published')->disabled()`.

## Adding affix text aside the field

You may place text before and after the select using the `prefix()` and `suffix()` methods:

```php
use Filament\Forms\Components\Select;

Select::make('domain')
    ->options([
        'example' => 'example',
        'filamentphp' => 'filamentphp',
    ])
    ->prefix('https://')
    ->suffix('.com');
```

<DynamicSetting language="php" methods="prefix() suffix()" expressions="browser" />

Pass `true` as the second argument, or use `inlinePrefix()` and `inlineSuffix()`, to show an affix inside the select without a divider.

### Using icons as affixes

You may place an icon before and after the select using the `prefixIcon()` and `suffixIcon()` methods:

```php
use Filament\Forms\Components\Select;
use Filament\Heroicon;

Select::make('domain')
    ->options([
        'example.com' => 'example.com',
        'filamentphp.com' => 'filamentphp.com',
    ])
    ->suffixIcon(Heroicon::GlobeAlt);
```

<DynamicSetting language="php" methods="prefixIcon() suffixIcon()" expressions="browser" />

Affix icons use the input's icon size and are decorative. If the icon conveys information, include it in the label, helper text or visible affix text.

#### Setting the affix icon's color

Affix icons are gray by default, but you may set a different color using the `prefixIconColor()` and `suffixIconColor()` methods:

```php
use Filament\Forms\Components\Select;
use Filament\Heroicon;

Select::make('domain')
    ->options([
        'example.com' => 'example.com',
        'filamentphp.com' => 'filamentphp.com',
    ])
    ->suffixIcon(Heroicon::CheckCircle)
    ->suffixIconColor('success');
```

<DynamicSetting language="php" methods="prefixIconColor() suffixIconColor()" expressions="browser" />

### Using actions as affixes

Prefix and suffix actions default to small icon buttons. Give each action an icon or choose another trigger. Pass an `ActionGroup` to show several actions in a menu.

Use `prefixAction()` or `suffixAction()` to place an [action](../actions/overview) before or after the select. Each call adds another action. Use `prefixActions()` or `suffixActions()` to add several at once:

```php
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Heroicon;

Select::make('category_id')
    ->suffixAction(
        Action::make('createCategory')
            ->icon(Heroicon::Plus)
            ->url('/admin/categories/create'),
    );
```

<DynamicSetting language="php" methods="prefixAction() suffixAction()" expressions="none" />

## Limiting the number of options

You can limit the number of options that are displayed in a searchable select or multi-select using the `optionsLimit()` method. The default is 50:

```php
use Filament\Forms\Components\Select;

Select::make('author_id')
    ->searchable()
    ->optionsLimit(20);
```

<DynamicSetting language="php" methods="optionsLimit()" expressions="browser" />

## Select validation

As well as all rules listed on the [forms](overview#validating-fields) page, there are additional rules that are specific to selects.

### Valid options validation

Filament always validates that the chosen value is one of the enabled options. For a select that [searches the server](#returning-custom-search-results), it asks `getOptionLabelsUsing()` for the chosen values again on submission.

### Number of selected items validation

You can validate the minimum and maximum number of items that you can select in a [multi-select](#multi-select) by setting the `minItems()` and `maxItems()` methods:

```php
use Filament\Forms\Components\Select;

Select::make('technologies')
    ->multiple()
    ->options([
        'tailwind' => 'Tailwind CSS',
        'alpine' => 'Alpine.js',
        'laravel' => 'Laravel',
        'livewire' => 'Laravel Livewire',
    ])
    ->minItems(1)
    ->maxItems(3);
```

<DynamicSetting language="php" methods="minItems() maxItems()" expressions="browser" />

Once the user chooses `maxItems()` options, the others can't be chosen, and the list shows "Only :count can be selected." You may change that text using `maxItemsMessage()`, in which `:count` is the maximum.

<DynamicSetting language="php" methods="maxItemsMessage()" expressions="browser" />
