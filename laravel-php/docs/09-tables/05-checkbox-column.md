---
title: Checkbox column
---

## Introduction

A checkbox column saves a boolean attribute as soon as you check or uncheck it. Filament refreshes just that row, keeping your page, sort order and filters:

```php
use Filament\Tables\Columns\CheckboxColumn;

CheckboxColumn::make('approved');
```

Resource tables check the resource's edit permission for each record. On a [standalone query](overview#displaying-records-from-a-query), use `authorize()` to check the model's `update` policy.

Soft-deleted records remain read-only even when a [trashed filter](filters#filtering-soft-deletable-records) shows them.

## Authorizing updates

Use `authorize()` with an ability or callback to require additional permission. Filament disables the checkbox when access is denied and checks again before saving:

```php
use Filament\Tables\Columns\CheckboxColumn;

CheckboxColumn::make('approved')
    ->authorize('approve')
    ->disabled(static fn ($record): bool => $record->locked);
```

`authorize(null)` removes only the column's own check. Sharing a resource's records across tenants doesn't bypass the panel's ownership checks for writes.

<DynamicSetting language="php" methods="disabled()" expressions="server" />

## Building a column from an attribute

Use `fromAttribute()` to inherit an [attribute](../resources/attributes)'s name, label, validation rules and access checks. Using the same name with `make()` doesn't bind the attribute:

```php
use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Filament\Tables\Columns\CheckboxColumn;
use Illuminate\Auth\Access\Response;

enum ReportAttribute: string implements HasAttribute
{
    case Approved = 'approved';

    public function getAttribute(): Attribute
    {
        return Attribute::make($this)
            ->label('Manager approval')
            ->authorizeUpdate(static fn ($record): Response => $record?->locked ? Response::deny() : Response::allow());
    }
}

CheckboxColumn::fromAttribute(ReportAttribute::Approved);
```

## Validating changes

Use `rules()` to add [form validation rules](../forms/validation). If validation fails, the checkbox returns to its previous value and shows the error:

```php
use Filament\Tables\Columns\CheckboxColumn;

CheckboxColumn::make('approved')
    ->rules(static fn ($record): array => $record->submitted_at ? [] : ['declined'])
    ->validationAttribute('manager approval')
    ->validationMessages(['declined' => 'Submit the report before approving it.']);
```

## Customizing how the value is saved

Use `updateStateUsing()` to replace the default write. For a calculated value, a related record, a pivot, [custom records](overview#supplying-your-own-records) or a query on a different database connection, provide this callback to enable editing and authorize any related writes yourself:

```php
use Filament\Tables\Columns\CheckboxColumn;

CheckboxColumn::make('approved')
    ->updateStateUsing(static function ($record, bool $state): void {
        $record->setApproval($state);
    });
```

The callback receives the current model or, for custom records, a `Filament\Resources\Record`. Save the change in your data source so the refreshed row shows it.

Throw a `ValidationException` or return `['error' => 'Missing receipt.']` to reject the change. Returning `false` doesn't signal failure.

## Running code before and after saving

`beforeStateUpdated()` runs after validation. `afterStateUpdated()` runs only when the save succeeds, including when you use `updateStateUsing()`:

```php
use Filament\Tables\Columns\CheckboxColumn;

CheckboxColumn::make('approved')
    ->beforeStateUpdated(static function ($record, bool $state): void {
        $record->checkApprovalDeadline();
    })
    ->afterStateUpdated(static function ($record, bool $state): void {
        $record->notifySubmitter($state);
    });
```

Pass `null` to clear either hook or restore the default save with `updateStateUsing(null)`.

## Adding a tooltip and HTML attributes

Use `tooltip()` for help text, `extraAttributes()` for the wrapper and `extraInputAttributes()` for the checkbox:

```php
use Filament\Tables\Columns\CheckboxColumn;

CheckboxColumn::make('approved')
    ->tooltip('Approve for reimbursement')
    ->extraAttributes(['class' => 'approval'])
    ->extraInputAttributes(['data-test' => 'approve']);
```

<DynamicSetting language="php" methods="tooltip() extraAttributes() extraInputAttributes()" expressions="none" />
