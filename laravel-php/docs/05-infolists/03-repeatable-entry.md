---
title: Repeatable entry
---

## Introduction

Use `RepeatableEntry` to display a [schema](../schemas/overview) for each item in an array, collection or Eloquent relationship. For example, display each team member's name and role:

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

The entry reads `team.members` from the nearest [subject](../forms/subjects). Each item becomes the subject for its children. You can nest another `RepeatableEntry` to display a collection on that item. Filament sends the selected display values, not the source records. Authorize access before returning the data. An expression passed to `hidden()` does not withhold it from the browser.

Items are read-only. Use entries, sections, text or custom display components. Items can't contain actions, action groups, surfaces, forms, fields, persistence mappings or component methods. Use a [repeater](../forms/repeater) to edit a collection instead.

## Arranging items in a grid

Use `grid()` to arrange the items and `columns()` and `gap()` to arrange the components **inside** each item. Both column settings accept the usual [responsive breakpoints](../schemas/overview#setting-columns). Each item has a styled container by default. Use `contained(false)` to remove it:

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

Use `label()`, `hiddenLabel()` and `inlineLabel()` for the collection's [label](overview#presenting-the-value). The item schema inherits the surrounding schema's `inlineLabel()` setting. [Named slots](overview#adding-extra-content-to-an-entry) on the collection appear once, not once per item. Fields in those outer slots still belong to the surrounding form.

<DynamicSetting language="php" methods="label() hiddenLabel() inlineLabel() placeholder() contained()" expressions="browser" />

## Displaying items in a table

Pass one `TableColumn` for each direct component in the item schema, in the same order. Keep meaningful entry labels. In narrow containers, rows stack and show each entry's label or, if it has none, its visible column heading.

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

Use `hiddenHeaderLabel()` to hide a heading visually while keeping its accessible name. `wrapHeader()` lets longer headings wrap. `alignment()` accepts an `Alignment` such as `Alignment::Center`, or use a shortcut such as `alignCenter()` or `alignEnd()`. `verticalAlignment()` and `verticallyAlignCenter()` or `verticallyAlignEnd()` move the column's cells. Pass a CSS width or a number of pixels to `width()`, or `null` to clear it. The label in `TableColumn::make()` can also come from a server callback. `markAsRequired()` adds a required indicator to the heading, for example to match an [editable table](../forms/repeater#table-repeaters). It does not validate the value.

<DynamicSetting language="php" methods="table() hiddenHeaderLabel() wrapHeader() alignment() alignCenter() verticalAlignment() width() markAsRequired()" expressions="none" />

Hidden components still occupy a cell. A different number of headings and components raises a `LogicException`. Filament checks fixed declarations at startup. If a callback builds the entry or its headings, Filament checks the fixed item schema when rendering, even for an empty collection. If a callback builds each row, Filament checks each rendered row. Pass `null` or `[]` to `table()` to return to the list layout.

## Reading a relationship

Use the relationship name as the entry name. For example, in an authenticated panel where users may read all their own posts, load the signed-in user's `posts` relationship:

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

The item subject is the post and `$parentSubject` is the user. Filament uses ordinary Eloquent property access. Eager load nested relationships to avoid a query per row or errors when lazy loading is disabled. Restrict the query to records the user may see. You don't need `relationship()` or `ModelPersistence` to display related data.

## Supplying items and choosing their components

Use `state()` to override the lookup. It accepts a list, keyed array, Laravel collection or other iterable of arrays or objects. Supply unique integer or string keys. Stable keys keep the same item identity across reordering; list indices identify positions instead.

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

The `schema()` callback runs once per displayed item and can return an array or a `Schema`. `getItemKey()` returns the original key as a string. `getItemIndex()` returns its zero-based position. In the item schema callback and the collection's presentation callbacks, `$state` contains the resolved items as a keyed array.

Use `default()` to supply items when the source is missing, `null` or empty. Even `state(null)` skips the lookup. `placeholder()` supplies a hint if there are still no items.

<DynamicSetting language="php" methods="state() default() schema()" expressions="none" />

## Previewing a repeater

Use `fromState()` on the preview schema to follow the rows of a repeater in the same form:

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

The preview follows the repeater's item keys, including nested repeaters. When you [edit items without a request](../forms/repeater#editing-items-without-a-request), the browser updates the preview rows too. Keep the preview schema fixed and its item limit high enough for the repeater. Otherwise, changing the rows refreshes the preview on the server. Direct [text previews](overview#showing-entries-alongside-fields) follow edits in the browser without `live()`. Only declared fields sent to the browser provide preview values. The preview adds nothing to the submission.

Form input does not become an item subject. A child schema with `fromState(false)` reads the inherited subject at the surrounding layout's path. The collection's `$state` contains empty arrays keyed by the previewed rows. Use the item key only as a selector, never as proof of access. Explicit `state()` or fallback items come from your application instead of the repeater.

## Limiting processed items

Each repeatable entry accepts up to 100 items by default. Use `maxItemsForProcessing(200)` to raise the limit, or `maxItemsForProcessing(null)` to restore the default. A callback runs without form state.

<DynamicSetting language="php" methods="maxItemsForProcessing()" expressions="none" />

Exceeding the limit raises a `LogicException` before Filament builds any item schemas. It does not truncate the collection or limit the source query. Nested entries have independent limits. Display rows do not count toward a form's processing limit.
