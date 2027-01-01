<?php

namespace PageTable;

use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ListTab;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Stat;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

class Order extends Model
{
    public $timestamps = false;
}

class ListOrders extends ListRecords
{
    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
            Stat::make('Orders', static fn (Context $context): int => $context->getPageTableQuery()->count()),
            Stat::make('Revenue', static fn (Context $context): int => (int) $context->getPageTableQuery()->sum('total')),
            Stat::make('Everyone', static fn (Context $context): int => $context->newQuery(Order::class)->count()),
            $this->getTable(),
        ]);
    }

    public function getTabs(): array
    {
        return [
            'all' => ListTab::make(),
            'large' => ListTab::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('total', '>=', 100)),
        ];
    }
}

beforeEach(function (): void {
    $this->case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/page-tables.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table orders (id integer primary key, number varchar(20), status varchar(20), total integer, hidden boolean)');
    DB::table('orders')->insert($this->case['orders']);

    $this->orders = Resource::make(Order::class)
        ->attributes([Attribute::make('number'), Attribute::make('status'), Attribute::make('total')])
        ->list(RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('hidden', false))->filters([SelectFilter::make('status')->options(['shipped' => 'Shipped', 'new' => 'New'])])->paginated([1]))
        ->table(Table::make()->columns([TextColumn::make('number')->searchable(isIndividual: true), TextColumn::make('status'), TextColumn::make('total')->sortable()]))
        ->pages(['index' => ListOrders::route('/')]);
    Panel::make('admin')->resources([$this->orders])->register();
});

it('shows the page table stats on the first render', function (): void {
    $schema = $this->get('/admin/orders', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema');

    expect(array_map(static fn (array $node): string => $node['props']['value'], array_slice($schema, 0, 3)))->toBe($this->case['initial']['values'])
        ->and($schema[0]['pageState'])->toBe($this->case['initial']['pageState'])
        ->and($schema[1]['pageState'])->toBe($this->case['initial']['pageState'])
        ->and($schema[2])->not->toHaveKey('pageState');
});

it('refreshes the page table stats with the state the table sends', function (array $case, mixed $table): void {
    $page = $this->get('/admin/orders', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $response = $this->postJson($page['methodsUrl'], [
        'component' => $this->case['stats'][0], 'method' => 'filament:refresh', 'arguments' => ['components' => $this->case['stats']],
        'pageTables' => [$this->case['table'] => $table],
    ])->assertOk();

    if (isset($case['status'])) {
        expect(array_column($response->json('result'), 'status'))->toBe([$case['status'], $case['status']]);

        if (isset($case['errorField'])) {
            $this->postJson($page['methodsUrl'], ['component' => $this->case['stats'][0], 'method' => 'filament:refresh', 'pageTables' => [$this->case['table'] => $table]])
                ->assertUnprocessable()->assertOnlyJsonValidationErrors([$case['errorField']]);
        }

        return;
    }

    expect(array_map(static fn (array $result): string => $result['result']['props']['value'], $response->json('result')))->toBe($case['values']);
})->with(static function (): iterable {
    $fixture = file_get_contents(__DIR__ . '/../../../conformance/page-tables.json');

    // The browser's JSON objects and arrays stay apart, as the server reads them.
    foreach (json_decode($fixture, flags: JSON_THROW_ON_ERROR)->cases as $index => $case) {
        yield $case->name => [json_decode($fixture, true, flags: JSON_THROW_ON_ERROR)['cases'][$index], $case->table];
    }
});

it('refuses to refresh a component that neither reads page state nor polls', function (): void {
    $page = $this->get('/admin/orders', ['X-Inertia' => 'true'])->assertOk()->json('props.page');

    $this->postJson($page['methodsUrl'], ['component' => $this->case['unrelated'], 'method' => 'filament:refresh', 'pageTables' => [$this->case['table'] => (object) []]])->assertNotFound();
});

it('requires the key of the table to read when the page has several', function (): void {
    Panel::make('reports')->resources([$this->orders])->pages([Page::make('overview')->content([
        Stat::make('Orders', static fn (Context $context): int => $context->getPageTableQuery()->count()),
        $this->orders->getTable()->key('first'),
        $this->orders->getTable()->key('second'),
    ])])->register();

    $this->withoutExceptionHandling()->get('/reports/overview', ['X-Inertia' => 'true']);
})->throws(LogicException::class, 'The page has several tables. Pass the key of the table to read.');

it('reads a named table when the page has several', function (): void {
    Panel::make('reports')->resources([$this->orders])->pages([Page::make('overview')->content([
        Stat::make('Orders', static fn (Context $context): int => $context->getPageTableQuery('second')->count()),
        $this->orders->getTable()->key('first'),
        $this->orders->getTable()->key('second'),
    ])])->register();

    $this->postJson('/reports/overview', [
        'component' => 'orders::stat', 'method' => 'filament:refresh',
        'pageTables' => ['first' => ['search' => 'A-'], 'second' => ['filters' => ['status' => 'new']]],
    ])->assertOk()->assertJsonPath('result.props.value', '1')->assertJsonPath('result.pageState', ['pageTables.second']);
});

it('reads the filters the table restores from the session on the first render', function (): void {
    $table = $this->orders->getTable()->persistFiltersInSession();
    Panel::make('reports')->resources([$this->orders])->pages([Page::make('overview')->content([
        Stat::make('Orders', static fn (Context $context): int => $context->getPageTableQuery()->count()),
        $table,
    ])])->register();

    $this->postJson('/reports/overview', [
        'component' => $table->getKey(), 'method' => 'getRecords',
        'arguments' => ['filters' => ['status' => 'new'], 'page' => 1, 'perPage' => 1, 'sort' => null, 'direction' => 'asc'],
    ])->assertOk();

    expect($this->get('/reports/overview', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.value'))->toBe('1');
});

it('refuses to read the page table from inside a form', function (): void {
    Panel::make('reports')->resources([$this->orders])->pages([Page::make('overview')->content([
        Form::make('settings')->schema([
            Stat::make('Orders', static fn (Context $context): int => $context->getPageTableQuery()->count()),
        ]),
        $this->orders->getTable(),
    ])])->register();

    $this->withoutExceptionHandling()->get('/reports/overview', ['X-Inertia' => 'true']);
})->throws(LogicException::class, 'Only components outside forms and modals can read the page table.');

it('refuses to read the page table from a component that contains it', function (): void {
    Panel::make('reports')->resources([$this->orders])->pages([Page::make('overview')->content([
        Section::make('Orders')->key('summary')
            ->description(static fn (Context $context): string => "{$context->getPageTableQuery()->count()} orders")
            ->schema([$this->orders->getTable()]),
    ])])->register();

    $this->withoutExceptionHandling()->get('/reports/overview', ['X-Inertia' => 'true']);
})->throws(LogicException::class, 'The page table can\'t be read by the table or a component that contains it.');

it('refuses to read the page table from a component without a key', function (): void {
    Panel::make('reports')->resources([$this->orders])->pages([Page::make('overview')->content([
        Section::make('Orders')->key('summary')->schema([
            Stat::make(static fn (): string => 'Orders', static fn (Context $context): int => $context->getPageTableQuery()->count()),
            $this->orders->getTable(),
        ]),
    ])])->register();

    $this->withoutExceptionHandling()->get('/reports/overview', ['X-Inertia' => 'true']);
})->throws(LogicException::class, 'A component that reads the page table needs a `key()`.');

it('refuses to read a hidden table', function (): void {
    Panel::make('reports')->resources([$this->orders])->pages([Page::make('overview')->content([
        Stat::make('Orders', static fn (Context $context): int => $context->getPageTableQuery()->count()),
        $this->orders->getTable()->hidden(),
    ])])->register();

    $this->get('/reports/overview', ['X-Inertia' => 'true'])->assertNotFound();
});

it('refuses to read the page table while resolving visibility', function (): void {
    Panel::make('reports')->resources([$this->orders])->pages([Page::make('overview')->content([
        Stat::make('Several orders', 7)->key('several')
            ->visible(static fn (Context $context): bool => $context->getPageTableQuery()->count() > 1),
        $this->orders->getTable()->key('orders'),
    ])])->register();

    $this->withoutExceptionHandling()->get('/reports/overview', ['X-Inertia' => 'true']);
})->throws(LogicException::class, 'Read the page table in a component setting, such as a stat value, rather than a schema or visibility callback.');

it('reads every record on the first render when the filters restored from the session no longer validate', function (): void {
    $table = $this->orders->getTable()->persistFiltersInSession();
    Panel::make('reports')->resources([$this->orders])->pages([Page::make('overview')->content([
        Stat::make('Orders', static fn (Context $context): int => $context->getPageTableQuery()->count()),
        $table,
    ])])->register();

    $this->postJson('/reports/overview', [
        'component' => $table->getKey(), 'method' => 'getRecords',
        'arguments' => ['filters' => ['status' => 'new'], 'page' => 1, 'perPage' => 1, 'sort' => null, 'direction' => 'asc'],
    ])->assertOk();

    // The filter no longer offers the value the session holds.
    foreach (array_keys(session('filament.tables')) as $hash) {
        session()->put("filament.tables.{$hash}.filters", ['status' => 'gone']);
    }

    expect($this->get('/reports/overview', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.value'))->toBe('4');
});
