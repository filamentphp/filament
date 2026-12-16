<?php

namespace App\Models;

use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\AttributeGroup;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use PDO;

class Project extends Model
{
    protected $hidden = ['organization_id'];

    public function getLabelAttribute(): string
    {
        return "{$this->name} ({$this->status})";
    }
}

class ProjectResource extends Resource {}

class ProjectBrief extends Model
{
    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;
}

class ProjectAccess
{
    public function __construct(public int $tenant, public bool $manager = false) {}
}

beforeEach(function (): void {
    $this->cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/reads.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table projects (id integer primary key, organization_id integer, active boolean, name text, status text, budget integer)');
    DB::table('projects')->insert($this->cases['projects']);
});

it('reads projects for each panel and caller without a page', function (): void {
    $panels = [
        'staff' => Panel::make('staff')->pages([])->resources([
            Resource::make(Project::class)
                ->modifyQueryUsing(static fn (Builder $query, ProjectAccess $access) => $query->where('organization_id', $access->tenant))
                ->authorizeRecordUsing(static fn (ProjectAccess $access, Project $record): bool => $access->manager || ($record->status !== 'closed'))
                ->attributes([
                    Attribute::make('name')->sortable(),
                    Attribute::make('status'),
                    AttributeGroup::make('financials')
                        ->readable(static fn (ProjectAccess $access): bool => $access->manager)
                        ->attributes([Attribute::make('budget')->sortable()]),
                ])
                ->list(RecordList::make()->filters([
                    Filter::make('budget'),
                    SelectFilter::make('status')->options(['open' => 'Open', 'closed' => 'Closed']),
                ]))
                ->lists([
                    'active' => RecordList::make()
                        ->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))
                        ->only(['name', 'status'])
                        ->defaultSort('name')
                        ->paginated([2, 5]),
                    'open' => RecordList::make()
                        ->modifyQueryUsing(static fn (Builder $query) => $query->where('status', 'open'))
                        ->filters(static fn (array $filters): array => [...$filters, Filter::make('cost')->attribute('budget')]),
                ]),
        ]),
        'customer' => Panel::make('customer')->pages([])->resources([
            Resource::make(Project::class)
                ->modifyQueryUsing(static fn (Builder $query, ProjectAccess $access) => $query->where('organization_id', $access->tenant)->where('status', 'open'))
                ->attributes([Attribute::make('name')]),
        ]),
    ];

    foreach ($panels as $panel) {
        $panel->register();
    }

    $this->get('/staff/projects')->assertNotFound();

    foreach ($this->cases['records'] as $case) {
        $access = new ProjectAccess($case['tenant'], $case['manager'] ?? false);
        $record = $panels[$case['panel']]->getResource('projects')->find($access, $case['key'], only: $case['only'] ?? null);
        expect($record?->attributes)->toBe($case['attributes'])
            ->and($record?->key)->toBe($case['attributes'] === null ? null : $case['key']);
    }

    $projects = array_column($this->cases['projects'], null, 'id');

    foreach ($this->cases['lists'] as $case) {
        $access = new ProjectAccess($case['tenant'], $case['manager'] ?? false);
        $options = Arr::only($case, ['list', 'filters', 'sort', 'direction', 'page', 'perPage']);
        $page = $panels[$case['panel']]->getResource('projects')->paginate($access, ...$options);
        expect($page->total())->toBe($case['total'])
            ->and(array_column($page->items(), 'key'))->toBe($case['keys']);

        foreach ($page->items() as $record) {
            expect($record->attributes)->toBe(Arr::only($projects[$record->key], $case['attributes']));
        }
    }

    foreach ($this->cases['invalidLists'] as $options) {
        expect(static fn () => $panels['staff']->getResource('projects')->paginate(new ProjectAccess(7), ...$options))
            ->toThrow(InvalidArgumentException::class);
    }
});

it('infers the model and returns just the key until attributes are specified', function (): void {
    $access = new ProjectAccess(7);
    $projects = Panel::make('staff')->resources([ProjectResource::class])->getResource('projects');
    expect($projects->find($access, 3)->attributes)->toBe([])
        ->and($projects->paginate($access)->perPage())->toBe(10);

    $projects->attributes([Attribute::make('label'), Attribute::make('organization_id')]);
    expect($projects->find($access, 3)->attributes)->toBe(['label' => 'Elm (open)']);
});

it('uses the model key for lookup and ordering and checks policy responses independently', function (): void {
    DB::statement('create table project_briefs (code text primary key, published boolean, summary text)');
    DB::statement("insert into project_briefs values ('002', false, 'Draft'), ('001', false, null), ('003', true, 'Done')");
    $access = new ProjectAccess(7);
    $briefs = Resource::make(ProjectBrief::class)
        ->slug('briefs')
        ->attributes([Attribute::make('published'), Attribute::make('summary')])
        ->authorizeRecordUsing(static fn (ProjectBrief $brief): Response => $brief->published ? Response::allow() : Response::deny())
        ->list(RecordList::make()->filters([Filter::make('published')]));

    $resource = Panel::make('staff')->resources([$briefs])->getResource('briefs');
    $page = $resource->paginate($access, filters: ['published' => false]);

    expect($page->pluck('attributes.summary', 'key')->all())->toBe(['001' => null, '002' => 'Draft'])
        ->and($page->getCollection()->only([0])->first()->key)->toBe('001')
        ->and($resource->find($access, '002'))->toBeNull()
        ->and($resource->find($access, '003')->key)->toBe('003');
});

it('injects the current access, model and services and combines query restrictions', function (): void {
    $access = new ProjectAccess(7);
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->whereKey([1, 2, 3]))
        ->modifyQueryUsing(static fn (ProjectAccess $membership, Builder $query) => $query->where('organization_id', $membership->tenant))
        ->authorizeRecordUsing(static fn (): bool => false)
        ->authorizeRecordUsing(static fn (Project $record): bool => $record->active === 1)
        ->attributes(static fn (Panel $panel, ProjectAccess $membership): array => [Attribute::make($membership->manager ? 'budget' : 'name')]);

    app()->instance(Panel::class, Panel::make('staff'));
    expect($projects->find($access, 1)->attributes)->toBe(['name' => 'Oak'])
        ->and($projects->find($access, 2))->toBeNull()
        ->and($projects->find($access, 3))->toBeNull()
        ->and($projects->find($access, 5))->toBeNull()
        ->and($projects->paginate($access)->pluck('key')->all())->toBe([1, 3]);
});

it('distinguishes the caller from a record of the same type', function (): void {
    $caller = Project::findOrFail(1);
    $projects = Resource::make(Project::class)
        ->authorizeRecordUsing(static fn (Project $record, Project $access): bool => $access->is($record));

    expect($projects->find($caller, 1)->key)->toBe(1)
        ->and($projects->find($caller, 2))->toBeNull();

    $projects->authorizeRecordUsing(static fn (Project $actor, Project $record): bool => $actor->is($record));
    expect(static fn () => $projects->find($caller, 2))->toThrow(LogicException::class);
});

it('reads the model columns when a scope joins a table and groups its raw alternatives', function (): void {
    DB::statement('create table organizations (id integer primary key, name text)');
    DB::statement("insert into organizations values (7, 'Staff'), (9, 'Other')");
    $access = new ProjectAccess(7);
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query
            ->join('organizations', 'organizations.id', '=', 'projects.organization_id')
            ->whereRaw('projects.id = ? OR projects.id = ?', [3, 5]))
        ->attributes([Attribute::make('name')])
        ->list(RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true)));

    expect($projects->find($access, 3)->key)->toBe(3)
        ->and($projects->find($access, 3)->attributes)->toBe(['name' => 'Elm'])
        ->and($projects->find($access, 2))->toBeNull()
        ->and($projects->paginate($access)->pluck('attributes.name', 'key')->all())->toBe([5 => 'Oak']);
});

it('counts each distinct project once when two memberships grant access', function (): void {
    DB::statement('create table memberships (project_id integer, organization_id integer)');
    DB::statement('insert into memberships values (3, 7), (3, 7), (5, 9)');
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query, ProjectAccess $access) => $query
            ->join('memberships', 'memberships.project_id', '=', 'projects.id')
            ->where('memberships.organization_id', $access->tenant)
            ->distinct())
        ->list(RecordList::make()->paginated([1]));

    $page = $projects->paginate(new ProjectAccess(7));

    expect($page->total())->toBe(1)
        ->and($page->lastPage())->toBe(1)
        ->and($page->pluck('key')->all())->toBe([3]);
});

it('keeps alternatives in the resource scope grouped beneath keys and list constraints', function (): void {
    $access = new ProjectAccess(7);
    $calls = 0;
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static function (Builder $query) use (&$calls): void {
            $calls++;
            $query->where('id', 1)->orWhere('id', 3)->orWhere('id', 5)->reorder('id', 'desc');
        })
        ->list(RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))->paginated([1]));

    expect($projects->find($access, 2))->toBeNull();
    $page = $projects->paginate($access);

    expect($page->total())->toBe(2)
        ->and(array_column($page->items(), 'key'))->toBe([1])
        ->and($calls)->toBe(2);
});

it('rejects a resource limit that lookup or pagination would replace', function (): void {
    $projects = Resource::make(Project::class)->modifyQueryUsing(static fn (Builder $query) => $query->limit(0));
    $access = new ProjectAccess(7);

    expect(static fn () => $projects->find($access, 1))->toThrow(LogicException::class)
        ->and(static fn () => $projects->paginate($access))->toThrow(LogicException::class);
});

it('keeps named lists independent of default list availability and panel registration', function (): void {
    $access = new ProjectAccess(7);
    $projects = Resource::make(Project::class)
        ->attributes([Attribute::make('name')])
        ->list(null)
        ->lists(['summary' => RecordList::make()->only(['name', 'budget'])]);
    $panel = Panel::make('staff')->resources([$projects])->resources([Resource::make(ProjectBrief::class)]);

    expect($panel->getResource('projects')->paginate($access, list: 'summary')->first()->attributes)->toBe(['name' => 'Oak'])
        ->and($projects->find($access, 1, only: [])->attributes)->toBe([])
        ->and(static fn () => $projects->paginate($access))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => $projects->lists(['' => RecordList::make()]))->toThrow(LogicException::class)
        ->and(static fn () => $panel->resources([$projects]))->toThrow(LogicException::class);
});

it('compares numeric status codes as text for either representation of a select option', function (): void {
    DB::table('projects')->where('id', 1)->update(['status' => '10']);
    DB::table('projects')->where('id', 2)->update(['status' => '010']);
    $projects = Resource::make(Project::class)
        ->attributes([Attribute::make('status')])
        ->list(RecordList::make()->filters([SelectFilter::make('status')->options(['10' => 'Open'])]));

    foreach ([10, '10'] as $code) {
        $page = $projects->paginate(new ProjectAccess(7), filters: ['status' => $code]);

        expect($page->total())->toBe(1)
            ->and($page->pluck('key')->all())->toBe([1]);
    }
});

it('restricts selection before querying and replaces earlier list settings', function (): void {
    $access = new ProjectAccess(7);
    $list = RecordList::make()
        ->filters([Filter::make('budget')])
        ->sorts(['budget', 'name'])
        ->paginated([2, 10])
        ->defaultSort('name', 'desc')
        ->only(['name']);
    $projects = Resource::make(Project::class)
        ->attributes([Attribute::make('name')->sortable(), Attribute::make('budget')->sortable()])
        ->list($list);

    DB::enableQueryLog();
    expect(static fn () => $projects->paginate($access, sort: 'budget'))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => $projects->paginate($access, filters: ['budget' => 0]))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => $projects->paginate($access, page: 0))->toThrow(InvalidArgumentException::class)
        ->and(DB::getQueryLog())->toBeEmpty();

    expect($projects->paginate($access)->perPage())->toBe(10)
        ->and($projects->paginate($access, perPage: 2)->pluck('key')->all())->toBe([8, 5]);

    $list->only(null)->defaultSort(null)->sorts([]);
    expect($projects->paginate($access, filters: ['budget' => 0])->first()->attributes)->toBe(['name' => 'Ash', 'budget' => 0])
        ->and($projects->paginate($access, perPage: 2)->pluck('key')->all())->toBe([1, 2])
        ->and(static fn () => $projects->paginate($access, sort: 'name'))->toThrow(InvalidArgumentException::class);
});

it('applies the same global scope to totals and records before adding a key or list conditions', function (): void {
    $calls = 0;
    Project::addGlobalScope('visible', static function (Builder $query) use (&$calls): void {
        $calls++;
        $query->whereRaw('id = ? OR id = ?', [1, 2]);
    });

    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->withGlobalScope('tenant', static fn (Builder $query) => $query->where('organization_id', 7)));
    $access = new ProjectAccess(7);
    $page = $projects->paginate($access);

    expect($calls)->toBe(1)
        ->and($page->total())->toBe(1)
        ->and($page->pluck('key')->all())->toBe([1])
        ->and($projects->find($access, 2))->toBeNull()
        ->and($projects->find($access, 3))->toBeNull();
});

it('keeps lookups, counts and pages on the writer when the resource requests it', function (): void {
    $replica = new PDO('sqlite::memory:');
    $replica->exec('create table projects (id integer primary key)');
    DB::connection()->setReadPdo($replica);

    $access = new ProjectAccess(7);
    $projects = Resource::make(Project::class);
    expect($projects->find($access, 3))->toBeNull();

    $projects->modifyQueryUsing(static fn (Builder $query) => $query->useWritePdo()->whereKey(3));
    $page = $projects->paginate($access);

    expect($projects->find($access, 3)->key)->toBe(3)
        ->and($page->total())->toBe(1)
        ->and($page->pluck('key')->all())->toBe([3]);
});

it('keeps deferred conditions and restricted query sources for lookups and lists', function (): void {
    $access = new ProjectAccess(7);
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->fromSub(DB::table('projects')->whereIn('id', [1, 2]), 'projects'))
        ->modifyQueryUsing(static fn (Builder $query) => $query->beforeQuery(static fn ($query) => $query->where('organization_id', 7)));

    expect($projects->find($access, 1)->key)->toBe(1)
        ->and($projects->find($access, 2))->toBeNull()
        ->and($projects->find($access, 3))->toBeNull()
        ->and($projects->paginate($access)->pluck('key')->all())->toBe([1]);
});

it('paginates distinct model keys when a global scope joins multiple memberships', function (): void {
    DB::statement('create table memberships (project_id integer)');
    DB::statement('insert into memberships values (1), (1), (3)');
    Project::addGlobalScope('member', static fn (Builder $query) => $query->join('memberships', 'memberships.project_id', '=', 'projects.id'));
    $projects = Resource::make(Project::class)->list(RecordList::make()->paginated([1]));
    $page = $projects->paginate(new ProjectAccess(7), page: 2);

    expect($page->total())->toBe(2)
        ->and($page->pluck('key')->all())->toBe([3]);
});

it('inherits the effective settings of a custom default list', function (): void {
    $projects = Resource::make(Project::class)
        ->attributes([Attribute::make('name'), Attribute::make('status')])
        ->list(new class extends RecordList
        {
            public function getOnly(): array
            {
                return ['name'];
            }

            public function getQueryModifiers(): array
            {
                return [static fn (Builder $query) => $query->whereKey(3)];
            }

            public function getFilters(object $access): array
            {
                return [Filter::make('name')];
            }
        })
        ->lists(['featured' => new class extends RecordList
        {
            protected function getQueryModifiers(): array
            {
                return [static fn (Builder $query) => $query->whereKey([1, 3])];
            }
        }]);

    $access = new ProjectAccess(7);
    expect($projects->paginate($access, list: 'featured')->pluck('attributes', 'key')->all())->toBe([3 => ['name' => 'Elm']])
        ->and($projects->paginate($access, list: 'featured', filters: ['name' => 'Oak'])->total())->toBe(0);
});

it('inherits a list without sharing changed filters or resetting restrictions', function (): void {
    $access = new ProjectAccess(7);
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('organization_id', 7))
        ->attributes([
            Attribute::make('name')->sortable(),
            Attribute::make('status'),
            Attribute::make('budget')->readable(false),
        ])
        ->lists([
            'featured' => RecordList::make()
                ->modifyQueryUsing(static fn (Builder $query) => $query->whereKey([3, 4])->orWhere('name', 'Ash'))
                ->filters(static fn (array $filters): array => [$filters[0]->attribute('name')]),
            'plain' => RecordList::make()->defaultSort(null)->filters([])->sorts([]),
            'recent' => RecordList::make()
                ->defaultSort(null, 'desc')
                ->filters(static fn (array $filters): array => array_filter($filters, static fn (Filter $filter): bool => $filter->getName() === 'name')),
            'invalid' => RecordList::make()->modifyQueryUsing(static fn () => Project::query()),
        ])
        ->list(RecordList::make()
            ->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))
            ->filters([Filter::make('match')->attribute('status'), Filter::make('name')])
            ->defaultSort('name')
            ->paginated([2]));

    $page = $projects->paginate($access, list: 'featured');
    expect($page->pluck('key')->all())->toBe([6, 4])
        ->and($page->total())->toBe(2)
        ->and($page->perPage())->toBe(2)
        ->and($projects->paginate($access, list: 'featured', filters: ['match' => 'Ash'])->pluck('key')->all())->toBe([6])
        ->and($projects->paginate($access, filters: ['match' => 'closed'])->pluck('key')->all())->toBe([4])
        ->and($projects->paginate($access, list: 'plain')->pluck('key')->all())->toBe([1, 4])
        ->and($projects->paginate($access, list: 'recent', filters: ['name' => 'Oak'])->pluck('key')->all())->toBe([8, 5])
        ->and(static fn () => $projects->paginate($access, list: 'recent', filters: ['match' => 'open']))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => $projects->paginate($access, list: 'plain', filters: ['match' => 'open']))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => $projects->paginate($access, list: 'plain', sort: 'name'))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => $projects->paginate($access, list: 'invalid'))->toThrow(LogicException::class);
});

it('checks both the group and attribute and rejects duplicate declarations', function (): void {
    $access = new ProjectAccess(7, true);
    $group = AttributeGroup::make('details')->attributes([
        Attribute::make('name')->sortable(static fn (ProjectAccess $access): bool => $access->manager),
        Attribute::make('budget')->readable(false),
    ]);
    $projects = Resource::make(Project::class)->attributes([$group]);
    expect($projects->paginate($access, sort: 'name')->first()->attributes)->toBe(['name' => 'Ash'])
        ->and(static fn () => $projects->paginate(new ProjectAccess(7), sort: 'name'))->toThrow(InvalidArgumentException::class);

    $projects->attributes([$group->readable(false), Attribute::make('budget')]);
    expect(static fn () => $projects->find($access, 1))->toThrow(LogicException::class);
});

it('counts matching rows and loads only the requested page', function (): void {
    DB::table('projects')->delete();
    DB::statement("with recursive numbers(n) as (values(1) union all select n + 1 from numbers where n < 10000)
        insert into projects select n, n % 2, n % 3 != 0, 'Same', 'open', 123 from numbers");
    $loaded = 0;
    Project::retrieved(static function () use (&$loaded): void {
        $loaded++;
    });
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query, ProjectAccess $access) => $query->where('organization_id', $access->tenant))
        ->attributes([Attribute::make('name')->sortable(), Attribute::make('status')])
        ->list(RecordList::make()->filters([Filter::make('status')]))
        ->lists(['active' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))]);

    DB::enableQueryLog();
    $page = $projects->paginate(new ProjectAccess(1), list: 'active', filters: ['status' => 'open'], sort: 'name', direction: 'desc', page: 40, perPage: 25);

    expect(DB::getQueryLog())->toHaveCount(2)
        ->and($loaded)->toBe(25)
        ->and($page->total())->toBe(3333)
        ->and($page->items()[0]->key)->toBe(7073);
});
