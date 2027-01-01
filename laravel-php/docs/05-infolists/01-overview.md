---
title: Infolists
---

## Introduction

Entries display read-only values in a [schema](../schemas/overview), on their own or alongside fields and layout components. To display a status or boolean, use an [icon entry](icon-entry). To display a swatch or palette, use a [color entry](color-entry). To display images, such as avatars, use an [image entry](image-entry). To display a collection or Eloquent relationship, or to preview a repeater, use a [repeatable entry](repeatable-entry). To display named values, such as metadata, use a [key-value entry](key-value-entry).

`TextEntry` displays a labelled value as plain text. Its name is a dot-separated path into the schema's subject, with zero-based list indices:

```php
use Filament\Infolists\Components\TextEntry;
use Filament\Schema;

Schema::make()
    ->subject([
        'customer' => ['contacts' => [['display_name' => 'Ada']]],
    ])
    ->components([
        TextEntry::make('customer.contacts.0.display_name'),
    ]);
```

The entry displays “Ada” under “Display name”. When an entry needs a [component key](../schemas/overview#setting-component-keys), for example for slots, polling or lazy loading, it uses its name. Use `key()` to distinguish it from another component with the same key.

A segment such as `01` selects a map key, not a list item. `TextEntry::make()` rejects names with blank segments, or that generate a blank label, such as `___`.

An entry selects a string, finite number, boolean or `null`, or a [list of them](text-entry#listing-multiple-values), and selecting a record throws a `LogicException`. Filament sends only that value to the browser, so authorize access before returning data.

Integers outside JavaScript's safe range reach the browser as strings, but callbacks receive the integer.

A fixed or callback `hidden()` or `visible()` keeps the entry out of the browser, but an expression only hides it there. Neither authorizes access to data.

<DynamicSetting language="php" methods="hidden() visible()" expressions="browser" />

## Sharing a subject and nesting entries

To share an array or object across a schema's components, use `subject()`. `statePath()` scopes a layout's entries and fields, and `inlineLabel()` on a schema puts labels beside values:

```php
use Filament\Infolists\Components\TextEntry;
use Filament\Schema;
use Filament\Schemas\Components\Section;

Schema::make()
    ->subject([
        'account' => ['name' => 'Acme', 'contacts' => [['name' => 'Ada', 'city' => 'Bath']]],
    ])
    ->inlineLabel()
    ->components([
        Section::make('Account')
            ->statePath('account')
            ->schema([
                TextEntry::make('name'),
                Section::make('Primary contact')
                    ->statePath('contacts.0')
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('city')
                            ->inlineLabel(false),
                    ]),
            ]),
    ]);
```

The paths combine, so the inner name reads `account.contacts.0.name`, “Ada”. Callbacks still receive the whole subject.

A new subject starts lookups at its root. A schema with its own subject reads from it, even inside a [form preview](#showing-entries-alongside-fields), unless you also call `fromState()` on that schema.

A slot adds its name to the path. A form starts fresh, even inside a section, so bind its subject on the form or its schema.

`inlineLabel(false)` overrides an inherited `true`, and `null` removes the override. `subject(null)` clears the subject.

## Setting defaults and placeholders

`state()` sets an entry's value instead of looking it up, without writing to the form. `default()` sets it when the state is missing or blank, and `placeholder()` displays text when there's still no value:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('plan')
    ->state(null)
    ->default('Standard')
    ->tooltip(static fn (string $state): string => "Current plan: {$state}");

TextEntry::make('account_manager')
    ->placeholder('Unassigned');
```

Even `state(null)` skips the lookup, and `0` and `false` count as values. Callbacks such as `tooltip()` receive the value as `$state`, including a default but not a placeholder.

<DynamicSetting language="php" methods="state() default()" expressions="browser" />

<DynamicSetting language="php" methods="placeholder() tooltip()" expressions="browser" />

## Reading a subject and related data

An entry looks up its name on the nearest [subject](../forms/subjects), even when a field has the same name. Each segment selects a key or property, and a missing path doesn't fall back to a parent subject or the form.

You may also bind a subject to a layout or entry with a callback. Here a section shows the signed-in user, and an entry shows one of their posts after authorizing it:

```php
use App\Models\Post;
use App\Models\User;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

Section::make('Author')
    ->subject(static fn (Request $request): User => $request->user())
    ->schema([
        TextEntry::make('name'),
        TextEntry::make('title')
            ->subject(static function (User $subject, Request $request): Post {
                $post = $subject->posts()->findOrFail($request->integer('post'));

                Gate::authorize('view', $post);

                return $post;
            })
            ->tooltip(static fn (User $parentSubject): string => "By {$parentSubject->name}"),
    ]);
```

The entry's callbacks receive the post as `$subject` and the user as `$parentSubject`, and a `state()` callback may read either. Load the relationships you need before rendering to avoid a query per entry.

<DynamicSetting language="php" methods="subject()" expressions="none" />

A repeater's items inherit the surrounding subject, so bind a subject on the item schema to display a different one per item. In a [relationship repeater](../forms/persistence), each saved item's subject is its related record, and a new item may have none. Item keys and form values come from the browser, so they don't prove access.

## Reading a resource record

Pass `getRecordSubject()` to `subject()` to use the registered resource's record access checks. Declare the [relationship](../tables/overview#displaying-data-from-relationships) and its readable attributes on the resource:

```php
use App\Models\Project;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Attribute;
use Filament\Resources\Resource;
use Filament\Schema;

$projects = Resource::make(Project::class)
    ->relationships(['owner', 'tasks'])
    ->attributes([
        Attribute::make('owner.name'),
        Attribute::make('owner.email'),
        Attribute::make('tasks.title'),
    ]);

Schema::make()
    ->subject($projects->getRecordSubject(1))
    ->components([
        TextEntry::make('owner.name'),
        TextEntry::make('owner.email'),
        TextEntry::make('tasks.title'),
    ]);
```

The first two entries share one owner lookup. The last entry lists the titles of the project's tasks in a single lookup. A list holds one value per related record, including blank ones, so a [`state()` callback](#loading-attributes-for-a-calculation) can pair fields of the same record. `TextEntry` leaves blank items out.

A lazy-loaded section waits until you request it before reading the record.

### Loading attributes for a calculation

Use `requires()` to select the readable attributes a calculation needs. For example, allow `budget` on the resource and display only whether the project has funding:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('funded')
    ->requires(['budget'])
    ->state(static fn (array $subject): ?bool => isset($subject['budget']) ? $subject['budget'] > 0 : null);
```

<DynamicSetting language="php" methods="requires()" expressions="none" />

Without `requires()`, a state callback receives all readable attributes. Use `requires(null)` to restore that behavior.

## Loading entry state lazily

Use `lazyLoadedState()` to show the label immediately and load an expensive value when it scrolls into view:

```php
use App\Models\Project;
use Filament\Infolists\Components\TextEntry;
use Illuminate\Support\Facades\Http;

TextEntry::make('score')
    ->state(static fn (Project $subject): int => Http::get('https://reports.example.com/score', [
        'project' => $subject->getKey(),
    ])->throw()->json('score'))
    ->lazyLoadedState()
    ->suffix('%');
```

Pass a callback to `lazyLoadedState()` to defer the value only when it returns `true`. Use `lazyLoadedState(false)` to load the value immediately and clear its group and result key.

<DynamicSetting language="php" methods="lazyLoadedState()" expressions="none" />

Each entry loads independently unless you group it. Users can retry a temporary failure without losing form edits, so loaders must only read data the user can access and never write to the form or database.

Use the subject instead of the deferred value for visibility, labels, actions, conditions, group names and keys. Outside the deferred render, `getState()` returns `null`.

For [resource records](#reading-a-resource-record), declare the attributes your condition, label, group name or result key needs with `requires()`. Filament reads those attributes before loading the value.

### Grouping lazy-loaded entry state

To fetch several values in one request, pass the same `LazyLoadedStateGroup` to each entry. When the first entry comes into view, the group loads its mounted entries in the same page, form or dialog:

```php
use App\Models\Project;
use Filament\Infolists\Components\TextEntry;
use Filament\Support\State\LazyLoadedStateGroup;
use Illuminate\Support\Facades\Http;

$metrics = LazyLoadedStateGroup::make('metrics')
    ->state(static fn (Project $subject): array => Http::get('https://reports.example.com/metrics', [
        'project' => $subject->getKey(),
    ])->throw()->json());

TextEntry::make('score')
    ->lazyLoadedState(group: $metrics)
    ->suffix('%');

TextEntry::make('rank')
    ->lazyLoadedState(group: $metrics)
    ->placeholder('Unranked');
```

Return raw values keyed by entry name, such as `['score' => 92, 'rank' => null]`. Filament skips individual `state()` callbacks and applies each entry's defaults and formatting. Missing or duplicate keys fail the load. `0`, `false` and `null` are valid results.

Filament checks access to each entry before calling the loader. It rejects the whole request if any entry is missing or no longer accessible, or if the group exceeds 500 entries.

The callback receives the first entry's utilities. It can also request `$records` and `$components`, both keyed by the group's result keys. For [resource records](#reading-a-resource-record), use `requires()` on each entry to select the attributes it needs.

Pass the condition, group and result key in the same `lazyLoadedState()` call. Calling it again replaces all three settings.

### Grouping entries across records

Inside a [repeatable entry](repeatable-entry), use `key` to give each project a unique result key. This key identifies a value in the response, independently of the entry's component key:

```php
use App\Models\Project;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Support\State\LazyLoadedStateGroup;
use Illuminate\Support\Facades\Http;

$scores = LazyLoadedStateGroup::make('scores')
    ->state(static fn (array $records): array => Http::get('https://reports.example.com/scores', [
        'projects' => array_keys($records),
    ])->throw()->json());

RepeatableEntry::make('projects')
    ->schema([
        TextEntry::make('name'),
        TextEntry::make('score')
            ->lazyLoadedState(
                group: $scores,
                key: static fn (Project $subject): string => (string) $subject->getKey(),
            ),
    ]);
```

Return one score per project ID. The group name and result key can each be a string or a callback evaluated for the entry.

If rows without IDs can change on the server between requests, key the collection by record or use a group with a unique result key for each record.

## Reusing a value in callbacks

`getState($context)` calculates an entry's value in the current scope, including its default. Here other callbacks use it to hide an unassigned plan and add support instructions:

```php
use Filament\Context;
use Filament\Infolists\Components\TextEntry;
use Filament\Schema;
use Filament\Schemas\Components\Text;

$plan = TextEntry::make('plan');

Schema::make()
    ->subject(['plan' => 'Enterprise'])
    ->components([
        $plan
            ->visible(static fn (Context $context): bool => $plan->getState($context) !== null)
            ->belowContent(static fn (Context $context): array => $plan->getState($context) === 'Enterprise'
                ? [Text::make('Contact your dedicated support team.')]
                : []),
        Text::make('Choose a plan to continue.')
            ->visible(static fn (Context $context): bool => $plan->getState($context) === null),
    ]);
```

It doesn't render the entry, check its visibility or authorize access. Keep the calculation read-only, and use `$state` instead in the entry's own presentation callbacks.

In a repeater's `deletable()` and `cloneable()` callbacks, `getState($context)` uses each item's schema settings.

## Presenting the value

`label()` replaces the label generated from the name's last segment. `hiddenLabel()` hides it visually but keeps it for screen readers, and `inlineLabel()` puts it beside the value:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('account_owner')
    ->state('Ada')
    ->label('Owner')
    ->inlineLabel()
    ->alignEnd()
    ->tooltip('View profile')
    ->url('/people/42', shouldOpenInNewTab: true);
```

To align the value, use `alignStart()` (the default), `alignCenter()`, `alignEnd()`, `alignLeft()`, `alignRight()`, `alignJustify()` or `alignBetween()`, or pass an `Alignment` case to `alignment()`. `openUrlInNewTab()` also opens the link in a new tab, and `false` undoes any of these flags.

`url()` links the value or placeholder. The browser allows relative, HTTP(S), `mailto:` and `tel:` links. Check the destination before linking to user-provided URLs. Don't put essential information only in a tooltip.

<DynamicSetting language="php" methods="label() hiddenLabel() inlineLabel() alignment() tooltip() url() openUrlInNewTab()" expressions="browser" />

`tooltip()` shows only on a value. To show a tooltip on the placeholder, use `emptyTooltip()`:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('nickname')
    ->placeholder('None')
    ->emptyTooltip('Customers can add a nickname from their profile.');
```

<DynamicSetting language="php" methods="emptyTooltip()" expressions="browser" />

### Running an action when an entry is clicked

Use `action()` to run an [action](../actions/overview) when a value is clicked. In a list, each value runs the same action unless it has a `url()`, which takes precedence:

```php
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;

TextEntry::make('status')
    ->action(Action::make('changeStatus')
        ->action(static fn (): string => 'Changed'));
```

An entry's actions are keyed by its name, so give entries with the same name different `key()`s if both have actions.

## Adding a hint to an entry

You may show a hint beside an entry's label using the `hint()` method. Add an icon with `hintIcon()`, whose second argument is its tooltip, change the color of the hint and its icon with `hintColor()`, and add actions with `hintAction()`. Each `hintAction()` call adds another action:

```php
use Filament\Actions\Action;
use Filament\Heroicon;
use Filament\Infolists\Components\TextEntry;

TextEntry::make('email')
    ->hint('Verified')
    ->hintIcon(Heroicon::CheckBadge, 'Verified on sign up')
    ->hintColor('success')
    ->hintAction(Action::make('resend'));
```

<DynamicSetting language="php" methods="hint() hintIcon() hintIconTooltip() hintColor()" expressions="browser" />

## Adding helper text to an entry

You may set the text shown under an entry's value using the `helperText()` method. Pass `null` to show none:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('plan')
    ->helperText('Renews every month.');
```

<DynamicSetting language="php" methods="helperText()" expressions="browser" />

## Showing entries alongside fields

Entries don't add form state, so they aren't validated or saved.

### Previewing the form's state

To preview what the user types without a server request, use `fromState()` on a schema:

```php
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schema;
use Filament\Schemas\Components\Section;

Form::make('edit')
    ->subject(['address' => ['city' => 'Bath']])
    ->fillUsing(static fn (array $subject): array => ['address' => $subject['address']])
    ->schema([
        Section::make('Address')
            ->statePath('address')
            ->schema([
                TextEntry::make('city')
                    ->label('Original city'),
                TextInput::make('city'),
                Section::make('Preview')
                    ->schema(Schema::make()
                        ->fromState()
                        ->components([
                            TextEntry::make('city')
                                ->default('Unknown'),
                        ])),
            ]),
    ]);
```

The first entry reads the subject and keeps showing “Bath”, while the preview follows the field. A preview reads only declared fields sent to the browser, never the subject, and treats lists and objects as missing.

In callbacks that build the schema or decide visibility, `getState($context)` treats a `fromState()` lookup as missing, so read the form with `$context->get('city')` instead. There, an expression in `state()` or `default()` can also read server-only fields, so don't send the result to the browser unless the user may see it.

### Calculating state in the browser

Expressions in `state()` and `default()` calculate a preview in the browser without `live()` or `fromState()`. Here the browser shows “Local” for York, “Courier” for Bath and “Standard” for other cities:

```php
use Filament\Expression;
use Filament\Infolists\Components\TextEntry;

TextEntry::make('delivery')
    ->state(Expression::when(
        Expression::state('city')->is('York'),
        then: 'Local',
        otherwise: null,
    ))
    ->default(Expression::when(
        Expression::state('city')->is('Bath'),
        then: 'Courier',
        otherwise: 'Standard',
    ));
```

Every branch of a browser expression, and any fixed default it uses, reaches the browser, so keep private calculations in callbacks.

### Updating an entry from a live field

`state()` and `default()` callbacks run only on the server, so the entry updates when a [live field](../forms/live-updates) renders the form again. Here the label follows an expression in the browser, and the summary follows a callback:

```php
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;

Form::make('edit')
    ->schema([
        TextInput::make('city')
            ->live(onBlur: true),
        TextEntry::make('summary')
            ->state(static fn (Context $context): string => 'City: ' . $context->getString('city'))
            ->label(Expression::when(
                Expression::state('city')->is('York'),
                then: 'Office',
                otherwise: 'Location',
            )),
    ]);
```

## Adding extra content to an entry

Each entry slot accepts plain text, an [`HtmlString`](../schemas/primes#rendering-html), a component, an array of these, a `Schema` or a callback returning any of these. Pass `null` to remove the content:

```php
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Text;

TextEntry::make('contact')
    ->key('contact')
    ->state('Ada')
    ->belowLabel('Primary contact')
    ->afterContent(Text::make('Available on weekdays'));
```

The slots are `aboveLabel()`, `beforeLabel()`, `afterLabel()` and `belowLabel()` around the label, and `aboveContent()`, `beforeContent()`, `afterContent()` and `belowContent()` around the value. Components passed to `schema()` follow `belowContent()`. The usual [slot and key rules](../schemas/sections#adding-a-label-above-the-section) apply, and fields in a slot still belong to the surrounding form.

<DynamicSetting language="php" methods="aboveLabel() belowLabel() beforeLabel() afterLabel() aboveContent() belowContent() beforeContent() afterContent()" expressions="none" />

## Adding extra HTML attributes to an entry

You may pass extra HTML attributes to the element around an entry's value using the `extraAttributes()` method. A component's own attributes win, except `class`, which joins them, and event handler attributes are ignored:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('slug')
    ->extraAttributes(['title' => 'URL slug']);
```

Calling `extraAttributes()` again replaces the previous attributes. Pass `merge: true` to add to them instead.

<DynamicSetting language="php" methods="extraAttributes()" expressions="none" />

### Adding extra HTML attributes to the entry wrapper

You may pass extra HTML attributes to the wrapper around the entry's label and content using the `extraEntryWrapperAttributes()` method, which also takes `merge: true`:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('slug')
    ->extraEntryWrapperAttributes(['class' => 'components-locked']);
```

<DynamicSetting language="php" methods="extraEntryWrapperAttributes()" expressions="none" />
