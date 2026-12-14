---
title: Read-only entries
---

## Introduction

Use `TextEntry` to display a labelled value as plain text anywhere in a [schema](01-overview.md). For example, show the first contact's name from an array:

```php
use Filament\Schema;
use Filament\Schema\Components\TextEntry;

Schema::make()
    ->data([
        'customer' => ['contacts' => [['display_name' => 'Ada']]],
    ])
    ->components([
        TextEntry::make('customer.contacts.0.display_name'),
    ]);
```

The entry displays “Ada” under “Display name”. Its name is a dot-separated lookup path with zero-based list indices, not a field name or a component key. Use `key()` separately when you need to [address the entry](01-overview.md#addressing-components).

Use `0`, `1`, `2` and so on for list indices. A segment such as `01` or `+1` can select a literal map key, but not a list item. Entry names and data paths must not contain empty or whitespace-only segments. `TextEntry::make()` also rejects names like `___` or `profile.---` that would generate a blank label.

Authorize access before returning data. Filament sends the resolved value, not the source array or object. Select a string, finite number, boolean or `null`. Selecting an entire record or list raises a `LogicException`.

Filament sends integers outside JavaScript's safe range (±9,007,199,254,740,991) as decimal strings so the browser preserves every digit. PHP callbacks still receive the integer.

With a fixed setting or server callback, `hidden()` and `visible()` can withhold the entry's props and children. They do not authorize data access. An expression-hidden entry still reaches the browser, including links and child schemas. Every branch of a browser expression is visible to the user.

<DynamicSetting language="php" methods="hidden() visible()" expressions="browser" />

## Sharing data and label settings

Use `data()` on a `Schema` to share an array across entries. A child schema can use `dataPath()` to read from part of that array. Set `inlineLabel()` on a schema to put labels beside values by default:

```php
use Filament\Schema;
use Filament\Schema\Components\TextEntry;
use Filament\Schema\Components\Section;

Schema::make()
    ->data([
        'account' => ['name' => 'Acme', 'contacts' => [['name' => 'Ada', 'city' => 'Bath']]],
    ])
    ->dataPath('account')
    ->inlineLabel()
    ->components([
        TextEntry::make('name'),
        Section::make('Primary contact')
            ->schema(Schema::make()
                ->dataPath('contacts.0')
                ->components([
                    TextEntry::make('name'),
                    TextEntry::make('city')
                        ->inlineLabel(false),
                ])),
    ]);
```

The outer name is “Acme”. The inner name is “Ada” because the prefixes combine to `account.contacts.0`. These paths do not change component keys or form state paths. Neither the array nor the subject fills any fields.

Calling `data()` or `fromState()` replaces the inherited source and prefix. The last call wins and the schema's own `dataPath()` still applies. Use `fromState(false)` to read from the subject again.

These schema settings are fixed. For request-specific data, return a configured `Schema` from a [child schema callback](01-overview.md#resolving-child-schemas). Settings pass through layouts to their children, including repeater items. Named slots inherit the surrounding settings, not changes made to their owner's body schema. A form starts fresh, even inside a section. Configure its own schema to share data or label settings inside it.

Use `inlineLabel(false)` on a child schema or individual entry to override an inherited `true`. Pass `null` to any of these schema settings or an entry's `inlineLabel()` to restore inheritance.

## Setting defaults and placeholders

Use `state()` to override the schema's source for one entry. This sets what the entry displays without writing to the form. If the state is missing, `null`, empty or only Unicode whitespace, `default()` supplies the entry's state. A blank default resolves to `null`. Use `placeholder()` to display a hint when the state is still `null`:

```php
use Filament\Schema\Components\TextEntry;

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

By default, the entry looks up its name on the nearest [subject](../04-forms/06-subjects.md), even when a field has the same name. `dataPath()` prefixes the lookup on that object. A missing path in a supplied array does not fall back to the subject.

Each segment selects a literal key or property. On an `ArrayAccess` object, a matching offset takes precedence over a public property of the same name.

For example, in an authenticated panel, bind the signed-in user to a section. Bind one of their posts to a nested entry, checking access before returning the post:

```php
use App\Models\Post;
use App\Models\User;
use Filament\Schema\Components\TextEntry;
use Filament\Schema\Components\Section;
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

In a [relationship repeater](../04-forms/07-persistence.md), each existing item supplies its own related subject. A new item may not have an object yet. Do not use browser-supplied item keys or form values as proof of access.

## Reusing a value in callbacks

Call `getState($context)` to calculate an entry's value in the current scope, including its default. For example, hide an unassigned plan and add support instructions for a particular plan:

```php
use Filament\Context;
use Filament\Schema;
use Filament\Schema\Components\TextEntry;
use Filament\Schema\Components\Text;

$plan = TextEntry::make('plan');

Schema::make()
    ->data(['plan' => 'Enterprise'])
    ->components([
        $plan
            ->visible(static fn (Context $context): bool => $plan->getState($context) !== null)
            ->slot('belowContent', static fn (Context $context): array => $plan->getState($context) === 'Enterprise'
                ? [Text::make('Contact your dedicated support team.')]
                : []),
        Text::make('Choose a plan to continue.')
            ->visible(static fn (Context $context): bool => $plan->getState($context) === null),
    ]);
```

This works in visibility, body, slot and sibling callbacks without rendering the entry or creating a field. Each explicit call repeats the calculation with the caller's data and subject. It does not resolve another component's subject, check its visibility or authorize access. Keep calculations read-only. In presentation callbacks use `$state` instead to reuse the value already calculated for rendering.

In a repeater's `deletable()` and `duplicable()` callbacks, `getState($context)` uses the individual item's schema settings both when displaying the controls and when checking a requested operation.

## Presenting the value

Use `label()` to override the label generated from the last path segment. A blank label restores the generated one. Use `hiddenLabel()` to hide it visually while keeping an accessible name. Use `inlineLabel()` to place a visible label beside the value:

```php
use Filament\Forms\Alignment;
use Filament\Schema\Components\TextEntry;

TextEntry::make('account_owner')
    ->state('Ada')
    ->label('Owner')
    ->inlineLabel()
    ->alignment(Alignment::End)
    ->tooltip('View profile')
    ->url('/people/42')
    ->openUrlInNewTab();
```

Choose `Alignment::Start` (the default), `Alignment::Center` or `Alignment::End`. Pass `false` to undo any of the flags. Keep essential information visible rather than relying on a tooltip.

Only the value or placeholder becomes a link. The UI limits links to relative and HTTP(S) URLs. Validate destinations in your application, including which hosts are allowed. Setting a URL, tooltip or placeholder to `null` or `''` clears it.

<DynamicSetting language="php" methods="label() hiddenLabel() inlineLabel() alignment() url() openUrlInNewTab()" expressions="browser" />

## Showing entries alongside fields

An entry does not create form state, validate, submit or save a value. Use `fromState()` on a schema to preview edits without a server request. Here the first entry keeps showing “Bath” while the preview follows the field:

```php
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Schema;
use Filament\Schema\Components\Section;
use Filament\Schema\Components\TextEntry;

Form::make('edit')
    ->subject((object) ['city' => 'Bath'])
    ->fillUsing(static fn (): array => ['city' => 'Bath'])
    ->schema([
        TextEntry::make('city')->label('Original city'),
        TextInput::make('city'),
        Section::make('Preview')
            ->schema(Schema::make()->fromState()->components([
                TextEntry::make('city')->default('Unknown'),
            ])),
    ]);
```

Filament reads the entry name after any `dataPath()` prefix, relative to the current state container. In a repeater, that means the current item. The prefix doesn't apply to `Expression::state()`. Only declared fields sent to the browser can supply a direct preview value. Undeclared paths, record identifiers carried as repeater metadata, withheld fields, lists and objects count as missing. Filament never falls back to shared data or a subject.

While Filament builds the schema or decides visibility, it doesn't yet know which fields it can show. In those callbacks, `getState($context)` treats a direct `fromState()` lookup as missing and applies the default. To make a decision using the form state itself, read it explicitly with `$context->get('city')`.

Use expressions in `state()` and `default()` to calculate a preview without `live()` or `fromState()`. Here the browser shows “Local” for York, “Courier” for Bath and “Standard” for other cities:

```php
use Filament\Expression;
use Filament\Schema\Components\TextEntry;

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

A `default()` callback keeps the entire value server-side so Filament calls it only when needed. A `state()` callback also runs only on the server. Here the label follows an expression in the browser, while the summary updates when the [live field](../04-forms/05-live-updates.md) triggers a server render:

```php
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Schema\Components\TextEntry;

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

## Adding components around an entry

Use `slot()` to place components around the label or value. The body passed to `schema()` follows the `belowContent` slot:

```php
use Filament\Schema\Components\TextEntry;
use Filament\Schema\Components\Text;

TextEntry::make('contact')
    ->key('contact')
    ->state('Ada')
    ->slot('belowLabel', [Text::make('Primary contact')])
    ->schema([Text::make('Available on weekdays')]);
```

Use `aboveLabel`, `beforeLabel`, `afterLabel` and `belowLabel` around the label, or `aboveContent`, `beforeContent`, `afterContent` and `belowContent` around the value. The usual [slot and key rules](01-overview.md#composing-section-headers-and-footers) apply. Fields you place in a slot or the body still belong to the surrounding form.

<DynamicSetting language="php" methods="schema() slot()" expressions="none" />

## Creating a custom entry

Extend `Entry` and add your props to `parent::getProps($context)`. This keeps the resolved value, label and other presentation settings. Use `$props['state']` from the parent result if a new setting needs the value, rather than resolving it again:

```php
use Filament\Context;
use Filament\Schema\Components\Entry;

class Score extends Entry
{
    protected int $maximum = 10;

    public function maximum(int $maximum): static
    {
        $this->maximum = $maximum;

        return $this;
    }

    public function getType(): string
    {
        return 'score';
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);

        return [...$props, 'maximum' => $this->maximum];
    }
}

Score::make('rating')
    ->state(4)
    ->maximum(5);
```

Register the matching [React renderer for `score`](../../../ui/docs/07-entries.md#creating-a-custom-entry). It extends `EntryProps` with `maximum` and uses `Entry` to render the common settings, slots and children. Custom entries support the same keys, visibility and [server methods](01-overview.md#adding-server-methods) as other schema components.

If you override `getState()`, Filament uses your result for rendering and presentation callbacks. The browser can't run your PHP code, so the value only updates on a server render.
