---
title: Record attributes
---

## Defining attributes

You can describe the fields of a model, settings class or data object in a separate string-backed enum. Implement `HasAttribute` and use each field's name as its case value:

```php
use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Illuminate\Auth\Access\Response;

enum OrderAttribute: string implements HasAttribute
{
    case Total = 'total';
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
            self::Country => Attribute::make($this),
            self::City => Attribute::make($this)
                ->dependsOn(self::Country)
                ->searchable(),
        };
    }
}
```

Use `OrderAttribute::cases()` to list the fields. Each `rules()` call adds rules. `authorizeView()` and `authorizeUpdate()` declare independent access decisions that allow access by default.

**Your application must enforce these decisions and validate input.** Defining attributes doesn't configure components or replace `Filament\Resources\Attribute` in the [resource API](api).

<DynamicSetting language="php" methods="label() options()" expressions="server" />

<DynamicSetting language="php" methods="rules() sortable() searchable() description() authorizeView() authorizeUpdate()" expressions="none" />

## Inferring field types and options

Pass a record or class name to `getType()` and `getOptions()` to infer types and enum options from typed public properties and supported Eloquent casts. A property type also tells Filament whether the field accepts `null`. A cast alone doesn't.

Use `options()` to override inferred choices, `options([])` to offer none or `options(null)` to restore inference.
