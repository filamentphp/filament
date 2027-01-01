<?php

namespace Replicating;

use Filament\Actions\ActionFailed;
use Filament\Actions\ReplicateAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LogicException;

class Project extends Model
{
    use SoftDeletes;

    public $timestamps = false;

    protected $attributes = ['status' => 'draft'];

    protected $casts = ['metadata' => 'array'];

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function notes(): MorphMany
    {
        return $this->morphMany(Note::class, 'notable');
    }

    public function cover(): MorphOne
    {
        return $this->morphOne(Cover::class, 'coverable');
    }
}

class Task extends Model
{
    public $timestamps = false;

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}

class Comment extends Model
{
    public $timestamps = false;
}

class Tag extends Model
{
    public $timestamps = false;
}

class Client extends Model
{
    public $timestamps = false;
}

class Note extends Model
{
    public $timestamps = false;
}

class Cover extends Model
{
    public $timestamps = false;
}

beforeEach(function (): void {
    $this->actingAs(new GenericUser(['id' => 7]));
    DB::statement('create table projects (id integer primary key, name text not null, slug text unique, status text, completed_at text, client_id integer, deleted_at text, metadata text)');
    DB::statement('create table tasks (id integer primary key, project_id integer, name text)');
    DB::statement('create table clients (id integer primary key, name text)');
    DB::statement('create table comments (id integer primary key, project_id integer, body text)');
    DB::statement('create table tags (id integer primary key, name text, allowed boolean)');
    DB::statement('create table project_tag (project_id integer, tag_id integer, primary key (project_id, tag_id))');
    DB::statement('create table notes (id integer primary key, notable_type text, notable_id integer, body text)');
    DB::statement('create table covers (id integer primary key, coverable_type text, coverable_id integer, caption text)');
    $this->project = Project::forceCreate(['name' => 'Atlas', 'slug' => 'atlas', 'status' => 'active', 'completed_at' => '2026-12-01']);
    $this->project->tasks()->forceCreate(['name' => 'Plan']);
});

function registerTable(ReplicateAction $action): void
{
    $table = Table::make()->query(Project::withTrashed())->columns([TextColumn::make('name')])->recordActions([$action]);
    Panel::make('studio')->pages([Page::make('projects')->content([$table])])->register();
}

/** @return list<array<string, mixed>> */
function rows(): array
{
    return test()->postJson('/studio/projects', ['component' => 'table', 'method' => 'getRecords'])->assertOk()->json('result.records');
}

/**
 * @param  array<string, mixed>  $row
 * @return array<string, mixed>
 */
function openReplicate(array $row): array
{
    return [
        'component' => $row['recordActions'][0]['key'], 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal'],
        'table' => ['component' => 'table', 'key' => $row['key']],
    ];
}

/**
 * @param  array<string, mixed>  $row
 * @param  array<string, mixed>  $state
 * @return array<string, mixed>
 */
function submitReplicate(array $row, array $state = []): array
{
    return [
        'component' => $row['recordActions'][0]['key'], 'method' => 'applySurface',
        'table' => ['component' => 'table', 'key' => $row['key']],
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => (object) $state, 'arguments' => (object) [],
        ]],
    ];
}

it('copies a record without a form, leaving out excluded attributes and related records', function (): void {
    registerTable(ReplicateAction::make()
        ->requiresConfirmation()
        ->excludeAttributes(['completed_at'])
        ->beforeReplicaSaved(static function (Project $replica, Project $record): void {
            $replica->slug = "{$record->slug}-copy";
        }));
    $row = rows()[0];
    expect($row['recordActions'][0]['surfaces']['modal']['props'])->toMatchArray([
        'heading' => 'Replicate Project', 'description' => 'Are you sure you would like to do this?', 'submitActionLabel' => 'Replicate',
    ]);
    $this->postJson('/studio/projects', submitReplicate($row))->assertOk()
        ->assertJsonPath('notifications.0.title', 'Replicated');

    expect(Project::find(2)->only(['name', 'slug', 'status', 'completed_at']))->toBe(['name' => 'Atlas', 'slug' => 'atlas-copy', 'status' => 'active', 'completed_at' => null])
        ->and($this->project->refresh()->slug)->toBe('atlas')
        ->and(Task::pluck('project_id')->all())->toBe([1]);
});

it('uses `mutateRecordDataUsing()` to change the copy when there is no form', function (?array $schema): void {
    registerTable(ReplicateAction::make()
        ->schema($schema)
        ->mutateRecordDataUsing(static fn (array $data): array => [...$data, 'slug' => "{$data['name']}-2", 'status' => 'draft']));
    $this->postJson('/studio/projects', openReplicate(rows()[0]))->assertOk();
    $this->postJson('/studio/projects', submitReplicate(rows()[0]))->assertOk();

    expect(Project::find(2)->only(['slug', 'status', 'completed_at']))->toBe(['slug' => 'Atlas-2', 'status' => 'draft', 'completed_at' => '2026-12-01']);
})->with(['no schema' => [null], 'empty schema' => [[]]]);

it('lets only submitted form values replace copied model defaults', function (?array $schema, array $state, string $status): void {
    registerTable(ReplicateAction::make()->excludeAttributes(['slug'])->schema($schema));
    $row = rows()[0];
    $this->postJson('/studio/projects', openReplicate($row))->assertOk();
    $this->postJson('/studio/projects', submitReplicate($row, $state))->assertOk();

    expect(Project::find(2)->status)->toBe($status);
})->with([
    'no form' => [null, [], 'active'],
    'unrelated field' => [[TextInput::make('name')], ['name' => 'Copy'], 'active'],
    'explicit default' => [[TextInput::make('status')], ['status' => 'draft'], 'draft'],
]);

it('keeps same-named JSON children when excluding root attributes', function (): void {
    $this->project->forceFill(['metadata' => [['name' => 'JSON child']]])->save();
    registerTable(ReplicateAction::make()->excludeAttributes(['name', 'slug'])->schema([
        TextInput::make('name'),
        Repeater::make('details')->attribute('metadata')->schema([TextInput::make('name')]),
    ]));
    $state = $this->postJson('/studio/projects', openReplicate(rows()[0]))->assertOk()->json('result.schema.0.props.state');

    expect($state['name'])->toBe('')->and($state['details.0.name'])->toBe('JSON child');
});

it('excludes association foreign keys using their form paths', function (): void {
    $client = Client::forceCreate(['name' => 'Client']);
    $this->project->forceFill(['client_id' => $client->getKey()])->save();
    registerTable(ReplicateAction::make()->excludeAttributes(['slug', 'client_id'])->schema([
        Select::make('customer')->relationship('client', 'name')->authorizeOptionUsing(static fn (): bool => true),
    ]));
    $row = rows()[0];
    $state = $this->postJson('/studio/projects', openReplicate($row))->assertOk()->json('result.schema.0.props.state');
    expect($state['customer'])->toBeNull();
    $this->postJson('/studio/projects', submitReplicate($row, $state))->assertOk();
    expect(Project::find(2)->client_id)->toBeNull();
});

it('excludes root attributes using their aliased and nested field paths', function (): void {
    registerTable(ReplicateAction::make()->excludeAttributes(['name', 'slug'])->schema([
        TextInput::make('title')->attribute('name'),
        Section::make()->statePath('settings')->schema([TextInput::make('permalink')->attribute('slug')]),
        Repeater::make('tasks')->relationship()->schema([TextInput::make('name')]),
    ]));
    $row = rows()[0];
    $state = $this->postJson('/studio/projects', openReplicate($row))->assertOk()->json('result.schema.0.props.state');

    expect($state['title'])->toBe('')->and($state['settings.permalink'])->toBe('')
        ->and($state['tasks.0.name'])->toBe('Plan');

    $this->postJson('/studio/projects', submitReplicate($row, [...$state, 'title' => 'New project', 'settings.permalink' => 'new-project']))->assertOk()->assertJsonMissingPath('result.errors');

    expect(Project::find(2)->only(['name', 'slug']))->toBe(['name' => 'New project', 'slug' => 'new-project'])
        ->and(Task::where('project_id', 2)->value('name'))->toBe('Plan');
});

it('fills the form from the source and copies the owned records it lists', function (): void {
    $seen = [];
    registerTable(ReplicateAction::make()
        ->schema([
            TextInput::make('name')->required(),
            TextInput::make('slug')->required(),
            Repeater::make('tasks')->relationship()->schema([TextInput::make('name')]),
        ])
        ->excludeAttributes(['slug'])
        ->mutateRecordDataUsing(static fn (array $data): array => [...$data, 'name' => "{$data['name']} (copy)"])
        ->after(static function (Project $record, Project $replica) use (&$seen): void {
            $seen = [$record->getKey(), $replica->getKey()];
        })
        ->successRedirectUrl(static fn (Project $replica): string => "/studio/projects/{$replica->getKey()}"));
    $row = rows()[0];
    $state = $this->postJson('/studio/projects', openReplicate($row))->assertOk()->json('result.schema.0.props.state');
    expect($state['name'])->toBe('Atlas (copy)')->and($state['slug'])->toBe('')
        ->and($state['tasks.0.name'])->toBe('Plan')->and($state)->toHaveKey('tasks.0._record', null);

    $this->postJson('/studio/projects', submitReplicate($row, [...$state, 'slug' => '']))->assertOk()->assertJsonPath('result.errors.slug', 'The slug field is required.');
    expect(Project::count())->toBe(1);

    $this->postJson('/studio/projects', submitReplicate($row, [...$state, 'slug' => 'atlas-copy']))->assertOk()
        ->assertJsonPath('result.actionSuccess.redirectUrl', '/studio/projects/2');
    expect($seen)->toBe([1, 2])
        ->and(Project::find(2)->only(['name', 'slug', 'status']))->toBe(['name' => 'Atlas (copy)', 'slug' => 'atlas-copy', 'status' => 'active'])
        ->and(Task::orderBy('id')->get(['id', 'project_id', 'name'])->toArray())->toBe([
            ['id' => 1, 'project_id' => 1, 'name' => 'Plan'],
            ['id' => 2, 'project_id' => 2, 'name' => 'Plan'],
        ]);
});

it('copies owned morph-one and morph-many records to the copy', function (): void {
    $this->project->notes()->forceCreate(['body' => 'Kickoff']);
    $this->project->cover()->forceCreate(['caption' => 'Blue']);
    // Another kind of record with the copy's key, so a copy that ignores the type would show it.
    Note::forceCreate(['notable_type' => Client::class, 'notable_id' => 2, 'body' => 'Client note']);
    registerTable(ReplicateAction::make()->excludeAttributes(['slug'])->schema([
        TextInput::make('name'),
        Repeater::make('notes')->relationship()->schema([TextInput::make('body')]),
        Section::make()->relationship('cover')->schema([TextInput::make('caption')]),
    ]));
    $row = rows()[0];
    $state = $this->postJson('/studio/projects', openReplicate($row))->assertOk()->json('result.schema.0.props.state');
    expect($state)->toMatchArray(['notes.0.body' => 'Kickoff', 'cover.caption' => 'Blue']);

    $this->postJson('/studio/projects', submitReplicate($row, $state))->assertOk()->assertJsonPath('notifications.0.title', 'Replicated');

    expect(Note::orderBy('id')->get(['notable_type', 'notable_id', 'body'])->toArray())->toBe([
        ['notable_type' => Project::class, 'notable_id' => 1, 'body' => 'Kickoff'],
        ['notable_type' => Client::class, 'notable_id' => 2, 'body' => 'Client note'],
        ['notable_type' => Project::class, 'notable_id' => 2, 'body' => 'Kickoff'],
    ])->and(Cover::orderBy('id')->get(['coverable_type', 'coverable_id', 'caption'])->toArray())->toBe([
        ['coverable_type' => Project::class, 'coverable_id' => 1, 'caption' => 'Blue'],
        ['coverable_type' => Project::class, 'coverable_id' => 2, 'caption' => 'Blue'],
    ]);
});

it('links the copy only to the related records the user may still choose', function (): void {
    $this->project->tags()->attach([Tag::forceCreate(['name' => 'Design', 'allowed' => true])->getKey(), Tag::forceCreate(['name' => 'Legacy', 'allowed' => false])->getKey()]);
    registerTable(ReplicateAction::make()->excludeAttributes(['slug'])->schema([
        Select::make('tags')->multiple()->relationship(titleAttribute: 'name')
            ->authorizeOptionUsing(static fn (Tag $record): bool => (bool) $record->allowed),
    ]));
    $row = rows()[0];
    $state = $this->postJson('/studio/projects', openReplicate($row))->assertOk()->json('result.schema.0.props.state');
    expect($state['tags'])->toBe(['1']);
    $this->postJson('/studio/projects', submitReplicate($row, ['tags' => [1, 2]]))->assertOk()->assertJsonPath('result.errors.tags', 'The selected tags is invalid.');
    $this->postJson('/studio/projects', submitReplicate($row, $state))->assertOk()->assertJsonMissingPath('result.errors');

    expect(DB::table('project_tag')->where('project_id', 2)->pluck('tag_id')->all())->toBe([1])
        ->and(DB::table('project_tag')->where('project_id', 1)->count())->toBe(2);
});

it('keeps a linked record instead of copying it', function (): void {
    $this->project->client()->associate(Client::forceCreate(['name' => 'Acme']))->save();
    registerTable(ReplicateAction::make()->schema([
        Section::make()->relationship('client', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->schema([TextInput::make('name')]),
    ]));
    $this->withoutExceptionHandling();

    expect(fn () => $this->postJson('/studio/projects', openReplicate(rows()[0])))->toThrow(LogicException::class, 'linked [client] record');
});

it('rejects linked layouts returned by a dynamic schema at open and submit', function (bool $onSubmit, bool $inItems): void {
    $this->project->client()->associate(Client::forceCreate(['name' => 'Acme']))->save();
    $linked = ! $onSubmit;
    $children = static function () use (&$linked, $inItems): array {
        return $linked ? [Section::make()->relationship($inItems ? 'project' : 'client', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->schema([TextInput::make('name')])] : [TextInput::make('name')];
    };
    registerTable(ReplicateAction::make()->schema([$inItems ? Repeater::make('tasks')->relationship()->schema($children) : Section::make()->schema($children)]));
    $row = rows()[0];
    $state = [];

    if ($onSubmit) {
        $state = $this->postJson('/studio/projects', openReplicate($row))->assertOk()->json('result.schema.0.props.state');
        $linked = true;
    }

    $this->withoutExceptionHandling();

    expect(fn () => $this->postJson('/studio/projects', $onSubmit ? submitReplicate($row, $state) : openReplicate($row)))
        ->toThrow(LogicException::class, $inItems ? 'linked [project] record' : 'linked [client] record');
    expect(Project::count())->toBe(1)->and(Client::first()->name)->toBe('Acme');
})->with(['open' => false, 'submit' => true])->with(['section' => false, 'items' => true]);

it('checks view, create and replicate access to the source on the server', function (string $denied): void {
    Gate::policy(Project::class, (new class
    {
        public static string $denied = '';

        public function view(GenericUser $user, Project $project): bool
        {
            return self::$denied !== 'view';
        }

        public function create(GenericUser $user): bool
        {
            return self::$denied !== 'create';
        }

        public function replicate(GenericUser $user, Project $project): bool
        {
            return self::$denied !== 'replicate';
        }
    })::class);
    registerTable(ReplicateAction::make()->excludeAttributes(['slug']));
    $row = rows()[0];
    Gate::getPolicyFor(Project::class)::$denied = $denied;

    expect(rows()[0]['recordActions'][0]['hidden'] ?? false)->toBe($denied !== '');
    $this->postJson('/studio/projects', openReplicate($row))->assertStatus($denied === '' ? 200 : 404);
    $this->postJson('/studio/projects', submitReplicate($row))->assertStatus($denied === '' ? 200 : 404);
    expect(Project::count())->toBe($denied === '' ? 2 : 1);
})->with(['', 'view', 'create', 'replicate']);

it('restricts copies with `authorizeReplicateUsing()` and hides deleted records', function (): void {
    $projects = Resource::make(Project::class)->authorizeReplicateUsing(static fn (Project $record): bool => $record->status === 'active');

    expect($projects->canReplicate($this->project))->toBeTrue();
    $this->project->status = 'archived';
    expect($projects->canReplicate($this->project))->toBeFalse()
        ->and(fn () => $projects->authorizeReplicate($this->project))->toThrow(AuthorizationException::class);

    $this->project->forceFill(['status' => 'active'])->save();
    $this->project->delete();
    registerTable(ReplicateAction::make());
    $row = rows()[0];
    expect($row['recordActions'][0]['hidden'] ?? false)->toBeTrue();
    $this->postJson('/studio/projects', openReplicate($row))->assertNotFound();
    $this->postJson('/studio/projects', submitReplicate($row))->assertNotFound();
    expect(Project::withTrashed()->count())->toBe(1);
});

it('stops the copy when a hook halts it', function (): void {
    registerTable(ReplicateAction::make()
        ->excludeAttributes(['slug'])
        ->before(static function (ReplicateAction $action): void {
            $action->failure('Upgrade to copy projects.');
            $action->halt();
        }));
    $this->postJson('/studio/projects', submitReplicate(rows()[0]))->assertOk()
        ->assertJsonMissingPath('notifications.0.title');
    expect(Project::count())->toBe(1);
});

it('runs without a page', function (): void {
    $replica = ReplicateAction::make()->record($this->project)->excludeAttributes(['slug'])
        ->mutateRecordDataUsing(static fn (array $data): array => [...$data, 'name' => 'Atlas II'])
        ->run();

    expect($replica)->toBeInstanceOf(Project::class)
        ->and($replica->refresh()->only(['name', 'slug', 'status']))->toBe(['name' => 'Atlas II', 'slug' => null, 'status' => 'active']);
});

it('keeps the copy in the relationship of a related records page', function (): void {
    $this->project->tags()->attach(Tag::forceCreate(['name' => 'Urgent', 'allowed' => true]));
    $tasks = Resource::make(Task::class)->table(Table::make()->columns([TextColumn::make('name')]));
    $tags = Resource::make(Tag::class)->table(Table::make()->columns([TextColumn::make('name')]));
    $related = static fn (string $relationship, Resource $resource): ManageRelatedRecords => ManageRelatedRecords::route("/{record}/{$relationship}")
        ->relationship($relationship)->relatedResource($resource)
        ->table(static fn (Table $table): Table => $table->recordActions([ReplicateAction::make()]));
    Panel::make('studio')->resources([
        Resource::make(Project::class)->pages(['tasks' => $related('tasks', $tasks), 'tags' => $related('tags', $tags)]),
        $tasks, $tags,
    ])->register();

    foreach (['tasks', 'tags'] as $relationship) {
        $row = $this->postJson("/studio/projects/1/{$relationship}", ['component' => $relationship, 'method' => 'getRecords'])->assertOk()->json('result.records.0');
        $this->postJson("/studio/projects/1/{$relationship}", [
            ...submitReplicate($row), 'table' => ['component' => $relationship, 'key' => $row['key']],
        ])->assertOk()->assertJsonPath('notifications.0.title', 'Replicated');
    }

    expect(Task::pluck('project_id')->all())->toBe([1, 1])
        ->and($this->project->tags()->pluck('name')->all())->toBe(['Urgent', 'Urgent']);
});

it('opens the copy from a record page when the user may edit it', function (bool $canEdit, bool $stays): void {
    $replicate = ReplicateAction::make()->excludeAttributes(['slug']);
    $projects = Resource::make(Project::class)->recordTitleAttribute('name')
        ->authorizeEditUsing(static fn (): bool => $canEdit)
        ->form(Schema::make()->components([TextInput::make('name')]))
        ->pages([
            'view' => ViewRecord::route('/{record}')->headerActions([$stays ? $replicate->successRedirectUrl(null) : $replicate]),
            'edit' => EditRecord::route('/{record}/edit'),
        ]);
    Panel::make('studio')->resources([$projects])->register();
    $key = $this->get('/studio/projects/1', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.headerActions.0.surfaces.modal.props.heading', 'Replicate Atlas')
        ->json('props.page.headerActions.0.key');

    $this->postJson('/studio/projects/1', ['component' => $key, 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => (object) [], 'arguments' => (object) [],
    ]]])->assertOk()->assertJsonPath('result.actionSuccess.redirectUrl', $canEdit && ! $stays ? url('/studio/projects/2/edit') : null);
})->with(['editable' => [true, false], 'not editable' => [false, false], 'explicitly staying' => [true, true]]);

it('replicates a project from its edit page', function (): void {
    $fixture = json_decode(file_get_contents(__DIR__ . '/../../../conformance/replicate-action.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::table('tasks')->delete();
    $this->project->forceFill(['name' => $fixture['source']['name'], 'status' => $fixture['source']['status'], 'completed_at' => $fixture['source']['completed_at'], 'slug' => null])->save();

    foreach ($fixture['source']['tasks'] as $name) {
        $this->project->tasks()->forceCreate(['name' => $name]);
    }

    foreach ($fixture['source']['comments'] as $body) {
        $this->project->comments()->forceCreate(['body' => $body]);
    }
    Gate::policy(Project::class, (new class
    {
        public static bool $denied = false;

        public function replicate(GenericUser $user, Project $project): bool
        {
            return ! self::$denied;
        }
    })::class);
    $replicate = ReplicateAction::make()
        ->schema([
            TextInput::make('name')->required(),
            Repeater::make('tasks')->relationship()->schema([TextInput::make('name')]),
        ])
        ->excludeAttributes(['completed_at'])
        ->mutateRecordDataUsing(static fn (array $data): array => [...$data, 'name' => "{$data['name']} (copy)"])
        ->before(static function (ReplicateAction $action, array $data): void {
            if ($data['name'] === 'Paused') {
                $action->failure('Check your plan.');
                $action->halt();
            }
        })
        ->after(static function (Project $replica) use ($fixture): void {
            if ($replica->name === 'Rollback') {
                throw new ActionFailed($fixture['failure']);
            }
        });
    $projects = Resource::make(Project::class)->recordTitleAttribute('name')
        ->form(Schema::make()->components([TextInput::make('name')]))
        ->pages(['edit' => EditRecord::route('/{record}/edit')->headerActions([$replicate])]);
    Panel::make('studio')->resources([$projects])->register();
    $button = $this->get('/studio/projects/1/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page.headerActions.0');
    expect($button['props']['label'])->toBe($fixture['label'])
        ->and($button['surfaces']['modal']['props'])->toMatchArray(['heading' => $fixture['heading'], 'submitActionLabel' => $fixture['submit']]);
    $open = ['component' => $button['key'], 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']];
    $state = $this->postJson('/studio/projects/1/edit', $open)->assertOk()->json('result.schema.0.props.state');
    expect($state['name'])->toBe($fixture['fill'])
        ->and([$state['tasks.0.name'], $state['tasks.1.name']])->toBe($fixture['source']['tasks']);
    $submit = static fn (array $values): array => ['component' => $button['key'], 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => $values, 'arguments' => (object) [],
    ]]];

    foreach ($fixture['cases'] as $case) {
        $response = $this->postJson('/studio/projects/1/edit', $submit([...$state, 'name' => $case['name']]))->assertOk();
        match ($case['outcome']) {
            'validation' => $response->assertJsonStructure(['result' => ['errors' => ['name']]]),
            'halt' => $response->assertJsonPath('result.outcome', 'halt')->assertJsonPath('result.message', $case['message'])->assertJsonMissingPath('notifications'),
            'failure' => $response->assertJsonPath('result.outcome', 'failure')->assertJsonPath('result.message', $fixture['failure'])->assertJsonMissingPath('notifications'),
            'success' => $response->assertJsonPath('notifications.0.title', $fixture['notification'])
                ->assertJsonPath('result.actionSuccess.redirectUrl', url('/studio/projects/2/edit')),
        };
        expect(Project::count())->toBe($case['count']);
    }

    $replica = Project::findOrFail(2);
    expect($replica->only(['name', 'status', 'completed_at']))->toBe(Arr::except($fixture['replica'], ['tasks', 'comments']))
        ->and($replica->tasks()->pluck('name')->all())->toBe($fixture['replica']['tasks'])
        ->and($replica->comments()->pluck('body')->all())->toBe($fixture['replica']['comments'])
        ->and($this->project->refresh()->tasks()->pluck('id')->all())->toBe([1, 2]);

    Gate::getPolicyFor(Project::class)::$denied = true;
    $this->postJson('/studio/projects/1/edit', $open)->assertStatus($fixture['denied']);
    $this->postJson('/studio/projects/1/edit', $submit([...$state, 'name' => 'Denied']))->assertStatus($fixture['denied']);
    expect(Project::count())->toBe(2);
});

it('replaces the write with `using()`', function (): void {
    registerTable(ReplicateAction::make()
        ->schema([TextInput::make('name')->required()])
        ->using(static function (array $data, Project $record): Project {
            $replica = $record->replicate(['slug'])->forceFill([...$data, 'status' => 'draft']);
            $replica->save();

            return $replica;
        }));
    $this->postJson('/studio/projects', submitReplicate(rows()[0], ['name' => 'Orion']))->assertOk()->assertJsonPath('notifications.0.title', 'Replicated');

    expect(Project::find(2)->only(['name', 'slug', 'status']))->toBe(['name' => 'Orion', 'slug' => null, 'status' => 'draft']);
});

it('translates its built-in text', function (): void {
    app()->setLocale('ar');
    registerTable(ReplicateAction::make()->excludeAttributes(['slug']));
    $row = rows()[0];

    expect($row['recordActions'][0]['props']['label'])->toBe('نسخة')
        ->and($row['recordActions'][0]['surfaces']['modal']['props'])->toMatchArray(['heading' => 'استنساخ Project', 'submitActionLabel' => 'نسخ']);
    $this->postJson('/studio/projects', submitReplicate($row))->assertOk()->assertJsonPath('notifications.0.title', 'تم النسخ');
});
