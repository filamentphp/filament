<?php

namespace App\Models;

use Filament\Page;
use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\AttributeGroup;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Text;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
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

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function getOrganizationNameAttribute(): string
    {
        return $this->organization->name;
    }
}

class Organization extends Model {}

class ProjectResource extends Resource {}

class ActiveProjectResource extends Resource
{
    protected ?string $model = Project::class;

    public function getAttributes(): array
    {
        return [Attribute::make('name')];
    }

    protected function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('active', true);
    }

    public function getViewAuthorizationResponse(Model $record): Response
    {
        return $record->status === 'open' ? parent::getViewAuthorizationResponse($record) : Response::deny();
    }

    public function getList(): RecordList
    {
        return RecordList::make()->filters([Filter::make('name')]);
    }

    public function getLists(): array
    {
        return [
            'closed' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('status', 'closed')),
        ];
    }
}

class ProjectBrief extends Model
{
    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;
}

class ProjectMember extends User
{
    protected $table = 'projects';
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
                ->modifyQueryUsing(static fn (Builder $query, GenericUser $user) => $query->where('organization_id', $user->tenant))
                ->authorizeRecordUsing(static fn (GenericUser $user, Project $record): bool => $user->manager || ($record->status !== 'closed'))
                ->attributes([
                    Attribute::make('name')->sortable(),
                    Attribute::make('status'),
                    AttributeGroup::make('financials')
                        ->readable(static fn (GenericUser $user): bool => $user->manager)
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
                ->modifyQueryUsing(static fn (Builder $query, GenericUser $user) => $query->where('organization_id', $user->tenant)->where('status', 'open'))
                ->attributes([Attribute::make('name')]),
        ]),
    ];

    foreach ($panels as $panel) {
        $panel->register();
    }

    $this->get('/staff/projects')->assertNotFound();

    foreach ($this->cases['records'] as $case) {
        $this->actingAs(new GenericUser(['id' => 1, 'tenant' => $case['tenant'], 'manager' => $case['manager'] ?? false]));
        $record = $panels[$case['panel']]->getResource('projects')->find($case['key'], only: $case['only'] ?? null);
        expect($record?->attributes)->toBe($case['attributes'])
            ->and($record?->key)->toBe($case['attributes'] === null ? null : $case['key']);
    }

    $projects = array_column($this->cases['projects'], null, 'id');

    foreach ($this->cases['lists'] as $case) {
        $this->actingAs(new GenericUser(['id' => 1, 'tenant' => $case['tenant'], 'manager' => $case['manager'] ?? false]));
        $options = Arr::only($case, ['list', 'filters', 'sort', 'direction', 'page', 'perPage']);
        $page = $panels[$case['panel']]->getResource('projects')->paginate(...$options);
        expect($page->total())->toBe($case['total'])
            ->and(array_column($page->items(), 'key'))->toBe($case['keys']);

        foreach ($page->items() as $record) {
            expect($record->attributes)->toBe(Arr::only($projects[$record->key], $case['attributes']));
        }
    }

    $this->actingAs(new GenericUser(['id' => 1, 'tenant' => 7, 'manager' => false]));

    foreach ($this->cases['invalidLists'] as $options) {
        expect(static fn () => $panels['staff']->getResource('projects')->paginate(...$options))
            ->toThrow(InvalidArgumentException::class);
    }
});

it('infers the model and returns just the key until attributes are specified', function (): void {
    $projects = Panel::make('staff')->resources([ProjectResource::class])->getResource('projects');
    expect($projects->find(3)->attributes)->toBe([])
        ->and($projects->paginate()->perPage())->toBe(10);

    $projects->attributes([Attribute::make('label'), Attribute::make('organization_id')]);
    expect($projects->find(3)->attributes)->toBe(['label' => 'Elm (open)']);
});

it('keeps the model, attributes and query declared on a resource class', function (): void {
    app()->instance(ActiveProjectResource::class, ActiveProjectResource::make()->slug('work')->slug(null));
    $projects = Panel::make('staff')->resources([ActiveProjectResource::class])->getResource('projects');
    expect(ActiveProjectResource::make())->toBe($projects)
        ->and($projects->find(1)->attributes)->toBe(['name' => 'Oak'])
        ->and($projects->find(3))->toBeNull()
        ->and($projects->find(4))->toBeNull()
        ->and($projects->paginate()->pluck('key')->all())->toBe([1, 2, 4, 5, 6, 8])
        ->and($projects->paginate(list: 'closed', filters: ['name' => 'Fir'])->pluck('key')->all())->toBe([4])
        ->and($projects->paginate(list: 'closed', filters: ['name' => 'Ash'])->total())->toBe(0)
        ->and(ActiveProjectResource::make(ProjectBrief::class)->getModel())->toBe(ProjectBrief::class);
});

it('preserves the current user’s `view` policy response and only narrows access with a callback', function (): void {
    $policy = new class
    {
        public function view(GenericUser $user, Project $project): Response
        {
            return $user->manager || ($project->status === 'open')
                ? Response::allow()
                : Response::denyAsNotFound('Project unavailable.', 'closed');
        }
    };
    Gate::policy(Project::class, $policy::class);
    $this->actingAs(new GenericUser(['id' => 1, 'manager' => false]));
    $projects = ProjectResource::make();
    $closed = Project::findOrFail(4);

    expect($projects->find(4))->toBeNull()
        ->and($projects->find(1)->key)->toBe(1)
        ->and($projects->canView($closed))->toBeFalse()
        ->and($projects->getViewAuthorizationResponse($closed)->code())->toBe('closed')
        ->and(static fn () => $projects->authorizeView($closed))->toThrow(function (AuthorizationException $exception): void {
            expect($exception->status())->toBe(404)
                ->and($exception->getMessage())->toBe('Project unavailable.');
        });

    $projects->authorizeRecordUsing(static fn (): bool => true);
    expect($projects->find(4))->toBeNull();

    $this->actingAs(new GenericUser(['id' => 2, 'manager' => true]));
    expect($projects->find(4)->key)->toBe(4);

    $denial = Response::deny('Staff only.');
    $projects->authorizeRecordUsing(static fn (): Response => $denial);
    expect($projects->getViewAuthorizationResponse($closed))->toBe($denial)
        ->and($projects->find(4))->toBeNull();
});

it('honors `Gate::before()` without a `view` method and leaves other gate checks alone', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    Gate::policy(Project::class, (new class {})::class);
    Gate::before(static fn (GenericUser $user, string $ability, array $arguments): ?Response => ($ability === 'view' && $arguments[0]->status === 'closed') ? Response::denyAsNotFound() : null);
    $evaluations = 0;
    Gate::after(static function () use (&$evaluations): void {
        $evaluations++;
    });

    $projects = ProjectResource::make();
    expect($projects->find(1)->key)->toBe(1)
        ->and($projects->find(4))->toBeNull()
        ->and($projects->getViewAuthorizationResponse(Project::findOrFail(4))->status())->toBe(404)
        ->and($evaluations)->toBe(0)
        ->and(Gate::allows('view', Project::findOrFail(1)))->toBeFalse()
        ->and($evaluations)->toBe(1);
});

it('uses the model key for lookup and ordering and checks policy responses independently', function (): void {
    DB::statement('create table project_briefs (code text primary key, published boolean, summary text)');
    DB::statement("insert into project_briefs values ('002', false, 'Draft'), ('001', false, null), ('003', true, 'Done')");
    $briefs = Resource::make(ProjectBrief::class)
        ->slug('briefs')
        ->attributes([Attribute::make('published'), Attribute::make('summary')])
        ->authorizeRecordUsing(static fn (ProjectBrief $brief): Response => $brief->published ? Response::allow() : Response::deny())
        ->list(RecordList::make()->filters([Filter::make('published')]));

    $resource = Panel::make('staff')->resources([$briefs])->getResource('briefs');
    $page = $resource->paginate(filters: ['published' => false]);

    expect($page->pluck('attributes.summary', 'key')->all())->toBe(['001' => null, '002' => 'Draft'])
        ->and($page->getCollection()->only([0])->first()->key)->toBe('001')
        ->and($resource->find('002'))->toBeNull()
        ->and($resource->find('003')->key)->toBe('003');
});

it('checks the current user and the verified organization on every read', function (): void {
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->whereKey([1, 2, 3]))
        ->modifyQueryUsing(static fn (GenericUser $user, Builder $query) => $query->where('organization_id', request()->attributes->get('organization')))
        ->authorizeRecordUsing(static fn (): bool => false)
        ->authorizeRecordUsing(static fn (Project $record): bool => $record->active === 1)
        ->attributes(static fn (Panel $panel, #[CurrentUser] GenericUser $viewer): array => [Attribute::make($viewer->manager ? 'budget' : 'name')]);

    app()->instance(Panel::class, Panel::make('staff'));
    expect(static fn () => $projects->paginate())->toThrow(AuthenticationException::class);

    $this->actingAs(new GenericUser(['id' => 1, 'manager' => false]));
    request()->attributes->set('organization', 7);
    expect($projects->find(1)->attributes)->toBe(['name' => 'Oak'])
        ->and($projects->find(2))->toBeNull()
        ->and($projects->find(3))->toBeNull()
        ->and($projects->find(5))->toBeNull()
        ->and($projects->paginate()->pluck('key')->all())->toBe([1, 3]);

    $this->actingAs(new GenericUser(['id' => 2, 'manager' => true]));
    request()->attributes->set('organization', 9);
    expect($projects->find(1))->toBeNull()
        ->and($projects->paginate()->pluck('key')->all())->toBe([2])
        ->and($projects->paginate()->first()->attributes)->toHaveKey('budget');
});

it('resolves the same Laravel user for page and resource callbacks, including guests', function (): void {
    $projects = ProjectResource::make()
        ->attributes([Attribute::make('budget')->readable(static fn (?GenericUser $user): bool => $user?->manager ?? false)]);
    Panel::make('staff')
        ->resources([$projects])
        ->pages([Page::make('summary')->content([
            Text::make(static fn (#[CurrentUser] ?GenericUser $user): string => ($user?->name ?? 'Guest') . ': ' . ($projects->find(1)->attributes['budget'] ?? 'hidden')),
        ])])
        ->register();

    $this->get('/staff/summary', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.content', 'Guest: hidden');

    Auth::resolveUsersUsing(static fn (?string $guard): ?GenericUser => $guard === null ? new GenericUser(['name' => 'Ana', 'manager' => true]) : null);
    $this->get('/staff/summary', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.content', 'Ana: 60');
});

it('distinguishes the caller from a record of the same type', function (): void {
    $this->actingAs(ProjectMember::findOrFail(1));
    $members = Resource::make(ProjectMember::class)
        ->authorizeRecordUsing(static fn (ProjectMember $record, ProjectMember $user): bool => $user->is($record));

    expect($members->find(1)->key)->toBe(1)
        ->and($members->find(2))->toBeNull();

    $members->authorizeRecordUsing(static fn (ProjectMember $actor, ProjectMember $record): bool => $actor->is($record));
    expect(static fn () => $members->find(2))->toThrow(LogicException::class);

    $this->actingAs(new GenericUser(['id' => 2]));
    $members->authorizeRecordUsing(static fn (GenericUser $admin, ProjectMember $member): bool => $admin->id === $member->getKey());
    expect($members->find(1))->toBeNull()
        ->and($members->find(2)->key)->toBe(2);
});

it('reads the model columns when a scope joins a table and groups its raw alternatives', function (): void {
    DB::statement('create table organizations (id integer primary key, name text)');
    DB::statement("insert into organizations values (7, 'Staff'), (9, 'Other')");
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query
            ->join('organizations', 'organizations.id', '=', 'projects.organization_id')
            ->whereRaw('projects.id = ? OR projects.id = ?', [3, 5]))
        ->attributes([Attribute::make('name')])
        ->list(RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true)));

    expect($projects->find(3)->key)->toBe(3)
        ->and($projects->find(3)->attributes)->toBe(['name' => 'Elm'])
        ->and($projects->find(2))->toBeNull()
        ->and($projects->paginate()->pluck('attributes.name', 'key')->all())->toBe([5 => 'Oak']);
});

it('counts each distinct project once when two memberships grant access', function (): void {
    $this->actingAs(new GenericUser(['id' => 1, 'tenant' => 7]));
    DB::statement('create table memberships (project_id integer, organization_id integer)');
    DB::statement('insert into memberships values (3, 7), (3, 7), (5, 9)');
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query, GenericUser $user) => $query
            ->join('memberships', 'memberships.project_id', '=', 'projects.id')
            ->where('memberships.organization_id', $user->tenant)
            ->distinct())
        ->list(RecordList::make()->paginated([1]));

    $page = $projects->paginate();

    expect($page->total())->toBe(1)
        ->and($page->lastPage())->toBe(1)
        ->and($page->pluck('key')->all())->toBe([3]);
});

it('keeps alternatives in the resource scope grouped beneath keys and list constraints', function (): void {
    $calls = 0;
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static function (Builder $query) use (&$calls): void {
            $calls++;
            $query->where('id', 1)->orWhere('id', 3)->orWhere('id', 5)->reorder('id', 'desc');
        })
        ->list(RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))->paginated([1]));

    expect($projects->find(2))->toBeNull();
    $page = $projects->paginate();

    expect($page->total())->toBe(2)
        ->and(array_column($page->items(), 'key'))->toBe([1])
        ->and($calls)->toBe(2);
});

it('rejects a resource limit that lookup or pagination would replace', function (): void {
    $projects = Resource::make(Project::class)->modifyQueryUsing(static fn (Builder $query) => $query->limit(0));

    expect(static fn () => $projects->find(1))->toThrow(LogicException::class)
        ->and(static fn () => $projects->paginate())->toThrow(LogicException::class);
});

it('keeps named lists independent of default list availability and panel registration', function (): void {
    $projects = Resource::make(Project::class)
        ->attributes([Attribute::make('name')])
        ->list(null)
        ->lists(['summary' => RecordList::make()->only(['name', 'budget'])]);
    $panel = Panel::make('staff')->resources([$projects])->resources([Resource::make(ProjectBrief::class)]);

    expect($panel->getResource('projects')->paginate(list: 'summary')->first()->attributes)->toBe(['name' => 'Oak'])
        ->and($projects->find(1, only: [])->attributes)->toBe([])
        ->and(static fn () => $projects->paginate())->toThrow(InvalidArgumentException::class)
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
        $page = $projects->paginate(filters: ['status' => $code]);

        expect($page->total())->toBe(1)
            ->and($page->pluck('key')->all())->toBe([1]);
    }
});

it('requires positive integer page sizes and uses the first available size when 10 is missing', function (): void {
    $list = RecordList::make()->paginated([1 => 25, 2 => 50]);
    expect(Resource::make(Project::class)->list($list)->paginate()->perPage())->toBe(25)
        ->and(static fn () => $list->paginated(['all']))->toThrow(LogicException::class)
        ->and(static fn () => $list->paginated([0]))->toThrow(LogicException::class);
});

it('restricts selection before querying and replaces earlier list settings', function (): void {
    $list = RecordList::make()
        ->filters([Filter::make('budget')])
        ->sorts(['budget', 'name'])
        ->paginated([2, 10])
        ->defaultSort('name', 'desc')
        ->only(['name']);
    $projects = Resource::make(Project::class)
        ->attributes([Attribute::make('name')->sortable(static fn () => throw new LogicException('Excluded sort evaluated.')), Attribute::make('budget')->sortable()])
        ->list($list);

    DB::enableQueryLog();
    expect(static fn () => $projects->paginate(sort: 'budget'))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => $projects->paginate(filters: ['budget' => 0]))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => $projects->paginate(page: 0))->toThrow(InvalidArgumentException::class)
        ->and(DB::getQueryLog())->toBeEmpty();

    expect($projects->paginate()->perPage())->toBe(10)
        ->and($projects->paginate(perPage: 2)->pluck('key')->all())->toBe([8, 5]);

    $list->only(null)->defaultSort(null)->sorts([]);
    expect($projects->paginate(filters: ['budget' => 0])->first()->attributes)->toBe(['name' => 'Ash', 'budget' => 0])
        ->and($projects->paginate(perPage: 2)->pluck('key')->all())->toBe([1, 2])
        ->and(static fn () => $projects->paginate(sort: 'name'))->toThrow(InvalidArgumentException::class);
});

it('keeps eager loads from `getEloquentQuery()` for policies and accessors', function (): void {
    DB::statement('create table organizations (id integer primary key, name text)');
    DB::statement("insert into organizations values (7, 'North'), (9, 'South')");
    $projects = new class extends ProjectResource
    {
        protected ?string $model = Project::class;

        protected function getEloquentQuery(): Builder
        {
            return parent::getEloquentQuery()->with('organization');
        }
    };
    $projects->attributes([Attribute::make('organization_name')])
        ->authorizeRecordUsing(static fn (Project $project): bool => $project->relationLoaded('organization'));

    expect($projects->find(2)?->attributes)->toBe(['organization_name' => 'South']);

    DB::enableQueryLog();
    $page = $projects->paginate(perPage: 5);
    expect($page->pluck('attributes.organization_name')->all())->toBe(['North', 'South', 'North', 'North', 'North'])
        ->and(DB::getQueryLog())->toHaveCount(3);
});

it('applies the same global scope to totals and records before adding a key or list conditions', function (): void {
    $calls = 0;
    Project::addGlobalScope('visible', static function (Builder $query) use (&$calls): void {
        $calls++;
        $query->whereRaw('id = ? OR id = ?', [1, 2]);
    });

    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->withGlobalScope('tenant', static fn (Builder $query) => $query->where('organization_id', 7)));
    $page = $projects->paginate();

    expect($calls)->toBe(1)
        ->and($page->total())->toBe(1)
        ->and($page->pluck('key')->all())->toBe([1])
        ->and($projects->find(2))->toBeNull()
        ->and($projects->find(3))->toBeNull();
});

it('keeps lookups, counts and pages on the writer when the resource requests it', function (): void {
    $replica = new PDO('sqlite::memory:');
    $replica->exec('create table projects (id integer primary key)');
    DB::connection()->setReadPdo($replica);

    $projects = Resource::make(Project::class);
    expect($projects->find(3))->toBeNull();

    $projects->modifyQueryUsing(static fn (Builder $query) => $query->useWritePdo()->whereKey(3));
    $page = $projects->paginate();

    expect($projects->find(3)->key)->toBe(3)
        ->and($page->total())->toBe(1)
        ->and($page->pluck('key')->all())->toBe([3]);
});

it('keeps deferred conditions and restricted query sources for lookups and lists', function (): void {
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->fromSub(DB::table('projects')->whereIn('id', [1, 2]), 'selected_projects'))
        ->modifyQueryUsing(static fn (Builder $query) => $query->beforeQuery(static fn ($query) => $query->where('organization_id', 7)));

    expect($projects->find(1)->key)->toBe(1)
        ->and($projects->find(2))->toBeNull()
        ->and($projects->find(3))->toBeNull()
        ->and($projects->paginate()->pluck('key')->all())->toBe([1]);
});

it('paginates distinct model keys when a global scope joins multiple memberships', function (): void {
    DB::statement('create table memberships (project_id integer)');
    DB::statement('insert into memberships values (1), (1), (3)');
    Project::addGlobalScope('member', static fn (Builder $query) => $query->join('memberships', 'memberships.project_id', '=', 'projects.id'));
    $projects = Resource::make(Project::class)->list(RecordList::make()->paginated([1]));
    $page = $projects->paginate(page: 2);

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

            public function getFilters(): array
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

    expect($projects->paginate(list: 'featured')->pluck('attributes', 'key')->all())->toBe([3 => ['name' => 'Elm']])
        ->and($projects->paginate(list: 'featured', filters: ['name' => 'Oak'])->total())->toBe(0);
});

it('inherits a list without sharing changed filters or resetting restrictions', function (): void {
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
            'byName' => new class extends RecordList
            {
                public function getFilters(): array
                {
                    $filters = parent::getFilters();
                    $filters[0]->attribute('name');

                    return $filters;
                }
            },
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

    $page = $projects->paginate(list: 'featured');
    expect($page->pluck('key')->all())->toBe([6, 4])
        ->and($page->total())->toBe(2)
        ->and($page->perPage())->toBe(2)
        ->and($projects->paginate(list: 'featured', filters: ['match' => 'Ash'])->pluck('key')->all())->toBe([6])
        ->and($projects->paginate(list: 'byName', filters: ['match' => 'Ash'])->pluck('key')->all())->toBe([6])
        ->and($projects->paginate(filters: ['match' => 'closed'])->pluck('key')->all())->toBe([4])
        ->and($projects->paginate(list: 'plain')->pluck('key')->all())->toBe([1, 4])
        ->and($projects->paginate(list: 'recent', filters: ['name' => 'Oak'])->pluck('key')->all())->toBe([8, 5])
        ->and(static fn () => $projects->paginate(list: 'recent', filters: ['match' => 'open']))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => $projects->paginate(list: 'plain', filters: ['match' => 'open']))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => $projects->paginate(list: 'plain', sort: 'name'))->toThrow(InvalidArgumentException::class)
        ->and(static fn () => $projects->paginate(list: 'invalid'))->toThrow(LogicException::class);
});

it('checks both the group and attribute and rejects duplicate declarations', function (): void {
    $this->actingAs(new GenericUser(['id' => 1, 'manager' => true]));
    $group = AttributeGroup::make('details')->attributes([
        Attribute::make('name')->sortable(static fn (GenericUser $viewer): bool => $viewer->manager),
        Attribute::make('budget')->readable(false),
    ]);
    $projects = Resource::make(Project::class)->attributes([$group]);
    expect($projects->paginate(sort: 'name')->first()->attributes)->toBe(['name' => 'Ash']);

    $this->actingAs(new GenericUser(['id' => 2, 'manager' => false]));
    expect(static fn () => $projects->paginate(sort: 'name'))->toThrow(InvalidArgumentException::class);

    $projects->attributes([$group->readable(false), Attribute::make('budget')]);
    expect(static fn () => $projects->find(1))->toThrow(LogicException::class);
});

it('counts matching rows and loads only the requested page', function (): void {
    $this->actingAs(new GenericUser(['id' => 1, 'tenant' => 1]));
    DB::table('projects')->delete();
    DB::statement("with recursive numbers(n) as (values(1) union all select n + 1 from numbers where n < 10000)
        insert into projects select n, n % 2, n % 3 != 0, 'Same', 'open', 123 from numbers");
    $loaded = 0;
    Project::retrieved(static function () use (&$loaded): void {
        $loaded++;
    });
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query, GenericUser $user) => $query->where('organization_id', $user->tenant))
        ->attributes([Attribute::make('name')->sortable(), Attribute::make('status')])
        ->list(RecordList::make()->filters([Filter::make('status')]))
        ->lists(['active' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true))]);

    DB::enableQueryLog();
    $page = $projects->paginate(list: 'active', filters: ['status' => 'open'], sort: 'name', direction: 'desc', page: 40, perPage: 25);

    expect(DB::getQueryLog())->toHaveCount(2)
        ->and($loaded)->toBe(25)
        ->and($page->total())->toBe(3333)
        ->and($page->items()[0]->key)->toBe(7073);
});
