---
title: Repeater
---

## Introduction

A repeater holds an ordered list of items with the same fields. You can nest repeaters and place sections or custom components inside each item:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;

Repeater::make('members')
    ->columns(2)
    ->schema([
        TextInput::make('name')
            ->required(),
        Select::make('role')
            ->options(['member' => 'Member', 'lead' => 'Team lead'])
            ->default('member'),
    ]);
```

Use [`columns()` and `gap()`](../03-schemas/01-overview.md#setting-columns) to arrange the fields inside each item, not the list of items.

Users can add, delete, duplicate and reorder items with buttons. Drag-and-drop ordering is not implemented yet. Use a [repeatable entry](../05-infolists/02-repeatable-entry.md) to display a read-only list, grid or table, including a [preview of the repeater](../05-infolists/02-repeatable-entry.md#previewing-a-repeater).

## Editing items without a request

In a fixed form like the example above, Filament sends the item layout and defaults with the page so the browser can add, insert, duplicate, delete and reorder items without a request. This also works with nested repeaters, `simple()`, fixed tables, sections, text inputs, selects and matching `fromState()` previews. You can use browser [expressions](../03-schemas/05-expressions.md) for settings such as labels, select options and per-item buttons. The initial page includes an example of each item even when the repeater starts empty, so keep defaults and options suitable for the browser.

Local edits follow the same [hook timing](05-live-updates.md#running-a-hook-when-a-field-changes) as other non-live changes. `afterStateUpdated()` waits for the next live update, writing method or submission. Call `live()` on the repeater itself if its buttons should make a request immediately. A live field inside an item doesn't make the repeater live.

Filament checks what each edit needs. An unrelated field with a label callback, a disabled input or a server search doesn't prevent local edits. The form's `fillUsing()` and `submitUsing()` can still load and save the data.

- Adding or inserting needs a reusable item and fixed defaults. A default callback, default expression or `fillUsing()` on a scalar field makes these operations request the server for that list. Adding a parent with an empty nested list doesn't need the child fields' defaults.
- Duplicating needs a reusable item but copies the current values. A server search, a [custom field](06-custom-fields.md#supporting-local-repeater-edits) without reusable rendering, a record identity or `fillUsing()` on the repeater prevents the browser from creating rows in that branch. Record-backed rows can't be duplicated.
- Deleting and reordering can reuse existing rows, even when adding requires a request. A callback controlling any item operation, such as `addable()` or `deletable()`, sends every list edit in that branch to the server. Even a move can change which row you may delete. Customized buttons and protected state can also require a request for every edit.

A branch includes the outer repeater and its nested lists. If any item needs the server to render it, the browser won't create or duplicate rows anywhere in that branch. Other repeaters can still use their own templates.

If Filament can't determine the [item limits](#limiting-processed-items), field paths or affected previews in advance, it uses requests for the whole form. Examples include dynamic child schemas, overlapping paths and previews the browser can't rebuild. Validation and saving still run on the server.

## Choosing each item's fields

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

In the `schema()` callback, `$get` reads fields inside the current item, while `$state` holds this repeater's items. In a nested repeater, `$state` contains only the items under the current parent. While Filament loads a relationship, it calls the schema to decide which attributes to load. At that point `$state` can be empty or contain only the rows loaded so far. Use `$subject` to read the current record.

Use `../../` to read fields beside the repeater, or `/` for the form root. Inject `Context` to read `getItemKey()` and `getItemIndex()`: the key follows the item through reordering, while the zero-based index reflects its current position. These selectors are untrusted, not record identities or authorization checks.

Return a `Schema` to vary the columns or gap by item. Each `schema()` call replaces the previous schema. A setting on the repeater overrides the matching setting for every item.

A newly appearing field uses its default if it has no value to fill. In a [relationship repeater](08-persistence.md#mapping-allowed-attributes), Filament checks the selected record's stored attribute first. Existing fields keep their values. Removed fields leave state, validation and submission. Callbacks do not run during startup checks; duplicate keys and overlapping field paths fail when the schema resolves. Keep callbacks read-only and authorize from the request or server-owned data, since users can select branches through browser state.

## Filling and submitting items

The form's `fillUsing()` loads a list of associative arrays. Its `submitUsing()` receives the items as a list in their current order, without their browser item keys:

```php
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Illuminate\Http\Request;

Form::make('team')
    ->fillUsing(static fn (Request $request): array => $request->session()->get('team', [
        'members' => [['name' => 'Ada Lovelace']],
    ]))
    ->schema([
        Repeater::make('members')
            ->schema([
                TextInput::make('name')
                    ->required(),
            ]),
    ])
    ->submitUsing(static fn (Request $request, array $data) => $request->session()->put('team', $data));
```

The repeater starts empty when no source exists. `default()` is not supported; supply items through `fillUsing()` instead. A repeater's `fillUsing()` receives its raw list or keyed array before keys are assigned, and its child fields fill from the transformed items. Its `submitUsing()` receives an ordered list after child omissions and submission transformations, including nested repeaters, have been applied.

Each working item has a key. A loaded list uses `0`, `1` and so on; newly added items get random keys. These keys identify UI items, not database records. Never use them as authorization or record ownership checks. Ordinary repeaters do not load or save relationships.

[File uploads inside a repeater](10-file-upload.md#storing-files-inside-a-repeater) store each item's files through that item's field, even after reordering, before Filament turns keyed items into a list.

## Repeating one field

When each item holds just one value, such as an email address to invite, pass that field to `simple()` instead of a schema. The repeater shows each field beside its item's buttons where space allows, without the field's label, and its value is a flat list of the field's values:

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

The form's `fillUsing()` loads a list of values, such as `['dan@example.com', 'ryan@example.com']`, and its `submitUsing()` receives one. Each item still has a browser key and holds its value under the field's name, so validation errors show at `invitations.<item key>.email`, and callbacks inside an item read it with `$context->get('email')`. A hook that sets the items sets them that way too, such as `[['email' => 'dan@example.com']]`. The field may be a repeater with `simple()` too, for a list of lists, or a custom field.

When throwing a [validation exception from the form's submit handler](01-overview.md#submitting-a-form), use `invitations.0` for the first email. Omit the field name because the submitted list contains the email addresses directly. For nested lists, use a zero-based index at each level.

Calling `simple()` replaces the `schema()`, and calling `schema()` replaces `simple()`. A simple repeater can't [edit related records](#editing-related-records), as their items need more than one value.

Nested simple repeaters keep the same unframed layout. Use an ordinary outer repeater if users need visually distinct groups.

## Editing items in a table

Pass one `TableColumn` per immediate component in `schema()` in the same order, including hidden components and actions you add to the schema. A section occupies one cell regardless of how many fields it contains. The repeater's own buttons don't need columns, even when you customize them:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\TableColumn;

Repeater::make('members')
    ->table([
        TableColumn::make('Member')
            ->markAsRequired(),
        TableColumn::make('Role')
            ->width('12rem'),
    ])
    ->schema([
        TextInput::make('name')
            ->label('Member')
            ->required(),
        Select::make('role')
            ->options(['member' => 'Member', 'lead' => 'Team lead']),
    ]);
```

`markAsRequired()` marks the heading only. Use `required()` on the field to enforce validation. Keep meaningful field labels for the stacked layout in narrow containers. The [column settings](../05-infolists/02-repeatable-entry.md#displaying-items-in-a-table) are shared with repeatable entries.

<DynamicSetting language="php" methods="table() markAsRequired()" expressions="none" />

The `table()` callback resolves once per rendered repeater, not per row. `$state` holds the repeater's items. Filament checks fixed columns and schemas at startup. If a callback builds the repeater, Filament checks the counts when rendering, after filling values and defaults. A fixed item schema must match the headings even when the repeater is empty. For a `schema()` callback, each rendered row must match.

`simple()` replaces the table and schema. Passing nonempty columns or a callback to `table()` after `simple()` keeps the field but switches back to items containing named values, even if the callback returns no columns. `table(null)` and `table([])` clear the table without changing the current item shape.

## Reading and changing item state

Inside an item, callback state paths are relative to that item. Use `../../` to reach fields beside the repeater, or `/` to start at the form root:

```php
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;

TextInput::make('name')
    ->helperText(static fn (Get $get): string => 'Team: ' . ($get('../../team_name') ?? 'Untitled'));
```

For example, the `name` field in item `abc` of `members` has the full state path `members.abc.name`. Server callbacks see a repeater's value as an ordered associative array keyed by item key. Browser expressions see only its ordered list of keys, matching browser state, and cannot read server-hidden fields. [Field callbacks](01-overview.md#field-callbacks) provide `Get`, `Set`, `Context` and native Laravel dependency injection.

Hidden or disabled parent collections omit their descendants unless the parent opts into submission with `submittedWhenHidden()` or `submittedWhenDisabled()`. These opt-ins also apply to its descendants. `submitted(false)` still validates the descendants but omits the whole collection. Protected collections restore their server-owned subtree before submission; browser-added children cannot replace it. Hidden and disabled settings derived from editable state are still controlled by the user, so use server-owned data for access decisions.

### Finding the parent repeater

Any component inside an item can read the nearest repeater around it from `Context`. `getParentRepeater()` returns the repeater, `getParentRepeaterStatePath()` its absolute state path, and `getParentRepeaterItemKey()` and `getParentRepeaterItemIndex()` the item that holds the component. Each returns `null` outside a repeater:

```php
use Filament\Context;
use Filament\Forms\Components\TextInput;

TextInput::make('name')
    ->helperText(static fn (Context $context): string => 'Member ' . ($context->getParentRepeaterItemIndex() + 1) . ' of ' . count($context->get('/' . $context->getParentRepeaterStatePath()) ?? []));
```

## Editing related records

Configure `relationship()` when a repeater edits an owned collection with [persistence](08-persistence.md#saving-owned-relationships):

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;

Repeater::make('comments')
    ->relationship()
    ->schema([
        TextInput::make('body')
            ->required(),
    ]);
```

The relationship name defaults to the field name. Pass `relationship('comments')` explicitly when the field uses a different name. You can pass optional persistence customization by name with `relationship(persistence: $persistence)`.

The repeater preserves an item's `_record` selector through filling, reordering, validation and submission. It remains separate from the browser item key. Existing items retain selectors and new items submit `null`. Duplication is disabled, and direct duplicate requests return 403.

If a hook switches an item to a different record, replace the whole item. Changing only `_record` leaves the item's other values in form state and can save them to the wrong record.

Relationship configuration enables identity automatically. The form must opt into persistence to load and save the collection. Permission to persist the main record covers its configured owned relationships; an optional related `ModelPersistence` object can add checks or customize saving, but cannot bypass a denied main-record write. No Laravel relationship policy runs unless you explicitly configure it. For manual forms, `recordIdentity()` remains available to carry selectors without automatic persistence. It does not load, authorize or save relationships by itself. Treat `_record` as untrusted input and resolve it through the owning relationship.

> [!WARNING]
> With persistence enabled, removing an existing item deletes its owned record after authorization. Submitting an empty collection deletes all its existing records. See [removing related records](08-persistence.md#removing-related-records).

Protected child fields follow record selectors rather than browser keys. Renaming or reordering browser keys cannot select another record's protected values. 
### Reordering items in a relationship

Without an order column, Filament loads related records in the relationship's ordering and doesn't save the order of the items. To save it, use the `orderColumn()` method, passing in the name of an integer column on your related model to store each item's position in:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('comments')
    ->relationship()
    ->schema([
        // ...
    ])
    ->orderColumn('position');
```

`orderColumn()` also makes the items [reorderable](#preventing-changes-to-the-items). Pass `null` to remove the order column. See [saving related row order](08-persistence.md#saving-related-row-order) for how positions are written.

## Setting the add button label

Use `addActionLabel()` to change the button's text:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->addActionLabel('Add member');
```

<DynamicSetting language="php" methods="addActionLabel()" expressions="browser" />

## Preventing changes to the items

The user adds, deletes, duplicates and reorders items until you prevent it using the `addable()`, `deletable()`, `duplicable()` and `reorderable()` methods. The fields inside the items stay editable:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;

Repeater::make('members')
    ->addable(false)
    ->deletable(false)
    ->duplicable(false)
    ->reorderable(false)
    ->schema([TextInput::make('name')]);
```

<DynamicSetting language="php" methods="addable() deletable() duplicable() reorderable()" expressions="browser" />

`addable()` and `reorderable()` are evaluated for the whole repeater, and `deletable()` and `duplicable()` for each item, inside it, so `$context->get()` reads the item's own fields:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;

Repeater::make('members')
    ->deletable(static fn (Get $get): bool => $get('role') !== 'owner')
    ->schema([
        TextInput::make('name'),
        TextInput::make('role'),
    ]);
```

In per-item callbacks, `$subject` and `$parentSubject` refer to the item's bound record and its parent. `$state` still contains the whole repeater's current value; use `$context->get()` to read the current item's fields.

The browser hides the buttons for changes these settings don't allow. When a button sends a request, the server checks the setting again. These settings control the repeater's own buttons, not what the form submits: the submit handler still receives the items the browser holds, so validate them there, such as their count, when a rule must hold for the saved data.

## Inserting items between others

You may let the user add an item between two others using `addBetween()`, which shows a button between each pair of items. Its label is "Insert between" until you set another using `addBetweenActionLabel()`:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->addBetween()
    ->addBetweenActionLabel('Add a member here');
```

The new item gets its fields' defaults, and the repeater's `afterStateUpdated()` hook follows the same [timing](#editing-items-without-a-request) as for an item added at the end. Adding between items needs `addable()` too, and stops at the repeater's item limit.

<DynamicSetting language="php" methods="addBetween() addBetweenActionLabel()" expressions="browser" />

## Aligning the add button

The add button sits at the start of the line under the items until you move it using `addActionAlignment()`:

```php
use Filament\Alignment;
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->addActionAlignment(Alignment::Center);
```

<DynamicSetting language="php" methods="addActionAlignment()" expressions="browser" />

## Confirming removal

Use `modifyDeleteActionUsing()` to ask before removing an item from the draft. For the default dialog, call `$action->requiresConfirmation()`. To choose the question and button labels, pass a `Modal` instead:

```php
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Actions\Action;
use Filament\Actions\Modal;

Repeater::make('members')
    ->modifyDeleteActionUsing(static fn (Action $action): Action => $action
        ->label('Remove')
        ->modal(Modal::make()
            ->heading('Remove this member?')
            ->description('Save the form to apply the change.')
            ->submitActionLabel('Remove member')
            ->cancelActionLabel('Keep member')))
    ->schema([
        TextInput::make('name')->required(),
    ]);
```

Confirming removes the item from the draft. It doesn't submit the form or immediately delete a related database record. The callback receives the default removal action in the item's context. Return it fluently or modify it without returning anything.

In all six action customization callbacks, `$state` holds the repeater's items, including when the repeater is nested. For an item action, `Get $get` reads that item's fields. For example, use `count($state)` for the number of members and `$get('name')` for the member being removed. You can also inject `Context` or application services.

Calling `modifyDeleteActionUsing()` again replaces the callback; passing `null` restores the default button. Pass a callback to [the action's `modal()` method](../06-actions/02-modals.md#customizing-a-modal) to keep existing modal settings.

The confirmation condition and text accept fixed values, callbacks or expressions. Callbacks run during server rendering, not when the user opens the modal. Expressions follow the current item's draft values in the browser without a request. Prepared text is already available to the browser: do not put protected information in it and rely on the closed modal to conceal it.

<DynamicSetting language="php" methods="requiresConfirmation() label() heading() description() submitActionLabel() cancelActionLabel()" expressions="browser" />

Opening or cancelling the confirmation sends no request and creates no hidden modal content for the other items. Confirmation uses the existing ordered form-update pipeline, including pending field hooks and server-side `deletable()` checks, without validating unrelated required fields. Confirmation is an interaction safeguard, not authorization; the server does not require proof that a caller opened the dialog.

While removal is pending, repeated confirmation and dismissal are blocked. Failure or a refused removal keeps the dialog open with an error so the user can retry or cancel. Reordering preserves its target; removing the target, replacing its record selector or successfully submitting the form discards its open confirmation. Cancelling before confirmation leaves the draft unchanged; dismissing UI cannot undo server work already started.

All six repeater controls use `Action`. Customize the others with `modifyAddActionUsing()`, `modifyAddBetweenActionUsing()`, `modifyMoveUpActionUsing()`, `modifyMoveDownActionUsing()` and `modifyDuplicateActionUsing()`, and add `requiresConfirmation()` to any of them. You can change their presentation, icon, visibility and disabled state, or explicitly replace their operation. See [Actions](../06-actions/01-overview.md) for standalone buttons, links, icon buttons and the shared customization API.

## Limiting processed items

Each repeater processes at most 100 items, and the form at most 500 items across all nested repeaters. Set `maxItemsForProcessing()` on a field or form to change these processing limits. Its callback receives the request and dependency injection but no form state, so a browser cannot choose its own limit:

```php
use Filament\Forms\Components\Repeater;

Repeater::make('members')
    ->maxItemsForProcessing(25);
```

<DynamicSetting language="php" methods="maxItemsForProcessing()" expressions="none" />

When repeaters share a state path, the lowest `maxItemsForProcessing()` limit applies to the shared list. Its items count once toward the form's limit.

Exceeding a limit in browser state returns HTTP 422. Adding or duplicating past either the field or form limit changes nothing. Exceeding a limit in a server fill or hook is an application error. These limits bound processing; use native Laravel validation rules for business requirements such as a minimum item count.
