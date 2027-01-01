# Filament Spatie Tags Plugin

## Installation

Install the plugin with Composer:

```bash
composer require filament/laravel-spatie-tags-plugin
```

If you haven't already done so, publish the migration that creates the tags tables, then run it:

```bash
php artisan vendor:publish --provider="Spatie\Tags\TagsServiceProvider" --tag="tags-migrations"
php artisan migrate
```

You must also [prepare your Eloquent model](https://spatie.be/docs/laravel-tags/basic-usage/using-tags) for attaching tags, by adding Spatie's `HasTags` trait.

> For more information, check out [Spatie's documentation](https://spatie.be/docs/laravel-tags).

## Form component

You may use the field in the same way as the [original tags input](../docs/04-forms/14-tags-input.md) field:

```php
use Filament\Forms\Components\SpatieTagsInput;

SpatieTagsInput::make('tags');
```

The field saves the tags through the model's `tags` relationship, in the same transaction as the record, on a form with [model persistence](../docs/04-forms/08-persistence.md) or a resource's create and edit pages. It creates tags that don't exist yet, and suggests the existing tags it may attach. Spatie shares tags between every record, so on a [multi-tenant panel](../docs/02-panels/06-tenancy.md) pass your own `suggestions()` to avoid suggesting other tenants' tags.

The tags input supports the customization options of the [original tags input component](../docs/04-forms/14-tags-input.md), except `separator()` and `reorderable()`, since the tags aren't saved as one string and keep Spatie's order.

### Choosing a tag type

The field reads and writes only tags without a [type](https://spatie.be/docs/laravel-tags/advanced-usage/using-types). Pass a type to `type()` to group tags into collections instead:

```php
use Filament\Forms\Components\SpatieTagsInput;

SpatieTagsInput::make('categories')
    ->type('categories');
```

Tags of other types stay attached when the field saves, and it never suggests them. Several fields may edit the same `tags` relationship, each with its own type.

To read and write tags of every type, pass `AllTagTypes::make()`. Only do this on forms where users may attach any tag, since it lets them attach or remove tags your application uses for permissions, such as a `role` type:

```php
use Filament\Forms\Components\SpatieTagsInput;
use Filament\SpatieLaravelTagsPlugin\Types\AllTagTypes;

SpatieTagsInput::make('tags')
    ->type(AllTagTypes::make());
```

Pass `null` to return to tags without a type.

<DynamicSetting language="php" methods="type()" expressions="none" />

## Table column

To show the record's tags as badges in a table, use the tags column:

```php
use Filament\Tables\Columns\SpatieTagsColumn;

SpatieTagsColumn::make('tags');
```

Like the field, the column shows only tags without a type by default. You may pass a `type()`, or `AllTagTypes::make()` for every type:

```php
use Filament\Tables\Columns\SpatieTagsColumn;

SpatieTagsColumn::make('categories')
    ->type('categories');
```

The column always reads the record's own `tags` relationship, whatever its name. On a resource table, add `tags` to the resource's [`relationships()`](../docs/09-tables/01-overview.md#displaying-data-from-relationships). If you set `attributes()` explicitly, include `tags.name` and `tags.type`:

```php
use App\Models\Post;
use Filament\Resources\Attribute;
use Filament\Resources\Resource;

Resource::make(Post::class)
    ->relationships(['tags'])
    ->attributes([
        Attribute::make('title'),
        Attribute::make('tags.name'),
        Attribute::make('tags.type'),
    ]);
```

The tags column supports the customization options of the [text column](../docs/09-tables/09-text-column.md). To search it, pass the columns to `searchable()`, such as `searchable(['tags.name'])`, which matches tags of every type.

## Infolist entry

To show the tags as badges in an infolist, use the tags entry:

```php
use Filament\Infolists\Components\SpatieTagsEntry;

SpatieTagsEntry::make('tags');
```

It accepts the same `type()` as the column. On a resource's view page, declare the relationship and attributes as for the [table column](#table-column). With an Eloquent subject, the entry reads the subject's `tags` relationship, so load it before rendering to avoid an extra query.

The tags entry supports all the customization options of the [text entry](../docs/05-infolists/02-text-entry.md).
