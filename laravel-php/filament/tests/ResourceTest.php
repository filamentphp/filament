<?php

namespace App\Models;

use Filament\Panel;
use Filament\Resources\ListRead;
use Filament\Resources\RecordRead;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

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
                ->attributes(static fn (ProjectAccess $access): array => $access->manager ? ['name', 'status', 'budget'] : ['name', 'status'])
                ->reads([
                    RecordRead::make(),
                    RecordRead::make('summary')->only(['name']),
                    ListRead::make()->filters(['budget'])->sorts(['budget']),
                    ListRead::make('active')
                        ->where('active', true)
                        ->only(['name', 'status'])
                        ->filters(['status'])
                        ->sorts(['name'])
                        ->defaultSort('name')
                        ->paginated([2, 5]),
                ]),
        ]),
        'customer' => Panel::make('customer')->pages([])->resources([
            Resource::make(Project::class)
                ->modifyQueryUsing(static fn (Builder $query, ProjectAccess $access) => $query->where('organization_id', $access->tenant)->where('status', 'open'))
                ->attributes(['name']),
        ]),
    ];

    foreach ($panels as $panel) {
        $panel->register();
    }

    $this->get('/staff/projects')->assertNotFound();

    foreach ($this->cases['records'] as $case) {
        $access = new ProjectAccess($case['tenant'], $case['manager'] ?? false);
        $record = $panels[$case['panel']]->getResource('projects')->find($access, $case['key'], $case['read'] ?? null);
        expect($record?->attributes)->toBe($case['attributes'])
            ->and($record?->key)->toBe($case['attributes'] === null ? null : $case['key']);
    }

    $projects = array_column($this->cases['projects'], null, 'id');

    foreach ($this->cases['lists'] as $case) {
        $access = new ProjectAccess($case['tenant'], $case['manager'] ?? false);
        $options = Arr::only($case, ['read', 'filters', 'sort', 'direction', 'page', 'perPage']);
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

    $projects->attributes(['label', 'organization_id']);
    expect($projects->find($access, 3)->attributes)->toBe(['label' => 'Elm (open)']);
});

it('uses the model key for lookup and ordering and checks policy responses independently', function (): void {
    DB::statement('create table project_briefs (code text primary key, published boolean, summary text)');
    DB::statement("insert into project_briefs values ('002', false, 'Draft'), ('001', false, null), ('003', true, 'Done')");
    $access = new ProjectAccess(7);
    $briefs = Resource::make(ProjectBrief::class)
        ->slug('briefs')
        ->attributes(['published', 'summary'])
        ->authorizeRecordUsing(static fn (ProjectBrief $brief): Response => $brief->published ? Response::allow() : Response::deny())
        ->reads([RecordRead::make(), ListRead::make()->filters(['published'])]);

    $resource = Panel::make('staff')->resources([$briefs])->getResource('briefs');
    $page = $resource->paginate($access, filters: ['published' => false]);

    expect($page->pluck('attributes.summary', 'key')->all())->toBe(['001' => null, '002' => 'Draft'])
        ->and($page->getCollection()->only([0])->first()->key)->toBe('001')
        ->and($resource->find($access, '002'))->toBeNull()
        ->and($resource->find($access, '003')->key)->toBe('003');
});

it('injects the current access, model and services into replacement callbacks', function (): void {
    $access = new ProjectAccess(7);
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->whereKey(2))
        ->modifyQueryUsing(static fn (ProjectAccess $membership, Builder $query) => $query->where('organization_id', $membership->tenant))
        ->authorizeRecordUsing(static fn (): bool => false)
        ->authorizeRecordUsing(static fn (Project $record): bool => $record->active === 1)
        ->attributes(static fn (Panel $panel, ProjectAccess $membership): array => $membership->manager ? ['budget'] : ['name']);

    app()->instance(Panel::class, Panel::make('staff'));
    expect($projects->find($access, 1)->attributes)->toBe(['name' => 'Oak'])
        ->and($projects->find($access, 2))->toBeNull()
        ->and($projects->find($access, 3))->toBeNull();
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
        ->attributes(['name'])
        ->reads([RecordRead::make(), ListRead::make()->where('active', true)]);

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
        ->reads([ListRead::make()->paginated([1])]);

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
        ->reads([RecordRead::make(), ListRead::make()->where('active', true)->paginated([1])]);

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

it('cannot extend attribute access with `only()` or fall back to a missing read', function (): void {
    $access = new ProjectAccess(7);
    $projects = Resource::make(Project::class)
        ->attributes(['name'])
        ->reads([RecordRead::make('summary')->only(['name', 'budget'])]);

    expect($projects->find($access, 1, 'summary')->attributes)->toBe(['name' => 'Oak'])
        ->and(static fn () => $projects->find($access, 1))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => $projects->paginate($access))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => $projects->reads([ListRead::make(), ListRead::make()]))->toThrow(LogicException::class)
        ->and(static fn () => Panel::make('staff')->resources([$projects, $projects]))->toThrow(LogicException::class);
});

it('restricts selection before querying and replaces earlier list settings', function (): void {
    $access = new ProjectAccess(7);
    $list = ListRead::make()
        ->filters(['budget'])
        ->sorts(['budget', 'name'])
        ->paginated([2, 10])
        ->defaultSort('name', 'desc')
        ->only(['name']);
    $projects = Resource::make(Project::class)
        ->attributes(['name', 'budget'])
        ->reads([$list]);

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
        ->attributes(['name', 'status'])
        ->reads([ListRead::make('active')->where('active', true)->filters(['status'])->sorts(['name'])]);

    DB::enableQueryLog();
    $page = $projects->paginate(new ProjectAccess(1), read: 'active', filters: ['status' => 'open'], sort: 'name', direction: 'desc', page: 40, perPage: 25);

    expect(DB::getQueryLog())->toHaveCount(2)
        ->and($loaded)->toBe(25)
        ->and($page->total())->toBe(3333)
        ->and($page->items()[0]->key)->toBe(7073);
});
