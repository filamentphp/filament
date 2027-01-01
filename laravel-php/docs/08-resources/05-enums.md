---
title: Enums
---

## Defining an enum

You can define an order status's label, color, icon and description on the enum itself. Implement only the interfaces you need:

```php
namespace App\Enums;

use Filament\Contracts\HasColor;
use Filament\Contracts\HasDescription;
use Filament\Contracts\HasIcon;
use Filament\Contracts\HasLabel;
use Filament\Heroicon;

enum ShippingStatus: string implements HasLabel, HasColor, HasIcon, HasDescription
{
    case AwaitingPickup = 'awaiting_pickup';
    case Shipped = 'sent';

    public function getLabel(): ?string
    {
        return $this === self::Shipped ? __('Shipped') : null;
    }

    public function getColor(): ?string
    {
        return $this === self::Shipped ? 'success' : null;
    }

    public function getIcon(): ?Heroicon
    {
        return $this === self::Shipped ? Heroicon::Truck : null;
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::AwaitingPickup => __('Ready for the carrier to collect.'),
            self::Shipped => __('On its way to the customer.'),
        };
    }
}
```

Without a label, Filament turns the case name into readable text. `AwaitingPickup` displays as “Awaiting pickup” with the component's default color and no icon.

## Displaying enum values

Cast the `status` attribute on your `Order` model to `ShippingStatus::class`. The orders table and the order's detail view can then show the same green “Shipped” badge with a truck icon:

```php
use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;

TextColumn::make('status')
    ->badge();

TextEntry::make('status')
    ->badge();
```

Both components also use the enum's label, color and icon without `badge()` and for each case in a list. Sorting, searching and filtering still use the stored value, `sent`.

To show just the icon, use [`IconColumn::make('status')`](../tables/icon-column) or [`IconEntry::make('status')`](../infolists/icon-entry). When a text or icon entry previews an enum from a form, use `live()` on the field so the server can format the new value.

Use `color()` or `icon()` to override the enum on one component. Pass `false` to suppress a color or icon, or `null` to use the enum's setting again:

```php
use Filament\Tables\Columns\TextColumn;

TextColumn::make('status')
    ->color('gray')
    ->icon(false);
```

<DynamicSetting language="php" methods="badge() color() icon()" expressions="server" />

`formatStateUsing()` receives the original value. Use it to replace the label without changing the color or icon.

## Using an enum for options

Pass the enum class to `options()` to show its labels and descriptions in a radio, select or select filter, and its labels, colors and icons in toggle buttons:

```php
use App\Enums\ShippingStatus;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ToggleButtons;
use Filament\Resources\Filters\SelectFilter;

Radio::make('status')
    ->options(ShippingStatus::class);

ToggleButtons::make('status')
    ->options(ShippingStatus::class);

Select::make('status')
    ->options(ShippingStatus::class);

SelectFilter::make('status')
    ->options(ShippingStatus::class);
```

The form submits the chosen case. The filter matches the case's stored value.

When you build these components [from an attribute](attributes#building-components-from-attributes), Filament can infer the enum from the model's cast. For custom records with stored values, set `options(ShippingStatus::class)` on the attribute and use `TextColumn::fromAttribute(OrderAttribute::Status)`.
