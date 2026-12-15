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

Register the [React rating field](../../../ui/docs/04-custom-fields.md#binding-a-field-to-its-state) under the same `rating` type. `parent::getProps()` supplies the standard field props, including the state path. `stars` tells the control how many choices to show. The browser sends a number, so `getTypeRules()` checks both the type and range on the server. Filament applies these checks alongside `required()` and any [additional rules](01-overview.md#adding-validation-rules).

For checks that must also run on submitted server-protected values, such as authorizing a file reference, override `getSubmissionRules(Context $context, mixed $wireValue): array`. Returning rules opts these values into validation. These rules run after exclusions and before ordinary field rules. Validate the rule's value, not `$wireValue`: the latter preserves JSON objects for unchanged browser input and is `null` otherwise.

You can now add the field to a form's schema:

```php
use App\Filament\Forms\Rating;

Rating::make('satisfaction')
    ->required();
```

### Converting custom-field values

Custom fields extending `Filament\Forms\Components\Field` can override `toBrowser()` to convert loaded, default and hook-written values to the type their React component holds. Filament also uses it to normalize outgoing browser state and old values. Make this conversion idempotent: a value already in browser representation must remain unchanged when converted again. Put application-specific transformations that should run only while filling in `fillUsing()` instead.

### Supporting local repeater edits

By default, a custom field needs the server to [create or duplicate a repeater item](04-repeater.md#editing-items-without-a-request). Override `supportsLocalItems(bool $fromState): bool` only when the browser can reuse your rendering for any item. Check `hasFixedItemSettings()` and reject any custom configuration that needs application callbacks or server-only data. `$fromState` tells you whether entries in this schema read form state.

For a scalar field, `hasLocalItemDefault()` checks for a fixed scalar or `null` default without `fillUsing()`. If you override `getDefault()` or `toBrowser()`, return `false` from `hasLocalItemDefault()` unless the result is constant and safe to send to the browser even when the repeater is empty.

## Building collection fields

To let a custom component receive files, pass an [upload policy](09-uploads.md) to `upload()`. Your renderer uses the absolute component key, not a separate upload URL. Components without a policy can't receive uploads.

For a custom collection field, implement `getItemSchema(?Context $context = null): ?Filament\Schema`: `null` means a scalar field, while a `Schema`, including an empty one, describes the components and layout inside each item. With no context, return fixed components or an empty schema without running callbacks. With a context, resolve the schema inside that item, using its current values, subject, stable `getItemKey()` and zero-based `getItemIndex()`. For example, return `$this->getSchema($context)` to use the inherited `schema()` setting. Filament applies columns to the generated item, not to the list of items.

If you build different children based on `$context` directly in `getItemSchema()`, override `hasDynamicSchema(): bool` to return `true`. This lets a partial render refresh a nested collection's headings along with its rows. Filament detects callbacks passed to `schema()` automatically.

Each item renders as a `collection-item` with its key in the `item` prop. Override `getItemType(): string` to use your own item renderer. Return additional props from `getItemProps(Context $context): array`. You can't replace `item` with a prop or expression. The built-in repeater supplies its own `repeater-item` type and action settings.

In `getItemProps()`, the context is inside one item. When evaluating a setting on the collection itself, pass the collection state explicitly, for example `$context->prop('deletable', $this->isDeletable, $this, ['state' => $context->get('../')])`. This keeps `$get` relative to the item while `$state` contains the collection.

If each item holds one field, return its name from `getSimpleItem(): ?string`. Filament fills the collection from a flat list of that field's values and submits one, while each item still holds the field under its name during a request. Return `null` for ordinary items that hold arrays of fields. Simple items cannot carry record identity or map a relationship.
