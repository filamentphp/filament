<?php

namespace Filament\Tests\Exports;

use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Attribute as ResourceAttribute;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Filters\TrashedFilter;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Modal;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use LogicException;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

class Customer extends User
{
    use Notifiable;
}

class Item extends Model {}

class Order extends Model
{
    use SoftDeletes;

    public function items(): HasMany
    {
        return $this->hasMany(Item::class);
    }

    public function firstItem(): HasOne
    {
        return $this->hasOne(Item::class)->orderBy('id');
    }
}

enum OrderAttribute: string implements HasAttribute
{
    case Status = 'status';
    case Notes = 'notes';
    case Secret = 'secret';

    public function getAttribute(): Attribute
    {
        return match ($this) {
            self::Status => Attribute::make($this)->label('Order status')->options(['sent' => 'Shipped', 'draft' => 'Draft']),
            self::Notes => Attribute::make($this)->authorizeView(static fn (?Order $record): Response => $record?->id === 1 ? Response::deny() : Response::allow()),
            self::Secret => Attribute::make($this)->authorizeView(Response::deny()),
        };
    }
}

class OrderExporter extends Exporter
{
    public static function getColumns(): array
    {
        return [
            ExportColumn::make('number')->formatStateUsing(static fn (string $state): string => strtolower($state)),
            ExportColumn::fromAttribute(OrderAttribute::Status),
            ExportColumn::fromAttribute(OrderAttribute::Notes)->formatStateUsing(static fn (string $state): string => $state === 'hidden' ? throw new LogicException : $state),
            ExportColumn::make('items_count')->counts('items'),
            ExportColumn::make('reference')->state(static fn (Order $record, OrderExporter $orders): string => ($orders->getOptions()['prefix'] ?? '#') . $record->id),
            ExportColumn::make('id')->enabledByDefault(false),
            ExportColumn::make('firstItem.id'),
            ExportColumn::fromAttribute(OrderAttribute::Secret)->label(static fn (): never => throw new LogicException),
        ];
    }
}

class NamedOrderExporter extends Exporter
{
    public static function getColumns(): array
    {
        return [
            ExportColumn::make('number'),
            ExportColumn::make('notes'),
            ExportColumn::make('secret')->state('calculated'),
            ExportColumn::make('id'),
            ExportColumn::make('reference')->state('reference'),
        ];
    }
}

class OrderOptionsExporter extends OrderExporter
{
    public static function getOptionsFormComponents(): array
    {
        return [TextInput::make('prefix'), TextInput::make('suffix')];
    }
}

class MachineOrderExporter extends Exporter
{
    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id'),
            ExportColumn::make('reference')->state('+44 1234')->preventFormulaInjection(false),
            ExportColumn::make('number')->prefix('@')->preventFormulaInjection(false)->preventFormulaInjection(null),
            ExportColumn::make('notes')->state('@support')->preventFormulaInjection(static fn (Order $record): bool => $record->id === 1),
        ];
    }
}

beforeEach(function (): void {
    $this->cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/exports.json'), true, flags: JSON_THROW_ON_ERROR);
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    DB::statement('create table notifications (id text primary key, type text, notifiable_type text, notifiable_id integer, data text, read_at text, created_at text, updated_at text)');
    DB::statement('create table jobs (id integer primary key, queue text, payload text, attempts integer, reserved_at integer, available_at integer, created_at integer)');
    DB::statement('create table customers (id integer primary key)');
    DB::statement('insert into customers values (1), (2)');
    DB::statement('create table orders (id integer primary key, number text, status text, notes text, deleted_at datetime)');
    DB::table('orders')->insert($this->cases['orders']);
    DB::statement('create table items (id integer primary key, order_id integer)');
    DB::statement('insert into items values (1, 4), (2, 4), (3, 3)');
    config(['auth.providers.users.model' => Customer::class, 'queue.default' => 'database', 'filesystems.disks.reports' => ['driver' => 'local']]);
    $this->disk = Storage::fake('reports');
    $this->actingAs(Customer::findOrFail(1));
    $this->action = ExportAction::make()->exporter(OrderExporter::class)->fileDisk('reports')->chunkSize(1)->maxRows(3);
    $this->orders = Resource::make(Order::class)->relationships(['items'])
        ->authorizeRecordUsing(static fn (Order $record): bool => $record->id !== 3)
        ->table(Table::make()->columns([TextColumn::make('number')->sortable()->searchable(), TextColumn::make('status')->searchable(isIndividual: true, isGlobal: false)])
            ->filters([SelectFilter::make('status')->options(['sent' => 'Shipped', 'draft' => 'Draft'])])->paginated([1]));
    $this->register = function (bool $clear = true, array $middleware = [], ?string $list = null): void {
        $this->orders->actions([$this->action, ExportBulkAction::make()->exporter(OrderExporter::class)->fileDisk('reports')]);
        Panel::make('staff')->middleware($middleware)->databaseNotifications()->resources([$this->orders])->pages([
            Page::make('reports')->content([$this->orders->getTableForList($list)->deselectAllRecordsWhenFiltered($clear)->toolbarActions([$this->orders->getAction('export'), $this->orders->getAction('exportSelected')])]),
        ])->register();
        Route::getRoutes()->refreshNameLookups();
    };
    $this->requestBody = ['component' => 'orders.toolbarActions.export', 'method' => 'applySurface', 'table' => $this->cases['table'], 'arguments' => [
        'surface' => 'modal', 'key' => 'modal', 'request' => ['component' => 'form', 'method' => 'submit', 'state' => $this->cases['state'], 'arguments' => (object) []],
    ]];
});

it('exports the filtered table in chunks through a tracked action', function (string $format, string $expected): void {
    ($this->register)();
    $this->postJson('/staff/reports', ['component' => 'orders.toolbarActions.export', 'method' => 'prepareSurface', 'table' => $this->cases['table'], 'arguments' => ['surface' => 'modal']])
        ->assertOk()->assertSee('Order status')->assertDontSee('secret');
    $this->requestBody['arguments']['request']['state']['format'] = $format;

    if ($expected === 'notesOnly') {
        foreach (['number', 'status', 'items_count', 'reference'] as $column) {
            $this->requestBody['arguments']['request']['state']["columnMap.{$column}.isEnabled"] = false;
        }
    }
    $response = $this->postJson('/staff/reports', $this->requestBody)->assertOk()->assertJsonPath('result.outcome', 'accepted');
    expect(DB::table('notifications')->count())->toBe(0)->and($this->disk->allFiles())->toBe([]);
    Queue::pop()->fire();
    $this->postJson('/staff/reports', ['component' => 'orders.toolbarActions.export', 'method' => 'actionResult', 'arguments' => ['requestId' => $response->json('result.requestId')]])
        ->assertOk()->assertJsonPath('result.outcome', 'success')->assertJsonPath('result.data.rows', 2);
    expect(DB::table('notifications')->count())->toBe(1);
    $path = $this->disk->allFiles()[0];
    expect($path)->toEndWith("/orders.{$format}");
    $reader = $format === 'csv' ? new CsvReader : new XlsxReader(new XlsxOptions(SHOULD_PRESERVE_EMPTY_ROWS: true));
    $reader->open($this->disk->path($path));
    $rows = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = array_map(strval(...), $row->toArray());
        }
    }
    $reader->close();
    expect($rows)->toBe($this->cases[$expected]);
})->with([['csv', 'csv'], ['xlsx', 'xlsx'], ['xlsx', 'notesOnly']]);

it('only disables CSV protection for opted-out data cells, keeping renamed headings protected', function (): void {
    $this->action->exporter(MachineOrderExporter::class);
    ($this->register)();
    $this->requestBody['arguments']['request']['state']['columnMap.reference.label'] = '=Reference';
    $this->postJson('/staff/reports', $this->requestBody)->assertOk()->assertJsonPath('result.outcome', 'accepted');
    Queue::pop()->fire();
    $file = $this->disk->get($this->disk->allFiles()[0]);
    expect(array_map(static fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", trim(substr($file, 3)))))
        ->toBe($this->cases['machineCsv']);
});

it('keeps both applied searches when the export runs on the queue', function (): void {
    ($this->register)();
    $this->requestBody['table']['filters'] = [];
    $this->requestBody['table']['search'] = 'A-';
    $this->requestBody['table']['columnSearches'] = ['status' => 'sent'];
    DB::table('orders')->insert(['id' => 5, 'number' => 'A-05', 'status' => 'draft']);
    $this->postJson('/staff/reports', $this->requestBody)->assertOk()->assertJsonPath('result.outcome', 'accepted');
    Queue::pop()->fire();
    $csv = $this->disk->get($this->disk->allFiles()[0]);
    expect($csv)->toContain('a-01')->not->toContain('a-05', 'b-03');
});

it('exports the same list and constrained count after selecting by related values', function (): void {
    $exporter = new class extends Exporter
    {
        public static function getColumns(): array
        {
            return [
                ExportColumn::make('items.id')->listAsJson(),
                ExportColumn::make('recent')->counts(['items' => static fn (Builder $query) => $query->where('id', '>', 1)]),
                ExportColumn::make('notes')->counts(static fn () => null),
                ExportColumn::make('secret')->counts('items'),
            ];
        }
    };
    $this->orders->attributes([
        ResourceAttribute::make('items.id'),
        ResourceAttribute::make('recent'),
        ResourceAttribute::make('notes'),
        ResourceAttribute::fromAttribute(OrderAttribute::Secret),
    ]);
    $this->orders->table(Table::make()->columns([
        TextColumn::make('items.id')->searchable(),
        TextColumn::make('recent')->counts(['items' => static fn (Builder $query) => $query->where('id', '>', 1)])
            ->sortable()->searchable(isIndividual: true, isGlobal: false),
    ]));
    $this->action->exporter($exporter::class)->columnMapping(false);
    ($this->register)();
    $this->requestBody['table'] = ['component' => 'orders', 'search' => '2', 'columnSearches' => ['recent' => '1'], 'sort' => 'recent'];
    $this->requestBody['arguments']['request']['state'] = ['format' => 'csv'];
    $this->postJson('/staff/reports', $this->requestBody)->assertOk()->assertJsonPath('result.outcome', 'accepted');
    Queue::pop()->fire();
    expect($this->disk->get($this->disk->allFiles()[0]))->toContain('"[1,2]",1')->not->toContain('=1+1')->not->toContain('Secret');
});

it('lets the submit button inherit a custom export trigger color', function (): void {
    $this->action->modal(static fn (Modal $modal): Modal => $modal->heading('Download orders'))->color('success');
    ($this->register)();

    $this->postJson('/staff/reports', ['component' => 'orders.toolbarActions.export', 'method' => 'prepareSurface', 'table' => $this->cases['table'], 'arguments' => ['surface' => 'modal']])
        ->assertOk()->assertJsonPath('result.schema.1.schema.0.key', 'footer.submit')->assertJsonMissingPath('result.schema.1.schema.0.props.color');
});

it('keeps the column picker defaults when replacing the modal to change its label', function (): void {
    $this->action->columnMappingColumns(2)->modal(Modal::make()->submitActionLabel('Send'));
    ($this->register)();

    $this->get('/staff/reports', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.surfaces.modal.props.width', '3xl')
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.surfaces.modal.props.submitActionLabel', 'Send');
    $this->postJson('/staff/reports', ['component' => 'orders.toolbarActions.export', 'method' => 'prepareSurface', 'table' => $this->cases['table'], 'arguments' => ['surface' => 'modal']])
        ->assertOk()->assertJsonPath('result.schema.1.schema.0.props.color', 'primary');
});

it('freezes selected keys and read identifiers after exclusions and queues one job', function (): void {
    $this->orders->readIdentifierUsing(static fn (Order $record): string => $record->number);
    ($this->register)(false);
    $this->requestBody['component'] = 'orders.toolbarActions.exportSelected';
    $this->postJson('/staff/reports', $this->requestBody)->assertNotFound();
    $this->requestBody['table']['selection'] = str_repeat('x', 40);
    $this->postJson('/staff/reports', $this->requestBody)->assertConflict();
    expect(Queue::size())->toBe(0);

    $arguments = ['filters' => [], 'selectAll' => true];
    $read = static fn (array $arguments): array => ['component' => 'orders', 'method' => 'getRecords', 'arguments' => $arguments];
    $selection = $this->postJson('/staff/reports', $read($arguments))->assertOk()->json('result.recordSelection');
    expect($selection['count'])->toBe(3);
    $selection = $this->postJson('/staff/reports', $read(['filters' => [], 'selection' => $selection['token'], 'deselect' => ['1']]))->assertOk()->json('result.recordSelection');
    expect($selection['excluded'])->toBe(1);
    $this->requestBody['table'] = ['component' => 'orders', 'filters' => ['status' => 'draft'], 'search' => 'C-02', 'columnSearches' => ['status' => 'draft'], 'selection' => $selection['token']];
    $this->postJson('/staff/reports', $this->requestBody)->assertOk()->assertJsonPath('result.outcome', 'accepted');
    expect(Queue::size())->toBe(1);
    Cache::flush();
    DB::table('orders')->where('id', 2)->update(['number' => 'Changed']);
    DB::table('orders')->insert(['id' => 5, 'number' => 'New', 'status' => 'sent']);
    Queue::pop()->fire();
    $file = $this->disk->get($this->disk->allFiles()[0]);
    expect(array_map(static fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", trim(substr($file, 3)))))
        ->toBe(array_slice($this->cases['csv'], 0, 2));
});

it('rechecks search permission before exporting retained keys after the search was cleared', function (): void {
    $allowed = true;
    $this->orders->table(Table::make()->columns([
        TextColumn::make('number')->searchable(static function () use (&$allowed): bool {
            return $allowed;
        }),
        TextColumn::make('status')->searchable(),
    ]));
    ($this->register)(false);
    $selection = $this->postJson('/staff/reports', ['component' => 'orders', 'method' => 'getRecords', 'arguments' => ['search' => 'A-01', 'selectAll' => true]])
        ->assertOk()->assertJsonPath('result.recordSelection.count', 1)->json('result.recordSelection.token');
    $this->requestBody['component'] = 'orders.toolbarActions.exportSelected';
    $this->requestBody['table'] = ['component' => 'orders', 'selection' => $selection];
    $this->postJson('/staff/reports', $this->requestBody)->assertOk()->assertJsonPath('result.outcome', 'accepted');
    $allowed = false;
    Queue::pop()->fire();
    expect($this->disk->allFiles())->toBe([])->and(DB::table('notifications')->count())->toBe(0);
});

it('exports selected deleted records but skips those restored since selection', function (): void {
    DB::table('orders')->whereIn('id', [1, 4])->update(['deleted_at' => now()]);
    $this->orders->generationUsing(static fn (Order $record): int => $record->trashed() ? 1 : 2)
        ->table(Table::make()->columns([TextColumn::make('number')])->filters([TrashedFilter::make()]));
    ($this->register)();
    $filters = ['trashed' => ['value' => '1']];
    $selection = $this->postJson('/staff/reports', ['component' => 'orders', 'method' => 'getRecords', 'arguments' => ['filters' => $filters, 'selectAll' => true]])
        ->assertOk()->assertJsonPath('result.recordSelection.count', 3)->json('result.recordSelection.token');
    $this->requestBody['component'] = 'orders.toolbarActions.exportSelected';
    $this->requestBody['table'] = ['component' => 'orders', 'filters' => $filters, 'selection' => $selection];
    $this->postJson('/staff/reports', $this->requestBody)->assertOk()->assertJsonPath('result.outcome', 'accepted');
    DB::table('orders')->where('id', 1)->update(['deleted_at' => null]);
    Queue::pop()->fire();
    expect($this->disk->get($this->disk->allFiles()[0]))->toContain('a-01', 'c-02')->not->toContain('b-03', 'd-04');
});

it('delivers the notification in the requester’s language without changing the worker locale', function (): void {
    ($this->register)();
    app()->setLocale('ar');
    $this->postJson('/staff/reports', $this->requestBody)->assertOk()->assertJsonPath('result.outcome', 'accepted');
    app()->setLocale('en');
    Queue::pop()->fire();
    $content = Customer::findOrFail(1)->notifications()->sole()->data['content'];
    expect($content['title'])->toBe('اكتمل التصدير')
        ->and($content['body']['html'])->toContain('عدد الصفوف المصدّرة: 2.', 'تنزيل')
        ->and(app()->getLocale())->toBe('en');
});

it('rejects an oversized request and never publishes a partial file if the filter grows', function (): void {
    ($this->register)();
    $this->requestBody['table']['filters'] = [];
    $this->postJson('/staff/reports', $this->requestBody)->assertOk()->assertJsonPath('result.errors.format', 'This file exceeds the row limit of 3.');
    expect(Queue::size())->toBe(0);
    $this->requestBody['table'] = $this->cases['table'];
    $this->postJson('/staff/reports', $this->requestBody)->assertOk()->assertJsonPath('result.outcome', 'accepted');
    DB::table('orders')->insert([['id' => 5, 'number' => 'E', 'status' => 'sent'], ['id' => 6, 'number' => 'F', 'status' => 'sent']]);
    Queue::pop()->fire();
    expect($this->disk->allFiles())->toBe([])->and(DB::table('notifications')->count())->toBe(0);
});

it('uses all visible columns without a picker and keeps a query limit across chunks', function (): void {
    $this->orders->relationships(['items', 'firstItem']);
    $this->action->columnMapping(false)->modifyQueryUsing(static fn (Builder $query): Builder => $query->limit(1))->maxRows(1)
        ->options(['prefix' => 'ORD-'])->fileName(static fn (Exporter $exporter): string => $exporter->getOptions()['prefix'] . 'report');
    ($this->register)();
    $this->requestBody['arguments']['request']['state'] = ['format' => 'csv'];
    $this->postJson('/staff/reports', $this->requestBody)->assertOk()->assertJsonPath('result.outcome', 'accepted');
    Queue::pop()->fire();
    $path = $this->disk->allFiles()[0];
    expect($path)->toEndWith('/ORD-report.csv')
        ->and($this->disk->get($path))->toContain('Order status', 'a-01', 'ORD-4,4,1')->not->toContain('b-03', 'Secret');
});

it('only applies case authorization to columns built with `fromAttribute()` and always enforces `readable(false)`', function (string $exporter): void {
    $this->orders->attributes([
        ResourceAttribute::make('number'),
        ResourceAttribute::make('status'),
        ResourceAttribute::fromAttribute(OrderAttribute::Notes),
        ResourceAttribute::fromAttribute(OrderAttribute::Secret),
        ResourceAttribute::make('id')->readable(false),
    ]);
    $this->action->exporter($exporter)->columnMapping(false);
    ($this->register)();
    $this->requestBody['arguments']['request']['state'] = ['format' => 'csv'];
    $this->postJson('/staff/reports', $this->requestBody)->assertOk()->assertJsonPath('result.outcome', 'accepted');
    Queue::pop()->fire();
    $file = $this->disk->get($this->disk->allFiles()[0]);
    expect($file)->toContain('Notes')->not->toContain('Id', 'denied');

    if ($exporter === NamedOrderExporter::class) {
        expect($file)->toContain('Secret', 'B-03,hidden,calculated');
    } else {
        expect($file)->not->toContain('Secret', 'hidden');
    }
})->with([NamedOrderExporter::class, OrderExporter::class]);

it('does not export a stored field under a registered aggregate alias on a named list without a default', function (): void {
    $this->orders->table(Table::make()->columns([TextColumn::make('number'), TextColumn::make('notes')->counts('items')]))
        ->list(null)->lists(['active' => RecordList::make()]);
    $this->action->exporter(NamedOrderExporter::class)->maxRows(null);
    ($this->register)(list: 'active');
    $this->requestBody['component'] = 'orders:active.toolbarActions.export';
    $this->requestBody['table'] = ['component' => 'orders:active'];
    $this->postJson('/staff/reports', ['component' => $this->requestBody['component'], 'method' => 'prepareSurface', 'table' => $this->requestBody['table'], 'arguments' => ['surface' => 'modal']])
        ->assertOk()->assertSee('columnMap.number')->assertDontSee('columnMap.notes');
    $this->requestBody['arguments']['request']['state'] = ['format' => 'csv', 'columnMap.number.isEnabled' => true, 'columnMap.number.label' => 'Number'];
    $this->postJson('/staff/reports', $this->requestBody)->assertOk()->assertJsonPath('result.outcome', 'accepted');
    Queue::pop()->fire();
    expect($this->disk->get($this->disk->allFiles()[0]))->toContain('B-03')->not->toContain('hidden');
});

it('rechecks panel `can` middleware before writing a file', function (): void {
    $this->allowed = true;
    Gate::define('access-staff', fn (Customer $user): bool => $this->allowed);
    ($this->register)(middleware: ['can:access-staff']);
    $this->postJson('/staff/reports', $this->requestBody)->assertOk()->assertJsonPath('result.outcome', 'accepted');
    $this->allowed = false;
    Queue::pop()->fire();
    expect($this->disk->allFiles())->toBe([])->and(DB::table('notifications')->count())->toBe(0);
});

it('defaults to the resolved table columns including calculated but not denied columns', function (): void {
    $this->orders->attributes([ResourceAttribute::make('number'), ResourceAttribute::make('notes'), ResourceAttribute::make('secret')]);
    $this->orders->table(Table::make()->persistColumnsInSession(false)->columns([
        TextColumn::make('number'),
        TextColumn::make('notes')->toggleable(),
        TextColumn::fromAttribute(OrderAttribute::Secret),
        TextColumn::make('reference')->state('reference'),
    ]));
    $this->action->exporter(NamedOrderExporter::class)->columnMapping(false)->enableVisibleTableColumnsByDefault()->maxRows(null);
    ($this->register)();
    $this->requestBody['table'] = ['component' => 'orders', 'columnState' => ['reordered' => false, 'columns' => [['name' => 'notes', 'visible' => false]]]];
    $this->requestBody['arguments']['request']['state'] = ['format' => 'csv'];
    $this->postJson('/staff/reports', $this->requestBody)->assertOk()->assertJsonPath('result.outcome', 'accepted');
    Queue::pop()->fire();
    $file = $this->disk->get($this->disk->allFiles()[0]);
    expect($file)->toContain('Number,Reference')->not->toContain('Secret', 'Notes');
});

it('injects the same merged options at submission and in the worker', function (): void {
    $seen = [];
    $this->action->exporter(OrderOptionsExporter::class)->options(['prefix' => 'trusted-'])
        ->modifyQueryUsing(static function (array $options, OrderOptionsExporter $exporter) use (&$seen): void {
            $seen[] = [$options, $exporter->getOptions()];
        });
    ($this->register)();
    $this->requestBody['arguments']['request']['state'] += ['prefix' => 'submitted-', 'suffix' => 'end'];
    $this->postJson('/staff/reports', $this->requestBody)->assertOk()->assertJsonPath('result.outcome', 'accepted');
    Queue::pop()->fire();
    $expected = ['prefix' => 'trusted-', 'suffix' => 'end'];
    expect($seen)->toBe([[$expected, $expected], [$expected, $expected]]);
});

it('uses the mounted action query and file configuration and rechecks it on download', function (?string $record): void {
    $this->orders->actions([$this->action]);
    $this->allowed = true;
    $mounted = $this->orders->getAction('export')
        ->authorize(fn (): bool => $this->allowed && request()->route('record') === $record && request()->query('region') === 'north')
        ->modifyQueryUsing(static fn (Builder $query): Builder => $query->when(request()->query('order'), static fn (Builder $query, string $order): Builder => $query->whereKey($order)))
        ->fileName('mounted');
    $page = ResourcePage::route($record === null ? '/reports' : '/{record}/reports');
    $this->orders->pages(['reports' => $page->content([$this->orders->getTable()->toolbarActions([$mounted])])]);
    Panel::make('staff')->databaseNotifications()->resources([$this->orders])->register();
    Route::getRoutes()->refreshNameLookups();
    $url = $record === null ? '/staff/orders/reports' : '/staff/orders/4/reports';
    $this->postJson($url . '?region=north&order=4', $this->requestBody)->assertOk()->assertJsonPath('result.outcome', 'accepted');
    Queue::pop()->fire();
    expect($this->disk->allFiles())->toHaveCount(1);
    $path = $this->disk->allFiles()[0];
    expect($path)->toEndWith('/mounted.csv')->and($this->disk->get($path))->toContain('a-01')->not->toContain('b-03');
    $html = Customer::findOrFail(1)->notifications()->sole()->data['content']['body']['html'];
    preg_match('/href="([^"]+)"/', $html, $matches);
    $url = html_entity_decode($matches[1]);
    $this->get($url)->assertOk()->assertDownload('mounted.csv')->assertStreamedContent($this->disk->get($path));
    $this->allowed = false;
    $this->get($url)->assertNotFound();
})->with([null, '4']);

it('does not run a stale mounted copy after replacing its registration', function (): void {
    ($this->register)();
    $this->postJson('/staff/reports', $this->requestBody)->assertOk()->assertJsonPath('result.outcome', 'accepted');
    $this->orders->actions([$this->action]);
    Queue::pop()->fire();
    expect($this->disk->allFiles())->toBe([])->and(DB::table('notifications')->count())->toBe(0);
});
