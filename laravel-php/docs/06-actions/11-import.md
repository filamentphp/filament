---
title: Import action
---

## Importing records

Use `ImportAction` to let users upload a UTF-8 CSV file, match its headings to fields and import the rows in the background. Users can download an example CSV from the dialog.

Set up [action receipts](overview#retrying-an-action-safely) and [database notifications](../notifications/database-notifications) on an [authenticated panel](../panels/authentication). Use the same database connection for the imported model and action receipts, with savepoint support.

Configure an asynchronous [queue](https://laravel.com/docs/queues) and run a worker with access to the same private storage as the application. Filament stores imports and failed rows on the default filesystem disk, falling back to `local` if the default is `public`.

The picker stores temporary uploads on the private `local` disk. Schedule [temporary file cleanup](../forms/upload-policies#cleaning-up-files) and set a retention policy for failed-row downloads.

## Creating an importer

Extend `Importer` and return one `ImportColumn` for each field users may import. By default, each row creates a record:

```php
namespace App\Filament\Imports;

use App\Models\Product;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;

class ProductImporter extends Importer
{
    protected static ?string $model = Product::class;

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('sku')
                ->requiredMapping()
                ->rules(['required', 'max:50'])
                ->example('A101'),
            ImportColumn::make('name')
                ->label('Product name')
                ->requiredMapping()
                ->rules(['required', 'max:255'])
                ->example('Desk lamp'),
            ImportColumn::make('stock')
                ->integer()
                ->rules(['nullable', 'integer', 'min:0'])
                ->example(12),
        ];
    }
}
```

You may omit `$model` when the importer name matches the model in `App\Models`, such as `ProductImporter` and `Product`.

## Adding the action to a page

Pass the importer class to `importer()`. You don't need a resource or table:

```php
use App\Filament\Imports\ProductImporter;
use Filament\Actions\ImportAction;
use Filament\Page;

Page::make('inventory')
    ->content([
        ImportAction::make()
            ->importer(ProductImporter::class),
    ]);
```

On a [resource](../resources/overview) page or table, the action inherits the resource's query and access rules when the importer uses the same model. To apply those rules on a separate page, register the action on the resource and use `getAction()`:

```php
use App\Filament\Imports\ProductImporter;
use App\Models\Product;
use Filament\Actions\ImportAction;
use Filament\Page;
use Filament\Resources\Resource;

$products = Resource::make(Product::class)
    ->actions([
        ImportAction::make()
            ->importer(ProductImporter::class),
    ]);

Page::make('inventory')
    ->content([$products->getAction('import')]);
```

Register the page and resource on the same panel. You can also pass `$products->getAction('import')` to a table's `headerActions()`.

### Naming multiple import actions

The default action key is `import`. If you add multiple imports to the same page or resource, give each a unique key, such as `ImportAction::make('importProducts')`, and use that key in `getAction()`.

## Matching CSV headings

Filament matches headings by name, label and any additional `guesses()`, ignoring case, spaces, hyphens and underscores. Users can change the matches before importing.

```php
use Filament\Actions\Imports\ImportColumn;

ImportColumn::make('sku')
    ->label('SKU')
    ->helperText('Use the code on the supplier invoice.')
    ->guesses(['Item code', 'Product number'])
    ->requiredMapping();
```

`requiredMapping()` requires the user to select a heading. Use `rules(['required'])` to require a value in each row. Filament skips validation and filling for unmapped columns.

Use `requiredMappingForNewRecordsOnly()` if users may update existing records without this column. A new record without the mapping fails individually.

<DynamicSetting language="php" methods="label()" expressions="server" />

<DynamicSetting language="php" methods="helperText() guesses() requiredMapping() requiredMappingForNewRecordsOnly()" expressions="none" />

### Providing example CSV data

Use `exampleHeader()` to change a heading in the example file. Pass a single value to `example()` or one value per row to `examples()`:

```php
use Filament\Actions\Imports\ImportColumn;

ImportColumn::make('sku')
    ->exampleHeader('Item code')
    ->guesses(['Item code'])
    ->examples(['A101', 'B202']);
```

<DynamicSetting language="php" methods="exampleHeader() example() examples()" expressions="none" />

## Building a column from an attribute

Use `fromAttribute()` to inherit an [attribute](../resources/attributes)'s label, validation rules and cast. Column rules apply in addition to the inherited rules. An explicit column cast takes precedence.

```php
use App\Filament\Resources\Products\ProductAttribute;
use Filament\Actions\Imports\ImportColumn;

ImportColumn::fromAttribute(ProductAttribute::Price)
    ->requiredMapping()
    ->rules(['required', 'numeric', 'min:0.01']);
```

`make('price')` doesn't inherit attribute settings. Filament still rejects a row that writes a protected resource attribute without permission.

## Casting and validating values

Filament trims values and converts blank cells to `null`. Use `boolean()`, `integer()` or `numeric()` to cast values before resolving or validating a record. `castStateUsing()` receives the cast value and can also request the original cell as `$originalState`:

```php
use Filament\Actions\Imports\ImportColumn;

ImportColumn::make('price')
    ->numeric(decimalPlaces: 2)
    ->castStateUsing(static fn (?float $state): ?int => $state === null ? null : (int) round($state * 100))
    ->rules(['required', 'integer', 'min:1'])
    ->validationAttribute('unit price');
```

`integer()` rounds to the nearest integer without converting large identifiers to floats. Use `numeric()` for scientific notation.

Both casts accept amounts like `$1,234.50`. A malformed number like `12-34` fails the row before `resolveRecord()` runs.

Use `ignoreBlankState()` to keep an existing value when a cell is blank. The blank value still goes through validation.

<DynamicSetting language="php" methods="boolean() integer() numeric() rules() validationAttribute() ignoreBlankState()" expressions="none" />

### Validating an enum

Use `enum()` to validate a backed enum's values. A fixed enum supplies example values unless you set your own:

```php
use App\Enums\Status;
use Filament\Actions\Imports\ImportColumn;

ImportColumn::make('status')
    ->enum(Status::class);
```

<DynamicSetting language="php" methods="enum()" expressions="none" />

### Handling multiple values in a cell

`multiple()` splits a cell on commas by default. Pass a different separator to split on another character. Filament casts each item and removes blank items before validating the list:

```php
use Filament\Actions\Imports\ImportColumn;

ImportColumn::make('ratings')
    ->multiple('|')
    ->integer()
    ->nestedRecursiveRules(['integer', 'between:1,5']);
```

<DynamicSetting language="php" methods="multiple() nestedRecursiveRules()" expressions="none" />

## Importing relationships

`relationship()` looks up a `BelongsTo` record by its owner key. Pass `resolveUsing` to match another column or any of several columns:

```php
use Filament\Actions\Imports\ImportColumn;

ImportColumn::make('category')
    ->relationship(resolveUsing: ['code', 'name']);
```

A blank value clears the relationship unless you use `ignoreBlankState()`. A missing match fails the row. For a custom lookup, pass a callback that returns the related model or collection. Filament checks the result against the scoped relationship.

Use `multiple()` for a `BelongsToMany` relationship. Filament attaches missing records without detaching existing ones or replacing pivot values:

```php
use Filament\Actions\Imports\ImportColumn;

ImportColumn::make('tags')
    ->multiple('|')
    ->relationship(resolveUsing: 'name');
```

## Updating existing records

Override `resolveRecord()` to return an existing record, a new model or `null` to skip the row. It runs after casting but before validation. Skipped rows aren't validated.

Use `getQuery()` to keep the current tenant and resource scopes. Check for a blank identifier before querying so it can't match another record with a `null` identifier.

This example reuses the [product importer's columns](#creating-an-importer) and skips missing products unless the `createMissing` [option](#passing-options-to-the-importer) is enabled:

```php
namespace App\Filament\Imports;

use App\Models\Product;
use Filament\Actions\Imports\Importer;
use Illuminate\Database\Eloquent\Model;

class StockImporter extends Importer
{
    protected static ?string $model = Product::class;

    public static function getColumns(): array
    {
        return ProductImporter::getColumns();
    }

    public function resolveRecord(): ?Model
    {
        if ($this->data['sku'] === null) {
            return null;
        }

        $product = $this->getQuery()
            ->where('sku', $this->data['sku'])
            ->first();

        return $product ?? (($this->options['createMissing'] ?? false) ? new Product : null);
    }
}
```

In `resolveRecord()`, `$this->data` contains the mapped, cast values keyed by importer column name. `$this->originalData` contains the raw cells keyed by CSV heading, including unmapped columns.

Filament reloads existing records after `resolveRecord()`, so make changes in a fill or save hook instead of editing the returned record.

## Passing options to the importer

Return extra fields from `public static function getOptionsFormComponents(): array` on the importer. For example, include this checkbox to let users choose whether to create missing products:

```php
use Filament\Forms\Components\Checkbox;

Checkbox::make('createMissing')
    ->label('Create missing products');
```

Read submitted values from `$this->options`. Column callbacks can request `array $options`, `array $data`, `array $originalData` and the importer.

Use `options(['createMissing' => false])` on the action to set fixed values that take precedence over submitted options. Use scalar values, `null` or arrays of these values.

<DynamicSetting language="php" methods="options()" expressions="none" />

## Customizing how a column fills a record

Use `fillRecordUsing()` to set a different attribute. Use `saveRelationshipsUsing()` instead for work that needs the saved record:

```php
use App\Models\Product;
use Filament\Actions\Imports\ImportColumn;

ImportColumn::make('quantity')
    ->integer()
    ->rules(['required', 'integer', 'min:0'])
    ->fillRecordUsing(static function (Product $record, int $state): void {
        $record->stock = $state;
    });
```

## Validating the file and limiting rows

Upload a UTF-8 `.csv` or `.txt` file with or without a byte order mark (BOM). Headings must be nonblank and unique, and each data row must have the same number of cells as the header.

The default upload limit is 12 MiB, with no row limit. Use `fileRules()` to add Laravel file validation rules and `maxRows()` to limit the number of data rows before dispatch. One queued job reads the file in chunks of 100 rows by default:

```php
use App\Filament\Imports\ProductImporter;
use Filament\Actions\ImportAction;

ImportAction::make()
    ->importer(ProductImporter::class)
    ->fileRules(['max:2048'])
    ->maxRows(5000)
    ->chunkSize(250);
```

<DynamicSetting language="php" methods="fileRules() maxRows() chunkSize()" expressions="none" />

### Choosing the delimiter and header row

Filament detects commas, semicolons, pipes and tabs. Use `csvDelimiter()` to specify a single-byte separator and `headerOffset()` to skip records before the headings. The first record has offset `0`:

```php
use App\Filament\Imports\ProductImporter;
use Filament\Actions\ImportAction;

ImportAction::make()
    ->importer(ProductImporter::class)
    ->csvDelimiter(';')
    ->headerOffset(2);
```

Filament adds the same number of records before the headings in the example CSV and the failed-rows CSV.

<DynamicSetting language="php" methods="csvDelimiter() headerOffset()" expressions="none" />

## Running lifecycle hooks

Define a protected method such as `beforeSave(): void` on the importer. Filament runs `beforeValidate()`, `afterValidate()`, `beforeFill()`, `afterFill()`, `beforeSave()` and then `beforeCreate()` or `beforeUpdate()`. After saving, it runs `afterSave()` and then `afterCreate()` or `afterUpdate()`.

For hooks in a trait, append the trait name, for example `beforeSaveChecksInventory()` in `ChecksInventory`. A failed row rolls back its own changes, including writes made before an `afterSave()` exception.

## Reporting failures

The first response confirms acceptance. The database notification shows how many rows were imported, failed and skipped. Only the requester can download failed rows and their errors. Filament protects spreadsheet formulas in downloaded CSVs.

Override `getValidationMessages()` or `getValidationAttributes()` on your importer to customize validation errors. To reject one row with a message, throw `Filament\Actions\Imports\Exceptions\RowImportFailedException`.

### Marking column data as sensitive

The failed-rows CSV includes unmapped columns. Use `sensitive()` to exclude the mapped heading and any headings matching the column's name, label or guesses. Keep confidential values out of custom error messages and logs:

```php
use Filament\Actions\Imports\ImportColumn;

ImportColumn::make('access_code')
    ->sensitive();
```

<DynamicSetting language="php" methods="sensitive()" expressions="none" />

## Customizing the completion notification

Override `public static function getCompletedNotificationTitle(): string` or `public static function getCompletedNotificationBody(int $rows, int $failed, int $skipped): string` on your importer to change the notification text.

To customize the notification after Filament adds the download link, override `public static function modifyCompletedNotification(Notification $notification, int $rows, int $failed, int $skipped): Notification` using `Filament\Notifications\Notification`. Replacing the body also replaces the link.

## Authorizing imports

The worker restores the requester and rechecks panel, tenant, page, action and resource access. Use `canAccessPanel()` or Laravel's `can` middleware for panel checks. Custom HTTP middleware doesn't run in the worker.

Use `authorize()` on the action to restrict who may import. Filament checks the model policy's `viewAny()` for access, `create()` for new records, and `view()` and `update()` for existing records.

On a [tenant panel](../panels/tenancy#scoping-models-to-the-current-tenant), use `scopeModelToTenant()` for each tenant-owned model that a resource doesn't already scope. Include models used in relationship lookups. Unscoped models are shared across tenants.
