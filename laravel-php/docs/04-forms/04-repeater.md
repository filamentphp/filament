---
title: Repeater
---

## Introduction

The repeater component holds an ordered list of items with the same fields:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;

Repeater::make('members')
    ->schema([
        TextInput::make('name')
            ->required(),
        Select::make('role')
            ->options([
                'member' => 'Member',
                'administrator' => 'Administrator',
                'owner' => 'Owner',
            ])
            ->required(),
    ])
    ->columns(2);
```

Use [`columns()` and `gap()`](../schemas/layouts#grid-system) to arrange the fields inside each item. You can nest repeaters and place sections or custom components inside each item. Use a [repeatable entry](../infolists/repeatable-entry) to display a read-only list, including a [preview of the repeater](../infolists/repeatable-entry#previewing-a-repeater).

The form's `fillUsing()` loads a list of associative arrays, and its `submitUsing()` receives the items as a list in their current order. A repeater's own `fillUsing()` receives its raw value before items get keys, and its `submitUsing()` receives the ordered list after its fields' submission transformations.

A [hook](live-updates#running-a-hook-when-a-field-changes) may set the repeater's value to a list of item values, which get keys as a fill's do, such as `$set('members', [['name' => 'Ada Lovelace']])`. An associative array of item values keeps its keys, in its order.

### Choosing each item's fields

Pass a callback to `schema()` to choose fields from the current item's values. Make controlling fields live to show changes immediately:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;

Repeater::make('contacts')
    ->schema(static fn (Get $get): array => [
        TextInput::make('kind')
            ->default('person')
            ->live(),
        $get('kind') === 'company'
            ? TextInput::make('company_name')
                ->required()
            : TextInput::make('name')
                ->required(),
    ]);
```

In the callback, `$get` reads fields inside the current item and `$state` holds this repeater's items. Return a `Schema` to vary the columns or gap by item. Keep the callback read-only, since users choose the fields through browser state.

## Setting default items

The repeater starts with one empty item when the form has no value for it. To start with another number of empty items, pass it to `defaultItems()`:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->schema([
        // ...
    ])
    ->defaultItems(3);
```

<DynamicSetting language="php" methods="defaultItems()" expressions="none" />

You may pass the starting items to `default()` instead, such as `default([['name' => 'Dan Harrin']])`. Each item fills its fields' defaults for the values it doesn't set. `default()` and `defaultItems()` replace each other.

## Adding items

An action button is displayed below the repeater to allow the user to add a new item.

### Setting the add action button's label

The add button's label is "Add to" followed by the repeater's label. You may set another using the `addActionLabel()` method:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->schema([
        // ...
    ])
    ->addActionLabel('Add member');
```

<DynamicSetting language="php" methods="addActionLabel()" expressions="browser" />

### Aligning the add action button

By default, the add action is aligned in the center. You may adjust this using the `addActionAlignment()` method, passing an `Alignment` option of `Alignment::Start` or `Alignment::End`:

```php
use Filament\Alignment;
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->schema([
        // ...
    ])
    ->addActionAlignment(Alignment::Start);
```

<DynamicSetting language="php" methods="addActionAlignment()" expressions="browser" />

### Preventing the user from adding items

You may prevent the user from adding items through the built-in add action using the `addable(false)` method:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->schema([
        // ...
    ])
    ->addable(false);
```

<DynamicSetting language="php" methods="addable()" expressions="browser" />

`addable()`, `deletable()`, `cloneable()` and `reorderable()` control the repeater's buttons. To limit the number of submitted items, use [`minItems()` and `maxItems()`](#number-of-items-validation).

### Adding items between others

You may let the user add an item between two others using `addBetween()`, which shows a button between each pair of items. Its label is "Insert between" until you set another using `addBetweenActionLabel()`:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->schema([
        // ...
    ])
    ->addBetween()
    ->addBetweenActionLabel('Add a member here');
```

<DynamicSetting language="php" methods="addBetween() addBetweenActionLabel()" expressions="browser" />

Adding between items needs `addable()` too.

## Deleting items

An action button is displayed on each item to allow the user to delete it.

### Preventing the user from deleting items

You may prevent the user from deleting items from the repeater using the `deletable(false)` method:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->schema([
        // ...
    ])
    ->deletable(false);
```

<DynamicSetting language="php" methods="deletable()" expressions="browser" />

`deletable()` is evaluated for each item, so `$get()` reads that item's fields:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;

Repeater::make('members')
    ->schema([
        TextInput::make('name'),
        TextInput::make('role'),
    ])
    ->deletable(static fn (Get $get): bool => $get('role') !== 'owner');
```

## Reordering items

Each item has a handle to drag it to a new position, which also works with the keyboard. Each item also has move buttons for screen readers, which [reordering with buttons](#reordering-items-with-buttons) shows.

### Preventing the user from reordering items

You may prevent the user from reordering items from the repeater using the `reorderable(false)` method:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->schema([
        // ...
    ])
    ->reorderable(false);
```

<DynamicSetting language="php" methods="reorderable()" expressions="browser" />

### Reordering items with buttons

You may use `reorderableWithButtons()` to display move up and move down buttons:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->schema([
        // ...
    ])
    ->reorderableWithButtons();
```

<DynamicSetting language="php" methods="reorderableWithButtons()" expressions="browser" />

### Preventing reordering with drag and drop

You may use the `reorderableWithDragAndDrop(false)` method to prevent items from being ordered with drag and drop:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->schema([
        // ...
    ])
    ->reorderableWithDragAndDrop(false);
```

<DynamicSetting language="php" methods="reorderableWithDragAndDrop()" expressions="browser" />

This also removes the move buttons for screen readers, but not those from `reorderableWithButtons()`. To prevent all reordering, use `reorderable(false)`.

## Collapsing items

The repeater may be `collapsible()` to optionally hide content in long forms:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('qualifications')
    ->schema([
        // ...
    ])
    ->collapsible();
```

You may also collapse all items by default, which makes them collapsible too:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('qualifications')
    ->schema([
        // ...
    ])
    ->collapsed();
```

<DynamicSetting language="php" methods="collapsible() collapsed()" expressions="browser" />

Collapsed items are still validated and submitted.

## Cloning items

You may allow repeater items to be duplicated using the `cloneable()` method:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('qualifications')
    ->schema([
        // ...
    ])
    ->cloneable();
```

<DynamicSetting language="php" methods="cloneable()" expressions="browser" />

Like `deletable()`, `cloneable()` is evaluated for each item. Items of a [relationship](#integrating-with-an-eloquent-relationship) can't be cloned.

## Integrating with an Eloquent relationship

You may use the `relationship()` method to load and save the items through a `HasMany` relationship when the form uses [persistence](persistence#saving-owned-relationships). If you don't pass a relationship name, Filament uses the field name:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('comments')
    ->relationship()
    ->schema([
        // ...
    ]);
```

Permission to save the main record covers the relationship. Each item holds its record's key in `_record`, which is untrusted input, so Filament looks it up through the relationship.

> [!WARNING]
> Removing an existing item deletes its record when the form is saved. Submitting an empty list deletes all the relationship's records.

To customize how the related records are loaded and saved, pass a callback to `persistence`. It receives the default `ModelPersistence`, which you may modify or replace:

```php
use Filament\Forms\Components\Repeater;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\Operation;
use Illuminate\Http\Request;

Repeater::make('comments')
    ->relationship(persistence: static fn (ModelPersistence $persistence): ModelPersistence => $persistence
        ->authorizeUsing(static fn (Request $request, Operation $operation): bool => $operation !== Operation::Delete || $request->user()->can('delete-comments')))
    ->schema([
        // ...
    ]);
```

For manual forms, `recordIdentity()` carries each item's `_record` without loading or saving the relationship.

### Integrating with a `BelongsToMany` Eloquent relationship

The repeater saves its items to the related model, not to the pivot table, so it can't use a `BelongsToMany` relationship. To edit each row of a pivot table as an item, use a `HasMany` relationship to a pivot model, such as an `orderProducts()` relationship on an `Order` model.

The pivot model needs its own primary key column, such as `id`, and `$incrementing` set to `true`, so Filament can tell which rows to create, update and delete:

```php
use Illuminate\Database\Eloquent\Relations\Pivot;

class OrderProduct extends Pivot
{
    public $incrementing = true;
}
```

Then use that relationship with the repeater:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;

Repeater::make('orderProducts')
    ->relationship()
    ->schema([
        TextInput::make('product_id')
            ->integer()
            ->required(),
        TextInput::make('quantity')
            ->integer()
            ->required(),
    ]);
```

### Reordering items in a relationship

By default, relationship items can't be reordered, because the related model needs a column to store their order. To enable reordering, use the `orderColumn()` method, passing in the name of an integer column on your related model:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('comments')
    ->relationship()
    ->schema([
        // ...
    ])
    ->orderColumn('sort');
```

See [saving related row order](persistence#saving-related-row-order) for how positions are written.

When saving a relationship, Filament checks `deletable()` against each removed item's stored data. With an `orderColumn()`, it also rejects changes to the relative order of saved items when `reorderable()` returns `false`.

### Mutating related item data before filling the field

You may mutate the data for a related item before it is filled into the field using the `mutateDataBeforeFillUsing()` method. It receives the item's data in `$data` and returns the modified array:

```php
use Filament\Forms\Components\Repeater;
use Filament\Persistence\ModelPersistence;

Repeater::make('comments')
    ->relationship(persistence: static fn (ModelPersistence $persistence): ModelPersistence => $persistence
        ->mutateDataBeforeFillUsing(static function (array $data): array {
            $data['body'] = trim($data['body']);

            return $data;
        }))
    ->schema([
        // ...
    ]);
```

### Mutating related item data before creating

You may mutate the data for a new related item before it is created using the `mutateDataBeforeCreateUsing()` method. It receives the item's data in `$data` and returns the modified array:

```php
use Filament\Forms\Components\Repeater;
use Filament\Persistence\ModelPersistence;

Repeater::make('comments')
    ->relationship(persistence: static fn (ModelPersistence $persistence): ModelPersistence => $persistence
        ->mutateDataBeforeCreateUsing(static function (array $data): array {
            $data['body'] = 'New: ' . $data['body'];

            return $data;
        }))
    ->schema([
        // ...
    ]);
```

Only mapped attributes are written, so use [`value()`](persistence#mapping-allowed-attributes) for a server-controlled column, such as the current user's ID.

### Mutating related item data before saving

You may mutate the data for an existing related item before it is saved using the `mutateDataBeforeSaveUsing()` method. It receives the item's data in `$data` and returns the modified array:

```php
use Filament\Forms\Components\Repeater;
use Filament\Persistence\ModelPersistence;
use Illuminate\Support\Str;

Repeater::make('comments')
    ->relationship(persistence: static fn (ModelPersistence $persistence): ModelPersistence => $persistence
        ->mutateDataBeforeSaveUsing(static function (array $data): array {
            $data['body'] = Str::squish($data['body']);

            return $data;
        }))
    ->schema([
        // ...
    ]);
```

### Running code after creating a related item

You may run code after a new related item is created using the `afterCreate()` method. It receives the data that created the record in `$data` and the record in `$subject`:

```php
use App\Models\Comment;
use Filament\Forms\Components\Repeater;
use Filament\Persistence\ModelPersistence;

Repeater::make('comments')
    ->relationship(persistence: static fn (ModelPersistence $persistence): ModelPersistence => $persistence
        ->afterCreate(static function (array $data, Comment $subject): void {
            // ...
        }))
    ->schema([
        // ...
    ]);
```

`afterCreate()`, `afterUpdate()` and `afterDelete()` run once the save's transaction commits, like [`afterSave()`](persistence#continuing-after-a-save).

### Running code after updating a related item

You may run code after an existing related item is updated using the `afterUpdate()` method. It receives the data that updated the record in `$data` and the record in `$subject`:

```php
use App\Models\Comment;
use Filament\Forms\Components\Repeater;
use Filament\Persistence\ModelPersistence;

Repeater::make('comments')
    ->relationship(persistence: static fn (ModelPersistence $persistence): ModelPersistence => $persistence
        ->afterUpdate(static function (array $data, Comment $subject): void {
            // ...
        }))
    ->schema([
        // ...
    ]);
```

### Running code after deleting a related item

You may run code after a related item is deleted using the `afterDelete()` method. It receives the deleted record in `$subject`, whose attributes you can still read:

```php
use App\Models\Comment;
use Filament\Forms\Components\Repeater;
use Filament\Persistence\ModelPersistence;
use Illuminate\Support\Facades\Log;

Repeater::make('comments')
    ->relationship(persistence: static fn (ModelPersistence $persistence): ModelPersistence => $persistence
        ->afterDelete(static function (Comment $subject): void {
            Log::info('Deleted comment ' . $subject->getKey());
        }))
    ->schema([
        // ...
    ]);
```

### Modifying the related records query

You may limit which related records the repeater loads using the `modifyQueryUsing()` method. It receives the relationship query in `$query`:

```php
use Filament\Forms\Components\Repeater;
use Filament\Persistence\ModelPersistence;
use Illuminate\Database\Eloquent\Relations\HasMany;

Repeater::make('approvedComments')
    ->relationship('comments', persistence: static fn (ModelPersistence $persistence): ModelPersistence => $persistence
        ->modifyQueryUsing(static fn (HasMany $query) => $query->where('is_approved', true)))
    ->schema([
        // ...
    ]);
```

Records outside the query are never loaded, selected or deleted by the repeater.

### Modifying related records after retrieval

You may filter or modify the related records after they are retrieved using the `modifyRecordsUsing()` method. It receives a `Collection` of records in `$records` and returns the records to fill the repeater with:

```php
use Filament\Forms\Components\Repeater;
use Filament\Persistence\ModelPersistence;
use Illuminate\Database\Eloquent\Collection;

Repeater::make('comments')
    ->relationship(persistence: static fn (ModelPersistence $persistence): ModelPersistence => $persistence
        ->modifyRecordsUsing(static fn (Collection $records): Collection => $records->sortByDesc('is_pinned')))
    ->schema([
        // ...
    ]);
```

Saving only deletes removed items whose records this callback returns, so two repeaters can split one relationship between them.

## Grid layout

You may organize repeater items into columns by using the `grid()` method:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('qualifications')
    ->schema([
        // ...
    ])
    ->grid(2);
```

<DynamicSetting language="php" methods="grid()" expressions="none" />

This method accepts the same options as the [`columns()` method](../schemas/layouts#grid-system), so you may pass an array of breakpoints such as `['md' => 2, 'xl' => 3]`.

## Adding a label to repeater items based on their content

You may add a label for repeater items using the `itemLabel()` method. It is evaluated for each item, inside it, so `$get()` reads the item's fields:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;

Repeater::make('members')
    ->schema([
        TextInput::make('name')
            ->required()
            ->live(onBlur: true),
        // ...
    ])
    ->itemLabel(static fn (Get $get): ?string => $get('name'));
```

<DynamicSetting language="php" methods="itemLabel()" expressions="browser" />

Long labels are truncated to one line until you call `truncateItemLabel(false)`. To hide each item's header with its label and buttons, use `itemHeaders(false)`.

You may also show a label between items using `labelBetweenItems()`, such as `labelBetweenItems('or')`.

## Numbering repeater items

You can add the repeater item's number next to its label using the `itemNumbers()` method:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->schema([
        // ...
    ])
    ->itemNumbers();
```

<DynamicSetting language="php" methods="itemNumbers()" expressions="browser" />

## Simple repeaters with one field

You can use the `simple()` method to create a repeater with a single field, using a minimal design:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;

Repeater::make('invitations')
    ->simple(
        TextInput::make('email')
            ->email()
            ->required(),
    );
```

Simple repeaters fill and submit a flat list of values, such as `['dan@example.com', 'ryan@example.com']`. Inside an item, the value keeps the field's name, so `$get('email')` reads it and a hook sets the items as `[['email' => 'dan@example.com']]`.

`simple()` and `schema()` replace each other. A simple repeater can't use a relationship.

## Accessing parent field values

Inside an item, `$get()` and `$set()` are relative to that item. Use `../../` to reach fields beside the repeater, or `/` to start at the form root:

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;

TextInput::make('name')
    ->helperText(static fn (Get $get): string => 'Team: ' . ($get('../../team_name') ?? 'Untitled'));
```

`$get('')` returns the current item's data. Server callbacks see the repeater's value as an array keyed by item key, such as `abc` in `members.abc.name`, and browser expressions see its ordered list of keys.

Item keys identify items in the browser, not records, so never use them for authorization.

Any component inside an item can read the nearest repeater from `Context`. `getParentRepeater()` returns the repeater, `getParentRepeaterStatePath()` its state path, and `getParentRepeaterItemKey()` and `getParentRepeaterItemIndex()` the item that holds the component. Each returns `null` outside a repeater:

```php
use Filament\Context;
use Filament\Forms\Components\TextInput;

TextInput::make('name')
    ->helperText(static fn (Context $context): string => 'Member ' . ($context->getParentRepeaterItemIndex() + 1));
```

## Table repeaters

You can present repeater items in a table using the `table()` method. Pass one `TableColumn` per component in `schema()`, in the same order, including hidden components:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\TableColumn;

Repeater::make('members')
    ->table([
        TableColumn::make('Name')
            ->markAsRequired(),
        TableColumn::make('Role')
            ->width('12rem'),
    ])
    ->schema([
        TextInput::make('name')
            ->required(),
        Select::make('role')
            ->options([
                'member' => 'Member',
                'administrator' => 'Administrator',
                'owner' => 'Owner',
            ]),
    ]);
```

<DynamicSetting language="php" methods="table()" expressions="none" />

`markAsRequired()` marks the heading only, so use `required()` on the field to validate it. The [column settings](../infolists/repeatable-entry#displaying-items-in-a-table) are shared with repeatable entries. A section occupies one cell, and the repeater's own buttons don't need columns.

`simple()` and `table()` replace each other. `table(null)` returns to the default layout.

### Compact table repeaters

You can make table repeaters more compact by using the `compact()` method, to fit more data in a smaller space:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->table([
        // ...
    ])
    ->compact()
    ->schema([
        // ...
    ]);
```

<DynamicSetting language="php" methods="compact()" expressions="browser" />

## Repeater validation

As well as all rules listed on the [validation](validation) page, there are additional rules that are specific to repeaters.

### Number of items validation

You can validate the minimum and maximum number of items that you can have in a repeater by setting the `minItems()` and `maxItems()` methods:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->schema([
        // ...
    ])
    ->minItems(2)
    ->maxItems(5);
```

<DynamicSetting language="php" methods="minItems() maxItems()" expressions="browser" />

The add and clone buttons disappear once the repeater has `maxItems()` items.

To change their messages, pass the `min` and `max` keys to `validationMessages()`. `:min` and `:max` give the limit.

### Distinct state validation

You may use the `distinct()` method to validate that a field's state is unique across the repeater's items:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;

Repeater::make('members')
    ->schema([
        TextInput::make('email')
            ->distinct(),
        Select::make('roles')
            ->multiple()
            ->options([
                'admin' => 'Admin',
                'editor' => 'Editor',
            ])
            ->distinct(),
    ]);
```

<DynamicSetting language="php" methods="distinct()" expressions="server" />

How the field's state is compared depends on its type:

- A single value fails when another item has the same value, compared as text, or as numbers when both are numeric. Empty values are skipped.
- A list, such as a multiple select's, fails when it shares any value with another item's list.
- A boolean allows one item to be `true`. It fails with `distinct.only_one_must_be_selected` when several are, or, when the field is required, with `distinct.must_be_selected` when none is.

To change the messages, pass the `distinct`, `distinct.only_one_must_be_selected` and `distinct.must_be_selected` keys to `validationMessages()`.

#### Automatically fixing indistinct state

If you'd like a [select](select) to fix indistinct state automatically, you can use the `fixIndistinctState()` method:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;

Repeater::make('members')
    ->schema([
        Select::make('role')
            ->options([
                'owner' => 'Owner',
                'billing' => 'Billing contact',
            ])
            ->fixIndistinctState(),
    ]);
```

<DynamicSetting language="php" methods="fixIndistinctState()" expressions="none" />

When a user chooses an option in one item, Filament removes it from the same select in the repeater's other items. A single select there loses its value, and a multiple select loses that option. This method also enables `distinct()` and `live()` on the select.

#### Disabling options when they are already selected in another item

If you'd like to disable a [select](select)'s options when they are already selected in another item, you can use the `disableOptionsWhenSelectedInSiblingRepeaterItems()` method:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;

Repeater::make('members')
    ->schema([
        Select::make('role')
            ->options([
                'owner' => 'Owner',
                'billing' => 'Billing contact',
            ])
            ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
    ]);
```

An item's own choices stay enabled. This method also enables `distinct()` and `live()` on the select. To [disable more options](select#disabling-specific-options), chain `disableOptionWhen()`, and both conditions apply.

## Limiting item processing

Each repeater processes at most 100 items, and the form at most 500 items across all its repeaters. You may change a repeater's limit using `maxItemsForProcessing()`, and the form's using the form's method of the same name:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->schema([
        // ...
    ])
    ->maxItems(5)
    ->maxItemsForProcessing(25);
```

<DynamicSetting language="php" methods="maxItemsForProcessing()" expressions="none" />

A request with more items than a limit fails with a `422` response. The callback receives the request but not the form's state, so a browser can't choose its own limit. Use `maxItems()` for business rules.

## Editing items without a request

In a fixed form, the browser adds, inserts, clones, deletes and reorders items without a request. These edits follow the same [hook timing](live-updates#running-a-hook-when-a-field-changes) as other non-live changes, so call `live()` on the repeater if its `afterStateUpdated()` hook must run immediately.

Filament falls back to requests for a repeater when an edit depends on the server:

- A callback on `addable()`, `deletable()`, `cloneable()`, `reorderable()`, `itemLabel()` or `maxItems()`, a customized button or an extra item action sends every edit to the server. Use [expressions](../schemas/expressions) to keep these settings in the browser.
- A default callback or `fillUsing()` on a field inside the items makes adding request the server.
- A [custom field](custom-fields#supporting-local-repeater-edits) without reusable rendering, a server search, a relationship or `fillUsing()` on the repeater makes adding and cloning request the server.

The page sends an example item to the browser even when the repeater is empty, so don't put protected information in item defaults or options.

## Customizing the repeater item actions

This field uses action objects for customization of its buttons. Pass a function to an action registration method. It receives the `$action` object, which you can [customize](../actions/overview), and `$state` with the repeater's items. Item actions also read their item through `$get()`:

- `addAction()`
- `addBetweenAction()`
- `cloneAction()`
- `collapseAction()`
- `collapseAllAction()`
- `deleteAction()`
- `expandAction()`
- `expandAllAction()`
- `moveDownAction()`
- `moveUpAction()`
- `reorderAction()`

Here is an example of how you might customize an action:

```php
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->schema([
        // ...
    ])
    ->collapseAllAction(
        static fn (Action $action): Action => $action->label('Collapse all members'),
    );
```

Calling a method again replaces its callback, and passing `null` restores the default button.

### Confirming repeater actions with a modal

You can confirm actions with a modal by using the `requiresConfirmation()` method on the action object. You may use any [modal customization method](../actions/modals) to change its content:

```php
use Filament\Actions\Action;
use Filament\Schemas\Components\Modal;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Get;

Repeater::make('members')
    ->schema([
        // ...
    ])
    ->deleteAction(static fn (Action $action): Action => $action
        ->modal(Modal::make()
            ->heading(static fn (Get $get): string => 'Remove ' . $get('name') . '?')
            ->submitActionLabel('Remove member')));
```

Confirming removes the item from the form, and its related record is deleted only when the form is saved. Modal text is sent to the browser with the page, so don't put protected information in it.

The `collapseAction()`, `collapseAllAction()`, `expandAction()` and `expandAllAction()` methods don't support confirmation modals, as their buttons don't make a request. Completing a drag that changes the order runs `reorderAction()`, which does.

### Adding extra item actions to a repeater

You may add new [action buttons](../actions/overview) to the header of each repeater item by passing `Action` objects into `extraItemActions()`:

```php
use Filament\Actions\Action;
use Filament\Context;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;

Repeater::make('members')
    ->schema([
        TextInput::make('email')
            ->email()
            ->required(),
        // ...
    ])
    ->extraItemActions([
        Action::make('sendInvitation')
            ->action(static function (Context $context): void {
                $item = $context->getParentRepeaterItemState();

                Mail::raw('Join our team.', static fn (Message $message) => $message->to($item['email']));
            }),
    ]);
```

Each action runs in its item. `$context->getParentRepeaterItemState()` validates that item's fields and returns its submitted data. If the item isn't valid, the action stops and the errors show on the item's fields.

To read the item's submitted data without validating it, use `$context->getParentRepeaterItemStateSnapshot()`. To change the item's fields, use `$get()` and `$set()`, which are relative to the item.
