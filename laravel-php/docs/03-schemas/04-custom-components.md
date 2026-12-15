---
title: Custom components
---

## Introduction

You may build your own schema components with a PHP class and a React renderer.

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

### Following expressions

Use `Context::prop()` in `getProps()` to resolve a setting and register its [expression](05-expressions.md) for the browser. Calling `evaluate()` alone resolves an expression only on the server:

```php
use Filament\Context;
use Filament\Expression;
use Filament\Schemas\Components\Component;

class ContactStatus extends Component
{
    public function getType(): string
    {
        return 'contact-status';
    }

    public function getProps(Context $context): array
    {
        return [
            'message' => $context->prop('message', Expression::when(
                Expression::state('email')->isFilled(),
                then: 'Email provided',
                otherwise: 'Email missing',
            ), $this),
        ];
    }
}
```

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

This uses the `StatusCard` class above. Its React renderer opens the content with [`useSurface(componentKey).open('details', arguments)`](../../../ui/docs/06-actions-and-modals.md#opening-a-modal-from-a-custom-component). Names start with an ASCII letter and contain only ASCII letters, digits, underscores or hyphens. Calling `surface()` again with the same name replaces its configuration; passing `null` removes it. A surface is not an ordinary child or named slot: it has a separately mounted instance and, if it contains explicit forms, isolated form drafts.

For a modal editor, call `schema()` on a [writing action](../06-actions/01-overview.md#collecting-input-before-running-an-action). Filament creates an isolated form and passes its validated data to the action. Use `fillForm()` to set opening values. Without an operation, the action displays the schema as read-only content.

For more control, a surface accepts an array, a `Schema` or a read-only callback in the owner's context with captured mount `$arguments`. Place fields inside a form, load values with its fill callback and use `applyUsing()` to pass validated data to the immediate owner. See [editing an isolated draft](../06-actions/02-modals.md#editing-an-isolated-draft-in-a-modal) for callback scopes, footer actions, discard guards and persistence boundaries.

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
