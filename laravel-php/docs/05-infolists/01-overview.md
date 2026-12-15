---
title: Infolists
---

## Introduction

An infolist displays read-only entries in an ordinary [schema](../schemas/overview). You can place entries alongside fields and layout components or use them on their own. You don't need a form or a separate infolist wrapper.

Use a [repeatable entry](repeatable-entry) to display a collection or Eloquent relationship, or to preview an editable repeater.

Use `TextEntry` to display a labelled value as plain text. For example, show the first contact's name from an array:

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

The entry displays “Ada” under “Display name”. Its name is a dot-separated lookup path with zero-based list indices, not a field name or a component key. Use `key()` separately when you need to [address the entry](../schemas/overview#setting-component-keys).

Use `0`, `1`, `2` and so on for list indices. A segment such as `01` or `+1` can select a literal map key, but not a list item. Entry names must not contain empty or whitespace-only segments. `TextEntry::make()` also rejects names like `___` or `profile.---` that would generate a blank label.

Authorize access before returning data. Filament sends the resolved value, not the source array or object. Select a string, finite number, boolean or `null`. Selecting an entire record or list raises a `LogicException`.

Filament sends integers outside JavaScript's safe range (±9,007,199,254,740,991) as decimal strings so the browser preserves every digit. PHP callbacks still receive the integer.

With a fixed setting or server callback, `hidden()` and `visible()` can withhold the entry's props and children. They do not authorize data access. An expression-hidden entry still reaches the browser, including links and child schemas. Every branch of a browser expression is visible to the user.

<DynamicSetting language="php" methods="hidden() visible()" expressions="browser" />

## Sharing a subject and nesting entries

Use `subject()` on a schema to share an array or object across its components. Use `statePath()` on a layout to scope its entries and fields. Set `inlineLabel()` on a schema to put labels beside values by default:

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

The outer name is “Acme”. The inner name is “Ada” because the paths combine to `account.contacts.0.name`. The callbacks still receive the whole subject. A state path does not change component keys, and binding a subject does not fill fields.

Binding a new subject starts lookups at its root. A schema with its own subject reads from it by default, even inside a [form preview](#showing-entries-alongside-fields). Set `fromState()` on that same schema to preview fields instead, in either order. A component's `subject()` keeps the surrounding preview mode. Use `fromState(false)` on a child schema to read from the subject again.

Named slots add their name to the path and inherit their owner's settings independently of its body schema. A form starts fresh, even inside a section. Configure the form or its schema to bind a subject there.

Use `inlineLabel(false)` on a child schema or individual entry to override an inherited `true`. Pass `null` to `inlineLabel()` or `fromState()` to remove the override. `subject(null)` clears the subject.

## Setting defaults and placeholders

Use `state()` to override the schema's source for one entry. This sets what the entry displays without writing to the form. If the state is missing, `null`, empty or only Unicode whitespace, `default()` supplies the entry's state. A blank default resolves to `null`. Use `placeholder()` to display a hint when the state is still `null`:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('plan')
    ->state(null)
    ->default('Standard')
    ->tooltip(static fn (string $state): string => "Current plan: {$state}");

TextEntry::make('account_manager')
    ->placeholder('Unassigned');
```

Even `state(null)` skips the schema lookup. Zero, `'0'` and `false` keep their values and do not trigger the default or placeholder. Nonblank text keeps its surrounding spaces. Filament evaluates a default callback only when needed. Presentation callbacks such as `tooltip()` receive the resolved `$state`, including a default but never a placeholder.

<DynamicSetting language="php" methods="state() default()" expressions="browser" />

<DynamicSetting language="php" methods="placeholder() tooltip()" expressions="browser" />

## Reading a subject and related data

By default, the entry looks up its name on the nearest [subject](../forms/subjects), even when a field has the same name. A missing path does not fall back to a parent subject or form state.

Each segment selects a literal key or property. On an `ArrayAccess` object, a matching offset takes precedence over a public property of the same name.

For example, in an authenticated panel, bind the signed-in user to a section. Bind one of their posts to a nested entry, checking access before returning the post:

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

The nested resolver receives the user. Once it returns, the entry's `$subject` is the post and `$parentSubject` is the user. You can also calculate a value with `state(static fn (Post $subject): string => $subject->title)` or read an authorized relationship in that callback. Load the relationships you need before rendering to avoid a query per entry.

<DynamicSetting language="php" methods="subject()" expressions="none" />

An ordinary repeater inherits the surrounding subject. Its item keys address form state only. To display a different subject per item, bind it on the item schema. In a [relationship repeater](../forms/persistence), each existing item supplies its own related subject. A new item may not have an object yet. Do not use browser-supplied item keys or form values as proof of access.

## Reusing a value in callbacks

Call `getState($context)` to calculate an entry's value in the current scope, including its default. For example, hide an unassigned plan and add support instructions for a particular plan:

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

This works in visibility, body, slot and sibling callbacks without rendering the entry or creating a field. Each explicit call repeats the calculation in the caller's scope. It does not resolve another component's subject, check its visibility or authorize access. Keep calculations read-only. In presentation callbacks use `$state` instead to reuse the value already calculated for rendering.

In a repeater's `deletable()` and `duplicable()` callbacks, `getState($context)` uses the individual item's schema settings both when displaying the controls and when checking a requested operation.

## Presenting the value

Use `label()` to override the label generated from the last path segment. A blank label restores the generated one. Use `hiddenLabel()` to hide it visually while keeping an accessible name. Use `inlineLabel()` to place a visible label beside the value:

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

Use `alignStart()` (the default), `alignCenter()`, `alignEnd()`, `alignLeft()`, `alignRight()`, `alignJustify()` or `alignBetween()`, or pass an `Alignment` case to `alignment()`. Use `openUrlInNewTab()` to open the link in a new tab separately. Pass `false` to undo any of the flags. Keep essential information visible rather than relying on a tooltip.

Only the value or placeholder becomes a link. The UI limits links to relative and HTTP(S) URLs. Validate destinations in your application, including which hosts are allowed. Setting a URL, tooltip or placeholder to `null` or `''` clears it.

<DynamicSetting language="php" methods="label() hiddenLabel() inlineLabel() alignment() tooltip() url() openUrlInNewTab()" expressions="browser" />

Use `emptyTooltip()` to show a different tooltip while the entry shows its placeholder. Without one, the entry keeps its `tooltip()`:

```php
use Filament\Infolists\Components\TextEntry;

TextEntry::make('nickname')
    ->placeholder('None')
    ->emptyTooltip('Customers can add a nickname from their profile.');
```

<DynamicSetting language="php" methods="emptyTooltip()" expressions="browser" />

### Running an action when an entry is clicked

Pass an [action](../actions/overview) to `action()` to run it when the value is clicked. The value becomes the action's button, and a `url()` takes precedence:

```php
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;

TextEntry::make('status')
    ->action(Action::make('changeStatus')
        ->action(static fn (): string => 'Changed'));
```

An entry without a `key()` keys its actions by its name, so two entries with the same name need different keys to both have actions.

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

An entry does not create form state, validate, submit or save a value. Use `fromState()` on a schema to preview edits without a server request. Here the first entry keeps showing “Bath” while the preview follows the field:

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

Both entries read `address.city`. The first reads the subject, and the second reads the current form state. In a repeater, a preview reads the current item. Only declared fields sent to the browser can supply a direct preview value. Undeclared paths, record identifiers carried as repeater metadata, withheld fields, lists and objects count as missing. Filament never falls back to a subject.

While Filament builds the schema or decides visibility, it doesn't yet know which fields it can show. In those callbacks, `getState($context)` treats a direct `fromState()` lookup as missing and applies the default. To make a decision using the form state itself, read it explicitly with `$context->get('city')`.

If you call `getState($context)` in those callbacks, an expression in `state()` or `default()` can read server-only fields. The same expression on a rendered entry reads those fields as `null`. Don't pass the callback result to the browser unless the user may see it.

Use expressions in `state()` and `default()` to calculate a preview without `live()` or `fromState()`. Here the browser shows “Local” for York, “Courier” for Bath and “Standard” for other cities:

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

The browser also follows a default expression when a direct state read is blank or the server supplies a blank value. **Every branch of a browser expression and any fixed default it uses reach the browser**, even when the field already has a value. Keep private calculations in callbacks.

A `default()` callback keeps the entire value server-side so Filament calls it only when needed. A `state()` callback also runs only on the server. Here the label follows an expression in the browser, while the summary updates when the [live field](../forms/live-updates) triggers a server render:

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

Entries contain many "slots" where you can insert content. Each one accepts an array of components, a schema, a single component or a callback. Pass `null` to remove it:

```php
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Text;

TextEntry::make('contact')
    ->key('contact')
    ->state('Ada')
    ->belowLabel([Text::make('Primary contact')])
    ->afterContent(Text::make('Available on weekdays'));
```

Use `aboveLabel()`, `beforeLabel()`, `afterLabel()` and `belowLabel()` around the label, or `aboveContent()`, `beforeContent()`, `afterContent()` and `belowContent()` around the value. Components passed to `schema()` follow the `belowContent()` slot. The usual [slot and key rules](../schemas/sections#adding-a-label-above-the-section) apply. Fields you place in a slot still belong to the surrounding form.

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
