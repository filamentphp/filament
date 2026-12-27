---
title: Repeatable entry
---

## Introduction

`RepeatableEntry` displays a [schema](../schemas/overview) for each item in an array, collection or Eloquent relationship:

```php
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schema;

Schema::make()
    ->subject(['team' => ['members' => [
        ['name' => 'Ada', 'role' => 'Team lead'],
        ['name' => 'Grace', 'role' => 'Member'],
    ]]])
    ->components([
        RepeatableEntry::make('team.members')
            ->placeholder('No members')
            ->schema([
                TextEntry::make('name'),
                TextEntry::make('role'),
            ]),
    ]);
```

The entry reads `team.members` from the nearest [subject](../forms/subjects), and each item becomes the subject for its children, which may include another `RepeatableEntry`. Filament sends only the display values to the browser, so authorize access before returning the data, and don't rely on an expression in `hidden()` to withhold them.

Items are read-only, so they may contain entries, sections, text and custom display components, but not actions, action groups, surfaces, forms, fields, persistence mappings or component methods. To edit a collection, use a [repeater](../forms/repeater).

## Arranging items in a grid

`grid()` arranges the items, and `columns()` and `gap()` arrange the components **inside** each item, with the usual [responsive breakpoints](../schemas/layouts#grid-system). To remove each item's styled container, use `contained(false)`:

```php
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;

RepeatableEntry::make('members')
    ->grid(['md' => 2, 'xl' => 3])
    ->contained(false)
    ->columns(2)
    ->dense()
    ->schema([
        TextEntry::make('name'),
        TextEntry::make('role'),
    ]);
```

<DynamicSetting language="php" methods="grid()" expressions="none" />

`label()`, `hiddenLabel()` and `inlineLabel()` set the collection's [label](overview#presenting-the-value), and the item schema inherits the surrounding `inlineLabel()`. [Named slots](overview#adding-extra-content-to-an-entry) on the collection appear once, not once per item, and fields in them still belong to the surrounding form.

<DynamicSetting language="php" methods="label() hiddenLabel() inlineLabel() placeholder() contained()" expressions="browser" />

## Displaying items in a table

To display items in a table, pass `table()` one `TableColumn` for each direct component in the item schema, in the same order. In narrow containers, rows stack and show each entry's label, or its heading if it has none, so keep meaningful entry labels:

```php
use Filament\Alignment;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\TableColumn;

RepeatableEntry::make('members')
    ->table([
        TableColumn::make('Member'),
        TableColumn::make('Team role')
            ->wrapHeader()
            ->alignment(Alignment::End)
            ->width('12rem'),
    ])
    ->schema([
        TextEntry::make('name')
            ->label('Member'),
        TextEntry::make('role')
            ->label('Team role'),
    ]);
```

`hiddenHeaderLabel()` hides a heading visually but keeps it for screen readers, and `wrapHeader()` lets it wrap. `alignment()` or a shortcut such as `alignEnd()` aligns the column, `verticalAlignment()` or `verticallyAlignCenter()` aligns its cells vertically, and `width()` takes a CSS width or a number of pixels.

A heading's label may come from a server callback. `markAsRequired()` adds a required indicator to the heading, such as to match an [editable table](../forms/repeater#table-repeaters), but doesn't validate the value.

<DynamicSetting language="php" methods="table() hiddenHeaderLabel() wrapHeader() alignment() alignCenter() verticalAlignment() width() markAsRequired()" expressions="none" />

Hidden components still occupy a cell. A different number of headings and components throws a `LogicException`, at startup for fixed declarations or when rendering for callbacks. Pass `null` or `[]` to `table()` to return to the list layout.

## Reading an Eloquent relationship

Use the relationship name as the entry name. Here users may read all their own posts, so the subject loads the signed-in user's `posts`:

```php
use App\Models\User;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schema;
use Illuminate\Http\Request;

Schema::make()
    ->subject(static fn (Request $request): User => $request->user()->loadMissing('posts'))
    ->components([
        RepeatableEntry::make('posts')
            ->schema([
                TextEntry::make('title')
                    ->tooltip(static fn (User $parentSubject): string => "By {$parentSubject->name}"),
            ]),
    ]);
```

Each item's subject is the post, and `$parentSubject` is the user. Eager load nested relationships to avoid a query per row, and restrict the query to records the user may see.

## Supplying items and choosing their components

`state()` overrides the lookup with a list, keyed array, collection or other iterable of arrays or objects. Unique, stable keys keep each item's identity when items are reordered, while list indices identify positions:

```php
use Filament\Context;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;

RepeatableEntry::make('contacts')
    ->state([
        'billing' => ['name' => 'Ada', 'email' => 'ada@example.com'],
        'support' => ['name' => 'Grace'],
    ])
    ->schema(static fn (Context $context, array $subject): array => [
        TextEntry::make('name')
            ->label('Contact ' . ($context->getItemIndex() + 1)),
        ...(isset($subject['email']) ? [TextEntry::make('email')] : []),
    ]);
```

The `schema()` callback runs once per item and returns an array or a `Schema`. `getItemKey()` returns the item's key as a string and `getItemIndex()` its zero-based position, and the collection's callbacks receive the items as a keyed array in `$state`.

`default()` supplies items when the source is missing or empty, and `placeholder()` displays text when there are still none. Even `state(null)` skips the lookup.

<DynamicSetting language="php" methods="state() default() schema()" expressions="none" />

## Previewing a repeater

To follow the rows of a repeater in the same form, use `fromState()` on the preview schema:

```php
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schema;
use Filament\Schemas\Components\Section;

Form::make('directory')
    ->schema([
        Repeater::make('members')
            ->schema([TextInput::make('name')]),
        Section::make('Preview')
            ->schema(Schema::make()
                ->fromState()
                ->components([
                    RepeatableEntry::make('members')
                        ->placeholder('No members')
                        ->schema([TextEntry::make('name')]),
                ])),
    ]);
```

The preview follows the repeater's items, including nested repeaters, and adds nothing to the submission. When you [edit items without a request](../forms/repeater#editing-items-without-a-request), the browser updates the preview too, if the preview schema is fixed and its item limit covers the repeater. [Text previews](overview#showing-entries-alongside-fields) inside it follow declared fields sent to the browser, without `live()`.

Form input doesn't become an item subject, so use the item key only as a selector, never as proof of access. A child schema with `fromState(false)` reads the inherited subject at the surrounding layout's path, and the collection's `$state` contains empty arrays keyed by the previewed rows.

## Limiting processed items

Each repeatable entry accepts up to 100 items. `maxItemsForProcessing(200)` raises the limit and `null` restores the default, and a callback runs without form state.

<DynamicSetting language="php" methods="maxItemsForProcessing()" expressions="none" />

Exceeding the limit throws a `LogicException` before any item is built, without truncating the collection or limiting the query. Nested entries have their own limits, and display rows don't count toward a form's limit.
