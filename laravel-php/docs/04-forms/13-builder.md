---
title: Builder
---

## Introduction

The builder lets users combine different types of blocks in any order. For example, an article might have a heading, several paragraphs and an image. If every item has the same fields, use a [repeater](repeater) instead.

Give each block a unique name and its own `schema()`:

```php
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;

Builder::make('body')
    ->blocks([
        Block::make('heading')
            ->schema([
                TextInput::make('text')
                    ->required(),
            ]),
        Block::make('paragraph')
            ->schema([
                Textarea::make('text')
                    ->required(),
            ]),
    ]);
```

<DynamicSetting language="php" methods="blocks() schema()" expressions="none" />

The builder starts empty. It fills and submits an ordered list of blocks, each with a `type` and the `data` from that block's fields:

```json
[
    { "type": "heading", "data": { "text": "Opening hours" } },
    { "type": "paragraph", "data": { "text": "Open every day from 9 to 5." } }
]
```

To store the list in an Eloquent model, use a JSON column with an `array` cast. When you display the content, escape text and sanitize any HTML you render.

## Laying out a block's fields

Use [`columns()`, `gap()` and `dense()`](../schemas/layouts#grid-system) on a block to arrange its fields, including in the preview editor. Layout callbacks read the block's fields directly, so `$get('title')` reads the current block's title.

<DynamicSetting language="php" methods="columns()" expressions="browser" />

<DynamicSetting language="php" methods="gap() dense()" expressions="none" />

## Setting a block's label and icon

Filament generates each label from the block name. Use `label()` and `icon()` to customize the picker, and `blockIcons()` to show the icons in block headers too:

```php
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\TextInput;
use Filament\Heroicon;

Builder::make('body')
    ->blocks([
        Block::make('heading')
            ->label('Section heading')
            ->icon(Heroicon::OutlinedH1)
            ->schema([TextInput::make('text')]),
    ])
    ->blockIcons();
```

Use `hiddenLabel()` on a block to hide its label in the header while keeping it in the picker. Use `translateLabel()` to look up the label in the current language.

<DynamicSetting language="php" methods="label() icon() hiddenLabel() blockIcons()" expressions="server" />

### Labelling builder items based on their content

The label callback receives the block's fields as `$state`, or `null` in the picker. Make the field [live](live-updates) to update the label as the user types:

```php
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\TextInput;

Block::make('heading')
    ->schema([
        TextInput::make('text')
            ->live(),
    ])
    ->label(static fn (?array $state): string => $state['text'] ?? 'Heading');
```

You may also request the block's stable `$key` and zero-based `$index`. Both are `null` in the picker.

### Numbering builder items

Filament numbers items in order. Use `blockNumbers(false)` to hide the numbers, `truncateBlockLabel(false)` to let labels wrap, `blockLabels(false)` to hide the labels or `blockHeaders(false)` to hide the entire header, including its actions.

<DynamicSetting language="php" methods="blockNumbers() truncateBlockLabel() blockLabels() blockHeaders()" expressions="browser" />

## Previewing blocks

Use `blockPreviews()` to add and edit blocks in a modal. Pass the name of a [registered React preview](../../../ui/docs/04-custom-fields.md#previewing-builder-blocks) to `preview()`. Blocks without a preview show their fields inline.

If a block needs [file uploads](file-upload), leave `blockPreviews()` off. Users can only upload files inline.

```php
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\TextInput;

Builder::make('body')
    ->blocks([
        Block::make('heading')
            ->schema([TextInput::make('text')])
            ->preview('heading'),
    ])
    ->blockPreviews();
```

<DynamicSetting language="php" methods="preview()" expressions="none" />
<DynamicSetting language="php" methods="blockPreviews()" expressions="server" />

### Interacting with block previews

Clicking a preview opens its editor. Use `blockPreviews(areInteractive: true)` to let users interact with links and buttons in a preview and open the editor with the Edit button instead.

The `areInteractive` argument also accepts a callback or a browser expression.

## Adding and deleting items

Users can add blocks at the end or between two items. Customize the buttons with `addActionLabel()`, `addBetweenActionLabel()` and `addActionAlignment()`.

Use `addable(false)`, `addBetween(false)` or `deletable(false)` to disable the corresponding actions. `labelBetweenItems()` shows text where the insert button is unavailable, for example after `addBetween(false)`.

These settings and `reorderable()` control the built-in actions. If your application restricts changes to the submitted list, compare it with the original and authorize those changes before saving.

<DynamicSetting language="php" methods="addActionLabel() addBetweenActionLabel() addActionAlignment() labelBetweenItems() addable() addBetween() deletable()" expressions="browser" />

## Reordering items

Drag a block by its handle or focus the handle, press Space, use the arrow keys and press Space again to drop it. Press Escape to cancel. You may also enable move buttons:

```php
use Filament\Forms\Components\Builder;

Builder::make('body')
    ->blocks([
        // ...
    ])
    ->reorderableWithButtons()
    ->reorderableWithDragAndDrop(false);
```

Use `reorderable(false)` to disable reordering. When users reorder blocks, hidden blocks follow the visible ones in their original relative order.

<DynamicSetting language="php" methods="reorderable() reorderableWithButtons() reorderableWithDragAndDrop()" expressions="browser" />

## Collapsing and cloning items

Use `collapsible()` to let users collapse individual blocks or all blocks together. Use `collapsed()` to start with them collapsed. Enable `cloneable()` to let users duplicate a block with its current values.

<DynamicSetting language="php" methods="collapsible() collapsed() cloneable()" expressions="browser" />

## Customizing the block picker

### Grouping blocks

Use the group label as the key of an array of blocks. Ungrouped blocks appear first:

```php
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;

Builder::make('body')
    ->blocks([
        'Text' => [
            Block::make('heading')
                ->schema([TextInput::make('text')]),
            Block::make('paragraph')
                ->schema([Textarea::make('text')]),
        ],
        'Media' => [
            Block::make('image')
                ->schema([TextInput::make('url')]),
        ],
    ])
    ->blockPickerColumns(['md' => 2]);
```

### Changing the number of columns and width

The picker uses one column by default. `blockPickerColumns(2)` switches to two columns at the `lg` breakpoint. Pass an array to choose breakpoints as shown above. The picker sets its width from the largest column count unless you specify a `blockPickerWidth()`, such as `Width::TwoExtraLarge` from `Filament\Width`.

<DynamicSetting language="php" methods="blockPickerColumns()" expressions="none" />
<DynamicSetting language="php" methods="blockPickerWidth()" expressions="browser" />

### Searching blocks

Use `searchable()` to filter the available blocks by label as the user types:

```php
use Filament\Forms\Components\Builder;

Builder::make('body')
    ->blocks([
        // ...
    ])
    ->searchable()
    ->searchPrompt('Find a block')
    ->noSearchResultsMessage('No matching blocks.');
```

<DynamicSetting language="php" methods="searchable() searchPrompt() noSearchResultsMessage()" expressions="browser" />

## Controlling block visibility and access

`hidden()` and `visible()` control which blocks the user sees. Hiding a block keeps existing items in the form. To restrict who can use a block, use `authorize()` with a Laravel ability, a boolean, or a callback returning a boolean or an authorization response:

```php
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\TextInput;

Block::make('promotion')
    ->authorize('publishPromotions')
    ->schema([TextInput::make('headline')]);
```

Filament omits denied types from the picker and checks access again when loading or submitting their data. Only include blocks the current user may access when filling the form.

<DynamicSetting language="php" methods="hidden() visible()" expressions="server" />
<DynamicSetting language="php" methods="authorize()" expressions="none" />

## Limiting the number of items

Set `maxItems()` on a block to limit that type. Set `minItems()` and `maxItems()` on the builder to validate the total:

```php
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;

Builder::make('body')
    ->blocks([
        Block::make('heading')
            ->schema([TextInput::make('text')])
            ->maxItems(1),
        Block::make('paragraph')
            ->schema([Textarea::make('text')]),
    ])
    ->minItems(1)
    ->maxItems(10);
```

Pass `null` to remove a limit. The [processing limits](repeater#limiting-item-processing) apply separately, even when validation is disabled.

On the builder, both limits can follow changes in the browser:

<DynamicSetting language="php" methods="minItems() maxItems()" expressions="browser" />

On a block, Filament evaluates the limit on the server:

<DynamicSetting language="php" methods="maxItems()" expressions="server" />

## Accessing parent field values

Inside a block's fields, `$get('text')` reads a sibling in the same block. For `body.first.data.text`, `$get('../../../language')` reads `language` beside `body`. Use `$get('/language')` to start from the form root.

The `blocks()` callback runs beside the builder. The `schema()` callback runs inside the block's `data`. In `deletable()` and `cloneable()` callbacks, use `$get('type')` and `$get('data.text')` to read the current item.

The preview editor has its own form. Filament chooses its schema from the original block data, or empty data for a new block. Use field visibility to respond to edits inside the modal. Inside its fields, the last entry in `$context->getAncestorDrafts()` holds the parent form's unvalidated draft.

## Lazy loading block schemas

Pass a [lazy schema](../schemas/overview#lazy-loading-a-child-schema) to `schema()` to defer rendering the block's fields until the item is visible. Filament still fills and validates the fields:

```php
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Textarea;
use Filament\Schema;

Block::make('paragraph')
    ->schema(Schema::make()
        ->lazyLoaded()
        ->components([Textarea::make('text')]));
```

## Customizing the builder item actions

Customize the [item actions](repeater#customizing-the-repeater-item-actions) as you would on a repeater. Use `editAction()` for the preview editor. For example, to ask before deleting a block:

```php
use Filament\Actions\Action;
use Filament\Forms\Components\Builder;

Builder::make('body')
    ->blocks([
        // ...
    ])
    ->deleteAction(static fn (Action $action): Action => $action->requiresConfirmation());
```

Each `extraItemActions()` call adds [extra item actions](repeater#adding-extra-item-actions-to-a-repeater). A later action with the same name replaces the earlier one.

Pass an array of actions or a callback that returns them for each item. In the callback or an action, `$get('type')` reads the block type and `$get('data.text')` reads a field. Inside an action, `$context->getParentRepeaterItemState()` validates and returns the block's submitted fields. Use `$context->getParentRepeaterItemStateSnapshot()` to read them without validation.
