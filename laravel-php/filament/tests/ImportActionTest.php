<?php

namespace Filament\Tests\Imports;

use Filament\Actions\ImportAction;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Forms\Components\TextInput;
use Filament\Models\Contracts\HasTenants;
use Filament\Notifications\Notification;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class Organization extends Model {}

class Operator extends User implements HasTenants
{
    use Notifiable;

    public function getTenants(Panel $panel): array
    {
        return Organization::all()->all();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $this->organization_id === $tenant->getKey();
    }
}

class Shelf extends Model
{
    public $timestamps = false;

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}

class ShelfProductImporter extends Importer
{
    protected static ?string $model = Product::class;

    public static function getColumns(): array
    {
        return [ImportColumn::make('sku')->requiredMapping(), ImportColumn::make('stock')->integer(), ImportColumn::make('shelf_id')->integer()];
    }

    public function resolveRecord(): ?Model
    {
        return $this->getQuery()->where('sku', $this->data['sku'])->first() ?? new Product;
    }
}

class Product extends Model
{
    public $timestamps = false;

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}

class ProductImporter extends Importer
{
    protected static ?string $model = Product::class;

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('sku')->guesses(['item_code'])->example('ABC')->requiredMapping()->rules(['required']),
            ImportColumn::make('stock')->label('Units')->integer()->rules(['required', 'integer', 'min:0']),
            ImportColumn::make('secret')->sensitive(),
            ImportColumn::make('description'),
        ];
    }

    public static function getOptionsFormComponents(): array
    {
        return [TextInput::make('warehouse')->required()];
    }

    public static function modifyCompletedNotification(Notification $notification, int $rows, int $failed, int $skipped): Notification
    {
        return $failed > $rows ? $notification->color('danger') : $notification;
    }

    public function resolveRecord(): ?Model
    {
        return $this->data['sku'] === 'D' ? null : $this->getQuery()->where('sku', $this->data['sku'])->first() ?? new Product;
    }

    protected function beforeSave(): void
    {
        $this->record->warehouse = $this->options['warehouse'];

        if (isset($this->originalData['Supplier'])) {
            $this->record->description = $this->originalData['Supplier'] . ':' . $this->originalData['Item Code'];
        }
    }

    protected function afterSave(): void
    {
        if ($this->data['sku'] === 'E') {
            throw new RuntimeException($this->data['secret']);
        }
    }
}

beforeEach(function (): void {
    $this->cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/imports.json'), true, flags: JSON_THROW_ON_ERROR);
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    DB::statement('create table notifications (id text primary key, type text, notifiable_type text, notifiable_id integer, data text, read_at text, created_at text, updated_at text)');
    DB::statement('create table jobs (id integer primary key, queue text, payload text, attempts integer, reserved_at integer, available_at integer, created_at integer)');
    DB::statement('create table operators (id integer primary key, organization_id integer)');
    DB::statement('insert into operators values (1, 1), (2, 2)');
    DB::statement("create table products (id integer primary key, sku text unique check(sku <> 'F'), stock integer, secret text, description text, warehouse text, organization_id integer)");
    DB::table('products')->insert(['sku' => 'A', 'stock' => 1, 'description' => 'Keep']);
    config(['auth.providers.users.model' => Operator::class, 'queue.default' => 'database', 'filesystems.default' => 'local']);
    $this->disk = Storage::fake('local');
    $this->actingAs(Operator::findOrFail(1));
    $this->action = ImportAction::make()->importer(ProductImporter::class)->chunkSize($this->cases['chunkSize'])->maxRows($this->cases['maxRows']);
    $this->url = '/staff/inventory';
    $this->register = function (bool $standalone = true, ?Panel $panel = null): void {
        $panel ??= Panel::make('staff')->databaseNotifications();
        $action = $this->action;

        if (! $standalone) {
            $products = Resource::make(Product::class)->actions([$action]);
            $panel->resources([$products]);
            $action = $products->getAction('import');
        }

        $panel->pages([Page::make('inventory')->content([$action])])->register();
        Route::getRoutes()->refreshNameLookups();
    };
    $this->upload = function (?string $csv = null): array {
        $reference = $this->post($this->url, [
            'component' => 'import', 'file' => UploadedFile::fake()->createWithContent('products.csv', $csv ?? $this->cases['csv']),
        ], ['Accept' => 'application/json', 'Content-Type' => 'multipart/form-data; boundary=files', 'X-Filament-Upload' => 'upload'])->assertCreated()->json('reference');

        return ['reference' => $reference, 'name' => 'products.csv'];
    };
    $this->submit = fn (array $state) => $this->postJson($this->url, [
        'component' => 'import', 'method' => 'applySurface', 'arguments' => [
            'surface' => 'modal', 'key' => 'modal', 'request' => ['component' => 'form', 'method' => 'submit', 'state' => $state, 'arguments' => (object) []],
        ],
    ]);
});

it('matches uploaded headers and imports through a tracked job', function (bool $standalone): void {
    ($this->register)($standalone);
    $this->postJson('/staff/inventory', ['component' => 'import', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])
        ->assertOk()->assertSee('ABC')->assertSee('warehouse');
    $file = ($this->upload)();
    $response = $this->postJson('/staff/inventory', [
        'component' => 'import', 'method' => 'surface', 'arguments' => [
            'surface' => 'modal', 'key' => 'modal', 'request' => ['component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['file'], 'state' => ['file' => $file], 'arguments' => (object) []],
        ],
    ])->assertOk();
    $state = $response->json('result.state');

    foreach ($this->cases['mapping'] as $column => $header) {
        expect($state["columnMap.{$column}"] ?? null)->toBe($header);
    }

    $response = ($this->submit)([...$state, 'file' => $file, 'warehouse' => 'North'])->assertOk()->assertJsonPath('result.outcome', 'accepted');
    expect(DB::table('notifications')->count())->toBe(0)->and(Product::sole()->stock)->toBe(1)
        ->and(DB::table('jobs')->sole()->payload)->not->toContain('private1');
    Queue::pop()->fire();
    $this->postJson('/staff/inventory', ['component' => 'import', 'method' => 'actionResult', 'arguments' => ['requestId' => $response->json('result.requestId')]])
        ->assertOk()->assertJson(['result' => ['outcome' => $this->cases['outcome'], 'data' => $this->cases['counts']]]);
    expect(Product::orderBy('sku')->pluck('stock', 'sku')->all())->toBe($this->cases['stock'])
        ->and(Product::first()->description)->toBe('Keep')->and(Product::where('warehouse', 'North')->count())->toBe(3)
        ->and($this->disk->allFiles('filament-imports'))->toBe([]);
    $body = Operator::findOrFail(1)->notifications()->sole()->data['content']['body']['html'];
    preg_match('/href="([^"]+)"/', $body, $matches);
    $url = html_entity_decode($matches[1]);
    $csv = $this->get($url)->assertOk()->assertDownload('failed-rows.csv')->streamedContent();
    expect($csv)->not->toContain('private', 'Secret', 'old')->toContain("'=1+2", "'=note");
    $rows = array_map(static fn (string $row): array => str_getcsv($row, escape: ''), explode("\n", trim($csv)));
    expect(array_pop($rows[0]))->toBe('error')->and(array_column(array_slice($rows, 1), 0))->toBe($this->cases['failed']);
    $this->actingAs(Operator::findOrFail(2))->get($url)->assertNotFound();
})->with([true, false]);

it('inherits resource permissions without registration and binds the import result to its original page', function (): void {
    $products = Resource::make(Product::class)->pages([
        'inventory' => ResourcePage::route('/inventory')->content([$this->action]),
        'other' => ResourcePage::route('/other')->content([$this->action]),
    ]);
    Panel::make('staff')->databaseNotifications()->resources([$products])->register();
    Route::getRoutes()->refreshNameLookups();
    $this->url = '/staff/products/inventory';
    $file = ($this->upload)("sku,stock\nA,9\n");
    $response = ($this->submit)(['file' => $file, 'columnMap.sku' => 'sku', 'columnMap.stock' => 'stock', 'warehouse' => 'West'])
        ->assertOk()->assertJsonPath('result.outcome', 'accepted');

    $products->authorizeEditUsing(static fn (): bool => false);
    Queue::pop()->fire();
    expect(Product::sole()->stock)->toBe(1);
    $poll = ['component' => 'import', 'method' => 'actionResult', 'arguments' => ['requestId' => $response->json('result.requestId')]];
    $this->postJson('/staff/products/other', $poll)->assertNotFound();
    $this->postJson($this->url, $poll)->assertOk()->assertJsonPath('result.data.failed', 1);
});

it('keeps the header offset on downloads and exposes unmapped source data only to the importer', function (): void {
    $this->action->headerOffset(1);
    ($this->register)();
    $surface = $this->postJson($this->url, ['component' => 'import', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])->assertOk();
    $example = collect(Arr::dot($surface->json()))->sole(static fn (mixed $value, string $key): bool => str_ends_with($key, '.exampleCsv'));
    $state = ['warehouse' => 'North', 'columnMap.sku' => 'sku'];
    ($this->submit)([...$state, 'file' => ($this->upload)($example)])->assertJsonPath('result.outcome', 'accepted');
    Queue::pop()->fire();
    expect(Product::where('sku', 'ABC')->exists())->toBeTrue();

    $state['columnMap.sku'] = 'Item Code';
    $file = ($this->upload)("intro\nItem Code,Supplier,description,error\nB,East,ignore,\nF,West,ignore,The row could not be saved.\n");
    ($this->submit)([...$state, 'file' => $file])->assertJsonPath('result.outcome', 'accepted');
    Queue::pop()->fire();
    expect(Product::where('sku', 'B')->sole()->description)->toBe('East:B');
    $body = Operator::findOrFail(1)->notifications()->get()->pluck('data.content.body.html')->filter()->sole();
    preg_match('/href="([^"]+)"/', $body, $matches);
    $csv = $this->get(html_entity_decode($matches[1]))->assertOk()->streamedContent();
    expect($csv)->toContain('The row could not be saved.');
    ($this->submit)([...$state, 'file' => ($this->upload)(str_replace('F,West', 'C,West', $csv))])->assertJsonPath('result.outcome', 'accepted');
    Queue::pop()->fire();
    expect(Product::where('sku', 'C')->sole()->description)->toBe('West:C');
});

it('replaces a localized error and excludes both guessed and remapped sensitive headings', function (): void {
    ($this->register)();
    app()->setLocale('ar');
    $file = ($this->upload)("sku,الخطأ,Secret,Password,Note\nE,تعذر حفظ الصف.,original,remapped,keep\n");
    ($this->submit)(['file' => $file, 'columnMap.sku' => 'sku', 'columnMap.secret' => 'Password', 'warehouse' => 'East'])
        ->assertOk()->assertJsonPath('result.outcome', 'accepted');
    app()->setLocale('en');
    Queue::pop()->fire();

    $notification = Operator::findOrFail(1)->notifications()->sole()->data['content'];
    expect(app()->getLocale())->toBe('en')->and($notification['title'])->toBe('اكتمل الاستيراد')
        ->and($notification['color'])->toBe('danger')->and($notification['status'])->toBe('danger');
    preg_match('/href="([^"]+)"/', $notification['body']['html'], $matches);
    $csv = $this->get(html_entity_decode($matches[1]))->assertOk()->streamedContent();
    expect($csv)->toContain('sku,Note,الخطأ', 'E,keep,', 'تعذر حفظ الصف.')
        ->not->toContain('original', 'remapped', 'old', 'Secret', 'Password');
});

it('validates the file, mapping and options before dispatch', function (): void {
    $this->action->maxRows(static fn (): int => 1)->fileRules(static fn (): string => 'file|max:1');
    ($this->register)();
    $state = ['warehouse' => 'North', 'columnMap.sku' => 'Item Code'];

    foreach ([...$this->cases['invalid'], "Item Code\nA\nB\n", "Item Code\n" . str_repeat('x', 1024)] as $csv) {
        ($this->submit)([...$state, 'file' => ($this->upload)($csv)])->assertOk()->assertJsonStructure(['result' => ['errors' => ['file']]]);
    }

    $file = ($this->upload)("Item Code,0\nA,2\n");
    ($this->submit)(['file' => $file])->assertOk()->assertJsonStructure(['result' => ['errors' => ['warehouse', 'columnMap.sku']]]);
    ($this->submit)([...$state, 'file' => $file, 'columnMap.sku' => 'Unknown'])->assertOk()->assertJsonStructure(['result' => ['errors' => ['columnMap.sku']]]);
    ($this->submit)([...$state, 'file' => [...$file, 'name' => 'file.exe']])->assertOk()->assertJsonStructure(['result' => ['errors' => ['file']]]);
    expect(Queue::size())->toBe(0)->and($this->disk->allFiles('filament-imports'))->toBe([]);
});

it('rolls back the import and removes its report if a deferred constraint fails on commit', function (): void {
    DB::statement('PRAGMA foreign_keys = ON');
    DB::statement('create table deliveries (recipient integer references operators(id) deferrable initially deferred)');
    DB::statement('create trigger invalid_recipient after insert on notifications begin insert into deliveries values (99); end');
    ($this->register)();
    $file = ($this->upload)("sku,stock\nA,9\nB,-1\n");
    ($this->submit)(['file' => $file, 'columnMap.sku' => 'sku', 'columnMap.stock' => 'stock', 'warehouse' => 'West'])
        ->assertOk()->assertJsonPath('result.outcome', 'accepted');
    Queue::pop()->fire();

    expect(Product::sole()->stock)->toBe(1)
        ->and(DB::table('filament_action_receipts')->sole()->outcome)->toBe('failure')
        ->and(DB::table('notifications')->count())->toBe(0)
        ->and($this->disk->allFiles('filament-files'))->toBe([]);
});

it('keeps the failed rows when the database commits but the worker misses the acknowledgement', function (): void {
    ($this->register)();
    $file = ($this->upload)("sku,stock\nA,9\nB,-1\n");
    ($this->submit)(['file' => $file, 'columnMap.sku' => 'sku', 'columnMap.stock' => 'stock', 'warehouse' => 'West'])
        ->assertOk()->assertJsonPath('result.outcome', 'accepted');
    $job = Queue::pop();
    Event::listen(TransactionCommitting::class, static function (TransactionCommitting $event): never {
        Event::forget(TransactionCommitting::class);
        $event->connection->getPdo()->commit();

        throw new RuntimeException('No acknowledgement');
    });
    $job->fire();

    expect(Product::sole()->stock)->toBe(9)
        ->and(DB::table('filament_action_receipts')->sole()->outcome)->toBe('partialSuccess')
        ->and(DB::table('notifications')->count())->toBe(1)
        ->and($this->disk->allFiles('filament-files'))->toHaveCount(1);
});

it('rechecks access in the worker and only publishes failed rows', function (string $denied): void {
    $this->allowed = true;
    $this->action->authorize(fn (): bool => $this->allowed || $denied !== 'action')->options(['warehouse' => 'East']);
    Gate::before(fn (Operator $user, string $ability): ?bool => ! $this->allowed && $denied === $ability ? false : null);
    ($this->register)(panel: Panel::make('staff')->login()->canAccessPanel(fn (): bool => $this->allowed || $denied !== 'panel')->databaseNotifications());
    $file = ($this->upload)("sku,stock\nA,9\n");
    ($this->submit)(['file' => $file, 'columnMap.sku' => 'sku', 'columnMap.stock' => 'stock', 'warehouse' => 'West'])
        ->assertOk()->assertJsonPath('result.outcome', 'accepted');
    $this->allowed = false;
    Queue::pop()->fire();
    expect(Product::sole()->stock)->toBe($denied === '' ? 9 : 1)
        ->and(Product::sole()->warehouse)->toBe($denied === '' ? 'East' : null)
        ->and(DB::table('filament_action_receipts')->sole()->outcome)->toBe($denied === '' ? 'success' : 'failure')
        ->and(DB::table('notifications')->count())->toBe(in_array($denied, ['panel', 'action'], true) ? 0 : 1)
        ->and($this->disk->allFiles('filament-files'))->toHaveCount($denied === 'update' ? 1 : 0)
        ->and($this->disk->allFiles('filament-imports'))->toBe([]);
})->with(['', 'panel', 'action', 'update']);

it('restores tenant ownership and refuses a revoked tenant before writing', function (bool $revoke): void {
    DB::statement('create table organizations (id integer primary key, name text)');
    DB::statement("insert into organizations values (1, 'North'), (2, 'South')");
    DB::table('products')->update(['organization_id' => 2]);
    ($this->register)(panel: Panel::make('staff')->tenant(Organization::class)->scopeModelToTenant(Product::class)->databaseNotifications());
    $this->url = $this->get('/staff/1/inventory', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $file = ($this->upload)("sku,stock\nA,9\nB,8\n");
    ($this->submit)(['file' => $file, 'columnMap.sku' => 'sku', 'columnMap.stock' => 'stock', 'warehouse' => 'North'])->assertOk()->assertJsonPath('result.outcome', 'accepted');

    if ($revoke) {
        DB::table('operators')->where('id', 1)->update(['organization_id' => 2]);
    }

    Queue::pop()->fire();
    expect(DB::table('products')->where('sku', 'A')->value('stock'))->toBe(1)
        ->and(DB::table('products')->where('sku', 'B')->value('organization_id'))->toBe($revoke ? null : 1)
        ->and(DB::table('filament_action_receipts')->sole()->outcome)->toBe($revoke ? 'failure' : 'partialSuccess');
})->with([true, false]);

it('imports new rows into the shelf of a nested list page and refuses a row that moves away', function (): void {
    DB::statement('create table shelves (id integer primary key)');
    DB::statement('alter table products add column shelf_id integer');
    DB::table('shelves')->insert([['id' => 1], ['id' => 2]]);
    DB::table('products')->update(['shelf_id' => 1]);
    $shelves = Resource::make(Shelf::class)->table(Table::make()->columns([TextColumn::make('id')]))->pages(['index' => ListRecords::route('/')]);
    $products = Resource::make(Product::class)->parentResource($shelves)->actions([ImportAction::make()->importer(ShelfProductImporter::class)]);
    $products->pages(['index' => ListRecords::route('/')->content([$products->getAction('import')])]);
    Panel::make('staff')->databaseNotifications()->resources([$shelves, $products])->register();
    Route::getRoutes()->refreshNameLookups();
    $this->url = $this->get('/staff/shelves/1/products', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');

    // Moving A to another shelf is refused. N joins this shelf whatever shelf the file names.
    $file = ($this->upload)("sku,stock,shelf_id\nA,5,2\nN,4,2\n");
    ($this->submit)(['file' => $file, 'columnMap.sku' => 'sku', 'columnMap.stock' => 'stock', 'columnMap.shelf_id' => 'shelf_id'])->assertOk()->assertJsonPath('result.outcome', 'accepted');
    Queue::pop()->fire();

    expect(Product::orderBy('id')->get()->map->only(['sku', 'stock', 'shelf_id'])->all())->toBe([
        ['sku' => 'A', 'stock' => 1, 'shelf_id' => 1],
        ['sku' => 'N', 'stock' => 4, 'shelf_id' => 1],
    ]);
});
