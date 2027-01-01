<?php

use Filament\Page;
use Filament\Panel;
use Filament\QueryBuilder\Constraints\DateConstraint;
use Filament\QueryBuilder\Constraints\DateConstraint\Operators\IsAfterOperator;
use Filament\QueryBuilder\Constraints\DateConstraint\Operators\IsMonthOperator;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\InvalidSelection;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DateConstraintOrder extends Model
{
    protected $table = 'orders';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['placed_on' => 'date', 'placed_at' => 'datetime', 'reference' => 'string'];
    }
}

beforeEach(function (): void {
    // DST starts in Chisinau on 29 March 2026, so February is UTC+2 and the end of March UTC+3.
    Carbon::setTestNow(Carbon::parse('2026-03-31 10:30:45', 'UTC'));
    DB::statement('create table orders (id integer primary key, reference text, placed_on date, placed_at datetime)');
    DB::table('orders')->insert([
        ['id' => 1, 'placed_on' => '2026-02-27', 'placed_at' => '2026-02-28 21:59:59'],
        ['id' => 2, 'placed_on' => '2026-02-28', 'placed_at' => '2026-02-28 22:00:00'],
        ['id' => 3, 'placed_on' => '2026-03-01', 'placed_at' => '2026-03-01 21:59:59'],
        ['id' => 4, 'placed_on' => '2026-03-02', 'placed_at' => '2026-03-01 22:00:00'],
        ['id' => 5, 'placed_on' => null, 'placed_at' => null],
        ['id' => 6, 'placed_on' => '2025-12-31', 'placed_at' => '2026-03-31 07:31:00'],
    ]);
    $this->orders = Resource::make(DateConstraintOrder::class)->table(Table::make()
        ->columns([TextColumn::make('placed_on'), TextColumn::make('placed_at')])
        ->filters([QueryBuilder::make()->constraints([
            DateConstraint::make('placed_on')->nullable(),
            DateConstraint::make('placed_at')->time()->timezone('Europe/Chisinau'),
        ])]));
    $this->matching = fn (string $constraint, string $operator, array $settings = []): array => $this->orders->paginate(filters: [
        'queryBuilder' => ['boolean' => 'and', 'rules' => [['constraint' => $constraint, 'operator' => $operator, 'settings' => $settings]]],
    ])->pluck('key')->all();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('compares calendar dates inclusively and leaves blank dates out of both directions', function (): void {
    $matching = $this->matching;

    expect($matching('placed_on', 'isAfter', ['date' => '2026-03-01']))->toBe([3, 4])
        ->and($matching('placed_on', 'isAfter.inverse', ['date' => '2026-03-01']))->toBe([1, 2, 6])
        ->and($matching('placed_on', 'isBefore', ['date' => '2026-02-28']))->toBe([1, 2, 6])
        ->and($matching('placed_on', 'isBefore.inverse', ['date' => '2026-02-28']))->toBe([3, 4])
        ->and($matching('placed_on', 'isDate', ['date' => '2026-02-28']))->toBe([2])
        ->and($matching('placed_on', 'isDate.inverse', ['date' => '2026-02-28']))->toBe([1, 3, 4, 6])
        ->and($matching('placed_on', 'isMonth', ['month' => '2']))->toBe([1, 2])
        ->and($matching('placed_on', 'isMonth.inverse', ['month' => '2']))->toBe([3, 4, 6])
        ->and($matching('placed_on', 'isYear', ['year' => '2025']))->toBe([6])
        ->and($matching('placed_on', 'isYear.inverse', ['year' => 2025]))->toBe([1, 2, 3, 4])
        ->and($matching('placed_on', 'isFilled.inverse'))->toBe([5])
        ->and($matching('placed_on', 'isFilled'))->toBe([1, 2, 3, 4, 6]);
});

it('uses day boundaries in the constraint time zone for date-time attributes', function (): void {
    $matching = $this->matching;

    // 1 March in Chisinau runs from 22:00 UTC on 28 February to 22:00 UTC on 1 March.
    expect($matching('placed_at', 'isDate', ['date' => '2026-03-01']))->toBe([2, 3])
        ->and($matching('placed_at', 'isYear', ['year' => 2026]))->toBe([1, 2, 3, 4, 6])
        ->and($matching('placed_at', 'isAfter', ['date' => '2026-03-01T00:00:00']))->toBe([2, 3, 4, 6])
        // Picker values are local times. The selected second is included.
        ->and($matching('placed_at', 'isBefore', ['date' => '2026-03-01T23:59:59']))->toBe([1, 2, 3])
        ->and($matching('placed_at', 'isBefore', ['date' => '2026-03-02T00:00:00']))->toBe([1, 2, 3, 4]);
});

it('resolves rolling windows from now in the constraint time zone without skipping short months', function (): void {
    $matching = $this->matching;
    $relative = static fn (string $preset, array $custom = []): array => ['mode' => 'relative', 'preset' => $preset, ...$custom];

    // One month before 31 March is 28 February, not 3 March.
    expect($matching('placed_on', 'isAfter', $relative('past_month')))->toBe([2, 3, 4])
        ->and($matching('placed_on', 'isAfter', $relative('custom', ['tense' => 'past', 'relative_value' => '1', 'relative_unit' => 'month'])))->toBe([2, 3, 4])
        ->and($matching('placed_on', 'isBefore', $relative('this_year')))->toBe([6])
        // It is 13:30:45 in Chisinau, so the past three hours start at 07:30:45 UTC.
        ->and($matching('placed_at', 'isAfter', $relative('custom', ['tense' => 'past', 'relative_value' => 3, 'relative_unit' => 'hour'])))->toBe([6])
        ->and($matching('placed_at', 'isAfter', $relative('today')))->toBe([6])
        ->and(fn () => $matching('placed_on', 'isAfter', $relative('past_hour')))->toThrow(InvalidSelection::class)
        ->and(fn () => $matching('placed_on', 'isAfter', $relative('custom', ['tense' => 'past', 'relative_value' => 1, 'relative_unit' => 'hour'])))->toThrow(InvalidSelection::class)
        ->and(fn () => $matching('placed_on', 'isAfter', $relative('custom', ['tense' => 'past', 'relative_value' => 3000, 'relative_unit' => 'year'])))->toThrow(InvalidSelection::class)
        ->and(fn () => $matching('placed_on', 'isYear', ['year' => 10_000]))->toThrow(InvalidSelection::class);
});

it('describes date rules to `records()` as resolved ranges and months', function (): void {
    $selections = [];
    $table = Table::make()->key('orders')->columns([TextColumn::make('placed_on'), TextColumn::make('placed_at')])
        ->filters([QueryBuilder::make()->constraints([
            DateConstraint::make('placed_on'),
            DateConstraint::make('placed_at')->time()->timezone('Europe/Chisinau'),
        ])])
        ->records(static function (array $filters) use (&$selections): array {
            $selections[] = $filters['queryBuilder']['rules'];

            return [];
        });
    Panel::make('admin')->pages([Page::make('orders')->content([$table])])->register();
    $rules = [
        ['constraint' => 'placed_at', 'operator' => 'isDate', 'settings' => ['date' => '2026-03-01']],
        ['constraint' => 'placed_on', 'operator' => 'isBefore.inverse', 'settings' => ['mode' => 'relative', 'preset' => 'past_month']],
        ['constraint' => 'placed_on', 'operator' => 'isMonth', 'settings' => ['month' => '2']],
        ['constraint' => 'placed_at', 'operator' => 'isAfter', 'settings' => ['mode' => 'relative', 'preset' => 'past_hour']],
    ];
    $response = $this->postJson('/admin/orders', ['component' => 'orders', 'method' => 'getRecords', 'arguments' => ['filters' => ['queryBuilder' => ['boolean' => 'or', 'rules' => $rules]]]])
        ->assertOk()
        ->assertJsonPath('result.filterIndicators.0.label', 'Placed at is Mar 1, 2026 or Placed on is not before Feb 28, 2026 or Placed on is February or Placed at is after Tue, Mar 31, 2026 12:30:45');

    expect($response->json('result.appliedFilters.queryBuilder.rules.1'))->toBe($rules[1])
        ->and($selections[0])->toBe([
            ['constraint' => 'placed_at', 'attribute' => 'placed_at', 'operator' => 'isDate', 'settings' => ['date' => '2026-03-01'], 'range' => ['from' => '2026-02-28T22:00:00+00:00', 'until' => '2026-03-01T22:00:00+00:00']],
            ['constraint' => 'placed_on', 'attribute' => 'placed_on', 'operator' => 'isBefore.inverse', 'settings' => ['mode' => 'relative', 'preset' => 'past_month'], 'range' => ['from' => null, 'until' => '2026-03-01']],
            ['constraint' => 'placed_on', 'attribute' => 'placed_on', 'operator' => 'isMonth', 'settings' => ['month' => '2'], 'month' => 2],
            ['constraint' => 'placed_at', 'attribute' => 'placed_at', 'operator' => 'isAfter', 'settings' => ['mode' => 'relative', 'preset' => 'past_hour'], 'range' => ['from' => '2026-03-31T09:30:45+00:00', 'until' => null]],
        ]);

    app()->setLocale('ar');
    $this->postJson('/admin/orders', ['component' => 'orders', 'method' => 'getRecords', 'arguments' => ['filters' => ['queryBuilder' => ['boolean' => 'and', 'rules' => [$rules[2]]]]]])
        ->assertOk()->assertJsonPath('result.filterIndicators.0.label', 'Placed on هو فبراير');
});

it('infers date constraints with times for date-time attributes', function (): void {
    $orders = Resource::make(DateConstraintOrder::class)->table(Table::make()
        ->columns([TextColumn::make('reference'), TextColumn::make('placed_on'), TextColumn::make('placed_at')])
        ->filters([QueryBuilder::make()]));
    $matching = static fn (string $constraint, string $operator, array $settings = []): array => $orders->paginate(filters: [
        'queryBuilder' => ['boolean' => 'and', 'rules' => [['constraint' => $constraint, 'operator' => $operator, 'settings' => $settings]]],
    ])->pluck('key')->all();

    expect($matching('placed_at', 'isAfter', ['date' => '2026-03-01T21:59:59']))->toBe([3, 4, 6])
        ->and($matching('placed_on', 'isAfter', ['date' => '2026-03-01']))->toBe([3, 4])
        ->and($matching('placed_at', 'isAfter', ['mode' => 'relative', 'preset' => 'custom', 'tense' => 'past', 'relative_value' => '3', 'relative_unit' => 'hour']))->toBe([6])
        ->and(static fn (): array => $matching('placed_on', 'isAfter', ['mode' => 'relative', 'preset' => 'past_hour']))->toThrow(InvalidSelection::class)
        ->and($matching('placed_on', 'isFilled.inverse'))->toBe([5])
        ->and($matching('reference', 'isFilled.inverse'))->toBe([1, 2, 3, 4, 5, 6]);
});

it('keeps the date in the summary of a relabelled date operator', function (): void {
    $table = Table::make()->key('orders')->columns([TextColumn::make('placed_on')])
        ->filters([QueryBuilder::make()->constraints([
            DateConstraint::make('placed_on')->pushOperators([IsAfterOperator::make()->label('Since'), IsMonthOperator::make()->label('In')]),
        ])])
        ->records(static fn (): array => []);
    Panel::make('admin')->pages([Page::make('orders')->content([$table])])->register();
    $rules = [
        ['constraint' => 'placed_on', 'operator' => 'isAfter', 'settings' => ['date' => '2026-03-01']],
        ['constraint' => 'placed_on', 'operator' => 'isMonth', 'settings' => ['month' => '2']],
    ];

    $this->postJson('/admin/orders', ['component' => 'orders', 'method' => 'getRecords', 'arguments' => ['filters' => ['queryBuilder' => ['boolean' => 'and', 'rules' => $rules]]]])
        ->assertOk()
        ->assertJsonPath('result.filterIndicators.0.label', 'Placed on since Mar 1, 2026 and Placed on in February');
});
