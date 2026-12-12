---
title: Read-only entries
---

## Introduction

Use `TextEntry` to display a labelled value as plain text anywhere in a [schema](01-overview.md). For example, show the first contact's name from an array:

```php
use Filament\Schema\Components\TextEntry;

TextEntry::make('customer.contacts.0.display_name')
    ->data([
        'customer' => ['contacts' => [['display_name' => 'Ada']]],
    ]);
```

The entry displays “Ada” under “Display name”. Its name is a dot-separated lookup path with zero-based list indices, not a field name or a component key. Use `key()` separately when you need to [address the entry](01-overview.md#addressing-components).

Use `0`, `1`, `2` and so on for list indices. A segment such as `01` or `+1` can select a literal map key, but not a list item. Entry names and data paths must not contain empty or whitespace-only segments. `TextEntry::make()` also rejects names like `___` or `profile.---` that would generate a blank label.

Authorize access before returning data. Filament sends the resolved value, not the source array or object. Select a string, finite number, boolean or `null`. Selecting an entire record or list raises a `LogicException`.

Filament sends integers outside JavaScript's safe range (±9,007,199,254,740,991) as decimal strings so the browser preserves every digit. PHP callbacks still receive the integer.

<DynamicSetting language="php" methods="data()" expressions="none" />

With a fixed setting or server callback, `hidden()` and `visible()` can withhold the entry's props and children. They do not authorize data access. An expression-hidden entry still reaches the browser, including links and child schemas. Every branch of a browser expression is visible to the user.

<DynamicSetting language="php" methods="hidden() visible()" expressions="browser" />

## Sharing data and label settings

Use `entryData()` on a `Schema` to share an array across entries. A child schema can use `entryDataPath()` to read from part of that array. Set `inlineLabel()` on a schema to put labels beside values by default:

```php
use Filament\Schema;
use Filament\Schema\Components\TextEntry;
use Filament\Schema\Components\Section;

Schema::make()
    ->entryData([
        'account' => ['name' => 'Acme', 'contacts' => [['name' => 'Ada', 'city' => 'Bath']]],
    ])
    ->entryDataPath('account')
    ->inlineLabel()
    ->components([
        TextEntry::make('name'),
        Section::make('Primary contact')
            ->schema(Schema::make()
                ->entryDataPath('contacts.0')
                ->components([
                    TextEntry::make('name'),
                    TextEntry::make('city')
                        ->inlineLabel(false),
                ])),
    ]);
```

The outer name is “Acme”. The inner name is “Ada” because the prefixes combine to `account.contacts.0`. These paths do not change component keys or form state paths. Setting `entryData()` on a child starts a new data root. An entry's own `data()` ignores all inherited data and prefixes.

These schema settings are fixed. For request-specific data, return a configured `Schema` from a [child schema callback](01-overview.md#resolving-child-schemas). Settings pass through layouts to their children, including repeater items. Named slots inherit the surrounding settings, not changes made to their owner's body schema. A form starts fresh, even inside a section. Configure its own schema to share data or label settings inside it.

Use `inlineLabel(false)` on a child schema or individual entry to override an inherited `true`. Pass `null` to any of these schema settings or an entry's `inlineLabel()` to restore inheritance.

## Setting defaults and placeholders

Use `value()` to supply a value directly. A `default()` becomes the actual value if the selected value is missing, `null`, empty or only Unicode whitespace. A blank default resolves to `null`. A `placeholder()` is only a display hint when the value is still `null`:

```php
use Filament\Schema\Components\TextEntry;

TextEntry::make('plan')
    ->value(null)
    ->default('Standard')
    ->tooltip(static fn (string $value): string => "Current plan: {$value}");

TextEntry::make('account_manager')
    ->placeholder('Unassigned');
```

Even `value(null)` skips the lookup, regardless of whether you call `data()` before or after it. Zero, `'0'` and `false` keep their values and do not trigger the default or placeholder. Nonblank text keeps its surrounding spaces. Filament evaluates a default callback only when needed. Presentation callbacks such as `tooltip()` receive the resolved `$value`, including a default but never a placeholder.

<DynamicSetting language="php" methods="value() default()" expressions="server" />

<DynamicSetting language="php" methods="placeholder() tooltip()" expressions="browser" />

## Reading a subject and related data

Without `value()`, `data()` or inherited `entryData()`, the entry looks up its name on the nearest [subject](../04-forms/06-subjects.md). An `entryDataPath()` without an array prefixes the lookup on that object. Pass `data(null)` to restore the surrounding lookup. A missing path in a supplied array does not fall back to the subject.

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

The nested resolver receives the user. Once it returns, the entry's `$subject` is the post and `$parentSubject` is the user. You can also calculate a value with `value(static fn (Post $subject): string => $subject->title)` or read an authorized relationship in that callback. Load the relationships you need before rendering to avoid a query per entry.

<DynamicSetting language="php" methods="subject()" expressions="none" />

In a [relationship repeater](../04-forms/07-persistence.md), each existing item supplies its own related subject. A new item may not have an object yet. Do not use browser-supplied item keys or form values as proof of access.

## Reusing a value in callbacks

Call `getValue($context)` to calculate an entry's value in the current scope, including its default. For example, hide an unassigned plan and add support instructions for a particular plan:

```php
use Filament\Context;
use Filament\Schema;
use Filament\Schema\Components\TextEntry;
use Filament\Schema\Components\Text;

$plan = TextEntry::make('plan');

Schema::make()
    ->entryData(['plan' => 'Enterprise'])
    ->components([
        $plan
            ->visible(static fn (Context $context): bool => $plan->getValue($context) !== null)
            ->slot('belowContent', static fn (Context $context): array => $plan->getValue($context) === 'Enterprise'
                ? [Text::make('Contact your dedicated support team.')]
                : []),
        Text::make('Choose a plan to continue.')
            ->visible(static fn (Context $context): bool => $plan->getValue($context) === null),
    ]);
```

This works in visibility, body, slot and sibling callbacks without rendering the entry or creating a field. Each explicit call repeats the calculation with the caller's data and subject. It does not resolve another component's subject, check its visibility or authorize access. Keep calculations read-only. In presentation callbacks use `$value` instead to reuse the value already calculated for rendering.

In a repeater's `deletable()` and `duplicable()` callbacks, `getValue($context)` uses the individual item's schema settings both when displaying the controls and when checking a requested operation.

## Presenting the value

Use `label()` to override the label generated from the last path segment. A blank label restores the generated one. Use `hiddenLabel()` to hide it visually while keeping an accessible name. Use `inlineLabel()` to place a visible label beside the value:

```php
use Filament\Forms\Alignment;
use Filament\Schema\Components\TextEntry;

TextEntry::make('account_owner')
    ->value('Ada')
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

An entry does not create form state, validate, submit or save a value. To display an edit in progress, read the field explicitly. Here, the label follows an [expression](02-expressions.md) in the browser. The summary updates when the [live field](../04-forms/05-live-updates.md) triggers a server render:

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
            ->value(static fn (Context $context): string => 'City: ' . $context->getString('city'))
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
    ->value('Ada')
    ->slot('belowLabel', [Text::make('Primary contact')])
    ->schema([Text::make('Available on weekdays')]);
```

Use `aboveLabel`, `beforeLabel`, `afterLabel` and `belowLabel` around the label, or `aboveContent`, `beforeContent`, `afterContent` and `belowContent` around the value. The usual [slot and key rules](01-overview.md#composing-section-headers-and-footers) apply. Fields you place in a slot or the body still belong to the surrounding form.

<DynamicSetting language="php" methods="schema() slot()" expressions="none" />

## Creating a custom entry

Extend `Entry` and add your props to `parent::getProps($context)`. This keeps the resolved value, label and other presentation settings. Use `$props['value']` from the parent result if a new setting needs the value, rather than resolving it again:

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
    ->value(4)
    ->maximum(5);
```

Register the matching [React renderer for `score`](../../../ui/docs/07-entries.md#creating-a-custom-entry). It extends `EntryProps` with `maximum` and uses `Entry` to render the common settings, slots and children. Custom entries support the same keys, visibility and [server methods](01-overview.md#adding-server-methods) as other schema components.
