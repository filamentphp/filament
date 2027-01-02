<?php

namespace Editing;

use Filament\Actions\Action;
use Filament\Actions\ActionFailed;
use Filament\Actions\ActionRecords;
use Filament\Actions\Approval;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\FormState;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\Resources\Attribute;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Subject\SubjectScope;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;
use LogicException;

class Project extends Model
{
    public $timestamps = false;

    public function brief(): HasOne
    {
        return $this->hasOne(Brief::class);
    }

    public function briefs(): HasMany
    {
        return $this->hasMany(Brief::class);
    }

    public function featured(): BelongsTo
    {
        return $this->belongsTo(Brief::class);
    }
}

class RestorableProject extends Project
{
    use SoftDeletes;

    protected $table = 'projects';
}

class NamedProject extends Project
{
    protected $table = 'projects';

    public function getRouteKeyName(): string
    {
        return 'name';
    }
}

class Brief extends Model
{
    public $timestamps = false;
}

beforeEach(function (): void {
    $this->actingAs(new GenericUser(['id' => 7]));
    DB::statement('create table projects (id integer primary key, name text, owner text, notes text)');
    $this->project = Project::forceCreate(['name' => 'Atlas', 'owner' => 'North', 'notes' => 'Private']);
    $this->projects = Resource::make(Project::class)->recordTitleAttribute('name')
        ->form(Schema::make()->components([TextInput::make('name')->required()]))
        ->actions([EditAction::make()]);
});

/** @return array<string, mixed> */
function openProject(): array
{
    return ['component' => 'edit', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']];
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function saveProject(string $baseline, string $name, array $extra = []): array
{
    return [
        'component' => 'edit', 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['name' => $name, ...$extra], 'arguments' => (object) [], 'editBaseline' => $baseline,
        ]],
    ];
}

it('opens and saves the registered edit action for the selected table row', function (): void {
    $other = Project::forceCreate(['name' => 'Oak']);
    $this->projects->table(Table::make()->columns([TextColumn::make('name')])
        ->recordActions([$this->projects->getAction('edit')->subject($other)])->recordAction('edit'));
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('overview')->content([$this->projects->getTable()]),
    ])->register();
    $read = ['component' => 'projects', 'method' => 'getRecords'];
    $row = $this->postJson('/studio/overview', $read)->assertOk()->json('result.records.0');
    $target = ['component' => $row['recordAction'], 'table' => ['component' => 'projects', 'key' => $row['key']]];
    $baseline = $this->postJson('/studio/overview', [...openProject(), ...$target])->assertOk()
        ->assertJsonPath('result.schema.0.props.state.name', 'Atlas')->json('result.schema.0.props.editBaseline');
    $this->postJson('/studio/overview', [...saveProject($baseline, 'Revised'), ...$target])->assertOk()
        ->assertJsonPath('result.completion.close', true)->assertJsonPath('notifications.0.title', 'Saved');
    $this->postJson('/studio/overview', $read)->assertOk()->assertJsonPath('result.records.0.cells.0.props.state', 'Revised');
    expect($other->refresh()->name)->toBe('Oak');
});

it('uses the table query and current policy for an inline edit without a resource', function (): void {
    Gate::policy(Project::class, (new class
    {
        public function update(GenericUser $user, Project $project): bool
        {
            return $project->notes === 'Private';
        }
    })::class);
    $table = Table::make()->query(Project::where('owner', 'North'))->columns([TextColumn::make('name')])
        ->recordActions([EditAction::make()->schema([TextInput::make('name')])])->recordAction('edit');
    Panel::make('studio')->pages([Page::make('overview')->content([$table])])->register();
    $row = $this->postJson('/studio/overview', ['component' => 'table', 'method' => 'getRecords'])->assertOk()->json('result.records.0');
    $target = ['component' => $row['recordAction'], 'table' => ['component' => 'table', 'key' => $row['key']]];
    $baseline = $this->postJson('/studio/overview', [...openProject(), ...$target])->assertOk()
        ->assertJsonPath('result.schema.0.props.state.name', 'Atlas')->json('result.schema.0.props.editBaseline');
    $this->postJson('/studio/overview', [...saveProject($baseline, 'Revised'), ...$target])->assertOk()->assertJsonPath('result.completion.close', true);
    expect($this->project->refresh()->name)->toBe('Revised');
    $this->project->forceFill(['notes' => 'Restricted'])->save();
    $this->postJson('/studio/overview', [...openProject(), ...$target])->assertNotFound();
    $this->project->forceFill(['notes' => 'Private', 'owner' => 'South'])->save();
    $this->postJson('/studio/overview', [...openProject(), ...$target])->assertNotFound();
});

it('keeps the query model table and connection for the whole action transaction', function (): void {
    config(['database.connections.archive' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    DB::statement('create table briefs (id integer primary key, project_id integer, summary text)');
    $archive = DB::connection('archive');
    $archive->statement('create table archived_projects (id integer primary key, name text)');
    $archive->statement('create table briefs (id integer primary key, project_id integer, summary text)');
    $query = (new Project)->setConnection('archive')->setTable('archived_projects')->newQuery();
    $fields = [TextInput::make('name'), Section::make()->relationship('brief')->schema([TextInput::make('summary')])];
    $table = Table::make()->query($query)->columns([TextColumn::make('name')])
        ->toolbarActions([CreateAction::make()->schema($fields)->after(static function (Project $record): void {
            if ($record->name === 'Rollback') {
                throw new ActionFailed('Rejected');
            }
        })])->recordActions([EditAction::make()->schema($fields)]);
    Panel::make('studio')->pages([Page::make('overview')->content([$table])])->register();

    foreach (['Rollback', 'Archived'] as $name) {
        $response = $this->postJson('/studio/overview', [
            'component' => 'table.toolbarActions.create', 'method' => 'applySurface',
            'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
                'component' => 'form', 'method' => 'submit', 'state' => ['name' => $name, 'brief.summary' => 'Original'], 'arguments' => (object) [],
            ]],
        ])->assertOk();

        if ($name === 'Rollback') {
            $response->assertJsonPath('result.message', 'Rejected');
            expect($archive->table('archived_projects')->count())->toBe(0)->and($archive->table('briefs')->count())->toBe(0);
        }

        expect(Project::pluck('name')->all())->toBe(['Atlas'])->and(Brief::count())->toBe(0);
    }

    expect($archive->table('archived_projects')->sole()->name)->toBe('Archived')->and($archive->table('briefs')->sole()->summary)->toBe('Original');
    $target = ['component' => 'table.recordActions-31.edit', 'table' => ['component' => 'table', 'key' => '1']];
    $baseline = $this->postJson('/studio/overview', [...openProject(), ...$target])->assertOk()
        ->assertJsonPath('result.schema.0.props.state.name', 'Archived')->json('result.schema.0.props.editBaseline');
    $this->postJson('/studio/overview', [...saveProject($baseline, 'Revised', ['brief.summary' => 'Updated']), ...$target])->assertOk();
    expect($archive->table('archived_projects')->sole()->name)->toBe('Revised')->and($archive->table('briefs')->sole()->summary)->toBe('Updated')
        ->and(Project::sole()->name)->toBe('Atlas');
});

it('checks the edit resource scope before filling a query table row modal', function (): void {
    $this->projects->modifyQueryUsing(static fn (Builder $query) => $query->where('owner', 'South'));
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('overview')->content([Table::make()->query(Project::query())->columns([TextColumn::make('name')])
            ->recordActions([$this->projects->getAction('edit')])]),
    ])->register();
    $this->postJson('/studio/overview', [
        ...openProject(), 'component' => 'table.recordActions-31.edit', 'table' => ['component' => 'table', 'key' => '1'],
    ])->assertNotFound();
});

it('loads a fresh scoped record and only confirms a committed update', function (): void {
    $fixture = json_decode(file_get_contents(__DIR__ . '/../../../conformance/edit-action.json'), true, flags: JSON_THROW_ON_ERROR);
    $this->projects->actions([EditAction::make()
        ->before(static function (EditAction $action, array $data): void {
            if ($data['name'] === 'Paused') {
                $action->failure('Check your plan.');
                $action->halt();
            }
        })
        ->after(static function (Project $record): void {
            if ($record->name === 'Rollback') {
                throw new ActionFailed('The record could not be saved.');
            }
        })]);
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$this->projects->getAction('edit')->subject($this->project)]),
    ])->register();
    $this->get('/studio/projects', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.label', $fixture['label'])
        ->assertSee($fixture['heading'])->assertSee($fixture['submit']);
    $stored = $fixture['initial'];
    DB::statement('create unique index projects_name on projects (name)');
    $taken = Project::forceCreate(['name' => 'Taken']);
    Project::saving(static function (Project $project): void {
        if ($project->name === 'Broken') {
            $project->setAttribute('missing', true);
        }
    });
    Exceptions::fake();

    foreach ($fixture['cases'] as $case) {
        config(['app.debug' => $case['debug'] ?? false]);
        $reported = count(Exceptions::reported());
        $baseline = $this->postJson('/studio/projects', openProject())->assertOk()
            ->assertJsonPath('result.heading', "Edit {$stored}")
            ->assertJsonPath('result.schema.0.props.state.name', $stored)->json('result.schema.0.props.editBaseline');

        if (isset($case['concurrent'])) {
            Project::query()->whereKey($this->project)->update(['name' => $case['concurrent']]);
        }
        $response = $this->postJson('/studio/projects', saveProject($baseline, $case['name']));
        $case['outcome'] === 'error' ? $response->assertServerError() : $response->assertOk();
        expect(Exceptions::reported())->toHaveCount($reported + (int) ($case['reported'] ?? false));
        match ($case['outcome']) {
            'validation' => $response->assertJsonStructure(['result' => ['errors' => ['name']]]),
            'halt' => $response->assertJsonPath('result.outcome', 'halt')->assertJsonPath('result.message', $case['message']),
            'failure' => $response->assertJsonPath('result.outcome', 'failure')->assertJsonPath('result.message', $fixture['failure']),
            'success' => $response->assertJsonPath('notifications.0.title', $fixture['notification'])->assertJsonCount(1, 'notifications')->assertJsonPath('result.completion.close', true),
            'conflict' => $response->assertJsonPath('result.conflict.fields.0.saved', $case['concurrent']),
            'error' => null,
        };

        if ($case['outcome'] !== 'success') {
            $response->assertJsonMissingPath('notifications')->assertJsonMissingPath('result.submitted');
        }
        $stored = $case['stored'];
        expect($this->project->refresh()->name)->toBe($stored);
    }
    $taken->delete();
    $baseline = $this->postJson('/studio/projects', openProject())->assertOk()->json('result.schema.0.props.editBaseline');
    $this->projects->authorizeEditUsing(static fn (): bool => false);
    $this->postJson('/studio/projects', saveProject($baseline, 'Denied'))->assertStatus($fixture['denied']);
    $this->postJson('/studio/projects', openProject())->assertStatus($fixture['denied']);
    expect(Project::sole()->name)->toBe($stored);
    $this->projects->authorizeEditUsing(static fn (): bool => true);
    Project::query()->delete();
    $this->postJson('/studio/projects', saveProject($baseline, 'Deleted'))->assertStatus($fixture['deleted']);
    $this->postJson('/studio/projects', openProject())->assertStatus($fixture['deleted']);
    expect(Project::count())->toBe(0);
});

it('resolves edit labels and save feedback in the request locale after registration', function (): void {
    $edit = $this->projects->getAction('edit')->subject($this->project)
        ->using(static fn (Project $record, array $data): bool => $data['name'] !== 'Rejected' && $record->forceFill($data)->save())
        ->successNotification(static fn (Notification $notification): Notification => $notification);
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$edit]),
    ])->register();

    Lang::addLines([
        'edit.single.label' => 'Modifier',
        'edit.single.modal.heading' => 'Modifier :label',
        'edit.single.modal.actions.save.label' => 'Enregistrer',
        'edit.single.notifications.saved.title' => 'Enregistré',
        'edit.single.notifications.failed.title' => 'Enregistrement impossible.',
    ], 'fr', 'filament-actions');
    app()->setLocale('fr');
    $this->get('/studio/projects', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.label', 'Modifier')
        ->assertJsonPath('props.page.schema.0.surfaces.modal.props.submitActionLabel', 'Enregistrer');
    $baseline = $this->postJson('/studio/projects', openProject())->assertOk()
        ->assertJsonPath('result.heading', 'Modifier Atlas')->json('result.schema.0.props.editBaseline');
    $this->postJson('/studio/projects', saveProject($baseline, 'Rejected'))->assertOk()
        ->assertJsonPath('result.message', 'Enregistrement impossible.');
    $this->postJson('/studio/projects', saveProject($baseline, 'Horizon'))->assertOk()
        ->assertJsonPath('notifications.0.title', 'Enregistré');

    app()->setLocale('en');
    $this->postJson('/studio/projects', openProject())->assertOk()->assertJsonPath('result.heading', 'Edit Horizon');
});

it('requires a fresh edit baseline after restoring the same project without changing its fields', function (): void {
    DB::statement('alter table projects add deleted_at datetime');
    DB::statement('alter table projects add generation integer default 0');
    RestorableProject::restoring(static function (RestorableProject $project): void {
        $project->generation++;
    });
    $projects = Resource::make(RestorableProject::class)
        ->generationUsing(static fn (RestorableProject $record): int => $record->generation)
        ->actions([EditAction::make()->schema([TextInput::make('name')])]);
    Panel::make('studio')->resources([$projects])->pages([
        Page::make('projects')->content([$projects->getAction('edit')->subject(RestorableProject::sole())]),
    ])->register();
    $open = fn (): string => $this->postJson('/studio/projects', openProject())->assertOk()->json('result.schema.0.props.editBaseline');
    $baseline = $open();
    $project = RestorableProject::sole();
    $project->delete();
    $this->postJson('/studio/projects', saveProject($baseline, 'Deleted'))->assertNotFound();
    $project->restore();

    $this->postJson('/studio/projects', saveProject($baseline, 'Stale'))->assertOk()
        ->assertJsonPath('result.conflict.reason', 'reload')->assertJsonMissingPath('notifications');
    expect(Project::sole()->name)->toBe('Atlas');
    $this->postJson('/studio/projects', saveProject($open(), 'Fresh'))->assertOk()->assertJsonPath('result.completion.close', true);
    expect(Project::sole()->name)->toBe('Fresh');
});

it('prefers an explicit persistence generation over the resource generation', function (): void {
    $this->projects->generationUsing(static fn (): int => 0);
    $context = new Context(request(), new FormState)->withSubjectScope(new SubjectScope(Project::class, Project::sole()));
    $mapping = ModelPersistence::make()->generationUsing(static fn (Project $subject): string => $subject->owner)->forActionEdit(new ActionRecords(Project::class, resource: $this->projects));

    expect($mapping->getGeneration($context))->toBe('North')
        ->and($mapping->generationUsing(null)->getGeneration($context))->toBe(0);
});

it('retries a section save through the edit action with only the selected data', function (): void {
    $received = [];
    $this->projects->actions([EditAction::make()->successNotificationTitle(static fn (): never => throw new LogicException('The whole form was not submitted.'))->schema([
        Section::make('Details')->key('details')->schema([TextInput::make('name')->required()])
            ->footer(Action::make('save')->saveFormComponentOnly('details')),
        TextInput::make('owner')->required(),
    ])->mutateDataUsing(static function (array $data) use (&$received): array {
        $received[] = $data;

        return ['name' => strtoupper($data['name'])];
    })]);
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$this->projects->getAction('edit')->subject($this->project)]),
    ])->register();
    $baseline = $this->postJson('/studio/projects', openProject())->assertOk()->json('result.schema.0.props.editBaseline');
    Project::query()->update(['name' => 'Other']);
    $request = [
        'component' => 'edit', 'method' => 'surface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'form.details.footer.save', 'method' => 'action', 'editBaseline' => $baseline,
            'state' => ['name' => 'Meridian', 'owner' => ''], 'arguments' => (object) [],
        ]],
    ];
    $token = $this->postJson('/studio/projects', $request)->assertOk()->assertJsonPath('result.conflict.fields.0.saved', 'Other')
        ->assertJsonMissingPath('result.savedPaths')->json('result.conflict.fields.0.token');
    $request['arguments']['request']['resolutions'] = ['name' => ['choice' => 'draft', 'token' => $token]];
    $this->postJson('/studio/projects', $request)->assertOk()->assertJsonPath('result.savedPaths', ['name'])
        ->assertJsonPath('result.state.name', 'MERIDIAN')->assertJsonMissingPath('result.submitted');
    expect($received)->toBe([['name' => 'Meridian']])->and(Project::sole()->name)->toBe('MERIDIAN')->and(Project::sole()->owner)->toBe('North');
});

it('validates a wizard step without saving or replacing the edit baseline', function (): void {
    $this->projects->actions([EditAction::make()->steps([
        Step::make('Project')->key('project')->schema([TextInput::make('name')->required()]),
        Step::make('Owner')->schema([TextInput::make('owner')->required()]),
    ])]);
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$this->projects->getAction('edit')->subject($this->project)]),
    ])->register();
    $baseline = $this->postJson('/studio/projects', openProject())->assertOk()
        ->assertJsonPath('result.schema.0.props.state.owner', 'North')->json('result.schema.0.props.editBaseline');

    $this->postJson('/studio/projects', [
        'component' => 'edit', 'method' => 'surface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'form.wizard.nextAction.next', 'method' => 'action', 'editBaseline' => $baseline,
            'state' => ['name' => 'Meridian', 'owner' => ''],
            'arguments' => ['currentStepIndex' => 0, 'currentStepKey' => 'form.wizard.project'],
        ]],
    ])->assertOk()->assertJsonPath('result.result', true)->assertJsonPath('result.validatedPaths', ['name']);
    expect(Project::sole()->name)->toBe('Atlas');

    Project::query()->update(['owner' => 'South']);
    $this->postJson('/studio/projects', saveProject($baseline, 'Meridian', ['owner' => 'West']))->assertOk()
        ->assertJsonPath('result.conflict.fields.0.saved', 'South');
});

it('rejects a required approval rather than saving outside its approval round', function (): void {
    expect(fn () => $this->projects->actions([EditAction::make()->requiresApproval(Approval::make())]))
        ->toThrow(LogicException::class, 'Edit actions cannot require approval');
});

it('validates direct edits and never applies undeclared input', function (): void {
    $edit = $this->projects->getAction('edit');
    expect(fn () => $edit->run(1, ['name' => '']))->toThrow(ValidationException::class);
    $record = $edit->run(1, ['name' => 'Changed', 'owner' => 'Someone else']);
    expect($record->refresh()->name)->toBe('Changed')->and($record->owner)->toBe('North');
    $this->projects->authorizeEditUsing(static fn (): bool => false);
    expect(fn () => $edit->run(1, ['name' => 'Denied']))->toThrow(AuthorizationException::class);
});

it('uses the mapped form data and the saved record for custom feedback', function (): void {
    $saved = [];
    $this->projects->actions([EditAction::make()
        ->mutateRecordDataUsing(static fn (array $data, Project $record): array => ['name' => $record->owner . ': ' . implode(',', $data)])
        ->mutateDataUsing(static fn (array $data): array => ['name' => strtoupper($data['name'])])
        ->using(static function (Project $record, array $data): void {
            $record->name = $data['name'] . '!';
            $record->save();
        })
        ->after(static function (Project $record) use (&$saved): void {
            $saved[] = $record->name;
        })
        ->successNotification(static fn (Notification $notification, Project $record): Notification => $notification->title("Updated {$record->name}"))
        ->successRedirectUrl(static fn (Project $record): string => '/studio/' . $record->getKey())]);
    $this->projects->pages(['edit' => EditRecord::route('/{record}/edit')]);
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$this->projects->getAction('edit')->subject($this->project)]),
    ])->register();
    $baseline = $this->postJson('/studio/projects', openProject())->assertOk()
        ->assertJsonPath('result.schema.0.props.state.name', 'North: Atlas')->json('result.schema.0.props.editBaseline');
    $this->postJson('/studio/projects', saveProject($baseline, 'New'))->assertOk()
        ->assertJsonPath('result.actionSuccess.redirectUrl', '/studio/1')->assertJsonPath('notifications.0.title', 'Updated NEW!')->assertDontSee('Private');

    $page = $this->get('/studio/projects/1/edit', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state.name', 'North: NEW!')->json('props.page');
    $this->postJson($page['methodsUrl'], [
        'component' => 'edit', 'method' => 'submit', 'state' => ['name' => 'Next'], 'editBaseline' => $page['schema'][0]['props']['editBaseline'],
    ])->assertOk()->assertJsonPath('actionSuccess.redirectUrl', '/studio/1')->assertJsonPath('notifications.0.title', 'Updated NEXT!')->assertDontSee('Private');
    expect($saved)->toBe(['NEW!', 'NEXT!'])->and(Project::sole()->name)->toBe('NEXT!');
});

it('overrides the mapped fill from the opening form and keeps the edit baseline', function (bool $callback): void {
    $edit = $this->projects->getAction('edit')->subject($this->project)
        ->schema([TextInput::make('name'), TextInput::make('owner')])
        ->mutateRecordDataUsing(static fn (): never => throw new LogicException('The fill override should win.'))
        ->fillForm($callback
            ? static fn (Get $get): array => ['name' => $get('title'), 'owner' => 'South']
            : ['name' => Expression::state('title'), 'owner' => 'South']);
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([Form::make('settings')->schema([
            TextInput::make('title')->key('rootTitle'),
            Section::make('Details')->statePath('details')->schema([TextInput::make('title'), $edit]),
        ])]),
    ])->register();
    $this->postJson('/studio/projects', [...openProject(), 'component' => 'settings.edit', 'state' => ['title' => 'Root', 'details.title' => 'Suggestion']])
        ->assertOk()->assertJsonStructure(['result' => ['schema' => [['props' => ['editBaseline']]]]])
        ->assertJsonPath('result.schema.0.props.state.owner', 'South')
        ->assertJsonPath($callback ? 'result.schema.0.props.state.name' : 'result.fill.form.name.state', $callback ? 'Suggestion' : 'details.title');
})->with([true, false]);

it('checks unavailable blocks against the record even when the edit dialog copies a draft', function (): void {
    $block = '<div data-type="customBlock" data-id="archived" data-config="{}"></div>';
    $edit = $this->projects->getAction('edit')->subject($this->project)
        ->schema([
            Section::make('Details')->schema(static fn (Get $get): array => filled($get('name')) ? [RichEditor::make('notes')] : []),
            TextInput::make('name'),
        ])
        ->fillForm(['notes' => Expression::state('draft')]);
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([Form::make('settings')->schema([TextInput::make('draft'), $edit])]),
    ])->register();

    $target = ['component' => 'settings.edit', 'state' => ['draft' => $block]];
    $baseline = $this->postJson('/studio/projects', [...openProject(), ...$target])->assertOk()
        ->assertJsonPath('result.fill.form.notes.state', 'draft')->json('result.schema.0.props.editBaseline');
    $value = ['document' => json_encode(RichContentRenderer::make($block)->toArray())];
    $this->postJson('/studio/projects', [...saveProject($baseline, 'Revised', ['notes' => $value]), ...$target])
        ->assertOk()->assertJsonStructure(['result' => ['errors' => ['notes']]]);
    expect($this->project->refresh()->notes)->toBe('Private');

    $this->project->notes = $block;
    $this->project->save();
    $baseline = $this->postJson('/studio/projects', [...openProject(), ...$target])->assertOk()->json('result.schema.0.props.editBaseline');
    $this->postJson('/studio/projects', [...saveProject($baseline, 'Revised', ['notes' => $value]), ...$target])
        ->assertOk()->assertJsonPath('result.completion.close', true);
    expect($this->project->refresh()->notes)->toBe($block)->and($this->project->name)->toBe('Revised');
});

it('merges disjoint changes and withholds unreadable attributes on fill and save', function (): void {
    $this->projects->attributes([Attribute::make('name'), Attribute::make('owner'), Attribute::make('notes')->readable(false)])
        ->actions([EditAction::make()->schema([TextInput::make('name'), TextInput::make('owner'), TextInput::make('notes')])->successNotification(null)]);
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$this->projects->getAction('edit')->subject($this->project)]),
    ])->register();
    $baseline = $this->postJson('/studio/projects', openProject())->assertOk()->assertDontSee('Private')->json('result.schema.0.props.editBaseline');
    Project::query()->update(['owner' => 'South']);
    $this->postJson('/studio/projects', saveProject($baseline, 'New', ['owner' => 'North', 'notes' => 'Forged']))->assertOk()
        ->assertJsonPath('result.completion.close', true)->assertJsonMissingPath('notifications')->assertDontSee('Private');
    expect(Project::sole()->only(['name', 'owner', 'notes']))->toBe(['name' => 'New', 'owner' => 'South', 'notes' => 'Private']);
});

it('rechecks the resource query on a record page and requires a baseline', function (): void {
    $this->projects->modifyQueryUsing(static fn (Builder $query) => $query->where('owner', 'North'))
        ->pages(['view' => \Filament\Resources\Pages\Page::route('/{record}')->headerActions([$this->projects->getAction('edit')])]);
    Panel::make('studio')->resources([$this->projects])->register();
    $url = $this->get('/studio/projects/1', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $open = [...openProject(), 'component' => 'headerActions.edit'];
    $baseline = $this->postJson($url, $open)->assertOk()->json('result.schema.0.props.editBaseline');
    $save = [...saveProject($baseline, 'New'), 'component' => 'headerActions.edit'];
    $missing = $save;
    unset($missing['arguments']['request']['editBaseline']);
    $this->postJson($url, $missing)->assertOk()->assertJsonPath('result.conflict.reason', 'reload');
    Project::query()->update(['owner' => 'South']);
    $this->postJson($url, $save)->assertNotFound();
    $this->postJson($url, $open)->assertNotFound();
    expect(Project::sole()->name)->toBe('Atlas');
});

it('checks the edit action on the locked record before disclosing a conflict', function (): void {
    $this->projects->actions([EditAction::make()->authorize(static function (Project $record): Response {
        if (request()->isMethod('post') && $record->owner === 'North') {
            Project::query()->update(['owner' => 'South', 'name' => 'Restricted']);
        }

        return $record->owner === 'North' ? Response::allow() : Response::denyAsNotFound();
    })])->pages(['edit' => EditRecord::route('/{record}/edit')]);
    Panel::make('studio')->resources([$this->projects])->register();
    $page = $this->get('/studio/projects/1/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $this->postJson($page['methodsUrl'], [
        'component' => 'edit', 'method' => 'submit', 'state' => ['name' => 'Mine'], 'editBaseline' => $page['schema'][0]['props']['editBaseline'],
    ])->assertNotFound()->assertDontSee('Restricted');
    expect(Project::sole()->name)->toBe('Restricted');
});

it('follows the saved record when its route key changes', function (): void {
    $projects = Resource::make(NamedProject::class)->slug('projects')
        ->form(Schema::make()->components([TextInput::make('name')]))
        ->actions([EditAction::make()->after(static function (NamedProject $record): void {
            NamedProject::whereKey($record)->update(['name' => strtoupper($record->name)]);
        })])->pages(['edit' => EditRecord::route('/{record}/edit')]);
    Panel::make('studio')->resources([$projects])->register();

    foreach (['Atlas' => 'Beacon', 'BEACON' => 'Meridian'] as $from => $to) {
        $page = $this->get("/studio/projects/{$from}/edit", ['X-Inertia' => 'true'])->assertOk()->json('props.page');
        $this->postJson($page['methodsUrl'], [
            'component' => 'edit', 'method' => 'submit', 'state' => ['name' => $to], 'editBaseline' => $page['schema'][0]['props']['editBaseline'],
        ])->assertOk()->assertJsonPath('actionSuccess.redirectUrl', url('/studio/projects/' . strtoupper($to) . '/edit'));
    }

    expect(Project::sole()->name)->toBe('MERIDIAN');
});

it('refills the authorized edit URL from storage after the save hook', function (): void {
    $this->withHeader('X-Workspace', 'studio');
    $this->projects->actions([EditAction::make()->after(static function (Project $record): void {
        Project::whereKey($record)->update(['name' => strtoupper($record->name)]);
    })])->pages([
        'edit' => EditRecord::route('/{record}/edit')->authorizeAccess(static fn (): Response => request()->query('mode') === 'manage'
            && request()->header('X-Workspace') === 'studio'
            && (! request()->isMethod('get') || ! request()->isJson()) ? Response::allow() : Response::deny()),
    ]);
    Panel::make('studio')->resources([$this->projects])->register();
    $page = $this->get('/studio/projects/1/edit?mode=manage', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $baseline = $page['schema'][0]['props']['editBaseline'];

    foreach (['Beacon', 'Meridian'] as $name) {
        $baseline = $this->postJson($page['methodsUrl'], [
            'component' => 'edit', 'method' => 'submit', 'state' => ['name' => $name], 'editBaseline' => $baseline,
        ])->assertOk()->assertJsonPath('submitted.state.name', strtoupper($name))->json('submitted.editBaseline');
    }
});

it('keeps the rest of the draft when a section save removes edit access', function (): void {
    $this->projects->authorizeEditUsing(static fn (Project $record): bool => $record->name !== 'Locked')
        ->form(Schema::make()->components([
            Section::make('Details')->key('details')->schema([TextInput::make('name')])
                ->footer(Action::make('save')->saveFormComponentOnly('details')),
            TextInput::make('owner'),
        ]))
        ->actions([EditAction::make()])
        ->pages([
            'index' => ListRecords::route('/')->content(['Projects']),
            'edit' => EditRecord::route('/{record}/edit'),
        ]);
    Panel::make('studio')->resources([$this->projects])->register();
    $page = $this->get('/studio/projects/1/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $this->postJson($page['methodsUrl'], [
        'component' => 'edit.details.footer.save', 'method' => 'action', 'editBaseline' => $page['schema'][0]['props']['editBaseline'],
        'state' => ['name' => 'Locked', 'owner' => 'Draft'],
    ])->assertOk()->assertJsonPath('savedWithoutReload', true)->assertJsonMissingPath('actionSuccess')->assertJsonMissingPath('state');
    expect(Project::sole()->only(['name', 'owner']))->toBe(['name' => 'Locked', 'owner' => 'North']);
});

it('asks for a reload without reporting an error when neither page is accessible after saving', function (): void {
    Exceptions::fake();
    $this->projects->authorizeEditUsing(static fn (Project $record): bool => $record->name !== 'Locked')
        ->pages(['edit' => EditRecord::route('/{record}/edit')]);
    Panel::make('studio')->resources([$this->projects])->register();
    $page = $this->get('/studio/projects/1/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $this->postJson($page['methodsUrl'], [
        'component' => 'edit', 'method' => 'submit', 'state' => ['name' => 'Locked'], 'editBaseline' => $page['schema'][0]['props']['editBaseline'],
    ])->assertOk()->assertJsonPath('savedWithoutReload', true)->assertJsonMissingPath('submitted')->assertJsonMissingPath('actionSuccess');
    expect(Project::sole()->name)->toBe('Locked');
    Exceptions::assertNothingReported();
});

it('returns to the list when the saved project can no longer be edited', function (): void {
    $this->projects->authorizeEditUsing(static fn (Project $record): bool => $record->name !== 'Locked')
        ->pages([
            'index' => ListRecords::route('/')->content(['Projects']),
            'edit' => EditRecord::route('/{record}/edit'),
        ]);
    Panel::make('studio')->resources([$this->projects])->register();
    $page = $this->get('/studio/projects/1/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $this->postJson($page['methodsUrl'], [
        'component' => 'edit', 'method' => 'submit', 'state' => ['name' => 'Locked'], 'editBaseline' => $page['schema'][0]['props']['editBaseline'],
    ])->assertOk()->assertJsonPath('actionSuccess.redirectUrl', url('/studio/projects'))->assertJsonPath('notifications.0.title', 'Saved')
        ->assertJsonMissingPath('submitted.editBaseline');
    expect(Project::sole()->name)->toBe('Locked');
    $this->getJson('/studio/projects/1/edit')->assertForbidden();
});

it('confirms an edit that leaves the record read-only without filling the closing form again', function (): void {
    $this->projects->authorizeEditUsing(static fn (Project $record): bool => $record->name !== 'Locked');
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$this->projects->getAction('edit')->subject($this->project)->modal(Modal::make()->lazy(false))]),
    ])->register();
    $this->get('/studio/projects', ['X-Inertia' => 'true'])->assertOk()->assertDontSee('editBaseline');
    $baseline = $this->postJson('/studio/projects', openProject())->assertOk()->json('result.schema.0.props.editBaseline');
    $this->postJson('/studio/projects', saveProject($baseline, 'Locked'))->assertOk()
        ->assertJsonPath('result.completion.close', true)->assertJsonPath('notifications.0.title', 'Saved');
    expect(Project::sole()->name)->toBe('Locked');
    $this->postJson('/studio/projects', openProject())->assertNotFound();
});

it('keeps a concurrent child edit when a save mutation removes that child', function (): void {
    DB::statement('create table briefs (id integer primary key, project_id integer, summary text)');
    $brief = Brief::forceCreate(['project_id' => 1, 'summary' => 'Original']);
    $this->projects->actions([EditAction::make()
        ->schema([TextInput::make('name'), Repeater::make('briefs')->relationship()->schema([TextInput::make('summary')])])
        ->mutateDataUsing(static fn (array $data): array => [...$data, 'briefs' => []])]);
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$this->projects->getAction('edit')->subject($this->project)]),
    ])->register();
    $form = $this->postJson('/studio/projects', openProject())->assertOk()->json('result.schema.0.props');
    $brief->forceFill(['summary' => 'Changed'])->save();
    $this->postJson('/studio/projects', saveProject($form['editBaseline'], 'New', $form['state']))->assertOk()
        ->assertJsonPath('result.conflict.reason', 'structure')->assertJsonMissingPath('notifications');
    expect(Brief::sole()->summary)->toBe('Changed')->and(Project::sole()->name)->toBe('Atlas');
});

it('checks the underlying foreign key of an aliased relationship field', function (): void {
    DB::statement('create table briefs (id integer primary key, summary text)');
    DB::statement('alter table projects add featured_id integer default 1');
    Brief::forceCreate(['summary' => 'First']);
    Brief::forceCreate(['summary' => 'Second']);
    $this->projects->attributes([Attribute::make('name')])
        ->actions([EditAction::make()->schema([
            TextInput::make('name'),
            Select::make('highlight')->relationship('featured', 'summary')->authorizeOptionUsing(static fn (): bool => true),
        ])]);
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$this->projects->getAction('edit')->subject($this->project)]),
    ])->register();
    $baseline = $this->postJson('/studio/projects', openProject())->assertOk()
        ->assertJsonPath('result.schema.0.props.state.highlight', null)->json('result.schema.0.props.editBaseline');
    $this->postJson('/studio/projects', saveProject($baseline, 'New', ['highlight' => '2']))->assertOk()
        ->assertJsonPath('notifications.0.title', 'Saved');
    expect(Project::sole()->featured_id)->toBe(1)->and(Project::sole()->name)->toBe('New');
});

it('saves the parent before its relationships and rolls both back on failure', function (): void {
    DB::statement('create table briefs (id integer primary key, project_id integer, summary text)');
    Brief::forceCreate(['project_id' => 1, 'summary' => 'Original']);
    $this->projects->actions([EditAction::make()
        ->schema([
            TextInput::make('name'),
            Section::make()->relationship('brief')->schema([TextInput::make('summary')]),
        ])
        ->using(static function (Project $record, array $data): Project {
            expect($record->brief()->sole()->summary)->toBe('Original');
            $record->name = $data['name'];
            $record->save();

            return $record;
        })
        ->after(static function (Project $record): never {
            expect($record->brief()->sole()->summary)->toBe('Updated');

            throw new ActionFailed('Unable to update project.');
        })]);
    $edit = $this->projects->getAction('edit')->subject($this->project);
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$edit->getForm()]),
    ])->register();
    $baseline = $this->get('/studio/projects', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.editBaseline');
    $this->postJson('/studio/projects', [
        'component' => 'edit', 'method' => 'submit', 'editBaseline' => $baseline,
        'state' => ['name' => 'New', 'brief.summary' => 'Updated'],
    ])->assertOk()->assertJsonPath('outcome', 'failure')->assertJsonMissingPath('notifications');
    expect(Project::sole()->name)->toBe('Atlas')->and(Brief::sole()->summary)->toBe('Original');
});
