---
title: Custom fields
---

## Introduction

You may build your own form fields with a PHP class and a React control, including fields that hold a collection of items.

## Building a custom field

Extend `Field` to give your own React control the same labels, state, validation and live updates as a built-in field. For example, create `app/Filament/Forms/Rating.php` for a five-star rating:

```php
namespace App\Filament\Forms;

use Filament\Context;
use Filament\Forms\Components\Field;

class Rating extends Field
{
    public function getType(): string
    {
        return 'rating';
    }

    public function getProps(Context $context): array
    {
        return [...parent::getProps($context), 'stars' => 5];
    }

    protected function getTypeRules(Context $context): array
    {
        return ['integer:strict', 'between:1,5'];
    }
}
```

Register the [React rating field](../../../ui/docs/04-custom-fields.md#binding-a-field-to-its-state) under the same `rating` type. `parent::getProps()` supplies the standard field props, including the state path. `stars` tells the control how many choices to show.

You can now add the field to a form's schema:

```php
use App\Filament\Forms\Rating;

Rating::make('satisfaction')
    ->required();
```

### Adding settings

Store each setting in a property that also accepts an [expression](../schemas/expressions) or a `Closure`, and give it a setter with the same name. Send it from `getProps()` with `$context->prop()`, which resolves the value and registers its expression, so the browser follows it as the user changes the form:

```php
namespace App\Filament\Forms;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Field;

class Rating extends Field
{
    /** @var int | Expression<int> | Closure */
    protected int | Expression | Closure $stars = 5;

    /** @param int | Expression<int> | Closure $stars */
    public function stars(int | Expression | Closure $stars): static
    {
        $this->stars = $stars;

        return $this;
    }

    public function getType(): string
    {
        return 'rating';
    }

    public function getProps(Context $context): array
    {
        return [...parent::getProps($context), 'stars' => $context->prop('stars', $this->stars, $this)];
    }
}
```

<DynamicSetting language="php" methods="stars()" expressions="browser" />

A setting resolved with `evaluate()` alone, rather than `prop()`, follows the form only when the form renders again.

### Validating the value

Return the rules that check the browser's value from `getTypeRules()`, as in the [first example](#building-a-custom-field). The browser can send anything, so check the type as well as the range. Filament applies these rules alongside `required()` and any [additional rules](validation#other-rules), and applications can replace their messages with [`validationMessages()`](validation#validation-messages).

For checks that must also run on submitted server-protected values, such as authorizing a file reference, override `getSubmissionRules(Context $context, mixed $wireValue): array`. Returning rules opts these values into validation. These rules run after exclusions and before ordinary field rules. Validate the rule's value, not `$wireValue`: the latter preserves JSON objects for unchanged browser input and is `null` otherwise.

To let a field receive files, pass an [upload policy](upload-policies) to `upload()`. Your renderer uses the absolute component key, not a separate upload URL. Components without a policy can't receive uploads.

### Converting the value

Override `toBrowser()` to convert loaded, default and hook-written values to the type the React control holds. Filament also uses it to normalize outgoing browser state and old values. Make this conversion idempotent: a value already in browser representation must remain unchanged when converted again. Put application-specific transformations that should run only while filling in `fillUsing()` instead.

Override `toSubmitted()` to convert the valid value to the one the submit handler receives, such as an empty text to `null`. An application's `submitUsing()` runs after it.

### Supporting local repeater edits

By default, a custom field needs the server to [create or duplicate a repeater item](repeater#editing-items-without-a-request). Override `supportsLocalItems(bool $fromState): bool` only when the browser can reuse your rendering for any item. Check `hasFixedItemSettings()` and reject any custom configuration that needs application callbacks or server-only data. `$fromState` tells you whether entries in this schema read form state.

For a scalar field, `hasLocalItemDefault()` checks for a fixed scalar or `null` default without `fillUsing()`. If you override `getDefault()` or `toBrowser()`, return `false` from `hasLocalItemDefault()` unless the result is constant and safe to send to the browser even when the repeater is empty.

### Adding server methods

You may give the field methods its React control calls using `methods()`. `Method::make()` makes one that only reads, and `Method::write()` one that changes the form's state, as the [custom components documentation](../schemas/custom-components#adding-server-methods) explains.

### Validating custom configuration

Override `validate(): void` to reject invalid configuration with a `LogicException`. Filament calls it at startup and when resolving components. Don't evaluate request callbacks in it:

```php
namespace App\Filament\Forms;

use Closure;
use Filament\Expression;
use Filament\Forms\Components\Field;
use LogicException;

class Rating extends Field
{
    /** @var int | Expression<int> | Closure */
    protected int | Expression | Closure $stars = 5;

    public function getType(): string
    {
        return 'rating';
    }

    public function validate(): void
    {
        parent::validate();

        if (is_int($this->stars) && ($this->stars < 1)) {
            throw new LogicException('The rating field needs at least one star.');
        }
    }
}
```

## Building collection fields

For a custom collection field, implement `getItemSchema(?Context $context = null): ?Filament\Schema`: `null` means a scalar field, while a `Schema`, including an empty one, describes the components and layout inside each item. With no context, return fixed components or an empty schema without running callbacks. With a context, resolve the schema inside that item, using its current values, subject, stable `getItemKey()` and zero-based `getItemIndex()`. For example, return `$this->getSchema($context)` to use the inherited `schema()` setting. Filament applies columns to the generated item, not to the list of items.

If you build different children based on `$context` directly in `getItemSchema()`, override `hasDynamicSchema(): bool` to return `true`. This lets a partial render refresh a nested collection's headings along with its rows. Filament detects callbacks passed to `schema()` automatically.

Each item renders as a `collection-item` with its key in the `item` prop. Override `getItemType(): string` to use your own item renderer. Return additional props from `getItemProps(Context $context): array`. You can't replace `item` with a prop or expression. The built-in repeater supplies its own `repeater-item` type and action settings.

In `getItemProps()`, the context is inside one item. When evaluating a setting on the collection itself, pass the collection state explicitly, for example `$context->prop('deletable', $this->isDeletable, $this, ['state' => $context->get('../')])`. This keeps `$get` relative to the item while `$state` contains the collection.

If each item holds one field, return its name from `getSimpleItem(): ?string`. Filament fills the collection from a flat list of that field's values and submits one, while each item still holds the field under its name during a request. Return `null` for ordinary items that hold arrays of fields. Simple items cannot carry record identity or map a relationship.

## Shipping a custom field in a package

You may ship a custom field in its own Composer package, for other apps to use. Put its React half in a `ui` directory beside the package's `composer.json`, as the [UI documentation](../../../ui/docs/03-custom-components.md#shipping-components-in-a-package) explains. An app then lists the directory's `{ path }` in its Vite plugin's [`packages` option](../../../ui/docs/01-overview.md#copying-filament-packages).
