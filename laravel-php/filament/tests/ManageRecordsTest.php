<?php

namespace ManagingRecords;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\DataSource;
use Filament\Resources\Pages\ManageRecords;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Record;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class Project extends Model
{
    public $timestamps = false;
}

beforeEach(function (): void {
    $this->case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/record-dialogs.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table projects (id integer primary key, name text, archived integer default 0)');
    DB::table('projects')->insert($this->case['projects']);
    $this->actingAs(new GenericUser(['id' => 1]));
    $projects = Resource::make(Project::class)->recordTitleAttribute('name')->authorizeCreateUsing(static fn (): bool => true)
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('archived', false))
        ->form(Schema::make()->components([TextInput::make('name')->required()]))
        ->actions([CreateAction::make(), EditAction::make(), ViewAction::make()]);
    $perPage = $this->case['perPage'];
    $this->table = static fn (array $actions): Table => Table::make()->columns([TextColumn::make('name')])->defaultSort('name')
        ->paginated([$perPage])
        ->recordActions(array_map(static fn (string | Closure $action): Action => is_string($action) ? $projects->getAction($action) : $action($projects), $actions));
    $projects->table(($this->table)(['view', 'edit']))
        ->pages(['index' => ManageRecords::route('/')->headerActions([$projects->getAction('create')])]);
    $this->projects = $projects;
    Panel::make('app')->resources([$projects])->register();
});

it('opens a row dialog for a record on another page of the scoped list', function (): void {
    $page = $this->get($this->case['path'], ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $nodes = collect(Arr::dot($page['schema']));
    $table = $nodes->search('table', true);
    expect($page['breadcrumbs'] ?? [])->toBe([])
        ->and($table)->not->toBeFalse();
    $component = $nodes[str_replace('.type', '.key', $table)];
    $linked = $this->case['linked'];

    $record = $this->postJson($this->case['path'], ['component' => $component, 'method' => 'getRecord', 'arguments' => ['key' => $linked['key'], 'linked' => true]])
        ->assertOk()->assertJsonPath('result.record.key', $linked['key'])->json('result.record');
    $actions = collect(Arr::dot($record['recordActions']));
    // Without `linked`, a request finds only the displayed page's records.
    $this->postJson($this->case['path'], ['component' => $component, 'method' => 'getRecord', 'arguments' => ['key' => $linked['key']]])
        ->assertOk()->assertJsonPath('result.record', null);

    $opened = collect([$record['recordActions'], $page['headerActions']])
        ->flatMap(static fn (array $tree): array => collect(Arr::dot($tree))
            ->filter(static fn (mixed $value, string $path): bool => str_ends_with($path, 'props.actionName'))
            ->mapWithKeys(static fn (string $name, string $path): array => [$name => Arr::dot($tree)[str_replace('actionName', 'openFromUrl', $path)] ?? null])
            ->all());

    foreach ($this->case['openFromUrl'] as $name) {
        expect($opened[$name] ?? null)->toBeTrue();
    }

    $edit = $actions->first(static fn (mixed $value): bool => is_string($value) && str_ends_with($value, '.edit'));
    $open = ['component' => $edit, 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal'], 'table' => ['component' => $component, 'key' => $linked['key'], 'linked' => true]];
    $this->postJson($this->case['path'], $open)->assertOk()
        ->assertJsonPath('result.heading', $linked['heading'])
        ->assertJsonPath('result.schema.0.props.state.name', $linked['name']);

    foreach ($this->case['unavailable'] as $key) {
        $this->postJson($this->case['path'], ['component' => $component, 'method' => 'getRecord', 'arguments' => ['key' => $key, 'linked' => true]])
            ->assertOk()->assertJsonPath('result.record', null);
        $this->postJson($this->case['path'], [...$open, 'table' => [...$open['table'], 'key' => $key]])->assertNotFound();
    }
});

it('links a search result to the record dialog when the resource has no record pages', function (): void {
    $search = $this->case['search'];
    $this->projects->globallySearchable()->globallySearchableAttributes(['name']);
    $urls = fn (): array => array_column($this->postJson($this->case['path'], [
        'component' => 'filament:globalSearch', 'method' => 'getResults', 'arguments' => ['search' => $search['query']], 'state' => (object) [],
    ])->assertOk()->json('result.0.results') ?? [], 'url');

    expect($urls())->toBe([$search['url']]);
    $this->projects->table(($this->table)(['edit']));
    expect($urls())->toBe([$search['withoutViewUrl']]);
    $this->projects->authorizeEditUsing(static fn (): bool => false);
    expect($urls())->toBe([]);
});

it('opens the view dialog, then the edit dialog, when a row is clicked', function (?string $expected, array $actions, ?Closure $configure = null): void {
    $table = ($this->table)($actions);
    $this->projects->table($configure === null ? $table : $configure($table));
    $page = $this->get($this->case['path'], ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $nodes = collect(Arr::dot($page['schema']));
    $component = $nodes[str_replace('.type', '.key', $nodes->search('table', true))];

    $recordAction = $this->postJson($this->case['path'], ['component' => $component, 'method' => 'getRecord', 'arguments' => ['key' => $this->case['linked']['key'], 'linked' => true]])
        ->assertOk()->json('result.record.recordAction');

    expect($recordAction === null ? null : str($recordAction)->afterLast('.')->toString())->toBe($expected);
})->with([
    'view first' => ['view', ['edit', 'view']],
    'edit without view' => ['edit', ['edit']],
    'hidden view' => ['edit', [static fn (Resource $projects): Action => $projects->getAction('view')->hidden(), 'edit']],
    'view link' => ['edit', [static fn (): Action => Action::make('view')->url('/elsewhere'), 'edit']],
    'explicit action' => ['edit', ['view', 'edit'], static fn (Table $table): Table => $table->recordAction('edit')],
    'explicit opt-out' => [null, ['view', 'edit'], static fn (Table $table): Table => $table->recordAction(null)],
    'record URL' => [null, ['view', 'edit'], static fn (Table $table): Table => $table->recordUrl('/elsewhere')],
]);

it('keeps the view page link instead of a default row dialog', function (): void {
    $projects = Resource::make(Project::class)->recordTitleAttribute('name')
        ->form(Schema::make()->components([TextInput::make('name')]))
        ->actions([ViewAction::make()]);
    $projects->table(Table::make()->columns([TextColumn::make('name')])->recordActions([$projects->getAction('view')]))
        ->pages(['index' => ManageRecords::route('/'), 'view' => ViewRecord::route('/{record}')]);
    Panel::make('views')->resources([$projects])->register();
    $page = $this->get('/views/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $nodes = collect(Arr::dot($page['schema']));
    $component = $nodes[str_replace('.type', '.key', $nodes->search('table', true))];

    $this->postJson('/views/projects', ['component' => $component, 'method' => 'getRecords'])
        ->assertOk()
        ->assertJsonPath('result.records.0.hasRecordUrl', true)
        ->assertJsonMissingPath('result.records.0.recordAction');
});

it('opens a row dialog for a data source record on another page', function (): void {
    $rows = collect($this->case['projects'])->reject(static fn (array $project): bool => $project['archived'])
        ->mapWithKeys(static fn (array $project): array => [(string) $project['id'] => ['name' => $project['name']]])->all();
    $projects = Resource::fromSource(DataSource::make('projects')->list(RecordList::make()->paginated([$this->case['perPage']]))->records(static fn (): array => $rows)->updateUsing(static fn (Record $record): Record => $record))
        ->attributes([Attribute::make('name')])->recordTitleAttribute('name')
        ->form(Schema::make()->components([TextInput::make('name')]))
        ->actions([EditAction::make()]);
    $projects->table(Table::make()->columns([TextColumn::make('name')])->recordActions([$projects->getAction('edit')]))
        ->pages(['index' => ManageRecords::route('/')]);
    Panel::make('sources')->resources([$projects])->register();
    $page = $this->get('/sources/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $nodes = collect(Arr::dot($page['schema']));
    $component = $nodes[str_replace('.type', '.key', $nodes->search('table', true))];
    $getRecord = fn (array $arguments): mixed => $this->postJson('/sources/projects', ['component' => $component, 'method' => 'getRecord', 'arguments' => $arguments])->assertOk()->json('result.record');

    expect($getRecord(['key' => $this->case['linked']['key'], 'linked' => true])['key'] ?? null)->toBe($this->case['linked']['key'])
        ->and($getRecord(['key' => $this->case['linked']['key']]))->toBeNull();

    foreach ($this->case['unavailable'] as $key) {
        expect($getRecord(['key' => $key, 'linked' => true]))->toBeNull();
    }
});
