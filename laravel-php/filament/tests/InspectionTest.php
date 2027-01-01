<?php

namespace Filament\Tests\Inspection;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Approval;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Agents\Agent;
use Filament\Attribute as FilamentAttribute;
use Filament\Contracts\HasAttribute;
use Filament\Facades\FilamentHistory;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\History\Tracking;
use Filament\Inspection;
use Filament\Page;
use Filament\Panel;
use Filament\Realtime;
use Filament\Resources\Api;
use Filament\Resources\Attribute;
use Filament\Resources\DataSource;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ListTab;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Contracts\Agent as LaravelAgent;
use Laravel\Ai\Promptable;

class Project extends Model
{
    public $timestamps = false;
}

class VerifiedUser extends User implements MustVerifyEmail {}

class StaffAssistant implements LaravelAgent
{
    use Promptable;

    public function instructions(): string
    {
        return 'Answer questions about projects.';
    }
}

enum ProjectAttribute: string implements HasAttribute
{
    case Name = 'name';

    public function getAttribute(): FilamentAttribute
    {
        return FilamentAttribute::make($this)->sortable(static fn (): bool => Auth::user()->manager)->authorizeView(static fn (): Response => Auth::user()->manager ? Response::allow() : Response::deny());
    }
}

class RenameProject
{
    /** @param array<string, mixed> $data */
    public function __invoke(Project $record, array $data): void
    {
        $record->update($data);
    }
}

class ArchiveProject
{
    public function __invoke(Project $record): void
    {
        $record->delete();
    }
}

function registerStaff(int $rateLimit = 5, bool $renameApi = true): Panel
{
    $manager = static fn (): bool => Auth::user()?->manager === true;
    $projects = Resource::make(Project::class)
        ->attributes([
            Attribute::fromAttribute(ProjectAttribute::Name),
            Attribute::make('budget')->readable($manager),
        ])
        ->table(Table::make()->columns([TextColumn::make('name')]))
        ->lists(['active' => RecordList::make()->only(['name'])])
        ->pages(['index' => ListRecords::route('/')->tabs([
            'all' => ListTab::make(),
            'active' => ListTab::make()->list('active')->badge(),
        ])])
        ->readIdentifierUsing(static fn (Project $record): string => (string) $record->getAttribute('name'))
        ->authorizeDeleteUsing(static fn (): bool => true)
        ->api(static fn (Api $api): Api => $api->lists(['active']))
        ->dataSource()
        ->actions([
            Action::make('rename')
                ->authorize($manager)
                ->disabled(static fn (): bool => Auth::user()?->manager !== true)
                ->schema([
                    TextInput::make('name')
                        ->required(),
                    Select::make('owner')
                        ->options(['ana' => 'Ana', 'ben' => 'Ben'])
                        ->required(static fn (callable $get): bool => $get('name') === 'x'),
                ])
                ->requiresReadIdentifier()
                ->requiresApproval(Approval::make()->sharedAcrossPanels(['staff', 'app']))
                ->rateLimit($rateLimit)
                ->api($renameApi)
                ->action(RenameProject::class),
            Action::make('archive')
                ->retryable()
                ->requiresApproval(Approval::make()->authorizeDirectRunUsing($manager))
                ->authorizeResultUsing(static fn (): bool => true)
                ->api()
                ->action(ArchiveProject::class),
            DeleteAction::make(),
        ]);

    Panel::make('staff')
        ->agent(Agent::make(StaffAssistant::class)->resourceTools(['projects' => ['read', 'list']]))
        ->resources([$projects])
        ->pages([Page::make('overview')->content([$projects->getAction('rename'), $projects->getAction('delete'), $projects->getTable()])])
        ->openApi()
        ->register();

    return app('filament.panels.staff');
}

/** @return array<string, mixed> */
function fixture(): array
{
    return json_decode((string) file_get_contents(__DIR__ . '/../../../conformance/inspection.json'), true, flags: JSON_THROW_ON_ERROR);
}

function matches(mixed $expected, mixed $actual): bool
{
    if ($expected === '$any') {
        return $actual !== null;
    }

    if (is_array($expected) && is_array($actual) && (array_is_list($expected) === array_is_list($actual)) && (array_keys($expected) === array_keys($actual))) {
        return array_all($expected, static fn (mixed $value, int | string $key): bool => matches($value, $actual[$key]));
    }

    return $expected === $actual;
}

/**
 * @param  array<string, mixed>  $expected
 * @param  array<string, mixed>  $facts
 */
function assertFacts(array $expected, array $facts): void
{
    foreach ($expected as $path => $value) {
        expect(matches($value, Arr::get($facts, $path)))->toBeTrue("[{$path}] is " . json_encode(Arr::get($facts, $path)));
    }
}

beforeEach(function (): void {
    DB::statement('create table projects (id integer primary key, name text, budget integer)');
    DB::table('projects')->insert(['id' => 1, 'name' => 'Elm', 'budget' => 10]);
    FilamentHistory::observe(Project::class, Tracking::make()->fields(['name'])->withoutValues(['budget']));
    app(Realtime::class)->observe(Project::class);
});

it('resolves page restrictions independently of menu visibility when listing placements', function (): void {
    $projects = Resource::make(Project::class)->table(Table::make()->columns([TextColumn::make('name')]));
    $panel = Panel::make('staff')->resources([$projects])->pages([
        Page::make('reports')->registerNavigation(false)->content([$projects->getTable()]),
        Page::make('private')->authorizeAccess(static fn (GenericUser $user): Response => $user->manager ? Response::allow() : Response::deny())->content([$projects->getTable()]),
    ]);
    $panel->register();

    assertFacts([
        'interfaces.ui.pageAccess.private.state' => 'dynamic',
        'resources.projects.reads.list.ui.pages' => ['reports', 'private'],
    ], $panel->inspect()->toArray());
    assertFacts([
        'interfaces.ui.pageAccess.private.resolved' => false,
        'resources.projects.reads.list.ui.pages' => ['reports'],
    ], $panel->inspect()->as(new GenericUser(['id' => 2, 'manager' => false]))->toArray());
});

it('omits the API interface when no routes are exposed', function (): void {
    $panel = Panel::make('staff')->resources([
        Resource::make(Project::class)->table(Table::make()->columns([TextColumn::make('name')]))->api(),
        Resource::make(Project::class)->slug('private')->attributes(ProjectAttribute::class)->api(Api::make()->record(false)->defaultList(false)),
    ]);
    $panel->register();

    expect($panel->inspect()->toArray()['interfaces'])->not->toHaveKey('api');
});

it('shows which interfaces expose each read and action without reading or writing records', function (): void {
    $panel = registerStaff();
    DB::enableQueryLog();

    $facts = $panel->inspect()->toArray();

    assertFacts(fixture()['facts'], $facts);
    expect(DB::getQueryLog())->toBe([])
        ->and(DB::table('projects')->count())->toBe(1);
});

it('inspects grouped bulk placements separately from the registered handler', function (): void {
    $projects = Resource::make(Project::class)
        ->readIdentifierUsing(static fn (Project $record): string => (string) $record->getAttribute('name'))
        ->table(Table::make()->columns([TextColumn::make('name')])
            ->emptyState(ActionGroup::make('other')->actions([BulkAction::make('archive')]))
            ->toolbarActions(ActionGroup::make('bulk')->actions([
                BulkAction::make('archive')->key('quickArchive')->requiresConfirmation(),
                BulkAction::make('rename'),
            ])))
        ->actions([
            Action::make('archive')->requiresReadIdentifier()->action(ArchiveProject::class),
            Action::make('rename')->requiresConfirmation()->action(RenameProject::class),
        ]);
    $panel = Panel::make('staff')->resources([$projects])->pages([
        Page::make('overview')->content([$projects->getTable(), $projects->getAction('rename')]),
    ]);
    $panel->register();
    $actions = $panel->inspect()->toArray()['resources']['projects']['actions'];

    expect($actions['archive']['ui']['pages'])->toBe(['overview'])
        ->and($actions['archive']['ui']['confirmation'])->toBe(Inspection::fixed('dialog'))
        ->and($actions['archive']['ui']['readIdentifier'])->toBe(Inspection::fixed('required'))
        ->and($actions['rename']['ui']['confirmation']['state'])->toBe('unknown');
});

it('resolves dynamic settings for a caller and form state', function (): void {
    $fixture = fixture()['resolved'];
    $panel = registerStaff();
    DB::enableQueryLog();

    $facts = $panel->inspect()->as(new GenericUser($fixture['caller']), $fixture['state'])->toArray();

    assertFacts($fixture['facts'], $facts);
    expect(Auth::user())->toBeNull()
        ->and(DB::getQueryLog())->toBe([]);

    $signedIn = new GenericUser(['id' => 2, 'manager' => false]);
    Auth::setUser($signedIn);
    $resolver = request()->getUserResolver();
    $panel->inspect()->as(new GenericUser($fixture['caller']))->toArray();

    expect(Auth::user())->toBe($signedIn)
        ->and(request()->getUserResolver())->toBe($resolver);
});

it('lists a change in exposure and a change to a restriction', function (): void {
    $fixture = fixture()['changes'];
    $before = registerStaff()->inspect()->toArray();
    $this->refreshApplication();
    DB::statement('create table projects (id integer primary key, name text, budget integer)');
    FilamentHistory::observe(Project::class, Tracking::make()->fields(['name'])->withoutValues(['budget']));
    app(Realtime::class)->observe(Project::class);

    $changes = Inspection::compare($before, registerStaff($fixture['rateLimit'], $fixture['renameApi'])->inspect());

    expect(array_column($changes, 'path'))->toBe($fixture['paths'])
        ->and($changes[0])->toMatchArray(['before' => Inspection::fixed(['attempts' => 5, 'seconds' => 60]), 'after' => Inspection::fixed(['attempts' => 10, 'seconds' => 60])])
        ->and($changes[1]['after'])->toBeNull();
});

it('reports a custom query and a schema built in a callback as unknown', function (): void {
    $projects = new class(Project::class) extends Resource
    {
        protected function getEloquentQuery(): Builder
        {
            return parent::getEloquentQuery()->where('budget', '>', 0);
        }
    };
    $projects->actions([Action::make('rename')->action(RenameProject::class)]);
    Panel::make('staff')
        ->resources([$projects])
        ->pages([
            Page::make('overview')->content([Section::make()->schema(static fn (): array => [])]),
            Page::make('archive')->content([$projects->getAction('rename')]),
        ])
        ->register();

    $facts = app('filament.panels.staff')->inspect()->toArray();

    expect(Arr::get($facts, 'resources.projects.access.query.state'))->toBe('unknown')
        ->and(Arr::get($facts, 'resources.projects.actions.rename.ui.pages'))->toBe(Inspection::unknown('Placed on [archive]. Page [overview] builds part of its content in a callback.'))
        ->and(Arr::get($facts, 'resources.projects.reads.record.ui.pages'))->toMatchArray(['state' => 'unknown']);
});

it('reports source list restrictions without evaluating them during inspection', function (): void {
    $source = DataSource::make('countries')->records(static fn (): array => [])
        ->defaultList(static fn (RecordList $list, GenericUser $user): RecordList => $list->only($user->attributes));
    $countries = Resource::fromSource($source)->attributes([Attribute::make('name')])->api()->dataSource();
    Panel::make('staff')->pages([])->resources([$countries])->register();

    $reads = app('filament.panels.staff')->inspect()->toArray()['resources']['countries']['reads'];
    expect($reads['list']['api']['modifyList']['state'])->toBe('dynamic')
        ->and($reads['list']['data']['modifyList']['state'])->toBe('dynamic');
});

it('finds actions in embedded schemas and fields in layouts without running callbacks that need a caller', function (): void {
    config(['auth.providers.users.model' => VerifiedUser::class]);
    Gate::before(static fn (): ?bool => null);
    $projects = Resource::make(Project::class)
        ->attributes(static fn (): array => [Attribute::make('name')->readable(Auth::user()->manager)])
        ->api()
        ->actions([
            Action::make('rename')
                ->authorize('rename')
                ->schema([Section::make()->schema([
                    Select::make('owner')
                        ->options(['ana' => 'Ana'])
                        ->required(static fn (): bool => true),
                ])])
                ->action(RenameProject::class),
        ]);
    $sorted = Resource::make(Project::class)
        ->slug('sorted-projects')
        ->attributes([Attribute::make('name')->sortable(static fn (): bool => Auth::user()->manager)])
        ->lists(['mine' => RecordList::make()->defaultSort(static fn (): string => Auth::user()->manager ? 'name' : 'id')])
        ->api(static fn (Api $api): Api => $api->lists(['mine']));
    $viewed = Resource::make(Project::class)
        ->slug('viewed-projects')
        ->attributes(ProjectAttribute::class)
        ->table(Table::make()->columns([TextColumn::make('budget')]))
        ->api();
    $related = Resource::make(Project::class)
        ->slug('related-projects')
        ->relationships(static fn (): array => Auth::user()->manager ? ['organization'] : [])
        ->attributes(ProjectAttribute::class)
        ->dataSource(static fn (DataSource $source): DataSource => $source->only(['name', 'organization.name']));
    Panel::make('staff')
        ->login()
        ->canAccessPanel(true)
        ->emailVerification(isRequired: static fn (): bool => true)
        ->resources([$projects, $sorted, $viewed, $related])
        ->embeddableSchemas([Schema::make('widget')->components([$projects->getAction('rename')])])
        ->register();
    $panel = app('filament.panels.staff');

    $facts = $panel->inspect()->toArray();
    $resolved = $panel->inspect()->as(new GenericUser(['id' => 1, 'manager' => true]))->toArray();

    expect(Arr::get($facts, 'resources.projects.reads.record.api.attributes.state'))->toBe('unknown')
        ->and(array_keys(Arr::get($facts, 'resources.sorted-projects.reads.list.api.attributes')))->toBe(['name'])
        ->and(array_keys(Arr::get($facts, 'resources.sorted-projects.reads.lists.mine.api.attributes')))->toBe(['name'])
        ->and(array_keys(Arr::get($facts, 'resources.viewed-projects.reads.record.api.attributes')))->toBe(['name'])
        ->and(array_keys(Arr::get($facts, 'resources.viewed-projects.reads.list.api.attributes')))->toBe(['name'])
        ->and(Arr::get($facts, 'resources.related-projects.reads.list.data.attributes'))->toBe(Inspection::unknown('relationships() lists the relationships in a callback.'))
        ->and(Arr::get($facts, 'resources.projects.access.viewAny'))->toBe(['state' => 'dynamic', 'source' => 'Gate::before() callbacks'])
        ->and(Arr::get($facts, 'interfaces.ui.emailVerification'))->toBe(['state' => 'dynamic', 'source' => 'requiresEmailVerification() callback'])
        ->and(Arr::get($facts, 'resources.projects.actions.rename.ui.pages'))->toBe(['_schemas/widget'])
        ->and(Arr::get($facts, 'resources.projects.actions.rename.ui.fields.owner.required.state'))->toBe('dynamic')
        ->and(Arr::get($resolved, 'interfaces.ui.emailVerification.resolved'))->toBeTrue()
        ->and(Arr::get($resolved, 'resources.projects.actions.rename.ui.authorize'))->toBe(['state' => 'dynamic', 'source' => 'Gate ability [rename]']);
});

it('saves an inspection as JSON and compares it from the command line', function (): void {
    registerStaff();
    Artisan::call('filament:inspect', ['panel' => 'staff', '--json' => true]);
    $path = tempnam(sys_get_temp_dir(), 'inspection');
    file_put_contents($path, Artisan::output());

    $this->artisan('filament:inspect', ['panel' => 'staff', '--compare' => $path])
        ->expectsOutputToContain('Nothing changed.')
        ->assertSuccessful();
    $this->artisan('filament:inspect', ['panel' => 'staff'])
        ->expectsOutputToContain('resources.projects.actions.rename.api.readIdentifier')
        ->assertSuccessful();
    $this->artisan('filament:inspect', ['panel' => 'missing'])->assertFailed();
    $this->artisan('filament:inspect', ['panel' => 'staff', '--user' => '1', '--state' => '[1]'])
        ->expectsOutputToContain('The form state must be a JSON object.')
        ->assertFailed();
});
