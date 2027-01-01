---
title: Export action
---

## Exporting records

Use `ExportAction` to export Eloquent records to CSV or XLSX. Users choose the format, select columns and edit the headings before starting the export.

Set up [action receipts](overview#retrying-an-action-safely) and [database notifications](../notifications/database-notifications) on an authenticated panel. Configure an asynchronous [queue](https://laravel.com/docs/queues) and run a worker.

The worker restores the requesting user and runs only Filament's [panel authentication](../panels/authentication) middleware and Laravel's `can` middleware from the page route. Use `canAccessPanel()` or `can` for panel access checks, not custom HTTP middleware.

The first response confirms that Filament accepted the request. When the file is ready, the user can download it from the notification bell.

You may add the action directly to a page without a table or resource:

```php
use App\Filament\Exports\OrderExporter;
use Filament\Actions\ExportAction;
use Filament\Page;

$page = Page::make('reports')
    ->content([
        ExportAction::make()
            ->exporter(OrderExporter::class),
    ]);
```

Without a table or resource, Filament starts from the exporter's model query and checks the model's `viewAny` and `view` policies. On a tenant panel, [scope the model to the tenant](../panels/tenancy#scoping-models-to-the-current-tenant) with `scopeModelToTenant()`.

## Defining export columns

Extend `Exporter` and return the columns in the order they should appear in the file:

```php
namespace App\Filament\Exports;

use App\Enums\OrderAttribute;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;

class OrderExporter extends Exporter
{
    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')
                ->label('Order'),
            ExportColumn::fromAttribute(OrderAttribute::Status),
            ExportColumn::make('total')
                ->formatStateUsing(static fn (int $state): string => number_format($state / 100, 2)),
        ];
    }
}
```

Filament infers `App\Models\Order` from `OrderExporter`. To use a different model, set `protected static ?string $model` on the exporter or override `public static function getModel(): string`.

`fromAttribute()` inherits the [attribute](../resources/attributes)'s label, option or enum labels and view rules. `make('status')` uses the stored value without looking up an attribute case.

<DynamicSetting language="php" methods="label()" expressions="server" />

Filament omits inaccessible columns and rechecks panel, tenant, page, resource and record access in the worker. A value hidden for an individual record leaves an empty cell. Only calculate values from data the user may read.

## Adding the actions to a table

On a table, `ExportAction` exports all pages of the filtered query in the current sort order. Add `ExportBulkAction` to offer **Export selected** when the user [selects records](../tables/actions):

```php
use App\Enums\OrderAttribute;
use App\Filament\Exports\OrderExporter;
use App\Models\Order;
use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Page;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

$orders = Resource::make(Order::class)
    ->table(Table::make()
        ->columns([
            TextColumn::make('id')
                ->sortable(),
            TextColumn::fromAttribute(OrderAttribute::Status),
        ]));

$table = $orders->getTable()
    ->toolbarActions([
        ExportAction::make()
            ->exporter(OrderExporter::class),
        ExportBulkAction::make()
            ->exporter(OrderExporter::class),
    ]);

$page = Page::make('orders')
    ->content([$table]);
```

Register `$orders` and `$page` on the same panel. A [resource table](../tables/overview#displaying-a-resource-table) also applies the resource's query, record permissions and readable attributes.

## Exporting selected records

**Export** saves the applied filters and searches, ignoring the selection. The worker runs the query again, so the file may include new matches.

**Export selected** saves the selected keys across pages, excluding deselected records and new matches. Each action queues one job that reads the current record values. The worker skips selected records whose read identifier or generation has changed since selection.

## Choosing the default columns

Use `enabledByDefault(false)` to leave a column unchecked. Use `hidden()` or `visible(false)` to remove it from the available columns:

```php
use Filament\Actions\Exports\ExportColumn;

ExportColumn::make('notes')
    ->enabledByDefault(false);
```

<DynamicSetting language="php" methods="enabledByDefault() hidden() visible()" expressions="none" />

Use `enableVisibleTableColumnsByDefault()` to preselect only visible table columns that are enabled by default. Use `columnMappingColumns()` to arrange the choices in two columns instead of one on large screens:

```php
use App\Filament\Exports\OrderExporter;
use Filament\Actions\ExportAction;

ExportAction::make()
    ->exporter(OrderExporter::class)
    ->enableVisibleTableColumnsByDefault()
    ->columnMappingColumns(2);
```

<DynamicSetting language="php" methods="enableVisibleTableColumnsByDefault() columnMappingColumns()" expressions="none" />

### Disabling column selection

Use `columnMapping(false)` to skip the picker and export all available columns, even those with `enabledByDefault(false)`. If you also use `enableVisibleTableColumnsByDefault()`, Filament exports only the columns it would preselect:

```php
use App\Filament\Exports\OrderExporter;
use Filament\Actions\ExportAction;

ExportAction::make()
    ->exporter(OrderExporter::class)
    ->columnMapping(false);
```

<DynamicSetting language="php" methods="columnMapping()" expressions="none" />

## Calculating and formatting values

Use `state()` to calculate a value and `formatStateUsing()` to change its presentation. Use `default()` for blank values:

```php
use App\Models\Order;
use Filament\Actions\Exports\ExportColumn;

ExportColumn::make('destination')
    ->state(static fn (Order $record): string => $record->getAttribute('city') . ', ' . $record->getAttribute('country'));
```

<DynamicSetting language="php" methods="state() default()" expressions="server" />

Filament writes booleans as `1` or `0`, except in [JSON lists](#exporting-lists).

### Limiting text and adding a prefix or suffix

Use `limit()` to shorten text by character count or `words()` to limit the number of words. Filament applies limits after formatting, then adds `prefix()` and `suffix()` to nonblank values:

```php
use Filament\Actions\Exports\ExportColumn;

ExportColumn::make('notes')
    ->limit(100);

ExportColumn::make('instructions')
    ->words(10);

ExportColumn::make('domain')
    ->prefix('https://')
    ->suffix('/orders');
```

<DynamicSetting language="php" methods="limit() words() prefix() suffix()" expressions="none" />

## Exporting lists

Filament formats each item separately and joins them with a comma and a space. Use `separator()` to split a string into items, `distinctList()` to remove duplicates or `listAsJson()` to write a JSON array in one cell:

```php
use Filament\Actions\Exports\ExportColumn;

ExportColumn::make('tags')
    ->separator('|')
    ->distinctList()
    ->listAsJson();
```

<DynamicSetting language="php" methods="separator() distinctList()" expressions="none" />

## Exporting related data

On a [query table](../tables/overview#displaying-data-from-relationships), declare the return type of each relationship on the model. On a resource, also allow the relationships with `relationships(['customer', 'orderProducts'])`. Scope each relationship to records the user may read, since Filament doesn't apply another resource's view policy.

Use dot notation for a field on a single related record, such as `ExportColumn::make('customer.name')`, or a list of values, such as `ExportColumn::make('orderProducts.quantity')`.

### Aggregating relationships

Use `counts()` to count order lines or `exists()` to check for any lines. To summarize their quantities, pass the relationship and field to `sum()`, `avg()`, `min()` or `max()`:

```php
use Filament\Actions\Exports\ExportColumn;

ExportColumn::make('lines_count')
    ->counts('orderProducts');

ExportColumn::make('has_lines')
    ->exists('orderProducts');

ExportColumn::make('total_quantity')
    ->sum('orderProducts', 'quantity');

ExportColumn::make('average_quantity')
    ->avg('orderProducts', 'quantity');

ExportColumn::make('smallest_quantity')
    ->min('orderProducts', 'quantity');

ExportColumn::make('largest_quantity')
    ->max('orderProducts', 'quantity');
```

You can [narrow any aggregate with a query callback](../tables/overview#counting-relationships).

If the resource declares readable attributes, include the related paths and aggregate names you want to export. If the table uses an aggregate, define it on the export column too, or Filament omits the column rather than reading a stored field with the same name.

If you also declare the source path, such as `orderProducts.quantity`, the same [access restrictions](../tables/overview#aggregating-relationships) apply as in the table.

<DynamicSetting language="php" methods="counts() exists() sum() avg() min() max()" expressions="none" />

## Choosing the file formats

By default, users choose between CSV and XLSX, with CSV preselected. Pass `formats()` the allowed formats in a list, with the default first:

```php
use App\Filament\Exports\OrderExporter;
use Filament\Actions\ExportAction;
use Filament\Actions\Exports\Enums\ExportFormat;

ExportAction::make()
    ->exporter(OrderExporter::class)
    ->formats([ExportFormat::Xlsx, ExportFormat::Csv]);
```

<DynamicSetting language="php" methods="formats()" expressions="none" />

## Configuring the file

Filament uses the default filesystem disk, falling back to `local` if the default is `public`. Use `fileDisk()` to choose a private disk accessible to both the worker and the web application.

The default file name is the model's table name with underscores replaced by hyphens. Pass `fileName()` a relative name without the extension and `csvDelimiter()` a single-byte string instead of the default comma:

```php
use App\Filament\Exports\OrderExporter;
use Filament\Actions\ExportAction;

ExportAction::make()
    ->exporter(OrderExporter::class)
    ->fileDisk('reports')
    ->fileName('order-report')
    ->csvDelimiter(';');
```

<DynamicSetting language="php" methods="fileDisk() fileName() csvDelimiter()" expressions="none" />

Only the requesting user may download the file, in the original tenant and while they still have access to the page and export action. Moving the action or changing its exporter or model invalidates existing links.

Keep the disk private and set a retention policy for completed files.

## Preserving exact values in CSV files

Filament prefixes formula-like CSV headings and values with an apostrophe. For machine imports, you may disable this protection for a column's values:

```php
use Filament\Actions\Exports\ExportColumn;

ExportColumn::make('phone')
    ->preventFormulaInjection(false);
```

Never open unprotected, untrusted CSV values in a spreadsheet. Headings stay protected, and XLSX always stores literal text.

You may also pass a callback that receives the current `$record`. Pass `null` to restore protection.

## Limiting the number of rows

Use `maxRows()` to reject an export if its query matches too many records, before Filament excludes individual records the user cannot view. Use `chunkSize()` to change how many records Filament reads at a time, from the default of 100:

```php
use App\Filament\Exports\OrderExporter;
use Filament\Actions\ExportAction;

ExportAction::make()
    ->exporter(OrderExporter::class)
    ->maxRows(5000)
    ->chunkSize(250);
```

<DynamicSetting language="php" methods="maxRows() chunkSize()" expressions="none" />

## Restricting the query

Use `modifyQueryUsing()` to narrow the records further. Modify the supplied query in place. The worker restores the original page's query string for `request()->query()`:

```php
use App\Filament\Exports\OrderExporter;
use Filament\Actions\ExportAction;
use Illuminate\Database\Eloquent\Builder;

ExportAction::make()
    ->exporter(OrderExporter::class)
    ->modifyQueryUsing(static fn (Builder $query): Builder => $query->where('status', 'paid'));
```

## Setting defaults on the exporter

Override `getFormats()` to offer only CSV by default for every action using this exporter. Filament calls the exporter's `modifyQuery()` before the action's `modifyQueryUsing()` callback:

```php
namespace App\Filament\Exports;

use App\Models\Order;
use Filament\Actions\Exports\Enums\ExportFormat;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Illuminate\Database\Eloquent\Builder;

class PaidOrderExporter extends Exporter
{
    protected static ?string $model = Order::class;

    public static function getColumns(): array
    {
        return [ExportColumn::make('id'), ExportColumn::make('total')];
    }

    public function getFormats(): array
    {
        return [ExportFormat::Csv];
    }

    public static function modifyQuery(Builder $query): Builder
    {
        return $query->where('status', 'paid');
    }
}
```

You may also override `public function getFileDiskName(): string`, `public function getFileName(): ?string` and `public static function getCsvDelimiter(): string`. File settings and formats on an action take precedence over the exporter's defaults.

## Passing options to the exporter

Return extra fields from `getOptionsFormComponents()` on the exporter. Use `options()` on the action for fixed values that take precedence over submitted options. Request `array $options` in a column callback:

```php
use Filament\Actions\Exports\ExportColumn;

ExportColumn::make('notes')
    ->limit(static fn (array $options): int => $options['length'] ?? 100);
```

<DynamicSetting language="php" methods="options()" expressions="none" />

## Customizing the completion notification

Override `public static function getCompletedNotificationTitle(): string` or `public static function getCompletedNotificationBody(int $rows): string` on your exporter to change the notification text. Filament passes the number of exported records to the body method and appends the download link.
