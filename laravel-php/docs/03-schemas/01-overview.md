---
title: Overview
---

## Introduction

A schema arranges components inside a page or another component. You can use sections, text, [unordered lists](#showing-an-unordered-list), [infolist entries](../05-infolists/01-overview.md), [forms and fields](../04-forms/01-overview.md), or your own components. For example, a section groups content under a heading:

```php
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Section::make('Welcome')
    ->description('Everything you need to run the site.')
    ->schema([
        Text::make('Choose a page from the navigation to get started.'),
    ]);
```

Sections accept `heading()` and nullable `description()` settings; an empty description is sent as `null`. Text accepts `content()`. Content is plain text and is escaped by React, not rendered as HTML.

Schema components live in `Filament\Schemas\Components`; form components and their field base class live in `Filament\Forms\Components`. Non-component helpers keep their own namespaces, such as `Filament\Forms\Get`, `Filament\Forms\FormState` and `Filament\Forms\SelectOption`.

<DynamicSetting language="php" methods="heading() description() content()" expressions="browser" />

### Configuring section presentation

Sections use an `h2` heading by default. Choose `HeadingLevel::H1` through `HeadingLevel::H6` to match the document hierarchy, independently of typography:

```php
use Filament\Schemas\Components\Section;
use Filament\Schemas\HeadingLevel;

Section::make('Billing')
    ->headingLevel(HeadingLevel::H3);
```

<DynamicSetting language="php" methods="headingLevel()" expressions="browser" />

Sections do not infer heading levels from nesting. Unsupported expression results raise a configuration error on the server.

Use `aside()` to place the heading and description beside the content card when the section is at least `64rem` wide (1024px at the default root font size). Below that width they stack above the card in reading order. This depends on the section's width, not the viewport:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Billing')
    ->description('Choose where invoices are sent.')
    ->aside()
    ->schema([
        TextInput::make('billing_email')
            ->email(),
    ]);
```

<DynamicSetting language="php" methods="aside()" expressions="browser" />

Use `aside(false)` to restore a standard card. This setting does not configure columns inside the section.

Use `Section::make()` or an empty heading for a card without a heading. The header disappears when its heading, description and header components are all empty, including with `aside()`, unless the section is collapsible and needs a disclosure button. Changing presentation preserves field values.

## Collapsing sections

Use `collapsible()` to let the user expand and collapse a section, and `collapsed()` to start it collapsed:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

Section::make('Billing')
    ->key('billing')
    ->collapsible(true)
    ->collapsed(true)
    ->collapsePersistenceKey('billing-preferences')
    ->schema([TextInput::make('billing_email')->email()]);
```

Both flags default to `false`. Each setter replaces only its own setting: `collapsed(true)` does not enable `collapsible()`, and `collapsible(false)` does not reset the initial collapsed state. `collapsed()` is an initial presentation default, not a command that overrides the user's browser choice on every server response.

<DynamicSetting language="php" methods="collapsible() collapsed() collapsePersistenceKey()" expressions="browser" />

Persistence is opt-in. Give the section an explicit, stable `key()` and a nonempty `collapsePersistenceKey()`. The browser scopes that identity by panel ID, page URL pathname and the section's absolute component key; headings never provide identity. Changing the heading does not reset the preference. Use distinct keys for distinct sections, and change the persistence identity when you intentionally want a fresh preference. A `null` (the default) or empty persistence key means no browser storage.

Inside a repeater, the absolute component key includes the item key. If item keys come from list positions, a different record may inherit the preference after you reorder and reload the list. Only persist a per-record preference when the item key stays with the record.

The browser remembers the user's expansion choice in `localStorage` on a best-effort basis. Storage can be unavailable or cleared; it is not server-side or cross-device state. A remembered choice takes precedence over the initial collapsed default. Do not put secrets in persistence identities.

Collapsing is presentation only, not authorization or lazy loading. The server still builds the children, including header and footer schemas, and their fields still fill, validate and submit. Protect sensitive data with server authorization rather than collapsing it.

## Composing section headers and footers

Use `header()` to add components below the heading and description, and `footer()` to add them below the body:

```php
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Section::make('Billing')
    ->key('billing')
    ->header([
        Text::make('Monthly plan')
            ->key('summary'),
    ])
    ->schema([Text::make('Your current subscription.')])
    ->footer([
        Text::make('Prices exclude tax.')
            ->key('summary'),
    ]);
```

Both methods accept an array, a `Schema` with its own columns, or a server callback returning either. The last call replaces that position without changing the body or other positions; `[]` clears it. Slot callbacks read the owner's child state scope and receive the owning section as `$component`. Callbacks on components inside a slot read the slot's nested scope. Browser expressions belong on those components, not on the schema itself.

Give sections distinct keys when they share slot names under the same keyed ancestor. Use separate state paths too when their fields have the same name; a key alone does not change state paths.

Header and footer components support the same field settings, hooks and methods as body components. The position's name adds a level to keys and state paths: the summaries above have keys `billing.header.summary` and `billing.footer.summary`. Inside a section with `statePath('billing')`, a header field named `note` has state path `billing.header.note`; its callback reads `../mode` to reach a body field named `mode`. Fields still belong to the enclosing form, including inside repeater items.

Custom layout components use `slot('name', $schema)` and render named content through the [shared registry](../../../ui/docs/03-custom-components.md#rendering-named-slots). Names start with an ASCII letter and contain only ASCII letters, digits, underscores or hyphens. Give body components different keys from the slot containers; duplicate absolute keys fail as usual. Built-in fields, forms and `Text` do not accept named slots. Additional section positions are not included. Use [actions](03-actions.md) to add links, buttons and modal editors to any schema.

## Coloring text

You may set a text's semantic color using `color()`:

```php
use Filament\Schemas\Components\Text;

Text::make('Published')
    ->color('success');
```

Choose `gray` (the default), `primary`, `success`, `info`, `warning`, or `danger`. Pass `null` to restore `gray`. Include meaningful text rather than conveying a status through color alone. If you override the palettes, preserve readable contrast against their backgrounds.

You can also use the `Color` enum for semantic colors and Tailwind CSS 4.1 palettes such as `Color::Indigo`. Use `Color::Gray` to reset to the theme's neutral text.

```php
use Filament\Color;
use Filament\Schemas\Components\Text;

Text::make('Featured')
    ->color(Color::Indigo);
```

<DynamicSetting language="php" methods="color()" expressions="browser" />

For example, you may change the color when a field's value changes:

```php
use Filament\Expression;
use Filament\Schemas\Components\Text;

Text::make('Publication status')
    ->color(Expression::when(
        Expression::state('status')->is('published'),
        then: 'success',
        otherwise: 'warning',
    ));
```

### Using custom colors

[Define your custom colors in your stylesheet](../../../ui/docs/06-colors.md#defining-stylesheet-values-and-surfaces), then pass a name such as `'navy'` or a case from your own string-backed enum. You don't need to register colors in PHP. Check contrast in both modes, especially when specifying exact colors.

```php
use Filament\Schemas\Components\Text;

enum PlanColor: string
{
    case Enterprise = 'navy';
}

Text::make('Enterprise')
    ->color(PlanColor::Enterprise)
    ->badge();
```

Callbacks and expressions can also return names or enum cases. Expressions use each case's JSON representation. If your enum customizes that representation, pass the backing value instead, such as `PlanColor::Enterprise->value`.

Names must start with a lowercase ASCII letter and contain only lowercase ASCII letters, digits and hyphens. Filament checks the resolved name when rendering, not whether the stylesheet defines it.

## Sizing and weighting text

You may set the font size and weight independently:

```php
use Filament\Schemas\Components\Text;

Text::make('Publication summary')
    ->size('lg')
    ->weight('semibold');
```

Sizes are `xs`, `sm`, `md`, `lg`, and `xl`. Weights are `normal`, `medium`, `semibold`, and `bold`. Pass `null` to restore the theme's defaults: body size and normal weight for text, or caption size and medium weight for badges.

<DynamicSetting language="php" methods="size() weight()" expressions="browser" />

Unsupported color, size or weight values fail rendering with an error that includes the rejected value. This also applies to values returned by callbacks or expressions.

## Showing text as a badge

You may present text as a noninteractive badge:

```php
use Filament\Schemas\Components\Text;

Text::make('Published')
    ->color('success')
    ->badge();
```

Badges use the theme's badge typography and color palettes unless you override them. They are not buttons or links, receive no keyboard focus and do not announce updates as a live region. Content remains escaped text. Use an interactive component when the user needs to do something.

The `badge()` setting defaults to `false`. Pass `false` to return to ordinary text. See the [shared UI text props](../../../ui/docs/02-pages-and-schemas.md#receiving-text-props) for the frontend contract.

<DynamicSetting language="php" methods="badge()" expressions="browser" />

## Showing an unordered list

Use `UnorderedList` to show one bullet for each visible component in its `schema()`. Use `Text` for plain, escaped strings. A section or a custom component with its own children still counts as one item:

```php
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\UnorderedList;

UnorderedList::make()
    ->size('md')
    ->schema([
        Text::make('Daily backups'),
        Text::make('Priority support')
            ->size('lg'),
    ]);
```

The list's `size()` controls the bullets independently of each item's [text size](#sizing-and-weighting-text). It accepts the same sizes and defaults to the theme's body size. Pass `null` to restore the default.

<DynamicSetting language="php" methods="size()" expressions="browser" />

To change the items with the request, pass a [callback to `schema()`](#resolving-child-schemas). Give each item a stable [key](#addressing-components), such as `key('backups')`, so it keeps its identity when items move. The list shares the surrounding context and adds no form state or persistence of its own.

Put fields in `schema()`. The [built-in list renderer](../../../ui/docs/02-pages-and-schemas.md#rendering-unordered-lists) doesn't display named slots, but the form can still validate and submit fields in them.

Filament omits the list if its schema is empty or you hide every item. To avoid empty list items, use [`hidden()`](#hiding-components) on custom components instead of hiding their content in React.

Only include data the user may see. Give custom content meaningful text and accessible names for any controls.

<DynamicSetting language="php" methods="schema()" expressions="none" />

## Configuring the layout

Call `columns()` and `gap()` directly on a section, unordered list, form, repeater or custom layout component. This section stacks the fields on small screens. From `48rem` wide, the names sit side by side and the email address takes the full row:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Gap;

Section::make('Contact')
    ->columns(['md' => 2])
    ->gap(Gap::Compact)
    ->schema([
        TextInput::make('first_name'),
        TextInput::make('last_name'),
        TextInput::make('email')
            ->email()
            ->columnSpanFull(),
    ]);
```

Each layout arranges only its immediate children. On a repeater or [repeatable entry](../05-infolists/02-repeatable-entry.md#arranging-items-in-a-grid), the layout applies inside each item, not to the list of items. Use `grid()` on a repeatable entry to arrange the items themselves. The default is one column and normal spacing. `Text`, `TextInput`, `Select` and `Action` have no inline children, so they reject child layouts. Use `columnSpan()` to set their width instead. To lay out an action's modal content, pass a `Schema` with its own columns and gap to `Action::schema()`.

You can also pass a `Filament\Schema` instead of an array, for example `Schema::make()->columns(2)->components([...])`. Use this for a page or a named slot, which has its own layout independent of the section body.

A setting on the component overrides just that setting on the schema, even if a callback returns the schema. For example, `->gap(Gap::None)` keeps the schema's columns whether you call it before or after `schema()`.

### Setting responsive columns and spans

Use `columns()` for the number of columns inside a component and `columnSpan()` for how many it occupies in its parent. Both start at one. Each breakpoint applies from its minimum viewport width until the next breakpoint you set: `default` (all widths), `sm` (`40rem`), `md` (`48rem`), `lg` (`64rem`), `xl` (`80rem`) and `2xl` (`96rem`). For example, `columns(['md' => 2, 'xl' => 3])` uses two columns from `48rem` and three from `80rem`.

Use `columnSpan(['md' => 2, 'xl' => 'full'])` to span two columns from `md` and the entire row from `xl`. A span never exceeds the available columns. `columnSpanFull()` is shorthand for `columnSpan(['default' => 'full'])`. Set a form's span on the form itself, independently of the columns inside it. Keep components in reading and keyboard order; spans do not reorder them.

Use positive integers for counts, or `'full'` for a span at a breakpoint. Breakpoint arrays cannot be empty. A single integer starts at `lg`: `columns(2)` and `columnSpan(2)` are shorthand for passing `['lg' => 2]`. Each call replaces the entire setting. Pass `1` to reset it, or specify `1` at a breakpoint to return to one column from that width.

### Adjusting the gap

Use `gap(Gap::Compact)` to halve the space between rows and columns, `gap(Gap::None)` to remove it, or `gap(Gap::Default)` to restore normal spacing. This does not change the column count.

Columns, spans and gaps take fixed values. To vary the layout with form state, return a `Schema` from a [child schema callback](#resolving-child-schemas). Configure the schema before passing it to a component: later changes to its columns, gap or component list do not update that component. Layout does not change keys, state paths, subjects, form boundaries or persistence.

## Resolving settings from the request

Content, text styling, headings, descriptions, visibility and child schemas may use callbacks. Request only the arguments you need, in any order. Filament injects the current `Context`, native Laravel `Request` and component by type or by the names `$context`, `$request` and `$component`. Other class dependencies resolve through Laravel's container:

```php
use Filament\Schemas\Components\Text;
use Illuminate\Http\Request;

Text::make(static fn (Request $request): string => $request->user()->name);
```

Named injections take precedence over type resolution; use another parameter name if it is an application service rather than a Filament utility. Unresolved parameters use their declared defaults, or fail with a resolution exception when required. Use single class types for type injection; union and intersection types do not select contextual objects or container services.

Protect this example's panel with authentication middleware. Callbacks run when the page renders, not when the panel registers, and their resolved values are not cached between requests. Inside a form, callbacks also read its [current state](../04-forms/01-overview.md#field-callbacks). Settings that depend only on form values can use [expressions](02-expressions.md) to update in the browser without a request.

## Addressing components

Use `key()` to give a component an identity. Keys nest, but components without a key add nothing to their children's keys:

```php
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;

Section::make('Settings')
    ->key('settings')
    ->schema([
        Text::make('Site configuration')
            ->key('summary'),
    ]);
```

The text's absolute key is `settings.summary`. Duplicate absolute keys are rejected. Keys identify components; they do not select application records or establish relationships.

Use `statePath('address')` on a section to nest its fields and [entries](../05-infolists/01-overview.md#sharing-a-subject-and-nesting-entries). A `city` field uses `address.city` in the form. A `city` entry reads `address.city` from the inherited subject, even outside a form. Binding a new subject on the section or its schema makes the entry read `city` from that subject without changing the field's path.

Keys and state paths are fixed configuration, not callbacks or expressions.

## Hiding components

Use `hidden(true)` or `visible(false)` to hide a component, or pass a callback to either method. A component hidden this way keeps its place in the schema but sends no props or children. Filament skips its content and child-schema callbacks when rendering. [Expression-hidden](02-expressions.md) components still send their content so the browser can show them locally; never use expressions to withhold confidential data.

By default, hidden fields don't submit. A [repeater](../04-forms/04-repeater.md) that opts in with `submittedWhenHidden()` is an exception: Filament resolves its item schemas even while hidden, including nested items. This lets server callbacks read the same protected values when filling, editing and submitting the form. A conditional opt-in also needs these values to evaluate the condition. Filament still withholds the hidden items from the browser.

```php
use Filament\Schemas\Components\Section;
use Illuminate\Http\Request;

Section::make('Administration')
    ->visible(static fn (Request $request): bool => $request->user()?->can('access-admin') ?? false);
```

Your application must still authorize any data it loads. A visibility setting is not a general authorization policy.

<DynamicSetting language="php" methods="hidden() visible()" expressions="browser" />

## Disabling components

Use `disabled(true)` on a section or custom component to disable the fields inside it. The fields keep their server values, and writing methods reject changes.

<DynamicSetting language="php" methods="disabled()" expressions="browser" />

A form nested inside an expression-disabled section does not follow that outer expression in the browser. The server still refuses its submission. Put the expression on fields inside the form, or use a callback on the outer section.

## Resolving child schemas

The same `schema()` method accepts an array or a callback that builds a component's children from the current request. The last call replaces the previous configuration, including when you switch between arrays and callbacks:

```php
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Illuminate\Http\Request;

Section::make('Account')
    ->schema(static fn (Request $request): array => [
        Text::make($request->user()->name),
    ]);
```

Duplicate keys in a dynamic schema fail the request. Page and form schemas stay fixed; put request-dependent children in sections, unordered lists or custom components. Callbacks should only read data; use form [hooks](../04-forms/05-live-updates.md) to change state and a [submit handler](../04-forms/01-overview.md#submitting-a-form) for side effects.

<DynamicSetting language="php" methods="schema()" expressions="none" />

[Repeater item schemas](../04-forms/04-repeater.md#choosing-each-items-fields) also resolve callbacks inside each item. Child schema callbacks may return a `Schema`, including its layout configuration, or an array. `Schema` itself contains fixed components, not a callback. Page and form schemas accept only fixed arrays or `Schema` objects.

Built-in `Text`, `TextInput` and `Select` components do not accept children: a nonempty fixed schema or any `schema()` callback raises a `LogicException`. Use a section to group components instead.

## Building custom components

Extend `Component`, return the frontend type from `getType()`, and return its props from `getProps()`. Filament owns the key, visibility and child schema for built-in and custom components alike:

```php
use Filament\Context;
use Filament\Schemas\Components\Component;

class StatusCard extends Component
{
    public function getType(): string
    {
        return 'status-card';
    }

    public function getProps(Context $context): array
    {
        return ['status' => 'Ready'];
    }
}
```

Resolve your component through Laravel's container, for example `app(StatusCard::class)->key('status')`, then add it to a schema. Register its React renderer through the [shared frontend component registry](../../../ui/docs/03-custom-components.md).

### Owning separately mounted content

Any keyed component can own a named surface. Use `surface()` to register a modal or slideover without a hidden button:

```php
use Filament\Schemas\Components\Text;
use Filament\Schemas\Modal;

app(StatusCard::class)
    ->key('status')
    ->surface('details', Modal::make()
        ->heading('Deployment details')
        ->schema([Text::make('The site is ready to publish.')]));
```

This uses the `StatusCard` class above. Its React renderer opens the content with [`useSurface(componentKey).open('details', arguments)`](../../../ui/docs/03-custom-components.md#opening-owned-surfaces). Names start with an ASCII letter and contain only ASCII letters, digits, underscores or hyphens. Calling `surface()` again with the same name replaces its configuration; passing `null` removes it. A surface is not an ordinary child or named slot: it has a separately mounted instance and, if it contains explicit forms, isolated form drafts.

For a modal editor, call `schema()` on a [writing action](03-actions.md#collecting-input-before-running-an-action). Filament creates an isolated form and passes its validated data to the action. Use `fillForm()` to set opening values. Without an operation, the action displays the schema as read-only content.

For more control, a surface accepts an array, a `Schema` or a read-only callback in the owner's context with captured mount `$arguments`. Place fields inside a form, load values with its fill callback and use `applyUsing()` to pass validated data to the immediate owner. See [editing an isolated draft](03-actions.md#editing-an-isolated-draft-in-a-modal) for callback scopes, footer actions, discard guards and persistence boundaries.

Ordinary rerenders preserve open instances. Change the surface's explicit `key('version')` when replacing it must invalidate existing instances. Removing its owner also disposes its descendants, but browser cancellation cannot roll back server side effects. `lazy(false)` serializes content, including explicit forms: it exposes last-rendered snapshots in the payload and opens without a preparation request, not with a fresh server read. A modal without a body schema prepares during rendering by default; body schemas and callbacks remain lazy unless configured otherwise. Only modal and slideover presentations are implemented, not routed layers, dropdowns or a generic presentation registry.

### Validating custom configuration

Override `validate(): void` to reject invalid configuration with a `LogicException`. Filament calls it at startup and when resolving components, including before form defaults are available. Use `validateFixedSchema(): void` for startup-only checks. Neither method should evaluate request callbacks.

`hasDynamicSchema()` tells you whether `schema()` takes its children from a callback. If a check depends on the resolved children, perform it at render time too. For example, override `validateItemSchema(int $componentCount, array $props): void` to check each item's immediate component count against the collection's resolved props.

### Displaying read-only items

Implement `HasDisplayItems` to repeat your component's `schema()` for each subject. Return the frontend type of the wrapper around each item's children from `getItemType()`. Register both types with the [component registry](../../../ui/docs/03-custom-components.md):

```php
use Filament\Context;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Contracts\HasDisplayItems;
use Filament\Schemas\DisplayItems;

class MemberDirectory extends Component implements HasDisplayItems
{
    public function getType(): string
    {
        return 'directory';
    }

    public function getItemType(): string
    {
        return 'directory-person';
    }

    public function getDisplayItems(Context $context): DisplayItems
    {
        return DisplayItems::make([
            'billing' => ['name' => 'Ada'],
            'support' => ['name' => 'Grace'],
        ]);
    }
}

app(MemberDirectory::class)
    ->schema([TextEntry::make('name')]);
```

Use unique, stable integer or string keys. Each array or object becomes the item's `$subject`. The schema callback can read the keyed collection as `$state`, the original key using `$context->getItemKey()` and the zero-based position using `$context->getItemIndex()`. Only the rendered children and an opaque key reach the browser, not the original key or subject. Authorize the source data before returning it.

To preview a collection field instead, return `DisplayItems::fromState($context, 'members')`. The path is relative to the current form container. Use `../members` for the parent or `/members` for the form root. This enables [previewing](../05-infolists/02-repeatable-entry.md#previewing-a-repeater) inside the items without setting `fromState()` on the surrounding schema. Filament follows the visible collection's keys and order and refreshes the rows after structural changes. Only declared fields sent to the browser supply direct preview values. Browser input does not become the subject.

Both factories accept `limit:` (default `100`). Exceeding it throws a `LogicException`. Item schemas cannot contain fields, forms, actions, action groups, surfaces, persistence relationships or component methods. Named slots on the collection itself render once outside the items.

### Building collection fields

To let a custom component receive files, pass an [upload policy](../04-forms/08-uploads.md) to `upload()`. Your renderer uses the absolute component key, not a separate upload URL. Components without a policy can't receive uploads.

For a custom collection field, implement `getItemSchema(?Context $context = null): ?Filament\Schema`: `null` means a scalar field, while a `Schema`, including an empty one, describes the components and layout inside each item. With no context, return fixed components or an empty schema without running callbacks. With a context, resolve the schema inside that item, using its current values, subject, stable `getItemKey()` and zero-based `getItemIndex()`. For example, return `$this->getSchema($context)` to use the inherited `schema()` setting. Filament applies columns to the generated item, not to the list of items.

If you build different children based on `$context` directly in `getItemSchema()`, override `hasDynamicSchema(): bool` to return `true`. This lets a partial render refresh a nested collection's headings along with its rows. Filament detects callbacks passed to `schema()` automatically.

Each item renders as a `collection-item` with its key in the `item` prop. Override `getItemType(): string` to use your own item renderer. Return additional props from `getItemProps(Context $context): array`. You can't replace `item` with a prop or expression. The built-in repeater supplies its own `repeater-item` type and action settings.

In `getItemProps()`, the context is inside one item. When evaluating a setting on the collection itself, pass the collection state explicitly, for example `$context->prop('deletable', $this->isDeletable, $this, ['state' => $context->get('../')])`. This keeps `$get` relative to the item while `$state` contains the collection.

If each item holds one field, return its name from `getSimpleItem(): ?string`. Filament fills the collection from a flat list of that field's values and submits one, while each item still holds the field under its name during a request. Return `null` for ordinary items that hold arrays of fields. Simple items cannot carry record identity or map a relationship.

### Adding server methods

Register named methods with `methods()`. Reading methods get an isolated state copy and return only a result. A writing method runs pending field hooks first, sends its state changes back and renders the form again:

```php
use Filament\Context;
use Filament\Forms\Set;
use Filament\Schemas\Method;

app(StatusCard::class)
    ->key('status')
    ->methods([
        'preview' => Method::make(static fn (Context $context): string => $context->getString('name')),
        'reset' => Method::write(static function (Set $set): void {
            $set('name', 'Untitled');
        }),
    ]);
```

Place this component inside a form with a `name` field to read and update that field. The shared frontend calls its methods through the page's POST methods URL. Hidden components' methods return `404`; disabled components' writing methods return `403`, while reading methods remain available. Methods outside forms have no form state, and writes there do not update other components.

Validate arguments with Laravel validation and authorize every action using the request, not browser state. Only registered names are callable; PHP getters and other public methods are not exposed automatically.
