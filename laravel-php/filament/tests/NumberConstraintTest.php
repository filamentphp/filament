<?php

use Filament\Page;
use Filament\Panel;
use Filament\QueryBuilder\Constraints\NumberConstraint;
use Filament\QueryBuilder\Constraints\Operators\IsFilledOperator;
use Filament\QueryBuilder\Constraints\Operators\Operator;
use Filament\QueryBuilder\Constraints\TextConstraint\Operators\ContainsOperator;
use Filament\Resources\Attribute;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class NumberConstraintOrder extends Model
{
    protected $table = 'orders';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['total' => 'decimal:3', 'items' => 'integer'];
    }

    /** @return HasMany<NumberConstraintLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(NumberConstraintLine::class, 'order_id');
    }
}

class NumberConstraintLine extends Model
{
    protected $table = 'order_lines';

    public $timestamps = false;
}

beforeEach(function (): void {
    DB::statement('create table orders (id integer primary key, total decimal(10, 3), items integer)');
    DB::statement('create table order_lines (id integer primary key, order_id integer, amount decimal(10, 3), hidden integer default 0)');
    DB::table('orders')->insert([
        ['id' => 1, 'total' => '99.999', 'items' => 1],
        ['id' => 2, 'total' => '100', 'items' => 3],
        ['id' => 3, 'total' => '250.5', 'items' => 4],
        ['id' => 4, 'total' => '500', 'items' => 2],
        ['id' => 5, 'total' => '500.001', 'items' => 9],
        ['id' => 6, 'total' => null, 'items' => null],
    ]);
    // Order 1 averages 1.3333…, which rounds to 1.33 at two decimal places. Order 2 averages exactly 1.33.
    DB::table('order_lines')->insert([
        ['order_id' => 1, 'amount' => '1', 'hidden' => 0],
        ['order_id' => 1, 'amount' => '1', 'hidden' => 0],
        ['order_id' => 1, 'amount' => '2', 'hidden' => 0],
        ['order_id' => 2, 'amount' => '1.33', 'hidden' => 0],
        ['order_id' => 3, 'amount' => '0.004', 'hidden' => 0],
        ['order_id' => 3, 'amount' => '0.004', 'hidden' => 0],
        ['order_id' => 3, 'amount' => '50', 'hidden' => 1],
    ]);
    NumberConstraintLine::addGlobalScope('visible', static fn (Builder $query) => $query->where('hidden', 0));
    $this->rule = static fn (string $constraint, string $operator, array $settings = []): array => [
        'queryBuilder' => ['boolean' => 'and', 'rules' => [['constraint' => $constraint, 'operator' => $operator, ...$settings === [] ? [] : ['settings' => $settings]]]],
    ];
});

it('compares numbers inclusively at each end of a range and leaves blank numbers out of both directions', function (): void {
    $orders = Resource::make(NumberConstraintOrder::class)->table(Table::make()
        ->columns([TextColumn::make('total'), TextColumn::make('items')])
        ->filters([QueryBuilder::make()->constraints([NumberConstraint::make('total')->nullable(), NumberConstraint::make('items')->integer()])]));
    $matching = fn (string $operator, array $settings = [], string $constraint = 'total'): array => $orders->paginate(filters: ($this->rule)($constraint, $operator, $settings))->pluck('key')->all();

    expect($matching('isMin', ['number' => 100]))->toBe([2, 3, 4, 5])
        ->and($matching('isMin.inverse', ['number' => 100]))->toBe([1])
        ->and($matching('isMax', ['number' => 500]))->toBe([1, 2, 3, 4])
        ->and($matching('isMax.inverse', ['number' => 500]))->toBe([5])
        ->and($matching('isBetween', ['from' => 100, 'to' => 500]))->toBe([2, 3, 4])
        ->and($matching('isBetween.inverse', ['from' => 100, 'to' => 500]))->toBe([1, 5])
        ->and($matching('isBetween', ['from' => 250.5, 'to' => 250.5]))->toBe([3])
        ->and($matching('equals', ['number' => 250.5]))->toBe([3])
        ->and($matching('equals.inverse', ['number' => 250.5]))->toBe([1, 2, 4, 5])
        // Three decimal places separate these from the range's ends.
        ->and($matching('isMax', ['number' => 99.999]))->toBe([1])
        ->and($matching('isMin', ['number' => 500.001]))->toBe([5])
        ->and($matching('isFilled.inverse'))->toBe([6])
        ->and($matching('isFilled'))->toBe([1, 2, 3, 4, 5])
        ->and($matching('isBetween', ['from' => 2, 'to' => 4], 'items'))->toBe([2, 3, 4]);
});

it('rejects rules without numbers, with decimals for integers and with a range that ends before it starts', function (array $settings, string $operator, string $constraint, string $field): void {
    $table = Table::make()->key('orders')->query(NumberConstraintOrder::query())
        ->columns([TextColumn::make('total'), TextColumn::make('items')])
        ->filters([QueryBuilder::make()->constraints([NumberConstraint::make('total'), NumberConstraint::make('items')->integer()])]);
    Panel::make('admin')->pages([Page::make('orders')->content([$table])])->register();

    $this->postJson('/admin/orders', ['component' => 'orders', 'method' => 'getRecords', 'arguments' => ['filters' => ($this->rule)($constraint, $operator, $settings)]])
        ->assertJsonValidationErrors("arguments.filters.queryBuilder.rules.0.settings.{$field}");
})->with([
    'text' => [['number' => 'a lot'], 'isMin', 'total', 'number'],
    'missing' => [['number' => null], 'equals', 'total', 'number'],
    'decimal for an integer' => [['number' => 2.5], 'isMax', 'items', 'number'],
    'reversed range' => [['from' => 500, 'to' => 100], 'isBetween', 'total', 'to'],
]);

it('compares related values, aggregates and counts of readable related records at full precision', function (): void {
    $table = Table::make()->key('orders')->query(NumberConstraintOrder::query())
        ->columns([TextColumn::make('lines.amount'), TextColumn::make('lines_count')->counts('lines')])
        ->filters([QueryBuilder::make()->constraints([
            // Operators that read the target as a column of the model can't compare related values.
            NumberConstraint::make('amount')->attribute('lines.amount')->label('Line amount')->nullable()->pushOperators([
                IsFilledOperator::make()->castToString(),
                ContainsOperator::make(),
                Operator::make('hasLines')->baseQuery(static fn (Builder $query) => $query->has('lines')),
            ]),
            NumberConstraint::make('lines_count')->label('Lines')->integer(),
        ])]);
    Panel::make('admin')->pages([Page::make('orders')->content([$table])])->register();
    $matching = fn (string $constraint, string $operator, array $settings): array => $this->postJson('/admin/orders', ['component' => 'orders', 'method' => 'getRecords', 'arguments' => ['filters' => ($this->rule)($constraint, $operator, $settings)]])
        ->assertOk()->json('result.records.*.key');

    // Rounding the average to two decimal places would also match order 1 here.
    expect($matching('amount', 'isMax', ['number' => 1.333, 'aggregate' => 'avg']))->toBe(['2', '3'])
        ->and($matching('amount', 'isMin', ['number' => 1.3334, 'aggregate' => 'avg']))->toBe([])
        ->and($matching('amount', 'equals', ['number' => 0.008, 'aggregate' => 'sum']))->toBe(['3'])
        ->and($matching('amount', 'isMax', ['number' => 0.01, 'aggregate' => 'max']))->toBe(['3'])
        ->and($matching('amount', 'isBetween', ['from' => 1, 'to' => 1.33, 'aggregate' => 'min']))->toBe(['1', '2'])
        // Without an aggregate, any readable related record can match. The hidden line of order 3 never does.
        ->and($matching('amount', 'equals', ['number' => 2]))->toBe(['1'])
        ->and($matching('amount', 'isMin', ['number' => 10]))->toBe([])
        ->and($matching('lines_count', 'isMax.inverse', ['number' => 2]))->toBe(['1'])
        ->and($matching('lines_count', 'equals', ['number' => 0]))->toBe(['4', '5', '6'])
        ->and($matching('amount', 'hasLines', []))->toBe(['1', '2', '3']);

    // Only rules on several related values offer aggregates.
    foreach ([['amount', 'isFilled', []], ['amount', 'contains', ['text' => '1']], ['lines_count', 'equals', ['number' => 1, 'aggregate' => 'sum']]] as [$constraint, $operator, $settings]) {
        $this->postJson('/admin/orders', ['component' => 'orders', 'method' => 'getRecords', 'arguments' => ['filters' => ($this->rule)($constraint, $operator, $settings)]])
            ->assertUnprocessable();
    }

    $this->postJson('/admin/orders', ['component' => 'orders', 'method' => 'getRecords', 'arguments' => ['filters' => ($this->rule)('amount', 'isMax', ['number' => 5, 'aggregate' => 'sum'])]])
        ->assertOk()->assertJsonPath('result.filterIndicators.0.label', 'Sum of Line amount is maximum 5');

    $this->postJson('/admin/orders', ['component' => 'orders', 'method' => 'getRecords', 'arguments' => ['filters' => ($this->rule)('lines_count', 'equals', ['number' => 1.5])]])
        ->assertJsonValidationErrors('arguments.filters.queryBuilder.rules.0.settings.number');
});

it('infers number constraints for numeric attributes and counts except the key, and rejects related values the caller may not read', function (): void {
    $orders = Resource::make(NumberConstraintOrder::class)->relationships(['lines'])
        ->attributes([Attribute::make('id'), Attribute::make('total'), Attribute::make('items'), Attribute::make('lines_count'), Attribute::make('lines.amount')->readable(false)]);
    $table = $orders->getTable()->columns([TextColumn::make('id'), TextColumn::make('total'), TextColumn::make('items'), TextColumn::make('lines_count')->counts('lines'), TextColumn::make('lines.amount')])
        ->filters([QueryBuilder::make()]);
    Panel::make('admin')->resources([$orders])->pages([Page::make('overview')->content([$table])])->register();
    $read = fn (string $constraint, string $operator, array $settings = []) => $this->postJson('/admin/overview', ['component' => 'number-constraint-orders', 'method' => 'getRecords', 'arguments' => ['filters' => ($this->rule)($constraint, $operator, $settings)]]);

    expect($read('total', 'isMin', ['number' => 500])->assertOk()->json('result.records.*.key'))->toBe(['4', '5'])
        ->and($read('lines_count', 'isMin', ['number' => 1])->assertOk()->json('result.records.*.key'))->toBe(['1', '2', '3'])
        ->and($read('total', 'isFilled.inverse')->assertOk()->json('result.records.*.key'))->toBe(['6']);
    $read('items', 'equals', ['number' => 2.5])->assertJsonValidationErrors('arguments.filters.queryBuilder.rules.0.settings.number');
    $read('lines_count', 'isFilled')->assertUnprocessable();
    $read('lines.amount', 'isMin', ['number' => 1])->assertUnprocessable();
    $read('id', 'isMin', ['number' => 1])->assertUnprocessable();
});

it('describes number rules to `records()` and summarizes them in the request locale', function (): void {
    $selections = [];
    $table = Table::make()->key('orders')->columns([TextColumn::make('total')])
        ->filters([QueryBuilder::make()->constraints([NumberConstraint::make('total')])])
        ->records(static function (array $filters) use (&$selections): array {
            $selections[] = $filters['queryBuilder']['rules'];

            return [];
        });
    Panel::make('admin')->pages([Page::make('orders')->content([$table])])->register();
    $rules = [
        ['constraint' => 'total', 'operator' => 'isBetween', 'settings' => ['from' => 1000, 'to' => 2500.125]],
        ['constraint' => 'total', 'operator' => 'isMax.inverse', 'settings' => ['number' => 0.1]],
    ];
    $request = ['component' => 'orders', 'method' => 'getRecords', 'arguments' => ['filters' => ['queryBuilder' => ['boolean' => 'or', 'rules' => $rules]]]];

    $this->postJson('/admin/orders', $request)->assertOk()
        ->assertJsonPath('result.filterIndicators.0.label', 'Total is between 1,000 and 2,500.125 or Total is greater than 0.1');
    expect($selections[0])->toBe([
        ['constraint' => 'total', 'attribute' => 'total', 'operator' => 'isBetween', 'settings' => ['from' => '1000', 'to' => '2500.125']],
        ['constraint' => 'total', 'attribute' => 'total', 'operator' => 'isMax.inverse', 'settings' => ['number' => '0.1']],
    ]);

    app()->setLocale('ar');
    $this->postJson('/admin/orders', $request)->assertOk()
        ->assertJsonPath('result.filterIndicators.0.label', 'Total بين 1,000 و2,500.125 أو Total أكبر من 0.1');
});
