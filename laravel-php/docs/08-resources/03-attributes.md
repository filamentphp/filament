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

Use `OrderAttribute::cases()` to list the fields. Each `rules()` call adds rules. `authorizeView()` and `authorizeUpdate()` declare independent access decisions that allow access by default.

**Your application must enforce these decisions, including on components built from attributes.** Defining attributes doesn't replace `Filament\Resources\Attribute` in the [resource API](api).

<DynamicSetting language="php" methods="label() options()" expressions="server" />

<DynamicSetting language="php" methods="rules() sortable() searchable() description() authorizeView() authorizeUpdate()" expressions="none" />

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

Fields get the attribute's label and rules, and selects and radios get the options you set with `options()`. Callbacks run for each request, as they do when you pass them to the component yourself.

Columns and entries get the attribute's label, and columns are sortable when the attribute is `sortable()`. A sorting callback isn't copied, so call `sortable()` on the column instead.

Text filters get only the case's name, and select filters also get its options when they're an enum class, text labels or `SelectOption` objects, leaving out disabled options. Options callbacks and expressions aren't copied, so call `options()` on the filter instead.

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
