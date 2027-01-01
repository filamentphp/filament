---
title: Tags input
---

## Introduction

The tags input lets you enter a list of tags. It submits them as a list of strings:

```php
use Filament\Forms\Components\TagsInput;

TagsInput::make('tags');
```

Users press Enter to add the typed tag, and focus leaving the field adds it too. The browser trims each tag it adds, and ignores blank tags and tags already in the list.

You may fill it with a list of strings. Numbers become text, and other items are left out.

To save tags with [Spatie's tags package](https://spatie.be/docs/laravel-tags), use the [Spatie tags plugin](../../spatie-laravel-tags-plugin/README.md).

### Saving to an Eloquent model

If you save the tags in an Eloquent model, add an `array` [cast](https://laravel.com/docs/eloquent-mutators#array-and-json-casting) to the attribute:

```php
use Illuminate\Database\Eloquent\Model;

class Post extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tags' => 'array',
        ];
    }
}
```

## Comma-separated tags

You may store the tags in one separated string instead of a list. Pass the separator to `separator()`, which uses `,` when you call it without an argument:

```php
use Filament\Forms\Components\TagsInput;

TagsInput::make('tags')
    ->separator(',');
```

The field splits a filled string by the separator, leaving out blank tags, and joins the tags after validation. Pass `null` to submit a list again.

<DynamicSetting language="php" methods="separator()" expressions="none" />

## Autocompleting tag suggestions

Pass a list of suggestions to `suggestions()` to offer them while the user types. The field doesn't suggest tags already added:

```php
use Filament\Forms\Components\TagsInput;

TagsInput::make('tags')
    ->suggestions([
        'tailwindcss',
        'react',
        'laravel',
        'inertia',
    ]);
```

Users can still add tags that aren't suggested.

<DynamicSetting language="php" methods="suggestions()" expressions="browser" />

## Defining split keys

Enter always adds a tag. Pass other keys to `splitKeys()` to add one with them too, named as [`KeyboardEvent.key`](https://developer.mozilla.org/en-US/docs/Web/API/KeyboardEvent/key) names them, such as `Tab` or `' '`:

```php
use Filament\Forms\Components\TagsInput;

TagsInput::make('tags')
    ->splitKeys(['Tab', ' ']);
```

Tab moves focus on as usual when nothing is typed. Pasting text splits it into tags by the single-character split keys, or adds it as one tag when there are none.

<DynamicSetting language="php" methods="splitKeys()" expressions="browser" />

## Adding a prefix and suffix to individual tags

Use `tagPrefix()` or `tagSuffix()` to show text before or after each tag without changing the field's state:

```php
use Filament\Forms\Components\TagsInput;

TagsInput::make('percentages')
    ->tagSuffix('%');
```

<DynamicSetting language="php" methods="tagPrefix() tagSuffix()" expressions="browser" />

## Reordering tags

Use `reorderable()` to let users drag tags into a new order, or move them with the keyboard: Space picks up the focused tag, the arrow keys move it, then Space drops it or Escape cancels:

```php
use Filament\Forms\Components\TagsInput;

TagsInput::make('tags')
    ->reorderable();
```

Pass `false` to turn reordering off.

<DynamicSetting language="php" methods="reorderable()" expressions="browser" />

## Changing the color of tags

Pass a [color](../schemas/primes#coloring-text) to `color()` to change the tags' color. They use `primary` by default:

```php
use Filament\Forms\Components\TagsInput;

TagsInput::make('tags')
    ->color('danger');
```

<DynamicSetting language="php" methods="color()" expressions="browser" />

## Making the field read-only

Use `readOnly()` to show the tags without letting users add, remove or reorder them:

```php
use Filament\Forms\Components\TagsInput;

TagsInput::make('tags')
    ->readOnly();
```

A read-only field is still focusable and submitted. Use [`submitted(false)`](overview#leaving-a-field-out-of-the-submission) to leave it out.

<DynamicSetting language="php" methods="readOnly()" expressions="browser" />

## Trimming whitespace

Use `trim()` to trim whitespace from the beginning and end of each tag:

```php
use Filament\Forms\Components\TagsInput;

TagsInput::make('tags')
    ->trim();
```

Filament [strips characters](text-input#stripping-characters), then trims each tag, then validates the result. Tags left blank are removed, and with `separator()`, cleanup happens before joining. This cleans filled values and other requests the browser didn't send, since the browser already trims what users type. A field's [`$rawState`](overview#changing-a-fields-submitted-value) holds the tags before cleanup.

<DynamicSetting language="php" methods="trim()" expressions="none" />

## Customizing the loading placeholder

Pass a view or trusted HTML to `loadingPlaceholder()` to show it while the tags input loads, in place of its tags and placeholder:

```php
use Filament\Forms\Components\TagsInput;
use Illuminate\Support\HtmlString;

TagsInput::make('tags')
    ->loadingPlaceholder(new HtmlString('<span>Loading tags…</span>'));
```

Keep the HTML decorative and noninteractive. Pass `null` to restore the default, which shows the tags and placeholder.

<DynamicSetting language="php" methods="loadingPlaceholder()" expressions="none" />

## Tags validation

As well as all rules listed in [validating fields](overview#validating-fields), you may validate each tag by passing rules to `nestedRecursiveRules()`:

```php
use Filament\Forms\Components\TagsInput;

TagsInput::make('tags')
    ->nestedRecursiveRules([
        'min:3',
        'max:255',
    ]);
```

The field shows the first failing tag's message. Use `nestedRecursiveRule()` to add one rule at a time, and pass a condition as the second argument of either method to apply its rules only when the condition is `true`.

To replace a tag rule's message, prefix its key with `*.` in [`validationMessages()`](validation#validation-messages). Keys without the prefix only replace the field's own messages:

```php
use Filament\Forms\Components\TagsInput;

TagsInput::make('tags')
    ->nestedRecursiveRules(['max:30'])
    ->validationMessages([
        '*.max' => 'Keep each tag under 30 characters.',
    ]);
```

## Customizing the suggestions and submitted value

Extend `TagsInput` to load suggestions or change the submitted tags your own way, for example for a tagging package. Override `getSuggestions()` to return the suggestions, and `submitValue()` to receive the validated tags and return the value the form submits:

```php
use App\Models\Tag;
use Filament\Context;
use Filament\Forms\Components\TagsInput;

class TopicsInput extends TagsInput
{
    public function getSuggestions(Context $context): array
    {
        return Tag::query()
            ->where('type', 'topic')
            ->orderBy('name')
            ->pluck('name')
            ->all();
    }

    public function submitValue(Context $context, mixed $value): mixed
    {
        return parent::submitValue($context, array_map(strtolower(...), $value));
    }
}
```

Call the parent's `submitValue()` to keep `separator()` and the field's `submitUsing()` working.
