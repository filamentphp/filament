<?php

namespace Filament\Tests\Tenancy;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionFailed;
use Filament\Actions\Approval;
use Filament\Actions\Approvals;
use Filament\Actions\AttachAction;
use Filament\Actions\BulkAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DetachAction;
use Filament\Actions\DissociateAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Agents\ResourceTools;
use Filament\Context;
use Filament\Facades\FilamentHistory;
use Filament\Facades\FilamentRealtime;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\ModalTableSelect;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Heroicon;
use Filament\History;
use Filament\History\Tracking;
use Filament\Infolists\Components\TextEntry;
use Filament\Models\Contracts\HasDefaultTenant;
use Filament\Models\Contracts\HasTenants;
use Filament\Navigation\NavigationItem;
use Filament\Page;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\Operation;
use Filament\QueryBuilder\Constraints\Operators\Operator;
use Filament\QueryBuilder\Constraints\TextConstraint;
use Filament\Resources\Api;
use Filament\Resources\Attribute;
use Filament\Resources\DataSource;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ListTab;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Pages\RecordPage;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Record;
use Filament\Resources\RecordList;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Presence;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Stat;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Timeline;
use Filament\Tables\Columns\CheckboxColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Filament\Upload;
use Illuminate\Auth\Access\Response;
use Illuminate\Broadcasting\Broadcasters\NullBroadcaster;
use Illuminate\Container\Attributes\RouteParameter;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function Filament\Testing\page;

class Organization extends Model
{
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    public function collaborations(): BelongsToMany
    {
        return $this->belongsToMany(Project::class);
    }
}

class SponsoredProjectResource extends Resource
{
    public function getTenantOwnershipRelationshipName(): string
    {
        return 'sponsor';
    }
}

class Project extends Model
{
    public $timestamps = false;

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'sponsor_id');
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(Assignment::class);
    }
}

class Assignment extends Model
{
    public $timestamps = false;

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}

class RequireTenant
{
    public function handle(Request $request, Closure $next): mixed
    {
        $tenant = $request->route('tenant');
        abort_unless($tenant instanceof Organization && $tenant->slug === 'north', 403);

        return $next($request);
    }
}

class CloseTenant
{
    public static bool $closed = false;

    public function handle(Request $request, Closure $next): mixed
    {
        abort_if(static::$closed, 423);

        return $next($request);
    }
}

class Member extends User implements HasDefaultTenant, HasTenants
{
    public array $memberships = [1, 2];

    public ?Model $preferred = null;

    public function getDefaultTenant(Panel $panel): ?Model
    {
        return $this->preferred;
    }

    public function getTenants(Panel $panel): array
    {
        return Organization::query()->whereKey($this->memberships)->orderBy('id')->get()->all();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return in_array($tenant->getKey(), $this->memberships, true);
    }
}

beforeEach(function (): void {
    CloseTenant::$closed = false;
    $this->tenancy = json_decode(file_get_contents(__DIR__ . '/../../../conformance/tenancy.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table organizations (id integer primary key, slug text)');
    DB::table('organizations')->insert($this->tenancy['organizations']);

    $this->member = new Member;
    $this->member->id = 7;
    $this->actingAs($this->member);
});

it('scopes source lists, lookups, options and writes to the verified tenant', function (): void {
    $rows = [
        'north' => ['private' => ['name' => 'Secret'], '007' => ['name' => 'Atlas', 'cost' => 30]],
        'south' => ['other' => ['name' => 'Elm']],
    ];
    $source = DataSource::make('projects')
        ->recordTitleAttribute('name')
        ->records(static function (Organization $tenant) use (&$rows): array {
            return $rows[$tenant->slug];
        })
        ->updateUsing(static function (Organization $tenant, Record $record, array $data) use (&$rows): Record {
            return new Record($record->key, $rows[$tenant->slug][$record->key] = $data);
        });
    $projects = Resource::fromSource($source)
        ->attributes([Attribute::make('name')])
        ->authorizeRecordUsing(static fn (Record $record): bool => $record->key !== 'private')
        ->actions([EditAction::make()])
        ->api(static fn (Api $api): Api => $api->update())
        ->dataSource();
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects])->pages([])->register();

    expect(fn (): ?Record => $projects->find('007'))->toThrow(HttpException::class);
    $this->postJson('/app/north/_data/projects', ['key' => '007'])->assertExactJson(['record' => ['key' => '007', 'attributes' => ['name' => 'Atlas']]]);
    $this->postJson('/app/north/_data/projects', ['key' => 'private'])->assertNotFound();
    $this->postJson('/app/north/_data/projects', [])->assertOk()->assertJsonPath('total', 1)->assertJsonPath('records.0.key', '007');
    $this->postJson('/app/north/_data/projects', ['options' => []])->assertExactJson(['options' => [['value' => '007', 'label' => 'Atlas']], 'hasMore' => false]);
    $this->postJson('/app/north/_data/projects', ['optionLabels' => ['007', 'private', 'other']])->assertExactJson(['optionLabels' => ['007' => 'Atlas']]);
    $this->postJson('/app/south/_data/projects', ['key' => '007'])->assertNotFound();
    $this->get('/api/app/south/projects')->assertOk()->assertJsonPath('data.0.id', 'other');
    $edit = '{"data":{"type":"projects","id":"007","attributes":{"name":"Orion"}}}';
    $headers = ['CONTENT_TYPE' => 'application/vnd.api+json'];
    $this->call('PATCH', '/api/app/south/projects/007', server: $headers, content: $edit)->assertNotFound();
    $this->call('PATCH', '/api/app/north/projects/007', server: $headers, content: $edit)->assertOk();
    expect($rows['north']['007'])->toBe(['name' => 'Orion'])->and($rows['south'])->not->toHaveKey('007');
});

it('intersects the owner’s links with the related resource’s tenant scope', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    DB::statement('create table organization_project (organization_id integer, project_id integer)');
    DB::table('organization_project')->insert([
        ['organization_id' => 1, 'project_id' => 11],
        ['organization_id' => 1, 'project_id' => 12],
    ]);
    $projects = Resource::make(Project::class)->table(Table::make()->columns([TextColumn::make('id')]));
    $organizations = Resource::make(Organization::class)->scopeToTenant(false)
        ->pages(['view' => ViewRecord::route('/{record}')->content([Text::make('Organization')])])
        ->relations(['projects' => RelationManager::make('collaborations')->relatedResource($projects)]);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$organizations, $projects])->register();

    $load = ['component' => 'relation-projects', 'method' => 'filament:load'];

    foreach (['north' => '11', 'south' => '12'] as $tenant => $key) {
        $page = $this->get("/app/{$tenant}/organizations/1", ['X-Inertia' => 'true'])->assertOk()->json('props.page');
        $this->postJson($page['methodsUrl'], $load)->assertOk()
            ->assertJsonPath('result.schema.0.props.total', 1)->assertJsonPath('result.schema.0.props.records.0.key', $key);
    }

    $projects->scopeToTenant(false);
    $url = $this->get('/app/north/organizations/1', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($url, $load)->assertOk()->assertJsonPath('result.schema.0.props.total', 2);
});

it('checks tenant ownership of the related record rather than the link when editing a relation manager cell', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, approved boolean default 0)');
    DB::table('projects')->insert($this->tenancy['projects']);
    DB::statement('create table organization_project (id integer primary key, organization_id integer, project_id integer)');
    DB::table('organization_project')->insert([
        ['id' => 31, 'organization_id' => 1, 'project_id' => 11],
        ['id' => 32, 'organization_id' => 1, 'project_id' => 11],
        ['id' => 11, 'organization_id' => 1, 'project_id' => 12],
    ]);
    $catalogue = Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)
        ->table(Table::make()->columns([CheckboxColumn::make('approved')])->allowDuplicates());
    $organizations = Resource::make(Organization::class)->scopeToTenant(false)
        ->pages(['view' => ViewRecord::route('/{record}')->content([Text::make('Organization')])])
        ->relations(['projects' => RelationManager::make('collaborations')->relatedResource($catalogue)->readOnly(false)->lazyLoaded(false)]);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$organizations, Resource::make(Project::class), $catalogue])->register();

    $url = $this->get('/app/north/organizations/1', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.1.schema.0.props.records.2.cells.0.props.disabled', true)->json('props.page.methodsUrl');
    $update = fn (string $key) => $this->postJson($url, [
        'component' => 'relation-projects.catalogue', 'method' => 'updateTableColumnState', 'arguments' => ['key' => $key, 'column' => 'approved', 'input' => true],
    ]);
    $update('11')->assertNotFound();
    $update('31')->assertOk()->assertJsonPath('result.record.key', '31')->assertJsonPath('result.reload', true);
    expect(DB::table('projects')->where('approved', true)->pluck('id')->all())->toBe([11]);
});

it('creates records for the current API tenant and never edits or deletes another tenant’s records', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, name text)');
    $projects = Resource::make(Project::class)->attributes([Attribute::make('name'), Attribute::make('organization_id')])
        ->actions([CreateAction::make(), EditAction::make(), DeleteAction::make()])
        ->api(static fn (Api $api): Api => $api->create()->update()->delete());
    $shared = Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)->attributes([Attribute::make('name')])
        ->actions([DeleteAction::make()])->api(static fn (Api $api): Api => $api->delete());
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects, $shared])->pages([])->register();
    $headers = ['CONTENT_TYPE' => 'application/vnd.api+json'];
    $this->call('POST', '/api/app/north/projects', server: $headers, content: '{"data":{"type":"projects","attributes":{"organization_id":2}}}')
        ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/data/attributes/organization_id');
    $this->call('POST', '/api/app/north/projects', server: $headers, content: '{"data":{"type":"projects","attributes":{"name":"Atlas"}}}')->assertCreated()->assertJsonPath('data.id', '1');
    $edit = '{"data":{"type":"projects","id":"1","attributes":{"name":"Orion"}}}';
    $this->call('PATCH', '/api/app/south/projects/1', server: $headers, content: $edit)->assertNotFound();
    $this->delete('/api/app/south/projects/1')->assertNotFound();
    $this->get('/api/app/south/catalogue/1')->assertOk()->assertJsonPath('data.attributes.name', 'Atlas');
    $this->delete('/api/app/south/catalogue/1')->assertNotFound();
    $this->assertDatabaseHas('projects', ['id' => 1, 'organization_id' => 1, 'name' => 'Atlas']);
    $this->call('PATCH', '/api/app/north/projects/1', server: $headers, content: $edit)->assertOk()->assertJsonPath('data.attributes.name', 'Orion');
    $this->delete('/api/app/north/catalogue/1')->assertOk();
});

it('matches a relationship filter against only the tenant’s related records', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, name text)');
    DB::table('projects')->insert([['id' => 11, 'organization_id' => 1, 'name' => 'Oak'], ['id' => 12, 'organization_id' => 2, 'name' => 'Ash']]);
    DB::statement('create table assignments (id integer primary key, project_id integer)');
    DB::table('assignments')->insert([['id' => 1, 'project_id' => 11], ['id' => 2, 'project_id' => 12], ['id' => 3, 'project_id' => null]]);
    $table = Table::make()->key('assignments')->query(Assignment::query())->columns([TextColumn::make('project_id')])->filters([
        SelectFilter::make('project')->multiple()->relationship('project', 'name', hasEmptyOption: true),
    ]);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([Resource::make(Project::class)])->pages([Page::make('assignments')->content([$table])])->register();
    $url = $this->get('/app/north/assignments', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $read = fn (array $project) => $this->postJson($url, ['component' => 'assignments', 'method' => 'getRecords', 'arguments' => ['filters' => ['project' => $project]]]);

    $read(['11'])->assertOk()->assertJsonPath('result.records.*.key', ['1']);
    // Another tenant's project counts as no project.
    $read(['__empty'])->assertOk()->assertJsonPath('result.records.*.key', ['2', '3']);
    $read(['12'])->assertUnprocessable();
});

it('reads nested records only under a parent in the current tenant', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer)');
    DB::statement('create table assignments (id integer primary key, project_id integer)');
    DB::table('projects')->insert([['id' => 11, 'organization_id' => 1], ['id' => 12, 'organization_id' => 2]]);
    DB::table('assignments')->insert([['id' => 1, 'project_id' => 11], ['id' => 2, 'project_id' => 12]]);
    $projects = Resource::make(Project::class)->table(Table::make()->columns([TextColumn::make('id')]))->pages(['index' => ListRecords::route('/')]);
    // Assignments reach the tenant through their project, which the parent scope already requires.
    $assignments = Resource::make(Assignment::class)->parentResource($projects)->scopeToTenant(false)->attributes([Attribute::make('project_id')])->api()
        ->table(Table::make()->columns([TextColumn::make('id')]))->pages(['index' => ListRecords::route('/')]);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects, $assignments])->pages([])->register();

    // The other tenant can't hold this project, so its switcher link opens the project list.
    expect($this->get('/app/north/projects/11/assignments', ['X-Inertia' => 'true'])->assertOk()->json('props.panel.tenantMenu.tenants.0.url'))->toEndWith('/app/south/projects');

    expect(array_column($this->get('/api/app/north/projects/11/assignments')->assertOk()->json('data'), 'id'))->toBe(['1']);
    $this->get('/api/app/north/projects/12/assignments')->assertNotFound();
    $this->get('/api/app/north/projects/12/assignments/2')->assertNotFound();
    $this->get('/api/app/south/projects/11/assignments/1')->assertNotFound();
});

it('rejects both polymorphic owner attributes for the current API tenant', function (): void {
    DB::statement('create table projects (id integer primary key, owner_type text, owner_id integer)');
    $projects = Resource::make(Project::class)->attributes([Attribute::make('owner_type'), Attribute::make('owner_id')])
        ->actions([CreateAction::make()])->api(static fn (Api $api): Api => $api->create());
    Panel::make('app')->tenant(Organization::class, 'slug', ownershipRelationship: 'owner')->resources([$projects])->pages([])->register();
    $this->call('POST', '/api/app/north/projects', server: ['CONTENT_TYPE' => 'application/vnd.api+json'], content: '{"data":{"type":"projects","attributes":{"owner_type":"member","owner_id":2}}}')
        ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/data/attributes/owner_type')->assertJsonPath('errors.1.source.pointer', '/data/attributes/owner_id');
    $this->assertDatabaseCount('projects', 0);
});

it('switches only to accessible tenants and preserves the resource index without carrying the record', function (): void {
    $cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/tenant-menu.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $member = new class extends Member
    {
        public function getTenants(Panel $panel): array
        {
            return Organization::all()->all();
        }
    };
    $member->id = 7;
    $this->actingAs($member);
    Panel::make('app')
        ->tenant(Organization::class, 'slug')
        ->resources([Resource::make(Project::class)
            ->table(Table::make()->columns([TextColumn::make('sponsor_id')]))
            ->pages(['index' => ListRecords::route('/list'), 'history' => ResourcePage::route('/{record}/history')])])
        ->searchableTenantMenu(static fn (): bool => true)
        ->tenantMenuItems([
            [
                Action::make('terms')->url('/terms')->sort(2),
                Action::make('hidden')->url('/hidden')->hidden(static fn (): bool => true),
                Action::make('help')->url('/help'),
            ],
            [Action::make('settings')->url('/settings')->sort(static fn (): int => -1)],
        ])
        ->tenantMenuItems([Action::make('lock')->url('/lock')->postToUrl()])
        ->register();

    foreach ($cases['visits'] as $visit) {
        $menu = $this->get($visit['path'], ['X-Inertia' => 'true'])->assertOk()->json('props.panel.tenantMenu');
        expect($menu['current'])->toBe(['name' => $visit['current']])
            ->and($menu['tenants'])->toBe([['name' => $visit['other'], 'url' => $visit['url']]])
            ->and($menu['searchable'])->toBeTrue()
            ->and(array_column($menu['before'], 'key'))->toBe($cases['before'])
            ->and(array_map(static fn (array $group): array => array_column($group, 'key'), $menu['groups']))->toBe($cases['groups']);
    }

    $this->get('/app/north/projects/11/history?tab=notes', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.panel.tenantMenu.tenants.0.url', '/app/south/projects/list');
});

it('keeps menu, switching and automatic search independent', function (): void {
    foreach (range(4, 11) as $id) {
        DB::table('organizations')->insert(['id' => $id, 'slug' => "team-{$id}"]);
    }
    $this->member->memberships = range(1, 11);
    $panel = Panel::make('app')->tenant(Organization::class, 'slug')->searchableTenantMenu(false)->searchableTenantMenu(null);
    $panel->register();
    $visit = fn () => $this->get('/app/north/dashboard', ['X-Inertia' => 'true'])->assertOk();
    $visit()->assertJsonPath('props.panel.tenantMenu.searchable', true);
    $panel->searchableTenantMenu(static fn (): ?bool => null);
    $visit()->assertJsonPath('props.panel.tenantMenu.searchable', true);
    array_pop($this->member->memberships);
    $visit()->assertJsonPath('props.panel.tenantMenu.searchable', false);
    $panel->tenantSwitcher(static fn (): bool => false);
    $visit()->assertJsonPath('props.panel.tenantMenu.tenants', [])->assertJsonPath('props.panel.tenantMenu.current.name', 'north');
    $panel->tenantMenu(false);
    $visit()->assertJsonMissingPath('props.panel.tenantMenu');
});

it('tests table records as the signed-in member in each tenant', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, name text)');
    DB::table('projects')->insert($this->tenancy['projects']);
    DB::table('projects')->whereIn('id', [11, 12])->update(['name' => 'Launch 0']);
    $projects = Resource::make(Project::class)->table(Table::make()
        ->columns([TextColumn::make('sponsor_id')->sortable(), TextColumn::make('name')->searchable(isIndividual: true)])
        ->sort('sponsor', static fn (Builder $query, string $direction) => $query->orderBy('sponsor_id', $direction))
        ->filters([
            SelectFilter::make('sponsor_id')->options([1 => 'North', 2 => 'South', 3 => 'West']),
            QueryBuilder::make()->constraints([TextConstraint::make('name')->nullable()]),
        ]))
        ->pages(['index' => ListRecords::route('/')->tabs([
            'all' => ListTab::make(),
            'recent' => ListTab::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('id', '>', 12)),
        ])]);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects])->register();

    page($this, '/app/north/projects')
        ->assertCanSeeTableRecords(Project::findMany([11, 13]))
        ->assertCanNotSeeTableRecords([12])
        ->searchTable('0')->assertCountTableRecords(1)->assertCanSeeTableRecords([11])
        ->searchTableColumns(['name' => 'Review'])->assertCountTableRecords(0)
        ->searchTableColumns([])->assertCountTableRecords(1)
        ->filterTable('sponsor_id', '3')->assertCountTableRecords(0)
        ->resetTableFilters()->assertCanSeeTableRecords([11])->assertCountTableRecords(1)
        ->searchTableColumns(['name' => 'Launch'])
        ->searchTable()->assertCountTableRecords(1)
        ->searchTableColumns([])->assertCountTableRecords(2)
        ->searchTable('Launch')->searchTableColumns(['name' => 'Review'])
        ->resetTableFilters()->assertCountTableRecords(0)
        ->removeTableFilters()->assertCountTableRecords(2)
        ->sortTable('sponsor', 'desc')
        ->assertCanSeeTableRecords([13, 11], inOrder: true)
        ->assertTableFilterExists('sponsor_id')
        ->assertTableFilterVisible('sponsor_id')
        ->filterTable('sponsor_id', Organization::findOrFail(2))
        ->assertCountTableRecords(1)
        ->assertCanSeeTableRecords([11])
        ->resetTableFilters()
        ->assertCountTableRecords(2)
        ->assertCanSeeTableRecords([13, 11], inOrder: true)
        ->filterTable('queryBuilder', ['boolean' => 'and', 'rules' => [
            ['constraint' => 'name', 'operator' => 'isFilled', 'settings' => (object) []],
        ]])
        ->assertCanSeeTableRecords([11])->assertCanNotSeeTableRecords([13])
        ->sortTable()->assertCountTableRecords(1);

    page($this, '/app/north/projects?tab=recent')->sortTable('sponsor_id')->assertCountTableRecords(1)->assertCanSeeTableRecords([13]);
    page($this, '/app/south/projects')->sortTable('sponsor_id')->assertCountTableRecords(1)->assertCanSeeTableRecords([12]);
    page($this, '/app/west/projects')->response->assertNotFound();
});

it('groups only records in the active tenant when the grouping is not displayed', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $projects = Resource::make(Project::class)
        ->list(RecordList::make()->groups(['sponsor_id'])->defaultGroup('sponsor_id', direction: 'desc'))
        ->table(Table::make()->columns([TextColumn::make('id')]))
        ->pages(['index' => ListRecords::route('/')]);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects])->register();

    $this->get('/app/north/projects', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.records.*.group.key', ['3', '2']);
    $this->get('/app/south/projects', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.records.*.group.key', ['1']);
});

it('tests table records across pages in the active tenant', function (PaginationMode $mode): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $projects = Resource::make(Project::class)->table(Table::make()
        ->columns([TextColumn::make('sponsor_id')->sortable()])->paginated([1])->paginationMode($mode))
        ->pages(['index' => ListRecords::route('/')]);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects])->register();

    $page = page($this, '/app/north/projects')->assertCanSeeTableRecords([11])->assertCanNotSeeTableRecords([12, 13]);

    if ($mode === PaginationMode::Default) {
        $page->assertCountTableRecords(2)->goToTablePage(2)->assertCanSeeTableRecords([13])->goToTablePage(1);
    }

    $page->nextTablePage()->assertCanSeeTableRecords([13])->assertCanNotSeeTableRecords([11, 12])
        ->previousTablePage()->assertCanSeeTableRecords([11])
        ->nextTablePage()->sortTable('sponsor_id', 'desc')->assertCanSeeTableRecords([13]);
})->with(PaginationMode::cases());

it('limits checkbox updates to the tenant even when another resource shares reads', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, approved boolean default 0)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $table = Table::make()->columns([CheckboxColumn::make('approved')]);
    $projects = Resource::make(Project::class)->table($table);
    $shared = Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)->table($table);
    Panel::make('app')->resources([$projects, $shared])->tenant(Organization::class, 'slug')
        ->pages([Page::make('overview')->content([$projects->getTable(), $shared->getTable()])])->register();
    Panel::make('shared')->resources([$shared])->tenant(Organization::class, 'slug')
        ->pages([Page::make('overview')->content([$shared->getTable()])])->register();

    $north = $this->get('/app/north/overview', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $south = $this->get('/app/south/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.1.props.records.2.cells.0.props.disabled', true)->json('props.page.methodsUrl');
    $catalogue = $this->get('/shared/south/overview', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $update = fn (string $url, string $key, string $component = 'projects') => $this->postJson($url, [
        'component' => $component, 'method' => 'updateTableColumnState', 'arguments' => ['key' => $key, 'column' => 'approved', 'input' => true],
    ]);
    $update($north, '12')->assertNotFound();
    $update($south, '11')->assertNotFound();
    $update($south, '13', 'catalogue')->assertNotFound();
    expect(DB::table('projects')->where('approved', true)->count())->toBe(0);
    $update($north, '11')->assertOk()->assertJsonPath('result.record.key', '11');
    $update($south, '12')->assertOk()->assertJsonPath('result.record.key', '12');
    $update($catalogue, '13', 'catalogue')->assertOk()->assertJsonPath('result.record.key', '13');
    expect(DB::table('projects')->where('approved', true)->count())->toBe(3);
});

it('rechecks the entire reorder window against tenant ownership even for shared reads', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, position integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    DB::table('projects')->insert(['id' => 14, 'organization_id' => 2, 'sponsor_id' => 3]);
    DB::table('projects')->update(['position' => DB::raw('id - 10')]);
    $table = Table::make()->columns([TextColumn::make('sponsor_id')])->reorderable('position');
    $projects = Resource::make(Project::class)->table($table)->modifyQueryUsing(static function (Builder $query): void {
        expect((clone $query)->orderBy('id')->pluck('id')->all())->toBe(request()->is('app/north/*') ? [11, 13] : [12, 14]);
    });
    $shared = Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)->table($table);
    Panel::make('app')->resources([$projects, $shared])->tenant(Organization::class, 'slug')
        ->pages([Page::make('overview')->content([$projects->getTable(), $shared->getTable()])])->register();
    Panel::make('shared')->resources([$shared])->tenant(Organization::class, 'slug')
        ->pages([Page::make('overview')->content([$shared->getTable()])])->register();

    $move = function (string $url, string $component, array $keys): array {
        $arguments = ['reordering' => true];
        $token = $this->postJson($url, compact('component', 'arguments') + ['method' => 'getRecords'])->assertOk()
            ->assertJsonPath('result.records.*.key', $keys)->json('result.reorderToken');

        return ['component' => $component, 'method' => 'reorderTable', 'arguments' => $arguments + ['movedKey' => last($keys), 'toIndex' => 0, 'reorderToken' => $token]];
    };
    $north = $this->get('/app/north/overview', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $south = $this->get('/app/south/overview', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $catalogue = $this->get('/shared/south/overview', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $save = $move($north, 'projects', ['11', '13']);
    $this->postJson($south, $save)->assertConflict();
    $this->postJson($north, $move($north, 'catalogue', ['11', '12', '13', '14']))->assertForbidden();
    expect(Project::orderBy('id')->pluck('position')->all())->toBe([1, 2, 3, 4]);
    $this->postJson($catalogue, $move($catalogue, 'catalogue', ['11', '12', '13', '14']))->assertOk();
    expect(Project::orderBy('id')->pluck('position')->all())->toBe([2, 3, 4, 1]);
    $this->postJson($north, $move($north, 'projects', ['11', '13']))->assertOk();
    expect(Project::orderBy('id')->pluck('position')->all())->toBe([2, 3, 1, 1]);
    $this->postJson($south, $move($south, 'projects', ['14', '12']))->assertOk();
    expect(Project::orderBy('id')->pluck('position')->all())->toBe([2, 1, 1, 2]);
});

it('rejects reordering by the panel or resource tenant ownership column', function (string $column): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    DB::table('projects')->update(['sponsor_id' => DB::raw('organization_id')]);
    $table = Table::make()->columns([TextColumn::make('sponsor_id')])->reorderable($column);
    $projects = Resource::make(Project::class)->tenantOwnershipRelationshipName('sponsor')->table($table);
    Panel::make('app')->resources([$projects])->tenant(Organization::class, 'slug')
        ->pages([Page::make('overview')->content([$projects->getTable()])])->register();
    $url = $this->get('/app/north/overview', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $read = ['component' => 'projects', 'arguments' => ['reordering' => true]];
    $token = $this->postJson($url, $read + ['method' => 'getRecords'])->assertOk()->json('result.reorderToken');
    $this->postJson($url, ['component' => 'projects', 'method' => 'reorderTable', 'arguments' => [
        'reordering' => true, 'movedKey' => '13', 'toIndex' => 0, 'reorderToken' => $token,
    ]])->assertForbidden();
    expect(Project::find(11)->{$column})->toBe(1);
})->with(['organization_id', 'sponsor_id']);

it('binds a table cursor to the current tenant and tab even when the list is shared', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $projects = Resource::make(Project::class)->table(Table::make()->columns([TextColumn::make('sponsor_id')])
        ->paginated([1])->paginationMode(PaginationMode::Cursor))
        ->pages(['index' => ListRecords::route('/')->tabs([
            'all' => ListTab::make(),
            'recent' => ListTab::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('id', '>', 12)),
        ])]);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects])->register();

    $north = $this->get('/app/north/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $read = ['component' => 'projects', 'method' => 'getRecords', 'arguments' => ['cursor' => $north['schema'][0]['props']['nextCursor']]];
    $this->postJson($north['methodsUrl'], $read)->assertOk()->assertJsonPath('result.records.0.key', '13');
    $south = $this->get('/app/south/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $this->postJson($south['methodsUrl'], $read)->assertUnprocessable()->assertJsonValidationErrors('arguments.cursor');
    $read['arguments']['tab'] = 'recent';
    $this->postJson($north['methodsUrl'], $read)->assertUnprocessable()->assertJsonValidationErrors('arguments.cursor');
});

it('binds presence to the current tenant even for a member of both tenants', function (): void {
    config(['auth.providers.users.model' => Member::class]);
    DB::statement('create table members (id integer primary key, name text)');
    DB::table('members')->insert(['id' => 7, 'name' => 'Ada']);
    Panel::make('app')->login()->canAccessPanel(true)->tenant(Organization::class, 'slug')->pages([
        Page::make('settings')->content([Presence::forPage()->authorizeUsing(static fn (): bool => true)]),
    ])->register();

    $page = fn (string $tenant) => $this->get("/app/{$tenant}/settings", ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $north = $page('north')['schema'][0]['props']['subscription'];
    $south = $page('south');
    expect($south['schema'][0]['props']['subscription']['channel'])->not->toBe($north['channel']);
    $this->postJson($south['methodsUrl'], [
        'component' => 'presence', 'method' => 'filament:presence', 'arguments' => ['scope' => $north['scope']],
    ])->assertForbidden();
});

class ChangeSponsor
{
    /** @param array<string, mixed> $data */
    public function __invoke(Project $record, array $data): void
    {
        $record->sponsor_id = $data['sponsor_id'];
        $record->saveOrFail();
    }
}

it('rechecks the tenant before showing or reversing history for a previously loaded subject', function (): void {
    (require __DIR__ . '/../database/migrations/2026_01_01_000000_create_filament_history_table.php')->up();
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $project = Project::findOrFail(11);
    FilamentHistory::observe(Project::class, Tracking::make()->fields(['sponsor_id']));
    $project->sponsor_id = 3;
    $project->save();
    $actions = [Action::make('changeSponsor')->schema([TextInput::make('sponsor_id')->integer()])->action(ChangeSponsor::class)];
    Panel::make('app')->tenant(Organization::class, 'slug')
        ->resources([
            Resource::make(Project::class)->attributes([Attribute::make('sponsor_id')])->actions($actions),
            Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)->attributes([Attribute::make('sponsor_id')])->actions($actions),
        ])
        ->pages([Page::make('activity')->content([
            Timeline::make()->subject(static fn (): Project => $project)->sources([History::record('projects')->recoveryAction('changeSponsor')]),
            Timeline::make()->key('shared')->subject(static fn (): Project => $project)->sources([History::record('catalogue')->recoveryAction('changeSponsor')]),
        ])])->register();

    $method = ['component' => 'timeline', 'method' => 'getTimeline'];
    $north = $this->get('/app/north/activity', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $source = $this->postJson($north, $method)->assertOk()->assertJsonCount(1, 'result.sources.0.entries')->json('result.sources.0');
    $target = ['scope' => $source['props']['scope'], 'id' => $source['entries'][0]['id']];
    $preview = ['component' => 'timeline', 'method' => 'history:previewRecovery', 'arguments' => $target];
    $token = $this->postJson($north, $preview)->assertOk()->json('result.token');
    $restore = ['component' => 'timeline', 'method' => 'history:recover', 'arguments' => $target + ['token' => $token, 'restore' => ['sponsor_id']]];
    $south = $this->get('/app/south/activity', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($south, $method)->assertOk()->assertJsonPath('result.sources', []);
    $this->postJson($south, $preview)->assertNotFound();
    $this->postJson($south, $restore)->assertNotFound();
    $this->postJson($south, ['component' => 'shared'] + $restore)->assertNotFound();
    $shared = $this->postJson($south, ['component' => 'shared'] + $method)->assertOk()->json('result.sources.0');
    $preview['arguments']['scope'] = $shared['props']['scope'];
    $this->postJson($south, ['component' => 'shared'] + $preview)->assertOk()->assertJsonPath('result.fields.0.previous', 2);
    expect($project->fresh()->sponsor_id)->toBe(3);
    $this->postJson($north, $restore)->assertOk();
    expect($project->fresh()->sponsor_id)->toBe(2);
});

it('scopes global search results and links to the current tenant unless reads are shared', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $resources = [];

    foreach (['projects', 'catalogue'] as $slug) {
        $resources[] = Resource::make(Project::class)->slug($slug)->scopeToTenant($slug === 'projects')
            ->attributes([Attribute::make('id')->searchable()])->globallySearchable()
            ->pages(['view' => ViewRecord::route('/{record}')]);
    }

    Panel::make('app')->tenant(Organization::class, 'slug')->resources($resources)->register();
    $request = ['component' => 'filament:globalSearch', 'method' => 'getResults', 'arguments' => ['search' => '1']];

    foreach (['north' => [11, 13], 'south' => [12]] as $tenant => $keys) {
        $url = $this->get("/app/{$tenant}/dashboard", ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
        $groups = $this->postJson($url, $request)->assertOk()->json('result');
        expect(array_column($groups[0]['results'], 'url'))->toBe(array_map(static fn (int $key): string => "/app/{$tenant}/projects/{$key}", $keys))
            ->and(array_column($groups[1]['results'], 'title'))->toBe(['11', '12', '13']);
    }
});

it('serves the registered resource pages and rechecks access on every request', function (): void {
    $cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/resource-pages.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $projects = Resource::make(Project::class)
        ->authorizeResourceUsing(static fn (): bool => ! request()->headers->has('Blocked'))
        ->modelLabel('work item')->navigationLabel('Work')->navigationSort(1)
        ->table(Table::make()->columns([TextColumn::make('sponsor_id')]))
        ->pages(['index' => ListRecords::route('/'), 'history' => ResourcePage::route('/{record}/history')]);
    $catalogue = Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)
        ->pluralModelLabel('catalogue')->navigationSort(2)
        ->table(Table::make()->columns([TextColumn::make('sponsor_id')]))
        ->pages(['index' => ListRecords::route('/')]);
    Panel::make('staff')->pages([])->resources([$catalogue, $projects])->register();
    Panel::make('app')->tenant(Organization::class, 'slug')->pages([])->resources([$projects, $catalogue])->register();

    foreach ($cases['visits'] as $visit) {
        $headers = ['X-Inertia' => 'true'] + (empty($visit['blocked']) ? [] : ['Blocked' => 'true']);
        $items = $this->get($visit['path'], $headers)->assertOk()
            ->assertJsonPath('props.page.title', $visit['title'])
            ->assertJsonPath('props.page.methodsUrl', $visit['path'])
            ->json('props.panel.navigation.0.items');
        expect(array_column($items, 'label'))->toBe($visit['navigation'])
            ->and(array_column(array_filter($items, static fn (array $item): bool => $item['active']), 'label'))->toBe([$visit['active']]);
    }

    foreach ($cases['denied'] as $path) {
        $this->getJson($path, ['Blocked' => 'true'])->assertForbidden();
        $this->postJson($path, ['component' => 'projects', 'method' => 'getRecords'], ['Blocked' => 'true'])->assertForbidden();
    }

    foreach ($cases['tables'] as $case) {
        $url = page($this, $case['path'])->assertOk()->table($case['key'])
            ->assertCountTableRecords(count($case['records']))
            ->assertCanSeeTableRecords($case['records'], inOrder: true)
            ->response->json('props.page.methodsUrl');
        $records = $this->postJson($url, ['component' => $case['key'], 'method' => 'getRecords'])->assertOk()->json('result.records');
        expect(array_column($records, 'key'))->toBe($case['records']);
    }

    $this->get('/staff', ['Blocked' => 'true'])->assertRedirect('/staff/catalogue');
    $this->getJson('/app/west/projects')->assertNotFound();
    $this->get('/app/north/projects/11/history', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.breadcrumbs', [['label' => 'Work Items', 'url' => '/app/north/projects'], ['label' => 'History']]);
    expect($projects->getUrl('history', ['record' => Project::findOrFail(11), 'tab' => 'work'], isAbsolute: false, panel: 'staff'))->toBe('/staff/projects/11/history?tab=work')
        ->and($projects->getUrl(panel: 'app', tenant: Organization::findOrFail(2)))->toBe('http://localhost/app/south/projects');
});

it('keeps query table tabs, related columns and bulk selections within the current tenant', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $seen = [];
    $table = Table::make()->query(Project::query())->columns([TextColumn::make('organization.slug')->searchable()])
        ->paginated([1])->list(RecordList::make()->groups(['organization.slug']))
        ->listTabs([
            'all' => ListTab::make()->badge(),
            'early' => ListTab::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('id', 11)->orWhere('id', 12))->badge(),
        ], default: 'all')
        ->toolbarActions([BulkAction::make('review')->action(static function (Collection $records) use (&$seen): void {
            $seen[] = $records->modelKeys();
        })]);
    Panel::make('app')->tenant(Organization::class, 'slug')->scopeModelToTenant(Project::class)
        ->pages([Page::make('overview')->content([$table])])->register();
    $north = $this->get('/app/north/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.perPage', 1)->json('props.page.methodsUrl');
    $south = $this->get('/app/south/overview', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $badges = ['component' => 'table', 'method' => 'getTabBadges'];
    $this->postJson($north, $badges)->assertOk()->assertJsonPath('result', ['all' => '2', 'early' => '1']);
    $this->postJson($south, $badges)->assertOk()->assertJsonPath('result', ['all' => '1', 'early' => '1']);
    $token = $this->postJson($north, ['component' => 'table', 'method' => 'getRecords', 'arguments' => [
        'tab' => 'early', 'selectAll' => true, 'grouping' => 'organization.slug', 'search' => 'north',
    ]])->assertOk()->assertJsonPath('result.records.0.group.key', 'north')
        ->assertJsonPath('result.recordSelection.count', 1)->json('result.recordSelection.token');
    $run = static fn (string $tab): array => [
        'component' => 'table.toolbarActions.review', 'method' => 'action',
        'table' => ['component' => 'table', 'selection' => $token, 'search' => 'north', 'tab' => $tab],
    ];
    $this->postJson($south, $run('early'))->assertConflict();
    $this->postJson($north, $run('all'))->assertConflict();
    $this->postJson($north, $run('early'))->assertOk();
    expect($seen)->toBe([[11]]);
});

it('scopes list tabs and their deferred counts to the registered resource', function (): void {
    $cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/resource-pages.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $resources = [];

    foreach (['projects', 'catalogue'] as $slug) {
        $resources[] = Resource::make(Project::class)->slug($slug)->scopeToTenant($slug === 'projects')
            ->authorizeResourceUsing(static fn (): bool => ! request()->headers->has('Blocked'))
            ->table(Table::make()->columns([TextColumn::make('sponsor_id')->sortable()])->recordUrl('/project')
                ->recordActions([Action::make('inspect')->action(static fn (Project $record): int => $record->id)]))
            ->lists(['latest' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('id', '>', 12))])
            ->pages(['filtered' => ListRecords::route('/filtered')->tabs([
                'all' => ListTab::make('All projects')->badge(),
                'recent' => ListTab::make()->list('latest')->icon('heroicon-clock')->badge(),
                'first-two' => ListTab::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('id', 11)->orWhere('id', 12)),
            ])->defaultActiveTab('recent')]);
    }

    Panel::make('app')->tenant(Organization::class, 'slug')->resources($resources)->register();

    foreach ($cases['tabs'] as $case) {
        $page = $this->get($case['path'], ['X-Inertia' => 'true'])->assertOk()->json('props.page');
        $table = $page['schema'][0];
        $props = $table['props'];
        expect($props['activeTab'])->toBe($case['activeTab'])
            ->and(array_column($props['records'], 'key'))->toBe($case['records'])
            ->and($props['tabs'])->toBe([
                ['key' => 'all', 'label' => 'All projects', 'hasBadge' => true],
                ['key' => 'recent', 'label' => 'Recent', 'icon' => 'heroicon-clock', 'hasBadge' => true],
                ['key' => 'first-two', 'label' => 'First two'],
            ]);
        $url = $page['methodsUrl'];
        $request = ['component' => $table['key'], 'method' => 'getTabBadges'];
        $this->postJson($url, $request)->assertOk()->assertJsonPath('result', $case['badges']);
        $this->postJson($url, $request, ['Blocked' => 'true'])->assertForbidden();
        $request['method'] = 'getRecords';
        $records = $this->postJson($url, $request + ['arguments' => ['tab' => $case['switchTo'], 'sort' => 'sponsor_id']])
            ->assertOk()->assertJsonPath('result.activeTab', $case['switchTo'])->json('result.records');
        expect(array_column($records, 'key'))->toBe($case['switchedRecords']);
        $this->postJson($url, $request + ['arguments' => ['tab' => 'latest']])->assertNotFound();
    }

    $this->getJson('/app/north/projects/filtered?tab=latest')->assertNotFound();
    $this->getJson('/app/north/projects/filtered?tab=')->assertNotFound();
    $page = $this->get('/app/north/projects/filtered', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $open = ['component' => $page['schema'][0]['key'], 'method' => 'openRecord'];
    $this->postJson($page['methodsUrl'], $open + ['arguments' => ['tab' => 'recent', 'key' => '13']])->assertOk()->assertJsonPath('result', '/project');
    $this->postJson($page['methodsUrl'], $open + ['arguments' => ['tab' => 'first-two', 'key' => '13']])->assertNotFound();

    $inspect = fn (string $tab) => $this->postJson($page['methodsUrl'], [
        'component' => $open['component'] . '.recordActions-' . bin2hex('13') . '.inspect', 'method' => 'action',
        'table' => ['component' => $open['component'], 'tab' => $tab, 'key' => '13'],
    ]);
    $inspect('recent')->assertOk()->assertJsonPath('result', 13);
    $inspect('first-two')->assertNotFound();
});

it('only queries inactive tabs for requested badges and keeps the list and resource restrictions', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    DB::table('projects')->insert(['id' => 14, 'organization_id' => 1, 'sponsor_id' => 2]);
    $seen = [];
    $tab = ListTab::make(static fn (ListTab $current): string => ucfirst($current->getList()) . ' projects')
        ->list('earlier')
        ->extraAttributes(static fn (ListTab $current): array => ['data-list' => $current->getList()])
        ->modifyQueryUsing(static function (Builder $query) use (&$seen): void {
            $seen[] = (clone $query)->orderBy('id')->pluck('id')->all();
            $query->where('id', 11)->orWhere('id', 14);
        })->badge(static fn (Request $request): bool => ! $request->hasHeader('HideCount'));
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('id', '!=', 11))
        ->table(Table::make()->columns([TextColumn::make('sponsor_id')])->recordUrl('/project'))
        ->lists(['earlier' => new class extends RecordList
        {
            protected function getQueryModifiers(): array
            {
                return [static fn (Builder $query) => $query->where('id', '<', 14)];
            }
        }])
        ->pages(['index' => (new class extends ListRecords
        {
            public function configureContent(Schema $schema): Schema
            {
                return $schema->components([$this->getTable()->paginated([25])]);
            }
        })->tabs(['all' => ListTab::make(), 0 => $tab])]);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects])->register();

    $path = '/app/north/projects';
    $page = $this->get($path, ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.activeTab', 'all')->json('props.page');
    expect($page['schema'][0]['props']['tabs'][1])->toMatchArray(['label' => 'Earlier projects', 'extraAttributes' => ['data-list' => 'earlier']]);
    $request = ['component' => $page['schema'][0]['key'], 'method' => 'getTabBadges'];
    $this->postJson($page['methodsUrl'], $request, ['HideCount' => 'true'])->assertOk()->assertJsonCount(0, 'result');
    expect($seen)->toBe([]);
    $this->postJson($page['methodsUrl'], $request)->assertOk()->assertJsonPath('result.0', '0');
    expect($seen)->toBe([[11, 13, 14]]);
    $this->get($path . '?tab=0', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.records', [])
        ->assertJsonPath('props.page.schema.0.props.perPage', 25);
    $this->postJson($page['methodsUrl'], ['component' => $request['component'], 'method' => 'openRecord', 'arguments' => ['tab' => '0', 'key' => '13']])->assertNotFound();
});

it('checks the resource tenant when opening and saving a bound edit action', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, name text)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $project = Project::findOrFail(12);
    $projects = Resource::make(Project::class)->actions([EditAction::make()->schema([TextInput::make('name')])]);
    $catalogue = Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)
        ->actions([EditAction::make('rename')->schema([TextInput::make('name')])]);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects])->pages([
        Page::make('review')->content([$projects->getAction('edit')->subject($project)]),
    ])->register();
    Panel::make('shared')->tenant(Organization::class, 'slug')->resources([$catalogue])->pages([
        Page::make('review')->content([$catalogue->getAction('rename')->subject($project)]),
    ])->register();

    $north = $this->get('/app/north/review', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $south = $this->get('/app/south/review', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $open = ['component' => 'edit', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']];
    $this->postJson($north, $open)->assertNotFound();
    $baseline = $this->postJson($south, $open)->assertOk()->json('result.schema.0.props.editBaseline');
    $save = ['component' => 'edit', 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => ['name' => 'Atlas'], 'arguments' => (object) [], 'editBaseline' => $baseline,
    ]]];
    $this->postJson($north, $save)->assertNotFound();
    expect($project->fresh()->name)->toBeNull();
    $this->postJson($south, $save)->assertOk()->assertJsonPath('notifications.0.title', 'Saved');
    $shared = $this->get('/shared/north/review', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($shared, [...$open, 'component' => 'rename'])->assertOk()->assertJsonPath('result.schema.0.props.state.name', 'Atlas');
});

it('edits the scoped route record and rechecks access to the edit page on every call', function (): void {
    $case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/edit-page.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, name text)');
    DB::table('projects')->insert($this->tenancy['projects']);
    DB::table('projects')->where('id', 11)->update(['name' => $case['original']]);
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query): Builder => $query->whereKeyNot(13))
        ->authorizeEditUsing(static fn (): bool => ! request()->headers->has('Blocked'))
        ->recordTitleAttribute('name')
        ->form(Schema::make()->components([TextInput::make('name')->required()]))
        ->actions([EditAction::make()->successNotificationTitle(static fn (Project $record): string => "Saved {$record->name}")])
        ->pages([
            'index' => ListRecords::route('/')->content([Text::make('Projects')]),
            'edit' => EditRecord::route('/{record}/edit')->headerActions([
                Action::make('inspect')->label(static fn (Project $record): string => $record->name)->action(static fn (Project $record): string => $record->name),
            ]),
        ]);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects])->register();

    foreach ($case['missing'] as $path) {
        $this->getJson($path)->assertNotFound();
    }

    $page = $this->get($case['edit'], ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.title', $case['title'])->assertJsonPath('props.page.heading', $case['title'])
        ->assertJsonPath('props.page.breadcrumbs.0.url', $case['list'])
        ->assertJsonPath('props.page.schema.0.props.state.name', $case['original'])
        ->assertJsonPath('props.page.schema.0.props.refreshPage', true)->json('props.page');
    $url = $page['methodsUrl'];
    $inspect = ['component' => 'headerActions.inspect', 'method' => 'action'];
    $save = ['component' => 'edit', 'method' => 'submit', 'arguments' => ['record' => 12], 'state' => ['name' => $case['draft']], 'editBaseline' => $page['schema'][0]['props']['editBaseline']];
    $blocked = ['Blocked' => 'true'];
    $this->getJson($case['edit'], $blocked)->assertStatus($case['denied']);
    $this->postJson($url, $inspect, $blocked)->assertStatus($case['denied']);
    $this->postJson($url, $save, $blocked)->assertStatus($case['denied']);
    expect(Project::findOrFail(11)->name)->toBe($case['original']);

    DB::table('projects')->where('id', 11)->update(['name' => $case['concurrent']]);
    $this->postJson($url, $inspect)->assertOk()->assertJsonPath('result', $case['concurrent']);
    $this->postJson($url, $save)->assertOk()->assertJsonPath('conflict.fields.0.saved', $case['concurrent'])->assertJsonMissingPath('notifications');
    expect(Project::findOrFail(11)->name)->toBe($case['concurrent']);

    $save['editBaseline'] = $this->get($case['edit'], ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.editBaseline');
    $this->postJson($url, $save)->assertOk()->assertJsonPath('notifications.0.title', $case['notification'])->assertJsonMissingPath('actionSuccess.redirectUrl');
    $this->get($case['edit'], ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.title', $case['updatedTitle'])
        ->assertJsonPath('props.page.headerActions.0.props.label', $case['draft']);
    expect(Project::findOrFail(12)->name)->toBeNull();

    DB::table('projects')->where('id', 11)->update(['organization_id' => 2]);
    $this->postJson($url, $inspect)->assertNotFound();
    $this->postJson($url, $save)->assertNotFound();
});

it('scopes custom record pages and saves only a second edit page’s own fields', function (): void {
    $case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/record-pages.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, name text, owner text)');
    DB::table('projects')->insert($this->tenancy['projects']);
    DB::table('projects')->where('id', 11)->update($case['original']);
    $projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query): Builder => $query->whereKeyNot(13))
        ->recordTitleAttribute('name')
        ->form(Schema::make()->components([TextInput::make('name')->required(), TextInput::make('owner')]))
        ->pages([
            'index' => ListRecords::route('/')->content([Text::make('Projects')]),
            'edit' => EditRecord::route('/{record}/edit'),
            'view' => ViewRecord::route('/{record}'),
            'contact' => EditRecord::route('/{record}/edit/contact')->form([TextInput::make('owner')])
                ->headerActions([EditAction::make()])
                ->authorizeAccess(static fn (Project $record): Response => $record->name === $case['locked'] ? Response::deny() : Response::allow()),
            'details' => ViewRecord::route('/{record}/details')->content([TextEntry::make('owner')])
                ->headerActions([ViewAction::make()])
                ->authorizeAccess(static fn (Project $record): Response => $record->name === $case['locked'] ? Response::deny() : Response::allow()),
            'statement' => RecordPage::route('/{record}/statement')
                ->authorizeAccess(static fn (Project $record): Response => $record->name === $case['locked'] ? Response::deny() : Response::allow())
                ->headerActions([Action::make('inspect')->action(static fn (Project $record): string => $record->name)])
                ->content([Text::make(static fn (Project $record): string => "Statement for {$record->name}")]),
        ]);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects])->register();

    expect($projects->getUrl('statement', ['record' => 11], isAbsolute: false, tenant: Organization::findOrFail(1)))->toBe($case['statement'])
        ->and($projects->getUrl('contact', ['record' => Project::findOrFail(11)], isAbsolute: false, tenant: Organization::findOrFail(1)))->toBe($case['contact']);

    foreach ($case['missing'] as $path) {
        $this->getJson($path)->assertNotFound();
    }

    $statement = $this->get($case['statement'], ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.title', $case['statementTitle'])
        ->assertJsonPath('props.page.breadcrumbs.0.url', $case['list'])
        ->assertJsonPath('props.page.breadcrumbs.1.label', $case['original']['name'])
        ->assertJsonPath('props.page.breadcrumbs.2.label', $case['statementTitle'])
        ->assertJsonPath('props.page.schema.0.props.content', $case['statementText'])->json('props.page');
    $this->get($case['details'], ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.title', $case['detailsTitle'])
        ->assertJsonPath('props.page.headerActions.0.props.surface', 'modal')
        ->assertJsonCount(1, 'props.page.schema')
        ->assertJsonPath('props.page.schema.0.props.state', $case['original']['owner']);
    $inspect = ['component' => 'headerActions.inspect', 'method' => 'action'];
    $this->postJson($statement['methodsUrl'], $inspect)->assertOk()->assertJsonPath('result', $case['original']['name']);

    $contact = $this->get($case['contact'], ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.title', $case['contactTitle'])
        ->assertJsonPath('props.page.headerActions.0.props.surface', 'modal')
        ->assertJsonPath('props.page.schema.0.props.state', ['owner' => $case['original']['owner']])->json('props.page');
    $save = ['component' => 'edit', 'method' => 'submit', 'state' => $case['draft'], 'editBaseline' => $contact['schema'][0]['props']['editBaseline']];

    DB::table('projects')->where('id', 11)->update(['owner' => $case['concurrentOwner']]);
    $this->postJson($contact['methodsUrl'], $save)->assertOk()->assertJsonPath('conflict.fields.0.saved', $case['concurrentOwner']);

    DB::table('projects')->where('id', 11)->update(['owner' => $case['original']['owner']]);
    $save['editBaseline'] = $this->get($case['contact'], ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.editBaseline');
    DB::table('projects')->where('id', 11)->update(['name' => $case['concurrentName']]);
    $this->postJson($contact['methodsUrl'], $save)->assertOk()->assertJsonPath('notifications.0.title', $case['notification']);
    expect((array) DB::table('projects')->where('id', 11)->first(['name', 'owner']))->toBe(['name' => $case['concurrentName'], 'owner' => $case['saved']['owner']]);

    DB::table('projects')->where('id', 11)->update(['name' => $case['locked']]);
    $this->getJson($case['statement'])->assertStatus($case['denied']);
    $this->postJson($statement['methodsUrl'], $inspect)->assertStatus($case['denied']);
    $this->getJson($case['contact'])->assertStatus($case['denied']);
    $this->getJson($case['details'])->assertStatus($case['denied']);
    $save['state']['owner'] = $case['lockedOwner'];
    $this->postJson($contact['methodsUrl'], $save)->assertStatus($case['denied']);
    expect(DB::table('projects')->where('id', 11)->value('owner'))->toBe($case['saved']['owner']);

    DB::table('projects')->where('id', 11)->update(['organization_id' => 2]);
    $this->postJson($statement['methodsUrl'], $inspect)->assertNotFound();
    $this->postJson($contact['methodsUrl'], $save)->assertNotFound();
});

it('links a record’s accessible pages in its sub-navigation on each request', function (): void {
    $case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/record-sub-navigation.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, name text, owner text)');
    DB::table('projects')->insert($this->tenancy['projects']);
    DB::table('projects')->where('id', 11)->update($case['original']);
    $hidden = static fn (Project $record): Response => in_array($record->name, [$case['locked'], $case['solo']], true) ? Response::deny() : Response::allow();
    $projects = Resource::make(Project::class)
        ->recordTitleAttribute('name')
        ->form(Schema::make()->components([TextInput::make('name'), TextInput::make('owner')]))
        ->pages([
            'index' => ListRecords::route('/')->content([Text::make('Projects')]),
            'view' => ViewRecord::route('/{record}')->content([Text::make('Overview')]),
            'edit' => EditRecord::route('/{record}/edit')
                ->registerNavigation(static fn (Project $record): bool => $record->name !== $case['solo']),
            'contact' => EditRecord::route('/{record}/edit/contact')
                ->form([TextInput::make('owner')])
                ->navigationLabel('Contact')
                ->navigationIcon(Heroicon::OutlinedPhone)
                ->navigationSort(1)
                ->subNavigationPosition(SubNavigationPosition::Top)
                ->authorizeAccess($hidden),
            'statement' => RecordPage::route('/{record}/statement')
                ->navigationBadge(static fn (Project $record): string => $record->owner)
                ->authorizeAccess($hidden),
        ])
        ->recordSubNavigation(static fn (Project $record): array => $record->name === $case['solo'] ? ['view', 'edit', 'statement', 'contact'] : [
            'view',
            'edit',
            'statement',
            NavigationItem::make('Website')->url(static fn (Project $record): string => 'https://example.com/' . strtolower($record->name)),
            'contact',
        ])
        ->subNavigationPosition(SubNavigationPosition::End);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects])->register();

    $view = $this->get($case['view'], ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.subNavigationPosition', $case['viewPosition'])
        ->assertJsonCount(1, 'props.page.subNavigation')
        ->json('props.page.subNavigation.0.items');
    expect(array_map(static fn (array $item): array => array_intersect_key($item, array_flip(['label', 'url', 'icon', 'badge'])), $view))->toBe($case['entries'])
        ->and(array_column($view, 'active'))->toBe([true, false, false, false, false]);

    $contact = $this->get($case['contact'], ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.subNavigationPosition', $case['contactPosition'])
        ->json('props.page.subNavigation.0.items');
    expect(array_column($contact, 'active'))->toBe([false, false, false, false, true]);

    DB::table('projects')->where('id', 11)->update(['name' => $case['locked']]);
    expect(array_column($this->get($case['view'], ['X-Inertia' => 'true'])->assertOk()->json('props.page.subNavigation.0.items'), 'label'))->toBe($case['lockedLabels']);

    DB::table('projects')->where('id', 11)->update(['name' => $case['solo']]);
    $this->get($case['view'], ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonMissingPath('props.page.subNavigation')
        ->assertJsonMissingPath('props.page.subNavigationPosition');
});

it('creates on the current tenant’s create page without receipts unless the action is retryable, and rechecks access', function (bool $retryable): void {
    $cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/create-page.json'), true, flags: JSON_THROW_ON_ERROR);

    if ($retryable) {
        (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    }
    DB::statement('create table projects (id integer primary key, organization_id integer, name text, status text)');
    $transformed = [];
    $create = CreateAction::make()
        ->before(static function (CreateAction $action, array $data): void {
            if ($data['name'] === 'Paused') {
                $action->failure('Check your plan.');
                $action->halt();
            }
        })
        ->after(static function (Project $record): void {
            if ($record->name === 'Rollback') {
                throw new ActionFailed('Choose another name.');
            }
        })
        ->successNotificationTitle(static fn (Project $record): string => "Created {$record->name}")
        ->preserveFormDataWhenCreatingAnother(['status']);

    if ($retryable) {
        $create->retryable()
            ->authorizeResultUsing(static fn (?string $key): bool => $key === null)
            ->resultDataUsing(static fn (Project $result): array => ['id' => $result->getKey()]);
    }
    $projects = Resource::make(Project::class)
        ->authorizeCreateUsing(static fn (): bool => ! request()->headers->has('Blocked'))
        ->form(Schema::make()->components([
            TextInput::make('name')->required()->submitUsing(static function (string $state) use (&$transformed): string {
                $transformed[] = $state;

                return $state;
            }),
            TextInput::make('status')->default('draft'),
        ]))
        ->actions([$create]);
    $projects->pages([
        'index' => ListRecords::route('/')->content([Text::make('Projects')])->headerActions([$projects->getAction('create')]),
        'create' => CreateRecord::route('/new')->headerActions([Action::make('help')->action(static fn (): string => 'Help')]),
    ]);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects])->register();
    $submissions = $retryable ? $cases['retryable']['submissions'] : $cases['submissions'];

    foreach ($cases['visits'] as $visit) {
        $link = $this->get($visit['list'], ['X-Inertia' => 'true'])->assertOk()
            ->assertJsonPath('props.page.headerActions.0.props.label', $cases['link'])
            ->assertJsonMissingPath('props.page.headerActions.0.surfaces')
            ->json('props.page.headerActions.0.props.url');
        expect($link)->toBe(url($visit['create']));
        $page = $this->get($link, ['X-Inertia' => 'true'])->assertOk()
            ->assertJsonPath('props.page.title', $cases['title'])
            ->assertJsonPath('props.page.schema.0.props.requiresRequestId', $retryable ?: null)
            ->assertJsonPath('props.page.schema.0.props.usesFreshDefaults', true)
            ->assertJsonPath('props.page.schema.0.props.state.status', 'draft');
        $url = $page->json('props.page.methodsUrl');
        $request = ['component' => 'create', 'method' => 'submit', 'state' => ['name' => 'Atlas', 'status' => 'active', 'organization_id' => 3]];

        if ($retryable) {
            $this->postJson($url, $request)->assertStatus($cases['retryable']['missingRequestId']);
            $this->postJson($url, $request + ['arguments' => ['requestId' => 'first', 'approvalId' => 'stale']])->assertStatus($cases['retryable']['unexpectedApproval']);
        } else {
            $this->postJson($url, ['state' => ['name' => 'Unexpected'], 'arguments' => ['requestId' => 'first']] + $request)->assertStatus($cases['unexpectedRequestId']);
        }
        $request['state']['name'] = 'Rollback';
        $rollback = $retryable ? ['arguments' => ['requestId' => 'rollback']] : [];
        $this->postJson($url, $request + $rollback)->assertOk()
            ->assertJsonPath('outcome', 'failure')->assertJsonPath('message', 'Choose another name.');
        $this->postJson($url, $request + $rollback)->assertOk()->assertJsonPath('outcome', 'failure');

        foreach ($submissions as $case) {
            $request['state']['name'] = $case['name'];
            $request['arguments'] = [...(isset($case['requestId']) ? ['requestId' => $case['requestId']] : []), 'another' => $case['another'] ?? false];
            $response = $this->postJson($url, $request)->assertOk();
            match ($case['outcome']) {
                'validation' => $response->assertJsonStructure(['errors' => ['name']]),
                'halt' => $response->assertJsonPath('outcome', 'halt')->assertJsonPath('message', $case['message']),
                'replay' => $response->assertJsonStructure(['submitted' => ['state', 'schema']])
                    ->assertJsonMissingPath('notifications')->assertJsonMissingPath('actionSuccess'),
                'success' => $response->assertJsonPath('notifications.0.title', $case['notification'])
                    ->assertJsonPath('submitted.state.status', 'draft')
                    ->assertJsonPath('actionSuccess.redirectUrl', ($case['another'] ?? false) ? null : url($visit['list']))
                    ->assertJsonPath('actionSuccess.preserve', ($case['another'] ?? false) ? ['status' => 'active'] : null),
            };
            expect(DB::table('projects')->where('organization_id', $visit['tenant'])->count())->toBe($case['count']);
        }

        if ($retryable) {
            $request['arguments']['another'] = true;
            $this->postJson($url, $request)->assertStatus($cases['retryable']['changedInput']);
            $request['arguments']['another'] = false;
            $request['state']['name'] = 'Changed';
            $this->postJson($url, $request)->assertStatus($cases['retryable']['changedInput']);
        }
        expect(array_count_values($transformed)['Atlas'])->toBe(1);
        $transformed = [];
        $blocked = ['Blocked' => 'true'];
        $this->get($visit['list'], ['X-Inertia' => 'true', ...$blocked])->assertOk()->assertDontSee($cases['link']);
        $this->getJson($link, $blocked)->assertStatus($cases['denied']);
        $this->postJson($url, ['component' => 'headerActions.help', 'method' => 'action'], $blocked)->assertStatus($cases['denied']);
        $this->postJson($url, $request, $blocked)->assertStatus($cases['denied']);
    }
    expect(DB::table('projects')->count())->toBe(4)
        ->and(DB::getSchemaBuilder()->hasTable('filament_action_receipts'))->toBe($retryable);
})->with(['default' => false, 'retryable' => true]);

it('scopes the view page and header actions to the current tenant unless the resource is shared', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $pages = ['view' => ViewRecord::route('/{record}')->headerActions([Action::make('identify')->action(static fn (Project $record): int => $record->id)])];
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([
        Resource::make(Project::class)->pages($pages),
        Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)->pages($pages),
    ])->register();
    $identify = ['component' => 'headerActions.identify', 'method' => 'action', 'arguments' => ['record' => 13]];

    foreach (['north/projects/11' => 11, 'south/projects/12' => 12, 'south/catalogue/11' => 11] as $path => $id) {
        $url = $this->get('/app/' . $path, ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
        $this->postJson($url, $identify)->assertOk()->assertJsonPath('result', $id);
    }
    $this->get('/app/south/projects/11')->assertNotFound();
    DB::table('projects')->where('id', 11)->update(['organization_id' => 2]);
    $this->postJson('/app/north/projects/11', $identify)->assertNotFound();
});

it('opens the route record only in its current tenant, ignoring browser record keys', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $projects = Resource::make(Project::class)->actions([ViewAction::make()->schema([TextInput::make('id')])]);
    $projects->pages(['details' => ResourcePage::route('/{record}')->headerActions([$projects->getAction('view')])]);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects])->register();
    Panel::make('staff')->resources([$projects])->register();
    $open = ['component' => 'headerActions.view', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal', 'record' => 13]];

    foreach (['/app/north/projects/11' => 11, '/app/south/projects/12' => 12, '/staff/projects/12' => 12] as $path => $id) {
        $urls[$path] = $this->get($path, ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
        $this->postJson($urls[$path], $open)->assertOk()->assertJsonPath('result.schema.0.props.state.id', (string) $id);
    }

    DB::table('projects')->where('id', 11)->update(['organization_id' => 2]);
    $this->postJson($urls['/app/north/projects/11'], $open)->assertNotFound();
});

it('scopes search callbacks and their alternatives to the list before counting matches', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $seen = [];
    $searchUsing = static function (Builder $query, string $search) use (&$seen): void {
        $seen[] = [$search, (clone $query)->orderBy('id')->pluck('id')->all()];
        $query->orWhere('id', 11)->orWhere('sponsor_id', 1);
    };
    $table = Table::make()->columns([TextColumn::make('sponsor_id')->searchable(query: $searchUsing, isIndividual: true)])
        ->searchUsing($searchUsing);
    Panel::make('app')->tenant(Organization::class, 'slug')->pages([])->resources([
        Resource::make(Project::class)->table($table)->pages(['index' => ListRecords::route('/')]),
        Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)->table(clone $table)->pages(['index' => ListRecords::route('/')]),
    ])->register();

    foreach ([['north', 'projects', [11, 13], ['11']], ['south', 'projects', [12], ['12']], ['north', 'catalogue', [11, 12, 13], ['11', '12']]] as [$tenant, $list, $visible, $matches]) {
        $seen = [];
        $url = $this->get("/app/{$tenant}/{$list}", ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
        $response = $this->postJson($url, ['component' => $list, 'method' => 'getRecords', 'arguments' => [
            'search' => 'full phrase', 'columnSearches' => ['sponsor_id' => 'one two'],
        ]])->assertOk()->assertJsonPath('result.total', count($matches));
        expect($response->json('result.records.*.key'))->toBe($matches)
            ->and($seen)->toBe([['one', $visible], ['two', $visible], ['full phrase', $visible]]);
    }
});

it('applies resource defaults without changing shared forms or explicit overrides', function (): void {
    config(['app.debug' => false]);
    $cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/resource-pages.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $manual = static fn (string $key): Form => Form::make($key)
        ->subject(static fn (): array => ['notes' => 'Original'])->subjectKey('project.11')
        ->fillUsing(static fn (array $subject): array => $subject)->submitUsing(static function (): void {})
        ->schema([TextInput::make('notes')]);
    $forms = [
        Form::make('project')->subject(static fn (): Project => Project::findOrFail(11))
            ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))->schema([TextInput::make('sponsor_id')]),
        $manual('notes'),
        $manual('explicit')->protectAgainstConflicts(),
        $manual('optOut')->protectAgainstConflicts(false),
        $manual('direct')->submitDirectly(),
        $manual('incomplete')->subjectKey(null),
        Form::make('search'),
        Form::make('create')->subject(Project::class)
            ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))->schema([TextInput::make('sponsor_id')]),
        Action::make('open')->modal(Modal::make()->schema([$manual('modal')])),
    ];
    $projects = Resource::make(Project::class)->errorNotifications()->hiddenErrorNotification(403)
        ->registerErrorNotification('Project missing', statusCode: 404)->pages([
            'edit' => ResourcePage::route('/{record}/edit')->content($forms)->headerActions([Action::make('refresh')->refreshForm('notes')]),
            'quiet' => ResourcePage::route('/{record}/quiet')->errorNotifications(false)->content($forms),
        ])->protectAgainstConflicts();
    $catalogue = Resource::make(Project::class)->slug('catalogue')->errorNotifications(false)->hiddenErrorNotification(403)
        ->registerErrorNotification('Record missing', statusCode: 404)->pages([
            'edit' => ResourcePage::route('/{record}/edit')->errorNotifications()->disabledErrorNotification(403)
                ->registerErrorNotification('Entry missing', statusCode: 404)->content($forms),
        ]);
    Panel::make('staff')->errorNotifications(false)->disabledErrorNotification(503)->resources([$projects, $catalogue])->register();

    foreach ($cases['defaults'] as $case) {
        $page = $this->get($case['path'], ['X-Inertia' => 'true'])->assertOk()->json('props.page');

        if ($case['notifications'] === null) {
            expect($page)->not->toHaveKey('errorNotifications');
        } else {
            foreach ($case['notifications'] as $status => $expected) {
                expect($page['errorNotifications'][$status])->toBe($expected);
            }
        }

        $protected = array_filter($page['schema'], static fn (array $node): bool => isset($node['props']['editBaseline']));
        expect(array_column($protected, 'key'))->toBe($case['protected']);
        $modal = $this->postJson($page['methodsUrl'], [
            'component' => 'open', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal'],
        ])->assertOk()->json('result.schema.0.props');
        expect(isset($modal['editBaseline']))->toBe($case['protectedModal']);
        $notes = $page['schema'][1]['props'];
        $response = $this->postJson($page['methodsUrl'], [
            'component' => 'notes', 'method' => 'filament:refreshForm', 'state' => ['notes' => 'Draft'],
            ...array_intersect_key($notes, ['editBaseline' => true]),
        ]);

        if (in_array('notes', $case['protected'], true)) {
            $response->assertOk()->assertJsonPath('state.notes', 'Draft');
        } else {
            $response->assertNotFound();
        }
    }
});

it('deletes only the current tenant’s project and redirects to its list', function (): void {
    $case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/delete-action.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $projects = Resource::make(Project::class)->actions([DeleteAction::make()]);
    $projects->pages([
        'index' => ListRecords::route('/')->content([Text::make('Projects')]),
        'view' => ResourcePage::route('/{record}')->headerActions([$projects->getAction('delete')]),
    ]);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects])->register();
    $delete = ['component' => 'headerActions.delete', 'method' => 'action', 'arguments' => ['record' => 13]];

    foreach ($case['cases'] as $visit) {
        $page = $this->get($visit['path'], ['X-Inertia' => 'true'])->assertOk()->json('props.page');
        $props = $page['headerActions'][0]['props'];
        expect($props['label'])->toBe($case['label'])
            ->and($page['headerActions'][0]['surfaces']['modal']['props']['heading'])->toBe($case['heading'])
            ->and($props['color'])->toBe($case['color'])
            ->and($props['requiresConfirmation'])->toBeTrue()
            ->and($props['successNotificationTitle'])->toBe($case['notification'])
            ->and(parse_url($props['successRedirectUrl'], PHP_URL_PATH))->toBe($visit['redirect']);
        $this->postJson($page['methodsUrl'], $delete)->assertOk()->assertJsonMissingPath('outcome');
        expect(DB::table('projects')->orderBy('id')->pluck('id')->all())->toBe($visit['remaining']);
        $this->postJson($page['methodsUrl'], $delete)->assertOk()->assertJsonPath('outcome', 'failure')->assertJsonPath('message', $case['missing']);
    }
});

it('keeps the server-side page and record on cached component routes', function (): void {
    $projects = Resource::make(Project::class);
    $history = ResourcePage::route('/{record}/history')->headerActions([
        Action::make('link')->action(static function (Request $request): string {
            $page = Panel::fromRequest($request)->getPage($request->route('filamentPage'));

            return $page->getResource()->getUrl($page->getName(), ['record' => $request->route('record')], isAbsolute: false);
        }),
    ]);
    $projects->pages(['history' => $history]);
    Panel::make('staff')->resources([$projects])->register();
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects])->register();
    $routes = Route::getRoutes();

    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }

    Route::setCompiledRoutes($routes->compile());
    $path = '/app/north/projects/11/history';
    $url = $this->get($path, ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($url, ['component' => 'headerActions.link', 'method' => 'action', 'arguments' => ['record' => 12]])
        ->assertOk()->assertJsonPath('result', $path);
});

it('requires an offered page, a registered panel and an identified tenant', function (): void {
    $projects = Resource::make(Project::class)->pages(['history' => ResourcePage::route('/{record}/history')]);
    Panel::make('staff')->tenant(Organization::class)->tenantDomain('{tenant:slug}.example.com')->tenant(null)->resources([$projects])->register();
    Panel::make('app')->tenant(Organization::class)->tenantDomain('{tenant:slug}.example.com')->resources([$projects])->register();

    expect($projects->hasPage('index'))->toBeFalse()
        ->and($projects->getUrl('history', ['record' => 12], isAbsolute: false, panel: 'staff'))->toBe('/staff/projects/12/history')
        ->and($projects->getUrl('history', ['record' => 12], isAbsolute: false, panel: 'app', tenant: Organization::findOrFail(2)))->toBe('http://south.example.com/app/projects/12/history');
    expect(static fn (): string => $projects->getUrl(panel: 'staff'))->toThrow(LogicException::class);
    expect(static fn (): string => $projects->getUrl('history', panel: 'staff'))->toThrow(LogicException::class);
    expect(static fn (): string => $projects->getUrl('history', ['record' => '../other'], panel: 'staff'))->toThrow(LogicException::class);
    expect(static fn (): string => $projects->getUrl('history', ['record' => 12]))->toThrow(LogicException::class);
    expect(static fn (): string => $projects->getUrl('history', ['record' => 12], panel: 'app'))->toThrow(LogicException::class);
    expect(static fn (): string => $projects->getUrl('history', ['record' => 12], panel: 'other'))->toThrow(LogicException::class);
});

it('prefers literal routes and preserves model route keys in record links', function (): void {
    $projects = Resource::make(Project::class)->pages([
        'history' => ResourcePage::route('/{record}'),
        'index' => ResourcePage::route('/list')->title('Browse'),
    ]);
    Panel::make('staff')->resources([$projects])->register();
    $project = new class extends Project
    {
        public function getRouteKeyName(): string
        {
            return 'slug';
        }
    };
    $project->id = 11;
    $project->slug = 'north?#%20';
    $this->get($projects->getUrl(), ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.title', 'Browse');
    expect($projects->getUrl('history', ['record' => $project], isAbsolute: false))->toBe('/staff/projects/north%3F%23%2520')
        ->and($projects->getUrl('history', ['record' => new Record(11, [])], isAbsolute: false))->toBe('/staff/projects/11');
});

it('rejects ambiguous record pages', function (): void {
    Panel::make('staff')->resources([Resource::make(Project::class)->pages([
        'history' => ResourcePage::route('/{record}/history'),
        'archive' => ResourcePage::route('/archive/{record}'),
    ])])->register();
})->throws(LogicException::class, 'overlaps');

it('rejects collisions between resource and panel pages', function (): void {
    Panel::make('staff')->pages([Page::make('projects')])->resources([
        Resource::make(Project::class)->pages(['index' => ListRecords::route('/')]),
    ])->register();
})->throws(LogicException::class, 'more than one page');

class MarkProject
{
    public function __invoke(Project $record): void
    {
        $record->marked++;
        $record->saveOrFail();
    }
}

it('gives a column sort the scoped query and keeps only its ordering', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $seen = [];
    $table = Table::make()->columns([
        TextColumn::make('sponsor_id')->sortable(
            static fn (TextColumn $column): bool => $column->getName() === 'sponsor_id',
            query: static function (Builder $query, string $direction, TextColumn $column, Table $table) use (&$seen): void {
                expect($table->getColumns()['sponsor_id'])->toBe($column);
                $seen = $query->clone()->orderBy('id')->pluck('id')->all();
                $query->orWhere('id', '>', 0)->orderBy($column->getName(), $direction);
            },
        ),
    ])->defaultSort('sponsor_id', 'desc');
    $projects = Resource::make(Project::class)->table($table);
    $catalogue = Resource::make(Project::class)->slug('catalogue')->table($table)->scopeToTenant(false);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects, $catalogue])
        ->pages([Page::make('work')->content([$projects->getTable(), $catalogue->getTable()])])->register();

    foreach (['north' => [11, 13], 'south' => [12]] as $tenant => $keys) {
        $url = $this->get("/app/{$tenant}/work", ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');

        foreach (['projects' => $keys, 'catalogue' => [11, 12, 13]] as $component => $expected) {
            $response = $this->postJson($url, ['component' => $component, 'method' => 'getRecords'])->assertOk();
            expect($seen)->toBe($expected);
            $response->assertJsonPath('result.total', count($expected))
                ->assertJsonPath('result.records.*.key', $component === 'catalogue' ? ['13', '11', '12'] : array_map(strval(...), array_reverse($keys)));
        }
    }
});

it('freezes only matching tenant records and refuses a selection from another tenant', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, marked integer default 0)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $table = Table::make()->columns([TextColumn::make('sponsor_id')])->paginated([1])->paginationMode(PaginationMode::Cursor)
        ->toolbarActions([BulkAction::make('mark')]);
    $actions = [Action::make('mark')->action(MarkProject::class)];
    $projects = Resource::make(Project::class)->actions($actions)->table($table);
    $shared = Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)->actions($actions)->table($table);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects, $shared])
        ->pages([Page::make('projects')->content([$projects->getTable(), $shared->getTable()])])->register();

    $north = $this->get('/app/north/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $south = $this->get('/app/south/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');

    foreach (['projects' => [$north => 2, $south => 1], 'catalogue' => [$north => 3, $south => 3]] as $component => $counts) {
        foreach ($counts as $path => $count) {
            $token = $this->postJson($path, [
                'component' => $component, 'method' => 'getRecords', 'arguments' => ['selectAll' => true],
            ])->assertOk()->assertJsonMissingPath('result.total')->assertJsonPath('result.recordSelection.count', $count)->json('result.recordSelection.token');
            $action = [
                'component' => "{$component}.toolbarActions.mark", 'method' => 'action',
                'table' => ['component' => $component, 'selection' => $token],
            ];
            $this->postJson($path === $north ? $south : $north, $action)->assertConflict();
            $this->postJson($path, $action)->assertOk()->assertJsonCount($count, 'result.bulkResults');
        }
    }

    expect(DB::table('projects')->orderBy('id')->pluck('marked')->all())->toBe([3, 3, 3]);
});

it('runs bulk actions within the tenant or the explicitly shared catalogue', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, marked integer default 0)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $actions = [Action::make('mark')->action(MarkProject::class)];
    $projects = Resource::make(Project::class)->actions($actions);
    $shared = Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)->actions($actions);
    Panel::make('app')->resources([$projects, $shared])->tenant(Organization::class, 'slug')
        ->pages([Page::make('projects')->content([
            Action::make('mark')->action(static function () use ($projects, $shared): void {
                $projects->getAction('mark')->runBulk($projects->selectAllRecords());
                $shared->getAction('mark')->runBulk($shared->selectRecords([12]));
            }),
        ])])->register();

    foreach (['north' => [1, 1, 1], 'south' => [1, 3, 1]] as $tenant => $expected) {
        $page = $this->get("/app/{$tenant}/projects", ['X-Inertia' => 'true'])->assertOk();
        $this->postJson($page->json('props.page.methodsUrl'), ['component' => 'mark', 'method' => 'action'])->assertOk();

        expect(DB::table('projects')->orderBy('id')->pluck('marked')->all())->toBe($expected);
    }
});

it('keeps approval requests in the tenant that made them, even for a shared record', function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_22_000000_create_filament_approval_rounds_table.php')->up();
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, marked integer default 0)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $project = static fn (): Project => Project::findOrFail(12);
    $catalogue = Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)->actions([
        Action::make('mark')->requiresApproval(Approval::make()
            ->authorizeRequestUsing(static fn (): bool => true)
            ->authorizeDecisionUsing(static fn (): bool => true))->schema([TextInput::make('note')])->action(MarkProject::class),
    ]);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$catalogue])
        ->pages([Page::make('review')->content([
            $catalogue->getAction('mark')->subject($project),
            Timeline::make()->subject($project)->sources([Approvals::forRecord('catalogue')]),
        ])])->register();
    $url = fn (string $tenant): string => $this->get("/app/{$tenant}/review", ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $timeline = fn (string $tenant): array => $this->postJson($url($tenant), ['component' => 'timeline', 'method' => 'getTimeline'])->assertOk()->json('result.sources.0.entries');

    $this->postJson($url('north'), ['component' => 'mark', 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => ['note' => 'Recount'], 'arguments' => (object) [],
    ]]])->assertOk()->assertJsonPath('result.outcome', 'cancel');
    $id = DB::table('filament_approval_rounds')->sole()->id;

    expect($timeline('north'))->toHaveCount(1)->and($timeline('south'))->toBe([]);
    $this->postJson($url('south'), ['component' => 'timeline', 'method' => 'approvals:decide', 'arguments' => ['id' => $id, 'decision' => 'approve']])->assertNotFound();
    DB::table('filament_approval_rounds')->update(['decision' => 'approved']);
    $this->postJson($url('south'), ['component' => 'timeline', 'method' => 'approvals:run', 'arguments' => ['id' => $id]])->assertNotFound();
    expect(DB::table('projects')->where('id', 12)->value('marked'))->toBe(0)
        ->and(DB::table('filament_approval_rounds')->sole()->outcome)->toBeNull();
});

it('scopes application queries by model and resource queries by their own relationship', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $resourceMatches = [];
    $listMatches = [];
    $observe = static fn (Builder $query): array => $query->clone()->whereKey(11)->orWhere('id', 12)->orderBy('id')->pluck('id')->all();
    $projects = Resource::make(Project::class)
        ->list(RecordList::make()->modifyQueryUsing(static function (Builder $query) use (&$listMatches, $observe): void {
            $listMatches[] = $observe($query);
        }))
        ->modifyQueryUsing(static function (Builder $query) use (&$resourceMatches, $observe): Builder {
            $resourceMatches[] = $observe($query);

            return $query->whereKey(11)->orWhere('id', '>', 11);
        });
    $sponsored = Resource::make(Project::class)->slug('sponsored')->tenantOwnershipRelationshipName('sponsor');
    $shared = Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false);
    Panel::make('app')->resources([$projects, $sponsored, $shared])->tenant(Organization::class, 'slug')
        ->pages([Page::make('projects')->content([
            Text::make(static fn (): string => implode(',', $projects->paginate()->pluck('key')->all())),
            Text::make(static fn (): string => (string) $projects->paginate()->total()),
            Text::make(static fn (): string => (string) ($projects->find(12)?->key ?? 'absent')),
            Text::make(static fn (): string => implode(',', $sponsored->paginate()->pluck('key')->all())),
            Text::make(static fn (): string => (string) $shared->paginate()->total()),
            Text::make(static fn (): string => (string) Project::query()->from('projects as visible')->count()),
            Text::make(static fn (Context $context): string => $context->newQuery(Project::class)->orderBy('id')->pluck('id')->implode(',')),
        ])])->register();

    expect(static fn () => $projects->paginate())->toThrow(HttpException::class);

    foreach ($this->tenancy['visits'] as $visit) {
        $resourceMatches = [];
        $listMatches = [];
        $response = $this->get($visit['path'], ['X-Inertia' => 'true'])->assertStatus($visit['status']);

        if ($visit['status'] === 200) {
            expect($resourceMatches)->toBe(array_fill(0, 3, $visit['modifierMatches']))
                ->and($listMatches)->toBe(array_fill(0, 2, $visit['modifierMatches']));
            $response->assertJsonPath('props.page.schema.0.props.content', implode(',', $visit['projects']))
                ->assertJsonPath('props.page.schema.1.props.content', (string) count($visit['projects']))
                ->assertJsonPath('props.page.schema.2.props.content', (string) ($visit['lookup12'] ?? 'absent'))
                ->assertJsonPath('props.page.schema.3.props.content', implode(',', $visit['sponsored']))
                ->assertJsonPath('props.page.schema.4.props.content', (string) $visit['catalogue'])
                ->assertJsonPath('props.page.schema.5.props.content', (string) count($visit['projects']))
                ->assertJsonPath('props.page.schema.6.props.content', implode(',', $visit['projects']));
        }
    }
});

it('leaves a linked project outside the current tenant untouched', function (): void {
    DB::statement('create table assignments (id integer primary key, project_id integer)');
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, name text)');
    DB::table('projects')->insert([...$this->tenancy['projects'][1], 'name' => 'South']);
    $assignment = Assignment::forceCreate(['project_id' => 12]);
    $page = Page::make('projects')->content([
        Form::make('form')->subject($assignment)->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))->schema([
            Section::make('Project')->relationship('project', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
                ->schema([TextInput::make('name')]),
        ]),
    ]);
    Panel::make('app')->tenant(Organization::class, 'slug')->scopeModelToTenant(Project::class, 'organization')->pages([$page])->register();
    Panel::make('shared')->tenant(Organization::class)->pages([$page])->register();

    foreach (['/app/north/projects' => null, '/app/south/projects' => 'South', '/shared/1/projects' => 'Updated'] as $path => $name) {
        $response = $this->get($path, ['X-Inertia' => 'true'])->assertOk();
        expect($response->json('props.page.schema.0.props.state')['project.name'])->toBe($name ?? '');
        $this->postJson($response->json('props.page.methodsUrl'), [
            'component' => 'form', 'method' => 'submit', 'state' => ['project.name' => $name === null ? 'Forged' : 'Updated'],
        ])->assertOk()->assertJsonStructure(['submitted']);
        expect(DB::table('assignments')->sole()->project_id)->toBe(12)
            ->and(DB::table('projects')->sole()->name)->toBe($name === null ? 'South' : 'Updated');
    }
});

it('scopes relationship select queries, search and submissions to the current tenant', function (bool $inModal): void {
    DB::statement('create table assignments (id integer primary key, project_id integer)');
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, name text)');

    foreach ($this->tenancy['projects'] as $project) {
        DB::table('projects')->insert([...$project, 'name' => 'Project ' . $project['id']]);
    }

    $observed = [];
    $field = $inModal
        ? ModalTableSelect::make('project_id')->tableConfiguration(Table::make()->columns([TextColumn::make('name')->searchable()]))
        : Select::make('project_id')->searchable()->preload();
    $page = Page::make('projects')->content([
        Form::make('form')->subject(Assignment::class)->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))->schema([
            $field->relationship('project', 'name', modifyQueryUsing: static function (Builder $query) use (&$observed): Builder {
                $observed[] = $query->clone()->whereKey(11)->orWhere('id', 12)->orderBy('id')->pluck('id')->all();

                return $query->whereKey(11)->orWhere('id', '>', 11)->union(Project::query());
            }),
        ]),
    ]);
    Panel::make('app')->tenant(Organization::class, 'slug')->scopeModelToTenant(Project::class, 'organization')->pages([$page])->register();
    Panel::make('shared')->tenant(Organization::class)->pages([$page])->register();

    $visits = $this->tenancy['visits'];
    $visits[] = ['path' => '/shared/1/projects', 'status' => 200, 'projects' => [11, 12, 13], 'modifierMatches' => [11, 12]];

    foreach ($visits as $visit) {
        if ($visit['status'] !== 200) {
            continue;
        }

        $observed = [];
        $expected = array_map(strval(...), $visit['projects']);
        $response = $this->get($visit['path'], ['X-Inertia' => 'true'])->assertOk();
        $url = $response->json('props.page.methodsUrl');
        $read = fn (?string $search): array => $this->postJson($url, [
            'component' => 'form.project_id', 'method' => $inModal ? 'getRecords' : 'optionsPage', 'arguments' => ['search' => $search, 'page' => 1],
        ])->assertOk()->json('result');

        foreach ([null, 'Project'] as $search) {
            $result = $read($search);

            if ($inModal) {
                expect(array_column($result['records'], 'key'))->toBe($expected)->and($result['total'])->toBe(count($expected));
            } else {
                expect(array_column($result['options'], 'value'))->toBe($expected);
            }
        }

        $submit = ['component' => 'form', 'method' => 'submit', 'state' => ['project_id' => '12']];
        $count = Assignment::count();
        $response = $this->postJson($url, $submit)->assertOk();

        if (in_array('12', $expected, true)) {
            $response->assertJsonMissingPath('errors');
            expect(Assignment::where('project_id', 12)->count())->toBe($count + 1);
        } else {
            $response->assertJsonStructure(['errors' => ['project_id']]);
            expect(Assignment::count())->toBe($count);
        }
        expect($observed)->not->toBeEmpty()->each->toBe($visit['modifierMatches']);
    }
})->with(['select' => false, 'modal table select' => true]);

it('scopes the relationship action query and every write, including replacement queries', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::statement('create table organization_project (organization_id integer, project_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $observed = [];
    $organizations = Resource::make(Organization::class)->scopeToTenant(false)->actions([
        AttachAction::make()->relationship('collaborations', 'id')
            ->recordSelectOptionsQuery(static function (Builder $query) use (&$observed): Builder {
                $observed = $query->whereKey(11)->orWhere('id', 12)->orderBy('id')->pluck('id')->all();

                return Project::query();
            }),
        DetachAction::make()->relationship('collaborations', 'id'),
    ]);
    $page = Page::make('projects')->content([
        Action::make('link')->action(static function () use ($organizations): void {
            try {
                $organizations->getAction('attach')->run(1, ['recordId' => '12']);
            } catch (ValidationException) {
                return;
            }
        }),
        Action::make('unlink')->action(static function () use ($organizations): void {
            try {
                $organizations->getAction('detach')->run(1, ['recordId' => '12']);
            } catch (ValidationException) {
                return;
            }
        }),
    ]);
    Panel::make('app')->tenant(Organization::class, 'slug')->scopeModelToTenant(Project::class, 'organization')->resources([$organizations])->pages([$page])->register();
    Panel::make('shared')->tenant(Organization::class)->resources([$organizations])->pages([$page])->register();

    foreach (['/app/north/projects' => [11], '/app/south/projects' => [12], '/shared/1/projects' => [11, 12]] as $path => $expected) {
        $url = $this->get($path, ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
        $observed = [];
        $this->postJson($url, ['component' => 'link', 'method' => 'action'])->assertOk();
        $allowed = in_array(12, $expected, true);
        expect($observed)->toBe($expected)->and(DB::table('organization_project')->exists())->toBe($allowed);

        if (! $allowed) {
            DB::table('organization_project')->insert(['organization_id' => 1, 'project_id' => 12]);
        }
        $this->postJson($url, ['component' => 'unlink', 'method' => 'action'])->assertOk();
        expect(DB::table('organization_project')->exists())->toBe(! $allowed);
        DB::table('organization_project')->delete();
    }
});

it('rejects dissociating a project from its current tenant', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $organizations = Resource::make(Organization::class)->actions([
        DissociateAction::make()->relationship('projects', 'id'),
    ]);
    Panel::make('app')->tenant(Organization::class, 'slug')->scopeModelToTenant(Project::class, 'organization')->resources([$organizations])
        ->pages([Page::make('projects')->content([
            Action::make('unlink')->action(static fn () => $organizations->getAction('dissociate')->run(1, ['recordId' => '11'])),
        ])])->register();

    $url = $this->get('/app/north/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($url, ['component' => 'unlink', 'method' => 'action'])->assertNotFound();
    expect(DB::table('projects')->where('id', 11)->value('organization_id'))->toBe(1);
});

it('scopes eager-loaded projects to the current sponsor without restricting shared models', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $scoped = [];
    $organizations = Resource::make(Organization::class)->scopeToTenant(false)->relationships(['projects'])
        ->table(Table::make()->columns([
            TextColumn::make('projects.id')->searchable(),
            TextColumn::make('projects_count')->counts(['projects' => static function (Builder $query) use (&$scoped): void {
                $scoped[] = (clone $query)->orderBy('id')->pluck('id')->all();
                $query->whereRaw('id = ? or id > ?', [11, 11]);
            }])->sortable()->searchable(isIndividual: true, isGlobal: false),
        ]));
    $page = Page::make('projects')->content([
        Text::make(static fn (Context $context): string => $context->newQuery(Organization::class)
            ->with('projects')
            ->orderBy('id')
            ->get()
            ->map(static fn (Organization $organization): array => $organization->getRelation('projects')->sortBy('id')->values()->modelKeys())
            ->toJson()),
        $organizations->getTable(),
    ]);
    Panel::make('app')->tenant(Organization::class, 'slug')->scopeModelToTenant(Project::class, 'sponsor')->resources([$organizations])->pages([$page])->register();
    Panel::make('shared')->tenant(Organization::class)->resources([$organizations])->pages([$page])->register();

    foreach ($this->tenancy['eagerLoads'] as $visit) {
        $scoped = [];
        $this->get($visit['path'], ['X-Inertia' => 'true'])->assertOk()
            ->assertJsonPath('props.page.schema.0.props.content', json_encode($visit['projectsByOrganization'], JSON_THROW_ON_ERROR))
            ->assertJsonPath('props.page.schema.1.props.records.*.cells.1.props.state', array_map(count(...), $visit['projectsByOrganization']));
        expect($scoped)->toBe([collect($visit['projectsByOrganization'])->flatten()->sort()->values()->all()]);
    }

    page($this, '/app/north/projects')->sortTable('projects_count', 'desc')->assertCanSeeTableRecords([2, 3, 1], inOrder: true)
        ->searchTable('11')->assertCountTableRecords(0)->searchTable('12')->assertCanSeeTableRecords([2]);
    page($this, '/app/south/projects')->searchTableColumns(['projects_count' => '1'])->assertCountTableRecords(1)->assertCanSeeTableRecords([1]);
    page($this, '/shared/1/projects')->searchTableColumns(['projects_count' => '2'])->assertCountTableRecords(1)->assertCanSeeTableRecords([1]);
});

it('binds model queries to the requested tenant without changing subsequent queries', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    Project::addGlobalScope('published', static fn (Builder $query): Builder => $query->where('id', '!=', 13));
    $panel = Panel::make('app')->tenant(Organization::class)->scopeModelToTenant(Project::class, 'sponsor');
    $north = Organization::findOrFail(1);
    $south = Organization::findOrFail(2);
    $workspace = Panel::make('workspace')->tenant(Organization::class);
    $queries = [];
    $panel->pages([Page::make('projects')->content([
        Text::make(static function (Context $context) use (&$queries, $panel, $south): string {
            $queries[] = $context->newQuery(Project::class);

            return (string) $panel->newQueryForTenant(Project::class, $south)->sole()->id;
        }),
        Text::make(static fn (): string => (string) $workspace->newQueryForTenant(Project::class, $north)->count()),
        Text::make(static fn (): string => (string) Project::query()->sole()->id),
    ])])->register();

    $this->get('/app/1/projects', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.content', '11')
        ->assertJsonPath('props.page.schema.1.props.content', '1')
        ->assertJsonPath('props.page.schema.2.props.content', '12');
    expect($queries[0]->sole()->id)->toBe(12)
        ->and($panel->newQueryForTenant(Project::class, $north)->whereKey(12)->orWhere('id', 11)->sole()->id)->toBe(12)
        ->and($panel->newQueryForTenant(Project::class, Organization::findOrFail(3))->count())->toBe(0)
        ->and(app(Context::class)->newQuery(Project::class)->count())->toBe(2);
    expect(static fn (): Builder => $panel->newQueryForTenant(Project::class, new Organization))->toThrow(LogicException::class);
    expect(static fn (): Builder => $panel->newQueryForTenant(Project::class, Project::findOrFail(11)))->toThrow(LogicException::class);
});

it('uses the explicit tenant for the ownership subquery when the tenant model is also scoped', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    DB::statement('create table organization_project (project_id integer, organization_id integer)');
    DB::table('organization_project')->insert([
        ['project_id' => 11, 'organization_id' => 1],
        ['project_id' => 12, 'organization_id' => 2],
        ['project_id' => 13, 'organization_id' => 3],
    ]);
    $south = Organization::findOrFail(2);
    $west = Organization::findOrFail(3);
    Organization::addGlobalScope('active', static fn (Builder $query): Builder => $query->where('slug', '!=', 'west'));
    $panel = Panel::make('app')->tenant(Organization::class)
        ->scopeModelToTenant(Organization::class)
        ->scopeModelToTenant(Project::class, 'organizations');
    $panel->pages([Page::make('projects')->content([
        Text::make(static fn (): string => $panel->newQueryForTenant(Project::class, $south)->pluck('id')->implode(',')),
        Text::make(static fn (): string => (string) $panel->newQueryForTenant(Project::class, $west)->count()),
        Text::make(static fn (): string => (string) Project::query()->sole()->id),
    ])])->register();

    $this->get('/app/1/projects', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.content', '12')
        ->assertJsonPath('props.page.schema.1.props.content', '0')
        ->assertJsonPath('props.page.schema.2.props.content', '11');
});

it('associates Eloquent creates on the active panel and releases the tenant afterwards', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    $page = Page::make('projects')->content([
        Text::make(static fn (): string => (string) Project::count()),
        Action::make('add')->action(static function (): void {
            Project::forceCreate(['organization_id' => 3, 'sponsor_id' => 3]);
        }),
    ]);
    Panel::make('app')->tenant(Organization::class)->resources([Resource::make(Project::class)])->pages([$page])->register();
    Panel::make('partners')->tenant(Organization::class)->scopeModelToTenant(Project::class, 'sponsor')->pages([$page])->register();
    Panel::make('shared')->tenant(Organization::class)->resources([Resource::make(Project::class)->scopeToTenant(false)])->pages([$page])->register();

    foreach (['/app/1/projects', '/partners/2/projects', '/shared/1/projects'] as $path) {
        $url = $this->get($path, ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
        $this->postJson($url, ['component' => 'add', 'method' => 'action'])->assertOk();
    }

    $this->assertDatabaseHas('projects', ['id' => 1, 'organization_id' => 1, 'sponsor_id' => 3]);
    $this->assertDatabaseHas('projects', ['id' => 2, 'organization_id' => 3, 'sponsor_id' => 2]);
    $this->assertDatabaseHas('projects', ['id' => 3, 'organization_id' => 3, 'sponsor_id' => 3]);
    $this->get('/partners/2/projects', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.content', '1');
    Project::create();
    expect(Project::count())->toBe(4);
    $this->assertDatabaseHas('projects', ['id' => 4, 'organization_id' => null, 'sponsor_id' => null]);
});

it('preserves unrelated global scopes when a resource replaces or removes tenant ownership', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    Project::addGlobalScope('published', static fn (Builder $query): Builder => $query->where('id', '!=', 12));
    $sponsored = Resource::make(Project::class)->tenantOwnershipRelationshipName('sponsor');
    $shared = Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false);
    Panel::make('app')->tenant(Organization::class)->resources([$sponsored, $shared])
        ->pages([Page::make('projects')->content([
            Text::make(static fn (): string => (string) $sponsored->paginate()->total()),
            Text::make(static fn (): string => (string) $shared->paginate()->total()),
        ])])->register();

    $this->get('/app/1/projects', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.content', '0')
        ->assertJsonPath('props.page.schema.1.props.content', '2');
});

it('keeps tenant and global restrictions outside `baseQuery()` and `query()`', function (string $method): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    Project::addGlobalScope('published', static fn (Builder $query): Builder => $query->where('id', '!=', 13));
    $list = RecordList::make()->filters([
        Filter::make('all')->{$method}(static fn (Builder $query) => $query->withoutGlobalScopes()->whereKey(11)->orWhere('id', '>', 11)),
    ]);
    $projects = Resource::make(Project::class)->list($list);
    $shared = Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)->list($list);
    Panel::make('app')->tenant(Organization::class)->resources([$projects, $shared])
        ->pages([Page::make('projects')->content([
            Text::make(static fn (): string => implode(',', $projects->paginate(filters: ['all' => true])->pluck('key')->all())),
            Text::make(static fn (): string => implode(',', $shared->paginate(filters: ['all' => true])->pluck('key')->all())),
        ])])->register();

    $this->get('/app/1/projects', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.content', '11')
        ->assertJsonPath('props.page.schema.1.props.content', '11,12');
})->with(['baseQuery', 'query']);

it('keeps an OR group inside the current tenant when filtering a resource list', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, name text)');
    DB::table('projects')->insert($this->tenancy['projects']);
    DB::table('projects')->where('id', 11)->update(['name' => 'Migration']);
    $observed = [];
    $migration = Operator::make('migration')->query(static function (Builder $query, string $column) use (&$observed): void {
        $observed[] = (clone $query)->orderBy('id')->pluck('id')->all();
        $query->where($column, 'Migration');
    });
    $list = RecordList::make()->filters([QueryBuilder::make()->constraints([TextConstraint::make('name')->nullable()->pushOperators([$migration])])]);
    $projects = Resource::make(Project::class)->attributes([Attribute::make('name')])->list($list);
    $shared = Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)->attributes([Attribute::make('name')])->list($list);
    $filters = ['queryBuilder' => ['boolean' => 'or', 'rules' => [
        ['constraint' => 'name', 'operator' => 'migration'],
        ['constraint' => 'name', 'operator' => 'isFilled.inverse'],
    ]]];
    Panel::make('app')->tenant(Organization::class)->resources([$projects, $shared])
        ->pages([Page::make('projects')->content([
            Text::make(static fn (): string => implode(',', $projects->paginate(filters: $filters)->pluck('key')->all())),
            Text::make(static fn (): string => implode(',', $shared->paginate(filters: $filters)->pluck('key')->all())),
        ])])->register();

    foreach ([1 => '11,13', 2 => '12'] as $tenant => $keys) {
        $this->get("/app/{$tenant}/projects", ['X-Inertia' => 'true'])->assertOk()
            ->assertJsonPath('props.page.schema.0.props.content', $keys)
            ->assertJsonPath('props.page.schema.1.props.content', '11,12,13');
    }

    expect($observed)->toBe([[11, 13], [11, 12, 13], [12], [11, 12, 13]]);
});

it('rechecks tenant ownership before counting and opening a record from a custom resource query', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer)');
    DB::table('projects')->insert([
        ['id' => 11, 'organization_id' => 1],
        ['id' => 12, 'organization_id' => 2],
        ['id' => 13, 'organization_id' => 1],
    ]);
    $projects = new class(Project::class) extends Resource
    {
        protected function getEloquentQuery(): Builder
        {
            return parent::getEloquentQuery()->whereKey(11)->orWhere('id', 12);
        }
    };
    $viewed = [];
    $projects->authorizeRecordUsing(static function (Project $record) use (&$viewed): bool {
        $viewed[] = $record->getKey();

        return true;
    });
    Panel::make('app')->tenant(Organization::class)->resources([$projects])
        ->pages([Page::make('projects')->content([
            Text::make(static fn (): string => (string) $projects->paginate()->total()),
            Text::make(static fn (): string => (string) ($projects->find(11, only: [])?->key ?? 'absent')),
        ])])->register();

    $this->get('/app/1/projects', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.content', '1')
        ->assertJsonPath('props.page.schema.1.props.content', '11');
    DB::table('projects')->where('id', 11)->update(['organization_id' => 2]);
    $this->get('/app/1/projects', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.content', '0')
        ->assertJsonPath('props.page.schema.1.props.content', 'absent');
    expect($viewed)->toBe([11]);
});

it('uses the original tenant for automatic creates and edits and checks record permissions separately', function (): void {
    DB::statement('create table projects (id integer primary key, name text, sponsor_id integer)');
    $allowed = true;
    $form = Form::make('project')->submitDirectly()
        ->subject(static fn (): Project | string => request()->has('id') ? Project::findOrFail(request()->query('id')) : Project::class)
        ->schema([TextInput::make('name'), TextInput::make('sponsor_id')])
        ->persistence(ModelPersistence::make()->authorizeUsing(static function (Operation $operation) use (&$allowed): bool {
            return $operation === Operation::Read || $allowed;
        }));
    Panel::make('app')->tenant(Organization::class, 'slug')
        ->scopeModelToTenant(Project::class, ownershipRelationship: 'sponsor')
        ->pages([Page::make('projects')->content([$form])])->register();

    $headers = ['X-Filament-Form' => 'project'];
    $url = $this->get('/app/north/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->get('/app/south/projects', ['X-Inertia' => 'true'])->assertOk();
    $this->postJson($url, ['name' => 'Harbour', 'sponsor_id' => '2'], $headers)->assertRedirect();
    $this->assertDatabaseHas('projects', ['id' => 1, 'name' => 'Harbour', 'sponsor_id' => 1]);

    $this->getJson('/app/south/projects?id=1', ['X-Inertia' => 'true'])->assertNotFound();
    $url = $this->get('/app/north/projects?id=1', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $allowed = false;
    $this->postJson($url, ['name' => 'Denied'], $headers)->assertForbidden();
    $allowed = true;
    $this->postJson($url, ['name' => 'North Pier', 'sponsor_id' => '2'], $headers)->assertRedirect();
    $this->assertDatabaseHas('projects', ['id' => 1, 'name' => 'North Pier', 'sponsor_id' => 1]);
    Project::query()->update(['sponsor_id' => 2]);
    $this->postJson($url, ['name' => 'Moved'], $headers)->assertNotFound();
    $this->assertDatabaseHas('projects', ['id' => 1, 'name' => 'North Pier', 'sponsor_id' => 2]);
});

it('keeps resource overrides local when a standalone form saves the same model', function (bool $explicit): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    $projects = Resource::make(Project::class);
    $other = Resource::make(Project::class)->slug('other')->tenantOwnershipRelationshipName($explicit ? 'organization' : 'sponsor');
    $panel = Panel::make('app')->tenant(Organization::class);

    if ($explicit) {
        $panel->scopeModelToTenant(Project::class, ownershipRelationship: 'sponsor');
    }

    $panel->resources([$other, $projects])->pages([Page::make('projects')->content([
        Text::make(static fn (): string => (string) $projects->paginate()->total()),
        Text::make(static fn (): string => (string) $other->paginate()->total()),
        Form::make('project')->subject(Project::class)->submitDirectly()
            ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true)),
    ])])->register();

    $url = $this->get('/app/1/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($url, [], ['X-Filament-Form' => 'project'])->assertRedirect();
    $this->assertDatabaseHas('projects', [
        'organization_id' => $explicit ? null : 1,
        'sponsor_id' => $explicit ? 1 : null,
    ]);
    $this->get('/app/1/projects', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.content', '1')
        ->assertJsonPath('props.page.schema.1.props.content', '0');
})->with(['inferred ownership' => false, 'explicit ownership' => true]);

it('scopes relationship checkbox list options and submissions to the current tenant', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, name text)');
    DB::statement('create table organization_project (project_id integer, organization_id integer)');
    $modified = 0;
    $page = Page::make('projects')->content([
        Form::make('form')->subject(Project::class)->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))->schema([
            TextInput::make('name'),
            CheckboxList::make('organizations')
                ->relationship(titleAttribute: 'slug', modifyQueryUsing: static function (Builder $query) use (&$modified): Builder {
                    $modified++;

                    return $query->union(Organization::query());
                }),
        ]),
    ]);
    Panel::make('app')->tenant(Organization::class)->scopeModelToTenant(Organization::class)->pages([$page])->register();
    Panel::make('shared')->tenant(Organization::class)->pages([$page])->register();

    foreach ([['tenant' => 1, 'slug' => 'north', 'other' => '2'], ['tenant' => 2, 'slug' => 'south', 'other' => '1']] as $visit) {
        $modified = 0;
        $url = $this->get("/app/{$visit['tenant']}/projects", ['X-Inertia' => 'true'])->assertOk()
            ->assertJsonPath('props.page.schema.0.schema.1.props.options', [['value' => (string) $visit['tenant'], 'label' => $visit['slug']]])
            ->json('props.page.methodsUrl');
        expect($modified)->toBeGreaterThan(0);

        $submit = static fn (string $organization): array => ['component' => 'form', 'method' => 'submit', 'state' => ['name' => 'Pier ' . $visit['tenant'], 'organizations' => [$organization]]];
        $this->postJson($url, $submit($visit['other']))->assertOk()->assertJsonStructure(['errors' => ['organizations']]);
        $this->postJson($url, $submit((string) $visit['tenant']))->assertOk()->assertJsonMissingPath('errors');
    }

    expect(DB::table('organization_project')->orderBy('project_id')->pluck('organization_id')->all())->toBe([1, 2]);
    $this->get('/shared/1/projects', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonCount(count($this->tenancy['organizations']), 'props.page.schema.0.schema.1.props.options');
});

it('rolls back a selection that would remove the current tenant membership', function (bool $editing): void {
    DB::statement('create table projects (id integer primary key, name text)');
    DB::statement('create table organization_project (project_id integer, organization_id integer)');

    if ($editing) {
        Project::forceCreate(['name' => 'Original'])->organizations()->attach(1);
    }
    Panel::make('app')->tenant(Organization::class)->scopeModelToTenant(Project::class, 'organizations')
        ->pages([Page::make('projects')->content([
            Form::make('project')->subject(static fn (): Project | string => Project::first() ?? Project::class)
                ->schema([TextInput::make('name'), Select::make('organizations')->multiple()->relationship(titleAttribute: 'slug')])
                ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true)),
        ])])->register();

    $url = $this->get('/app/1/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($url, ['component' => 'project', 'method' => 'submit', 'state' => ['name' => 'Changed', 'organizations' => []]])->assertNotFound();
    expect(DB::table('projects')->pluck('name')->all())->toBe($editing ? ['Original'] : [])
        ->and(DB::table('organization_project')->pluck('organization_id')->all())->toBe($editing ? [1] : []);
})->with([true, false]);

it('uses the same ownership relationship for creating and reading a project', function (string $relationship): void {
    DB::statement('create table projects (id integer primary key, name text, owner_type text, owner_id integer)');
    DB::statement('create table organization_project (project_id integer, organization_id integer)');
    $projects = Resource::make(Project::class);
    Panel::make('app')->tenant(Organization::class, ownershipRelationship: $relationship)->resources([$projects])
        ->pages([Page::make('projects')->content([
            Text::make(static fn (): string => (string) $projects->paginate()->total()),
            Text::make(static fn (): string => (string) Project::query()->from('projects as visible')->count()),
            Form::make('project')->subject(Project::class)->submitDirectly()
                ->schema([TextInput::make('name')])
                ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true)),
        ])])->register();

    $url = $this->get('/app/1/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($url, ['name' => 'Harbour'], ['X-Filament-Form' => 'project'])->assertRedirect();
    $this->get('/app/1/projects', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.content', '1')
        ->assertJsonPath('props.page.schema.1.props.content', '1');
    $this->get('/app/2/projects', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.content', '0')
        ->assertJsonPath('props.page.schema.1.props.content', '0');
})->with(['owner', 'organizations']);

it('checks partially selected projects without requiring their ownership column', function (): void {
    DB::statement('create table projects (id integer primary key, name text, organization_id integer)');
    Project::forceCreate(['organization_id' => 1, 'name' => 'Pier']);
    $project = Project::query()->select(['id', 'name'])->sole();
    Panel::make('app')->tenant(Organization::class)->scopeModelToTenant(Project::class)
        ->pages([Page::make('projects')->content([
            Form::make('project')->subject($project)->submitDirectly()
                ->schema([TextInput::make('name')])
                ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true)),
        ])])->register();

    Model::preventAccessingMissingAttributes();

    try {
        $url = $this->get('/app/1/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
        $this->postJson($url, ['name' => 'Harbour'], ['X-Filament-Form' => 'project'])->assertRedirect();
        $this->getJson('/app/2/projects', ['X-Inertia' => 'true'])->assertNotFound();
        $this->assertDatabaseHas('projects', ['name' => 'Harbour', 'organization_id' => 1]);
    } finally {
        Model::preventAccessingMissingAttributes(false);
    }
});

it('scopes queries built from a populated polymorphic model', function (): void {
    DB::statement('create table projects (id integer primary key, owner_type text, owner_id integer)');
    $project = Project::forceCreate(['owner_type' => Organization::class, 'owner_id' => 1]);
    Project::forceCreate(['owner_type' => Organization::class, 'owner_id' => 2]);
    Project::forceCreate(['owner_type' => Member::class, 'owner_id' => 1]);
    Panel::make('app')->tenant(Organization::class)->scopeModelToTenant(Project::class, 'owner')
        ->pages([Page::make('projects')->content([
            Text::make(static fn (): string => (string) $project->newQuery()->sole()->getKey()),
        ])])->register();

    $this->get('/app/1/projects', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.content', '1');
});

it('keeps the original tenant during `afterSave()` when middleware commits the transaction', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer)');
    Project::forceCreate(['organization_id' => 2]);
    $count = null;
    Panel::make('app')->tenant(Organization::class)->scopeModelToTenant(Project::class)
        ->pages([Page::make('projects')->content([
            Form::make('project')->subject(Project::class)->submitDirectly()
                ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true)
                    ->afterSave(static function () use (&$count): void {
                        $count = Project::count();
                        Project::create();
                    })),
        ])])->register();

    $url = $this->get('/app/1/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    DB::beginTransaction();
    $this->postJson($url, [], ['X-Filament-Form' => 'project'])->assertRedirect();
    expect($count)->toBeNull();
    DB::commit();
    expect($count)->toBe(1)->and(Project::count())->toBe(3);
    $this->assertDatabaseHas('projects', ['id' => 3, 'organization_id' => 1]);
});

it('scopes a repeater without adding a query for each project', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, name text)');
    $page = Page::make('projects')->content([
        Form::make('organization')->subject(static fn (#[RouteParameter] Organization $tenant): Organization => $tenant)
            ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->schema([Repeater::make('projects')->relationship()->schema([TextInput::make('name')])]),
    ]);
    Panel::make('app')->tenant(Organization::class)->scopeModelToTenant(Project::class)->pages([$page])->register();
    Panel::make('shared')->tenant(Organization::class)->pages([$page])->register();
    DB::table('projects')->insert(array_fill(0, 10, ['organization_id' => 1, 'name' => 'Orchard']));

    $queries = function (string $panel): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get("/{$panel}/1/projects", ['X-Inertia' => 'true'])->assertOk()->assertJsonCount(10, 'props.page.schema.0.props.state.projects');

        return count(DB::getQueryLog());
    };
    expect($queries('app'))->toBe($queries('shared'));
});

it('only loads and deletes projects sponsored by the current tenant in a relationship repeater', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, name text)');
    DB::table('projects')->insert([
        ['id' => 11, 'organization_id' => 1, 'sponsor_id' => 1, 'name' => 'Harbour'],
        ['id' => 12, 'organization_id' => 1, 'sponsor_id' => 2, 'name' => 'Orchard'],
        ['id' => 13, 'organization_id' => 2, 'sponsor_id' => 1, 'name' => 'Station'],
        ['id' => 14, 'organization_id' => 1, 'sponsor_id' => 1, 'name' => 'Bridge'],
    ]);
    $replace = true;
    $projects = ModelPersistence::make()->authorizeUsing(static fn (): bool => true)
        ->modifyQueryUsing(static fn (HasMany $query) => $query->withoutGlobalScopes()->orWhere('name', 'Station'))
        ->modifyRecordsUsing(static function (Collection $records) use (&$replace): Collection {
            expect($records->modelKeys())->toBe([11, 14]);

            if ($replace) {
                $records->first()->id = 12;
            }

            return $records;
        });
    Panel::make('app')->tenant(Organization::class)->scopeModelToTenant(Project::class, 'sponsor')
        ->pages([Page::make('projects')->content([
            Form::make('organization')->subject(static fn (#[RouteParameter] Organization $tenant): Organization => $tenant)
                ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
                ->schema([Repeater::make('projects')->relationship(persistence: $projects)->schema([
                    TextInput::make('name')->label(static fn (?Project $subject): string => $subject?->name ?? 'New'),
                ])]),
        ])])->register();

    $this->get('/app/1/projects', ['X-Inertia' => 'true'])->assertNotFound();
    $replace = false;
    $url = $this->get('/app/1/projects', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state.projects', ['0', '1'])
        ->json('props.page.methodsUrl');
    $this->postJson($url, ['component' => 'organization', 'method' => 'afterStateUpdated', 'updated' => ['projects.a.name'], 'state' => [
        'projects' => ['a', 'b'], 'projects.a._record' => 14, 'projects.a.name' => 'Edited', 'projects.b._record' => 11, 'projects.b.name' => 'Draft',
    ]])->assertOk()
        ->assertJsonPath('schema.0.schema.0.schema.0.props.label', 'Bridge')
        ->assertJsonPath('schema.0.schema.1.schema.0.props.label', 'Harbour');
    $this->postJson($url, ['component' => 'organization', 'method' => 'submit', 'state' => ['projects' => []]])
        ->assertOk()->assertJsonMissingPath('errors');
    expect(DB::table('projects')->orderBy('id')->pluck('id')->all())->toBe([12, 13]);
});

it('rolls back a custom save that leaves the record outside the tenant', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer)');
    Panel::make('app')->tenant(Organization::class)->resources([Resource::make(Project::class)])
        ->pages([Page::make('projects')->content([
            Form::make('project')->subject(Project::class)->submitDirectly()
                ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true)
                    ->saveUsing(static fn (): Project => Project::withoutEvents(static fn (): Project => Project::forceCreate(['organization_id' => 2])))),
        ])])->register();

    $url = $this->get('/app/1/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($url, [], ['X-Filament-Form' => 'project'])->assertNotFound();
    $this->assertDatabaseCount('projects', 0);
});

it('keeps the original tenant and user across tabs, account changes and reassigned slugs', function (): void {
    $saved = [];
    Panel::make('app')->canAccessPanel(true)->tenant(Organization::class, slugAttribute: 'slug')
        ->pages([
            Page::make('projects')->content([
                Text::make(static fn (#[RouteParameter] Organization $tenant): string => $tenant->slug),
                Form::make('brief')->submitDirectly()->submitUsing(static function (#[RouteParameter] Organization $tenant) use (&$saved): void {
                    $saved[] = $tenant->getKey();
                }),
            ]),
            Page::make('tasks'),
        ])->register();

    $routes = Route::getRoutes();

    foreach ($routes as $route) {
        $route->prepareForSerialization();
    }

    Route::setCompiledRoutes($routes->compile());
    $this->get('/app')->assertRedirect('/app/north/projects');
    $this->member->preferred = Organization::find(2);
    $this->get('/app')->assertRedirect('/app/south/projects');
    $this->get('/app/north')->assertRedirect('/app/north/projects');

    $path = '/app/north/projects?project=42&archived=&label=one&label=two';
    $url = $this->get($path, ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.panel.path', '/app/north')
        ->assertJsonPath('props.panel.navigation.0.items.1.url', '/app/north/tasks')
        ->assertJsonPath('props.page.schema.0.props.content', 'north')
        ->json('props.page.methodsUrl');
    expect($url)->toStartWith($path . '&_filament=');
    $this->get('/app/south/projects', ['X-Inertia' => 'true'])->assertOk();
    $this->withHeader('X-Filament-Form', 'brief');
    $this->postJson($url, [])->assertRedirect($path);
    $this->postJson($path, [])->assertNotFound();
    $this->postJson(str_replace('archived=&', '', $url), [])->assertNotFound();
    $this->member->memberships = [2];
    $this->getJson('/app/north/projects')->assertNotFound();
    $this->postJson($url, [])->assertNotFound();
    $this->member->memberships = [1, 2];
    $this->member->id = 8;
    $this->postJson($url, [])->assertNotFound();
    $this->member->id = 7;
    DB::table('organizations')->update(['slug' => DB::raw("case id when 2 then 'north' else 'other' end")]);
    $this->postJson($url, [])->assertNotFound();
    expect($saved)->toBe([1]);
});

it('keeps temporary files with the original tenant and record even with a shared upload scope', function (): void {
    Storage::fake('local');
    $upload = Upload::make('documents')->scopeUsing(static fn (): string => 'member')->acceptedFileTypes(['text/plain'])->maxSize(1);
    $history = ResourcePage::route('/{record}/history')->content([
        Form::make('files')->schema([FileUpload::make('brief')->upload($upload)]),
    ]);
    Panel::make('app')->tenant(Organization::class)->resources([Resource::make(Project::class)->pages(['history' => $history])])->register();

    $visit = fn (int $tenant, int $record): string => $this->get("/app/{$tenant}/projects/{$record}/history", ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $north = $visit(1, 11);
    $south = $visit(2, 11);
    $otherProject = $visit(1, 13);
    $file = UploadedFile::fake()->createWithContent('brief.txt', 'Project brief');
    $reference = $this->post($north, ['component' => 'files.brief', 'file' => $file], [
        'Accept' => 'application/json', 'Content-Type' => 'multipart/form-data; boundary=files', 'X-Filament-Upload' => 'upload',
    ])->assertCreated()->json('reference');
    $metadata = ['component' => 'files.brief', 'reference' => $reference];
    $this->withHeader('X-Filament-Upload', 'metadata');
    $this->postJson($north, $metadata)->assertOk();
    $this->postJson($south, $metadata)->assertNotFound();
    $this->postJson($otherProject, $metadata)->assertNotFound();
});

it('keeps protected edits and live refreshes on the original tenant when a slug moves', function (): void {
    DB::statement('create table projects (id integer primary key, name text)');
    DB::table('projects')->insert(['id' => 1, 'name' => 'Shared']);
    Panel::make('app')->tenant(Organization::class, 'slug')
        ->resolveTenantUsing(static fn (string $key): Organization => Organization::where('slug', strtolower($key))->firstOrFail())->pages([
            Page::make('projects')->content([
                Form::make('project')->subject(static fn (): Project => Project::findOrFail(1))
                    ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
                    ->subjectKey('shared-project')->protectAgainstConflicts()->realtime()->schema([TextInput::make('name')]),
            ]),
        ])->register();

    expect(route('filament.app.pages.projects', ['tenant' => Organization::findOrFail(1)], absolute: false))->toBe('/app/north/projects');
    $visit = fn (): array => $this->get('/app/NORTH/projects?tab=brief', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $page = $visit();
    expect($page['methodsUrl'])->toStartWith('/app/NORTH/projects?tab=brief&_filament=');
    $form = $page['schema'][0]['props'];
    $edit = ['component' => 'project', 'editBaseline' => $form['editBaseline'], 'state' => ['name' => 'Draft']];
    $refresh = [...$edit, 'method' => 'filament:refreshForm', 'arguments' => ['scope' => $form['realtime']['scope']]];
    $this->postJson($page['methodsUrl'], $refresh)->assertOk()->assertJsonPath('state.name', 'Draft');

    DB::table('organizations')->update(['slug' => DB::raw("case id when 2 then 'north' else 'other' end")]);
    $next = $visit();
    $this->postJson($next['methodsUrl'], [...$edit, 'method' => 'submit'])->assertOk()->assertJsonPath('conflict.reason', 'unavailable');
    $this->postJson($next['methodsUrl'], $refresh)->assertNotFound();
    expect(Project::findOrFail(1)->name)->toBe('Shared');
});

it('resolves the tenant before tenant middleware and rechecks access on each action', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer)');
    DB::table('projects')->insert(['id' => 11, 'organization_id' => 1]);
    $projects = Resource::make(Project::class);
    $allowed = true;
    $opened = [];
    Panel::make('app')->tenant(Organization::class, 'slug')->tenantMiddleware([RequireTenant::class])
        ->resources([$projects])->pages([Page::make('projects')->content([
            Action::make('open')
                ->authorize(static function () use (&$allowed): bool {
                    return $allowed;
                })
                ->action(static function (Request $request, #[RouteParameter] Organization $tenant) use ($projects, &$opened): void {
                    $project = $projects->find($request->query('project'));
                    abort_if($project === null, 404);
                    $opened[] = [$tenant->slug, $project->key, $request->fullUrl()];
                }),
        ])])->register();

    $this->getJson('/app/south/projects')->assertForbidden();
    $this->getJson('/app/west/projects')->assertNotFound();
    $url = $this->get('/app/north/projects?project=11', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $action = ['component' => 'open', 'method' => 'action'];
    $this->postJson($url, $action)->assertOk();
    $this->postJson(str_replace('project=11', 'project=12', $url), $action)->assertNotFound();
    $allowed = false;
    $this->postJson($url, $action)->assertNotFound();
    $allowed = true;
    Project::query()->update(['organization_id' => 2]);
    $this->postJson($url, $action)->assertNotFound();
    $this->member->memberships = [];
    $this->postJson($url, $action)->assertNotFound();
    expect($opened)->toBe([['north', 11, url('/app/north/projects?project=11')]]);
});

it('resolves a tenant by ID or a custom key and never falls back on denied access', function (): void {
    Panel::make('workspace')->tenant(Organization::class)->tenantRoutePrefix('org')->register();
    Panel::make('custom')->tenant(Organization::class, 'slug')
        ->resolveTenantUsing(static fn (string $key): ?Organization => Organization::where('slug', strtolower($key))->first())
        ->register();

    $this->get('/workspace')->assertRedirect('/workspace/org/1/dashboard');
    $this->get('/custom/NORTH')->assertRedirect('/custom/north/dashboard');
    $this->getJson('/workspace/org/3/dashboard')->assertNotFound();
    $this->getJson('/custom/absent')->assertNotFound();
    $this->member->memberships = [];
    $this->getJson('/workspace')->assertNotFound();
});

it('keeps the tenant on the configured domain', function (): void {
    Panel::make('admin')->tenant(Organization::class)->tenantDomain('{tenant:slug}.example.com')->register();
    $this->get('http://example.com/admin')->assertRedirect('http://north.example.com/admin/dashboard');
    $this->get('http://example.com/admin', ['X-Inertia' => 'true'])->assertConflict()
        ->assertHeader('X-Inertia-Location', 'http://north.example.com/admin/dashboard');
    $this->get('http://south.example.com/admin')->assertRedirect('http://south.example.com/admin/dashboard');
    $this->get('http://south.example.com/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.panel.path', '/admin');
    $this->getJson('http://west.example.com/admin/dashboard')->assertNotFound();
});

it('uses a full tenant domain for the dashboard and its submissions', function (): void {
    DB::table('organizations')->where('id', 1)->update(['slug' => 'office.example.org']);
    DB::table('organizations')->where('id', 2)->update(['slug' => 'studio.example.org']);
    $opened = [];
    Panel::make('app')->tenant(Organization::class)->tenantDomain('{tenant:slug}')
        ->pages([Page::make('dashboard')->content([
            Action::make('open')->action(static function (#[RouteParameter] Organization $tenant) use (&$opened): void {
                $opened[] = $tenant->getKey();
            }),
        ])])->register();

    $this->get('http://office.example.org/app')->assertRedirect('http://office.example.org/app/dashboard');
    $url = $this->get('http://office.example.org/app/dashboard', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    expect($url)->toStartWith('/app/dashboard?');
    $action = ['component' => 'open', 'method' => 'action'];
    $this->postJson('http://office.example.org' . $url, $action)->assertOk();
    $this->postJson('http://studio.example.org' . $url, $action)->assertNotFound();
    $this->getJson('http://unknown.example.org/app/dashboard')->assertNotFound();
    expect($opened)->toBe([1]);
});

it('scopes the same resource instance only on the panel with tenancy', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $projects = Resource::make(Project::class);
    $page = Page::make('projects')->content([
        Text::make(static fn (): string => (string) $projects->paginate()->total()),
    ]);
    Panel::make('app')->tenant(Organization::class)->resources([$projects])->pages([$page])->register();
    Panel::make('staff')->tenant(Organization::class)->tenant(null)->resources([$projects])->pages([$page])->register();

    $this->withHeader('X-Inertia', 'true');
    $this->get('/app/1/projects')->assertOk()->assertJsonPath('props.page.schema.0.props.content', '2');
    $this->get('/staff/projects')->assertOk()->assertJsonPath('props.page.schema.0.props.content', '3')
        ->assertJsonPath('props.page.methodsUrl', '/staff/projects');
    $this->get('/app/2/projects')->assertOk()->assertJsonPath('props.page.schema.0.props.content', '1');
});

it('routes list signals to the current and previous tenant and the shared catalogue', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $broadcaster = new class extends NullBroadcaster
    {
        public array $destinations = [];

        public function broadcast(array $channels, $event, array $payload = []): void
        {
            $this->destinations = $channels;
        }
    };
    app()->instance(Broadcaster::class, $broadcaster);
    FilamentRealtime::observe(Project::class);
    $table = Table::make()->columns([TextColumn::make('id')])->realtime();
    $projects = Resource::make(Project::class)->table($table);
    $shared = Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)->table($table);
    $sponsored = SponsoredProjectResource::make(Project::class)->slug('sponsored')->table($table);
    Panel::make('app')->resources([$projects, $shared, $sponsored])->tenant(Organization::class)
        ->pages([Page::make('projects')->content([$projects->getTable(), $shared->getTable(), $sponsored->getTable()])])->register();

    $channels = fn (int $id): array => $this->get("/app/{$id}/projects", ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.*.realtime.channel');
    [$north, $catalogue, $northSponsor] = $channels(1);
    [$south, $otherCatalogue, $southSponsor] = $channels(2);
    expect($north)->not->toBe($south)->and($catalogue)->toBe($otherCatalogue);
    $project = Project::withoutGlobalScopes()->findOrFail(11);
    FilamentRealtime::broadcastChange($project);
    expect($broadcaster->destinations)->toContain($north, $catalogue, $southSponsor)->not->toContain($south, $northSponsor);
    $project->organization_id = 2;
    $project->save();
    expect($broadcaster->destinations)->toContain($north, $south, $catalogue);

    $project->organization_id = 1;
    $project->delete();
    expect($broadcaster->destinations)->toContain($south, $catalogue)->not->toContain($north);
});

it('scopes record actions on a fixed table query built before panel registration', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $table = Table::make()->query(Project::query()->whereRaw('id = 12 or id = 11'))->columns([TextColumn::make('id')])
        ->recordActions([Action::make('inspect')->action(static fn (Project $record): int => $record->id)]);
    Panel::make('app')->resources([Resource::make(Project::class)])->tenant(Organization::class, 'slug')
        ->pages([Page::make('projects')->content([$table])])->register();

    foreach ($this->tenancy['visits'] as $visit) {
        if ($visit['status'] !== 200) {
            continue;
        }

        $url = $this->get($visit['path'], ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
        $inspect = fn (int $key) => $this->postJson($url, [
            'component' => 'table.recordActions-' . bin2hex((string) $key) . '.inspect', 'method' => 'action',
            'table' => ['component' => 'table', 'key' => (string) $key],
        ]);
        $inspect($visit['projects'][0])->assertOk()->assertJsonPath('result', $visit['projects'][0]);
        $inspect($visit['sponsored'][0])->assertNotFound();
    }
});

it('scopes resource tables and data sources to the current tenant unless the resource opts out', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $table = Table::make()->columns([TextColumn::make('id')])->recordUrl(static fn (Record $record): string => "/projects/{$record->key}");
    $projects = Resource::make(Project::class)->table($table)->dataSource();
    $sponsored = Resource::make(Project::class)->slug('sponsored')->tenantOwnershipRelationshipName('sponsor')->table($table);
    $shared = Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)->table($table);
    Panel::make('app')->resources([$projects, $sponsored, $shared])->tenant(Organization::class, 'slug')
        ->pages([Page::make('projects')->content([$projects->getTable(), $sponsored->getTable(), $shared->getTable()])])->register();

    foreach ($this->tenancy['visits'] as $visit) {
        $data = $this->postJson(dirname($visit['path']) . '/_data/projects', [])->assertStatus($visit['status']);

        if ($visit['status'] !== 200) {
            continue;
        }

        expect(array_map(intval(...), $data->json('records.*.key')))->toBe($visit['projects']);
        $this->postJson(dirname($visit['path']) . '/_data/projects', ['key' => (string) $visit['sponsored'][0]])->assertNotFound();

        $url = $this->get($visit['path'], ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
        $read = fn (string $table, string $method, array $arguments = []) => $this->postJson($url, ['component' => $table, 'method' => $method, 'arguments' => ['page' => 1, ...$arguments]]);

        expect(array_map(intval(...), $read('projects', 'getRecords')->assertOk()->json('result.records.*.key')))->toBe($visit['projects'])
            ->and(array_map(intval(...), $read('sponsored', 'getRecords')->assertOk()->json('result.records.*.key')))->toBe($visit['sponsored'])
            ->and($read('catalogue', 'getRecords')->assertOk()->json('result.total'))->toBe($visit['catalogue']);
        $read('projects', 'openRecord', ['key' => (string) $visit['projects'][0]])->assertOk();
        $read('projects', 'openRecord', ['key' => (string) $visit['sponsored'][0]])->assertNotFound();

        $path = dirname($visit['path']) . '/_schemas/resources/';

        foreach (['projects', 'sponsored', 'catalogue'] as $slug) {
            $embed = $this->getJson($path . $slug)->assertOk();
            $request = ['component' => $slug, 'method' => 'getRecords'];
            $result = $this->postJson($embed->json('methodsUrl'), $request)->assertOk();
            expect($result->json('result.records'))->toEqual($embed->json('schema.0.props.records'));

            if ($slug === 'catalogue') {
                $result->assertJsonPath('result.total', $visit['catalogue']);
            } else {
                expect(array_map(intval(...), $result->json('result.records.*.key')))->toBe($visit[$slug]);
            }
            $this->postJson($path . $slug, $request)->assertNotFound();
        }
    }
});

it('carries the tenant into every agent tool call without pages', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, name text)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $attributes = [Attribute::make('sponsor_id'), Attribute::make('name')];
    Panel::make('app')->tenant(Organization::class, 'slug')->pages([])->resources([
        Resource::make(Project::class)->attributes($attributes)->actions([CreateAction::make(), EditAction::make()]),
        Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)->attributes($attributes),
    ])->register();
    $call = static function (Organization $tenant, string $name, array $arguments = []): array {
        $tools = collect(ResourceTools::make(['projects' => ['read', 'list', 'create', 'update'], 'catalogue' => ['list']])->getTools('app', $tenant));

        return json_decode($tools->first(static fn (Tool $tool): bool => $tool->name() === $name)->handle(new ToolRequest($arguments)), true, flags: JSON_THROW_ON_ERROR);
    };

    foreach ($this->tenancy['visits'] as $visit) {
        $tenant = Organization::firstWhere('slug', str($visit['path'])->after('/app/')->before('/'));

        if ($visit['status'] !== 200) {
            expect($visit['status'])->toBe(404)
                ->and(static fn () => $tenant ? $call($tenant, 'projects_list') : abort(404))->toThrow(NotFoundHttpException::class);

            continue;
        }

        expect(array_map(intval(...), array_column($call($tenant, 'projects_list')['data'], 'id')))->toBe($visit['projects'])
            ->and($call($tenant, 'catalogue_list')['data'])->toHaveCount($visit['catalogue'])
            ->and($call($tenant, 'projects_read', ['key' => (string) $visit['projects'][0]]))->toHaveKey('data')
            ->and($call($tenant, 'projects_read', ['key' => (string) $visit['sponsored'][0]])['errors'][0]['status'])->toBe('404');
    }

    [$north, $south] = [Organization::firstWhere('slug', 'north'), Organization::firstWhere('slug', 'south')];
    expect($call($north, 'projects_create', ['attributes' => ['name' => 'Atlas']])['meta']['outcome'])->toBe('success')
        ->and(DB::table('projects')->where('name', 'Atlas')->value('organization_id'))->toBe(1)
        ->and($call($south, 'projects_update', ['key' => '11', 'attributes' => ['name' => 'Orion']])['errors'][0]['status'])->toBe('404')
        ->and(DB::table('projects')->where('id', 11)->value('name'))->toBeNull();
    expect(static fn (): array => ResourceTools::make(['projects' => ['list']])->getTools('app'))->toThrow(LogicException::class, 'Pass the tenant');
});

it('runs tenant middleware and access checks on every pageless agent tool call', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer, name text)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $allowed = true;
    Panel::make('app')->canAccessPanel(static function () use (&$allowed): bool {
        return $allowed;
    })->tenant(Organization::class, 'slug')->tenantMiddleware([RequireTenant::class, CloseTenant::class])->pages([])
        ->resources([Resource::make(Project::class)->attributes([Attribute::make('name')])])->register();
    $tools = static fn (string $slug): array => ResourceTools::make(['projects' => ['list']])->getTools('app', Organization::firstWhere('slug', $slug));
    $call = static fn (Tool $tool): array => json_decode($tool->handle(new ToolRequest([])), true, flags: JSON_THROW_ON_ERROR);
    [$north] = $tools('north');

    expect($call($north))->toHaveKey('data')
        ->and(static fn (): array => $tools('south'))->toThrow(HttpException::class);
    CloseTenant::$closed = true;
    expect($call($north)['errors'][0]['status'])->toBe('423');
    CloseTenant::$closed = false;
    $allowed = false;
    expect($call($north)['errors'][0]['status'])->toBe('403');
    $allowed = true;
    $this->member->memberships = [];
    expect($call($north)['errors'][0]['status'])->toBe('404');
});

it('serves the resource API and its OpenAPI document under the tenant route', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $attributes = [Attribute::make('sponsor_id')];
    Panel::make('app')->tenant(Organization::class, 'slug')->openApi()->resources([
        Resource::make(Project::class)->attributes($attributes)->api(Api::make()),
        Resource::make(Project::class)->slug('catalogue')->scopeToTenant(false)->attributes($attributes)->api(Api::make()),
    ])->register();
    $this->withHeader('Accept', 'application/vnd.api+json');

    foreach ($this->tenancy['visits'] as $visit) {
        $tenant = str($visit['path'])->after('/app/')->before('/');
        $response = $this->get("/api/app/{$tenant}/projects")->assertStatus($visit['status']);

        if ($visit['status'] !== 200) {
            continue;
        }

        expect(array_map(intval(...), $response->json('data.*.id')))->toBe($visit['projects'])
            ->and($this->get("/api/app/{$tenant}/catalogue")->assertOk()->json('data'))->toHaveCount($visit['catalogue']);
        $this->get("/api/app/{$tenant}/projects/{$visit['projects'][0]}")->assertOk();
        $this->get("/api/app/{$tenant}/projects/{$visit['sponsored'][0]}")->assertNotFound();
    }

    $this->get('/api/app/projects')->assertNotFound();
    $paths = $this->withHeader('Accept', 'application/json')->get('/api/app/north/openapi.json')->assertOk()->json('paths');
    expect(array_keys($paths))->toContain('/api/app/{tenant}/projects', '/api/app/{tenant}/projects/{key}')
        ->and($paths['/api/app/{tenant}/projects']['get']['parameters'][0])->toMatchArray(['name' => 'tenant', 'in' => 'path', 'required' => true]);
});

it('counts only the tenant’s records through the page table, and every record through the shared catalogue', function (): void {
    DB::statement('create table projects (id integer primary key, organization_id integer, sponsor_id integer)');
    DB::table('projects')->insert($this->tenancy['projects']);
    $table = Table::make()->columns([TextColumn::make('sponsor_id')]);
    $projects = Resource::make(Project::class)->table($table);
    $catalogue = Resource::make(Project::class)->slug('catalogue')->table($table)->scopeToTenant(false);
    Panel::make('app')->tenant(Organization::class, 'slug')->resources([$projects, $catalogue])
        ->pages([Page::make('work')->content([
            Stat::make('Owned', static fn (Context $context): int => $context->getPageTableQuery('projects')->count()),
            Stat::make('Shared', static fn (Context $context): int => $context->getPageTableQuery('catalogue')->count()),
            $projects->getTable(),
            $catalogue->getTable(),
        ])])->register();

    foreach ($this->tenancy['pageTables'] as $visit) {
        $page = $this->get($visit['path'], ['X-Inertia' => 'true'])->assertOk()->json('props.page');
        expect(array_map(static fn (array $node): string => $node['props']['value'], array_slice($page['schema'], 0, 2)))->toBe($visit['values']);

        $this->postJson($page['methodsUrl'], [
            'component' => 'owned::stat', 'method' => 'filament:refresh', 'arguments' => ['components' => ['owned::stat', 'shared::stat']],
            'pageTables' => ['projects' => (object) [], 'catalogue' => (object) []],
        ])->assertOk()->assertJsonPath('result.*.result.props.value', $visit['values']);
    }
});
