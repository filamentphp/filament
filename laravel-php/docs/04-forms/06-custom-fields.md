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

Register the [React rating field](../../../ui/docs/04-custom-fields.md#binding-a-field-to-its-state) under the same `rating` type. `parent::getProps()` supplies the props every field sends, including the state path.

You can now add the field to a form's schema:

```php
use App\Filament\Forms\Rating;

Rating::make('satisfaction')
    ->required();
```

### Adding settings

Store each setting in a property that also accepts an [expression](../schemas/expressions) or a `Closure`, with a setter of the same name. Send it from `getProps()` with `$context->prop()`, so the browser follows its expression as the user changes the form:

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

    protected function getTypeRules(Context $context): array
    {
        $stars = $context->evaluate($this->stars, $this);

        return ['integer:strict', "between:1,{$stars}"];
    }
}
```

<DynamicSetting language="php" methods="stars()" expressions="browser" />

A setting resolved with `evaluate()` alone, rather than `prop()`, follows the form only when the form renders again.

### Providing default modals

Implement `Filament\Schemas\Contracts\HasDefaultActions` and return [modals](../actions/modals) by name from `getDefaultActions(?Context $context = null): array`. An explicit `->surface('help', $modal)` on the field takes precedence over a default named `help`.

Return only fixed definitions when `$context` is `null` during configuration. Filament resolves the modals again with the current form state when rendering the field and handling a modal request.

To embed a writing [action](../actions/overview) in a field, pass the same `$context` to `$action->getActionFormModal($context)`. Return the resulting `Modal` under the action's key. With a request context, `false` means the action is hidden, disabled or unauthorized. `null` means the action needs no dialog.

An embedded action can use `schema()` or `requiresConfirmation()`. Use `$action->hasActionSchema()` to distinguish a form from a confirmation dialog. You can't use `validateParentForm()` because the field owns the dialog.

### Validating the value

If your field uses a distinct browser state format, return its name from `getBrowserStateFormat(): ?string`. Fields sharing a state path must return the same format. The default is `null`.

If a field must reject malformed browser input before conversion, override `validateBrowserState(string $path, mixed $value): void` and throw `ValidationException::withMessages()` at `$path`. This also checks the previous value before passing it to an update hook.

Return the rules for the browser's value from `getTypeRules()`, as in the [first example](#building-a-custom-field). Check the type as well as the range, since the browser can send anything. Applications can replace their messages with [`validationMessages()`](validation#validation-messages).

If the value is a list, return rules for each of its items from `getNestedRecursiveValidationRules(Context $context): array`. Filament shows their first failure on the field, as the [tags input](tags-input#tags-validation) does. Use the `HasNestedRecursiveValidationRules` trait to give your field `nestedRecursiveRules()`, and return the items' type rules from its `getNestedTypeRules()`.

To also validate submitted server-protected values, such as a file reference, return rules from `getSubmissionRules(Context $context, mixed $wireValue): array`. Validate the rule's value, not `$wireValue`, which is `null` unless the browser input is unchanged.

In `getSubmissionRules()`, use `$context->getInitialValue()` to compare the submitted value with the field's server fill or default. If `$context->canResolveInitialValue()` is `false` in a Builder dialog that edits a draft, defer the comparison until the parent form validates the field.

In new repeater items and action dialogs, a default counts only if both the value and the schema are fixed. In a dialog, load authorized values with `fillForm()`. Filament ignores field transformations for this comparison because they can read the user's opening arguments.

To let a field receive files, pass an [upload policy](upload-policies) to `upload()`. Your renderer uses the absolute component key, not a separate upload URL.

### Saving images embedded in a field

If your field stores image IDs inside a document, like the [rich editor](rich-editor#attaching-images), pass `$policy->forAttachments($canAttach)` to `upload()`. This restricts a copy of the policy to image types. The callback receives a `Context` and returns whether the user can upload new images. Modals allow existing images but reject temporary references.

In `getSubmissionRules()`, check each ID with `$context->upload()->validateFile($id)`. Filament checks temporary references and calls `resolveExistingUsing()` for every permanent ID, including IDs in a document the server filled. An inaccessible image raises an HTTP exception. Never accept a path or preview URL from the document.

Override `protected function saveFileAttachments(Context $context, mixed $value): mixed` to store each distinct temporary upload once and return the value with permanent IDs. Filament calls this method after validation, before the field's `submitUsing()` callback, only when the form submits to a handler or saves through persistence. Validating a parent form for an action leaves its temporary uploads available for a later save.

### Converting the value

Override `toBrowser()` to convert loaded, default and hook-written values to the type the React control holds. Make it idempotent, since Filament also runs it on values already in that type.

If stored values need a conversion that would change an existing browser value, override `toFilledState()` for that conversion. It runs after `fillUsing()` and calls `toBrowser()` by default.

Custom fields inherit [`stripCharacters()` and `trim()`](text-input#stripping-characters). They apply to strings, including defaults and values set in code. Override `toSubmitted()` to convert the cleaned value before validation, such as empty text to `null`. The field's `submitUsing()` runs after validation.

Use `hasStateCleanup()` to check whether either setting is configured without running its callbacks. For example, you can keep a formatted amount as text in `toBrowser()` until the server strips its currency symbol.

### Supporting local repeater edits

By default, a custom field needs the server to [create or clone a repeater item](repeater#editing-items-without-a-request). Override `supportsLocalItems(bool $fromState): bool` only when the browser can reuse your rendering for any item. Check `hasFixedItemSettings()` and reject any custom configuration that needs application callbacks or server-only data. `$fromState` tells you whether entries in this schema read form state.

For a scalar field, `hasLocalItemDefault()` checks for a fixed scalar or `null` default without `fillUsing()`. If you override `getDefault()` or `toBrowser()`, return `false` from `hasLocalItemDefault()` unless the result is constant and safe to send to the browser even when the repeater is empty.

If adding, cloning or deleting a sibling item changes how your field renders, return `true` from `dependsOnSiblingItems()`.

### Adding server methods

You may give the field methods its React control calls using `methods()`. `Method::make()` makes one that only reads, and `Method::write()` one that changes the form's state, as the [custom components documentation](../schemas/custom-components#adding-server-methods) explains.

### Validating custom configuration

Add this `validate()` method to the [configurable `Rating` class](#adding-settings) to reject a fixed star count below one. Filament calls it at startup and when resolving components, so don't evaluate request callbacks in it:

```php
public function validate(): void
{
    parent::validate();

    if (is_int($this->stars) && ($this->stars < 1)) {
        throw new \LogicException('The rating field needs at least one star.');
    }
}
```

### Building the field from an attribute

Your field inherits `fromAttribute()`, so `Rating::fromAttribute()` builds it from an [attribute](../resources/attributes#building-components-from-attributes) as it does for built-in fields.

## Linking existing records

Extend `Select` or `CheckboxList` to reuse its relationship options and authorization, as described for [selects](select#integrating-with-an-eloquent-relationship) and [checkbox lists](checkbox-list#integrating-with-an-eloquent-relationship). For a different field, override `getAssociation(): ?\Filament\Persistence\Association` and return a configured relationship select or checkbox list, or your own implementation. Filament loads and saves the links using the custom field's state path.

For a `BelongsToMany` relationship, return the keys the user may manage from `getLinkedOptionKeys()`. Return `null` instead of a partial list if the field cannot edit all those links. Filament checks again before syncing and leaves the links and pivot data untouched if the method returns `null`.

`getAuthorizedOptionKeys()` runs inside the save transaction. Look up the submitted keys again, reject missing or unauthorized choices, and return the related records' own keys. Filament writes the links.

## Building collection fields

For a custom collection field, return the schema inside each item from `getItemSchema(?Context $context = null): ?Filament\Schema`, or `null` for a scalar field. An empty `Schema` still means a collection, and its columns apply inside each item.

Without a context, return fixed components or an empty schema without running callbacks. With one, resolve the schema inside that item, which has its values, subject, `getItemKey()` and zero-based `getItemIndex()`. For example, return `$this->getSchema($context)` to use the inherited `schema()` setting.

If `getItemSchema()` builds different children from `$context` itself, return `true` from `hasDynamicSchema(): bool`, so a partial render refreshes the collection's headings with its rows. Callbacks passed to `schema()` don't need this.

If you override `getDefault()` to generate empty items, call `$this->checkDefaultItems($context, $count)` before allocating them. It checks the lowest processing limit for the state path and the remaining form budget.

For a collection that supports local edits, override `getLocalDefaultItemCount(): ?int` to return the fixed number of empty items. Return `null` if only the server can build the items, including when a simple collection starts with one or more `null` values.

Each item renders as a `collection-item` with its key in the `item` prop. Override `getItemType(): string` to use your own item renderer, and return more props, other than `item`, from `getItemProps(Context $context): array`.

In `getItemProps()`, the context is inside one item, so pass the collection's state to a setting of the collection itself, for example `$context->prop('deletable', $this->isDeletable, $this, ['state' => $context->get('../')])`.

If each item holds one field, return its name from `getSimpleItem(): ?string`, and the collection fills from and submits a flat list of that field's values. Simple items can't carry record identity or map a relationship.

If the field fills from a value that isn't a list of items, convert it in `getFilledItems(mixed $value): mixed`, which runs after `fillUsing()` and when a hook sets a map or list with an entry that isn't an item. To submit a map instead of a list, return the names of the two fields that hold each item's key and value from `getMapItem(): ?array`, such as `['key', 'value']`. `$get()`, `$state` and the field's `rules()` read the items by their keys unless you convert them in `getCallbackState(mixed $value): mixed`.

To leave an item out of the submitted value, return `false` for it from `shouldSubmitItem(array $item): bool`, as the [key-value field](key-value#key-value-validation) does for blank rows. `$item` holds the values the item's fields submit.

## Shipping a custom field in a package

You may ship a custom field in its own Composer package, for other apps to use. Put its React half in a `ui` directory beside the package's `composer.json`, as the [UI documentation](../../../ui/docs/03-custom-components.md#shipping-components-in-a-package) explains. An app then lists the directory's `{ path }` in its Vite plugin's [`packages` option](../../../ui/docs/01-overview.md#copying-filament-packages). To add the field with resources and pages to chosen panels, bundle them in a [plugin](../panels/plugins).
