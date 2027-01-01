<?php

namespace Bulk;

use Filament\Actions\Action;
use Filament\Actions\ActionFailed;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Contracts\HasAttribute;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\QueryBuilder\Constraints\TextConstraint;
use Filament\Resources\Attribute;
use Filament\Resources\Filters\QueryBuilder;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Filters\TextFilter;
use Filament\Resources\InvalidSelection;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ListTab;
use Filament\Resources\Record;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Modal;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Filament\Testing\TestPage;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\AssertionFailedError;
use RuntimeException;

use function Filament\Testing\page;

class Project extends Model
{
    public $timestamps = false;
}

class SettleProjects
{
    public array $calls = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public function __invoke(Collection $records, array $data, GenericUser $user, Action $action): void
    {
        $this->calls[] = [$records->modelKeys(), $data, $user->getAuthIdentifier(), DB::transactionLevel()];

        foreach ($records as $record) {
            $record->status = 'settled';
            $record->saveOrFail();
        }

        match ($data['effect'] ?? null) {
            'failure' => throw new ActionFailed,
            'report' => $action->failure('Failed'),
            'partial' => $action->partialSuccess('Uncertain'),
            'cancel' => $action->cancel(),
            'halt' => $action->halt(false),
            'rollback' => DB::rollBack(),
            'commit' => DB::afterCommit(static fn (): never => throw new ActionFailed),
            'lost' => throw new RuntimeException('Lost response.'),
            default => null,
        };
    }
}

class ArchiveProject
{
    /** @param array<string, mixed> $data */
    public function __invoke(Project $project, array $data): void
    {
        if ($project->id === 4) {
            throw new AuthorizationException;
        }

        abort_if($project->id === 2, 403);

        $project->status = $data['status'] ?? 'archived';
        $project->saveOrFail();

        if ($project->id === 9) {
            DB::afterCommit(static fn (): never => throw new ActionFailed);
        }

        if ($project->id === 5) {
            throw new ActionFailed;
        }

        if ($project->id === 7) {
            throw new RuntimeException('Lost the response from the archive service.');
        }
    }
}

beforeEach(function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/bulk-actions.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table projects (id integer primary key, status varchar(20), version integer default 1)');

    foreach (['open', 'closed'] as $status) {
        foreach ($this->case[$status] as $key) {
            DB::table('projects')->insert(['id' => $key, 'status' => $status]);
        }
    }

    $this->projects = Resource::make(Project::class)
        ->attributes([Attribute::make('status')])
        ->list(RecordList::make()->filters([TextFilter::make('status')])->paginated([$this->case['pageSize']]))
        ->actions([Action::make('archive')->action(ArchiveProject::class)]);
    $this->filters = ['status' => 'open'];
    $this->data = ['status' => 'archived'];
});

it('calls grouped bulk actions on records selected across pages', function (string $locale, string $message, ?string $override = null): void {
    app()->setLocale($locale);

    if ($override !== null) {
        Lang::addLines(['table.bulk_actions.feedback.incomplete' => $override], $locale, 'filament-tables');
    }

    $this->projects->table(Table::make()->columns([TextColumn::make('status')->searchable(isIndividual: true)])
        ->recordActions([Action::make('inspect')->action(static fn (Project $record): int => $record->id)])
        ->toolbarActions(ActionGroup::make('bulk')->actions([BulkAction::make('archive')])));
    Panel::make('admin')->resources([$this->projects])->pages([Page::make('overview')->content([$this->projects->getTable()])])->register();

    $archive = TestAction::make('archive')->table()->bulk();
    page($this, '/admin/overview')
        ->assertActionExists($archive)
        ->assertActionHidden($archive)
        ->assertActionDoesNotExist('archive')
        ->filterTable('status', 'open')
        ->searchTable('op')
        ->nextTablePage()
        ->selectTableRecords([3])
        ->searchTableColumns(['status' => 'en'])
        ->assertActionHidden($archive)
        ->selectTableRecords([1])
        ->nextTablePage()
        ->callAction(TestAction::make('inspect')->table(3))
        ->assertActionOutcome('success')
        ->assertActionVisible($archive)
        ->selectTableRecords([4])
        ->assertActionVisible($archive)
        ->callAction($archive)
        ->assertActionOutcome('partialSuccess')
        ->assertNotified($message)
        ->assertActionHidden($archive)
        ->assertCountTableRecords(7)
        ->assertCanSeeTableRecords([4])
        ->previousTablePage()
        ->selectTableRecords([3])
        ->callAction($archive)
        ->assertActionOutcome('success');

    expect(Project::where('status', 'archived')->orderBy('id')->pluck('id')->all())->toBe([1, 3]);
})->with([
    ['en', '1 of 2 records completed. Review the results by record before continuing.'],
    ['ar', 'اكتمل الإجراء على 1 من أصل 2. راجع نتيجة كل سجل قبل المتابعة.'],
    ['en', 'Archived 1 of 2', '{1} Unable to archive|[2,*] Archived :completed of :count'],
    ['ar-EG', 'اكتمل 1 من 2', 'لا سجلات|سجل واحد|اكتمل :Completed من :COUNT|سجلات|سجلًا|سجل'],
]);

it('does not offer selection when the only bulk action is hidden', function (): void {
    $this->projects->table(Table::make()->columns([TextColumn::make('status')])
        ->toolbarActions([BulkAction::make('archive')->hidden()]));
    Panel::make('admin')->resources([$this->projects])->pages([Page::make('overview')->content([$this->projects->getTable()])])->register();

    $page = page($this, '/admin/overview')->assertActionHidden(TestAction::make('archive')->table()->bulk());
    expect(fn (): TestPage => $page->selectTableRecords([1]))->toThrow(AssertionFailedError::class);
});

it('keeps a bulk action dialog open only while its selection still exists', function (bool $keep): void {
    $this->projects->table(Table::make()->columns([TextColumn::make('status')])
        ->toolbarActions([BulkAction::make('archive')->schema([TextInput::make('status')->required()])
            ->modal(static fn (Modal $modal): Modal => $modal->closeAfterSubmit(false))->deselectRecordsAfterCompletion(! $keep)]));
    Panel::make('admin')->resources([$this->projects])->pages([Page::make('overview')->content([
        Form::make('edit')->schema([TextInput::make('note'), $this->projects->getTable()]),
    ])])->register();

    $archive = TestAction::make('archive')->table()->bulk();
    $page = page($this, '/admin/overview')
        ->fillForm(['note' => 'Draft'])
        ->selectTableRecords([2])
        ->selectTableRecords([])
        ->selectTableRecords([Project::findOrFail(1)])
        ->callAction($archive, data: ['status' => 'reviewed'])
        ->assertActionOutcome('success');

    if ($keep) {
        $page->assertActionMounted($archive)->unmountAction()->assertActionVisible($archive);
    } else {
        $page->assertActionNotMounted()->assertActionHidden($archive);
    }

    $page
        ->assertSchemaStateSet(['note' => 'Draft'])
        ->assertTableColumnStateSet('status', 'reviewed', record: 1);
})->with([true, false]);

it('does not reload a table hidden by its own bulk action', function (): void {
    $this->projects->table(Table::make()->columns([TextColumn::make('status')])
        ->hidden(static fn (): bool => Project::where('status', 'archived')->exists())
        ->toolbarActions([BulkAction::make('archive')]));
    Panel::make('admin')->resources([$this->projects])->pages([Page::make('overview')->content([
        Form::make('edit')->schema([$this->projects->getTable()]),
    ])])->register();

    page($this, '/admin/overview')->selectTableRecords([1])
        ->callAction(TestAction::make('archive')->table()->bulk())
        ->assertActionOutcome('success')
        ->assertSchemaComponentHidden('projects');
});

it('shares table selection and bulk results', function (array $case): void {
    $keep = $case['keep'] ?? false;
    $this->projects->table(Table::make()->columns([TextColumn::make('status')->searchable(isIndividual: true)])
        ->sort('newest', query: static fn (Builder $query) => $query->orderByDesc('id'))
        ->toolbarActions(ActionGroup::make('bulk')->actions([
            BulkAction::make('archive')->deselectRecordsAfterCompletion(static fn (): bool => ! $keep),
        ]))
        ->checkIfRecordIsSelectableUsing(static fn (Record $record): bool => (string) $record->key !== '3')
        ->paginationMode(isset($case['mode']) ? PaginationMode::Simple : PaginationMode::Default)
        ->maxSelectableRecords(static fn (): ?int => $case['maximum'] ?? null)
        ->selectCurrentPageOnly($case['pageOnly'] ?? false)
        ->deselectAllRecordsWhenFiltered(! $keep));
    Panel::make('admin')->resources([$this->projects])->pages([Page::make('overview')->content([$this->projects->getTable()])])->register();
    $this->get('/admin/overview', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonFragment(['bulk' => true]);
    $token = null;

    foreach ($case['steps'] as $step) {
        $arguments = $step['arguments'] + ['filters' => $this->filters];

        if ($token !== null) {
            $arguments['selection'] = $token;
        }
        $response = $this->postJson('/admin/overview', ['component' => 'projects', 'method' => 'getRecords', 'arguments' => $arguments]);

        if (isset($step['status'])) {
            $response->assertStatus($step['status']);

            if (isset($step['message'])) {
                $response->assertJsonValidationErrors(['arguments.selection' => $step['message']]);
            }

            continue;
        }
        $result = $response->assertOk()->json('result');
        $token = $result['recordSelection']['token'] ?? null;
        expect($result['recordSelection']['count'] ?? 0)->toBe($step['count'])
            ->and($result['recordSelection']['all'] ?? false)->toBe($step['all'] ?? false)
            ->and($result['recordSelection']['excluded'] ?? 0)->toBe($step['excluded'] ?? 0);

        if (isset($case['mode'])) {
            expect($result)->not->toHaveKey('total');
        }

        if (isset($step['selected'])) {
            expect(array_column(array_filter($result['records'], static fn (array $record): bool => $record['selected'] ?? false), 'key'))->toBe($step['selected']);
        }
    }

    if (isset($case['results'])) {
        Project::whereKey(9)->update(['status' => 'open']);
        $this->postJson('/admin/overview', [
            'component' => 'projects.toolbarActions.bulk.archive', 'method' => 'action',
            'table' => ['component' => 'projects', 'selection' => $token, ...array_intersect_key($arguments, array_flip(['filters', 'search', 'columnSearches']))],
        ])->assertOk()->assertJsonPath('result.deselectRecordsAfterCompletion', ! $keep)->assertJsonPath('result.bulkResults', $case['results']);
    }
})->with(static function (): iterable {
    foreach (json_decode(file_get_contents(__DIR__ . '/../../../conformance/table-selection.json'), true, flags: JSON_THROW_ON_ERROR)['cases'] as $case) {
        yield $case['name'] => [$case];
    }
});

it('rechecks search permission before each write even after clearing a retained search', function (bool $keep): void {
    $matches = static fn (Builder $query, string $search) => $query->where('status', $search);
    $this->projects->list(RecordList::make()->paginated([5]))->table(Table::make()->columns([
        TextColumn::make('status')->searchable(static fn (): bool => Project::findOrFail(1)->status === 'open', query: $matches, isIndividual: true),
        TextColumn::make('summary')->state('Project')->searchable(static fn (): bool => Project::findOrFail(1)->status !== 'open', query: $matches),
    ])->toolbarActions([BulkAction::make('archive')])->deselectAllRecordsWhenFiltered(! $keep));
    Panel::make('admin')->resources([$this->projects])->pages([Page::make('overview')->content([$this->projects->getTable()])])->register();
    $search = $keep ? ['columnSearches' => ['status' => 'open']] : ['search' => 'open'];
    $token = $this->postJson('/admin/overview', [
        'component' => 'projects', 'method' => 'getRecords', 'arguments' => $search + ['select' => ['1', '3']],
    ])->assertOk()->json('result.recordSelection.token');
    $this->postJson('/admin/overview', [
        'component' => 'projects.toolbarActions.archive', 'method' => 'action',
        'table' => ['component' => 'projects', 'selection' => $token] + ($keep ? [] : $search),
    ])->assertOk()->assertJsonPath('result.bulkResults', [
        ['key' => '1', 'status' => 'completed'],
        ['key' => '3', 'status' => 'rejected'],
    ]);
    expect(Project::findOrFail(3)->status)->toBe('open');
})->with([false, true]);

it('binds a retained selection to the active tab and rechecks its list and query before writing', function (): void {
    $this->projects->table(Table::make()->columns([TextColumn::make('status')])
        ->toolbarActions([BulkAction::make('archive')])->deselectAllRecordsWhenFiltered(false))
        ->lists(['early' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('id', '<', 7)->where('version', 1))])
        ->pages(['index' => ListRecords::route('/')->tabs([
            'all' => ListTab::make()->list('early'),
            'open' => ListTab::make()->list('early')->modifyQueryUsing(static fn (Builder $query) => $query->where('status', 'open')->whereNotIn('id', [2, 4, 5])),
        ])]);
    Panel::make('admin')->resources([$this->projects])->register();
    $page = $this->get('/admin/projects?tab=all', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $component = $page['schema'][0]['key'];
    $read = fn (array $arguments) => $this->postJson($page['methodsUrl'], ['component' => $component, 'method' => 'getRecords', 'arguments' => $arguments])->assertOk();
    $token = $read(['tab' => 'open', 'selectAll' => true])->assertJsonPath('result.recordSelection.count', 3)->json('result.recordSelection.token');
    $read(['tab' => 'open', 'selection' => $token])->assertJsonPath('result.recordSelection.count', 3);
    $read(['tab' => 'all', 'selection' => $token])->assertJsonMissingPath('result.recordSelection');
    $run = fn (string $tab) => $this->postJson($page['methodsUrl'], [
        'component' => "{$component}.toolbarActions.archive", 'method' => 'action',
        'table' => ['component' => $component, 'selection' => $token, 'tab' => $tab],
    ]);
    $run('all')->assertConflict();
    Project::whereKey(1)->update(['version' => 2]);
    Project::whereKey(3)->update(['status' => 'closed']);
    $run('open')->assertOk()->assertJsonPath('result.bulkResults', [
        ['key' => '1', 'status' => 'rejected'],
        ['key' => '3', 'status' => 'rejected'],
        ['key' => '6', 'status' => 'completed'],
    ]);
});

it('rechecks a frozen query selection before calling an inline bulk action once', function (): void {
    $calls = [];
    $policy = new class
    {
        public function view(GenericUser $user, Project $record): bool
        {
            return $record->id !== (int) request()->header('Denied');
        }
    };
    Gate::policy(Project::class, $policy::class);
    $table = Table::make()->query(static fn (): Builder => Project::query()->where('id', '<=', (int) request()->header('Limit', '9')))
        ->columns([TextColumn::make('status')->searchable(), TextColumn::make('version')])
        ->filters([TextFilter::make('version')])->paginated([2])
        ->checkIfRecordIsSelectableUsing(static fn (Record $record): bool => $record->key !== (int) request()->header('Locked'))
        ->toolbarActions([BulkAction::make('archive')->action(static function (Collection $records) use (&$calls): void {
            $calls[] = $records->modelKeys();
            $records->each(static fn (Project $project) => $project->forceFill(['status' => 'archived'])->saveOrFail());
        })]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $state = ['search' => 'open', 'filters' => ['version' => '1']];
    $read = fn (array $arguments) => $this->postJson('/admin/overview', [
        'component' => 'table', 'method' => 'getRecords', 'arguments' => $arguments + $state,
    ], ['Denied' => '1', 'Locked' => '2']);
    $read(['select' => ['1']])->assertUnprocessable();
    $token = $read(['selectAll' => true])->assertOk()->assertJsonPath('result.recordSelection.count', 6)->json('result.recordSelection.token');
    $selection = $read(['selection' => $token, 'page' => 2, 'deselect' => ['3']])->assertOk()
        ->assertJsonPath('result.recordSelection.excluded', 1)->json('result.recordSelection.token');
    Project::whereKey(4)->update(['version' => 2]);
    Project::whereKey(5)->update(['status' => 'closed']);
    Project::whereKey(9)->update(['status' => 'open']);
    $run = fn (array $overrides) => $this->postJson('/admin/overview', [
        'component' => 'table.toolbarActions.archive', 'method' => 'action', 'arguments' => ['records' => ['1', '9']],
        'table' => ['component' => 'table', 'selection' => $selection] + $overrides + $state,
    ], ['Denied' => '6', 'Limit' => '7']);
    $run(['search' => 'closed'])->assertConflict();
    $run([])->assertOk()->assertJsonPath('result.bulkResults.*.status', ['rejected', 'rejected', 'rejected', 'completed', 'rejected']);
    expect($calls)->toBe([[7]])
        ->and(Project::where('status', 'archived')->pluck('id')->all())->toBe([7]);
});

it('passes the selected models and validated form to a grouped query bulk action', function (): void {
    $bulk = BulkAction::make('archive')->schema([TextInput::make('status')->required()])
        ->action(static function (Collection $records, array $data): void {
            $records->each(static fn (Project $project) => $project->forceFill(['status' => $data['status']])->saveOrFail());
        });
    $table = Table::make()->query(Project::query())->columns([TextColumn::make('status')])->paginated([2])
        ->headerActions(ActionGroup::make('tools')->actions(static fn (): array => [$bulk]));
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $action = TestAction::make('archive')->table()->bulk();
    page($this, '/admin/overview')->selectTableRecords([1])->nextTablePage()->selectTableRecords([3])
        ->callAction($action, data: ['status' => 'reviewed'])->assertActionOutcome('success')->assertActionHidden($action);
    expect(Project::where('status', 'reviewed')->orderBy('id')->pluck('id')->all())->toBe([1, 3]);
});

it('keeps registered resource restrictions and record identity for inline bulk actions', function (): void {
    $seen = [];
    $this->projects->modifyQueryUsing(static fn (Builder $query) => $query->where('id', '<=', 4))
        ->authorizeRecordUsing(static fn (Project $record): bool => $record->id !== (int) request()->header('Denied'))
        ->generationUsing(static fn (Project $record): int => $record->version)
        ->table(Table::make()->columns([TextColumn::make('status')])
            ->toolbarActions([BulkAction::make('review')->action(static function (Collection $records) use (&$seen): void {
                $seen = $records->modelKeys();
            })]));
    Panel::make('admin')->resources([$this->projects])->pages([Page::make('overview')->content([$this->projects->getTable()])])->register();
    $token = $this->postJson('/admin/overview', [
        'component' => 'projects', 'method' => 'getRecords', 'arguments' => ['selectAll' => true],
    ], ['Denied' => '1'])->assertOk()->assertJsonPath('result.recordSelection.count', 3)->json('result.recordSelection.token');
    Project::whereKey(3)->update(['version' => 2]);
    $this->postJson('/admin/overview', [
        'component' => 'projects.toolbarActions.review', 'method' => 'action',
        'table' => ['component' => 'projects', 'selection' => $token],
    ], ['Denied' => '2'])->assertOk()->assertJsonPath('result.bulkResults.*.status', ['rejected', 'rejected', 'completed']);
    expect($seen)->toBe([4]);
});

it('binds a query selection to the model, connection and host', function (): void {
    $alternate = new class extends Project
    {
        protected $table = 'projects';
    };
    config(['database.connections.archive' => config('database.connections.' . config('database.default'))]);
    DB::connection('archive')->statement('create table projects (id integer primary key, status text)');
    DB::connection('archive')->table('projects')->insert(['id' => 1, 'status' => 'open']);
    $table = Table::make()->query(static fn (): Builder => match (request()->header('Source')) {
        'archive' => Project::on('archive'),
        'alternate' => $alternate->newQuery(),
        default => Project::query(),
    })->columns([TextColumn::make('status')])
        ->toolbarActions([BulkAction::make('archive')->action(static fn (): never => throw new LogicException('Unexpected run.'))]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
    $token = $this->postJson('/admin/overview', ['component' => 'table', 'method' => 'getRecords', 'arguments' => ['select' => ['1']]])
        ->assertOk()->json('result.recordSelection.token');
    $request = ['component' => 'table.toolbarActions.archive', 'method' => 'action', 'table' => ['component' => 'table', 'selection' => $token]];
    $this->postJson('/admin/overview', $request, ['Source' => 'archive'])->assertConflict();
    $this->postJson('/admin/overview', $request, ['Source' => 'alternate'])->assertConflict();
    $this->postJson('http://other.example.test/admin/overview', $request)->assertConflict();
});

it('rejects bulk actions on custom records at registration', function (): void {
    Panel::make('admin')->pages([Page::make('overview')->content([
        Table::make()->records(static fn (): array => [])->columns([TextColumn::make('status')])
            ->toolbarActions([BulkAction::make('archive')]),
    ])])->register();
})->throws(LogicException::class, 'Bulk actions and list tabs require a table query.');

it('rejects a bulk action when a custom records table resolves a dynamic group', function (): void {
    $this->withoutExceptionHandling();
    Panel::make('admin')->pages([Page::make('overview')->content([
        Table::make()->records(static fn (): array => [])->columns([TextColumn::make('status')])
            ->headerActions(ActionGroup::make('tools')->actions(static fn (): array => [BulkAction::make('archive')])),
    ])])->register();

    $this->get('/admin/overview', ['X-Inertia' => 'true']);
})->throws(LogicException::class, 'Bulk actions and list tabs require a table query.');

it('does not allow replacing the registered handler on a bulk placement', function (): void {
    $this->withoutExceptionHandling();
    $this->projects->table(Table::make()->columns([TextColumn::make('status')])
        ->toolbarActions([BulkAction::make('archive')->action(static fn () => null)]));
    Panel::make('admin')->resources([$this->projects])->pages([Page::make('overview')->content([$this->projects->getTable()])])->register();
    page($this, '/admin/overview')->selectTableRecords([1])->callAction(TestAction::make('archive')->table()->bulk());
})->throws(LogicException::class, 'The bulk action cannot replace the registered action [archive].');

it('returns committed results inside a modal even if the completion setting fails', function (): void {
    $this->projects->table(Table::make()->columns([TextColumn::make('status')])
        ->toolbarActions([BulkAction::make('archive')->deselectRecordsAfterCompletion(static fn (): never => throw new RuntimeException)]));
    Panel::make('admin')->resources([$this->projects])->pages([Page::make('overview')->content([
        Action::make('open')->modal(Modal::make()->schema([$this->projects->getTable()])),
    ])])->register();
    $call = fn (string $method, array $request) => $this->postJson('/admin/overview', [
        'component' => 'open', 'method' => $method,
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => $request + ['state' => (object) [], 'arguments' => (object) []]],
    ])->assertOk();
    $token = $call('readSurface', [
        'component' => 'projects', 'method' => 'getRecords', 'arguments' => ['select' => ['1']],
    ])->json('result.result.recordSelection.token');
    $call('surface', [
        'component' => 'projects.toolbarActions.archive', 'method' => 'action',
        'table' => ['component' => 'projects', 'selection' => $token],
    ])->assertJsonPath('result.result.deselectRecordsAfterCompletion', true)
        ->assertJsonPath('result.result.bulkResults', [['key' => '1', 'status' => 'completed']]);
    expect(Project::findOrFail(1)->status)->toBe('archived');
});

it('rechecks eligibility and applies the validated modal input only to the frozen records', function (): void {
    $this->projects->list(RecordList::make()->paginated([5]))->table(Table::make()->columns([TextColumn::make('status')])
        ->toolbarActions([BulkAction::make('archive')->schema([TextInput::make('status')->required()])])
        ->checkIfRecordIsSelectableUsing(static fn (Record $record): bool => $record->attributes['status'] === 'open'));
    Panel::make('admin')->resources([$this->projects])->pages([Page::make('overview')->content([$this->projects->getTable()])])->register();
    $token = $this->postJson('/admin/overview', [
        'component' => 'projects', 'method' => 'getRecords', 'arguments' => ['select' => ['1', '3']],
    ])->assertOk()->json('result.recordSelection.token');
    $submit = fn (string $status) => $this->postJson('/admin/overview', [
        'component' => 'projects.toolbarActions.archive', 'method' => 'applySurface',
        'table' => ['component' => 'projects', 'selection' => $token],
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['status' => $status], 'arguments' => (object) [],
        ]],
    ]);
    $submit('')->assertOk()->assertJsonStructure(['result' => ['errors' => ['status']]]);
    Project::whereKey(3)->update(['status' => 'closed']);
    $submit('reviewed')->assertOk()->assertJsonPath('result.result.bulkResults', [
        ['key' => '1', 'status' => 'completed'], ['key' => '3', 'status' => 'rejected'],
    ]);
    expect(Project::where('status', 'reviewed')->pluck('id')->all())->toBe([1]);
});

it('binds the selection to the caller, table and current cursor', function (): void {
    $this->projects->table(Table::make()->columns([TextColumn::make('status')])
        ->toolbarActions([BulkAction::make('archive')])->paginationMode(PaginationMode::Cursor)->selectCurrentPageOnly());
    Panel::make('admin')->resources([$this->projects])->pages([Page::make('overview')->content([
        $this->projects->getTable(), $this->projects->getTable()->key('other'),
    ])])->register();
    $read = ['component' => 'projects', 'method' => 'getRecords'];
    $first = $this->postJson('/admin/overview', $read + ['arguments' => ['select' => ['1']]])->assertOk()->json('result');
    $selection = ['selection' => $first['recordSelection']['token']];
    $next = ['cursor' => $first['nextCursor']];
    $this->postJson('/admin/overview', $read + ['arguments' => $selection + $next])->assertOk()->assertJsonMissingPath('result.recordSelection');
    $submit = fn (string $component, array $arguments) => $this->postJson('/admin/overview', [
        'component' => "{$component}.toolbarActions.archive", 'method' => 'action',
        'table' => ['component' => $component] + $arguments,
    ]);
    $submit('projects', $selection + $next)->assertConflict();
    $submit('other', $selection)->assertConflict();
    $submit('projects', [])->assertConflict();
    $submit('projects', ['selection' => str_repeat('x', 40)])->assertConflict();
    $this->actingAs(new GenericUser(['id' => 2]));
    $submit('projects', $selection)->assertConflict();
    expect(Project::findOrFail(1)->status)->toBe('open');
    $this->actingAs(new GenericUser(['id' => 1]));
    $submit('projects', $selection)->assertOk()->assertJsonPath('result.bulkResults', [['key' => '1', 'status' => 'completed']]);
});

it('does not run a replacement handler on a copy of a registered action', function (): void {
    $replacement = new class
    {
        public function __invoke(Project $record): void
        {
            $record->delete();
        }
    };
    $selection = $this->projects->selectRecords([1]);
    $action = $this->projects->getAction('archive')->action($replacement::class);

    expect(fn () => $action->runBulk($selection))->toThrow(LogicException::class, 'registered record handler')
        ->and(Project::find(1))->not->toBeNull();
});

it('selects specific records from different pages only once', function (): void {
    $selection = $this->projects->selectRecords([...range(100, 400), ...$this->case['include']], filters: $this->filters);
    $action = $this->projects->getAction('archive');

    expect($action->runBulk($selection, $this->data))->toBe($this->case['included'])
        ->and($action->runBulk($this->projects->selectRecords([])))->toBe([]);
});

it('runs `bulkHandler()` once for the frozen selection and keeps `action()` for single records', function (): void {
    $case = $this->case['wholeSelection'];
    $this->app->singleton(SettleProjects::class);
    $this->projects->actions([Action::make('settle')->bulkHandler(SettleProjects::class)->action(ArchiveProject::class)]);
    $action = $this->projects->getAction('settle');
    $selection = $this->projects->selectAllRecords(filters: $this->filters, except: $case['except']);
    Project::whereKey(9)->update(['status' => 'open']);
    $action->run(6);

    expect($action->runBulk($this->projects->selectRecords([])))->toBe([])
        ->and($action->runBulk($selection, ['note' => 'Paid']))->toBe($case['completed'])
        ->and(app(SettleProjects::class)->calls)->toBe([[$case['records'], ['note' => 'Paid'], 1, 1]])
        ->and(Project::where('status', 'settled')->pluck('id')->all())->toBe($case['records'])
        ->and(Project::find(6)->status)->toBe('archived');
});

it('rejects every key before invoking `bulkHandler()` when one record is no longer eligible', function (string $reason): void {
    $case = $this->case['wholeSelection'];
    $this->app->singleton(SettleProjects::class);
    $this->projects->readIdentifierUsing(static fn (Project $record): int => $record->version)->actions([
        Action::make('settle')->requiresReadIdentifier()->authorize(static fn (Project $record): bool => $reason !== 'action' || $record->id !== 3)->bulkHandler(SettleProjects::class),
    ]);
    $selection = $this->projects->selectRecords($case['records'], filters: $this->filters);
    $action = $this->projects->getAction('settle')->authorize(true);
    match ($reason) {
        'stale' => Project::whereKey(3)->update(['version' => 2]),
        'deleted' => Project::whereKey(3)->delete(),
        'filter' => Project::whereKey(3)->update(['status' => 'closed']),
        'view' => $this->projects->authorizeRecordUsing(static fn (Project $record): bool => $record->id !== 3),
        'action' => null,
    };

    expect($action->runBulk($selection))->toBe($case['rejected'])
        ->and(app(SettleProjects::class)->calls)->toBe([])
        ->and(Project::find(1)->status)->toBe('open');
})->with(['stale', 'deleted', 'filter', 'view', 'action']);

it('rechecks table search and selectability for the full selection', function (string $reason): void {
    $this->app->singleton(SettleProjects::class);
    $this->projects->actions([Action::make('settle')->bulkHandler(SettleProjects::class)])
        ->table(Table::make()->columns([TextColumn::make('status')->searchable()])
            ->checkIfRecordIsSelectableUsing(static fn (Record $record): bool => ! config('testing.disableSecond') || (string) $record->key !== '2')
            ->toolbarActions([BulkAction::make('settle')]));
    Panel::make('admin')->resources([$this->projects])->pages([Page::make('overview')->content([$this->projects->getTable()])])->register();
    $token = $this->postJson('/admin/overview', [
        'component' => 'projects', 'method' => 'getRecords', 'arguments' => ['search' => 'open', 'select' => ['1', '2']],
    ])->assertOk()->json('result.recordSelection.token');

    if ($reason === 'search') {
        Project::whereKey(2)->update(['status' => 'closed']);
    } else {
        config(['testing.disableSecond' => true]);
    }

    $this->postJson('/admin/overview', [
        'component' => 'projects.toolbarActions.settle', 'method' => 'action',
        'table' => ['component' => 'projects', 'selection' => $token, 'search' => 'open'],
    ])->assertOk()->assertJsonPath('result.bulkResults', [
        ['key' => '1', 'status' => 'rejected'], ['key' => '2', 'status' => 'rejected'],
    ]);
    expect(app(SettleProjects::class)->calls)->toBe([]);
})->with(['search', 'selectability']);

it('never completes part of a whole selection on rollback or an uncertain commit', function (string $effect, string $status): void {
    $this->projects->actions([Action::make('settle')->bulkHandler(SettleProjects::class)]);
    $results = $this->projects->getAction('settle')->runBulk($this->projects->selectRecords([1, 3]), ['effect' => $effect]);

    expect(array_column($results, 'status'))->toBe([$status, $status])
        ->and(Project::where('status', 'settled')->count())->toBe($effect === 'commit' ? 2 : 0);
})->with([
    ['failure', 'failed'], ['report', 'failed'], ['partial', 'unknown'], ['cancel', 'rejected'],
    ['halt', 'unknown'], ['lost', 'unknown'], ['rollback', 'unknown'], ['commit', 'unknown'],
]);

it('bounds the selection and rejects replacing a registered bulk handler', function (): void {
    $this->projects->actions([Action::make('settle')->bulkHandler(SettleProjects::class)]);
    $action = $this->projects->getAction('settle');
    DB::table('projects')->insert(array_map(static fn (int $key): array => ['id' => $key, 'status' => 'open'], range(10, 251)));

    expect(fn () => $action->runBulk($this->projects->selectAllRecords()))->toThrow(ValidationException::class)
        ->and(fn () => $action->bulkHandler(null))->toThrow(LogicException::class)
        ->and(fn () => $action->run(1))->toThrow(LogicException::class)
        ->and(fn () => $action->runBulk($this->projects->selectRecords([1]), continueUsing: static fn (): bool => true))->toThrow(LogicException::class)
        ->and(Project::where('status', 'settled')->count())->toBe(0);
});

it('keeps the original matches, rolls back unsuccessful writes and stops on uncertainty', function (): void {
    $selection = $this->projects->selectAllRecords(filters: $this->filters, except: $this->case['except']);
    Project::whereKey(3)->update(['status' => 'closed']);
    Project::whereKey(9)->update(['status' => 'open']);

    $results = $this->projects->getAction('archive')->runBulk($selection, $this->data, continueUsing: static fn (array $result): bool => $result['status'] !== 'unknown');

    expect($results)->toBe($this->case['mixed'])
        ->and(Project::where('status', 'archived')->orderBy('id')->pluck('id')->all())->toBe($this->case['committed']);
});

it('stops after a known failure by default', function (): void {
    $selection = $this->projects->selectRecords([4, 5, 6]);
    $results = $this->projects->getAction('archive')->runBulk($selection, $this->data);

    expect(array_column($results, 'status'))->toBe(['rejected', 'failed', 'unattempted']);
});

it('reports a lost confirmation after commit as unknown even for a known exception type', function (): void {
    $selection = $this->projects->selectRecords([9]);

    expect($this->projects->getAction('archive')->runBulk($selection, $this->data))
        ->toBe([['key' => '9', 'status' => 'unknown']])
        ->and(Project::findOrFail(9)->status)->toBe('archived');
});

it('respects a named list and a policy denial even when the resource callback allows access', function (): void {
    $this->projects->lists([
        'recent' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('id', '>', 2)),
    ])->authorizeRecordUsing(static fn (): bool => true);
    $selection = $this->projects->selectRecords([1, 3, 6], list: 'recent', filters: $this->filters);

    $policy = new class
    {
        public function view(GenericUser $user, Project $record): bool
        {
            return $record->id !== 3;
        }
    };
    Gate::policy(Project::class, $policy::class);

    expect($this->projects->getAction('archive')->runBulk($selection, $this->data))->toBe([
        ['key' => '3', 'status' => 'rejected'],
        ['key' => '6', 'status' => 'completed'],
    ]);
});

it('rechecks the original filter input and continues after an HTTP denial', function (): void {
    $filter = new class('status') extends TextFilter
    {
        public function resolveValue(mixed $value): ?string
        {
            return $value === 'active' ? 'open' : null;
        }
    };
    $this->projects->list(RecordList::make()->filters([$filter]));
    $selection = $this->projects->selectRecords([2, 3], filters: ['status' => 'active']);

    expect($this->projects->getAction('archive')->runBulk($selection, $this->data))->toBe([
        ['key' => '2', 'status' => 'rejected'],
        ['key' => '3', 'status' => 'completed'],
    ]);
});

it('rejects a filter remapped to a different column before or during a run', function (): void {
    $column = 'status';
    $this->projects->attributes([Attribute::make('status'), Attribute::make('version')])
        ->list(RecordList::make()->filters(static function () use (&$column): array {
            return [TextFilter::make('state')->attribute($column)];
        }));
    Project::whereKey([1, 2, 3])->update(['status' => '1']);
    $selection = $this->projects->selectAllRecords(filters: ['state' => '1']);
    $action = $this->projects->getAction('archive');
    $results = $action->runBulk($selection, $this->data, continueUsing: static function () use (&$column): bool {
        $column = 'version';

        return true;
    });

    expect(array_column($results, 'status'))->toBe(['completed', 'rejected', 'rejected'])
        ->and(fn () => $action->runBulk($selection, $this->data))->toThrow(InvalidSelection::class)
        ->and(Project::where('status', 'archived')->pluck('id')->all())->toBe([1]);
});

it('rejects a remapped table filter even when retaining selections across filter changes', function (): void {
    $column = 'status';
    $this->projects->attributes([Attribute::make('status'), Attribute::make('version')])
        ->list(RecordList::make()->filters(static function () use (&$column): array {
            return [TextFilter::make('state')->attribute($column)];
        }))
        ->table(Table::make()->columns([TextColumn::make('status'), TextColumn::make('version')])
            ->toolbarActions([BulkAction::make('archive')])->deselectAllRecordsWhenFiltered(false)->maxSelectableRecords(1));
    Panel::make('admin')->resources([$this->projects])->pages([Page::make('overview')->content([$this->projects->getTable()])])->register();
    Project::whereKey(1)->update(['status' => '1']);
    $filters = ['state' => '1'];
    $token = $this->postJson('/admin/overview', [
        'component' => 'projects', 'method' => 'getRecords', 'arguments' => ['selectAll' => true, 'filters' => $filters],
    ])->assertOk()->assertJsonPath('result.recordSelection.count', 1)->json('result.recordSelection.token');
    $replacement = $this->postJson('/admin/overview', [
        'component' => 'projects', 'method' => 'getRecords', 'arguments' => ['selection' => $token, 'filters' => [], 'select' => ['2']],
    ])->assertOk()->json('result.recordSelection.token');

    $column = 'version';
    $this->postJson('/admin/overview', [
        'component' => 'projects', 'method' => 'getRecords', 'arguments' => ['selection' => $replacement, 'filters' => []],
    ])->assertOk()->assertJsonPath('result.recordSelection.count', 1)->assertJsonPath('result.records.1.selected', true);
    $this->postJson('/admin/overview', [
        'component' => 'projects.toolbarActions.archive', 'method' => 'action',
        'table' => ['component' => 'projects', 'selection' => $token, 'filters' => $filters],
    ])->assertConflict();
    expect(Project::findOrFail(1)->status)->toBe('1');
});

enum ProjectAttribute: string implements HasAttribute
{
    case Version = 'version';

    public function getAttribute(): \Filament\Attribute
    {
        return \Filament\Attribute::make($this)->authorizeView(Response::deny());
    }
}

it('rechecks filters without requiring access to the default sort column', function (): void {
    $this->projects->attributes([Attribute::make('status'), Attribute::fromAttribute(ProjectAttribute::Version)])
        ->table(Table::make()->columns([TextColumn::make('status'), TextColumn::fromAttribute(ProjectAttribute::Version)])
            ->defaultSort('version')->toolbarActions([BulkAction::make('archive')]));
    Panel::make('admin')->resources([$this->projects])->pages([Page::make('overview')->content([$this->projects->getTable()])])->register();
    $token = $this->postJson('/admin/overview', [
        'component' => 'projects', 'method' => 'getRecords', 'arguments' => ['select' => ['1'], 'filters' => $this->filters],
    ])->assertOk()->assertJsonMissingPath('result.records.0.cells.1')->json('result.recordSelection.token');

    $this->postJson('/admin/overview', [
        'component' => 'projects.toolbarActions.archive', 'method' => 'action',
        'table' => ['component' => 'projects', 'selection' => $token, 'filters' => $this->filters],
    ])->assertOk()->assertJsonPath('result.bulkResults', [['key' => '1', 'status' => 'completed']]);
});

it('resolves table query rules independently of record and bulk action arguments', function (): void {
    $this->projects->list(RecordList::make()->filters([QueryBuilder::make()->constraints([TextConstraint::make('status')])]))
        ->table(Table::make()->columns([TextColumn::make('status')])
            ->recordActions([Action::make('inspect')->action(static fn (Project $record): int => $record->id)])
            ->toolbarActions([BulkAction::make('archive')]));
    Panel::make('admin')->resources([$this->projects])->pages([Page::make('overview')->content([$this->projects->getTable()])])->register();
    $filters = ['queryBuilder' => ['boolean' => 'and', 'rules' => [
        ['constraint' => 'status', 'operator' => 'equals', 'settings' => ['text' => 'open']],
    ]]];
    $token = $this->postJson('/admin/overview', [
        'component' => 'projects', 'method' => 'getRecords', 'arguments' => ['select' => ['1'], 'filters' => $filters],
    ])->assertOk()->assertJsonPath('result.records.0.selected', true)
        ->assertJsonPath('result.records.0.recordActions.0.key', 'projects.recordActions-31.inspect')
        ->json('result.recordSelection.token');

    $inspect = fn (array $options) => $this->postJson('/admin/overview', [
        'component' => 'projects.recordActions-31.inspect', 'method' => 'action',
        'arguments' => ['filters' => ['queryBuilder' => 'other']],
        'table' => ['component' => 'projects', 'key' => '1', 'filters' => $filters, ...$options],
    ]);
    $inspect(['selection' => $token])->assertNotFound();
    $inspect([])->assertOk()->assertJsonPath('result', 1);

    $this->postJson('/admin/overview', [
        'component' => 'projects.toolbarActions.archive', 'method' => 'action',
        'arguments' => ['filters' => ['queryBuilder' => 'other']],
        'table' => ['component' => 'projects', 'selection' => $token, 'filters' => $filters],
    ])->assertOk()->assertJsonPath('result.bulkResults', [['key' => '1', 'status' => 'completed']]);
});

it('rejects remaining records when an applied filter option disappears during a bulk run', function (): void {
    $this->projects->list(RecordList::make()->filters([
        SelectFilter::make('status')->options(static fn (): array => Project::whereKey(1)->where('status', 'open')->exists() ? ['open' => 'Open'] : []),
    ]))->table(Table::make()->columns([TextColumn::make('status')])->toolbarActions([BulkAction::make('archive')]));
    Panel::make('admin')->resources([$this->projects])->pages([Page::make('overview')->content([$this->projects->getTable()])])->register();
    $token = $this->postJson('/admin/overview', [
        'component' => 'projects', 'method' => 'getRecords', 'arguments' => ['select' => ['1', '3'], 'filters' => $this->filters],
    ])->assertOk()->json('result.recordSelection.token');

    $this->postJson('/admin/overview', [
        'component' => 'projects.toolbarActions.archive', 'method' => 'action',
        'table' => ['component' => 'projects', 'selection' => $token, 'filters' => $this->filters],
    ])->assertOk()->assertJsonPath('result.bulkResults', [
        ['key' => '1', 'status' => 'completed'], ['key' => '3', 'status' => 'rejected'],
    ]);
    expect(Project::findOrFail(3)->status)->toBe('open');
});

it('does not report uncommitted work as complete inside an outer transaction', function (): void {
    $selection = $this->projects->selectRecords([1]);

    expect(fn () => DB::transaction(fn () => $this->projects->getAction('archive')->runBulk($selection, $this->data)))
        ->toThrow(LogicException::class, 'Run bulk actions outside a transaction');
});

it('rejects a changed caller, resource or filter scope before writing', function (): void {
    $selection = $this->projects->selectAllRecords(filters: $this->filters);
    $action = $this->projects->getAction('archive');

    expect(fn () => $action->runBulk($selection, $this->data, filters: []))->toThrow(InvalidSelection::class)
        ->and(fn () => (clone $this->projects)->getAction('archive')->runBulk($selection, $this->data))->toThrow(InvalidSelection::class);

    $this->actingAs(new GenericUser(['id' => 2]));
    expect(fn () => $action->runBulk($selection, $this->data))->toThrow(InvalidSelection::class)
        ->and(Project::where('status', 'archived')->count())->toBe(0);
});

it('rechecks stale, deleted and denied records without adding newly permitted records', function (): void {
    $this->projects->readIdentifierUsing(static fn (Project $record): int => $record->version)
        ->authorizeRecordUsing(static fn (Project $record): bool => $record->id !== 8)
        ->actions([Action::make('archive')->requiresReadIdentifier()->action(ArchiveProject::class)]);
    $selection = $this->projects->selectRecords([1, 2, 3, 6, 8]);
    Project::whereKey(1)->update(['version' => 2]);
    Project::whereKey(2)->delete();
    $this->projects->authorizeRecordUsing(static fn (Project $record): bool => $record->id !== 3);

    $results = $this->projects->getAction('archive')->runBulk($selection, $this->data);

    expect(array_column($results, 'status'))->toBe(['rejected', 'rejected', 'rejected', 'completed'])
        ->and(Project::where('status', 'archived')->pluck('id')->all())->toBe([6]);
});
