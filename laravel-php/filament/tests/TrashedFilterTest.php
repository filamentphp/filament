<?php

namespace Filament\Tests\TrashedFilter;

use Filament\Forms\Components\Select;
use Filament\Models\Contracts\HasTenants;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\TrashedFilter;
use Filament\Resources\InvalidSelection;
use Filament\Resources\Pages\ListTab;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Tables\Columns\CheckboxColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\DB;

use function Filament\Testing\page;

class Organization extends Model {}

class Project extends Model
{
    use SoftDeletes;

    public const DELETED_AT = 'archived_at';

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}

class Member extends GenericUser implements HasTenants
{
    public function canAccessTenant(Model $tenant): bool
    {
        return in_array($tenant->getKey(), [1, 2], true);
    }

    public function getTenants(Panel $panel): array
    {
        return Organization::query()->whereKey([1, 2])->get()->all();
    }
}

beforeEach(function (): void {
    $this->actingAs(new Member(['id' => 1, 'manager' => true]));
    $tenancy = json_decode(file_get_contents(__DIR__ . '/../../../conformance/tenancy.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table organizations (id integer primary key, slug text)');
    DB::table('organizations')->insert($tenancy['organizations']);
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, archived_at datetime)');
    DB::table('projects')->insert($tenancy['projects']);
    DB::table('projects')->whereIn('id', [11, 12])->update(['archived_at' => now()]);
});

it('uses a select in a nested table without changing its subject or original query', function (bool $withTrashed): void {
    $source = Project::query()->where('organization_id', 1);

    if ($withTrashed) {
        $source->withTrashed();
    }

    $table = Table::make()->query($source)->columns([TextColumn::make('id')])->filters([TrashedFilter::make()]);
    Panel::make('admin')->pages([Page::make('overview')->content([
        Section::make('Details')->key('details')->schema(Schema::make()->subject(Organization::findOrFail(1))->components([$table])),
    ])])->register();

    $page = page($this, '/admin/overview')->table('details.table')
        ->assertTableFilterExists('trashed', static fn (array $props): bool => $props['schema'][0]['type'] === 'select'
            && $props['schema'][0]['props']['label'] === 'Deleted records'
            && $props['schema'][0]['props']['placeholder'] === 'Without deleted records')
        ->assertCountTableRecords(1)->assertCanSeeTableRecords([13]);
    $page->filterTable('trashed', ['value' => '1'])->assertCanSeeTableRecords([11, 13])->assertCountTableRecords(2)
        ->response->assertJsonPath('result.filterIndicators.0.label', 'With deleted records');
    $page->filterTable('trashed', ['value' => '0'])->assertCanSeeTableRecords([11])->assertCountTableRecords(1)
        ->response->assertJsonPath('result.filterIndicators.0.label', 'Only deleted records');
    $page->removeTableFilter('trashed')->assertCanSeeTableRecords([13])->assertCountTableRecords(1)
        ->response->assertJsonMissingPath('result.filterIndicators');
    expect($source->pluck('id')->all())->toBe($withTrashed ? [11, 13] : [13]);

    $source->withoutTrashed();
    $page->filterTable('trashed', ['value' => '1'])->assertCountTableRecords(1)
        ->filterTable('trashed', ['value' => '0'])->assertCountTableRecords(0);
})->with([false, true]);

it('prevents cell saves after a visible record is soft deleted', function (): void {
    DB::statement('alter table projects add column approved boolean default 0');
    $table = Table::make()->query(Project::query()->whereKey(13))->filters([TrashedFilter::make()])
        ->columns([
            CheckboxColumn::make('approved')->updateStateUsing(static fn (Project $record, bool $state) => DB::table('projects')->where('id', $record->getKey())->update(['approved' => $state])),
        ]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $arguments = ['filters' => ['trashed' => ['value' => '1']]];
    $read = ['component' => 'table', 'method' => 'getRecords', 'arguments' => $arguments];
    $this->postJson('/admin/overview', $read)->assertOk()->assertJsonPath('result.records.0.cells.0.props.disabled', false);

    DB::table('projects')->where('id', 13)->update(['archived_at' => now()]);
    $this->postJson('/admin/overview', [
        'component' => 'table', 'method' => 'updateTableColumnState',
        'arguments' => $arguments + ['key' => '13', 'column' => 'approved', 'input' => true],
    ])->assertNotFound();
    expect(DB::table('projects')->where('id', 13)->value('approved'))->toBe(0);
    $this->postJson('/admin/overview', $read)->assertOk()->assertJsonPath('result.records.0.cells.0.props.disabled', true);
});

it('isolates model visibility for tables sharing a query', function (): void {
    Project::addGlobalScope('sponsors', static function (Builder $query): void {
        if (in_array(SoftDeletingScope::class, $query->removedScopes(), true)) {
            $query->getModel()->makeHidden('sponsor_id');
        }
    });
    $source = Project::query()->where('organization_id', 1);
    Panel::make('admin')->pages([Page::make('overview')->content([
        Table::make()->key('archive')->query($source)->columns([TextColumn::make('id'), TextColumn::make('sponsor_id')])
            ->filters([TrashedFilter::make()->default(false)]),
        Table::make()->key('active')->query($source)->columns([TextColumn::make('sponsor_id')]),
    ])])->register();

    page($this, '/admin/overview')
        ->table('archive')->assertCanSeeTableRecords([11])->assertTableColumnDoesNotExist('sponsor_id')
        ->table('active')->assertTableColumnStateSet('sponsor_id', 3, record: 13);
});

it('applies the configured default only on initial load and rechecks registration on each request', function (bool $default): void {
    $filter = TrashedFilter::make('archive')->default(static fn (): bool => $default)
        ->label('Archive')->placeholder('Current')->trueLabel(static fn (TrashedFilter $filter): string => $filter->getLabel() . ' and current')
        ->falseLabel('Archived')->modifyFormFieldUsing(static fn (Select $field): Select => $field->native(false));
    $table = Table::make()->query(Project::query())->columns([TextColumn::make('id')])
        ->filters(static fn (Member $user): array => $user->manager ? [$filter] : []);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();

    $page = page($this, '/admin/overview')->assertCountTableRecords($default ? 3 : 2);
    $page->response->assertJsonPath('props.page.schema.0.props.appliedFilters.archive.value', $default ? '1' : '0')
        ->assertJsonPath('props.page.schema.0.props.filterIndicators.0.label', $default ? 'Archive and current' : 'Archived')
        ->assertJsonPath('props.page.schema.0.props.filterForms.archive.0.props.placeholder', 'Current');
    $page->removeTableFilter('archive')->assertCountTableRecords(1)->response->assertJsonMissingPath('result.filterIndicators');

    foreach (['1', ['value' => '2'], ['value' => ['1']], ['value' => '1', 'unknown' => true]] as $invalid) {
        $this->postJson('/admin/overview', [
            'component' => 'table', 'method' => 'getRecords', 'arguments' => ['filters' => ['archive' => $invalid]],
        ])->assertUnprocessable();
    }

    $this->actingAs(new Member(['id' => 2, 'manager' => false]));
    $page->filterTable('archive', ['value' => '1'])->response->assertUnprocessable()->assertJsonValidationErrors('arguments.filters.archive');
    page($this, '/admin/overview')->assertCountTableRecords(1)->response->assertJsonMissingPath('props.page.schema.0.props.filterForms');
})->with([true, false]);

it('keeps tenant, resource, list, tab and model scopes and selected expressions around base filters', function (): void {
    foreach ([14, 15, 16, 17] as $id) {
        DB::table('projects')->insert(['id' => $id, 'organization_id' => 1, 'archived_at' => now()]);
    }
    Project::addGlobalScope('published', static function (Builder $query): void {
        if (in_array(SoftDeletingScope::class, $query->removedScopes(), true)) {
            $query->getModel()->makeHidden('sponsor_id');
        }

        $query->where('id', '!=', 14);
    });
    $projects = new class(Project::class) extends Resource
    {
        protected function getEloquentQuery(): Builder
        {
            return parent::getEloquentQuery()->selectRaw('id + ? as estimate', [10])->where('id', '!=', 15);
        }
    };
    $observed = [];
    $projects->table(Table::make()->columns([TextColumn::make('estimate'), TextColumn::make('sponsor_id')]))
        ->list(RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('id', '!=', 16))->filters([
            TrashedFilter::make(),
            Filter::make('all')->baseQuery(static function (Builder $query) use (&$observed): void {
                $observed[] = (clone $query)->orderBy('id')->pluck('id')->all();
                $query->withoutGlobalScopes()->whereKey(11)->orWhere('id', '>', 11);
            }),
        ]));
    $shared = Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)
        ->table(Table::make()->columns([TextColumn::make('id')])->filters([TrashedFilter::make()]));
    $table = $projects->getTable()->listTabs(['current' => ListTab::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('id', '!=', 17))], 'current');
    Panel::make('app')->tenant(Organization::class)->resources([$projects, $shared])
        ->pages([Page::make('overview')->content([$table, $shared->getTable()])])->register();

    foreach ([1 => '11', 2 => '12'] as $tenant => $key) {
        page($this, "/app/{$tenant}/overview")
            ->table('projects')
            ->filterTable('all')->assertCountTableRecords($tenant === 1 ? 1 : 0)
            ->filterTable('trashed', ['value' => '0'])->assertCountTableRecords(1)
            ->assertTableColumnDoesNotExist('sponsor_id')
            ->assertTableColumnStateSet('estimate', (int) $key + 10, record: $key)
            ->table('catalogue')->filterTable('trashed', ['value' => '1'])->assertCountTableRecords(6);
    }

    expect($observed)->toBe([[13], [11, 13], [], [12]]);
});

it('keeps the soft delete scope in queries run by later global scopes', function (): void {
    Project::addGlobalScope('oldest', static function (Builder $query): void {
        $query->whereKey((clone $query)->withoutGlobalScope('oldest')->min('id'));
    });
    $projects = Resource::make(Project::class);

    expect($projects->paginate()->pluck('key')->all())->toBe([13]);
    $projects->list(RecordList::make()->filters([TrashedFilter::make()]));
    expect($projects->paginate(filters: ['trashed' => ['value' => '1']])->pluck('key')->all())->toBe([11]);
});

it('keeps the original soft delete scope inside joined projections and respects unscoped sources', function (): void {
    $source = Project::query()->join('organizations', 'organizations.id', '=', 'projects.organization_id')
        ->where('projects.id', 11)->orWhere('projects.id', 13)
        ->selectRaw('first_value(projects.sponsor_id) over (partition by projects.organization_id order by projects.id) as first_sponsor');
    Panel::make('admin')->pages([Page::make('overview')->content([
        Table::make()->query($source)->columns([TextColumn::make('first_sponsor')]),
        Table::make()->key('archive')->query((new Project)->newQueryWithoutScopes()->whereNotNull('archived_at'))->columns([TextColumn::make('id')]),
    ])])->register();
    page($this, '/admin/overview')
        ->table('table')->assertCountTableRecords(1)->assertTableColumnStateSet('first_sponsor', 3, record: 13)
        ->table('archive')->assertCountTableRecords(2);
});

it('applies a single set of permitted keys for each `TrashedFilter` selection', function (?string $value, array $expected): void {
    $keys = (static function () {
        yield 11;
        yield 13;
    })();
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->whereKey(iterator_to_array($keys)))
        ->list(RecordList::make()->filters([TrashedFilter::make()]));

    expect($projects->paginate(filters: ['trashed' => ['value' => $value]])->pluck('key')->all())->toBe($expected);
})->with([[null, [13]], ['1', [11, 13]], ['0', [11]]]);

it('uses only a registered `TrashedFilter` on list, API and selection reads', function (): void {
    $projects = Resource::make(Project::class)->attributes([Attribute::make('id')])
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 1))
        ->list(RecordList::make()->filters([TrashedFilter::make()->default()]))
        ->lists(['ordinary' => RecordList::make()->filters([Filter::make('trashed')->baseQuery(static fn (Builder $query) => $query->withoutGlobalScopes())])])
        ->api();
    Panel::make('admin')->resources([$projects])->register();

    $only = ['trashed' => ['value' => '0']];
    expect($projects->paginate()->pluck('key')->all())->toBe([13])
        ->and($projects->find(11))->toBeNull()
        ->and($projects->paginate(list: 'ordinary', filters: ['trashed' => true])->pluck('key')->all())->toBe([13])
        ->and(static fn () => $projects->paginate(list: 'ordinary', filters: $only))->toThrow(InvalidSelection::class)
        ->and($projects->paginate(filters: $only)->pluck('key')->all())->toBe([11])
        ->and(array_keys($projects->selectAllRecords(filters: $only)->targets($projects)))->toBe([11]);
    $this->get('/api/admin/projects?filter[trashed][value]=1')->assertOk()->assertJsonPath('meta.total', 2);
    $this->get('/api/admin/projects?filter[trashed][value]=0')->assertOk()->assertJsonPath('data.0.id', '11');
    $this->get('/api/admin/projects?filter[trashed][value]=bogus')->assertBadRequest();
});
