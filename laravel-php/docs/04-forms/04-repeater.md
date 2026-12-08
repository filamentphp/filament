# Repeater

## Introduction

A repeater holds an ordered list of items with the same fields. You can nest repeaters and place sections or custom components inside each item:

```php
use Filament\Laravel\Forms\Repeater;
use Filament\Laravel\Forms\Select;
use Filament\Laravel\Forms\TextInput;

Repeater::make('members')
    ->schema([
        TextInput::make('name')->required(),
        Select::make('role')
            ->options(['member' => 'Member', 'lead' => 'Team lead'])
            ->default('member'),
    ]);
```

Users can add, delete, duplicate and reorder items with buttons. The schema stays fixed; put a callback schema in a section inside the item when its fields depend on the current state. Table layouts, drag-and-drop ordering and record binding are not implemented in Laravel PHP yet.

## Filling and submitting items

The form's `fillUsing()` loads a list of associative arrays. Its `submitUsing()` receives the items as a list in their current order, without their browser item keys:

```php
use Filament\Laravel\Forms\Form;
use Filament\Laravel\Forms\Repeater;
use Filament\Laravel\Forms\TextInput;
use Illuminate\Http\Request;

Form::make('team')
    ->fillUsing(static fn (Request $request): array => $request->session()->get('team', [
        'members' => [['name' => 'Ada Lovelace']],
    ]))
    ->submitUsing(static fn (Request $request, array $data) => $request->session()->put('team', $data))
    ->schema([
        Repeater::make('members')
            ->schema([TextInput::make('name')->required()]),
    ]);
```

The repeater starts empty when no source exists. `default()` is not supported; supply items through `fillUsing()` instead. A repeater's `fillUsing()` receives its raw list or keyed array before keys are assigned, and its child fields fill from the transformed items. Its `submitUsing()` receives an ordered list after child omissions and submission transformations, including nested repeaters, have been applied.

Each working item has a key. A loaded list uses `0`, `1` and so on; newly added items get random keys. These keys identify UI items, not database records. Never use them as authorization or record ownership checks. Ordinary repeaters do not load or save relationships.

## Reading and changing item state

Inside an item, callback state paths are relative to that item. Use `../../` to reach fields beside the repeater, or `/` to start at the form root:

```php
use Filament\Laravel\Forms\Get;
use Filament\Laravel\Forms\TextInput;

TextInput::make('name')
    ->helperText(static fn (Get $get): string => 'Team: ' . ($get('../../team_name') ?? 'Untitled'));
```

For example, the `name` field in item `abc` of `members` has the full state path `members.abc.name`. Server callbacks see a repeater's value as an ordered associative array keyed by item key. Browser expressions see only its ordered list of keys, matching browser state, and cannot read server-hidden fields. [Field callbacks](01-overview.md#field-callbacks) provide `Get`, `Set`, `Context` and native Laravel dependency injection.

Hidden or disabled parent collections omit their descendants unless the parent opts into submission with `submittedWhenHidden()` or `submittedWhenDisabled()`. These opt-ins also apply to its descendants. `submitted(false)` still validates the descendants but omits the whole collection. Protected collections restore their server-owned subtree before submission; browser-added children cannot replace it. Hidden and disabled settings derived from editable state are still controlled by the user, so use server-owned data for access decisions.

## Setting the add button label

Use `addLabel()` for fixed text, a callback or an expression:

```php
use Filament\Laravel\Forms\Repeater;

Repeater::make('members')
    ->addLabel('Add member');
```

## Limiting processed items

Each repeater processes at most 100 items, and the form at most 500 items across all nested repeaters. Set `maxItems()` on a field or form to change these processing limits. Its callback receives the request and dependency injection but no form state, so a browser cannot choose its own limit:

```php
use Filament\Laravel\Forms\Repeater;

Repeater::make('members')
    ->maxItems(25);
```

Exceeding a limit in browser state returns HTTP 422 before expanding those items' schemas. Adding or duplicating past either the field or form limit changes nothing. Exceeding a limit in a server fill or hook is an application error. These limits bound processing; use native Laravel validation rules for business requirements such as a minimum item count.
