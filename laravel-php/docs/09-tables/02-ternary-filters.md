---
title: Ternary filters
---

## Introduction

Ternary filters let users choose between true, false and all records. To filter a boolean attribute named `is_featured`, use `TernaryFilter`:

```php
use Filament\Resources\Filters\TernaryFilter;

TernaryFilter::make('is_featured');
```

True matches records where the attribute is `true`, and false matches records where it is `false`. Records with a `null` value match neither. Choosing all removes the filter.

## Using a ternary filter with a nullable attribute

To filter by whether a nullable attribute is filled, use `nullable()`. For example, unverified users have a `null` `email_verified_at` timestamp:

```php
use Filament\Resources\Filters\TernaryFilter;

TernaryFilter::make('email_verified_at')
    ->nullable();
```

True matches filled values, including `false`, and false matches `null` values. Use `boolean()` to compare stored booleans again.

## Customizing the attribute used by a ternary filter

The filter uses the attribute with the same name as the filter. To use another attribute, call `attribute()`:

```php
use Filament\Resources\Filters\TernaryFilter;

TernaryFilter::make('verified')
    ->nullable()
    ->attribute('email_verified_at');
```

## Customizing the ternary filter option labels

Use `trueLabel()` and `falseLabel()` to change the true and false options, and `placeholder()` to change the option that shows all records. The filter indicator uses the filter's label and the chosen option's label:

```php
use Filament\Resources\Filters\TernaryFilter;

TernaryFilter::make('email_verified_at')
    ->label('Email verification')
    ->nullable()
    ->placeholder('All users')
    ->trueLabel('Verified users')
    ->falseLabel('Not verified users');
```

<DynamicSetting language="php" methods="label() placeholder() trueLabel() falseLabel()" expressions="none" />

## Customizing how a ternary filter modifies the query

Use `queries()` to pass a query callback for each choice. Filament groups each callback's conditions so that an `orWhere()` stays inside the filter. The `blank` callback runs when no choice is selected:

```php
use Filament\Resources\Filters\TernaryFilter;
use Illuminate\Database\Eloquent\Builder;

TernaryFilter::make('email_verified_at')
    ->label('Email verification')
    ->placeholder('All users')
    ->trueLabel('Verified users')
    ->falseLabel('Not verified users')
    ->queries(
        true: static fn (Builder $query) => $query->whereNotNull('email_verified_at'),
        false: static fn (Builder $query) => $query->whereNull('email_verified_at'),
        blank: static fn (Builder $query) => $query,
    );
```

Each callback may also request the `$filter` and its `$data`, where `$data['value']` is `true`, `false` or `null`.

Custom queries make a named condition that doesn't depend on a readable attribute, so only register the filter for callers who may filter by it. Calling `nullable()` or `boolean()` afterwards replaces the custom queries.

## Modifying the base query of a ternary filter

Use `baseQuery()` to modify the builder before Filament groups the filter conditions. For example, join the `organizations` table so that the custom queries can filter by it:

```php
use Filament\Resources\Filters\TernaryFilter;
use Illuminate\Database\Eloquent\Builder;

TernaryFilter::make('active_organization')
    ->label('Active organization')
    ->baseQuery(static fn (Builder $query) => $query
        ->select('projects.*')
        ->join('organizations', 'organizations.id', '=', 'projects.organization_id'))
    ->queries(
        true: static fn (Builder $query) => $query->where('organizations.is_active', true),
        false: static fn (Builder $query) => $query->where('organizations.is_active', false),
    );
```

The base query runs with the filter's condition: when users choose true or false, or when they choose all and the filter has a `blank` query. The callback may also request the `$filter` and its `$data`, where `$data['value']` is `true`, `false` or `null`.

The resource, list and tenant restrictions still apply. Never rely on an optional filter to restrict access to records.

## Building a ternary filter from an attribute

Use `fromAttribute()` to build the filter from a [resource attribute](../resources/attributes). The filter takes the attribute's name and fixed label, and lists leave it out for callers who may not view the attribute:

```php
use App\Enums\UserAttribute;
use Filament\Resources\Filters\TernaryFilter;

TernaryFilter::fromAttribute(UserAttribute::EmailVerifiedAt)
    ->nullable();
```

## Applying a ternary filter by default

Use `default()` to select true when the table first loads, or `default(false)` to select false. Use `default(null)` to remove a previously configured default:

```php
use Filament\Resources\Filters\TernaryFilter;

TernaryFilter::make('is_featured')
    ->default();
```

You may also pass a closure to `default()`. It can request the current `$filter` or `$user` and return `null` to leave the filter unselected.

## Using a ternary filter with your own records or the API

When you [supply your own records](overview#supplying-your-own-records), `$filters` contains `true` or `false` for a chosen ternary filter, and leaves it out when users choose all. With `nullable()`, `true` means the attribute is filled.

Declare the filter on the [resource list](../resources/overview#filtering-and-sorting-a-list) to share it with the [resource API](../resources/api#reading-a-list). Pass `filters: ['is_featured' => true]` to `paginate()` or use `?filter[is_featured]=true` on the API. The API also accepts `1` and `0`, and rejects any other value.
