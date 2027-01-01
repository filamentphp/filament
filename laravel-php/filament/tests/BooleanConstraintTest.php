<?php

use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Filament\Page;
use Filament\Panel;
use Filament\QueryBuilder\Constraints\BooleanConstraint;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\InvalidSelection;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class BooleanConstraintProject extends Model
{
    protected $table = 'projects';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['is_archived' => 'boolean', 'is_featured' => 'boolean', 'is_internal' => 'boolean'];
    }
}

enum BooleanConstraintProjectAttribute: string implements HasAttribute
{
    case IsInternal = 'is_internal';

    public function getAttribute(): Attribute
    {
        return Attribute::make($this)
            ->label('Internal')
            ->authorizeView(static fn (GenericUser $user): Response => $user->role === 'staff' ? Response::allow() : Response::deny());
    }
}

beforeEach(function (): void {
    DB::statement('create table projects (id integer primary key, is_archived boolean not null, is_featured boolean, is_internal boolean, stock integer)');
    DB::table('projects')->insert([
        ['id' => 1, 'is_archived' => true, 'is_featured' => true, 'is_internal' => true, 'stock' => 0],
        ['id' => 2, 'is_archived' => false, 'is_featured' => false, 'is_internal' => false, 'stock' => 1],
        ['id' => 3, 'is_archived' => false, 'is_featured' => null, 'is_internal' => null, 'stock' => null],
    ]);
    $this->projects = Resource::make(BooleanConstraintProject::class)->table(Table::make()
        ->columns([TextColumn::make('is_archived'), TextColumn::make('is_featured')])
        ->filters([QueryBuilder::make()->constraints([
            BooleanConstraint::make('is_archived'),
            BooleanConstraint::make('is_featured')->nullable(),
        ])]));
    $this->matching = fn (string $constraint, string $operator, ?array $settings = null): array => $this->projects->paginate(filters: [
        'queryBuilder' => ['boolean' => 'and', 'rules' => [['constraint' => $constraint, 'operator' => $operator, ...$settings === null ? [] : ['settings' => $settings]]]],
    ])->pluck('key')->all();
});

it('matches true and false exactly and counts false as filled', function (): void {
    $matching = $this->matching;

    expect($matching('is_archived', 'isTrue'))->toBe([1])
        ->and($matching('is_archived', 'isTrue.inverse'))->toBe([2, 3])
        ->and($matching('is_featured', 'isTrue'))->toBe([1])
        ->and($matching('is_featured', 'isTrue.inverse'))->toBe([2])
        ->and($matching('is_featured', 'isFilled'))->toBe([1, 2])
        ->and($matching('is_featured', 'isFilled.inverse'))->toBe([3]);
});

it('describes true and false to `records()` as values', function (): void {
    $selections = [];
    $table = Table::make()->key('projects')->columns([TextColumn::make('is_archived'), TextColumn::make('is_featured')])
        ->filters([QueryBuilder::make()->constraints([
            BooleanConstraint::make('is_archived')->label('Archived'),
            BooleanConstraint::make('is_featured')->label('Featured')->nullable(),
        ])])
        ->records(static function (array $filters) use (&$selections): array {
            $selections[] = $filters['queryBuilder']['rules'] ?? null;

            return [];
        });
    Panel::make('admin')->pages([Page::make('projects')->content([$table])])->register();
    $rules = [
        ['constraint' => 'is_archived', 'operator' => 'isTrue'],
        ['constraint' => 'is_archived', 'operator' => 'isTrue.inverse'],
        ['constraint' => 'is_featured', 'operator' => 'isFilled.inverse'],
    ];

    $this->postJson('/admin/projects', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['filters' => ['queryBuilder' => ['boolean' => 'or', 'rules' => $rules]]]])
        ->assertOk()
        ->assertJsonPath('result.filterIndicators.0.label', 'Archived is true or Archived is false or Featured is blank');

    expect($selections[0])->toBe([
        ['constraint' => 'is_archived', 'attribute' => 'is_archived', 'operator' => 'isTrue', 'value' => true],
        ['constraint' => 'is_archived', 'attribute' => 'is_archived', 'operator' => 'isTrue.inverse', 'value' => false],
        ['constraint' => 'is_featured', 'attribute' => 'is_featured', 'operator' => 'isFilled.inverse'],
    ]);

    app()->setLocale('ar');
    $this->postJson('/admin/projects', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['filters' => ['queryBuilder' => ['boolean' => 'and', 'rules' => [$rules[1]]]]]])
        ->assertOk()->assertJsonPath('result.filterIndicators.0.label', 'Archived خاطئ');
    $this->get('/admin/projects', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.filters.0.props.constraints.0.operators.0.label', 'صحيح')
        ->assertJsonPath('props.page.schema.0.props.filters.0.props.constraints.0.operators.0.inverseLabel', 'خاطئ');
});

it('infers nullable boolean constraints only for boolean attributes the caller can view', function (): void {
    $table = Table::make()->key('projects')
        ->columns([TextColumn::make('is_archived'), TextColumn::fromAttribute(BooleanConstraintProjectAttribute::IsInternal), TextColumn::make('stock')])
        ->filters([QueryBuilder::make()]);
    $projects = Resource::make(BooleanConstraintProject::class)->table($table);
    Panel::make('admin')->resources([$projects])->pages([Page::make('projects')->content([$projects->getTable()])])->register();

    $this->actingAs(new GenericUser(['id' => 1, 'role' => 'staff']));
    $constraints = $this->get('/admin/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.filters.0.props.constraints');
    expect(collect($constraints)->map(static fn (array $constraint): array => [$constraint['name'], $constraint['label'], $constraint['icon'], array_column($constraint['operators'], 'name')])->all())->toBe([
        ['is_archived', 'Is archived', 'query-builder::constraints.boolean', ['isTrue', 'isFilled']],
        ['is_internal', 'Internal', 'query-builder::constraints.boolean', ['isTrue', 'isFilled']],
    ])
        ->and(collect($constraints[0]['operators'])->only([0])->map(static fn (array $operator): array => [$operator['label'], $operator['inverseLabel']])->all())->toBe([['Is true', 'Is false']])
        ->and($projects->paginate(filters: ['queryBuilder' => ['boolean' => 'and', 'rules' => [['constraint' => 'is_internal', 'operator' => 'isTrue.inverse']]]])->pluck('key')->all())->toBe([2]);

    $this->actingAs(new GenericUser(['id' => 2, 'role' => 'guest']));
    $constraints = $this->get('/admin/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.filters.0.props.constraints');
    expect(array_column($constraints, 'name'))->toBe(['is_archived'])
        ->and(fn () => $projects->paginate(filters: ['queryBuilder' => ['boolean' => 'and', 'rules' => [['constraint' => 'is_internal', 'operator' => 'isTrue']]]]))->toThrow(InvalidSelection::class);
});
