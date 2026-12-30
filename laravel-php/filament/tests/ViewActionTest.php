<?php

namespace Viewing;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Attribute as ResourceAttribute;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use LogicException;

class Project extends Model
{
    public $timestamps = false;

    protected $hidden = ['internal'];

    protected $casts = ['archived' => 'boolean'];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function child(): HasOne
    {
        return $this->hasOne(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function dependencies(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'dependencies', 'project_id', 'dependency_id');
    }
}

enum ProjectAttribute: string implements HasAttribute
{
    case Cost = 'cost';

    public function getAttribute(): Attribute
    {
        return Attribute::make($this)->authorizeView(static fn (?Project $record): Response => $record?->name === 'Atlas' ? Response::deny() : Response::allow());
    }
}

beforeEach(function (): void {
    $this->case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/view-action.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement("create table projects (id integer primary key, name text, notes text, cost text, internal text default 'internal value', archived integer default 0)");
    DB::table('projects')->insert($this->case['project']);
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->projects = Resource::make(Project::class)->recordTitleAttribute('name')->actions([ViewAction::make()])
        ->table(Table::make()->columns([TextColumn::make('name')]))
        ->form(Schema::make()->components([
            TextInput::make('name')->disabled(false)->submittedWhenDisabled(),
            TextInput::make('notes'),
            TextInput::fromAttribute(ProjectAttribute::Cost),
            TextInput::make('internal'),
        ]));
    $this->open = ['component' => 'view', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']];
});

it('omits a signed-in view page from guest search results', function (): void {
    $projects = $this->projects->globallySearchable()->attributes([ResourceAttribute::make('name')->searchable()])
        ->pages(['view' => ViewRecord::route('/{record}')]);
    Panel::make('app')->resources([$projects])->register();
    $search = ['component' => 'filament:globalSearch', 'method' => 'getResults', 'arguments' => ['search' => 'Atlas']];
    $this->postJson('/app/dashboard', $search)->assertOk()->assertJsonPath('result.0.results.0.url', '/app/projects/1');
    $this->actingAsGuest()->postJson('/app/dashboard', $search)->assertOk()->assertJsonPath('result', []);
    $this->get('/app/projects/1')->assertNotFound();
});

it('opens the view page from authorized rows and rechecks the record for each action', function (): void {
    $case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/view-page.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::table('projects')->insert(['id' => 2, 'name' => 'Orion']);
    $projects = $this->projects->authorizeRecordUsing(static fn (Project $record): bool => $record->id === 1)
        ->infolist(Schema::make()->components([
            TextEntry::make('notes'),
            TextEntry::fromAttribute(ProjectAttribute::Cost),
            Action::make('approve')->action(static function (Project $record): void {
                $record->notes = 'Approved';
                $record->save();
            })->successRedirectUrl(static fn (): string => url()->current()),
        ]))
        ->pages([
            'index' => ListRecords::route('/'),
            'view' => ViewRecord::route('/{record}')->headerActions([Action::make('summary')->action(static fn (Project $record): string => $record->notes)]),
        ]);
    Panel::make('app')->resources([$projects])->register();
    $index = $projects->getUrl();
    $url = $projects->getUrl('view', ['record' => 1]);
    $this->get($index, ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.records.0.hasRecordUrl', true)
        ->assertJsonMissingPath('props.page.schema.0.props.records.1.hasRecordUrl');
    $open = ['component' => 'projects', 'method' => 'openRecord'];
    $this->postJson($index, $open + ['arguments' => ['key' => '1']])->assertOk()->assertJsonPath('result', $url);
    $this->postJson($index, $open + ['arguments' => ['key' => '2']])->assertNotFound();
    $this->get($url, ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.title', $case['title'])
        ->assertJsonPath('props.page.breadcrumbs.1.label', 'Atlas')->assertJsonPath('props.page.breadcrumbs.2.label', $case['breadcrumb'])
        ->assertJsonPath('props.page.schema.0.props.state', $case['project']['notes'])->assertJsonMissing(['type' => 'form'])
        ->assertJsonPath('props.page.schema.2.props.successRedirectUrl', $url)->assertDontSee($case['project']['cost']);
    $approve = ['component' => 'approve', 'method' => 'action', 'arguments' => ['record' => 2]];
    $this->postJson($url, $approve)->assertOk();
    $this->postJson($url, ['component' => 'headerActions.summary', 'method' => 'action'])->assertOk()->assertJsonPath('result', $case['saved']);
    app()->setLocale('ar');
    $this->get($url, ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.title', $case['arabicTitle'])
        ->assertJsonPath('props.page.schema.0.props.state', $case['saved']);
    $projects->authorizeRecordUsing(static fn (): bool => false);
    $this->postJson($url, $approve)->assertStatus($case['denied']);
    $this->get($url)->assertNotFound();
    $projects->authorizeRecordUsing(static fn (): bool => true)->modifyQueryUsing(static fn (Builder $query) => $query->where('name', 'Orion'));
    $this->postJson($url, $approve)->assertNotFound();
});

trait TracksFill
{
    protected function afterFillTracksFill(): void
    {
        self::$events[] = 'trait';
    }
}

it('disables the fallback, limits title and transformed data and links only to an authorized editor', function (): void {
    $view = new class('/{record}') extends ViewRecord
    {
        use TracksFill;

        public static array $events = [];

        protected function beforeFill(): void
        {
            self::$events[] = 'before';
        }

        protected function mutateFormDataBeforeFill(array $data): array
        {
            self::$events[] = 'mutate';

            return [...$data, 'name' => 'Restored', 'notes' => strtoupper($data['notes'])];
        }

        protected function afterFill(Get $get): void
        {
            self::$events[] = $get('notes');
        }
    };
    $view->footer([TextEntry::make('name')]);
    $projects = $this->projects->attributes([ResourceAttribute::make('notes')])->actions([])
        ->pages(['view' => $view, 'edit' => ResourcePage::route('/{record}/change')]);
    Panel::make('app')->resources([$projects])->register();
    $url = $projects->getUrl('view', ['record' => 1]);
    $this->get($url, ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.title', 'View Project')
        ->assertJsonPath('props.page.headerActions.0.props.url', $projects->getUrl('edit', ['record' => 1]))
        ->assertJsonMissingPath('props.page.headerActions.0.props.surface')
        ->assertJsonPath('props.page.schema.0.props.state.notes', 'READY FOR REVIEW')
        ->assertJsonPath('props.page.schema.0.schema.0.props.disabled', true)->assertDontSee('Atlas')->assertDontSee('Restored');
    expect($view::$events)->toBe(['before', 'mutate', 'READY FOR REVIEW', 'trait']);
    $this->postJson($url, ['component' => 'form', 'method' => 'submit', 'state' => ['name' => 'Forged']])->assertForbidden();
    expect(Project::findOrFail(1)->name)->toBe('Atlas');
    $projects->authorizeEditUsing(static fn (): bool => false)->infolist(Schema::make()->components([TextEntry::make('notes')]));
    $this->get($url, ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.headerActions.0.hidden', true);
    expect($view::$events)->toBe(['before', 'mutate', 'READY FOR REVIEW', 'trait']);
});

it('keeps the transformed route values on a disabled form refresh', function (): void {
    $view = new class('/{record}') extends ViewRecord
    {
        protected function mutateFormDataBeforeFill(array $data): array
        {
            return ['notes' => strtoupper($data['notes'])];
        }
    };
    $projects = $this->projects->actions([EditAction::make()])->form(Schema::make()->components([
        TextInput::make('notes'),
        Text::make(static fn (Get $get): string => $get('notes'))->key('preview')->poll('10s'),
    ]))->pages(['view' => $view]);
    Panel::make('app')->resources([$projects])->register();
    $url = $projects->getUrl('view', ['record' => 1]);
    $this->get($url, ['X-Inertia' => 'true'])->assertOk()->assertJsonMissingPath('props.page.headerActions.0')
        ->assertJsonPath('props.page.schema.0.schema.1.props.content', 'READY FOR REVIEW');
    Project::query()->whereKey(1)->update(['notes' => 'Approved']);
    $this->postJson($url, ['component' => 'form.preview', 'method' => 'filament:refresh', 'state' => ['notes' => 'Forged']])
        ->assertOk()->assertJsonPath('result.props.content', 'APPROVED');
});

it('ignores a stale root subject in a view schema with fields and entries', function (): void {
    $other = Project::forceCreate(['name' => 'Orion', 'notes' => 'Private notes']);
    $schema = Schema::make()->subject($other)->components([
        TextInput::make('notes'),
        TextEntry::make('name'),
    ]);
    $projects = $this->projects->pages(['view' => ViewRecord::route('/{record}')->content($schema)]);
    Panel::make('app')->resources([$projects])->register();
    $this->get($projects->getUrl('view', ['record' => 1]), ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state.notes', 'Ready for review')
        ->assertJsonPath('props.page.schema.0.schema.1.props.state', 'Atlas')->assertDontSee('Orion');
});

it('rejects a separate form inside a view section with its own subject', function (): void {
    $this->withoutExceptionHandling();
    $view = ViewRecord::route('/{record}')->content([
        Section::make('Details')->key('details')->subject(['name' => 'Local'])->schema(static fn (): array => [
            Form::make('editor')->schema([TextInput::make('name')])
                ->submitUsing(static fn (): never => throw new LogicException('Unexpected submit')),
        ]),
    ]);
    $projects = $this->projects->pages(['view' => $view]);
    Panel::make('app')->resources([$projects])->register();
    $this->postJson($projects->getUrl('view', ['record' => 1]), ['component' => 'details.editor', 'method' => 'submit', 'state' => ['name' => 'Forged']]);
})->throws(LogicException::class, 'Provide fields or entries in the view schema instead of a separate form.');

class NamedProject extends Project
{
    protected $table = 'projects';

    public function getRouteKeyName(): string
    {
        return 'name';
    }
}

it('only links readable route keys that reach the view page', function (string $name, bool $readable, bool $linked): void {
    DB::table('projects')->update(['name' => $name]);
    $projects = Resource::make(NamedProject::class)->slug('projects')
        ->attributes([ResourceAttribute::make('name')->readable($readable), ResourceAttribute::make('notes')])
        ->table(Table::make()->columns([TextColumn::make('notes')]))
        ->pages(['index' => ListRecords::route('/'), 'archive' => ResourcePage::route('/archive'), 'view' => ViewRecord::route('/{record}')]);
    Panel::make('app')->resources([$projects])->register();
    $list = $this->get($projects->getUrl(), ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.records.0.key', '1');
    $open = $this->postJson($projects->getUrl(), ['component' => 'projects', 'method' => 'openRecord', 'arguments' => ['key' => '1']]);

    if ($linked) {
        $list->assertJsonPath('props.page.schema.0.props.records.0.hasRecordUrl', true);
        $open->assertOk()->assertJsonPath('result', $projects->getUrl('view', ['record' => $name]));
        $this->get($open->json('result'), ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.breadcrumbs.1.label', 'View');
    } else {
        $list->assertJsonMissingPath('props.page.schema.0.props.records.0.hasRecordUrl');
        $open->assertNotFound();
    }
})->with([['Atlas', true, true], ['2026/Atlas', true, false], ['archive', true, false], ['Confidential', false, false]]);

it('keeps rows outside custom route bindings unlinked', function (): void {
    $projects = new class(Project::class) extends Resource
    {
        public function getRecordRouteBindingEloquentQuery(): Builder
        {
            return parent::getRecordRouteBindingEloquentQuery()->where('name', 'Orion');
        }
    };
    $projects->table(Table::make()->columns([TextColumn::make('name')]))
        ->pages(['index' => ListRecords::route('/'), 'view' => ViewRecord::route('/{record}')]);
    Panel::make('app')->resources([$projects])->register();
    $this->get($projects->getUrl(), ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.records.0.key', '1')
        ->assertJsonMissingPath('props.page.schema.0.props.records.0.hasRecordUrl');
    $this->postJson($projects->getUrl(), ['component' => 'projects', 'method' => 'openRecord', 'arguments' => ['key' => '1']])->assertNotFound();
});

it('checks the destination query before offering a row or search result', function (bool $global): void {
    $projects = $this->projects->globallySearchable()->attributes([ResourceAttribute::make('name')->searchable()])
        ->actions([EditAction::make()])->pages([
            'index' => ListRecords::route('/'),
            'view' => ViewRecord::route('/{record}'),
            'edit' => EditRecord::route('/{record}/edit'),
        ]);
    $scope = static fn (Builder $query) => $query->when(request()->routeIs('*.view'), static fn (Builder $query) => $query->whereKeyNot(1));

    if ($global) {
        Project::addGlobalScope($scope);
    } else {
        $projects->modifyQueryUsing($scope);
    }

    Panel::make('app')->resources([$projects])->register();
    $this->get('/app/projects/1')->assertNotFound();
    $this->get('/app/projects', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.records.0.key', '1')
        ->assertJsonMissingPath('props.page.schema.0.props.records.0.hasRecordUrl');
    $this->postJson('/app/projects', ['component' => 'projects', 'method' => 'openRecord', 'arguments' => ['key' => '1']])->assertNotFound();
    $this->postJson('/app/dashboard', ['component' => 'filament:globalSearch', 'method' => 'getResults', 'arguments' => ['search' => 'Atlas']])
        ->assertOk()->assertJsonPath('result.0.results.0.url', '/app/projects/1/edit');
})->with(['global scope' => true, 'resource modifier' => false]);

it('binds custom page content and grouped header actions to the route record', function (): void {
    $view = new class('/{record}') extends ViewRecord
    {
        public function configureContent(Schema $schema): Schema
        {
            return $schema->components([Section::make('details')->schema([TextEntry::make('notes')])]);
        }

        public function getHeaderActions(): array
        {
            return [ActionGroup::make('tools')->actions(parent::getHeaderActions())];
        }
    };
    $projects = $this->projects->actions([EditAction::make()->authorize(static fn (): bool => ! request()->routeIs('*.edit') || request()->hasHeader('Editor'))])
        ->pages(['view' => $view, 'edit' => EditRecord::route('/{record}/change')]);
    Panel::make('app')->resources([$projects])->register();

    $url = $projects->getUrl('view', ['record' => 1]);
    $this->get($url, ['X-Inertia' => 'true'])->assertOk()->assertJsonMissingPath('props.page.headerActions.0.schema.0.props.url');
    $this->get($url, ['X-Inertia' => 'true', 'Editor' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.state', 'Ready for review')
        ->assertJsonPath('props.page.headerActions.0.schema.0.props.url', $projects->getUrl('edit', ['record' => 1]))
        ->assertJsonMissing(['type' => 'form']);
});

it('honors row overrides and page access when linking to view and edit pages', function (): void {
    $access = (object) ['view' => true, 'edit' => true];
    $projects = $this->projects->pages([
        'index' => ListRecords::route('/'),
        'view' => ViewRecord::route('/{record}')->authorizeAccess(static fn (): Response => $access->view && request()->route('record') === '1' ? Response::allow() : Response::deny()),
        'edit' => ResourcePage::route('/{record}/edit')->authorizeAccess(static fn (): Response => $access->edit && request()->is('app/projects/1/edit') ? Response::allow() : Response::deny()),
    ]);
    Panel::make('app')->resources([$projects])->register();
    $index = $projects->getUrl();
    $url = $projects->getUrl('view', ['record' => 1]);
    $open = ['component' => 'projects', 'method' => 'openRecord', 'arguments' => ['key' => '1']];

    $this->postJson($index, $open)->assertOk()->assertJsonPath('result', $url);
    $this->get($url, ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.headerActions.0.props.url', $projects->getUrl('edit', ['record' => 1]));
    $access->edit = false;
    $this->get($url, ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.headerActions.0.hidden', true);
    $access->view = false;
    $this->postJson($url, ['component' => 'form', 'method' => 'submit'])->assertForbidden();
    $this->postJson($index, $open)->assertNotFound();

    $access->view = true;
    $table = Table::make()->columns([TextColumn::make('name')])->recordUrl('/custom');
    $projects->table($table);
    $this->postJson($index, $open)->assertOk()->assertJsonPath('result', '/custom');
    $table->recordUrl(null);
    $this->postJson($index, $open)->assertNotFound();
    $projects->table(Table::make()->columns([TextColumn::make('name')])->recordActions([$projects->getAction('view')])->recordAction('view'));
    $this->get($index, ['X-Inertia' => 'true'])->assertOk()->assertJsonMissingPath('props.page.schema.0.props.records.0.hasRecordUrl')
        ->assertJsonPath('props.page.schema.0.props.records.0.recordAction', 'projects.recordActions-31.view');
});

it('links the view dialog footer to the authorized edit page from a resource table', function (): void {
    $projects = $this->projects->actions([ViewAction::make(), EditAction::make()])->pages([
        'index' => ListRecords::route('/'),
        'edit' => EditRecord::route('/{record}/change')->authorizeAccess(static fn (): Response => request()->hasHeader('Editor') ? Response::allow() : Response::deny()),
    ]);
    $projects->table(Table::make()->columns([TextColumn::make('name')])
        ->headerActions([$projects->getAction('view')->record(Project::findOrFail(1))])
        ->recordActions([$projects->getAction('view')]));
    Panel::make('app')->resources([$projects])->pages([Page::make('overview')->content([$projects->getTable()])])->register();
    $index = $projects->getUrl();
    $row = $this->postJson($index, ['component' => 'projects', 'method' => 'getRecords'])->assertOk()->json('result.records.0');
    $open = [...$this->open, 'component' => $row['recordActions'][0]['key'], 'table' => ['component' => 'projects', 'key' => $row['key']]];

    foreach ([$index, '/app/overview'] as $url) {
        $this->postJson($url, $open, ['Editor' => 'true'])->assertOk()
            ->assertJsonPath('result.schema.1.schema.0.props.url', $projects->getUrl('edit', ['record' => 1]))
            ->assertJsonMissingPath('result.schema.1.schema.0.props.surface')
            ->assertJsonMissingPath('result.schema.1.schema.0.props.cancelParentActions');
        $this->postJson($url, $open)->assertOk()->assertJsonPath('result.schema.1.schema.0.hidden', true);
    }

    $this->postJson('/app/overview', [...$this->open, 'component' => 'projects.headerActions.view'], ['Editor' => 'true'])->assertOk()
        ->assertJsonPath('result.schema.1.schema.0.props.url', $projects->getUrl('edit', ['record' => 1]));
});

it('keeps an explicit edit link in the view dialog footer', function (): void {
    $projects = $this->projects->actions([ViewAction::make(), EditAction::make()->url('/custom')]);
    $view = $projects->getAction('view')->subject(Project::findOrFail(1));
    Panel::make('app')->resources([$projects])->pages([Page::make('details')->content([$view])])->register();

    $this->postJson('/app/details', $this->open)->assertOk()
        ->assertJsonPath('result.schema.1.schema.0.props.url', '/custom')
        ->assertJsonMissingPath('result.schema.1.schema.0.props.cancelParentActions');
});

it('checks the resource scope before showing a query table row', function (): void {
    $this->projects->modifyQueryUsing(static fn (Builder $query) => $query->where('name', 'Atlas'))
        ->infolist(Schema::make()->components([TextEntry::make('notes')]));
    $table = Table::make()->query(Project::query())->columns([TextColumn::make('name')])
        ->recordActions([$this->projects->getAction('view')])->recordAction('view');
    Panel::make('app')->resources([$this->projects])->pages([Page::make('details')->content([$table])])->register();
    $row = $this->postJson('/app/details', ['component' => 'table', 'method' => 'getRecords'])->assertOk()->json('result.records.0');
    $open = [...$this->open, 'component' => $row['recordAction'], 'table' => ['component' => 'table', 'key' => $row['key']]];
    $this->postJson('/app/details', $open)->assertOk()->assertJsonPath('result.schema.0.props.state', 'Ready for review');
    DB::table('projects')->update(['name' => 'Orion']);
    $this->postJson('/app/details', $open)->assertNotFound();
});

it('reloads the subject, fills only readable fields and refuses a forged submission', function (): void {
    $record = Project::findOrFail(1);
    $record->name = 'Stale';
    $view = $this->projects->getAction('view')->subject($record);
    Panel::make('app')->resources([$this->projects])->pages([Page::make('details')->content([$view])])->register();
    app()->setLocale('ar');
    $this->get('/app/details', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.label', 'عرض');
    $this->postJson('/app/details', $this->open)->assertOk()->assertJsonPath('result.heading', 'عرض Atlas')
        ->assertJsonPath('result.schema.1.schema.0.props.label', 'إغلاق');
    app()->setLocale('en');
    $this->get('/app/details', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.label', $this->case['label'])
        ->assertSee($this->case['heading'])->assertDontSee('Ready for review');
    $this->postJson('/app/details', $this->open)->assertOk()
        ->assertJsonPath('result.schema.0.props.state', ['name' => 'Atlas', 'notes' => 'Ready for review', 'internal' => ''])
        ->assertJsonPath('result.schema.0.schema.0.props.disabled', true)
        ->assertJsonPath('result.schema.0.schema.1.props.disabled', true)
        ->assertJsonPath('result.schema.1.schema.0.props.label', $this->case['close'])
        ->assertJsonCount(1, 'result.schema.1.schema')->assertDontSee('private amount');

    foreach (['surface', 'applySurface'] as $method) {
        $this->postJson('/app/details', [
            'component' => 'view', 'method' => $method,
            'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
                'component' => 'form', 'method' => 'submit', 'state' => ['name' => 'Forged'], 'arguments' => (object) [],
            ]],
        ])->assertForbidden();
    }

    expect($record->fresh()->name)->toBe('Atlas');
    $this->projects->authorizeRecordUsing(static fn (): bool => false);
    $this->postJson('/app/details', $this->open)->assertStatus($this->case['denied']);
});

it('prefers entries and offers the registered edit action', function (): void {
    $allowed = true;
    $this->projects->infolist(Schema::make()->components([
        TextEntry::make('notes'),
        TextEntry::fromAttribute(ProjectAttribute::Cost),
        TextEntry::make('summary'),
        Action::make('history')->url(static fn (Project $subject): string => '/history/' . $subject->getKey()),
    ]))
        ->actions([
            ViewAction::make()->mutateRecordDataUsing(static fn (array $data): array => [...$data, 'notes' => strtoupper($data['notes']), 'summary' => "Project: {$data['name']}"]),
            EditAction::make()
                ->authorize(static function () use (&$allowed): bool {
                    return $allowed;
                }),
        ]);
    $view = $this->projects->getAction('view')->subject(Project::findOrFail(1));
    Panel::make('app')->resources([$this->projects])->pages([Page::make('details')->content([$view])])->register();
    $this->postJson('/app/details', $this->open)->assertOk()
        ->assertJsonPath('result.schema.0.type', 'text-entry')
        ->assertJsonPath('result.schema.0.props.state', 'READY FOR REVIEW')
        ->assertJsonPath('result.schema.2.props.state', 'Project: Atlas')
        ->assertJsonPath('result.schema.3.props.url', '/history/1')
        ->assertJsonMissing(['type' => 'form'])->assertJsonMissing(['disabled' => true])
        ->assertJsonPath('result.schema.4.schema.0.props.label', 'Edit')
        ->assertJsonPath('result.schema.4.schema.0.props.cancelParentActions', 'view')
        ->assertDontSee('private amount');

    DB::table('projects')->update(['name' => 'Orion']);
    $this->postJson('/app/details', $this->open)->assertOk()
        ->assertJsonPath('result.heading', 'View Orion')->assertJsonPath('result.schema.2.props.state', 'Project: Orion');
    $openEdit = ['component' => 'view', 'method' => 'surface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'footer.edit', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal'], 'state' => (object) [],
    ]]];
    $this->postJson('/app/details', $openEdit)->assertOk()->assertSee('Edit Orion')->assertSee('Ready for review');

    $allowed = false;
    $this->postJson('/app/details', $this->open)->assertOk()->assertJsonPath('result.schema.4.schema.0.hidden', true);
    $allowed = true;
    $this->projects->authorizeEditUsing(static fn (): bool => false);
    $this->postJson('/app/details', $this->open)->assertOk()->assertJsonPath('result.schema.4.schema.0.hidden', true);
    $this->postJson('/app/details', $openEdit)->assertNotFound();
});

it('detects a boolean cast for an icon entry in the modal', function (): void {
    $this->projects->infolist(Schema::make()->components([IconEntry::make('archived')]));
    $view = $this->projects->getAction('view')->subject(Project::findOrFail(1));
    Panel::make('app')->resources([$this->projects])->pages([Page::make('details')->content([$view])])->register();
    $this->postJson('/app/details', $this->open)->assertOk()
        ->assertJsonPath('result.schema.0.type', 'icon-entry')
        ->assertJsonPath('result.schema.0.props.boolean', true)
        ->assertJsonPath('result.schema.0.props.state', false);
});

it('keeps the record available to callbacks and filters related values after mutation', function (): void {
    DB::statement('alter table projects add column parent_id integer');
    DB::table('projects')->update(['parent_id' => 2]);
    DB::table('projects')->insert(['id' => 2, 'name' => 'Orion']);
    DB::table('projects')->insert(['id' => 3, 'parent_id' => 1, 'name' => 'Nova']);
    $this->projects->relationships(['parent', 'child']);
    $view = $this->projects->getAction('view')->subject(Project::findOrFail(1))
        ->schema([
            Select::make('parent_id')->relationship('parent', 'name')
                ->authorizeOptionUsing(static fn (Project $record): bool => $record->name === 'Orion')
                ->label(static fn (Project $subject): string => "Parent of {$subject->name}"),
            TextEntry::make('parent.name')->label(static fn (Project $subject): string => "Account for {$subject->name}"),
            TextEntry::make('parent.internal'),
            Section::make('Child')->relationship('child')->schema([
                TextInput::make('name')->helperText(static fn (Project $subject): string => "Project #{$subject->id}"),
            ]),
        ])
        ->mutateRecordDataUsing(static fn (array $data): array => [...$data, 'parent.internal' => 'Restored']);
    Panel::make('app')->resources([$this->projects])->pages([Page::make('details')->content([$view])])->register();
    $this->postJson('/app/details', $this->open)->assertOk()
        ->assertJsonPath('result.schema.0.schema.0.props.label', 'Parent of Atlas')
        ->assertJsonPath('result.schema.0.props.state.parent_id', '2')
        ->assertJsonPath('result.schema.0.schema.1.props.label', 'Account for Atlas')
        ->assertJsonPath('result.schema.0.schema.1.props.state', 'Orion')
        ->assertJsonPath('result.schema.0.schema.3.schema.0.props.helperText', 'Project #3')
        ->assertSee('Nova')
        ->assertDontSee('Restored')->assertDontSee('internal value');

    DB::table('projects')->where('id', 2)->update(['name' => 'Restricted']);
    $this->projects->relationships(['parent']);
    $this->postJson('/app/details', $this->open)->assertOk()->assertJsonPath('result.schema.0.props.state.parent_id', null)
        ->assertDontSee('Nova')->assertDontSee('Project #3');

    $this->projects->relationships(['child'])->attributes([ResourceAttribute::make('child.name')->readable(false)]);
    $this->postJson('/app/details', $this->open)->assertOk()->assertDontSee('Nova')->assertDontSee('Project #3');
});

it('shows only readable repeater fields and authorized linked options', function (): void {
    DB::statement('alter table projects add column parent_id integer');
    DB::statement('create table dependencies (project_id integer, dependency_id integer)');
    DB::table('projects')->insert([
        ['id' => 27, 'parent_id' => 1, 'name' => 'Nova', 'notes' => 'Confidential'],
        ['id' => 42, 'parent_id' => 1, 'name' => 'Iris', 'notes' => 'Confidential'],
    ]);
    DB::table('dependencies')->insert([['project_id' => 1, 'dependency_id' => 27], ['project_id' => 1, 'dependency_id' => 42]]);
    $this->projects->relationships(['children', 'dependencies'])->form(Schema::make()->components([
        Repeater::make('children')->relationship()->schema([
            TextInput::make('name')->helperText(static fn (Project $subject): string => "Child: {$subject->name}"),
            TextInput::make('notes'),
            TextInput::make('internal'),
        ]),
        Select::make('dependencies')->multiple()->relationship('dependencies', 'name')
            ->authorizeOptionUsing(static fn (Project $record): bool => $record->name === 'Nova'),
    ]))->attributes([
        ResourceAttribute::make('children.name'),
        ResourceAttribute::make('children.notes')->readable(false),
        ResourceAttribute::make('children.internal'),
        ResourceAttribute::make('dependencies.id'),
    ]);
    $view = $this->projects->getAction('view')->subject(Project::findOrFail(1));
    Panel::make('app')->resources([$this->projects])->pages([Page::make('details')->content([$view])])->register();
    $response = $this->postJson('/app/details', $this->open)->assertOk()
        ->assertJsonPath('result.schema.0.props.state.dependencies', ['27'])
        ->assertSee('Child: Iris')->assertDontSee('Confidential')->assertDontSee('internal value');
    expect($response->json('result.schema.0.props.state'))->toMatchArray(['children.0.name' => 'Nova', 'children.1.name' => 'Iris'])
        ->not->toContain(42, '42');

    DB::table('projects')->update(['parent_id' => null]);
    $this->projects->relationships(['children']);
    $this->postJson('/app/details', $this->open)->assertOk()
        ->assertJsonPath('result.schema.0.props.state.dependencies', [])
        ->assertJsonPath('result.schema.0.props.state.children', []);
});

it('fills the preview from the surrounding draft instead of mutating the record data', function (): void {
    $view = $this->projects->getAction('view')->subject(Project::findOrFail(1))
        ->mutateRecordDataUsing(static fn (): never => throw new LogicException('Unexpected mutation'))
        ->fillForm(['name' => Expression::state('title'), 'internal' => 'Restored']);
    Panel::make('app')->resources([$this->projects])->pages([
        Page::make('details')->content([Form::make('settings')->schema([TextInput::make('title'), $view])]),
    ])->register();
    $this->postJson('/app/details', [...$this->open, 'component' => 'settings.view', 'state' => ['title' => 'Draft']])
        ->assertOk()->assertJsonPath('result.schema.0.props.state.name', 'Draft')->assertDontSee('Restored');
});

it('uses a disabled form only when a dynamic section contains fields', function (): void {
    $view = $this->projects->getAction('view')->subject(Project::findOrFail(1))->schema([
        Section::make('Details')->schema(static fn (Project $subject): array => [
            $subject->name === 'Atlas' ? TextEntry::make('notes') : TextInput::make('notes'),
        ]),
        Section::make('Hidden')->hidden()->schema(static fn (): never => throw new LogicException('Unexpected hidden schema')),
    ]);
    Panel::make('app')->resources([$this->projects])->pages([Page::make('details')->content([$view])])->register();
    $this->postJson('/app/details', $this->open)->assertOk()->assertJsonMissing(['type' => 'form'])->assertSee('Ready for review');
    DB::table('projects')->update(['name' => 'Orion']);
    $this->postJson('/app/details', $this->open)->assertOk()->assertJsonPath('result.schema.0.props.state.notes', 'Ready for review')
        ->assertJsonPath('result.schema.0.schema.0.schema.0.props.disabled', true);
});

it('keeps title and transformed data within declared resource access', function (): void {
    $this->projects->attributes([
        ResourceAttribute::make('name')->readable(false),
        ResourceAttribute::fromAttribute(ProjectAttribute::Cost),
        ResourceAttribute::make('notes'),
    ]);
    $view = $this->projects->getAction('view')->subject(Project::findOrFail(1))
        ->schema(static fn (Project $record): array => [TextInput::make('name'), TextInput::make('cost'), TextInput::make('id'), TextInput::make('description')->attribute('notes')])
        ->mutateRecordDataUsing(static function (array $data, Project $record): array {
            expect($data)->toBe(['notes' => 'Ready for review']);

            return ['name' => 'Restored', 'cost' => 'Restored', 'id' => $record->id, 'notes' => 'Updated'];
        });
    Panel::make('app')->resources([$this->projects])->pages([Page::make('details')->content([$view])])->register();
    $this->get('/app/details', ['X-Inertia' => 'true'])->assertOk()->assertDontSee('Atlas');
    $this->postJson('/app/details', $this->open)->assertOk()
        ->assertJsonPath('result.schema.0.props.state', ['name' => '', 'cost' => '', 'id' => '', 'description' => 'Updated']);
});
