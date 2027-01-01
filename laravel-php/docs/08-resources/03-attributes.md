---
title: Record attributes
---

## Defining attributes

You can describe the fields of a model, settings class or data object in a separate string-backed enum. Implement `HasAttribute` and use each field's name as its case value:

```php
namespace App\Enums;

use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Illuminate\Auth\Access\Response;

enum OrderAttribute: string implements HasAttribute
{
    case Total = 'total';
    case Status = 'status';
    case Notes = 'notes';
    case Country = 'country';
    case City = 'city';

    public function getAttribute(): Attribute
    {
        return match ($this) {
            self::Total => Attribute::make($this)
                ->label('Order total')
                ->rules(['required', 'numeric', 'min:0'])
                ->authorizeUpdate(Response::deny('Change the line items instead.'))
                ->sortable()
                ->description('Amount in cents'),
            self::Status => Attribute::make($this)
                ->options(['pending' => 'Pending', 'paid' => 'Paid']),
            self::Notes => Attribute::make($this)
                ->label('Delivery notes')
                ->rules(['max:500']),
            self::Country => Attribute::make($this),
            self::City => Attribute::make($this)
                ->dependsOn(self::Country)
                ->searchable(),
        };
    }
}
```

Use `OrderAttribute::cases()` to list the fields. Each `rules()` call adds rules. [`authorizeView()` and `authorizeUpdate()`](#restricting-access-to-an-attribute) decide who may see and change the field.

<DynamicSetting language="php" methods="label() options()" expressions="server" />

<DynamicSetting language="php" methods="rules() sortable() searchable() description()" expressions="none" />

## Using attributes on a resource

Pass `OrderAttribute::class` to the resource's [`attributes()`](api#enabling-the-api) to use all cases. To restrict one case or combine it with a manual attribute, use `fromAttribute()`:

```php
use App\Enums\OrderAttribute;
use App\Models\Order;
use Filament\Resources\Attribute;
use Filament\Resources\Resource;

Resource::make(Order::class)
    ->attributes([
        Attribute::fromAttribute(OrderAttribute::Total)
            ->sortable(false),
        Attribute::make('reference'),
    ]);
```

## Inferring field types and options

Pass a record or class name to `getType()` and `getOptions()` to infer types and enum options from typed public properties and supported Eloquent casts. A property type also tells Filament whether the field accepts `null`. A cast alone doesn't.

Use `options()` to override inferred choices, `options([])` to offer none or `options(null)` to restore inference.

## Building components from attributes

Pass a case to `fromAttribute()` to build a field, table column, infolist entry, text filter or select filter with the case's name and the attribute's settings:

```php
use App\Enums\OrderAttribute;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Filters\SelectFilter;
use Filament\Tables\Columns\TextColumn;

TextInput::fromAttribute(OrderAttribute::Total);

Textarea::fromAttribute(OrderAttribute::Notes)
    ->autosize();

TextColumn::fromAttribute(OrderAttribute::Total);

TextEntry::fromAttribute(OrderAttribute::Total);

SelectFilter::fromAttribute(OrderAttribute::Status);
```

Fields get the attribute's label and rules. Selects, radios, checkbox lists and toggle buttons use the attribute's options or infer enum choices from the bound subject's type. Callbacks run for each request, as they do when you pass them to the component yourself.

For [enum attributes](enums), text entries and columns use each case's label, color and icon. Select filters can infer labels and descriptions from the model's enum cast.

Columns and entries get the attribute's label, and columns are sortable when the attribute is `sortable()`. A sorting callback isn't copied, so call `sortable()` on the column instead. [Select columns](../tables/select-column) also use the attribute's options, reading the fields in `dependsOn()` from each record.

Text, select and [ternary](../tables/ternary-filters) filters get the case's name and fixed text label. Select filters also inherit an enum class or a fixed list of enum cases, text labels or `SelectOption` objects, leaving out disabled options. Options callbacks and expressions aren't copied, so call `options()` on the filter instead.

A [named condition](../tables/filters) isn't one attribute, so `Filter` has no `fromAttribute()`. `make()` never reads an attribute, even one with the same name.

### Overriding an attribute for one component

Methods you call after `fromAttribute()` replace the attribute's setting for that component only. `rules()` and rule methods such as `maxValue()` add to the attribute's rules:

```php
use App\Enums\OrderAttribute;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Tables\Columns\TextColumn;

Action::make('refund')
    ->schema([
        TextInput::fromAttribute(OrderAttribute::Total)
            ->label('Refund amount')
            ->maxValue(100),
    ]);

TextColumn::fromAttribute(OrderAttribute::Total)
    ->label('Amount');
```

`label(null)` restores the label generated from the name, not the attribute's label.

### Finding the attribute a component was built from

`getAttributeCase()` returns the case passed to `fromAttribute()`, or `null` for a component built with `make()`:

```php
use App\Enums\OrderAttribute;
use Filament\Forms\Components\TextInput;

TextInput::fromAttribute(OrderAttribute::Total)
    ->getAttributeCase(); // OrderAttribute::Total
```

## Restricting access to an attribute

Use `authorizeView()` and `authorizeUpdate()` to decide who may see and change an attribute. Each takes a `Response`, or a callback that returns one, and allows access by default. For example, only finance staff may change an order's total, and nobody may change it after a refund:

```php
use App\Enums\OrderAttribute;
use App\Models\Order;
use App\Models\User;
use Filament\Attribute;
use Illuminate\Auth\Access\Response;

Attribute::make(OrderAttribute::Total)
    ->authorizeView(static fn (User $user): Response => $user->can('viewAny', Order::class)
        ? Response::allow()
        : Response::deny())
    ->authorizeUpdate(static fn (User $user, ?Order $record): Response => $user->can('changeTotals', Order::class) && ! $record?->refunded_amount
        ? Response::allow()
        : Response::deny('Only finance staff can change totals.'));
```

The callback may request the current `$user`, the `$record` and the `$panel`. Filament also runs it without a record, such as for a new record, sorting a list or describing the API, so accept a nullable `$record`. Outside a panel request, such as in a queued job, `$panel` is `null`.

**Only components built with `fromAttribute()` apply these decisions.** A component built with `make()` ignores them. Calling `hidden(false)` or `disabled(false)` on a component doesn't lift them.

Use the model's policy to restrict operations across interfaces. The resource's [`readable()`](overview#restricting-attributes) rules restrict reads only. [API writes](api#restricting-writable-attributes) check update access without a record on create and against the current record on update.

A field the caller may not view isn't sent to the browser. A field they may not update is disabled, and a request that changes it anyway fails with the denial's message as the field's error. An entry the caller may not view isn't sent either.

A table column leaves out the value of each record the caller may not view. When the decision denies access without a record, the table leaves out the column and its sorting, and lists leave out filters built from the attribute.

A [checkbox column](../tables/checkbox-column) or [select column](../tables/select-column) also checks update access before enabling its control and again before saving. With `records()`, its view and update checks receive a `Filament\Resources\Record`. Read-only columns check access without a record for this source.

The [resource API](api) checks each declared attribute without a record before offering search, sorting and filtering or describing it in OpenAPI. It checks the decision again for each record before returning its value. [Data sources](data-sources) also check each value they return.

### Checking access yourself

Check the decision before you read or write the value somewhere else, such as in an import. `getViewAuthorizationResponse()` and `getUpdateAuthorizationResponse()` take the record, or `null` without one:

```php
use App\Enums\OrderAttribute;
use App\Models\Order;

function importTotal(Order $order, int $total): void
{
    OrderAttribute::Total->getAttribute()
        ->getUpdateAuthorizationResponse($order)
        ->authorize();

    $order->setAttribute('total', $total)->save();
}
```
