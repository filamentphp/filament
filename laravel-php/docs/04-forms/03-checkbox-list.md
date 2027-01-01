---
title: Checkbox list
---

## Introduction

A checkbox list lets the user choose several options from a list. Pass the values and their labels to `options()`:

```php
use Filament\Forms\Components\CheckboxList;

CheckboxList::make('technologies')
    ->options([
        'tailwind' => 'Tailwind CSS',
        'alpine' => 'Alpine.js',
        'laravel' => 'Laravel',
        'livewire' => 'Laravel Livewire',
    ]);
```

<DynamicSetting language="php" methods="options()" expressions="browser" />

The form submits a list of the checked options' values, or an empty list when nothing is checked. Option values must be nonempty strings once converted to text. You may also pass an [expression with `SelectOption` instances](select#changing-the-options-in-the-browser).

If you save the values in an Eloquent model, add an `array` [cast](https://laravel.com/docs/eloquent-mutators#array-and-json-casting) to the attribute:

```php
use Illuminate\Database\Eloquent\Model;

class App extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'technologies' => 'array',
        ];
    }
}
```

## Using typed values

As with [select fields](select#using-typed-values), use `SelectOption` instances in a fixed list or callback to submit numbers, booleans or backed enum cases. Before submission, validation rules, callbacks and expressions read each value as text.

Array keys and options from expressions submit strings unless you set an enum with `enum()`.

Checking **Normal** and **High** submits `[0, 1]`:

```php
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\SelectOption;

CheckboxList::make('priorities')
    ->options([
        SelectOption::make(0, 'Normal'),
        SelectOption::make(1, 'High'),
        SelectOption::make(2, 'Urgent'),
    ]);
```

## Setting option descriptions

Use `descriptions()` to show supporting text below each label. Use the same keys as in `options()`:

```php
use Filament\Forms\Components\CheckboxList;

CheckboxList::make('technologies')
    ->options([
        'tailwind' => 'Tailwind CSS',
        'alpine' => 'Alpine.js',
        'laravel' => 'Laravel',
        'livewire' => 'Laravel Livewire',
    ])
    ->descriptions([
        'tailwind' => 'A utility-first CSS framework.',
        'alpine' => 'A minimal framework for composing behavior in markup.',
        'laravel' => 'A web application framework for PHP.',
        'livewire' => 'A full-stack framework for Laravel.',
    ]);
```

<DynamicSetting language="php" methods="descriptions()" expressions="browser" />

Strings display as plain text. For formatted descriptions, pass an `HtmlString` or another `Htmlable`, as for [option labels](#using-html-in-option-labels). Escape user input with `e()` before including it in HTML.

## Using an enum for the options

Pass an [enum](select#using-an-enum-for-the-options) to `options()` to submit the checked cases. Implement `Filament\Contracts\HasLabel` to set the labels and `Filament\Contracts\HasDescription` to supply descriptions:

```php
use App\Enums\Status;
use Filament\Forms\Components\CheckboxList;

CheckboxList::make('statuses')
    ->options(Status::class);
```

To offer only some cases, pass a list of them to `options()`. Use `descriptions()` to supply your own descriptions instead.

When you build the field [from an attribute](../resources/attributes#building-components-from-attributes), it uses the attribute's options or infers enum choices from the bound subject's type. Settings on the component override them.

## Splitting options into columns

Use [`columns()`](../schemas/layouts#grid-system) with a fixed count or breakpoint map to arrange options in a responsive grid:

```php
use Filament\Forms\Components\CheckboxList;

CheckboxList::make('technologies')
    ->options([
        'tailwind' => 'Tailwind CSS',
        'alpine' => 'Alpine.js',
        'laravel' => 'Laravel',
        'livewire' => 'Laravel Livewire',
    ])
    ->columns(2);
```

### Setting the grid direction

By default, the options run down each column. Use `gridDirection(GridDirection::Row)` to list them across each row instead:

```php
use Filament\Forms\Components\CheckboxList;
use Filament\GridDirection;

CheckboxList::make('technologies')
    ->options([
        'tailwind' => 'Tailwind CSS',
        'alpine' => 'Alpine.js',
        'laravel' => 'Laravel',
        'livewire' => 'Laravel Livewire',
    ])
    ->columns(['md' => 2, 'xl' => 4])
    ->gridDirection(GridDirection::Row);
```

<DynamicSetting language="php" methods="gridDirection()" expressions="browser" />

## Searching options

Use `searchable()` to show a search input above the options. The browser filters the options by their label and description, ignoring case and accents:

```php
use Filament\Forms\Components\CheckboxList;

CheckboxList::make('technologies')
    ->options([
        'tailwind' => 'Tailwind CSS',
        'alpine' => 'Alpine.js',
        'laravel' => 'Laravel',
        'livewire' => 'Laravel Livewire',
    ])
    ->searchable();
```

<DynamicSetting language="php" methods="searchable()" expressions="browser" />

Checked options stay checked when the search hides them.

### Setting a custom search prompt

Use `searchPrompt()` to change the search input's placeholder, which also labels it for screen readers:

```php
use Filament\Forms\Components\CheckboxList;

CheckboxList::make('technologies')
    ->options([
        'tailwind' => 'Tailwind CSS',
        'alpine' => 'Alpine.js',
        'laravel' => 'Laravel',
        'livewire' => 'Laravel Livewire',
    ])
    ->searchable()
    ->searchPrompt('Search for a technology');
```

<DynamicSetting language="php" methods="searchPrompt()" expressions="browser" />

### Setting a custom no search results message

Use `noSearchResultsMessage()` to change the text shown when no option matches the search:

```php
use Filament\Forms\Components\CheckboxList;

CheckboxList::make('technologies')
    ->options([
        'tailwind' => 'Tailwind CSS',
        'alpine' => 'Alpine.js',
        'laravel' => 'Laravel',
        'livewire' => 'Laravel Livewire',
    ])
    ->searchable()
    ->noSearchResultsMessage('No technologies found.');
```

<DynamicSetting language="php" methods="noSearchResultsMessage()" expressions="browser" />

## Bulk toggling checkboxes

Use `bulkToggleable()` to add **Select all** and **Deselect all** buttons:

```php
use Filament\Forms\Components\CheckboxList;

CheckboxList::make('technologies')
    ->options([
        'tailwind' => 'Tailwind CSS',
        'alpine' => 'Alpine.js',
        'laravel' => 'Laravel',
        'livewire' => 'Laravel Livewire',
    ])
    ->bulkToggleable();
```

<DynamicSetting language="php" methods="bulkToggleable()" expressions="browser" />

The buttons change only the enabled options that the search shows, and each button hides when it would change nothing. Select all stops at [`maxItems()`](#number-of-checked-items-validation).

### Customizing the bulk toggle buttons

Use `selectAllAction()` or `deselectAllAction()` to customize a button. The callback receives the default `Action` and returns it:

```php
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;

CheckboxList::make('technologies')
    ->options([
        'tailwind' => 'Tailwind CSS',
        'alpine' => 'Alpine.js',
        'laravel' => 'Laravel',
        'livewire' => 'Laravel Livewire',
    ])
    ->bulkToggleable()
    ->selectAllAction(
        static fn (Action $action): Action => $action->label('Select all technologies'),
    );
```

As for [repeater buttons](repeater#customizing-the-repeater-item-actions), the callback may instead return another schema component to show in its place, or `null` to keep the default button. Calling a method again replaces its callback, and passing `null` restores the default button. The buttons check options in the browser without making a request, so they don't support confirmation modals.

## Disabling specific options

Use `disableOptionWhen()` to disable an option based on its `$value` or plain-text `$label`:

```php
use Filament\Forms\Components\CheckboxList;

CheckboxList::make('technologies')
    ->options([
        'tailwind' => 'Tailwind CSS',
        'alpine' => 'Alpine.js',
        'laravel' => 'Laravel',
        'livewire' => 'Laravel Livewire',
    ])
    ->disableOptionWhen(static fn (string $value): bool => $value === 'livewire');
```

<DynamicSetting language="php" methods="disableOptionWhen()" expressions="none" />

Pass `merge: true` to add another condition instead of replacing the previous one. You may also disable an option with `SelectOption::make('livewire', 'Laravel Livewire')->disabled()`. When a condition disables options, Filament evaluates option expressions on the server. Make any fields the options depend on [live](live-updates).

Filament validates each submitted value against the currently enabled options. Inside a callback, use `$component->getEnabledOptions($context)` to get their labels keyed by value:

```php
use Filament\Context;
use Filament\Forms\Components\CheckboxList;

CheckboxList::make('technologies')
    ->options(['laravel' => 'Laravel', 'livewire' => 'Laravel Livewire'])
    ->helperText(static fn (CheckboxList $component, Context $context): string => count($component->getEnabledOptions($context)) . ' technologies available.');
```

## Using HTML in option labels

Strings display as plain text. Pass an `HtmlString` or another `Htmlable` to format an option:

```php
use Filament\Forms\Components\CheckboxList;
use Illuminate\Support\HtmlString;

CheckboxList::make('technologies')
    ->options([
        'tailwind' => new HtmlString('<span class="text-blue-500">Tailwind CSS</span>'),
        'laravel' => new HtmlString('<strong>Laravel</strong>'),
    ]);
```

Filament keeps inline formatting and CSS classes but removes links. Escape user input with `e()` before including it in HTML. Search, screen readers and `disableOptionWhen()` use the text without markup.

## Integrating with an Eloquent relationship

Use `relationship()` to load and save the options of a `BelongsToMany` relationship on the form's [subject](subjects). The `titleAttribute` supplies each option's label:

```php
use App\Models\Role;
use Filament\Forms\Components\CheckboxList;
use Illuminate\Support\Facades\Gate;

CheckboxList::make('roles')
    ->relationship(titleAttribute: 'name')
    ->authorizeOptionUsing(static fn (Role $record): bool => Gate::allows('assign', $record));
```

The model method must declare its relationship return type. If you omit `name`, Filament uses the field name. `authorizeOptionUsing()` is required. Return `true` or an allowed authorization response for each record the user may choose. Filament lists only the records the user may choose and checks them again when saving.

With [model persistence](persistence), Filament loads the checked records and saves the links when creating or updating the parent. Filament only changes links within the query that the user may manage, so links the user can't see stay unchanged. Use `submitted(false)` to leave the relationship unchanged.

The list shows up to 100 records. If the user may choose more, Filament disables the list and explains why. Saving other changes leaves all links and their pivot data untouched.

You may use callbacks for `name` and `titleAttribute`. Only return trusted relationship and column names, never raw form values.

### Customizing the relationship query

Use `modifyQueryUsing` to filter or order the options:

```php
use App\Models\Role;
use Filament\Forms\Components\CheckboxList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

CheckboxList::make('roles')
    ->relationship(
        name: 'roles',
        titleAttribute: 'name',
        modifyQueryUsing: static fn (Builder $query) => $query->where('active', true)->orderBy('name'),
    )
    ->authorizeOptionUsing(static fn (Role $record): bool => Gate::allows('assign', $record));
```

### Customizing the relationship option labels

Use `getOptionLabelFromRecordUsing()` to build each label from the related record. You may then omit `titleAttribute`:

```php
use App\Models\Role;
use Filament\Forms\Components\CheckboxList;
use Illuminate\Support\Facades\Gate;

CheckboxList::make('roles')
    ->relationship(name: 'roles')
    ->authorizeOptionUsing(static fn (Role $record): bool => Gate::allows('assign', $record))
    ->getOptionLabelFromRecordUsing(static fn (Role $record): string => ucfirst($record->name));
```

### Customizing the relationship option descriptions

Use `getOptionDescriptionFromRecordUsing()` to show a description from each related record below its label:

```php
use App\Models\Role;
use Filament\Forms\Components\CheckboxList;
use Illuminate\Support\Facades\Gate;

CheckboxList::make('roles')
    ->relationship(titleAttribute: 'name')
    ->authorizeOptionUsing(static fn (Role $record): bool => Gate::allows('assign', $record))
    ->getOptionDescriptionFromRecordUsing(static fn (Role $record): string => $record->description);
```

`descriptions()` overrides these descriptions.

### Saving pivot data to the relationship

Use `pivotData()` to set extra columns on each checked link, including existing links:

```php
use App\Models\User;
use Filament\Forms\Components\CheckboxList;
use Illuminate\Support\Facades\Gate;

CheckboxList::make('members')
    ->relationship(titleAttribute: 'name')
    ->authorizeOptionUsing(static fn (User $record): bool => Gate::allows('invite', $record))
    ->pivotData(['role' => 'editor']);
```

<DynamicSetting language="php" methods="pivotData()" expressions="none" />

If your relationship allows several pivot values, group the alternatives in a `wherePivot()` closure. Filament rejects ungrouped `orWherePivot()` conditions because they can affect links on another parent.

To store the checked values in one column of a link instead, build the field with [`fromPivotAttribute()`](../actions/relationships#creating-with-pivot-attributes) in a related create or edit action. The relationship's pivot model must cast that column to `array`.

## Preventing duplicate choices in a repeater

Use [`disableOptionsWhenSelectedInSiblingRepeaterItems()`](repeater#disabling-options-when-they-are-already-selected-in-another-item) to disable options checked in other items. To clear the previous choice instead, use [`fixIndistinctState()`](repeater#automatically-fixing-indistinct-state). Both methods enable `distinct()` and `live()`.

```php
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;

Repeater::make('teams')
    ->schema([
        CheckboxList::make('members')
            ->options(['ada' => 'Ada', 'grace' => 'Grace', 'linus' => 'Linus'])
            ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
    ]);
```

## Checkbox list validation

As well as all rules listed on the [forms](overview#validating-fields) page, there are additional rules that are specific to checkbox lists.

### Valid options validation

Filament always validates that each checked value is one of the enabled options, and rejects repeated values.

### Number of checked items validation

Use `minItems()` and `maxItems()` to validate how many options the user checks:

```php
use Filament\Forms\Components\CheckboxList;

CheckboxList::make('technologies')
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

Once the user checks `maxItems()` options, the others can't be checked.
