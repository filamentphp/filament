<?php

namespace TableSummary;

use Filament\Actions\Action;
use Filament\Agents\ResourceTools;
use Filament\Attribute as RecordAttribute;
use Filament\Contracts\HasAttribute;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\InvalidSelection;
use Filament\Resources\Record;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Tables\Columns\Summarizers\Average;
use Filament\Tables\Columns\Summarizers\Count;
use Filament\Tables\Columns\Summarizers\Range;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Tools\Request as ToolRequest;
use LogicException;

class Order extends Model
{
    public $timestamps = false;
}

beforeEach(function (): void {
    DB::statement('create table orders (id integer primary key, organization_id integer, status text, amount integer, placed_on date)');
    DB::table('orders')->insert([
        ['id' => 1, 'organization_id' => 7, 'status' => 'paid', 'amount' => 30, 'placed_on' => '2026-01-03'],
        ['id' => 2, 'organization_id' => 7, 'status' => 'paid', 'amount' => 10, 'placed_on' => '2026-01-01'],
        ['id' => 3, 'organization_id' => 7, 'status' => 'open', 'amount' => null, 'placed_on' => '2026-01-02'],
        ['id' => 4, 'organization_id' => 9, 'status' => 'open', 'amount' => 500, 'placed_on' => '2026-01-09'],
        ['id' => 5, 'organization_id' => 7, 'status' => 'open', 'amount' => 25, 'placed_on' => '2026-01-05'],
    ]);
});

function render(Table $table, array $arguments = []): array
{
    static $panels = 0;
    $panel = 'admin' . ++$panels;
    Panel::make($panel)->pages([Page::make('orders')->content([$table->key('orders')])])->register();

    return test()->postJson("/{$panel}/orders", ['component' => 'orders', 'method' => 'getRecords', 'arguments' => (object) $arguments])->assertOk()->json('result');
}

function orders(): Table
{
    return Table::make()
        ->query(static fn () => Order::query()->where('organization_id', 7))
        ->columns([TextColumn::make('status'), TextColumn::make('amount'), TextColumn::make('placed_on')]);
}

/**
 * @param  array<string, mixed>  $summary
 */
function values(array $summary): array
{
    return array_map(static fn (array $values): array => array_map(static fn (array $value): string | array | null => $value['state'] ?? $value['range'], $values), $summary['columns']);
}

it('summarizes the page and every matching record under their columns', function (): void {
    $result = render(orders()->paginated([2])->list(RecordList::make()
        ->summarize('amount', [Sum::make(), Average::make(), Count::make(), Range::make()])
        ->summarize('placed_on', Range::make('dates')->minimalDateTimeDifference())));

    expect($result['summaries']['page']['heading'])->toBe('This page')
        ->and($result['summaries']['all']['heading'])->toBe('All records')
        ->and(array_column($result['summaries']['page']['columns']['amount'], 'label'))->toBe(['Sum', 'Average', 'Count'])
        // Record 4 belongs to another organization, and record 3 has no amount.
        ->and(values($result['summaries']['page']))->toBe(['amount' => ['40', '20', '2', ['10', '30']], 'placed_on' => [['Jan 1, 2026', 'Jan 3, 2026']]])
        ->and(values($result['summaries']['all']))->toBe(['amount' => ['65', '21.667', '4', ['10', '30']], 'placed_on' => [['Jan 1, 2026', 'Jan 5, 2026']]]);

    $single = render(orders()->paginated([10])->list(RecordList::make()->summarize('amount', Sum::make())));
    expect($single['summaries'])->toBe(['all' => ['heading' => 'Summary', 'columns' => ['amount' => [['label' => 'Sum', 'state' => '65']]]]]);
});

it('keeps zero, empty and narrowed summaries distinct', function (): void {
    $result = render(orders()->paginated([10])->list(RecordList::make()
        ->summarize('amount', [
            Sum::make('open')->query(static fn (Builder $query) => $query->where('status', 'open'))->placeholder('None'),
            Sum::make('missing')->query(static fn (Builder $query) => $query->whereNull('amount'))->placeholder('None'),
            Count::make('missing_count')->query(static fn (Builder $query) => $query->whereNull('amount')),
            Count::make('nothing')->query(static fn (Builder $query) => $query->where('status', 'void')),
            Average::make('hidden')->hidden(),
            Summarizer::make('lowest')->label('Lowest')->using(static fn (Builder $query, string $attribute): mixed => $query->min($attribute))->prefix('$'),
        ])));

    expect(values($result['summaries']['all']))->toBe(['amount' => ['25', 'None', '1', '0', '$10']])
        // An all-digit ID would become an integer key.
        ->and(static fn (): RecordList => RecordList::make()->summarize('amount', Sum::make('2026')))->toThrow(LogicException::class, 'not only digits');
});

it('formats summaries with locales, money and sanitized markup', function (): void {
    app()->setLocale('ar');
    $result = render(orders()->paginated([10])->list(RecordList::make()->summarize('amount', [
        Sum::make('money')->money('EUR', divideBy: 10, locale: 'de'),
        Average::make('rounded')->numeric(decimalPlaces: 1, locale: 'de'),
        Sum::make('html')->formatStateUsing(static fn (int $state): string => "<b>{$state}</b><script>alert(1)</script>")->html(),
        Sum::make('empty')->query(static fn (Builder $query) => $query->whereNull('amount'))->html()->placeholder('—'),
    ])));
    $values = values($result['summaries']['all'])['amount'];

    expect($result['summaries']['all']['heading'])->toBe('الملخص')
        ->and(array_column($result['summaries']['all']['columns']['amount'], 'label'))->toBe(['المجموع', 'المتوسط', 'المجموع', 'المجموع'])
        ->and($values[0])->toBe("6,50\u{A0}€")
        ->and($values[1])->toBe('21,7')
        ->and($result['summaries']['all']['columns']['amount'][2])->toBe(['label' => 'المجموع', 'state' => '<b>65</b><script>alert(1)</script>', 'html' => true])
        ->and($values[3])->toBe('—');
});

it('shows only the page summary by default with simple and cursor pagination', function (PaginationMode $mode): void {
    $list = RecordList::make()->paginationMode($mode)->summarize('amount', Sum::make());
    $result = render(orders()->paginated([2])->list($list));
    $optedIn = render(orders()->paginated([2])->summaries(allTableCondition: true)->list(clone $list));
    $disabled = render(orders()->paginated([2])->summaries(pageCondition: false)->list(clone $list));

    expect(array_keys($result['summaries']))->toBe(['page'])
        ->and($result['summaries']['page']['heading'])->toBe('This page')
        ->and(values($optedIn['summaries']['all']))->toBe(['amount' => ['65']])
        ->and($disabled)->not->toHaveKey('summaries');
})->with([PaginationMode::Simple, PaginationMode::Cursor]);

it('summarizes only what the search matches, under visible columns', function (): void {
    $table = Table::make()
        ->query(static fn () => Order::query()->where('organization_id', 7))
        ->columns([TextColumn::make('status')->searchable(), TextColumn::make('amount'), TextColumn::make('placed_on')->toggleable()])
        ->list(RecordList::make()
            ->summarize('amount', Sum::make())
            ->summarize('placed_on', Count::make()));
    $result = render($table, ['search' => 'paid', 'columnManager' => ['reordered' => false, 'columns' => [['name' => 'placed_on', 'visible' => false]]]]);

    expect(values($result['summaries']['all']))->toBe(['amount' => ['40']]);
});

it('summarizes whole groups after their last record, or in the header when a group continues', function (): void {
    $list = static fn (bool $header): RecordList => RecordList::make()
        ->groups([Group::make('status')->summariesInHeader($header)])
        ->defaultGroup('status')
        ->summarize('amount', Sum::make());
    $trailing = render(orders()->paginated([3])->list($list(false)));
    $header = render(orders()->paginated([3])->list($list(true)));
    $next = render(orders()->paginated([3])->list($list(false)), ['page' => 2]);

    expect(array_column($trailing['records'], 'key'))->toBe(['3', '5', '1'])
        // The paid group continues on the next page, so its summary waits for it.
        ->and(array_map(static fn (array $group): array => [$group['key'], $group['heading'], values($group)], $trailing['groupSummaries']))
        ->toBe([['open', 'open summary', ['amount' => ['25']]]])
        ->and($trailing)->not->toHaveKey('summariesInHeader')
        ->and($header['summariesInHeader'])->toBeTrue()
        ->and(array_map(static fn (array $group): array => [$group['key'], values($group)], $header['groupSummaries']))
        ->toBe([['open', ['amount' => ['25']]], ['paid', ['amount' => ['40']]]])
        ->and(array_map(static fn (array $group): array => [$group['key'], values($group)], $next['groupSummaries']))
        ->toBe([['paid', ['amount' => ['40']]]]);
});

it('shows only group summaries in pages of groups', function (): void {
    DB::table('orders')->insert(['id' => 6, 'organization_id' => 7, 'status' => 'void', 'amount' => 0, 'placed_on' => '2026-01-06']);
    $table = orders()->paginated([2])->groupsOnly()->list(RecordList::make()
        ->groups([Group::make('status')->getTitleFromRecordUsing(static fn (Record $record): string => ucfirst($record->attributes['status']))])
        ->defaultGroup('status', 'desc')
        ->summarize('amount', Sum::make()));
    $first = render($table);
    $second = render($table, ['page' => 2]);

    expect($first['records'])->toBe([])
        ->and($first['groupsOnly'])->toBeTrue()
        ->and($first['total'])->toBe(3)
        ->and(array_map(static fn (array $group): array => [$group['key'], $group['heading'], values($group)], $first['groupSummaries']))
        ->toBe([['void', 'Void', ['amount' => ['0']]], ['paid', 'Paid', ['amount' => ['40']]]])
        ->and(array_column($second['groupSummaries'], 'heading'))->toBe(['Open'])
        ->and(values($first['summaries']['all']))->toBe(['amount' => ['65']]);

    // Cursor pages and supplied records can't summarize groups.
    $this->withoutExceptionHandling();
    expect(static fn (): array => render(orders()->groupsOnly()->list(RecordList::make()->paginationMode(PaginationMode::Cursor)->groups(['status'])->summarize('amount', Sum::make()))))
        ->toThrow(LogicException::class, 'Groups-only tables need numbered or simple pagination.')
        ->and(static fn (): array => render(Table::make()->columns([TextColumn::make('amount')])->groupsOnly()->records(static fn (): array => [])))
        ->toThrow(LogicException::class, 'Groups-only tables summarize groups in the database')
        ->and(static fn (): array => render(orders()->paginated([10])->list(RecordList::make()
            ->groups([Group::make('status')->groupQueryUsing(static fn (Builder $query) => $query->groupByRaw('substr(status, 1, ?)', [1]))])
            ->defaultGroup('status')
            ->summarize('amount', Sum::make()))))
        ->toThrow(LogicException::class, "A `groupQueryUsing()` summary key can't use query bindings.");
});

it('opens a linked record from a groups-only table', function (): void {
    Panel::make('linked')->pages([Page::make('orders')->content([orders()->paginated([1])->groupsOnly()->recordActions([Action::make('inspect')->url('/inspect')])->list(RecordList::make()->groups(['status'])->defaultGroup('status')->summarize('amount', Sum::make()))->key('orders')])])->register();

    expect($this->postJson('/linked/orders', ['component' => 'orders', 'method' => 'getRecord', 'arguments' => ['key' => '5', 'linked' => true]])->assertOk()->json('result.record.key'))->toBe('5');
});

it('narrows separate summaries to the groups on a groups-only page', function (): void {
    DB::table('orders')->insert(['id' => 6, 'organization_id' => 7, 'status' => 'void', 'amount' => 0, 'placed_on' => '2026-01-06']);
    $list = RecordList::make()->groups(['status'])->defaultGroup('status')
        ->summarize('amount', Sum::make('positive')->query(static fn (Builder $query) => $query->where('amount', '>', 0)));
    DB::enableQueryLog();
    $second = render(orders()->paginated([1])->groupsOnly()->list($list), ['page' => 2]);
    $narrowed = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), static fn (string $sql): bool => str_contains($sql, '"amount" > ?') && str_contains($sql, 'group by')));

    expect(array_map(static fn (array $group): array => [$group['key'], values($group)], $second['groupSummaries']))->toBe([['paid', ['amount' => ['40']]]])
        ->and($narrowed)->toHaveCount(1)
        ->and($narrowed[0])->toContain('exists');
});

it('summarizes records a table supplies with custom calculations only', function (): void {
    $table = Table::make()->columns([TextColumn::make('amount'), TextColumn::fromAttribute(OrderAttribute::PlacedOn)])
        ->list(RecordList::make()->summarize('amount', [
            Sum::make(),
            Summarizer::make('total')->label('Total')->using(static fn (string $scope, ?array $records, string $attribute): int => $scope === 'page' ? array_sum(array_map(static fn ($record) => $record->attributes[$attribute], $records)) : 999),
        ])->summarize('placed_on', Summarizer::make('latest')->using(static fn (): string => 'hidden')))
        ->records(static fn (): array => [1 => ['amount' => 3, 'placed_on' => '2026-01-01'], 2 => ['amount' => 4, 'placed_on' => '2026-02-01']]);
    $result = render($table);

    expect($result['summaries'])->toBe(['all' => ['heading' => 'Summary', 'columns' => ['amount' => [['label' => 'Total', 'state' => '999']]]]]);
});

enum OrderAttribute: string implements HasAttribute
{
    case PlacedOn = 'placed_on';

    public function getAttribute(): RecordAttribute
    {
        return RecordAttribute::make($this)->authorizeView(static fn (?Model $record): Response => Response::allow());
    }
}

class Organization extends Model
{
    public $timestamps = false;
}

class SummarizedOrder extends Order
{
    protected $table = 'orders';

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}

function resource(): Resource
{
    DB::statement('create table organizations (id integer primary key, rate integer)');
    DB::table('organizations')->insert([['id' => 7, 'rate' => 2], ['id' => 9, 'rate' => 100]]);

    return Resource::make(SummarizedOrder::class)->slug('orders')
        ->modifyQueryUsing(static fn (EloquentBuilder $query) => $query->where('organization_id', 7))
        ->attributes([
            Attribute::make('status')->searchable(),
            Attribute::make('amount'),
            Attribute::fromAttribute(OrderAttribute::PlacedOn),
            Attribute::make('organization.rate'),
        ])
        ->relationships(['organization'])
        ->list(RecordList::make()
            ->paginated([3])
            ->groups(['status'])
            ->summarize('amount', [Sum::make(), Count::make()])
            ->summarize('placed_on', Count::make('placed'))
            ->summarize('organization.rate', Sum::make('rates')))
        ->api();
}

it('summarizes every record a resource list matches for other callers', function (): void {
    $orders = resource();

    expect($orders->summarize('amount_sum'))->toBe(65)
        ->and($orders->summarize(['amount_sum', 'amount_count'], search: 'paid'))->toBe(['amount_sum' => 40, 'amount_count' => 2])
        // A per-record view check can't apply to a total, and the list doesn't read related values.
        ->and(static fn () => $orders->summarize('placed'))->toThrow(InvalidSelection::class)
        ->and(static fn () => $orders->summarize('rates'))->toThrow(InvalidSelection::class);
});

it('returns raw summaries the API requests alongside the page', function (): void {
    Panel::make('staff')->openApi()->resources([resource()])->pages([Page::make('overview')])->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    $this->get('/api/staff/orders?groupBy=status&summaries[all]=amount_sum&summaries[page]=amount_sum,amount_count&summaries[groups]=amount_sum')
        ->assertOk()
        ->assertJsonPath('meta.total', 4)
        ->assertJsonPath('meta.summaries', [
            'all' => ['amount_sum' => 65],
            'page' => ['amount_sum' => 55, 'amount_count' => 3],
            'groups' => [['id' => 'status', 'key' => 'open', 'values' => ['amount_sum' => 25]], ['id' => 'status', 'key' => 'paid', 'values' => ['amount_sum' => 40]]],
        ]);
    $this->get('/api/staff/orders')->assertOk()->assertJsonMissingPath('meta.summaries');
    // Agent list tools take the same parameters as arguments and return the same document.
    $tool = ResourceTools::make(['orders' => ['list']])->getTools('staff')[0];
    expect(json_decode($tool->handle(new ToolRequest(['groupBy' => 'status', 'summaries' => ['all' => ['amount_sum'], 'groups' => ['amount_sum']]])), true, flags: JSON_THROW_ON_ERROR))
        ->toBe($this->get('/api/staff/orders?groupBy=status&summaries[all]=amount_sum&summaries[groups]=amount_sum')->json());
    $this->get('/api/staff/orders?summaries[all]=placed')->assertBadRequest()->assertJsonPath('errors.0.source.parameter', 'summaries[all]');
    $this->get('/api/staff/orders?summaries[groups]=amount_sum')->assertBadRequest()->assertJsonPath('errors.0.source.parameter', 'summaries[groups]');
    $this->get('/api/staff/orders?summaries[page]=amount_sum,')->assertBadRequest()->assertJsonPath('errors.0.source.parameter', 'summaries[page]');

    $operation = $this->get('/api/staff/openapi.json')->assertOk()->json('paths./api/staff/orders.get');
    $parameter = collect($operation['parameters'])->firstWhere('name', 'summaries[all]');
    expect($parameter['schema']['items']['enum'])->toBe(['amount_sum', 'amount_count'])
        ->and($operation['responses'][200]['content']['application/vnd.api+json']['schema']['properties']['meta']['properties']['summaries']['properties']['groups']['items']['properties']['values']['properties']['amount_count'])
        ->toBe(['type' => 'integer', 'minimum' => 0]);
});

it('calculates summaries in a fixed number of queries', function (): void {
    $orders = resource();
    $count = static function (int $perPage) use ($orders): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        render(Table::make()->query(static fn (): Resource => $orders)->columns([TextColumn::make('status'), TextColumn::make('amount'), TextColumn::make('organization.rate')])->paginated([$perPage]), ['grouping' => 'status']);

        return count(DB::getQueryLog());
    };

    expect($count(1))->toBe($count(3));
});

it('runs custom group summaries only for the groups on the page', function (): void {
    $calls = 0;
    $list = RecordList::make()
        ->groups([Group::make('status')->groupQueryUsing(static fn (Builder $query) => $query->groupByRaw('lower(status)'))])
        ->defaultGroup('status')
        ->summarize('amount', Summarizer::make('highest')->using(static function (Builder $query) use (&$calls): mixed {
            $calls++;

            return $query->max('amount');
        }));

    render(orders()->paginated([1])->list(clone $list));
    $records = $calls;
    $calls = 0;
    render(orders()->paginated([1])->groupsOnly()->list(clone $list));

    // All records, the page and its one group, then all records and the page's one group.
    expect([$records, $calls])->toBe([3, 2]);
});

class Project extends Model
{
    public $timestamps = false;
}

it('matches the shared table summary cases', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, active boolean, name text, status text, budget integer)');
    DB::table('projects')->insert(json_decode(file_get_contents(__DIR__ . '/../../../conformance/reads.json'), true, flags: JSON_THROW_ON_ERROR)['projects']);
    $table = Table::make()
        ->query(static fn () => Project::query()->where('organization_id', 7))
        ->columns([TextColumn::make('name')->searchable(), TextColumn::make('status'), TextColumn::make('budget')])
        ->defaultSort('name')
        ->paginated([2, 5])
        ->list(RecordList::make()
            ->groups(['status'])
            ->summarize('budget', [Sum::make(), Average::make(), Count::make(), Range::make()])
            ->summarize('status', Count::make('open')->label('Open')->query(static fn (Builder $query) => $query->where('status', 'open'))));

    foreach (json_decode(file_get_contents(__DIR__ . '/../../../conformance/table-summaries.json'), true, flags: JSON_THROW_ON_ERROR) as $case) {
        $result = render((clone $table)->paginationMode(($case['mode'] ?? null) === 'cursor' ? PaginationMode::Cursor : PaginationMode::Default), $case['arguments']);

        expect(array_column($result['records'], 'key'))->toBe($case['keys'])
            ->and($result['summaries'] ?? null)->toEqual($case['summaries'] ?? null)
            ->and($result['groupSummaries'] ?? null)->toEqual($case['groupSummaries'] ?? null);
    }
});

class Membership extends Model
{
    public $timestamps = false;
}

it('summarizes each pivot link once, grouped by a pivot column, when the list joins', function (): void {
    DB::statement('create table memberships (id integer primary key, order_id integer, user_id integer, role text, hours integer)');
    // Links 1 and 2 repeat the same order and user. Order 4 belongs to another organization.
    DB::table('memberships')->insert([
        ['id' => 1, 'order_id' => 1, 'user_id' => 1, 'role' => 'lead', 'hours' => 5],
        ['id' => 2, 'order_id' => 1, 'user_id' => 1, 'role' => 'lead', 'hours' => 3],
        ['id' => 3, 'order_id' => 2, 'user_id' => 2, 'role' => 'member', 'hours' => 2],
        ['id' => 4, 'order_id' => 4, 'user_id' => 1, 'role' => 'lead', 'hours' => 100],
    ]);
    $table = Table::make()
        ->query(static fn () => Membership::query()->join('orders', 'orders.id', '=', 'memberships.order_id')->where('orders.organization_id', 7)->select('memberships.*'))
        ->columns([TextColumn::make('role'), TextColumn::make('hours')])
        ->list(RecordList::make()->groups(['role'])->defaultGroup('role')->summarize('hours', [Sum::make(), Count::make()]));
    $result = render($table);

    expect(values($result['summaries']['all']))->toBe(['hours' => ['10', '3']])
        ->and(array_map(static fn (array $group): array => [$group['key'], values($group)], $result['groupSummaries']))
        ->toBe([['lead', ['hours' => ['8', '2']]], ['member', ['hours' => ['2', '1']]]]);
});

it('quotes reserved group columns and keeps the table prefix in summary queries', function (): void {
    $connection = DB::connection();
    $connection->setTablePrefix('app_');
    DB::statement('create table app_entries (id integer primary key, "group" text, "order" integer)');
    DB::table('entries')->insert([['id' => 1, 'group' => 'a', 'order' => 2], ['id' => 2, 'group' => 'a', 'order' => 3], ['id' => 3, 'group' => null, 'order' => 7]]);
    $entry = new class extends Model
    {
        public $timestamps = false;

        protected $table = 'entries';
    };
    $table = Table::make()
        ->query(static fn () => $entry::query())
        ->columns([TextColumn::make('group'), TextColumn::make('order')])
        ->list(RecordList::make()->groups(['group'])->defaultGroup('group')->summarize('order', Sum::make()->query(static fn (Builder $query) => $query->where('order', '>', 2))));

    try {
        $result = render($table);
    } finally {
        $connection->setTablePrefix('');
    }

    expect(values($result['summaries']['all']))->toBe(['order' => ['10']])
        ->and(array_map(static fn (array $group): array => [$group['key'], values($group)], $result['groupSummaries']))
        ->toBe([[null, ['order' => ['7']]], ['a', ['order' => ['3']]]]);
});

it('summarizes groups with a custom key and titles that read other attributes', function (): void {
    DB::table('orders')->where('id', 2)->update(['status' => 'PAID']);
    $list = RecordList::make()
        ->groups([Group::make('status')
            ->getKeyFromRecordUsing(static fn (Record $record): string => strtolower($record->attributes['status']))
            ->getTitleFromRecordUsing(static fn (Record $record): string => "{$record->attributes['status']} from {$record->attributes['placed_on']}")
            ->orderQueryUsing(static fn (EloquentBuilder $query, string $direction) => $query->orderByRaw("lower(status) {$direction}"))
            ->groupQueryUsing(static fn (Builder $query) => $query->groupByRaw('lower(status)'))])
        ->defaultGroup('status')
        ->summarize('amount', [Sum::make(), Summarizer::make('highest')->using(static fn (Builder $query): mixed => $query->max('amount'))]);
    $groupsOnly = render(orders()->groupsOnly()->list(clone $list));
    $records = render(orders()->paginated([10])->list(clone $list));

    expect(array_map(static fn (array $group): array => [$group['key'], $group['heading'], values($group)], $groupsOnly['groupSummaries']))
        ->toBe([['open', 'open from 2026-01-02', ['amount' => ['25', '25']]], ['paid', 'paid from 2026-01-03', ['amount' => ['40', '30']]]])
        ->and(array_map(static fn (array $group): array => [$group['key'], values($group)], $records['groupSummaries']))
        ->toBe([['open', ['amount' => ['25', '25']]], ['paid', ['amount' => ['40', '30']]]]);
});

enum RestrictedOrderAttribute: string implements HasAttribute
{
    case Status = 'status';

    public function getAttribute(): RecordAttribute
    {
        return RecordAttribute::make($this)->authorizeView(static fn (?Model $record): Response => Response::allow());
    }
}

it('leaves out group summaries when the group column has a per-record view rule', function (): void {
    $result = render(Table::make()
        ->query(static fn () => Order::query()->where('organization_id', 7))
        ->columns([TextColumn::fromAttribute(RestrictedOrderAttribute::Status), TextColumn::make('amount')])
        ->list(RecordList::make()->groups(['status'])->defaultGroup('status')->summarize('amount', Sum::make())));

    expect($result)->not->toHaveKey('groupSummaries')
        ->and(values($result['summaries']['all']))->toBe(['amount' => ['65']]);
});

it('formats empty ranges with the placeholder and adds the prefix to minimal ranges', function (): void {
    $result = render(orders()->paginated([10])->list(RecordList::make()
        ->summarize('amount', Range::make('none')->query(static fn (Builder $query) => $query->whereNull('amount'))->placeholder('—'))
        ->summarize('status', Range::make('statuses')->minimalTextualDifference()->prefix('#'))));

    expect(values($result['summaries']['all']))->toBe(['amount' => ['—'], 'status' => [['#o', '#p']]]);
});
