---
title: Custom components
---

## Introduction

You may build your own schema components with a PHP class and a React renderer.

## Building custom components

Extend `Component`, and return the type of its React renderer from `getType()` and its props from `getProps()`:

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

Create it with `app(StatusCard::class)` and add it to a schema. It has the other components' settings, such as `key()`, `hidden()` and `schema()`. Register its React renderer under the same type, as the [UI documentation](../../../ui/docs/03-custom-components.md) explains.

### Saving fields through a relationship

To use `relationship()` on a custom layout, add the `Filament\Schemas\Concerns\EntanglesStateWithSingularRelationship` trait. Its fields load and save through the [related record](../forms/persistence#saving-owned-relationships) just as they do in a section:

```php
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Concerns\EntanglesStateWithSingularRelationship;

class AddressCard extends Component
{
    use EntanglesStateWithSingularRelationship;

    public function getType(): string
    {
        return 'address-card';
    }
}

app(AddressCard::class)
    ->relationship('shippingAddress')
    ->schema([
        TextInput::make('city'),
        TextInput::make('country'),
    ]);
```

### Following expressions

To let a prop follow an [expression](expressions) in the browser, resolve it with `$context->prop()` in `getProps()`. `evaluate()` resolves an expression only on the server:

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

You may give a keyed component a named surface, a modal or slideover without a button, using `surface()`. Unlike a slot, a surface is mounted separately, and its forms have their own drafts:

```php
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Modal;

app(StatusCard::class)
    ->key('status')
    ->surface('details', Modal::make()
        ->heading('Deployment details')
        ->schema([Text::make('The site is ready to publish.')]));
```

Its React renderer opens the surface with [`useSurface(componentKey).open('details', arguments)`](../../../ui/docs/06-actions-and-modals.md#opening-a-modal-from-a-custom-component). A name starts with an ASCII letter and contains only ASCII letters, digits, underscores and hyphens. Pass `null` to remove a surface. Its owner can't register methods named `prepareSurface`, `readSurface`, `surface` or `applySurface`.

Open surfaces stay open when the page renders again. To replace open instances when the content changes, change the surface's `key()`. `lazy(false)` sends the content, including its forms' values, with the page instead of loading it when the surface opens.

### Validating custom configuration

You may reject invalid configuration by overriding `validate()` and throwing a `LogicException`. Filament calls it at startup and when it resolves components, so it shouldn't run request callbacks:

```php
use Filament\Context;
use Filament\Schemas\Components\Component;
use LogicException;

class DismissibleBanner extends Component
{
    public function getType(): string
    {
        return 'dismissible-banner';
    }

    public function getProps(Context $context): array
    {
        return [];
    }

    public function validate(): void
    {
        if ($this->getKey() === null) {
            throw new LogicException('A dismissible banner remembers its dismissal, so it needs a key.');
        }
    }
}
```

Use `validateFixedSchema()` for checks that only run at startup.

`hasDynamicSchema()` tells you whether `schema()` takes its components from a callback. A check of those components must also run when the component renders.

### Displaying read-only items

Implement `HasDisplayItems` to repeat your component's `schema()` for each item. Return the type of the wrapper around each item's children from `getItemType()`, and register a [React renderer](../../../ui/docs/03-custom-components.md) for both types:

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

Give each item a unique, stable integer or string key. Each array or object becomes its children's `$subject`, and callbacks can read its key using `$context->getItemKey()` and its position using `$context->getItemIndex()`. Only the rendered children reach the browser, not the keys or subjects, so authorize the data before returning it.

Item schemas can't contain fields, forms, actions, action groups, surfaces, persistence relationships or component methods. Named slots on the component render once, outside the items.

Set the `columns` property to a breakpoint map, such as `['md' => 2]`, to arrange the items in a grid. `columns()` on the component arranges each item's children.

To [preview](../infolists/repeatable-entry#previewing-a-repeater) a collection field instead, return `DisplayItems::fromState($context, 'members')`. The path is relative to the current form container, so use `../members` for its parent or `/members` for the form root. The rows follow the collection as the user changes it, and only fields sent to the browser supply their values.

Both factories accept a `limit:`, `100` by default, and throw a `LogicException` beyond it. To check each item's number of immediate components against the props, override `validateItemSchema(int $componentCount, array $props)`.

### Reading the page's filters

A custom component may read the [page's filters](../panels/pages#filtering-the-pages-data) in `getProps()` using `$context->getPageFilters()`. Give it a `key()` so Filament can refresh it when the filters change:

```php
use App\Models\Order;
use Filament\Context;
use Filament\Schemas\Components\Component;
use Illuminate\Database\Eloquent\Builder;

class RevenueCard extends Component
{
    public function getType(): string
    {
        return 'revenue-card';
    }

    public function getProps(Context $context): array
    {
        $filters = $context->getPageFilters();

        return [
            'total' => $context->newQuery(Order::class)
                ->when($filters['startDate'] ?? null, static fn (Builder $query, string $date) => $query->whereDate('created_at', '>=', $date))
                ->sum('total'),
        ];
    }
}

app(RevenueCard::class)
    ->key('revenue');
```

The component must be read-only. Its React renderer receives the new props after each refresh, so it doesn't need to read the filters itself.

### Adding server methods

You may add methods that the React renderer calls on the server using `methods()`. `Method::make()` only reads the form's state and returns a result:

```php
use Filament\Context;
use Filament\Schemas\Method;

app(StatusCard::class)
    ->key('status')
    ->methods([
        'preview' => Method::make(static fn (Context $context): string => $context->getString('name')),
    ]);
```

To return props from a method such as `getBadge` for a [lazy-loaded tab badge](tabs#lazy-loading-tab-badges), resolve each setting with `$context->prop()`. Return the values as `props` and any expressions from `$context->getExpressions()` as `expressions`.

Filament reserves `filament:authorizeRealtime`, `filament:refreshSubject`, `filament:authorizeForm` and `filament:refreshForm` for [real-time updates](realtime) and [refreshing a form](../actions/overview#refreshing-a-form). It reserves `filament:presence` for [presence](presence), `filament:refresh` for [polling](polling) and `filament:load` for [lazy loading](overview#lazy-loading-a-read-only-component).

### Changing the form's state from a method

Use `Method::write()` to change the form's state. For example, add this template picker to a form with a `site_name` field and register its [React renderer](../../../ui/docs/03-custom-components.md#changing-the-forms-state-from-a-method):

```php
use Filament\Forms\Set;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Method;

class TemplatePicker extends Component
{
    public function getType(): string
    {
        return 'template-picker';
    }
}

app(TemplatePicker::class)
    ->key('template')
    ->methods([
        'apply' => Method::write(static function (Set $set): void {
            $set('site_name', 'Acme Inc.');
        }),
    ]);
```

A writing method runs after the updated fields' hooks and renders the form again. A hidden component's methods fail with a `404`, and a disabled component's writing methods fail with a `403`.

> [!WARNING]
> The arguments and the form's state come from the browser unvalidated, so validate them and authorize the user from the request, as [authorizing users](../security/authorizing-users) explains. Only the methods you register are callable.

### Using a dropdown to update a field

You may use Filament's [dropdown and loading indicator](../../../ui/docs/13-shared-controls.md#opening-a-dropdown-from-a-custom-component) in a custom renderer. For example, add this component to a form with a `team` field. Its `assign` method accepts either of the two teams offered by the menu:

```php
use Filament\Forms\Set;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Method;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class AssignTeam extends Component
{
    public function getType(): string
    {
        return 'assign-team';
    }
}

app(AssignTeam::class)
    ->key('assignment')
    ->methods([
        'assign' => Method::write(static function (array $arguments, Set $set): void {
            $validated = Validator::validate($arguments, [
                'team' => ['required', Rule::in(['Finance', 'Support'])],
            ]);

            $set('team', $validated['team']);
        }),
    ]);
```

You may also use the same controls on [your own application pages](../../../ui/docs/13-shared-controls.md#paginating-an-application-page) without a schema.

### Validating part of a form

In a writing method, call `$context->validateSchema('order.checkout.delivery')` to validate the fields inside a component without submitting the form. Choose the [component key](overview#setting-component-keys) on the server. Use `.` for the component that owns the method or `./delivery` for its child, even inside a repeater item.

By default, pending `afterStateUpdated()` hooks on parent components and the form run after the method. Pass `settleUpdates: true` to `Method::write()` to run them first so the method validates the updated draft:

```php
use Filament\Context;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Method;

Section::make('Delivery')
    ->key('delivery')
    ->schema([
        TextInput::make('postcode')
            ->required(),
    ])
    ->methods([
        'check' => Method::write(static function (Context $context): void {
            $context->validateSchema('.');
        }, settleUpdates: true),
    ]);
```
