---
title: Testing tables
---

## Testing which records a table shows

Open the [page](overview) as the user you're testing. Pass models or record keys to `assertCanSeeTableRecords()` and `assertCanNotSeeTableRecords()` to check the current page. For example, if projects 11 and 13 belong to North and project 12 belongs to South:

```php
use App\Models\User;

use function Filament\Testing\page;

it('only shows projects in the current organization', function (): void {
    $member = User::query()->where('email', 'member@example.com')->sole();

    page($this->actingAs($member), '/workspace/north/projects')
        ->assertOk()
        ->assertCanSeeTableRecords([11, 13])
        ->assertCanNotSeeTableRecords([12])
        ->assertCountTableRecords(2);
});
```

`assertCountTableRecords()` checks the total across all pages. You can only use it if the table returns a total.

## Changing pages

Use `goToTablePage()` to open a numbered page. With simple or cursor pagination, use `nextTablePage()` and `previousTablePage()` instead:

```php
use function Filament\Testing\page;

page($this, '/admin/projects')
    ->goToTablePage(2)
    ->assertCanSeeTableRecords([21])
    ->previousTablePage()
    ->assertCanNotSeeTableRecords([21])
    ->nextTablePage()
    ->assertCanSeeTableRecords([21]);
```

## Testing columns

Use `assertTableColumnStateSet()` and `assertTableColumnStateNotSet()` to check the value the table displays after formatting. For a list, pass the displayed values in order. A [color column](../tables/color-column) keeps `null` in place of each blank swatch.

```php
use function Filament\Testing\page;

page($this, '/workspace/north/projects')
    ->assertTableColumnExists('name', static fn (array $props): bool => $props['sortable'])
    ->assertTableColumnVisible('status')
    ->assertTableColumnStateSet('status', 'Open', record: 11)
    ->assertTableColumnStateNotSet('status', 'Closed', record: 11)
    ->assertTableColumnStateSet('tags', ['Design', 'Review'], record: 11)
    ->assertTableColumnDoesNotExist('budget');
```

The table omits columns the user can't read. Use `assertTableColumnDoesNotExist()` to check that a column is absent.

## Selecting a table

If the page has several tables, select one by its component key before using the table helpers:

```php
use function Filament\Testing\page;

page($this, '/admin/dashboard')
    ->table('open')->assertCanSeeTableRecords([11])
    ->table('closed')->assertCanNotSeeTableRecords([11]);
```

## Testing sorting

Pass `inOrder: true` to check that the records appear in the order you expect. The following examples assume you've signed in and the two projects are named `Launch` and `Review`, respectively:

```php
use function Filament\Testing\page;

page($this, '/workspace/north/projects')
    ->sortTable('name')
    ->assertCanSeeTableRecords([11, 13], inOrder: true)
    ->sortTable('name', 'desc')
    ->assertCanSeeTableRecords([13, 11], inOrder: true);
```

Pass a sortable column or a [named sort](../resources/overview#defining-a-named-sort) to `sortTable()`. Calling `sortTable('name')` repeatedly cycles through ascending, descending and the default order. Use `sortTable()` to return to the default order directly.

## Testing searches

Use `searchTable()` to search the table and `searchTableColumns()` to search [individual columns](../tables/overview#searching-records). Here, the table search includes `name`, `status` has its own search field, and only the `Launch` project is open:

```php
use function Filament\Testing\page;

page($this, '/workspace/north/projects')
    ->searchTable('Launch')
    ->searchTableColumns(['status' => 'open'])
    ->assertCanSeeTableRecords([11])
    ->searchTableColumns(['status' => 'closed'])
    ->assertCountTableRecords(0)
    ->searchTable()
    ->assertCanSeeTableRecords([13]);
```

Call `searchTable()` without an argument to clear the table search. Each call to `searchTableColumns()` replaces the column searches, so pass `[]` to clear them all.

## Testing filters

Pass the filter's name and value to `filterTable()`. For a checkbox or toggle, you can omit the value to turn it on. For a filter with a form, pass an array of field values.

```php
use function Filament\Testing\page;

page($this, '/workspace/north/projects')
    ->assertTableFilterExists('status')
    ->assertTableFilterVisible('status')
    ->filterTable('status', 'open')
    ->assertCanSeeTableRecords([11])
    ->assertCanNotSeeTableRecords([13])
    ->removeTableFilter('status')
    ->assertCanSeeTableRecords([11, 13]);
```

Use `assertTableFilterHidden()` to check a hidden filter. You can pass a closure to `assertTableFilterExists()` to check the rendered properties:

```php
use function Filament\Testing\page;

page($this, '/workspace/north/projects')
    ->assertTableFilterExists('active', static fn (array $props): bool => $props['label'] === 'Active')
    ->filterTable('active')
    ->filterTable('cost', ['from' => 100, 'until' => 500])
    ->removeTableFilter('cost', 'from');
```

Use `removeTableFilters()` to clear both searches and all removable filters. Use `resetTableFilters()` to restore the default filters without changing either search.

## Testing record actions

Pass the record or its key to `table()` on a [test action](testing-actions). The record must be on the current page:

```php
use Filament\Actions\Testing\TestAction;

use function Filament\Testing\page;

page($this, '/workspace/north/projects')
    ->callAction(TestAction::make('edit')->table(11), data: ['name' => 'Launch'])
    ->assertActionOutcome('success')
    ->assertTableColumnStateSet('name', 'Launch', record: 11);
```

## Testing header and toolbar actions

Call `table()` without a record to target a [header or toolbar action](../tables/actions#adding-actions-to-the-header), including actions in a [custom header or footer](../tables/overview#replacing-the-header-and-footer):

```php
use Filament\Actions\Testing\TestAction;

use function Filament\Testing\page;

page($this, '/workspace/north/projects')
    ->callAction(TestAction::make('create')->table(), data: ['name' => 'Launch'])
    ->assertActionOutcome('success');
```

## Testing bulk actions

Use `selectTableRecords()` to select records on the current page, then [call the action](testing-actions) with `table()->bulk()`:

```php
use Filament\Actions\Testing\TestAction;

use function Filament\Testing\page;

page($this, '/workspace/north/projects')
    ->selectTableRecords([11, 13])
    ->callAction(TestAction::make('archive')->table()->bulk())
    ->assertActionOutcome('success');
```

If the table allows selection across pages, you can change pages and call `selectTableRecords()` again to add records. Pass `[]` to clear the selection.
