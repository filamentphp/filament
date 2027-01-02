<?php

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Infolists\Components\Entry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\AfterSaveException;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\Operation;
use Filament\Schema as FilamentSchema;
use Filament\Schemas\Components\Center;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Concerns\EntanglesStateWithSingularRelationship;
use Filament\Schemas\Method;
use Filament\Upload;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class PersistedLayout extends Component
{
    use EntanglesStateWithSingularRelationship;

    public function getType(): string
    {
        return 'post-details';
    }
}

class PersistedOrganization extends Model {}

class PersistedPost extends Model
{
    protected $table = 'posts';

    protected $guarded = [];

    protected $casts = ['notes' => 'array'];

    public $timestamps = false;

    public function comments(): HasMany
    {
        return $this->hasMany(PersistedComment::class, 'post_id');
    }

    public function comment(): HasOne
    {
        return $this->hasOne(PersistedComment::class, 'post_id');
    }

    public function lastComment(): HasOne
    {
        return $this->comment()->latest('id');
    }

    public function metadata(): HasOne
    {
        return $this->hasOne(PersistedMetadata::class, 'post_id');
    }
}

class FailingPostObserver implements ShouldHandleEventsAfterCommit
{
    public function __construct(
        private readonly Throwable $exception,
    ) {}

    public function created(PersistedPost $post): never
    {
        throw $this->exception;
    }
}

class PersistedComment extends Model
{
    protected $table = 'comments';

    protected $guarded = [];

    protected $casts = ['options' => AsArrayObject::class];

    public $timestamps = false;

    public function organization(): BelongsTo
    {
        return $this->belongsTo(PersistedOrganization::class);
    }

    public function replies(): HasMany
    {
        return $this->hasMany(PersistedReply::class, 'comment_id');
    }

    public function reply(): HasOne
    {
        return $this->hasOne(PersistedReply::class, 'comment_id');
    }
}

class PersistedReply extends Model
{
    protected $table = 'replies';

    protected $guarded = [];

    public $timestamps = false;

    public function followups(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}

class PersistedMetadata extends Model
{
    protected $table = 'metadata';

    protected $guarded = [];

    public $timestamps = false;
}

beforeEach(function (): void {
    config(['database.default' => 'testing', 'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    Schema::create('posts', static function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->string('subtitle')->nullable();
        $table->string('owner')->default('original');
        $table->string('untouched')->default('kept');
        $table->json('notes')->nullable();
    });
    Schema::create('comments', static function (Blueprint $table): void {
        $table->id();
        $table->foreignId('post_id')->constrained('posts');
        $table->foreignId('organization_id')->nullable();
        $table->string('body');
        $table->unsignedInteger('position')->default(0);
    });
    Schema::create('replies', static function (Blueprint $table): void {
        $table->id();
        $table->foreignId('comment_id')->constrained('comments');
        $table->foreignId('parent_id')->nullable()->constrained('replies');
        $table->string('body');
    });
    Schema::create('metadata', static function (Blueprint $table): void {
        $table->id();
        $table->foreignId('post_id')->constrained('posts');
        $table->string('summary');
    });
});

function persistenceForm(ModelPersistence $mapping, ?ModelPersistence $comments = null, ?ModelPersistence $metadata = null, ?ModelPersistence $replies = null, string | object $subject = PersistedPost::class): Form
{
    return Form::make('form')->subject($subject)->persistence($mapping)->schema([
        TextInput::make('headline')->attribute('title')->required(),
        TextInput::make('owner')->submitted(false),
        ...($metadata === null ? [] : [Section::make('Metadata')->statePath('metadata')->relationship('metadata', persistence: $metadata)->schema([TextInput::make('summary')])]),
        ...($comments === null ? [] : [Repeater::make('comments')->relationship('comments', $comments)->schema([
            TextInput::make('body')->required(),
            Repeater::make('replies')->relationship('replies', persistence: $replies ?? ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
                ->schema([TextInput::make('body')]),
        ])]),
    ]);
}

function registerPersistenceForm(Form $form): void
{
    if ($form->getPersistence() !== null && ! $form->shouldSubmitDirectly()) {
        $form->protectAgainstConflicts();
    }

    Panel::make('admin')->pages([Page::make('persistence')->content([$form])])->register();
}

/** @return array<string, mixed> */
function loadPersistenceForm(): array
{
    return test()->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props');
}

/**
 * @param  array<string, mixed>  $form
 * @return array<string, mixed>
 */
function persistenceEdit(array $form): array
{
    return ['component' => 'form', 'method' => 'submit', 'editBaseline' => $form['editBaseline']];
}

/** @return array<string, mixed> */
function preparePersistenceEditor(): array
{
    return test()->postJson('/admin/persistence', [
        'component' => 'owner.edit', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal'],
    ])->assertOk()->json('result.schema.0.props');
}

function postMapping(): ModelPersistence
{
    return ModelPersistence::make()->authorizeUsing(static fn (): bool => true);
}

function persistenceTenantContext(int $organizationId): Context
{
    DB::statement('create table persisted_organizations (id integer primary key)');
    DB::table('persisted_organizations')->insert([['id' => 1], ['id' => 2]]);
    Panel::make('admin')->tenant(PersistedOrganization::class)->scopeModelToTenant(PersistedComment::class, 'organization')->register();

    // Only the form request has a tenant, not the application request.
    $request = Request::create('/admin');
    $route = new Route('GET', 'admin', [])->defaults('filamentPanel', 'admin')->bind($request);
    $request->setRouteResolver(static fn (): Route => $route);
    $request->attributes->set('filament.tenant', PersistedOrganization::findOrFail($organizationId));

    return new Context($request);
}

it('loads and saves fields through relationship hooks after the record saves, in the same transaction', function (bool $rejected): void {
    $calls = new ArrayObject;
    // The form creates a post, then edits it.
    $form = Form::make('form')->subject(static fn (): string | PersistedPost => PersistedPost::first() ?? PersistedPost::class)
        ->persistence(postMapping()->afterCreate(static fn () => $rejected ? throw ValidationException::withMessages(['headline' => 'Rejected.']) : null))
        ->schema([
            TextInput::make('headline')->attribute('title')->required(),
            TextInput::make('subtitle')->saveRelationshipsUsing(static function (PersistedPost $record, ?string $state) use ($calls): void {
                $calls[] = [$record->exists, $record->subtitle, $state];
            }),
            TextInput::make('summary')
                ->loadStateFromRelationshipsUsing(static fn (PersistedPost $record): ?string => $record->metadata()->value('summary'))
                ->saveRelationshipsUsing(static function (PersistedPost $record, ?string $state): void {
                    $record->metadata()->updateOrCreate([], ['summary' => $state]);
                }),
        ]);
    registerPersistenceForm($form);

    $this->postJson('/admin/persistence', ['component' => 'form', 'method' => 'submit', 'state' => ['headline' => 'Launch', 'subtitle' => 'Soon', 'summary' => 'Plans']])->assertOk();

    if ($rejected) {
        expect(PersistedPost::count())->toBe(0)
            ->and(DB::table('metadata')->count())->toBe(0);

        return;
    }

    // A save-only hook runs after its attribute is written. A loading hook replaces the attribute.
    $post = PersistedPost::sole();
    expect($calls->getArrayCopy())->toBe([[true, 'Soon', 'Soon']])
        ->and($post->subtitle)->toBe('Soon')
        ->and(DB::table('metadata')->where('post_id', $post->id)->value('summary'))->toBe('Plans');

    $loaded = loadPersistenceForm();
    expect($loaded['state'])->toMatchArray(['headline' => 'Launch', 'subtitle' => 'Soon', 'summary' => 'Plans']);

    $this->postJson('/admin/persistence', [...persistenceEdit($loaded), 'state' => ['headline' => 'Launch', 'subtitle' => 'Soon', 'summary' => 'Shipped']])->assertOk();
    expect(DB::table('metadata')->where('post_id', $post->id)->value('summary'))->toBe('Shipped');
})->with(['saved' => false, 'rejected' => true]);

it('saves only the selected component and keeps concurrent edits elsewhere detectable', function (bool $existing): void {
    $post = PersistedPost::create(['title' => 'Initial', 'subtitle' => 'Original']);

    if ($existing) {
        $post->metadata()->create(['summary' => 'Old']);
    }
    $comment = $post->comments()->create(['body' => 'Keep']);
    registerPersistenceForm(Form::make('form')->subject(static fn () => $post->fresh())->persistence(postMapping())->schema([
        Section::make('Details')->key('details')->schema([
            TextInput::make('title')->required()->submitUsing(static fn (string $state): string => strtoupper($state)),
            Section::make('Metadata')->relationship('metadata')->schema([TextInput::make('summary')->submitUsing(static fn (string $state): string => strtoupper($state))]),
        ])->footer(Action::make('save')->saveFormComponentOnly('details')),
        TextInput::make('subtitle')->required(),
        Repeater::make('comments')->relationship('comments')->schema([TextInput::make('body')]),
    ]));
    $form = loadPersistenceForm();
    $post->update(['subtitle' => 'Concurrent']);
    $state = ['title' => 'Draft', 'metadata.summary' => 'New', 'subtitle' => 'Unfinished', 'comments' => []];
    $response = $this->postJson('/admin/persistence', [
        ...persistenceEdit($form), 'component' => 'form.details.footer.save', 'method' => 'action', 'state' => $state,
    ])->assertOk()->assertJsonPath('savedPaths', ['title', 'metadata.summary'])->assertJsonPath('state.title', 'DRAFT')->assertJsonMissingPath('state.subtitle');

    expect($response->json('state')['metadata.summary'])->toBe('NEW')
        ->and($post->refresh()->title)->toBe('DRAFT')
        ->and($post->subtitle)->toBe('Concurrent')
        ->and($post->metadata->summary)->toBe('NEW')
        ->and($comment->fresh()->body)->toBe('Keep');

    $this->postJson('/admin/persistence', [
        ...persistenceEdit($response->json()), 'state' => ['title' => 'Another', ...array_slice($state, 1)],
    ])->assertOk()->assertJsonCount(1, 'conflict.fields')->assertJsonPath('conflict.fields.0.path', 'subtitle');
})->with([true, false]);

it('compares a section with the draft even when another relationship changes remotely', function (): void {
    $post = PersistedPost::create(['title' => 'Initial']);
    registerPersistenceForm(Form::make('form')->subject(static fn () => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title')->required(static fn (Get $get): bool => blank($get('comments'))),
        Repeater::make('comments')->relationship('comments')->schema([TextInput::make('body')]),
        Action::make('save')->saveFormComponentOnly('title'),
    ]));
    $form = loadPersistenceForm();
    $post->comments()->create(['body' => 'Remote']);
    $this->postJson('/admin/persistence', [
        ...persistenceEdit($form), 'component' => 'form.save', 'method' => 'action', 'state' => ['title' => '', 'comments' => []],
    ])->assertOk()->assertJsonStructure(['errors' => ['title']]);
    expect($post->refresh()->title)->toBe('Initial');
});

it('reflects the section transaction in the record and the form after a halt', function (bool $rollback): void {
    $post = PersistedPost::create(['title' => 'Initial']);
    registerPersistenceForm(Form::make('form')->subject(static fn () => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title'),
        Text::make(static fn (PersistedPost $subject): string => $subject->title),
        Action::make('save')->saveFormComponentOnly('title')->databaseTransaction()->after(static fn (Action $action): never => $action->halt($rollback)),
    ]));

    $response = $this->postJson('/admin/persistence', [
        ...persistenceEdit(loadPersistenceForm()), 'component' => 'form.save', 'method' => 'action', 'state' => ['title' => 'New'],
    ])->assertOk()->assertJsonPath('outcome', 'halt');
    $expected = $rollback ? 'Initial' : 'New';
    expect($post->refresh()->title)->toBe($expected);
    $response->assertJsonPath('schema.1.props.content', $expected);
    $rollback ? $response->assertJsonMissingPath('savedPaths') : $response->assertJsonPath('savedPaths', ['title'])->assertJsonStructure(['editBaseline']);
})->with([true, false]);

it('reports a committed section save when the form cannot reload', function (): void {
    Exceptions::fake();
    $post = PersistedPost::create(['title' => 'Initial']);
    registerPersistenceForm(Form::make('form')->subject(static fn () => $post->fresh())
        ->persistence(postMapping()->afterSave(static fn (): never => throw new RuntimeException('Late failure.')))
        ->schema([TextInput::make('title'), Action::make('save')->saveFormComponentOnly('title')]));

    $this->postJson('/admin/persistence', [
        ...persistenceEdit(loadPersistenceForm()), 'component' => 'form.save', 'method' => 'action', 'state' => ['title' => 'New'],
    ])->assertOk()->assertExactJson(['result' => null, 'savedWithoutReload' => true]);
    expect($post->refresh()->title)->toBe('New');
});

it('requires the whole repeater to save owned rows and keeps the next save protected', function (): void {
    $post = PersistedPost::create(['title' => 'Initial']);
    $comment = $post->comments()->create(['body' => 'First']);
    $other = $post->comments()->create(['body' => 'Remove']);
    registerPersistenceForm(Form::make('form')->subject(static fn () => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title')->required(),
        Repeater::make('comments')->relationship('comments')->schema([TextInput::make('body')->required()]),
        Section::make()->schema(static fn (): array => [Action::make('saveRow')->saveFormComponentOnly('comments.0.body')]),
        Action::make('saveComments')->saveFormComponentOnly('comments'),
    ]));
    $form = loadPersistenceForm();
    $state = ['title' => '', 'comments' => ['0'], 'comments.0._record' => $comment->id, 'comments.0.body' => 'Edited'];
    $request = ['method' => 'action', 'state' => $state, 'editBaseline' => $form['editBaseline']];
    $this->postJson('/admin/persistence', $request + ['component' => 'form.saveRow'])->assertUnprocessable();
    expect($comment->fresh()->body)->toBe('First')->and($other->fresh())->not->toBeNull();
    $request['component'] = 'form.saveComments';
    $request['editBaseline'] = $this->postJson('/admin/persistence', $request)->assertOk()->assertJsonPath('savedPaths', ['comments'])->json('editBaseline');
    expect($post->fresh()->title)->toBe('Initial')->and($comment->fresh()->body)->toBe('Edited')->and($other->fresh())->toBeNull();
    $request['state']['comments.0.body'] = 'Again';
    $this->postJson('/admin/persistence', $request)->assertOk()->assertJsonPath('savedPaths', ['comments']);
    expect($comment->fresh()->body)->toBe('Again');
});

it('rejects conflict protection on a direct persistence form', function (): void {
    expect(fn () => registerPersistenceForm(Form::make('form')->subject(PersistedPost::class)
        ->persistence(postMapping())->submitDirectly()->protectAgainstConflicts()))
        ->toThrow(LogicException::class, 'A form cannot combine `submitDirectly()` with `protectAgainstConflicts()`.');
});

it('locks the table of the resolved subject when checking for concurrent edits', function (): void {
    $post = PersistedPost::create(['title' => 'Published']);
    DB::statement('create table archived_posts as select * from posts');
    $archive = (new PersistedPost)->setTable('archived_posts');
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $archive->newQuery()->findOrFail($post->id))
        ->persistence(postMapping())->schema([TextInput::make('title')]));

    $this->postJson('/admin/persistence', [...persistenceEdit(loadPersistenceForm()), 'state' => ['title' => 'Archived']])
        ->assertOk()->assertJsonStructure(['submitted']);
    expect($post->fresh()->title)->toBe('Published')
        ->and($archive->newQuery()->sole()->title)->toBe('Archived');
});

it('protects only the forms that opt in, even when they share a mapping', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $mapping = postMapping();
    $editor = static fn (string $key): Form => Form::make($key)->subject(static fn (): PersistedPost => $post->fresh())
        ->persistence($mapping)->schema([TextInput::make('title')]);
    Panel::make('admin')->pages([Page::make('persistence')->content([
        $editor('plain'),
        $editor('protected')->protectAgainstConflicts(),
        $editor('disabled')->protectAgainstConflicts()->protectAgainstConflicts(false),
    ])])->register();

    $baseline = $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonMissingPath('props.page.schema.0.props.editBaseline')
        ->assertJsonMissingPath('props.page.schema.2.props.editBaseline')
        ->json('props.page.schema.1.props.editBaseline');
    expect($baseline)->toBeString();
    $submit = ['method' => 'submit', 'state' => ['title' => 'Edited']];
    $this->postJson('/admin/persistence', ['component' => 'protected', ...$submit])->assertOk()->assertJsonPath('conflict.reason', 'reload');
    $this->postJson('/admin/persistence', ['component' => 'disabled', 'editBaseline' => $baseline, ...$submit])->assertOk()->assertJsonPath('conflict.reason', 'reload');
    expect($post->fresh()->title)->toBe('Original');
    $this->postJson('/admin/persistence', ['component' => 'plain', ...$submit])->assertOk()->assertJsonPath('submitted.state.title', 'Edited')->assertJsonMissingPath('submitted.editBaseline');
    expect($post->fresh()->title)->toBe('Edited');
});

it('allows room for the edit baseline without increasing the form data limit', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    registerPersistenceForm(persistenceForm(postMapping(), subject: $post));
    $request = persistenceEdit(loadPersistenceForm());
    $state = ['headline' => 'Draft', 'owner' => str_repeat('x', 512 * 1024 - 192)];
    $post->update(['title' => 'Published']);

    $response = $this->postJson('/admin/persistence', [...$request, 'state' => $state])->assertOk()->assertJsonPath('conflict.fields.0.saved', 'Published');
    $request['resolutions']['headline'] = ['token' => $response->json('conflict.fields.0.token'), 'choice' => 'draft'];
    $this->postJson('/admin/persistence', [...$request, 'state' => $state])->assertOk()->assertJsonStructure(['submitted']);
    $state['owner'] .= str_repeat('x', 192);
    $this->postJson('/admin/persistence', [...$request, 'state' => $state])->assertStatus(413);
});

it('checks ownership again when a post changes hands after the scoped lookup', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $mapping = ModelPersistence::make()->authorizeUsing(static fn (PersistedPost $subject): bool => $subject->owner === 'original');
    registerPersistenceForm(persistenceForm($mapping, subject: static function () use ($post): PersistedPost {
        $resolved = PersistedPost::where('owner', 'original')->findOrFail($post->getKey());

        if (request()->isMethod('POST')) {
            $post->update(['owner' => 'another', 'title' => 'Private']);
        }

        return $resolved;
    }));
    $request = [...persistenceEdit(loadPersistenceForm()), 'state' => ['headline' => 'Mine']];

    $this->postJson('/admin/persistence', $request)->assertForbidden()->assertDontSee('Private');
    expect($post->fresh()->title)->toBe('Private');
});

it('keeps the winning SQLite write and asks for a fresh comparison without replaying the saver', function (): void {
    $database = tempnam(sys_get_temp_dir(), 'filament-edit-');

    try {
        DB::statement('VACUUM INTO ?', [$database]);
        DB::purge('testing');
        config(['database.connections.testing.database' => $database, 'database.connections.testing.journal_mode' => 'WAL']);
        $post = PersistedPost::create(['title' => 'Original']);
        $other = new PDO('sqlite:' . $database);
        $calls = 0;
        $mapping = postMapping()->saveUsing(static function (PersistedPost $subject, array $data) use ($other, &$calls): PersistedPost {
            $calls++;
            $other->exec("UPDATE posts SET title = 'Intervening write'");
            $subject->update($data);

            return $subject;
        });
        registerPersistenceForm(Form::make('form')->subject($post)->persistence($mapping)->schema([TextInput::make('title')]));
        $request = [...persistenceEdit(loadPersistenceForm()), 'state' => ['title' => 'Draft']];
        $this->postJson('/admin/persistence', $request)->assertOk()->assertJsonPath('conflict.fields', [])->assertJsonMissingPath('submitted');
        $this->postJson('/admin/persistence', $request)->assertOk()->assertJsonPath('conflict.fields.0.saved', 'Intervening write');
        expect($calls)->toBe(1)->and($post->fresh()->title)->toBe('Intervening write');
    } finally {
        DB::purge('testing');
        unlink($database);
    }
});

it('rolls back a `saveUsing()` callback that changes the edited model key in place', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $mapping = postMapping()->saveUsing(static function (PersistedPost $subject): PersistedPost {
        $subject->update(['id' => $subject->getKey() + 1]);

        return $subject;
    });
    registerPersistenceForm(persistenceForm($mapping, subject: $post));
    $request = [...persistenceEdit(loadPersistenceForm()), 'state' => ['headline' => 'Draft']];
    $this->withoutExceptionHandling();
    expect(fn () => $this->postJson('/admin/persistence', $request))
        ->toThrow(LogicException::class, '`saveUsing()` must return the record being edited.');
    expect(PersistedPost::sole()->getKey())->toBe($post->getKey());
});

it('rechecks each comparison before calling a custom saver and validates the merged values', function (): void {
    $post = PersistedPost::create(['title' => 'Original', 'subtitle' => 'Overview'])->refresh();
    $calls = 0;
    $mapping = postMapping()->saveUsing(static function (PersistedPost $subject, array $data) use (&$calls): PersistedPost {
        $calls++;
        $subject->update($data);

        return $subject;
    });
    registerPersistenceForm(Form::make('form')->subject($post)->persistence($mapping)->schema([
        TextInput::make('title')->required(), TextInput::make('subtitle')->required(), TextInput::make('untouched'),
    ]));
    $edit = persistenceEdit(loadPersistenceForm());
    $draft = ['title' => 'Mine', 'subtitle' => null, 'untouched' => 'My other change'];
    $post->newQuery()->update(['title' => 'Theirs', 'subtitle' => 'Rewritten']);
    $submit = fn (array $choices = []) => $this->postJson('/admin/persistence', [...$edit, 'state' => $draft, 'resolutions' => (object) $choices])->assertOk();
    $conflicts = $submit()->assertJsonMissingPath('submitted')->assertJsonPath('conflict.fields.1.draft', null)->json('conflict.fields');
    expect(array_column($conflicts, 'path'))->toBe(['title', 'subtitle']);
    $choices = [
        'title' => ['token' => $conflicts[0]['token'], 'choice' => 'draft'],
        'subtitle' => ['token' => $conflicts[1]['token'], 'choice' => 'draft'],
    ];
    $submit($choices)->assertJsonStructure(['errors' => ['subtitle']]);
    $choices['subtitle']['choice'] = 'saved';
    $post->newQuery()->update(['title' => 'Third edit']);
    $new = $submit($choices)->assertJsonPath('conflict.fields.0.saved', 'Third edit')->json('conflict.fields.0.token');
    expect($calls)->toBe(0)->and($post->fresh()->untouched)->toBe('kept');
    $choices['title']['token'] = $new;
    $submit($choices)->assertJsonPath('submitted.state', ['title' => 'Mine', 'subtitle' => 'Rewritten', 'untouched' => 'My other change']);
    expect($calls)->toBe(1)->and($post->fresh()->title)->toBe('Mine');
});

it('refuses another authorized user’s choice on the same record after an account switch', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $updates = 0;
    $form = Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->protectAgainstConflicts()->schema([
        TextInput::make('headline')->attribute('title')->afterStateUpdated(static function () use (&$updates): void {
            $updates++;
        }),
    ]);
    Panel::make('admin')->login()->canAccessPanel(true)->pages([Page::make('persistence')->content([$form])])->register();
    $editor = new GenericUser(['id' => 7]);
    $this->actingAs($editor);
    $request = [...persistenceEdit(loadPersistenceForm()), 'state' => ['headline' => 'Mine']];
    $post->update(['title' => 'Published']);
    $token = $this->postJson('/admin/persistence', $request)->assertOk()->assertJsonPath('conflict.fields.0.saved', 'Published')->json('conflict.fields.0.token');
    $request['resolutions'] = ['headline' => ['token' => $token, 'choice' => 'draft']];
    $request['updated'] = ['headline'];

    $this->actingAs(new GenericUser(['id' => 8]));
    expect(loadPersistenceForm()['state']['headline'])->toBe('Published');
    $this->postJson('/admin/persistence', [...$request, 'method' => 'afterStateUpdated'])->assertOk()->assertJsonPath('conflict.reason', 'unavailable');
    $this->postJson('/admin/persistence', $request)->assertOk()->assertExactJson(['result' => null, 'conflict' => ['fields' => [], 'reason' => 'unavailable']]);
    expect($updates)->toBe(0)->and($post->fresh()->title)->toBe('Published');

    $this->actingAs($editor)->postJson('/admin/persistence', $request)->assertOk()->assertJsonPath('submitted.state.headline', 'Mine');
    expect($updates)->toBe(1)->and($post->fresh()->title)->toBe('Mine');
});

it('does not let a choice replace a saved value that reverted during review', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    registerPersistenceForm(persistenceForm(postMapping(), subject: $post));
    $request = [...persistenceEdit(loadPersistenceForm()), 'state' => ['headline' => 'Mine']];
    $post->newQuery()->update(['title' => 'Theirs']);
    $token = $this->postJson('/admin/persistence', $request)->assertOk()->json('conflict.fields.0.token');
    $post->newQuery()->update(['title' => 'Original']);
    $this->postJson('/admin/persistence', [...$request, 'resolutions' => ['headline' => ['token' => $token, 'choice' => 'saved']]])
        ->assertOk()->assertJsonPath('conflict.fields.0.saved', 'Original');
    expect($post->fresh()->title)->toBe('Original');
});

it('checks nested edits by record identity across a reorder and rejects a destructive clear', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $first = $post->comments()->create(['body' => 'First', 'position' => 1]);
    $second = $post->comments()->create(['body' => 'Second', 'position' => 2]);
    $reply = $first->replies()->create(['body' => 'Reply']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('title'),
        Repeater::make('comments')->relationship()->orderColumn('position')->schema([
            TextInput::make('body'), Repeater::make('replies')->relationship()->schema([TextInput::make('body')]),
        ]),
    ]));
    $form = loadPersistenceForm();
    $second->update(['position' => 0, 'body' => 'Published']);
    $saved = $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [...$form['state'], 'comments.0.replies.0.body' => 'Revised']])
        ->assertOk()->json('submitted.state');
    expect($saved['comments.0.body'])->toBe('Published');
    expect($reply->fresh()->body)->toBe('Revised')->and($first->fresh()->position)->toBe(2);
    $form = loadPersistenceForm();
    $reply->update(['body' => 'Another edit']);
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => ['title' => 'Mine', 'comments' => []]])
        ->assertOk()->assertJsonPath('conflict.reason', 'structure');
    expect($post->fresh()->title)->toBe('Original')->and($reply->fresh()->body)->toBe('Another edit');
});

it('renders the form grid on edit refresh from the merged draft', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())
        ->columnStart(['md' => static fn (Get $get): int => $get('title') === 'Published' ? 2 : 1])
        ->schema(FilamentSchema::make()->gap(static fn (Get $get): bool => $get('title') !== 'Published')->components([TextInput::make('title')])));
    $form = loadPersistenceForm();
    $post->update(['title' => 'Published']);

    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'method' => 'filament:refreshForm', 'state' => $form['state']])
        ->assertOk()->assertJsonPath('state.title', 'Published')->assertJsonPath('schemaLayout.gap', 'none')
        ->assertJsonPath('gridPlacement.columnStart.md', 2);
});

it('adopts an untouched relationship before comparing an intentional deletion', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $comment = $post->comments()->create(['body' => 'First']);
    registerPersistenceForm(persistenceForm(postMapping(), comments: postMapping(), metadata: postMapping(), subject: static fn (): PersistedPost => $post->fresh()));
    $form = loadPersistenceForm();
    $post->metadata()->create(['summary' => 'New brief']);
    $comment->update(['body' => 'Published']);

    $read = $this->postJson('/admin/persistence', [...persistenceEdit($form), 'method' => 'filament:refreshForm', 'state' => [...$form['state'], 'headline' => 'Mine']])->assertOk()->json();
    expect($read['state'])->toMatchArray(['headline' => 'Mine', 'metadata.summary' => 'New brief', 'comments.0.body' => 'Published']);
    $this->postJson('/admin/persistence', [...persistenceEdit($read), 'state' => ['headline' => 'Mine', 'metadata.summary' => 'Revised', 'comments' => []]])
        ->assertOk()->assertJsonPath('submitted.state.headline', 'Mine');
    expect($post->metadata()->sole()->summary)->toBe('Revised')->and($comment->fresh())->toBeNull();
});

it('keeps browser keys across a reorder and compares a refreshed row independently of a dirty sibling', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $first = $post->comments()->create(['body' => 'First', 'position' => 1]);
    $second = $post->comments()->create(['body' => 'Second', 'position' => 2]);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('title'),
        Repeater::make('comments')->relationship()->orderColumn('position')->schema([TextInput::make('body')]),
    ]));
    $form = loadPersistenceForm();
    $second->update(['position' => 0]);
    $read = $this->postJson('/admin/persistence', [...persistenceEdit($form), 'method' => 'filament:refreshForm', 'state' => $form['state']])
        ->assertOk()->assertJsonPath('state.comments', ['1', '0'])->json();
    expect($read['state']['comments.1.body'])->toBe('Second');

    $second->update(['body' => 'Published']);
    $read = $this->postJson('/admin/persistence', [...persistenceEdit($read), 'method' => 'filament:refreshForm', 'state' => [...$read['state'], 'comments.0.body' => 'Mine']])->assertOk()->json();
    expect($read['state'])->toMatchArray(['comments.0.body' => 'Mine', 'comments.1.body' => 'Published']);
    $this->postJson('/admin/persistence', [...persistenceEdit($read), 'state' => [...$read['state'], 'comments' => ['0']]])
        ->assertOk()->assertJsonPath('submitted.state.comments', ['0']);
    expect($first->fresh()->body)->toBe('Mine')->and($second->fresh())->toBeNull();
});

it('refreshes by record identity without restoring removed draft rows or acknowledging local changes', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $first = $post->comments()->create(['body' => 'First']);
    $post->comments()->create(['body' => 'Second']);
    $third = $post->comments()->create(['body' => 'Third']);
    registerPersistenceForm(persistenceForm(postMapping(), comments: postMapping(), subject: static fn (): PersistedPost => $post->fresh()));
    $form = loadPersistenceForm();
    $first->update(['body' => 'Published']);
    $third->update(['body' => 'Remote']);
    $post->update(['title' => 'Renamed']);
    $draft = [...$form['state'], 'comments' => ['2', '0'], 'comments.2.body' => 'Mine'];
    $read = $this->postJson('/admin/persistence', [...persistenceEdit($form), 'method' => 'filament:refreshForm', 'state' => $draft])
        ->assertOk()->assertJsonPath('state.headline', 'Renamed')->assertJsonPath('state.comments', ['2', '0'])->json();
    expect($read['state'])->toMatchArray(['comments.0.body' => 'Published', 'comments.2.body' => 'Mine'])->not->toHaveKey('comments.1.body');
    $this->postJson('/admin/persistence', [...persistenceEdit($read), 'state' => [...$read['state'], 'headline' => 'Edited']])
        ->assertOk()->assertJsonPath('conflict.fields.0.path', 'comments.2.body')->assertJsonCount(1, 'conflict.fields');
    expect($post->fresh()->title)->toBe('Renamed')->and($post->comments()->count())->toBe(3);
});

it('refreshes a persistent modal through its read boundary', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    registerPersistenceForm(Form::make('owner')->schema([
        Action::make('edit')->modal(Modal::make()->closeAfterSubmit(false)->schema([
            Form::make('editor')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->protectAgainstConflicts()->schema([TextInput::make('title')]),
        ])),
    ]));
    $form = preparePersistenceEditor();
    $post->update(['title' => 'Current']);
    $this->postJson('/admin/persistence', [
        'component' => 'owner.edit', 'method' => 'readSurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'editor', 'method' => 'filament:refreshForm', 'arguments' => (object) [], 'editBaseline' => $form['editBaseline'], 'state' => $form['state'],
        ]],
    ])->assertOk()->assertJsonPath('result.state.title', 'Current');
});

it('preserves a draft when a related record was deleted while editing it', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $comment = $post->comments()->create(['body' => 'First']);
    registerPersistenceForm(persistenceForm(postMapping(), comments: postMapping(), subject: $post));
    $form = loadPersistenceForm();
    $comment->delete();
    $request = [...persistenceEdit($form), 'state' => [...$form['state'], 'headline' => 'Mine', 'comments.0.body' => 'Edited']];
    $this->postJson('/admin/persistence', $request)->assertOk()->assertJsonPath('conflict.reason', 'structure');
    $this->actingAs(new GenericUser(['id' => 8]))->postJson('/admin/persistence', $request)->assertOk()->assertJsonPath('conflict.reason', 'unavailable');
    expect($post->fresh()->title)->toBe('Original')->and($post->comments()->count())->toBe(0);
});

it('only treats a missing reply as a conflict under the comment that loaded it', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $first = $post->comments()->create(['body' => 'First']);
    $second = $post->comments()->create(['body' => 'Second']);
    $reply = $first->replies()->create(['body' => 'Reply']);
    registerPersistenceForm(persistenceForm(postMapping(), comments: postMapping(), subject: $post));
    $form = loadPersistenceForm();
    $state = [
        'headline' => 'Mine', 'comments' => ['parent'], 'comments.parent._record' => $second->id,
        'comments.parent.replies' => ['child'], 'comments.parent.replies.child._record' => $reply->id,
        'comments.parent.replies.child.body' => 'Edited',
    ];
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => $state])->assertNotFound();

    $reply->delete();
    $state['comments.parent._record'] = $first->id;
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => $state])
        ->assertOk()->assertJsonPath('conflict.reason', 'structure');
    expect($post->fresh()->title)->toBe('Original');
});

it('does not delete a changed singular child or recreate a removed child from an old draft', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $metadata = $post->metadata()->create(['summary' => 'Original summary']);
    $mapping = postMapping()->saveUsing(static fn (): never => throw new LogicException('A conflicting edit ran the saver.'));
    registerPersistenceForm(Form::make('form')->subject($post)->persistence($mapping)->schema([
        TextInput::make('title'),
        TextInput::make('mode')->submitted(false),
        Section::make('Metadata')->relationship('metadata', condition: Expression::state('mode')->is('keep'))
            ->schema([TextInput::make('summary')]),
    ]));
    $form = loadPersistenceForm();
    $metadata->update(['summary' => 'Updated summary']);
    $submit = fn (string $mode) => $this->postJson('/admin/persistence', [
        ...persistenceEdit($form), 'state' => [...$form['state'], 'title' => 'Mine', 'mode' => $mode],
    ])->assertOk()->assertJsonPath('conflict.reason', 'structure');
    $submit('remove');
    expect($metadata->fresh()->summary)->toBe('Updated summary');
    $metadata->delete();
    $submit('keep');
    expect($post->metadata()->exists())->toBeFalse();
});

it('merges values before checking conditional submission, regardless of field order', function (bool $dynamic): void {
    $post = PersistedPost::create(['title' => 'Original', 'subtitle' => 'Old', 'owner' => 'draft']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        $dynamic ? Section::make('Details')->schema(static fn (Get $get): array => [
            TextInput::make('subtitle')->submitted($get('owner') === 'published'),
        ]) : TextInput::make('subtitle')->submitted(Expression::state('owner')->is('published')),
        TextInput::make('owner'), TextInput::make('title'),
    ]));
    $form = loadPersistenceForm();
    $post->newQuery()->update(['owner' => 'published', 'subtitle' => 'New']);
    $request = [...persistenceEdit($form), 'state' => [...$form['state'], 'subtitle' => 'Mine', 'owner' => 'pending']];
    $token = $this->postJson('/admin/persistence', $request)->assertOk()->assertJsonPath('conflict.fields.0.path', 'owner')->json('conflict.fields.0.token');
    $this->postJson('/admin/persistence', [...$request, 'resolutions' => ['owner' => ['token' => $token, 'choice' => 'saved']]])
        ->assertOk()->assertJsonPath('conflict.fields.0.path', 'subtitle')->assertJsonPath('conflict.fields.0.saved', 'New');
    expect($post->fresh()->subtitle)->toBe('New');
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [...$form['state'], 'title' => 'My edit']])
        ->assertOk()->assertJsonPath('submitted.state.title', 'My edit');
    expect($post->fresh()->subtitle)->toBe('New');
})->with([false, true]);

it('rejects a changed write target behind the same field name', function (): void {
    $post = PersistedPost::create(['title' => 'Original', 'subtitle' => 'Old']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('mode')->submitted(false),
        Section::make('Details')->schema(static fn (Get $get): array => [
            TextInput::make('headline')->attribute($get('mode') === 'summary' ? 'subtitle' : 'title'),
        ]),
    ]));
    $form = loadPersistenceForm();
    $post->newQuery()->update(['subtitle' => 'New']);
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => ['mode' => 'summary', 'headline' => 'Mine']])
        ->assertOk()->assertJsonPath('conflict.reason', 'structure');
    expect($post->fresh()->subtitle)->toBe('New');
});

it('rejects a different relationship behind the same field name', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $first = $post->comments()->create(['body' => 'First']);
    $last = $post->comments()->create(['body' => 'Last']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('mode')->submitted(false),
        Section::make('Details')->schema(static fn (Get $get): array => [
            Section::make('Comment')->statePath('details')->relationship($get('mode') === 'last' ? 'lastComment' : 'comment')->schema([TextInput::make('body')]),
        ]),
    ]));
    $form = loadPersistenceForm();
    $last->update(['body' => 'New']);
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => ['mode' => 'last', 'details.body' => 'Mine']])
        ->assertOk()->assertJsonPath('conflict.reason', 'structure');
    expect($first->fresh()->body)->toBe('First')->and($last->fresh()->body)->toBe('New');
});

it('compares numeric input after a browser round trip', function (): void {
    $post = PersistedPost::create(['title' => 'Original', 'subtitle' => '10.00']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('title'), TextInput::make('subtitle')->numeric(),
    ]));
    $form = loadPersistenceForm();
    expect($form['state']['subtitle'])->toBe(10);
    $post->newQuery()->update(['subtitle' => '12.00']);
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [...$form['state'], 'title' => 'Mine']])
        ->assertOk()->assertJsonStructure(['submitted']);
    expect($post->fresh()->subtitle)->toBe('12.00')->and($post->fresh()->title)->toBe('Mine');
});

it('saves a key-value field as a map in row order and keeps concurrent changes to untouched rows', function (): void {
    $post = PersistedPost::create(['title' => 'Original', 'notes' => ['size' => 'L', 'og.count' => 5]]);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title'), KeyValue::make('notes'),
    ]));
    $form = loadPersistenceForm();
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [...$form['state'], 'notes.0.value' => 'XL']])
        ->assertOk()->assertJsonStructure(['submitted']);
    expect($post->fresh()->notes)->toBe(['size' => 'XL', 'og.count' => 5]);

    $form = loadPersistenceForm();
    $saved = ['size' => 'S'];
    $post->fresh()->update(['notes' => $saved]);
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [...$form['state'], 'title' => 'Mine']])
        ->assertOk()->assertJsonStructure(['submitted']);
    expect($post->fresh()->notes)->toBe($saved)->and($post->fresh()->title)->toBe('Mine');

    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [...$form['state'], 'notes.0.value' => 'XXL']])
        ->assertOk()->assertJsonStructure(['conflict'])->assertJsonMissingPath('submitted');
    expect($post->fresh()->notes)->toBe($saved);
});

it('keeps a concurrently added item without round-tripping its filled value', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('title'),
        Repeater::make('comments')->relationship()->schema([TextInput::make('body')->fillUsing(static fn (string $state): string => strtoupper($state))]),
    ]));
    $form = loadPersistenceForm();
    $comment = $post->comments()->create(['body' => 'MiXeD']);
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [...$form['state'], 'title' => 'Edited']])
        ->assertOk()->assertJsonPath('submitted.state.title', 'Edited');
    expect($comment->fresh()->body)->toBe('MiXeD');
});

it('checks a transformed list before it can remove a concurrently changed child', function (bool $nested): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $comment = $post->comments()->create(['body' => 'Original comment']);
    $reply = $comment->replies()->create(['body' => 'Reply']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('title'),
        Repeater::make('comments')->relationship()->schema([
            TextInput::make('body'), Repeater::make('replies')->relationship()->schema([TextInput::make('body')]),
        ])->submitUsing(static fn (array $state): array => $nested ? [[...$state[0], 'replies' => []]] : []),
    ]));
    $form = loadPersistenceForm();
    $reply->update(['body' => 'Updated reply']);
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [...$form['state'], 'title' => 'My edit']])
        ->assertOk()->assertJsonPath('conflict.reason', 'structure');
    expect($reply->fresh()->body)->toBe('Updated reply')->and($post->fresh()->title)->toBe('Original');
})->with([false, true]);

it('rejects a save mutation that drops a changed descendant', function (bool $singular): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $comment = $post->comments()->create(['body' => 'Comment']);
    $reply = $comment->replies()->create(['body' => 'Reply']);
    $mapping = postMapping()->mutateDataBeforeSaveUsing(static function (array $data) use ($singular): array {
        $data['comments'][0][$singular ? 'reply' : 'replies'] = $singular ? null : [];

        return $data;
    })->saveUsing(static fn (): never => throw new LogicException('A conflicting edit ran the saver.'));
    registerPersistenceForm(Form::make('form')->subject($post)->persistence($mapping)->schema([
        TextInput::make('title'),
        Repeater::make('comments')->relationship()->schema([
            TextInput::make('body'),
            $singular ? Section::make('Reply')->relationship('reply')->schema([TextInput::make('response')->attribute('body')])
                : Repeater::make('replies')->relationship()->schema([TextInput::make('body')]),
        ]),
    ]));
    $form = loadPersistenceForm();
    $reply->update(['body' => 'Updated reply']);
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [...$form['state'], 'title' => 'My edit']])
        ->assertOk()->assertJsonPath('conflict.reason', 'structure');
    expect($reply->fresh()->body)->toBe('Updated reply');
})->with([false, true]);

it('preserves a changed storage value when the filled text is lossy', function (bool $custom, int $refreshes): void {
    $post = PersistedPost::create(['title' => 'Example', 'subtitle' => 'Original']);
    $mapping = postMapping()->mutateDataBeforeFillUsing(static fn (array $data): array => [...$data, 'title' => strtoupper($data['title'])]);

    if ($custom) {
        $mapping->saveUsing(static function (PersistedPost $subject, array $data): PersistedPost {
            expect($data['title'])->toBe('EXAMPLE');

            if ($data['title'] === strtoupper($subject->title)) {
                unset($data['title']);
            }
            $subject->update($data);

            return $subject;
        });
    }
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence($mapping)->schema([
        TextInput::make('title'), TextInput::make('subtitle'),
    ]));
    $form = loadPersistenceForm();
    $post->newQuery()->update(['title' => 'example']);

    for ($iteration = 0; $iteration < $refreshes; $iteration++) {
        $form = $this->postJson('/admin/persistence', [...persistenceEdit($form), 'method' => 'filament:refreshForm', 'state' => $form['state']])
            ->assertOk()->assertJsonPath('state.title', 'EXAMPLE')->json();
    }

    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [...$form['state'], 'subtitle' => 'My edit']])
        ->assertOk()->assertJsonPath('submitted.state.subtitle', 'My edit');
    expect($post->fresh()->title)->toBe('example');
})->with([false, true])->with([0, 1, 2]);

it('compares a field revealed by a refreshed driver against its first visible value', function (): void {
    $post = PersistedPost::create(['title' => 'Original', 'subtitle' => 'Overview']);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title'),
        Section::make('Details')->schema(static fn (Get $get): array => $get('title') === 'Published' ? [TextInput::make('subtitle')] : []),
    ]));
    $form = loadPersistenceForm();
    $post->update(['title' => 'Published', 'subtitle' => 'New details']);
    $read = $this->postJson('/admin/persistence', [...persistenceEdit($form), 'method' => 'filament:refreshForm', 'state' => $form['state']])
        ->assertOk()->assertJsonPath('state.subtitle', 'New details')->json();
    $this->postJson('/admin/persistence', [...persistenceEdit($read), 'state' => [...$read['state'], 'subtitle' => 'My edit']])
        ->assertOk()->assertJsonPath('submitted.state.subtitle', 'My edit');
});

it('restores disabled values from the server even when no editable paths are selected', function (): void {
    $post = PersistedPost::create(['title' => 'Original', 'subtitle' => 'Overview']);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title'), TextInput::make('subtitle')->disabled(),
    ]));
    $form = loadPersistenceForm();
    $post->update(['title' => 'Published', 'subtitle' => 'New details']);
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'method' => 'filament:refreshForm', 'arguments' => ['only' => []], 'state' => $form['state']])
        ->assertOk()->assertJsonPath('state.title', 'Original')->assertJsonPath('state.subtitle', 'New details');
});

it('saves a derived disabled attribute from the edited title with conflict protection', function (): void {
    $post = PersistedPost::create(['title' => 'Original', 'subtitle' => 'Legacy']);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title'),
        TextInput::make('subtitle')->disabled()->submittedWhenDisabled()
            ->deriveUsing(static fn (Get $get): string => Str::slug($get('title') ?? ''))->required(),
    ]));
    $form = loadPersistenceForm();
    expect($form['state']['subtitle'])->toBe('original');
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => ['title' => 'Edited title', 'subtitle' => 'forged']])
        ->assertOk()->assertJsonPath('submitted.state.subtitle', 'edited-title');
    expect($post->refresh()->subtitle)->toBe('edited-title');
});

it('extends the baseline on first reveal without accepting intervening edits to other fields', function (): void {
    $post = PersistedPost::create(['title' => 'Original', 'subtitle' => 'Overview']);
    $comment = $post->comments()->create(['body' => 'First']);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('subtitle'), TextInput::make('mode')->live()->submitted(false),
        Section::make('Details')->schema(static fn (Get $get): array => $get('mode') === 'edit' ? [
            TextInput::make('headline')->attribute('title'),
            Repeater::make('comments')->relationship()->schema([TextInput::make('body')]),
        ] : []),
    ]));
    $form = loadPersistenceForm();
    $post->update(['subtitle' => 'Published']);
    $state = [...$form['state'], 'mode' => 'edit'];
    $reveal = $this->postJson('/admin/persistence', [
        ...persistenceEdit($form), 'method' => 'afterStateUpdated', 'state' => $state, 'updated' => ['mode'],
    ])->assertOk()->assertJsonStructure(['editBaseline'])->json();
    $post->update(['title' => 'Changed']);
    $comment->update(['body' => 'Revised']);
    $state = [...$state, ...$reveal['state']];
    $this->postJson('/admin/persistence', [...persistenceEdit($reveal), 'state' => [...$state, 'headline' => 'Mine', 'subtitle' => 'My summary']])
        ->assertOk()->assertJsonPath('conflict.fields.0.saved', 'Published')->assertJsonPath('conflict.fields.1.saved', 'Changed');
    $this->postJson('/admin/persistence', [...persistenceEdit($reveal), 'state' => [...$state, 'comments' => []]])
        ->assertOk()->assertJsonPath('conflict.reason', 'structure');
    expect($post->fresh()->title)->toBe('Changed')->and($comment->fresh()->body)->toBe('Revised');
});

it('keeps the first subtitle shown with a title conflict without replacing the title comparison', function (): void {
    $post = PersistedPost::create(['title' => 'Original', 'subtitle' => 'First']);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title'), TextInput::make('mode')->submitted(false), TextInput::make('note')->live()->submitted(false),
        Section::make('Details')->schema(static fn (Get $get): array => $get('mode') === 'edit' ? [TextInput::make('subtitle')] : []),
    ]));
    $form = loadPersistenceForm();
    $post->update(['title' => 'Published']);
    $state = [...$form['state'], 'mode' => 'edit', 'title' => 'Mine'];
    $conflict = $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => $state])
        ->assertOk()->assertJsonPath('state.subtitle', 'First')->assertJsonPath('conflict.fields.0.saved', 'Published')->json();
    $post->update(['subtitle' => 'Remote']);
    $state = [...$state, ...$conflict['state'], 'note' => 'Updated'];
    $this->postJson('/admin/persistence', [...persistenceEdit($conflict), 'method' => 'afterStateUpdated', 'updated' => ['note'], 'state' => $state])
        ->assertOk()->assertJsonMissingPath('editBaseline');
    $request = [...persistenceEdit($conflict), 'state' => $state];
    $this->postJson('/admin/persistence', $request)->assertOk()->assertJsonPath('conflict.fields', $conflict['conflict']['fields']);
    $this->postJson('/admin/persistence', [
        ...$request, 'resolutions' => ['title' => ['token' => $conflict['conflict']['fields'][0]['token'], 'choice' => 'draft']],
    ])->assertOk()->assertJsonStructure(['submitted']);
    expect($post->fresh()->only(['title', 'subtitle']))->toBe(['title' => 'Mine', 'subtitle' => 'Remote']);
});

it('does not certify unseen rows when a draft already contains a list on first reveal', function (bool $partial): void {
    $post = PersistedPost::create(['title' => 'Original']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('mode')->live()->submitted(false),
        Section::make('Notes')->schema(static fn (Get $get): array => $get('mode') === 'edit' ? [
            Repeater::make('notes')->relationship('comments')->schema([TextInput::make('body')]),
        ] : []),
    ]));
    $state = ['mode' => 'edit', 'notes' => []];

    if ($partial) {
        $kept = $post->comments()->create(['body' => 'Kept']);
        $state = ['mode' => 'edit', 'notes' => ['mine'], 'notes.mine._record' => $kept->id, 'notes.mine.body' => 'Kept'];
    }

    $form = loadPersistenceForm();
    $added = $post->comments()->create(['body' => 'Remote']);
    $reveal = $this->postJson('/admin/persistence', [
        ...persistenceEdit($form), 'method' => 'afterStateUpdated', 'updated' => ['mode'], 'state' => $state,
    ])->assertOk()->json();
    $response = $this->postJson('/admin/persistence', [
        ...persistenceEdit($reveal + $form), 'state' => [...$state, ...($reveal['state'] ?? [])],
    ])->assertOk();

    expect($added->fresh()?->body)->toBe('Remote');
    $response->assertJsonPath('conflict.reason', 'structure');
    expect($reveal)->not->toHaveKey('editBaseline');
})->with(['empty list' => false, 'partial list' => true]);

it('only certifies a newly revealed child if its parent is still in the draft', function (string $relationship, bool $shown, string $insert = 'before'): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $kept = $post->comments()->create(['body' => 'A']);
    $removed = $post->comments()->create(['body' => 'B']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('mode')->live()->submitted(false),
        Repeater::make('comments')->relationship()->schema([
            TextInput::make('body'),
            Section::make('Details')->schema(static fn (Get $get): array => $get('/mode') === 'advanced' ? [
                match ($relationship) {
                    'singular' => Section::make('Reply')->relationship('reply')->schema([TextInput::make('response')->attribute('body')->default('New')]),
                    'filtered' => Repeater::make('replies')->relationship(persistence: postMapping()->modifyQueryUsing(static fn (HasMany $query) => $query->where('body', 'Shown')))->schema([TextInput::make('body')]),
                    default => Repeater::make('replies')->relationship()->schema([TextInput::make('body')]),
                },
            ] : []),
        ]),
    ]));
    $form = loadPersistenceForm();
    $state = ['mode' => 'advanced', 'comments' => ['a'], 'comments.a._record' => $kept->id, 'comments.a.body' => 'A'];
    $reply = $insert === 'before' ? $removed->replies()->create(['body' => 'Remote']) : null;
    $reveal = $this->postJson('/admin/persistence', [
        ...persistenceEdit($form), 'method' => 'afterStateUpdated', 'updated' => ['mode'],
        'state' => $shown ? [...$form['state'], 'mode' => 'advanced'] : $state,
    ])->assertOk()->json();

    if ($insert === 'after') {
        $reply = $removed->replies()->create(['body' => 'Remote']);
    }
    $response = $this->postJson('/admin/persistence', [...persistenceEdit($reveal + $form), 'state' => $state])->assertOk();

    if ($reply === null) {
        $response->assertJsonStructure(['submitted']);
        expect($removed->fresh())->toBeNull();

        return;
    }

    if ($shown) {
        expect($reveal['state'][$relationship === 'singular' ? 'comments.1.reply.response' : 'comments.1.replies.0.body'])->toBe('Remote');
        $response->assertJsonStructure(['submitted']);
        expect($removed->fresh())->toBeNull()->and($reply->fresh())->toBeNull();

        return;
    }

    expect($reply->fresh()?->body)->toBe('Remote')->and($removed->fresh())->not->toBeNull();
    $response->assertJsonPath('conflict.reason', 'structure');
    expect(isset($reveal['editBaseline']))->toBe($insert === 'after');
})->with([
    ['collection', false], ['singular', false], ['filtered', false],
    ['filtered', false, 'never'], ['filtered', false, 'after'],
    ['collection', true], ['singular', true],
]);

it('compares a newly revealed relationship against the rows actually filled', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $comment = $post->comments()->create(['body' => 'First']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('mode')->live()->submitted(false),
        Section::make('Details')->schema(static fn (Get $get): array => $get('mode') === 'edit' ? [
            Repeater::make('comments')->relationship()->schema([
                TextInput::make('body')->fillUsing(static function (string $state) use ($comment): string {
                    $comment->update(['body' => 'Revised']);

                    return $state;
                }),
            ]),
        ] : []),
    ]));
    $form = loadPersistenceForm();
    $reveal = $this->postJson('/admin/persistence', [
        ...persistenceEdit($form), 'method' => 'afterStateUpdated', 'state' => ['mode' => 'edit'], 'updated' => ['mode'],
    ])->assertOk()->assertJsonStructure(['editBaseline'])->json();
    expect($reveal['state']['comments.0.body'])->toBe('First');
    $this->postJson('/admin/persistence', [...persistenceEdit($reveal), 'state' => ['mode' => 'edit', 'comments' => []]])
        ->assertOk()->assertJsonPath('conflict.reason', 'structure');
    expect($comment->fresh()->body)->toBe('Revised');
});

it('does not accept a newer singular child than the one a live field displayed', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $metadata = $post->metadata()->create(['summary' => 'First']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('title'), TextInput::make('mode')->live()->submitted(false),
        Section::make('Details')->schema(static fn (Get $get): array => $get('mode') === 'edit' ? [
            Section::make('Metadata')->relationship('metadata')->schema([
                TextInput::make('summary')->fillUsing(static function (string $state) use ($metadata): string {
                    $metadata->update(['summary' => 'Revised']);

                    return $state;
                }),
            ]),
        ] : []),
    ]));
    $form = loadPersistenceForm();
    $state = [...$form['state'], 'mode' => 'edit'];
    $reveal = $this->postJson('/admin/persistence', [
        ...persistenceEdit($form), 'method' => 'afterStateUpdated', 'state' => $state, 'updated' => ['mode'],
    ])->assertOk()->assertJsonStructure(['editBaseline'])->json();
    expect($reveal['state']['metadata.summary'])->toBe('First');
    $this->postJson('/admin/persistence', [...persistenceEdit($reveal), 'state' => [...$state, ...$reveal['state'], 'title' => 'Mine']])
        ->assertOk()->assertJsonPath('submitted.state.title', 'Mine');
    expect($metadata->fresh()->summary)->toBe('Revised');
});

it('does not delete a singular record revealed only by a concurrent change', function (): void {
    $post = PersistedPost::create(['title' => 'Original', 'owner' => 'draft']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('title'), TextInput::make('owner'),
        Section::make('Details')->schema(static fn (Get $get): array => $get('owner') === 'published' ? [
            Section::make('Metadata')->relationship('metadata', condition: false)->schema([TextInput::make('summary')]),
        ] : []),
    ]));
    $form = loadPersistenceForm();
    $post->newQuery()->update(['owner' => 'published']);
    $metadata = $post->metadata()->create(['summary' => 'New']);
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [...$form['state'], 'title' => 'Mine']])
        ->assertOk()->assertJsonPath('conflict.reason', 'structure');
    expect($metadata->fresh()->summary)->toBe('New')->and($post->fresh()->title)->toBe('Original');
});

it('checks all fields sharing the path again when a comparison becomes private', function (string $choice): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $private = false;
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('title')->key('preview')->submitted(false)->password(static function () use (&$private): bool {
            return $private;
        }),
        TextInput::make('title'),
    ]));
    $request = [...persistenceEdit(loadPersistenceForm()), 'state' => ['title' => 'Mine']];
    $post->newQuery()->update(['title' => 'New']);
    $token = $this->postJson('/admin/persistence', $request)->assertOk()->assertJsonPath('conflict.fields.0.saved', 'New')->json('conflict.fields.0.token');
    $private = true;
    $this->postJson('/admin/persistence', [...$request, 'resolutions' => ['title' => ['choice' => $choice, 'token' => $token]]])
        ->assertOk()->assertJsonPath('conflict.fields.0.path', 'title')->assertJsonMissingPath('conflict.fields.0.saved')->assertJsonMissingPath('conflict.fields.0.draft');
    expect($post->fresh()->title)->toBe('New');
})->with(['draft', 'saved']);

it('checks all submission paths even when an excluded helper uses the same state', function (bool $reverse): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $fields = [TextInput::make('title'), TextInput::make('helper')->submitted(false)->belowContent(TextInput::make('title')->key('preview'))];
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema($reverse ? array_reverse($fields) : $fields));
    $form = loadPersistenceForm();
    $post->newQuery()->update(['title' => 'Theirs']);
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [...$form['state'], 'title' => 'Mine']])
        ->assertOk()->assertJsonPath('conflict.fields.0.path', 'title');
    expect($post->fresh()->title)->toBe('Theirs');
})->with([false, true]);

it('keeps raw attributes and singular bindings revealed by a default', function (): void {
    $post = PersistedPost::create(['title' => 'Example']);
    $metadata = $post->metadata()->create(['summary' => 'Original']);
    $comment = $post->comments()->create(['body' => 'Comment']);
    $reply = $comment->reply()->create(['body' => 'First']);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('mode')->default('edit')->submitted(false),
        Section::make('Details')->schema(static fn (Get $get): array => $get('mode') === 'edit' ? [
            TextInput::make('title')->fillUsing(static fn (string $state): string => strtoupper($state)),
            Section::make('Metadata')->relationship('metadata')->schema([TextInput::make('summary')]),
        ] : []),
        Repeater::make('comments')->relationship()->schema([
            TextInput::make('mode')->default('edit')->submitted(false),
            Section::make('Details')->schema(static fn (Get $get): array => $get('mode') === 'edit' ? [
                Section::make('Reply')->relationship('reply')->schema([TextInput::make('body')]),
            ] : []),
        ]),
    ]));
    $form = loadPersistenceForm();
    expect($form['state'])->toMatchArray(['title' => 'EXAMPLE', 'metadata.summary' => 'Original', 'comments.0.reply.body' => 'First']);
    $post->update(['title' => 'example']);
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [...$form['state'], 'metadata.summary' => 'Updated', 'comments.0.reply.body' => 'Edited']])
        ->assertOk()->assertJsonStructure(['submitted']);
    expect($post->fresh()->title)->toBe('example')->and($metadata->fresh()->summary)->toBe('Updated')
        ->and($reply->fresh()->body)->toBe('Edited')->and(PersistedReply::count())->toBe(1);
});

it('ignores divergent descendants of an excluded repeater', function (string $change): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $comment = $post->comments()->create(['body' => 'Old']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('title'),
        Repeater::make('comments')->relationship()->submitted(false)->schema([TextInput::make('body')]),
    ]));
    $form = loadPersistenceForm();
    $comment->update(['body' => 'Theirs']);

    if ($change === 'append') {
        $post->comments()->create(['body' => 'Added']);
    }

    $state = $change === 'edit' ? [...$form['state'], 'comments.0.body' => 'Mine'] : ['comments' => []];
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [...$state, 'title' => 'Edited']])
        ->assertOk()->assertJsonPath('submitted.state.title', 'Edited');
    expect($post->comments()->orderBy('id')->pluck('body')->all())->toBe($change === 'append' ? ['Theirs', 'Added'] : ['Theirs']);
})->with(['edit', 'remove', 'append']);

it('keeps the draft available without exposing a now disabled comparison', function (): void {
    $post = PersistedPost::create(['title' => 'Original', 'owner' => 'draft']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('title')->disabled(Expression::state('owner')->is('published')), TextInput::make('owner'),
    ]));
    $form = loadPersistenceForm();
    $post->newQuery()->update(['owner' => 'published', 'title' => 'New']);
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => ['title' => 'Mine', 'owner' => 'pending']])
        ->assertOk()->assertExactJson(['result' => null, 'conflict' => ['reason' => 'structure', 'fields' => []]]);
});

it('rejects a changed generation even if the record key and all submitted fields match', function (): void {
    $post = PersistedPost::create(['title' => 'Original', 'untouched' => 'g1']);
    registerPersistenceForm(persistenceForm(postMapping()->generationUsing(static fn (PersistedPost $subject): string => $subject->untouched), subject: $post));
    $edit = persistenceEdit(loadPersistenceForm());
    $post->newQuery()->update(['untouched' => 'g2']);
    $this->postJson('/admin/persistence', [...$edit, 'state' => ['headline' => 'Mine']])
        ->assertOk()->assertExactJson(['result' => null, 'conflict' => ['reason' => 'reload', 'fields' => []]]);
    expect($post->fresh()->title)->toBe('Original');
});

it('loads and saves separate attributes for fields with the same name in a form header and footer', function (): void {
    $post = PersistedPost::create(['title' => 'Original', 'subtitle' => 'Summary']);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())
        ->persistence(postMapping())
        ->header(TextInput::make('text')->attribute('title'))
        ->footer(TextInput::make('text')->attribute('subtitle')));

    $form = loadPersistenceForm();
    expect($form['state'])->toMatchArray(['header.text' => 'Original', 'footer.text' => 'Summary']);

    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [
        'header.text' => 'Changed', 'footer.text' => 'New summary',
    ]])->assertOk()->assertJsonStructure(['submitted']);
    expect($post->fresh()->title)->toBe('Changed')
        ->and($post->fresh()->subtitle)->toBe('New summary');
});

it('loads and persists fields in root and related section slots', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $metadata = $post->metadata()->create(['summary' => 'Original summary']);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())
        ->persistence(postMapping())->schema([
            Section::make('Billing')->key('billing')
                ->afterHeader([TextInput::make('headline')->attribute('title')->required()])
                ->footer([
                    Section::make('Metadata')->key('metadata')->statePath('metadata')
                        ->relationship('metadata', persistence: postMapping())
                        ->afterHeader([TextInput::make('summary')->required()]),
                ]),
        ]));
    $page = $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state', [
            'afterHeader.headline' => 'Original', 'footer.metadata.afterHeader.summary' => 'Original summary',
        ]);
    $this->postJson('/admin/persistence', [...persistenceEdit($page->json('props.page.schema.0.props')), 'state' => [
        'afterHeader.headline' => 'Changed', 'footer.metadata.afterHeader.summary' => 'Changed summary',
    ]])->assertOk()->assertJsonMissingPath('errors')->assertJsonStructure(['submitted']);
    expect($post->fresh()->title)->toBe('Changed');
    expect($metadata->fresh()->summary)->toBe('Changed summary');
});

it('resolves slot actions against the loaded record after mapping its fields', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('title')
            ->hintAction(Action::make('inspect')->hidden(static fn (?string $state): bool => $state === null))
            ->suffixAction(ActionGroup::make('tools')->actions(static fn (?string $state): array => [
                Action::make('edit')->label('Edit ' . $state),
            ])),
    ]));

    $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonFragment(['label' => 'Edit Original']);
});

it('loads and saves repeater wrapper fields on the owning record, not on its rows', function (): void {
    $post = PersistedPost::create(['title' => 'Original', 'subtitle' => 'Summary', 'notes' => [['body' => 'Note']]]);
    $comment = $post->comments()->create(['body' => 'Comment']);
    $mapping = postMapping()->mutateDataBeforeFillUsing(static fn (array $data): array => [
        ...$data, 'title' => strtoupper($data['title']), 'subtitle' => strtoupper($data['subtitle']),
    ]);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence($mapping)->schema([
        Repeater::make('notes')->schema([TextInput::make('body')])->aboveContent(TextInput::make('title')),
        Section::make('Details')->subject(['showSummary' => true])->schema([
            Repeater::make('comments')->relationship()->schema([TextInput::make('body')])
                ->belowContent(static fn (array $subject): ?TextInput => $subject['showSummary'] ? TextInput::make('subtitle') : null),
        ]),
    ]));

    $form = loadPersistenceForm();
    expect($form['state'])->toMatchArray(['title' => 'ORIGINAL', 'subtitle' => 'SUMMARY']);
    $this->postJson('/admin/persistence', [
        ...persistenceEdit($form), 'state' => [...$form['state'], 'title' => 'Changed', 'subtitle' => 'New summary'],
    ])->assertOk()->assertJsonStructure(['submitted']);
    expect($post->fresh()->title)->toBe('Changed')
        ->and($post->fresh()->subtitle)->toBe('New summary')
        ->and($post->fresh()->notes)->toBe([['body' => 'Note']])
        ->and($comment->fresh()->body)->toBe('Comment');
});

it('loads fixed hidden slot fields without resolving hidden dynamic slots across relationships', function (): void {
    $post = PersistedPost::create(['title' => 'Trusted title']);
    $metadata = $post->metadata()->create(['summary' => 'Trusted summary']);
    $dynamic = static fn (): never => throw new LogicException('A hidden dynamic slot ran.');
    $witnesses = 0;
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())
        ->persistence(postMapping())->schema([
            TextInput::make('owner')->hidden()->belowContent($dynamic),
            Section::make('Billing')->key('billing')->hidden()
                ->afterHeader([TextInput::make('headline')->attribute('title')->submittedWhenHidden()])
                ->footer($dynamic)
                ->schema([
                    Section::make('Metadata')->key('metadata')->statePath('metadata')->relationship('metadata', persistence: postMapping())
                        ->afterHeader([TextInput::make('summary')->submittedWhenHidden()])
                        ->footer($dynamic),
                ]),
            Text::make('Witness')->content(static function (Context $context) use (&$witnesses): string {
                expect($context->get('afterHeader.headline'))->toBe('Trusted title')
                    ->and($context->get('metadata.afterHeader.summary'))->toBe('Trusted summary');
                $witnesses++;

                return 'Loaded';
            }),
        ]));
    $response = $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk();
    expect($response->json('props.page.schema.0.props.state'))->not->toHaveKey('afterHeader.headline')
        ->not->toHaveKey('metadata.afterHeader.summary');
    $this->postJson('/admin/persistence', [...persistenceEdit($response->json('props.page.schema.0.props')), 'state' => [
        'afterHeader.headline' => 'Forged title', 'metadata.afterHeader.summary' => 'Forged summary',
    ]])->assertOk()->assertJsonMissingPath('errors')->assertJsonStructure(['submitted']);
    expect($witnesses)->toBeGreaterThan(0)
        ->and($post->fresh()->title)->toBe('Trusted title')
        ->and($metadata->fresh()->summary)->toBe('Trusted summary');
});

it('isolates mutable casts on a repeater field subject from the record being saved', function (): void {
    Schema::table('comments', static fn (Blueprint $table) => $table->json('options')->nullable());
    $post = PersistedPost::create(['title' => 'Original']);
    $comment = $post->comments()->create(['body' => 'First', 'options' => ['color' => 'blue']]);
    $mapping = postMapping()->mutateDataBeforeFillUsing(static function (PersistedComment $subject, array $data): array {
        expect($subject->options['color'])->toBeString();

        return $data;
    });
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        Repeater::make('comments')->relationship('comments', persistence: $mapping)->schema([
            TextInput::make('body')->submitUsing(static function (PersistedComment $subject, string $state): string {
                $subject->options['color'] = 'red';

                return $state;
            }),
        ]),
    ]));
    $form = loadPersistenceForm();
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [...$form['state'], 'comments.0.body' => 'Edited']])
        ->assertOk()->assertJsonStructure(['submitted']);
    expect($comment->fresh()->body)->toBe('Edited')->and($comment->fresh()->options['color'])->toBe('blue');
});

it('infers attributes and fills `submitted(false)` fields without writing their input', function (bool $direct): void {
    $post = PersistedPost::create(['title' => 'Original', 'owner' => 'Trusted']);
    registerPersistenceForm(Form::make('form')->submitDirectly($direct)->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title')->required(),
        TextInput::make('owner')->submitted(false),
        TextInput::make('id')->submitted(false),
    ]));
    $page = $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state.owner', 'Trusted')
        ->assertJsonPath('props.page.schema.0.props.state.id', (string) $post->id);
    $state = ['title' => 'Changed', 'owner' => 'Forged', 'id' => '999', 'untouched' => 'Forged'];

    if ($direct) {
        $this->postJson('/admin/persistence', $state, ['X-Filament-Form' => 'form'])->assertRedirect('/admin/persistence');
    } else {
        $this->postJson('/admin/persistence', [...persistenceEdit($page->json('props.page.schema.0.props')), 'state' => $state])->assertOk()->assertJsonMissingPath('errors');
    }

    expect($post->fresh()->only(['title', 'owner', 'untouched']))->toBe(['title' => 'Changed', 'owner' => 'Trusted', 'untouched' => 'kept']);
})->with([false, true]);

it('writes only the participating attribute when fields share a path', function (bool $excludedFirst): void {
    $post = PersistedPost::create(['title' => 'Original', 'owner' => 'Unchanged']);
    $title = TextInput::make('name')->attribute('title');
    $owner = TextInput::make('name')->key('owner')->attribute('owner')->submitted(false);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())
        ->schema($excludedFirst ? [$owner, $title] : [$title, $owner]));

    $request = [...persistenceEdit(loadPersistenceForm()), 'state' => ['name' => 'Edited']];
    $this->postJson('/admin/persistence', $request)
        ->assertOk()->assertJsonStructure(['submitted']);

    expect($post->fresh()->only(['title', 'owner']))->toBe(['title' => 'Edited', 'owner' => 'Unchanged']);
    $this->postJson('/admin/persistence', [...$request, 'state' => ['name' => 'Stale']])
        ->assertOk()->assertJsonStructure(['conflict']);
    expect($post->fresh()->title)->toBe('Edited');
})->with([false, true]);

it('checks both owners when a related field shares the same path and column', function (): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $comment = $post->comments()->create(['body' => 'Original']);
    $reply = $comment->replies()->create(['body' => 'Original']);
    registerPersistenceForm(Form::make('form')->subject($comment)->persistence(postMapping())->schema([
        Section::make('Comment')->statePath('details')->schema([TextInput::make('body')]),
        Section::make('Reply')->statePath('details')->relationship('reply')
            ->schema([TextInput::make('body')->key('copy')->submitted(false)]),
    ]));
    $form = loadPersistenceForm();
    $comment->newQuery()->update(['body' => 'Theirs']);
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => ['details.body' => 'Mine']])
        ->assertOk()->assertJsonPath('conflict.reason', 'structure');
    expect($comment->fresh()->body)->toBe('Theirs')->and($reply->fresh()->body)->toBe('Original');
});

it('does not accept a skipped field when a refreshed relationship shares its layout path', function (): void {
    $post = PersistedPost::create(['title' => 'Original', 'owner' => 'Original']);
    $metadata = $post->metadata()->create(['summary' => 'First']);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        Section::make('Post')->key('post')->statePath('details')->schema([
            TextInput::make('name')->attribute('title'),
            TextInput::make('name')->attribute('owner')->key('owner')->submitted(false),
        ]),
        Section::make('Metadata')->key('metadata')->statePath('details')->relationship('metadata')->schema([TextInput::make('summary')]),
    ]));
    $form = loadPersistenceForm();
    $post->update(['title' => 'Published', 'owner' => 'Published']);
    $metadata->update(['summary' => 'Second']);
    $read = $this->postJson('/admin/persistence', [...persistenceEdit($form), 'method' => 'filament:refreshForm', 'state' => $form['state']])->assertOk()->json();
    expect($read['state'])->toMatchArray(['details.name' => 'Original', 'details.summary' => 'Second']);
    $this->postJson('/admin/persistence', [...persistenceEdit($read), 'state' => [...$read['state'], 'details.summary' => 'Mine']])
        ->assertOk()->assertJsonPath('conflict.reason', 'structure');
    expect($post->fresh()->title)->toBe('Published');
});

it('keeps fields in their owning model when a layout shares a relationship state path', function (bool $submitSummary): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $metadata = $post->metadata()->create(['summary' => 'Original summary']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        Section::make('Post')->key('post')->statePath('details')->schema([TextInput::make('title')]),
        Section::make('Metadata')->key('metadata')->statePath('details')->relationship('metadata', condition: $submitSummary)
            ->schema([TextInput::make('summary')->submitted($submitSummary)]),
    ]));

    $this->postJson('/admin/persistence', [...persistenceEdit(loadPersistenceForm()), 'state' => [
        'details.title' => 'Edited', 'details.summary' => 'Edited summary',
    ]])->assertOk()->assertJsonStructure(['submitted']);

    expect($post->fresh()->title)->toBe('Edited')
        ->and($metadata->fresh()?->summary)->toBe($submitSummary ? 'Edited summary' : 'Original summary');
})->with([false, true]);

it('keeps nested relationships with the same absolute state path in their own model scopes', function (bool $remove, bool $dynamic, ?string $delete = null): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $metadata = $post->metadata()->create(['summary' => 'Original summary']);
    $comment = $post->comment()->create(['body' => 'Comment']);
    $reply = $comment->reply()->create(['body' => 'Original reply']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('mode')->live()->submitted(false),
        Section::make('Post')->key('post')->statePath('details')->schema(static fn (Get $get): array => $dynamic && $get('../mode') !== 'edit' ? [] : [
            Section::make('Metadata')->statePath('content')->relationship('metadata', condition: ! $remove)->schema([TextInput::make('summary')]),
        ]),
        Section::make('Comment')->key('comment')->statePath('details')->relationship('comment', condition: $delete !== 'comment')->schema([
            Section::make('Reply')->statePath('content')->relationship('reply', condition: $delete !== 'reply')->schema([TextInput::make('body')]),
        ]),
    ]));

    $form = loadPersistenceForm();

    if ($dynamic) {
        $state = [...$form['state'], 'mode' => 'edit'];
        $form = $this->postJson('/admin/persistence', [
            ...persistenceEdit($form), 'method' => 'afterStateUpdated', 'state' => $state, 'updated' => ['mode'],
        ])->assertOk()->assertJsonStructure(['editBaseline'])->json();
        $form['state'] = [...$state, ...$form['state']];
        expect($form['state']['details.content.summary'])->toBe('Original summary');
    }

    if ($delete !== null) {
        $metadata->update(['summary' => 'Revised']);
        $request = [...persistenceEdit($form), 'state' => $dynamic ? ['mode' => 'hide', 'details.content.body' => 'Original reply'] : $form['state']];
        $this->postJson('/admin/persistence', $request)->assertOk()->assertJsonStructure(['submitted']);
        expect($metadata->fresh()->summary)->toBe('Revised')
            ->and($comment->fresh() === null)->toBe($delete === 'comment')
            ->and($reply->fresh())->toBeNull();

        return;
    }

    if ($remove) {
        $metadata->update(['summary' => 'Revised']);
        $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [...$form['state'], 'details.content.body' => 'Edited reply']])
            ->assertOk()->assertJsonPath('conflict.reason', 'structure');
        expect($metadata->fresh()->summary)->toBe('Revised')->and($reply->fresh()->body)->toBe('Original reply');

        return;
    }

    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [
        ...$form['state'],
        'details.content.summary' => 'Edited summary', 'details.content.body' => 'Edited reply',
    ]])->assertOk()->assertJsonStructure(['submitted']);

    expect($metadata->fresh()->summary)->toBe('Edited summary')
        ->and($reply->fresh()->body)->toBe('Edited reply');
})->with([
    'edit both' => [false, false],
    'delete changed metadata' => [true, false],
    'reveal and edit both' => [false, true],
    'reveal and delete changed metadata' => [true, true],
    'reveal then hide metadata and delete the reply' => [false, true, 'reply'],
    'reveal then hide metadata and delete the comment' => [false, true, 'comment'],
    'keep updated metadata and delete the unchanged reply' => [false, false, 'reply'],
]);

it('uses a dynamic `subject()` as the only model source across creation and editing', function (): void {
    $selected = null;
    $resolutions = 0;
    $mapping = postMapping()->afterSave(static function (PersistedPost $subject) use (&$selected): void {
        $selected = $subject->getKey();
    });
    registerPersistenceForm(Form::make('form')
        ->persistence($mapping)
        ->subject(static function () use (&$selected, &$resolutions): string | PersistedPost {
            $resolutions++;

            return $selected === null ? PersistedPost::class : PersistedPost::findOrFail($selected);
        })
        ->schema([TextInput::make('title')->required()]));

    expect($resolutions)->toBe(0);
    $created = $this->postJson('/admin/persistence', ['component' => 'form', 'method' => 'submit', 'state' => ['title' => 'Created']])
        ->assertOk()->assertJsonPath('submitted.state.title', 'Created');
    expect(PersistedPost::count())->toBe(1)->and($selected)->toBe(PersistedPost::sole()->id);
    $this->postJson('/admin/persistence', [...persistenceEdit($created->json('submitted')), 'state' => ['title' => 'Edited']])
        ->assertOk()->assertJsonPath('submitted.state.title', 'Edited');
    expect(PersistedPost::count())->toBe(1)->and(PersistedPost::sole()->title)->toBe('Edited');
});

it('isolates models and schemas when forms share a `ModelPersistence` configuration', function (): void {
    $post = PersistedPost::create(['title' => 'Post title']);
    $comment = $post->comments()->create(['body' => 'Comment body']);
    $mapping = postMapping();
    Panel::make('admin')->pages([Page::make('persistence')->content([
        Form::make('post')->subject($post)->persistence($mapping)->schema([TextInput::make('value')->attribute('title')]),
        Form::make('comment')->subject($comment)->persistence($mapping)->schema([TextInput::make('value')->attribute('body')]),
    ])])->register();

    $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state.value', 'Post title')
        ->assertJsonPath('props.page.schema.1.props.state.value', 'Comment body');
    $this->postJson('/admin/persistence', [
        'component' => 'comment', 'method' => 'submit',
        'state' => ['value' => 'Edited comment'],
    ])->assertOk()->assertJsonPath('submitted.state.value', 'Edited comment');
    expect($post->fresh()->title)->toBe('Post title')->and($comment->fresh()->body)->toBe('Edited comment');
});

it('rejects non-Eloquent subjects with `ModelPersistence`', function (string $source): void {
    $this->withoutExceptionHandling();
    $subject = match ($source) {
        'class' => stdClass::class,
        'dynamic object' => static fn (): stdClass => new stdClass,
        'array' => ['title' => 'Example'],
        'dynamic array' => static fn (): array => ['title' => 'Example'],
    };
    registerPersistenceForm(Form::make('form')->subject($subject)
        ->persistence(postMapping())->schema([TextInput::make('title')]));
    $this->get('/admin/persistence', ['X-Inertia' => 'true']);
})->with(['class', 'dynamic object', 'array', 'dynamic array'])->throws(LogicException::class, 'ModelPersistence requires an Eloquent model.');

it('rejects unsaved Eloquent objects instead of treating them as creation', function (): void {
    registerPersistenceForm(Form::make('form')->subject(new PersistedPost(['title' => 'Unsaved']))
        ->persistence(postMapping())->schema([TextInput::make('title')]));
    $this->withoutExceptionHandling()->get('/admin/persistence', ['X-Inertia' => 'true']);
})->throws(LogicException::class, 'ModelPersistence requires a saved native record');

it('fills native attributes and helper defaults once when loading a persistent form', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $post->comments()->create(['body' => 'Comment']);
    $fills = [];
    $fill = static function (TextInput $component, mixed $state) use (&$fills): string {
        $name = $component->getName();
        $fills[$name] = ($fills[$name] ?? 0) + 1;

        return $state . ' filled';
    };
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title')->fillUsing($fill),
        TextInput::make('mode')->default('edit')->fillUsing($fill)->submitted(false),
        Repeater::make('comments')->relationship('comments', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true))->schema([
            TextInput::make('body')->fillUsing($fill),
            TextInput::make('kind')->default('threaded')->fillUsing($fill)->submitted(false),
        ]),
    ]));
    $props = $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props');
    expect($props['localItems'])->toBe([
        'limit' => 500, 'fields' => ['comments' => ['limit' => 100, 'mode' => 'existing']],
    ])->and($props['state'])->toMatchArray([
        'title' => 'Original filled', 'mode' => 'edit filled', 'comments.0.body' => 'Comment filled', 'comments.0.kind' => 'threaded filled',
    ])->and($fills)->toEqual(['title' => 1, 'mode' => 1, 'body' => 1, 'kind' => 1]);
});

it('skips omitted relationship lists on create but transforms explicit lists', function (): void {
    registerPersistenceForm(Form::make('form')->subject(PersistedPost::class)->persistence(postMapping())->schema([
        TextInput::make('title'),
        Repeater::make('comments')->relationship()->schema([TextInput::make('body')])
            ->submitUsing(static fn (array $state): array => [...$state, ['body' => 'Added']]),
    ]));
    $submit = ['component' => 'form', 'method' => 'submit'];
    $this->postJson('/admin/persistence', [...$submit, 'state' => ['title' => 'Omitted']])->assertOk()->assertJsonStructure(['submitted']);
    expect(PersistedPost::sole()->comments()->count())->toBe(0);
    $this->postJson('/admin/persistence', [...$submit, 'state' => ['title' => 'Explicit', 'comments' => []]])->assertOk()->assertJsonStructure(['submitted']);
    expect(PersistedPost::where('title', 'Explicit')->sole()->comments()->sole()->body)->toBe('Added');
});

it('rejects malformed relationship lists without clearing existing rows', function (mixed $input): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $comment = $post->comments()->create(['body' => 'Keep']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('title'),
        Repeater::make('comments')->relationship()->schema([TextInput::make('body')]),
    ]));
    $response = $this->postJson('/admin/persistence', [...persistenceEdit(loadPersistenceForm()), 'state' => [
        'title' => 'Changed', 'comments' => $input,
    ]]);
    expect($comment->fresh())->not->toBeNull()->and($post->fresh()->title)->toBe('Original');
    $response->assertUnprocessable()->assertJsonValidationErrors('comments');
})->with(['null' => [null], 'empty string' => [''], 'object' => [new stdClass], 'numeric keys' => [(object) ['0' => 'row']], 'invalid key' => [['bad.key']], 'duplicate keys' => [['row', 'row']]]);

it('keeps a newly saved related record on the next submission of a persistent modal', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    registerPersistenceForm(Form::make('owner')->schema([
        Action::make('edit')->modal(Modal::make()->closeAfterSubmit(false)->schema([
            Form::make('editor')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->protectAgainstConflicts()->schema([
                Repeater::make('comments')->relationship()->schema([TextInput::make('body')]),
            ]),
        ])->applyUsing('editor', static fn (): string => 'Updated')),
    ]));

    $save = fn (array $form, array $state): array => $this->postJson('/admin/persistence', [
        'component' => 'owner.edit', 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'editor', 'method' => 'submit', 'arguments' => (object) [], 'editBaseline' => $form['editBaseline'], 'state' => $state,
        ]],
    ])->assertOk()->assertJsonPath('result.completion.close', false)->assertJsonPath('result.result', 'Updated')->json('result.submitted');

    $submitted = $save(preparePersistenceEditor(), ['comments' => ['draft'], 'comments.draft.body' => 'First']);
    $state = $submitted['state'];
    $comment = $post->comments()->sole();
    $key = $state['comments'][0];
    $save($submitted, [...$state, "comments.{$key}.body" => 'Second']);
    expect($post->comments()->sole()->id)->toBe($comment->id)
        ->and($comment->fresh()->body)->toBe('Second')
        ->and($state["comments.{$key}._record"])->toBe($comment->id);
});

it('reports the saved modal record when `applyUsing()` rejects the handoff', function (): void {
    Exceptions::fake();
    registerPersistenceForm(Form::make('owner')->schema([
        Action::make('create')->modal(Modal::make()->schema([
            Form::make('editor')->subject(PersistedPost::class)->persistence(postMapping())->schema([TextInput::make('title')]),
        ])->applyUsing('editor', static fn (): never => throw ValidationException::withMessages(['title' => 'Rejected']))),
    ]));

    $this->postJson('/admin/persistence', [
        'component' => 'owner.create', 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'editor', 'method' => 'submit', 'arguments' => (object) [], 'state' => ['title' => 'Saved'],
        ]],
    ])->assertOk()->assertExactJson(['result' => ['result' => null, 'savedWithoutReload' => true]]);
    expect(PersistedPost::sole()->title)->toBe('Saved');
    Exceptions::assertReported(static fn (AfterSaveException $exception): bool => $exception->getPrevious() instanceof ValidationException);
});

it('distinguishes an empty object from an empty relationship list inside a surface', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $comment = $post->comments()->create(['body' => 'Keep']);
    registerPersistenceForm(Form::make('owner')->schema([
        Action::make('edit')->modal(Modal::make()->schema([
            Form::make('editor')->subject($post)->persistence(postMapping())->protectAgainstConflicts()->schema([
                Repeater::make('comments')->relationship()->schema([TextInput::make('body')]),
            ]),
        ])),
    ]));

    $this->postJson('/admin/persistence', [
        'component' => 'owner.edit', 'method' => 'surface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'editor', 'method' => 'submit', 'arguments' => (object) [],
            'editBaseline' => preparePersistenceEditor()['editBaseline'], 'state' => ['comments' => new stdClass],
        ]],
    ])->assertUnprocessable()->assertJsonValidationErrors('comments');
    expect($comment->fresh())->not->toBeNull();
});

it('leaves absent relationships untouched and fills authorized rows when the schema reveals them', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $comment = $post->comments()->create(['body' => 'First', 'position' => 7]);
    $reply = $comment->replies()->create(['body' => 'Nested']);
    $writable = false;
    $readable = true;
    $policy = ModelPersistence::make()->authorizeUsing(static function (Operation $operation) use (&$writable, &$readable): bool {
        return $operation === Operation::Read ? $readable : $writable;
    });
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title'),
        TextInput::make('show')->live()->submitted(false),
        Section::make('Thread')->schema(static fn (Get $get): array => $get('show') === 'yes' ? [
            Repeater::make('comments')->relationship(persistence: $policy)->schema(static fn (array $state): array => [
                TextInput::make('body')->fillUsing(static fn (string $state): string => strtoupper($state)),
                TextInput::make('position')->disabled(),
                Repeater::make('replies')->relationship()->schema([TextInput::make('body')]),
            ]),
        ] : []),
    ]));
    $initial = loadPersistenceForm();
    expect($initial['state'])->not->toHaveKey('comments');
    $state = ['title' => 'Edited', 'show' => 'yes'];
    $saved = $this->postJson('/admin/persistence', [...persistenceEdit($initial), 'state' => $state])->assertOk()->assertJsonStructure(['submitted']);
    expect($post->fresh()->title)->toBe('Edited')->and($comment->fresh()->body)->toBe('First')->and($reply->fresh()->body)->toBe('Nested');

    $live = [...persistenceEdit($saved->json('submitted')), 'method' => 'afterStateUpdated', 'updated' => ['show'], 'state' => $state];
    $readable = false;
    $this->postJson('/admin/persistence', $live)->assertForbidden();
    $readable = true;
    $reveal = $this->postJson('/admin/persistence', $live)->assertOk()->json();
    $changes = $reveal['state'];
    expect($changes)->toMatchArray([
        'comments' => ['0'], 'comments.0._record' => $comment->id, 'comments.0.body' => 'FIRST', 'comments.0.position' => '7',
        'comments.0.replies' => ['0'], 'comments.0.replies.0._record' => $reply->id, 'comments.0.replies.0.body' => 'Nested',
    ]);

    $writable = true;
    $saved = $this->postJson('/admin/persistence', [...persistenceEdit($reveal), 'state' => [
        ...$state, ...$changes, 'comments.0.body' => 'My edit', 'comments.0.position' => '999', 'comments.0.replies.0.body' => 'Edited reply',
    ]])->assertOk()->assertJsonStructure(['submitted']);
    expect($comment->fresh()->body)->toBe('My edit')->and($comment->fresh()->position)->toBe(7)->and($reply->fresh()->body)->toBe('Edited reply');

    $reveal = $this->postJson('/admin/persistence', [...$live, 'editBaseline' => $saved->json('submitted.editBaseline')])->assertOk()->json();
    $this->postJson('/admin/persistence', [...persistenceEdit($reveal), 'state' => [...$state, 'comments' => []]])->assertOk()->assertJsonStructure(['submitted']);
    expect($comment->fresh())->toBeNull()->and($reply->fresh())->toBeNull();
});

it('loads and submits relationships through the persistence owner when a layout replaces its callback subject', function (bool $reset): void {
    $post = PersistedPost::create(['title' => 'Parent']);
    $comment = $post->comments()->create(['body' => 'Owned']);
    $other = PersistedPost::create(['title' => 'Other']);
    $other->comments()->create(['body' => 'Unrelated']);
    $layoutSubject = $reset ? null : $other;
    $transforms = 0;
    $rows = Repeater::make('comments')->relationship()->schema([
        TextInput::make('body')->label(static fn (PersistedComment $subject): string => $subject->body),
    ])->submitUsing(static function (array $state) use (&$transforms): array {
        $transforms++;

        return $state;
    });
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('show')->live()->submitted(false),
        Section::make('Details')->subject($layoutSubject ?? PersistedPost::class)
            ->schema(static fn (Get $get, ?PersistedPost $subject): array => $subject === $layoutSubject && $get('show') === 'yes' ? [$rows] : []),
    ]));
    $request = ['component' => 'form', 'state' => ['show' => 'yes']];
    $saved = $this->postJson('/admin/persistence', [...$request, ...persistenceEdit(loadPersistenceForm())])->assertOk()->assertJsonStructure(['submitted']);
    expect($transforms)->toBe(0)->and($comment->fresh())->not->toBeNull();

    $reveal = $this->postJson('/admin/persistence', [...$request, ...persistenceEdit($saved->json('submitted')), 'method' => 'afterStateUpdated', 'updated' => ['show']])->assertOk()->json();
    $changes = $reveal['state'];
    expect($changes)->toBe(['comments' => ['0'], 'comments.0._record' => $comment->id, 'comments.0.body' => 'Owned']);
    $this->postJson('/admin/persistence', [...persistenceEdit($reveal), 'state' => [
        ...$request['state'], ...$changes, 'comments.0.body' => 'Edited',
    ]])->assertOk()->assertJsonStructure(['submitted']);
    expect($comment->fresh()->body)->toBe('Edited')->and($other->comments()->sole()->body)->toBe('Unrelated');
})->with(['class only' => true, 'different record' => false]);

it('drops the mapped selector when cloning through a helper sharing the relationship path', function (): void {
    $post = PersistedPost::create(['title' => 'Parent']);
    $comment = $post->comments()->create(['body' => 'Stored']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        Repeater::make('notes')->key('helper')->cloneable()->submitted(false)->schema([TextInput::make('body')]),
        Repeater::make('notes')->key('mapped')->relationship('comments')->schema([TextInput::make('body')]),
    ]));

    $form = loadPersistenceForm();
    $state = ['notes' => ['original'], 'notes.original._record' => $comment->id, 'notes.original.body' => 'Stored'];
    $changes = $this->postJson('/admin/persistence', [
        'component' => 'form.helper', 'method' => 'clone', 'arguments' => ['item' => 'original'], 'state' => $state,
    ])->assertOk()->json('state');
    $copy = $changes['notes'][1];
    expect($changes["notes.{$copy}._record"])->toBeNull();
    $this->postJson('/admin/persistence', [
        ...persistenceEdit($form), 'state' => [...$state, ...$changes, "notes.{$copy}.body" => 'Copied'],
    ])->assertOk()->assertJsonStructure(['submitted']);
    expect($post->comments()->orderBy('id')->pluck('body')->all())->toBe(['Stored', 'Copied']);
});

it('retains the mapped rows when a helper repeater shares a revealed relationship path', function (bool $helperFirst, bool $submitHelper): void {
    $post = PersistedPost::create(['title' => 'Parent', 'notes' => []]);
    $comment = $post->comments()->create(['body' => 'Stored']);
    $helper = Repeater::make('notes')->key('helper')->submitted($submitHelper)->schema([TextInput::make('body'), TextInput::make('caption')]);
    $mapped = Repeater::make('notes')->key('mapped')->relationship('comments')->schema([
        TextInput::make('body')->fillUsing(static fn (string $state): string => strtoupper($state)),
    ]);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('show')->live()->submitted(false),
        Section::make('Notes')->schema(static fn (Get $get): array => $get('show') === 'yes'
            ? ($helperFirst ? [$helper, $mapped] : [$mapped, $helper])
            : []),
    ]));

    $form = loadPersistenceForm();
    $state = ['show' => 'yes'];
    $reveal = $this->postJson('/admin/persistence', [
        ...persistenceEdit($form), 'method' => 'afterStateUpdated', 'updated' => ['show'], 'state' => $state,
    ])->assertOk()->json();
    $changes = $reveal['state'];
    expect($changes['notes'])->toBe(['0'])
        ->and($changes['notes.0._record'])->toBe($comment->id)
        ->and($changes['notes.0.body'])->toBe('STORED');

    $request = [...persistenceEdit($reveal), 'state' => [...$state, ...$changes, 'notes.0.body' => 'Edited', 'notes.0.caption' => 'Caption']];
    $post->update(['notes' => [['body' => 'Remote']]]);

    if ($submitHelper) {
        $this->postJson('/admin/persistence', $request)->assertOk()->assertJsonPath('conflict.reason', 'structure');
        expect($post->fresh()->notes)->toBe([['body' => 'Remote']])->and($comment->fresh()->body)->toBe('Stored');
        $post->update(['notes' => []]);
    }

    $this->postJson('/admin/persistence', $request)->assertOk()->assertJsonStructure(['submitted']);

    expect($post->comments()->count())->toBe(1)
        ->and($comment->fresh()?->body)->toBe('Edited')
        ->and($post->fresh()->notes)->toBe($submitHelper ? [['_record' => $comment->id, 'body' => 'Edited', 'caption' => 'Caption']] : [['body' => 'Remote']]);
})->with(['helper first' => true, 'relationship first' => false])->with(['both submitted' => true, 'relationship only' => false]);

it('keeps relationship edits across reveals with or without a hidden helper', function (?bool $helperFirst, bool $viaHook, bool $viaDefault): void {
    $post = PersistedPost::create(['title' => 'Parent', 'notes' => []]);
    $comment = $post->comments()->create(['body' => 'Stored', 'position' => 7]);
    $helper = Repeater::make('notes')->key('helper')->hidden()->submitted(false)->schema([TextInput::make('body')]);
    $section = Section::make('Notes')->schema(static fn (Get $get): array => $get($viaDefault ? 'ready' : 'show') === 'yes' ? [
        Repeater::make('notes')->key('mapped')->relationship('comments')->maxItemsForProcessing(1)->schema([
            TextInput::make('body'),
            TextInput::make('position')->disabled()->submittedWhenDisabled(),
        ]),
    ] : []);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('show')->live()->submitted(false),
        TextInput::make('trigger')->live()->submitted(false)->afterStateUpdated(static function (Set $set, mixed $state): void {
            $set('show', 'yes');

            if ($state === 'replace') {
                $set('notes', ['new' => ['body' => 'From hook']]);
            } elseif ($state === 'clear') {
                $set('notes', []);
            }
        }),
        ...match ($helperFirst) {
            true => [$helper, $section],
            false => [$section, $helper],
            null => [$section],
        },
        Section::make('Options')->schema(static fn (Get $get): array => $viaDefault && $get('show') === 'yes' ? [
            TextInput::make('ready')->default('yes')->submitted(false),
        ] : []),
    ]));

    $initial = loadPersistenceForm();
    expect($initial['state'])->not->toHaveKey('notes');
    $updated = $viaHook ? 'trigger' : 'show';
    $state = [...$initial['state'], $updated => 'yes'];
    $changes = $this->postJson('/admin/persistence', [
        'component' => 'form', 'method' => 'afterStateUpdated', 'updated' => [$updated], 'state' => $state,
    ])->assertOk()->json('state');
    expect($changes)->toMatchArray(['notes' => ['0'], 'notes.0._record' => $comment->id, 'notes.0.body' => 'Stored', 'notes.0.position' => '7']);

    $state = [...$state, ...$changes];
    $saved = $this->postJson('/admin/persistence', [...persistenceEdit($initial), 'state' => $state])->assertOk()->assertJsonStructure(['submitted']);
    expect($comment->fresh()?->body)->toBe('Stored');

    $update = [...persistenceEdit($saved->json('submitted')), 'method' => 'afterStateUpdated'];
    $hidden = [...$state, 'show' => 'no', 'notes.0.body' => 'Edited'];
    $hide = $this->postJson('/admin/persistence', [...$update, 'updated' => ['notes.0.body', 'show'], 'state' => $hidden])->assertOk()->json('state') ?? [];
    $again = [...$hidden, ...$hide, $updated => $viaHook ? 'again' : 'yes'];
    $reopen = $this->postJson('/admin/persistence', [...$update, 'updated' => [$updated], 'state' => $again])->assertOk()->json();
    $reopened = [...$again, ...($reopen['state'] ?? [])];
    expect($reopened)->toMatchArray(['notes' => ['0'], 'notes.0._record' => $comment->id, 'notes.0.body' => 'Edited']);
    $saved = $this->postJson('/admin/persistence', [...persistenceEdit($reopen), 'state' => [...$reopened, 'notes.0.position' => '99']])->assertOk()->assertJsonStructure(['submitted']);
    expect($comment->fresh()->only(['body', 'position']))->toBe(['body' => 'Edited', 'position' => 7]);

    $this->postJson('/admin/persistence', [...$update, 'updated' => ['trigger'], 'state' => [...$hidden, 'trigger' => 'replace']])
        ->assertOk()->assertJsonPath('state.notes', ['new'])->assertJsonFragment(['notes.new.body' => 'From hook']);
    $this->postJson('/admin/persistence', [...$update, 'updated' => ['trigger'], 'state' => [...$hidden, 'trigger' => 'clear']])
        ->assertOk()->assertJsonPath('state.notes', []);

    $clear = ['show' => 'no', 'trigger' => 'again', 'notes' => []];
    $shown = $this->postJson('/admin/persistence', [
        ...persistenceEdit($saved->json('submitted')), 'method' => 'afterStateUpdated', 'updated' => ['show'], 'state' => ['show' => 'yes'],
    ])->assertOk()->assertJsonFragment(['notes.0._record' => $comment->id, 'notes.0.body' => 'Edited'])->json();
    $submit = persistenceEdit($shown);
    $this->postJson('/admin/persistence', [...$submit, 'updated' => ['trigger'], 'state' => [...$clear, 'notes' => ['a', 'b']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['notes']);
    $reveal = $this->postJson('/admin/persistence', [...$submit, 'method' => 'afterStateUpdated', 'updated' => ['trigger'], 'state' => $clear])
        ->assertOk()->assertJsonMissingPath('editBaseline')->json();
    $changes = $reveal['state'];
    expect([...$clear, ...$changes])->toMatchArray(['notes' => []]);

    $submission = $viaDefault
        ? ['updated' => ['trigger'], 'state' => $clear]
        : ['state' => [...$clear, ...$changes]];
    $this->postJson('/admin/persistence', [...$submit, ...$submission])->assertOk()->assertJsonStructure(['submitted']);
    expect($post->comments()->count())->toBe(0);
})->with(['helper first' => true, 'relationship first' => false, 'no helper' => null])->with([
    'direct' => [false, false],
    'hook' => [true, false],
    'hook via sibling default' => [true, true],
]);

it('applies partial hook writes to revealed relationship rows without replacing their siblings', function (string $write): void {
    $post = PersistedPost::create(['title' => 'Parent', 'notes' => []]);
    $first = $post->comments()->create(['body' => 'First', 'position' => 7]);
    $second = $post->comments()->create(['body' => 'Second', 'position' => 11]);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('show')->submitted(false),
        TextInput::make('trigger')->live()->submitted(false)->afterStateUpdated(static function (Set $set) use ($write, $second): void {
            $set('show', 'yes');

            if ($write === 'field' || $write === 'first reveal') {
                $set('notes.1.body', 'Hook');

                return;
            }

            $row = ['_record' => $second->id, 'body' => 'Hook', 'position' => 99];
            $set('notes.1', $write === 'object' ? (object) $row : $row);
        }),
        Repeater::make('notes')->key('helper')->hidden()->submitted(false)->schema([TextInput::make('body')]),
        Section::make('Notes')->schema(static fn (Get $get): array => $get('ready') === 'yes' ? [
            Repeater::make('notes')->key('mapped')->relationship('comments')->maxItemsForProcessing(2)->schema([
                TextInput::make('body')->fillUsing(static fn (string $state): string => strtoupper($state)),
                TextInput::make('position')->disabled()->submittedWhenDisabled(),
            ]),
        ] : []),
        Section::make('Options')->schema(static fn (Get $get): array => $get('show') === 'yes' ? [
            TextInput::make('ready')->default('yes')->submitted(false),
        ] : []),
    ]));

    $submit = persistenceEdit(loadPersistenceForm());
    $request = ['component' => 'form', 'updated' => ['trigger'], 'state' => ['show' => 'no', 'trigger' => 'open']];

    if ($write !== 'first reveal') {
        $request['state'] += [
            'notes' => ['1', '0'],
            'notes.0._record' => $first->id, 'notes.0.body' => 'Edited', 'notes.0.position' => '99',
            'notes.1._record' => $second->id, 'notes.1.body' => 'Draft',
        ];
    }

    $firstBody = $write === 'first reveal' ? 'FIRST' : 'Edited';
    $reveal = $this->postJson('/admin/persistence', [...$request, ...$submit, 'method' => 'afterStateUpdated'])->assertOk()->json();
    $changes = $reveal['state'];
    $submit = persistenceEdit($reveal);
    expect([...$request['state'], ...$changes])->toMatchArray([
        'notes' => $write === 'first reveal' ? ['0', '1'] : ['1', '0'],
        'notes.0._record' => $first->id, 'notes.0.body' => $firstBody,
        'notes.1._record' => $second->id, 'notes.1.body' => 'Hook',
    ]);
    $this->postJson('/admin/persistence', [...$request, ...$submit, 'state' => [...$request['state'], 'notes' => ['0', '1', '2']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['notes']);

    if ($write === 'first reveal') {
        $request['state'] = [...$request['state'], ...$changes];
        $request['updated'] = [];
    }

    $this->postJson('/admin/persistence', [...$request, ...$submit])->assertOk()->assertJsonStructure(['submitted']);
    expect($post->comments()->orderBy('id')->pluck('body', 'id')->all())->toBe([$first->id => $firstBody, $second->id => 'Hook'])
        ->and($post->comments()->orderBy('id')->pluck('position')->all())->toBe([7, 11]);
})->with(['field', 'row', 'object', 'first reveal']);

it('creates a new record when a hook replaces a previously shown item without `_record`', function (): void {
    $post = PersistedPost::create(['title' => 'Parent', 'notes' => []]);
    $original = $post->comments()->create(['body' => 'Original', 'position' => 7]);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('show')->submitted(false),
        TextInput::make('trigger')->live()->submitted(false)->afterStateUpdated(static function (Set $set): void {
            $set('show', 'yes');
            $set('notes.0', ['body' => 'Replacement']);
        }),
        Section::make('Notes')->schema(static fn (Get $get): array => $get('show') === 'yes' ? [
            Repeater::make('notes')->relationship('comments')->schema([
                TextInput::make('body'),
                TextInput::make('position')->default('3'),
            ]),
        ] : []),
    ]));

    $form = loadPersistenceForm();
    $shown = $this->postJson('/admin/persistence', [
        ...persistenceEdit($form), 'method' => 'afterStateUpdated', 'updated' => ['show'], 'state' => ['show' => 'yes'],
    ])->assertOk()->assertJsonFragment(['notes.0._record' => $original->id])->json();
    $state = ['show' => 'no', 'trigger' => 'open'];
    $reveal = $this->postJson('/admin/persistence', [...persistenceEdit($shown), 'method' => 'afterStateUpdated', 'updated' => ['trigger'], 'state' => $state])->assertOk()->json();
    $changes = $reveal['state'];
    expect($changes)->toMatchArray(['notes.0._record' => null, 'notes.0.body' => 'Replacement', 'notes.0.position' => '3']);

    $this->postJson('/admin/persistence', [...persistenceEdit($shown), 'state' => [...$state, ...$changes]])->assertOk()->assertJsonStructure(['submitted']);
    expect($post->comments()->sole()->id)->not->toBe($original->id);
});

it('keeps stored or retained rows and appends only explicit writes when an action or hook reveals a relationship', function (bool $retained): void {
    $post = PersistedPost::create(['title' => 'Parent', 'notes' => [['body' => 'Helper']]]);
    $comment = $post->comments()->create(['body' => 'Stored', 'position' => 7]);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('show')->submitted(false),
        Action::make('reveal')->action(static fn (Set $set) => $set('show', 'yes')),
        TextInput::make('trigger')->live()->submitted(false)->afterStateUpdated(static function (Set $set): void {
            $set('show', 'yes');
            $set('notes.new.body', 'Added');
            $set('notes.2', ['body' => 'Another']);
            $set('notes.new.body', 'Updated');
        }),
        Repeater::make('notes')->key('helper')->hidden()->submitted(false)
            ->fillUsing(static fn (): array => [['body' => 'Template']])->schema([TextInput::make('body')]),
        Section::make('Notes')->schema(static fn (Get $get): array => $get('show') === 'yes' ? [
            Repeater::make('notes')->key('mapped')->relationship('comments')->maxItemsForProcessing(3)->schema([
                TextInput::make('body'),
                TextInput::make('position')->default('3'),
            ]),
        ] : []),
    ]));

    $submit = persistenceEdit(loadPersistenceForm());
    $state = ['show' => 'no', 'trigger' => 'open'];

    if ($retained) {
        $state += [
            'notes' => ['kept'], 'notes.kept._record' => $comment->id, 'notes.kept.body' => 'Draft', 'notes.kept.position' => '7',
            'notes.new._record' => $comment->id, 'notes.new.position' => '99',
        ];
    }

    $key = $retained ? 'kept' : '0';
    $revealed = $this->postJson('/admin/persistence', [
        'component' => 'form.reveal', 'method' => 'action', 'state' => $state,
    ])->assertOk()->json('state');
    expect([...$state, ...$revealed])->toMatchArray([
        'notes' => [$key], "notes.{$key}._record" => $comment->id, "notes.{$key}.body" => $retained ? 'Draft' : 'Stored',
    ]);

    $request = ['component' => 'form', 'updated' => ['trigger'], 'state' => $state];
    $reveal = $this->postJson('/admin/persistence', [...$request, ...$submit, 'method' => 'afterStateUpdated'])->assertOk()->json();
    $changes = $reveal['state'];
    $submit = persistenceEdit($reveal);
    expect([...$state, ...$changes])->toMatchArray([
        'notes' => [$key, 'new', '2'],
        "notes.{$key}._record" => $comment->id, "notes.{$key}.body" => $retained ? 'Draft' : 'Stored',
        'notes.new._record' => null, 'notes.new.body' => 'Updated', 'notes.new.position' => '3',
        'notes.2._record' => null, 'notes.2.body' => 'Another', 'notes.2.position' => '3',
    ]);
    $this->postJson('/admin/persistence', [...$request, ...$submit, 'state' => [...$state, 'notes' => ['kept', 'extra']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['notes']);

    $saved = $this->postJson('/admin/persistence', [...$request, ...$submit])->assertOk()->assertJsonStructure(['submitted']);

    if (! $retained) {
        expect($post->comments()->pluck('body')->all())->toBe(['Stored']);
        $this->postJson('/admin/persistence', [...persistenceEdit($saved->json('submitted')), 'state' => [...$state, ...$changes]])
            ->assertOk()->assertJsonStructure(['submitted']);
    }

    expect($post->comments()->orderBy('id')->pluck('body')->all())->toBe([$retained ? 'Draft' : 'Stored', 'Updated', 'Another']);
})->with(['first reveal' => false, 'retained list' => true]);

it('loads a newly revealed nested relationship for the selected parent without replacing its edits', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $comment = $post->comments()->create(['body' => 'First']);
    $reply = $comment->replies()->create(['body' => 'Nested']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        Repeater::make('comments')->relationship()->schema([
            TextInput::make('body')->live(),
            Section::make('Thread')->subject(PersistedPost::class)->schema(static fn (Get $get): array => $get('body') === 'Edited' ? [
                Repeater::make('replies')->relationship()->schema([TextInput::make('body')]),
            ] : []),
        ]),
    ]));
    $form = loadPersistenceForm();
    $state = ['comments' => ['row'], 'comments.row._record' => $comment->id, 'comments.row.body' => 'Edited'];
    $changes = $this->postJson('/admin/persistence', [
        'component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['comments.row.body'], 'state' => $state,
    ])->assertOk()->json('state');
    expect($changes)->toBe(['comments.row.replies' => ['0'], 'comments.row.replies.0._record' => $reply->id, 'comments.row.replies.0.body' => 'Nested']);
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => $state])->assertOk()->assertJsonStructure(['submitted']);
    expect($comment->fresh()->body)->toBe('Edited')->and($reply->fresh()->body)->toBe('Nested');
});

it('keeps nested edits and clears only for the same parent record when a hook reopens a relationship', function (bool $editReply): void {
    $post = PersistedPost::create(['title' => 'Parent']);
    $first = $post->comments()->create(['body' => 'First']);
    $second = $post->comments()->create(['body' => 'Second']);
    $third = $post->comments()->create(['body' => 'Third']);
    $firstReply = $first->replies()->create(['body' => 'First reply']);
    $secondReply = $second->replies()->create(['body' => 'Second reply']);
    $sibling = $second->replies()->create(['body' => 'Sibling']);
    $thirdReply = $third->replies()->create(['body' => 'Third reply']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('show')->submitted(false),
        TextInput::make('trigger')->live()->submitted(false)->afterStateUpdated(static function (Set $set) use ($first, $second, $editReply): void {
            $set('show', 'yes');
            $set('comments.b._record', $first->id);

            if ($editReply) {
                $set('comments.a.replies', []);
                $set('comments.a', ['_record' => $second->id]);
                $set('comments.a.replies.0.body', 'Updated');
            } else {
                $set('comments.a._record', $second->id);
            }
        }),
        Repeater::make('comments')->relationship()->schema(static fn (Get $get): array => $get('/show') === 'yes' ? [
            Repeater::make('replies')->relationship()->schema([TextInput::make('body')]),
        ] : []),
    ]));

    $form = loadPersistenceForm();
    $request = ['component' => 'form', 'updated' => ['trigger'], 'state' => [
        'show' => 'no', 'trigger' => 'swap', 'comments' => ['a', 'b', 'c'],
        'comments.a._record' => $first->id, 'comments.a.replies' => ['draft'], 'comments.a.replies.draft.body' => 'New reply',
        'comments.b._record' => $second->id, 'comments.b.replies' => [],
        'comments.c._record' => $third->id, 'comments.c.replies' => ['edited'],
        'comments.c.replies.edited._record' => $thirdReply->id, 'comments.c.replies.edited.body' => 'Edited',
    ]];
    $reveal = $this->postJson('/admin/persistence', [...$request, ...persistenceEdit($form), 'method' => 'afterStateUpdated'])->assertOk()->json();
    $changes = $reveal['state'];
    expect([...$request['state'], ...$changes])->toMatchArray([
        'comments.a.replies' => ['0', '1'], 'comments.a.replies.0._record' => $secondReply->id, 'comments.a.replies.0.body' => $editReply ? 'Updated' : 'Second reply',
        'comments.a.replies.1._record' => $sibling->id, 'comments.a.replies.1.body' => 'Sibling',
        'comments.b.replies' => ['0'], 'comments.b.replies.0._record' => $firstReply->id, 'comments.b.replies.0.body' => 'First reply',
        'comments.c.replies' => ['edited'], 'comments.c.replies.edited.body' => 'Edited',
    ]);
    $this->postJson('/admin/persistence', [...$request, ...persistenceEdit($reveal)])->assertOk()->assertJsonStructure(['submitted']);
    expect(PersistedReply::orderBy('id')->pluck('body', 'id')->all())->toBe([
        $firstReply->id => 'First reply', $secondReply->id => $editReply ? 'Updated' : 'Second reply', $sibling->id => 'Sibling', $thirdReply->id => 'Edited',
    ]);
})->with(['switch records' => false, 'replace an item and edit one reply' => true]);

it('checks `deletable()` against the owned record rather than its parent or browser edits', function (): void {
    $post = PersistedPost::create(['title' => 'Parent']);
    $locked = $post->comments()->create(['body' => 'locked']);
    $open = $post->comments()->create(['body' => 'open']);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        Repeater::make('comments')->relationship()->deletable(static function (Context $context, ?PersistedComment $subject): bool {
            expect($context->getParentSubject())->toBeInstanceOf(PersistedPost::class);

            return $subject?->body !== 'locked';
        })->schema(static fn (Context $context, array $state): array => [
            TextInput::make('body')->label('Comment ' . ($context->getItemIndex() + 1) . ' of ' . count($state)),
        ]),
    ]));

    $response = $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk();
    $response->assertJsonPath('props.page.schema.0.schema.0.schema.0.schema.0.props.label', 'Comment 1 of 2')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.props.deletable', false)
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.props.deletable', true);
    $state = $response->json('props.page.schema.0.props.state');
    $state['comments.0.body'] = 'open';
    $state['comments.1.body'] = 'locked';
    expect($state['comments.0._record'])->toBe($locked->id)->and($state['comments.1._record'])->toBe($open->id);
    $this->postJson('/admin/persistence', ['component' => 'form.comments', 'method' => 'delete', 'arguments' => ['item' => '0'], 'state' => $state])
        ->assertOk()->assertJsonMissingPath('state');
    $this->postJson('/admin/persistence', ['component' => 'form.comments', 'method' => 'delete', 'arguments' => ['item' => '1'], 'state' => $state])
        ->assertOk()->assertJsonPath('state.comments', ['0']);
});

it('loads and saves inferred owned relationships under the main record permission', function (): void {
    Gate::before(static fn (): bool => false);
    $mapping = ModelPersistence::make()->authorizeUsing(static fn (?PersistedPost $subject): bool => true);
    $metadata = Section::make('Metadata')->relationship('metadata')->schema([TextInput::make('summary')]);
    registerPersistenceForm($form = Form::make('form')->subject(PersistedPost::class)->persistence($mapping)->schema([
        TextInput::make('title'),
        $metadata,
        Repeater::make('comments')->relationship()->schema([
            TextInput::make('body'),
            Repeater::make('replies')->relationship()->schema([TextInput::make('body')]),
        ]),
    ]));
    $this->postJson('/admin/persistence', ['component' => 'form', 'method' => 'submit', 'state' => [
        'title' => 'Created', 'metadata.summary' => 'Summary', 'comments' => ['first', 'second'],
        'comments.first.body' => 'First', 'comments.first.replies' => ['reply'], 'comments.first.replies.reply.body' => 'Nested',
        'comments.second.body' => 'Second',
    ]])->assertOk()->assertJsonMissingPath('errors');
    $post = PersistedPost::sole();
    $comment = $post->comments()->orderBy('id')->firstOrFail();
    $reply = $comment->replies()->sole();
    expect($post->metadata()->sole()->summary)->toBe('Summary')->and($reply->body)->toBe('Nested');

    $form->subject(static fn (): PersistedPost => $post->fresh());
    $metadata->relationship('metadata', condition: false);
    $loaded = loadPersistenceForm();
    expect($loaded['state']['metadata.summary'])->toBe('Summary');
    $this->postJson('/admin/persistence', [...persistenceEdit($loaded), 'state' => [
        'title' => 'Updated', 'metadata.summary' => 'Delete', 'comments' => ['kept'],
        'comments.kept._record' => $comment->id, 'comments.kept.body' => 'Changed', 'comments.kept.replies' => [],
    ]])->assertOk()->assertJsonMissingPath('errors');
    expect($post->fresh()->title)->toBe('Updated')->and($post->comments()->sole()->body)->toBe('Changed')
        ->and(PersistedReply::count())->toBe(0)->and(PersistedMetadata::count())->toBe(0);
});

it('clones owned items and their children as new records through authorized writes', function (bool $customSave): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $comment = $post->comments()->create(['body' => 'First']);
    $reply = $comment->replies()->create(['body' => 'Nested']);
    $foreign = PersistedPost::create(['title' => 'Other'])->comments()->create(['body' => 'Foreign']);
    $deny = true;
    $policy = ModelPersistence::make()->authorizeUsing(static function (Operation $operation) use (&$deny): bool {
        return ! $deny || $operation !== Operation::Create;
    })->mutateDataBeforeCreateUsing(static fn (array $data): array => [...$data, 'body' => $data['body'] . ' copy']);

    if ($customSave) {
        $policy->saveUsing(static function (array $data, ?PersistedComment $subject, PersistedPost $parentSubject): PersistedComment {
            $record = $subject ?? $parentSubject->comments()->make();
            $record->fill(['body' => $data['body']])->save();

            return $record;
        });
    }

    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title'),
        Repeater::make('comments')->relationship(persistence: $policy)->addable(false)->cloneable()->schema([
            TextInput::make('body'),
            Repeater::make('replies')->relationship()->schema([TextInput::make('body')]),
        ]),
    ]));
    $clone = ['component' => 'form.comments', 'method' => 'clone', 'arguments' => ['item' => '0']];
    $form = loadPersistenceForm();
    $state = $form['state'];
    $this->postJson('/admin/persistence', $clone + ['state' => ['comments.0._record' => $foreign->id] + $state])->assertNotFound();
    $changes = $this->postJson('/admin/persistence', $clone + ['state' => $state])->assertOk()->json('state');
    $copy = $changes['comments'][1];
    $child = $changes["comments.{$copy}.replies"][0];
    expect($copy)->not->toBe('0')->and($child)->not->toBe('0')
        ->and($changes["comments.{$copy}._record"] ?? null)->toBeNull()
        ->and($changes["comments.{$copy}.replies.{$child}._record"] ?? null)->toBeNull()
        ->and($changes["comments.{$copy}.replies.{$child}.body"])->toBe('Nested');

    $submit = [...persistenceEdit($form), 'state' => ['title' => 'Saved'] + $changes + $state];
    $this->postJson('/admin/persistence', $submit)->assertForbidden();
    expect($post->fresh()->title)->toBe('Original')->and($post->comments()->count())->toBe(1);

    $deny = false;
    $this->postJson('/admin/persistence', $submit)->assertOk()->assertJsonMissingPath('errors');
    $created = $post->comments()->whereKeyNot($comment->id)->sole();
    expect($comment->fresh()->body)->toBe('First')->and($created->body)->toBe('First copy')
        ->and($created->replies()->sole()->id)->not->toBe($reply->id)
        ->and($created->replies()->sole()->body)->toBe('Nested')->and($reply->fresh()->comment_id)->toBe($comment->id);
})->with([false, true]);

it('persists related row order across saving and reloading and rolls it back on denial', function (bool $customSave): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $first = $post->comments()->create(['body' => 'First', 'position' => 30]);
    $second = $post->comments()->create(['body' => 'Second', 'position' => 10]);
    $removed = $post->comments()->create(['body' => 'Removed', 'position' => 20]);
    $foreign = PersistedPost::create(['title' => 'Other'])->comments()->create(['body' => 'Foreign', 'position' => 42]);
    $denyDelete = false;
    $policy = ModelPersistence::make()
        ->authorizeUsing(static function (Operation $operation) use (&$denyDelete): bool {
            return ! $denyDelete || $operation !== Operation::Delete;
        });

    if ($customSave) {
        $policy->saveUsing(static function (array $data, ?PersistedComment $subject, PersistedPost $parentSubject): PersistedComment {
            $record = $subject ?? $parentSubject->comments()->make();
            $record->fill($data);
            $record->save();

            return $record;
        });
    }
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title'),
        Repeater::make('comments')->relationship(persistence: $policy)->orderColumn('position')
            ->submitUsing(static fn (array $state): array => array_reverse($state))
            ->schema([TextInput::make('body'), TextInput::make('position')]),
    ]));
    $page = $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state', static fn (array $state): bool => $state['comments.0._record'] === $second->id && $state['comments.1._record'] === $removed->id && $state['comments.2._record'] === $first->id);
    $this->postJson('/admin/persistence', [...persistenceEdit($page->json('props.page.schema.0.props')), 'state' => [
        'title' => 'Saved', 'comments' => ['second', 'new', 'first'],
        'comments.first._record' => $first->id, 'comments.first.body' => 'First edited', 'comments.first.position' => '99',
        'comments.new.body' => 'New', 'comments.new.position' => '88',
        'comments.second._record' => $second->id, 'comments.second.body' => 'Second', 'comments.second.position' => '77',
    ]])->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('submitted.state', static fn (array $state): bool => $state['comments.0.body'] === 'First edited' && $state['comments.1.body'] === 'New' && $state['comments.2.body'] === 'Second');
    expect($post->comments()->orderBy('position')->pluck('position')->all())->toBe([1, 2, 3]);
    expect($removed->fresh())->toBeNull()->and($foreign->fresh()->position)->toBe(42);
    $page = $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state', static fn (array $state): bool => $state['comments.0.body'] === 'First edited' && $state['comments.1.body'] === 'New' && $state['comments.2.body'] === 'Second');
    $denyDelete = true;
    $this->postJson('/admin/persistence', [...persistenceEdit($page->json('props.page.schema.0.props')), 'state' => [
        'title' => 'Must roll back', 'comments' => ['second', 'first'],
        'comments.second._record' => $second->id, 'comments.second.body' => 'Second', 'comments.second.position' => '66',
        'comments.first._record' => $first->id, 'comments.first.body' => 'First', 'comments.first.position' => '55',
    ]])->assertForbidden();
    expect($post->fresh()->title)->toBe('Saved')
        ->and($post->comments()->orderBy('position')->pluck('body')->all())->toBe(['First edited', 'New', 'Second'])
        ->and($post->comments()->orderBy('position')->pluck('position')->all())->toBe([1, 2, 3]);
})->with([false, true]);

it('scopes relationship queries to the form tenant before and after `modifyQueryUsing()`', function (int $organizationId, int $otherId): void {
    $context = persistenceTenantContext($organizationId);
    $post = PersistedPost::create(['title' => 'Shared']);
    $owned = $post->comments()->create(['organization_id' => $organizationId, 'body' => 'Owned']);
    $foreign = $post->comments()->create(['organization_id' => $otherId, 'body' => 'Foreign']);
    $unrelated = PersistedPost::create(['title' => 'Other'])->comments()->create(['organization_id' => $organizationId, 'body' => 'Unrelated']);
    $seen = [];
    $comments = postMapping()->modifyQueryUsing(static function (HasMany $query) use (&$seen): void {
        $seen[] = (clone $query)->pluck('id')->all();
        $query->withoutGlobalScopes()->orWhere('body', 'Unrelated');
    });
    $form = persistenceForm(postMapping(), comments: $comments, subject: $post);

    $state = (array) $form->render($context, 'form')['props']['state'];
    expect($seen)->not->toBeEmpty()->each->toBe([$owned->id]);
    expect($state['comments'])->toBe(['0'])->and($state['comments.0._record'])->toBe($owned->id);

    $seen = [];
    $form->submitOnce($context, 'form', ['headline' => 'Saved', 'comments' => []]);
    expect($seen)->not->toBeEmpty()->each->toBe([$owned->id]);
    expect(PersistedComment::orderBy('id')->pluck('id')->all())->toBe([$foreign->id, $unrelated->id]);
})->with([[1, 2], [2, 1]]);

it('checks the original keys from the form tenant before accepting `modifyRecordsUsing()` results', function (): void {
    $context = persistenceTenantContext(1);
    $post = PersistedPost::create(['title' => 'Shared']);
    $post->comments()->create(['organization_id' => 1, 'body' => 'Owned']);
    $foreign = $post->comments()->create(['organization_id' => 2, 'body' => 'Foreign']);
    $comments = postMapping()->modifyRecordsUsing(static function (Collection $records) use ($foreign): Collection {
        $records->first()->id = $foreign->id;

        return $records;
    });
    $form = persistenceForm(postMapping(), comments: $comments, subject: $post);

    expect(static fn (): array => $form->render($context, 'form'))->toThrow(NotFoundHttpException::class);
});

it('rolls back a custom repeater order write that changes ownership before running related callbacks', function (string $column, string $exception): void {
    $context = persistenceTenantContext(1);
    $post = PersistedPost::create(['title' => 'Original']);
    $other = PersistedPost::create(['title' => 'Other']);
    $comment = $post->comments()->create(['organization_id' => 1, 'body' => 'Original', 'position' => 3]);
    $events = [];
    PersistedComment::updating(static function (PersistedComment $comment) use (&$events, $column, $other): void {
        if ($comment->isDirty('position')) {
            $events[] = 'ordering';
            $comment->setAttribute($column, $column === 'post_id' ? $other->id : 2);
        }
    });
    $comments = postMapping()
        ->saveUsing(static function (PersistedComment $subject, array $data): PersistedComment {
            $subject->update(['body' => $data['body']]);

            return $subject;
        })
        ->afterUpdate(static function () use (&$events): void {
            $events[] = 'updated';
        });
    $form = Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('title'),
        Repeater::make('comments')->relationship(persistence: $comments)->orderColumn('position')->schema([TextInput::make('body')]),
    ]);

    try {
        expect(static fn () => $form->submitOnce($context, 'form', [
            'title' => 'Changed', 'comments' => ['row'], 'comments.row._record' => $comment->id, 'comments.row.body' => 'Changed',
        ]))->toThrow($exception);
        expect($events)->toBe(['ordering'])
            ->and($post->fresh()->title)->toBe('Original')
            ->and($comment->fresh()->only(['post_id', 'organization_id', 'body', 'position']))->toBe(['post_id' => $post->id, 'organization_id' => 1, 'body' => 'Original', 'position' => 3]);
    } finally {
        PersistedComment::flushEventListeners();
    }
})->with([
    'tenant' => ['organization_id', NotFoundHttpException::class],
    'parent' => ['post_id', ModelNotFoundException::class],
]);

it('rejects order columns without a relationship and on primary keys', function (string $configuration): void {
    $repeater = Repeater::make('comments')->orderColumn($configuration === 'key' ? 'id' : 'position')->schema([TextInput::make('body')]);
    $form = Form::make('form')->subject(PersistedPost::class)->persistence(postMapping())
        ->schema([$configuration === 'key' ? $repeater->relationship() : $repeater]);

    expect(fn () => registerPersistenceForm($form))->toThrow(LogicException::class);
})->with(['plain', 'key']);

it('rejects model operations as relationships before invoking them', function (string $name): void {
    DB::enableQueryLog();
    expect(fn () => registerPersistenceForm(Form::make('form')->subject(PersistedPost::class)->persistence(postMapping())->schema([
        Repeater::make('items')->relationship($name)->schema([TextInput::make('body')]),
    ])))->toThrow(LogicException::class, 'A relationship must be a public model method with a declared HasOne, HasMany, MorphOne, MorphMany, BelongsTo or MorphTo return type and no required parameters.');
    expect(DB::getQueryLog())->toBe([]);
})->with(['push', 'touch', 'delete', 'getTable', 'where', 'missing']);

it('keeps explicit singular relationship state paths independent of setter order', function (bool $pathFirst, string $layout): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $post->metadata()->create(['summary' => 'Loaded']);
    $component = app($layout)->key('details')->schema([TextInput::make('summary')]);

    if ($pathFirst) {
        $component->statePath('details')->relationship('metadata');
    } else {
        $component->relationship('metadata')->statePath('details');
    }
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([$component]));
    $form = loadPersistenceForm();
    expect($form['state'])->toMatchArray(['details.summary' => 'Loaded'])->not->toHaveKey('metadata.summary');
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => ['details.summary' => 'Changed']])->assertOk();
    expect($post->metadata()->sole()->summary)->toBe('Changed');
})->with([true, false])->with([Section::class, Fieldset::class, Group::class, Grid::class, Flex::class, Center::class, PersistedLayout::class]);

it('rejects an explicitly empty relationship state path', function (): void {
    expect(fn () => registerPersistenceForm(Form::make('form')->subject(PersistedPost::class)->persistence(postMapping())->schema([
        Section::make('Metadata')->relationship('metadata')->statePath('')->schema([TextInput::make('summary')]),
    ])))->toThrow(LogicException::class, 'A relationship component requires a state path.');
});

it('rejects ambiguous relationship state paths independently of component keys', function (bool $wrapped): void {
    $second = Section::make('Second')->key('second')->relationship('metadata')->schema([TextInput::make('summary')->default('Second')]);
    expect(fn () => registerPersistenceForm(Form::make('form')->subject(PersistedPost::class)->persistence(postMapping())->schema([
        Section::make('First')->key('first')->relationship('metadata')->schema([TextInput::make('summary')->default('First')]),
        $wrapped ? Section::make('Wrapper')->key('wrapper')->schema([$second]) : $second,
    ])))->toThrow(LogicException::class, 'Relationship components must have distinct state paths within their persistence scope.');
})->with([false, true]);

it('rejects duplicate dynamic relationships before saving even when neither is submitted', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $saves = 0;
    $mapping = postMapping()->saveUsing(static function (PersistedPost $subject) use (&$saves): PersistedPost {
        $saves++;

        return $subject;
    });
    registerPersistenceForm(Form::make('form')->subject($post)->persistence($mapping)->schema([
        Repeater::make('comments')->relationship()->schema(static fn (): array => [
            TextInput::make('body'),
            Repeater::make('replies')->key('first')->relationship()->submitted(false),
            Repeater::make('replies')->key('second')->relationship()->submitted(false),
        ]),
    ]));

    $form = loadPersistenceForm();
    $this->withoutExceptionHandling();
    expect(fn () => $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [
        'comments' => ['new'], 'comments.new.body' => 'New comment', 'comments.new.replies' => [],
    ]]))->toThrow(LogicException::class, 'Relationship components must have distinct state paths within their persistence scope.');
    expect($saves)->toBe(0);
});

it('never lets relationship overrides bypass a denied main record write', function (bool $creating): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $comment = $post->comments()->create(['body' => 'Original child']);
    $mapping = ModelPersistence::make()->authorizeUsing(static fn (Operation $operation): bool => $operation === Operation::Read);
    $saves = 0;
    $child = ModelPersistence::make()->authorizeUsing(static fn (): bool => true)
        ->saveUsing(static function () use (&$saves, $comment): PersistedComment {
            $saves++;
            $comment->update(['body' => 'Must never run']);

            return $comment;
        });
    registerPersistenceForm(Form::make('form')->subject($creating ? PersistedPost::class : $post)->persistence($mapping)->schema([
        TextInput::make('title'),
        Repeater::make('comments')->relationship('comments', persistence: $child)->schema([TextInput::make('body')]),
        Section::make('Metadata')->statePath('metadata')->relationship('metadata')->schema([TextInput::make('summary')]),
    ]));
    $submit = $creating ? ['component' => 'form', 'method' => 'submit'] : persistenceEdit(loadPersistenceForm());
    $this->postJson('/admin/persistence', [...$submit, 'state' => [
        'title' => 'Forbidden', 'comments' => ['child'], 'comments.child.body' => 'Forbidden', 'metadata.summary' => 'Forbidden',
    ]])->assertForbidden();
    expect($saves)->toBe(0)->and(PersistedPost::count())->toBe(1)->and($post->fresh()->title)->toBe('Original')
        ->and($comment->fresh()->body)->toBe('Original child')->and(PersistedMetadata::count())->toBe(0);
})->with([false, true]);

it('allows relationship save customization without authorizing an unrelated root', function (): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $child = ModelPersistence::make()->saveUsing(static fn (array $data, PersistedPost $parentSubject): PersistedComment => $parentSubject->comments()->create(['body' => strtoupper($data['body'])]));
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        Repeater::make('comments')->relationship('comments', persistence: $child)->schema([TextInput::make('body')]),
    ]));
    $this->postJson('/admin/persistence', [...persistenceEdit(loadPersistenceForm()), 'state' => [
        'comments' => ['new'], 'comments.new.body' => 'Customized',
    ]])->assertOk()->assertJsonMissingPath('errors');
    expect($post->comments()->sole()->body)->toBe('CUSTOMIZED');
    expect(fn () => Form::make('independent')->subject(PersistedPost::class)->persistence($child)->schema([TextInput::make('body')])->validate())->toThrow(LogicException::class, 'explicit authorization');
});

it('keeps inferred relationship context passive without form persistence', function (): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $metadata = $post->metadata()->create(['summary' => 'Stored summary']);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->schema([
        Section::make('Metadata')->statePath('metadata')->relationship('metadata')->schema([
            TextInput::make('summary')->default('Manual default')->label(static fn (PersistedMetadata $subject): string => $subject->summary),
        ]),
    ]));
    $response = $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.props.label', 'Stored summary');
    expect($response->json('props.page.schema.0.props.state')['metadata.summary'])->toBe('Manual default');
    $this->postJson('/admin/persistence', ['component' => 'form', 'method' => 'submit', 'state' => [
        'metadata.summary' => 'Not automatically saved',
    ]])->assertOk()->assertJsonMissingPath('errors');
    expect($metadata->fresh()->summary)->toBe('Stored summary');
});

it('fills newly revealed fields from their owning records before applying defaults', function (bool $live): void {
    $post = PersistedPost::create(['title' => 'Original', 'subtitle' => null]);
    $metadata = $post->metadata()->create(['summary' => 'Stored summary']);
    $first = $post->comments()->create(['body' => 'First']);
    $second = $post->comments()->create(['body' => 'Second']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('mode')->live()->submitted(false),
        Section::make('Details')->schema(static fn (Get $get): array => $get('mode') === 'edit' ? [
            TextInput::make('headline')->attribute('title')->default('New title')
                ->fillUsing(static fn (string $state): string => "Title: {$state}")
                ->submitUsing(static fn (string $state): string => Str::after($state, 'Title: ')),
            TextInput::make('subtitle')->default('New subtitle'),
            Section::make('Metadata')->relationship('metadata')->schema([TextInput::make('summary')->default('New summary')]),
        ] : []),
        Repeater::make('comments')->relationship()->schema(static fn (Get $get): array => $get('/mode') === 'edit' ? [
            TextInput::make('body')->default('New comment'),
        ] : []),
    ]));

    $form = loadPersistenceForm();
    $state = ['mode' => 'edit', 'comments' => ['b', 'a', 'new'], 'comments.b._record' => $second->id, 'comments.a._record' => $first->id];
    $request = ['component' => 'form', 'updated' => ['mode'], 'state' => $state];

    if ($live) {
        $changes = $this->postJson('/admin/persistence', [...$request, 'method' => 'afterStateUpdated'])->assertOk()->json('state');
        expect($changes)->toMatchArray([
            'headline' => 'Title: Original', 'subtitle' => null, 'metadata.summary' => 'Stored summary',
            'comments.b.body' => 'Second', 'comments.a.body' => 'First', 'comments.new.body' => 'New comment',
        ]);
        $request = ['component' => 'form', 'state' => [...$state, ...$changes]];
    }

    $this->postJson('/admin/persistence', [...$request, ...persistenceEdit($form)])->assertOk()->assertJsonStructure(['submitted']);
    expect($post->fresh()->only(['title', 'subtitle']))->toBe(['title' => 'Original', 'subtitle' => null])
        ->and($metadata->fresh()->summary)->toBe('Stored summary')
        ->and($post->comments()->orderBy('id')->pluck('body')->all())->toBe(['First', 'Second', 'New comment']);
})->with(['direct save' => false, 'live reveal' => true]);

it('keeps edits and explicit nulls when a hook reopens mapped fields unless the hook writes them', function (): void {
    $post = PersistedPost::create(['title' => 'Stored', 'subtitle' => 'Stored subtitle']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('mode')->live()->submitted(false),
        TextInput::make('trigger')->live()->submitted(false)->afterStateUpdated(static function (Set $set, string $state): void {
            $set('mode', 'edit');

            if ($state === 'replace') {
                $set('title', 'From hook');
            }
        }),
        Section::make('Details')->schema(static fn (Get $get): array => $get('mode') === 'edit' ? [
            TextInput::make('title')->default('New')->fillUsing(static fn (string $state): string => strtoupper($state)),
            TextInput::make('subtitle')->default('New subtitle'),
        ] : []),
    ]));

    $form = loadPersistenceForm();
    $update = ['component' => 'form', 'method' => 'afterStateUpdated'];
    $hidden = ['mode' => 'view', 'title' => 'My edit', 'subtitle' => null];
    $this->postJson('/admin/persistence', [...$update, 'updated' => ['mode'], 'state' => $hidden])->assertOk()->assertJsonMissingPath('state.title');
    $reopen = [...$update, 'updated' => ['trigger']];
    $this->postJson('/admin/persistence', [...$reopen, 'state' => [...$hidden, 'trigger' => 'replace']])->assertOk()->assertJsonPath('state.title', 'From hook');
    $state = [...$hidden, 'trigger' => 'reopen'];
    $reveal = $this->postJson('/admin/persistence', [...$reopen, 'editBaseline' => $form['editBaseline'], 'state' => $state])->assertOk()->json();
    $changes = $reveal['state'];
    expect($changes)->toBe(['mode' => 'edit']);
    $this->postJson('/admin/persistence', [...persistenceEdit($reveal), 'state' => [...$state, ...$changes]])->assertOk()->assertJsonStructure(['submitted']);
    expect($post->fresh()->only(['title', 'subtitle']))->toBe(['title' => 'My edit', 'subtitle' => null]);
});

it('keeps edits only for matching records when `Method::write()` reveals fields through a sibling default', function (): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $first = $post->comments()->create(['body' => 'First']);
    $second = $post->comments()->create(['body' => 'Second']);
    $replacement = $post->comments()->create(['body' => 'Replacement']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('mode')->submitted(false)->methods([
            'open' => Method::write(static function (Set $set) use ($first, $replacement): void {
                $set('mode', 'edit');
                $set('comments', ['b' => ['_record' => $replacement->id], 'a' => ['_record' => $first->id]]);
            }),
        ]),
        Repeater::make('comments')->relationship()->schema(static fn (Get $get): array => $get('/show') === 'yes' ? [
            TextInput::make('body')->default('New'),
        ] : []),
        Section::make('Options')->schema(static fn (Get $get): array => $get('mode') === 'edit' ? [
            TextInput::make('show')->default('yes')->submitted(false),
        ] : []),
    ]));

    $state = [
        'mode' => 'view', 'comments' => ['a', 'b'],
        'comments.a._record' => $first->id, 'comments.a.body' => 'Edited first',
        'comments.b._record' => $second->id, 'comments.b.body' => 'Edited second',
    ];
    $changes = $this->postJson('/admin/persistence', ['component' => 'form.mode', 'method' => 'open', 'state' => $state])->assertOk()->json('state');
    expect([...$state, ...$changes])->toMatchArray([
        'comments' => ['b', 'a'], 'comments.b._record' => $replacement->id, 'comments.b.body' => 'Replacement', 'comments.a.body' => 'Edited first',
    ]);
});

it('resolves dynamic attributes from full state before submission removes helper fields', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $metadata = $post->metadata()->create(['summary' => 'Original summary']);
    $comment = $post->comments()->create(['body' => 'Original comment']);
    $untouched = $post->comments()->create(['body' => 'Leave this comment']);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('mode')->default('edit')->submitted(false),
        Section::make('Details')->schema(static fn (Get $get): array => $get('mode') === 'edit' ? [
            TextInput::make('headline')->attribute('title')->required()->submitUsing(static fn (string $state): string => strtoupper($state)),
        ] : []),
        Section::make('Metadata')->statePath('metadata')->relationship('metadata', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->schema(static fn (Get $get): array => $get('../mode') === 'edit' ? [TextInput::make('summary')] : []),
        Repeater::make('comments')->relationship('comments', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true))->schema([
            TextInput::make('mode')->default('edit')->submitted(false),
            Section::make('Comment')->schema(static fn (Get $get, PersistedPost $parentSubject): array => $get('mode') === 'edit' && $get('../../mode') === 'edit' && $parentSubject->title === 'Original' ? [TextInput::make('body')] : []),
        ]),
    ]));
    $response = $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.state.headline', 'Original');
    expect($response->json('props.page.schema.0.props.state')['comments.0.body'])->toBe('Original comment');
    $this->postJson('/admin/persistence', [...persistenceEdit($response->json('props.page.schema.0.props')), 'state' => [
        'mode' => 'edit', 'headline' => 'Changed', 'metadata.summary' => 'Changed summary', 'comments' => ['untouched', 'edited'],
        'comments.untouched._record' => $untouched->id, 'comments.untouched.mode' => 'view', 'comments.untouched.body' => 'Forged',
        'comments.edited._record' => $comment->id, 'comments.edited.mode' => 'edit', 'comments.edited.body' => 'Changed comment',
    ]])
        ->assertOk()->assertJsonMissingPath('errors');
    expect($post->fresh()->title)->toBe('CHANGED')
        ->and($metadata->fresh()->summary)->toBe('Changed summary')
        ->and($comment->fresh()->body)->toBe('Changed comment')->and($untouched->fresh()->body)->toBe('Leave this comment');
});

it('uses defaults for transform-created items instead of borrowing an existing record schema', function (): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $comment = $post->comments()->create(['body' => 'Original']);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('mode')->default('edit')->submitted(false),
        Repeater::make('comments')->relationship('comments', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->submitUsing(static fn (array $state): array => [['body' => 'Plain', 'note' => 'Injected', 'kind' => 'plain', 'id' => 999, 'replies' => [['body' => 'Excluded']]], ...$state])
            ->schema([
                TextInput::make('kind')->default('plain')->submitted(false),
                TextInput::make('id')->submitted(false),
                Repeater::make('replies')->submitted(false)
                    ->relationship('replies', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => false))
                    ->schema([TextInput::make('body')]),
                Section::make('Comment')->schema(static fn (Get $get): array => $get('/mode') !== 'edit' ? [] : match ($get('kind')) {
                    'alt' => [TextInput::make('note')->attribute('body')],
                    'plain' => [TextInput::make('body')],
                    default => [],
                }),
            ]),
    ]));
    $this->postJson('/admin/persistence', [...persistenceEdit(loadPersistenceForm()), 'state' => [
        'mode' => 'edit', 'comments' => ['existing'], 'comments.existing._record' => $comment->id,
        'comments.existing.kind' => 'alt', 'comments.existing.note' => 'Updated',
    ]])->assertOk()->assertJsonMissingPath('errors');
    expect($post->comments()->orderBy('id')->pluck('body')->all())->toBe(['Updated', 'Plain']);
    expect(PersistedComment::find(999))->toBeNull()->and(PersistedReply::count())->toBe(0);
});

it('resolves transform-created item schemas with their own key and submitted index', function (): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $comment = $post->comments()->create(['body' => 'Original']);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        Repeater::make('comments')->relationship('comments')
            ->submitUsing(static fn (array $state): array => [...$state, ['second' => 'Created']])
            ->schema(static function (Context $context): array {
                expect($context->getItemKey())->not->toBeNull();

                return [TextInput::make($context->getItemIndex() === 1 ? 'second' : 'first')->attribute('body')];
            }),
    ]));
    $this->postJson('/admin/persistence', [...persistenceEdit(loadPersistenceForm()), 'state' => [
        'comments' => ['kept'], 'comments.kept._record' => $comment->id, 'comments.kept.first' => 'Updated',
    ]])->assertOk()->assertJsonMissingPath('errors');
    expect($post->comments()->orderBy('id')->pluck('body')->all())->toBe(['Updated', 'Created']);
});

it('requires field opt-ins when a hidden relationship transform creates a row', function (): void {
    $post = PersistedPost::create(['title' => 'Post']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        Repeater::make('comments')->relationship()->hidden()->submittedWhenHidden()
            ->schema(static fn (): array => [
                TextInput::make('body')->submittedWhenHidden(),
                TextInput::make('position'),
            ])
            ->submitUsing(static fn (): array => [['body' => 'Created', 'position' => 42]]),
    ]));

    $this->postJson('/admin/persistence', [...persistenceEdit(loadPersistenceForm()), 'state' => ['comments' => []]])
        ->assertOk()->assertJsonMissingPath('errors');
    expect($post->comments()->sole())->body->toBe('Created')->position->toBe(0);
});

it('preserves field participation when a relationship transform supplies values', function (string $restriction, bool $optIn): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $comment = $post->comments()->create(['body' => 'Original']);
    $field = TextInput::make('body')->submittedWhenHidden($optIn)->submittedWhenDisabled($optIn);
    $children = match ($restriction) {
        'hidden' => [$field->hidden(true)],
        'disabled' => [$field->disabled(true)],
        'hidden layout' => [Section::make('Private')->hidden(true)->schema([$field])],
        'disabled layout' => [Section::make('Private')->disabled(true)->schema([$field])],
    };
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        Repeater::make('comments')->relationship('comments', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->submitUsing(static fn (array $state): array => [[...$state[0], 'body' => 'Injected'], ['public' => 'New public', 'body' => 'Injected']])
            ->schema([TextInput::make('public')->attribute('body'), ...$children]),
    ]));
    $this->postJson('/admin/persistence', [...persistenceEdit(loadPersistenceForm()), 'state' => [
        'comments' => ['existing'], 'comments.existing._record' => $comment->id, 'comments.existing.public' => 'Updated public',
    ]])->assertOk()->assertJsonMissingPath('errors');
    expect($post->comments()->orderBy('id')->pluck('body')->all())->toBe($optIn ? ['Injected', 'Injected'] : ['Updated public', 'New public']);
})->with(['hidden', 'disabled', 'hidden layout', 'disabled layout'])->with([false, true]);

it('does not revive excluded singular relationships injected by a collection transform', function (): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $withReply = $post->comments()->create(['body' => 'With reply']);
    $withoutReply = $post->comments()->create(['body' => 'Without reply']);
    $reply = $withReply->reply()->create(['body' => 'Original reply']);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        Repeater::make('comments')->relationship('comments')
            ->submitUsing(static fn (array $state): array => array_map(
                static fn (array $item): array => [...$item, 'reply' => ['body' => 'Injected']],
                [...$state, ['body' => 'Added by transform']],
            ))
            ->schema([
                TextInput::make('body'),
                Section::make('Reply')->key('reply')->statePath('reply')
                    ->relationship(
                        'reply',
                        persistence: ModelPersistence::make()->authorizeUsing(static fn (Operation $operation): bool => $operation === Operation::Read),
                        condition: static fn (): never => throw new LogicException('An excluded relationship evaluated its condition.'),
                    )
                    ->schema([TextInput::make('body')->submitted(false)]),
            ]),
    ]));
    $this->postJson('/admin/persistence', [...persistenceEdit(loadPersistenceForm()), 'state' => [
        'comments' => ['first', 'second'],
        'comments.first._record' => $withReply->id, 'comments.first.body' => 'Updated with reply',
        'comments.second._record' => $withoutReply->id, 'comments.second.body' => 'Updated without reply',
    ]])->assertOk()->assertJsonMissingPath('errors');
    expect($post->comments()->orderBy('id')->pluck('body')->all())->toBe(['Updated with reply', 'Updated without reply', 'Added by transform']);
    expect(PersistedReply::count())->toBe(1)->and($reply->fresh()->body)->toBe('Original reply');
});

it('scopes entries to authorized related data without moving the owner or reading missing intermediates', function (): void {
    $post = PersistedPost::create(['title' => 'Owner', 'notes' => ['contacts' => [['title' => 'Contact']]]]);
    $post->metadata()->create(['summary' => 'Published']);
    $allowed = true;
    $policy = ModelPersistence::make()->authorizeUsing(static function () use (&$allowed): bool {
        return $allowed;
    });
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        Section::make('Contact')->statePath('notes.contacts.0')->schema([
            TextEntry::make('title'),
            TextEntry::make('address.city')->default('Missing'),
            TextEntry::make('title')->hidden(static fn (Context $context, Entry $component): bool => $component->getState($context) === 'Contact')
                ->schema(static fn (): never => throw new RuntimeException('The hidden entry schema was evaluated')),
        ]),
        Section::make('Details')->relationship('metadata', persistence: $policy)->schema([
            TextEntry::make('summary')->tooltip(static fn (PersistedPost $parentSubject): string => $parentSubject->title),
        ]),
        TextEntry::make('title'),
    ]));

    $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.props.state', 'Contact')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.props.state', 'Missing')
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.props.state', 'Published')
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.props.tooltip', 'Owner')
        ->assertJsonPath('props.page.schema.0.schema.2.props.state', 'Owner');

    $allowed = false;
    $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertForbidden()->assertDontSee('Published');
});

it('checks relationship repeater visibility against the surrounding schema before resolving item schemas', function (): void {
    $post = PersistedPost::create(['title' => 'Post', 'notes' => ['plan' => 'Public']]);
    $post->comments()->create(['body' => 'Confidential']);
    $plan = TextEntry::make('notes.plan');
    $schema = FilamentSchema::make()->subject(['notes' => ['plan' => 'Private']])->components([
        Section::make('Details')->schema([
            Repeater::make('comments')->relationship('comments')
                ->hidden(static fn (Context $context): bool => $plan->getState($context) === 'Private' && $context->get('title') !== null)
                ->schema(static fn (): never => throw new RuntimeException('The hidden item schema was evaluated')),
        ]),
        TextInput::make('title')->live(),
    ]);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema($schema));

    $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk()->assertDontSee('Confidential');
    $this->postJson('/admin/persistence', ['component' => 'form', 'method' => 'afterStateUpdated', 'state' => ['title' => 'Draft'], 'updated' => ['title']])
        ->assertOk()->assertDontSee('Confidential');
});

it('loads hidden relationship items and their nested values before an opted-in collection fills', function (): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $comment = $post->comments()->create(['body' => 'Comment']);
    $comment->replies()->create(['body' => 'Reply']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        Repeater::make('comments')->relationship()->hidden()->submittedWhenHidden()
            ->schema(static fn (): array => [
                TextInput::make('body'),
                Repeater::make('replies')->relationship()->schema(static fn (): array => [TextInput::make('body')]),
            ])
            ->fillUsing(static function (array $state): array {
                $state[0]['body'] = strtoupper($state[0]['body'] . ' ' . $state[0]['replies'][0]['body']);

                return $state;
            }),
        TextEntry::make('summary')->state(static fn (Get $get): mixed => $get('comments.0.body')),
    ]));

    $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state', [])
        ->assertJsonPath('props.page.schema.0.schema.1.props.state', 'COMMENT REPLY');
});

it('defers field previews while loading a newly revealed relationship schema', function (): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $post->comments()->create(['body' => 'Stored']);
    $preview = TextEntry::make('/title')->default('Pending');
    $comments = Repeater::make('comments')->relationship()->hidden()->submittedWhenHidden()
        ->schema(static function (Context $context) use ($preview): array {
            expect($preview->getState($context))->toBe('Pending');

            return [TextInput::make('body')];
        });
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema(FilamentSchema::make()->fromState()->components([
        TextInput::make('title')->live(),
        Section::make('Discussion')->schema(static fn (Get $get): array => $get('title') === 'Edited' ? [$comments] : []),
        TextEntry::make('summary')->state(static fn (Get $get): mixed => $get('comments.0.body')),
    ])));

    $this->postJson('/admin/persistence', [
        'component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['title'], 'state' => ['title' => 'Edited'],
    ])->assertOk()->assertJsonPath('schema.2.props.state', 'Stored');
});

it('exposes relationship item selectors only while resolving the item schema and its subject', function (): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $comment = $post->comments()->create(['body' => 'Comment']);
    $comment->replies()->create(['body' => 'Reply']);
    $details = FilamentSchema::make()->subject(static function (Context $context, array $subject): array {
        expect($context->getItemKey())->toBeNull()->and($context->getItemIndex())->toBeNull();

        return $subject;
    })->components([TextEntry::make('name')]);
    $item = FilamentSchema::make()->subject(static function (Context $context, PersistedComment $subject): array {
        expect($context->getItemKey())->toBe('0')->and($context->getItemIndex())->toBe(0);

        return ['name' => $subject->body];
    })->components([
        Section::make('Details')->schema($details),
        Repeater::make('replies')->relationship()
            ->hidden(static fn (Context $context): bool => $context->getItemKey() === null && $context->getItemIndex() === null)
            ->schema(static fn (): never => throw new RuntimeException('The hidden reply schema was evaluated')),
    ]);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        Repeater::make('comments')->relationship()->schema($item),
    ]));

    $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.schema.0.schema.0.props.state', 'Comment');
});

it('keeps related records and owners in policies when schemas bind arrays during loading, saving and removal', function (): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $comment = $post->comments()->create(['body' => 'Comment']);
    $reply = $comment->replies()->create(['body' => 'Reply']);
    $body = TextEntry::make('body');
    $comments = ModelPersistence::make()->authorizeUsing(static fn (Context $context, PersistedPost $parentSubject): bool => $parentSubject->is($post) && $body->getState($context) === 'Comment');
    $replies = ModelPersistence::make()->authorizeUsing(static fn (Context $context, PersistedComment $parentSubject): bool => $parentSubject->is($comment) && in_array($body->getState($context), ['Reply', 'Updated'], true));
    $schema = FilamentSchema::make()->subject(['body' => 'Outer'])->components([
        Repeater::make('comments')->relationship('comments', persistence: $comments)->schema(FilamentSchema::make()->subject(['body' => 'Inner'])->components([
            Repeater::make('replies')->relationship('replies', persistence: $replies)->schema([TextInput::make('body')]),
        ])),
    ]);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema($schema));

    $form = loadPersistenceForm();
    $saved = $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [
        ...$form['state'], 'comments.0.replies.0.body' => 'Updated',
    ]])->assertOk()->assertJsonStructure(['submitted']);
    expect($reply->fresh()->body)->toBe('Updated');
    $this->postJson('/admin/persistence', [...persistenceEdit($saved->json('submitted')), 'state' => ['comments' => []]])
        ->assertOk()->assertJsonStructure(['submitted']);
    expect(PersistedReply::count())->toBe(0);
});

it('reads nested related models once without mapping display rows into persistence', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $comment = $post->comments()->create(['body' => 'Comment']);
    $comment->replies()->create(['body' => 'Reply']);
    $schemas = 0;
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('title'),
        RepeatableEntry::make('comments')->schema(static function (PersistedComment $subject, PersistedPost $parentSubject) use (&$schemas): array {
            $schemas++;
            expect($subject->post_id)->toBe($parentSubject->id);

            return [
                TextEntry::make('body'),
                RepeatableEntry::make('replies')->schema([
                    TextEntry::make('body')->tooltip(static fn (PersistedComment $parentSubject): string => $parentSubject->body),
                ]),
            ];
        }),
    ]));
    expect($schemas)->toBe(0);

    DB::enableQueryLog();
    $page = $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state', ['title' => 'Original'])
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.schema.0.props.state', 'Comment')
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.schema.1.schema.0.schema.0.props.state', 'Reply')
        ->assertJsonPath('props.page.schema.0.schema.1.schema.0.schema.1.schema.0.schema.0.props.tooltip', 'Comment');
    expect($schemas)->toBe(1)->and(DB::getQueryLog())->toHaveCount(2);

    $this->postJson('/admin/persistence', [...persistenceEdit($page->json('props.page.schema.0.props')), 'state' => [
        'title' => 'Changed', 'comments' => [],
    ]])->assertOk()->assertJsonStructure(['submitted']);
    expect($post->fresh()->title)->toBe('Changed')->and($comment->fresh()->body)->toBe('Comment');
});

it('reads entries from each related subject and its immediate parent, not the editable item state', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $first = $post->comments()->create(['body' => 'First']);
    $second = $post->comments()->create(['body' => 'Second']);

    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        Repeater::make('comments')->relationship('comments')->schema([
            TextInput::make('body')->live(),
            TextEntry::make('body')->tooltip(static fn (string $state, PersistedPost $parentSubject): string => $parentSubject->title . ': ' . $state),
            TextEntry::make('summary')
                ->subject(static fn (PersistedComment $subject): object => (object) ['summary' => strtoupper($subject->body)])
                ->state(static fn (stdClass $subject, PersistedComment $parentSubject): string => $parentSubject->body . ': ' . $subject->summary),
            Section::make('Preview')->schema(FilamentSchema::make()->fromState()->components([
                TextEntry::make('_record')->default('Unknown')->tooltip(static fn (string $state): string => $state),
                TextEntry::make('body'),
            ])),
        ]),
    ]));

    $this->postJson('/admin/persistence', ['component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['comments.a.body'], 'state' => [
        'comments' => ['a', 'b'],
        'comments.a._record' => $second->id, 'comments.a.body' => 'Edited',
        'comments.b._record' => $first->id, 'comments.b.body' => 'Draft',
    ]])->assertOk()
        ->assertJsonPath('schema.0.schema.0.schema.1.props.tooltip', 'Original: Second')
        ->assertJsonPath('schema.0.schema.0.schema.2.props.state', 'Second: SECOND')
        ->assertJsonPath('schema.0.schema.0.schema.3.schema.0.props.tooltip', 'Unknown')
        ->assertJsonMissingPath('schema.0.schema.0.schema.3.schema.0.expressions')
        ->assertJsonPath('schema.0.schema.0.schema.3.schema.1.props.state', 'Edited')
        ->assertJsonPath('schema.0.schema.1.schema.1.props.tooltip', 'Original: First')
        ->assertJsonPath('schema.0.schema.1.schema.2.props.state', 'First: FIRST');
});

it('provides authorized related scopes to callbacks and rejects foreign selectors before exposing records', function (): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $comment = $post->comments()->create(['body' => 'Owned']);
    $other = PersistedPost::create(['title' => 'Other']);
    $foreign = $other->comments()->create(['body' => 'Secret']);
    $seen = [];
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title'),
        Repeater::make('comments')->relationship('comments', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true))->schema([
            TextInput::make('body')->label(static function (?PersistedComment $subject, PersistedPost $parentSubject) use (&$seen, $post): string {
                expect($parentSubject->is($post))->toBeTrue();
                $seen[] = $subject?->body;

                return 'Comment';
            }),
        ]),
    ]));
    $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk();
    expect($seen)->toContain('Owned')->not->toContain('Secret');
    $this->postJson('/admin/persistence', ['component' => 'form', 'method' => 'afterStateUpdated', 'state' => [
        'title' => 'Post', 'comments' => ['a'], 'comments.a._record' => $foreign->id, 'comments.a.body' => 'Forged',
    ]])->assertNotFound();
    expect($seen)->not->toContain('Secret');
    $this->postJson('/admin/persistence', ['component' => 'form.comments', 'method' => 'clone', 'arguments' => ['item' => 'a'], 'state' => [
        'title' => 'Post', 'comments' => ['a'], 'comments.a._record' => $comment->id, 'comments.a.body' => 'Owned',
    ]])->assertForbidden();
});

it('rejects relationships nested inside collections stored as attributes', function (bool $dynamic): void {
    $children = [Repeater::make('comments')->relationship('comments', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
        ->schema([TextInput::make('body')])];
    $form = Form::make('form')->subject(PersistedPost::class)->persistence(postMapping())->schema([
        Repeater::make('groups')->fillUsing(static fn (): array => [[]])->schema([
            Section::make('Group')->schema($dynamic ? static fn (): array => $children : $children),
        ]),
    ]);
    expect(function () use ($form): void {
        registerPersistenceForm($form);
        $this->withoutExceptionHandling()->get('/admin/persistence', ['X-Inertia' => 'true']);
    })->toThrow(LogicException::class, 'A relationship cannot be nested inside a collection stored as an attribute.');
})->with([false, true]);

it('rejects fields that save relationships inside collections stored as attributes', function (): void {
    $form = Form::make('form')->subject(PersistedPost::class)->persistence(postMapping())->schema([
        Repeater::make('groups')->fillUsing(static fn (): array => [[]])->schema([
            TextInput::make('summary')->saveRelationshipsUsing(static function (): void {}),
        ]),
    ]);
    expect(function () use ($form): void {
        registerPersistenceForm($form);
        $this->withoutExceptionHandling()->get('/admin/persistence', ['X-Inertia' => 'true']);
    })->toThrow(LogicException::class, 'A field that saves relationships cannot be nested inside a collection stored as an attribute.');
});

it('creates and refills an independent native root using only mapped attributes and server values', function (): void {
    registerPersistenceForm(persistenceForm(postMapping()->value('owner', 'server')));
    $this->postJson('/admin/persistence', [
        'component' => 'form', 'method' => 'submit',
        'state' => ['headline' => 'Created', 'owner' => 'forged', 'untouched' => 'forged', 'id' => 999],
    ])->assertOk()->assertJsonPath('submitted.state.headline', 'Created')->assertJsonPath('submitted.state.owner', 'server');
    expect(PersistedPost::sole()->only(['title', 'owner', 'untouched']))->toBe(['title' => 'Created', 'owner' => 'server', 'untouched' => 'kept']);
});

it('replaces only the insert of a new root with `createUsing()`', function (): void {
    $existing = PersistedPost::create(['title' => 'Taken', 'owner' => 'earlier']);
    $created = [];
    $mapping = postMapping()->value('owner', 'server')
        ->createUsing(static function (PersistedPost $subject): PersistedPost {
            expect($subject->exists)->toBeFalse()->and($subject->owner)->toBe('server');

            return PersistedPost::query()->firstOrCreate(['title' => $subject->title], $subject->getAttributes());
        })
        ->afterCreate(static function (PersistedPost $subject) use (&$created): void {
            $created[] = $subject->getKey();
        });
    registerPersistenceForm(persistenceForm($mapping));
    $submit = fn (string $headline) => $this->postJson('/admin/persistence', ['component' => 'form', 'method' => 'submit', 'state' => ['headline' => $headline]])->assertOk();
    $submit('Taken');
    $submit('Fresh');
    $fresh = PersistedPost::query()->where('title', 'Fresh')->sole();
    expect(PersistedPost::query()->count())->toBe(2)
        ->and($existing->fresh()->owner)->toBe('earlier')
        ->and($fresh->owner)->toBe('server')
        ->and($created)->toBe([$existing->getKey(), $fresh->getKey()]);
    expect(fn () => postMapping()->createUsing(static fn (PersistedPost $subject): PersistedPost => $subject)->validate(related: true))
        ->toThrow(LogicException::class, 'Related persistence cannot configure a createUsing() hook.');
});

it('updates only its root and owned rows while preserving selectors independently of browser keys', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $other = PersistedPost::create(['title' => 'Other']);
    $first = $post->comments()->create(['body' => 'First']);
    $removed = $post->comments()->create(['body' => 'Remove']);
    $removed->replies()->create(['body' => 'Remove descendant']);
    $post->metadata()->create(['summary' => 'Old']);
    $operations = [];
    $child = ModelPersistence::make()
        ->authorizeUsing(static function (Operation $operation, ?PersistedComment $subject, PersistedPost $parentSubject) use (&$operations, $post): bool {
            expect($parentSubject->is($post))->toBeTrue();
            $operations[] = [$operation, $subject?->getKey()];

            return true;
        });
    registerPersistenceForm(persistenceForm(postMapping(), $child, ModelPersistence::make()->authorizeUsing(static fn (): bool => true), subject: static fn (): PersistedPost => $post->fresh()));
    $loaded = loadPersistenceForm();
    expect($loaded['state']['comments.0._record'])->toBe($first->id);
    $this->postJson('/admin/persistence', [
        ...persistenceEdit($loaded), 'state' => [
            'headline' => 'Edited', 'metadata.summary' => 'Updated', 'comments' => ['new', 'retained'],
            'comments.new.body' => 'New', 'comments.retained._record' => (string) $first->id, 'comments.retained.body' => 'Changed',
        ],
    ])->assertOk()->assertJsonPath('submitted.state.headline', 'Edited')->assertJsonPath('submitted.state.comments', ['0', '1']);
    expect($post->fresh()->title)->toBe('Edited')
        ->and($other->fresh()->title)->toBe('Other')
        ->and($post->comments()->orderBy('id')->pluck('body')->all())->toBe(['Changed', 'New'])
        ->and($post->metadata()->sole()->summary)->toBe('Updated')
        ->and(PersistedReply::count())->toBe(0)
        ->and($operations)->toContain([Operation::Create, null], [Operation::Update, $first->id], [Operation::Delete, $removed->id]);
});

it('uses the `relationship()` condition to skip creation, create, update and delete an owned singular record', function (string $configuration): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $condition = match ($configuration) {
        'callback' => static fn (Get $get, ?PersistedMetadata $subject, PersistedPost $parentSubject): bool => $get('mode') === 'keep' && $parentSubject->id === $post->id && ($subject === null || $subject->post_id === $post->id),
        'expression' => Expression::state('mode')->is('keep'),
        default => false,
    };
    $section = Section::make('Metadata')->statePath('metadata')
        ->relationship('metadata', condition: static fn (): never => throw new LogicException('Replaced callback ran.'))
        ->relationship('metadata', condition: $condition)
        ->schema([TextInput::make('summary')->submitUsing(static fn (string $state): string => strtoupper($state))]);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title')->required(),
        TextInput::make('mode')->submitted(false),
        $section,
    ]));
    $submit = fn (array $form, string $mode, string $summary): array => $this->postJson('/admin/persistence', [
        ...persistenceEdit($form), 'state' => ['title' => 'Changed', 'mode' => $mode, 'metadata.summary' => $summary],
    ])->assertOk()->assertJsonMissingPath('errors')->json('submitted');

    $saved = $submit(loadPersistenceForm(), 'remove', 'Ignored');
    expect(PersistedMetadata::count())->toBe(0)->and($post->fresh()->title)->toBe('Changed');

    if ($configuration === 'fixed') {
        $section->relationship('metadata');
    }
    $saved = $submit($saved, 'keep', 'First summary');
    $metadata = $post->metadata()->sole();
    expect($metadata->summary)->toBe('FIRST SUMMARY');
    $submit($saved, 'keep', 'Updated summary');
    expect(PersistedMetadata::count())->toBe(1)->and($metadata->fresh()->summary)->toBe('UPDATED SUMMARY');

    if ($configuration === 'fixed') {
        $section->relationship('metadata', condition: false);
    }
    $loaded = loadPersistenceForm();
    expect($loaded['state']['metadata.summary'])->toBe('UPDATED SUMMARY');
    $submit($loaded, 'remove', 'Delete this row');
    expect(PersistedMetadata::count())->toBe(0)->and(PersistedPost::count())->toBe(1);
})->with(['fixed', 'callback', 'expression']);

it('replaces the complete `relationship()` configuration including omitted defaults without evaluating replaced callbacks', function (): void {
    $section = Section::make('Metadata')
        ->relationship(
            'metadata',
            persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => false),
            condition: static fn (): never => throw new LogicException('Replaced condition ran.'),
        )
        ->relationship('metadata')
        ->schema([TextInput::make('summary')]);
    registerPersistenceForm(Form::make('form')->subject(PersistedPost::class)->persistence(postMapping())->schema([
        TextInput::make('title'),
        $section,
    ]));

    $this->postJson('/admin/persistence', ['component' => 'form', 'method' => 'submit', 'state' => [
        'title' => 'Created', 'metadata.summary' => 'Created after reset',
    ]])->assertOk()->assertJsonMissingPath('errors');
    expect(PersistedPost::sole()->metadata()->sole()->summary)->toBe('Created after reset');
});

it('evaluates a new root relationship condition before saving its parent and authorizes writes with the saved parent', function (): void {
    registerPersistenceForm(Form::make('form')->subject(PersistedPost::class)->persistence(postMapping())->schema([
        TextInput::make('title')->required(),
        Section::make('Metadata')->statePath('metadata')
            ->relationship(
                'metadata',
                persistence: ModelPersistence::make()
                    ->authorizeUsing(static fn (PersistedPost $parentSubject): bool => $parentSubject->exists),
                condition: static fn (?PersistedPost $parentSubject): bool => $parentSubject === null,
            )
            ->schema([TextInput::make('summary')]),
    ]));
    $this->postJson('/admin/persistence', ['component' => 'form', 'method' => 'submit', 'state' => [
        'title' => 'New post', 'metadata.summary' => 'New metadata',
    ]])->assertOk()->assertJsonMissingPath('errors');
    expect(PersistedMetadata::sole()->only(['post_id', 'summary']))->toBe(['post_id' => PersistedPost::sole()->id, 'summary' => 'New metadata']);
});

it('keeps excluded singular relationships unchanged and validates before applying their condition', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $metadata = $post->metadata()->create(['summary' => 'Original summary']);
    $summary = TextInput::make('summary')->required()->submitted(false);
    $section = Section::make('Metadata')->statePath('metadata')
        ->relationship(
            'metadata',
            persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true),
            condition: static fn (): never => throw new LogicException('An excluded relationship evaluated its condition.'),
        )
        ->schema([$summary]);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title')->required(), $section,
    ]));
    $loaded = loadPersistenceForm();
    expect($loaded['state']['metadata.summary'])->toBe('Original summary');
    $saved = $this->postJson('/admin/persistence', [...persistenceEdit($loaded), 'state' => [
        'title' => 'Changed', 'metadata.summary' => 'Do not submit',
    ]])->assertOk()->assertJsonMissingPath('errors');
    expect($metadata->fresh()->summary)->toBe('Original summary')->and($post->fresh()->title)->toBe('Changed');
    $summary->submitted(true);
    $section->relationship('metadata', condition: false);
    $errors = $this->postJson('/admin/persistence', [...persistenceEdit($saved->json('submitted')), 'state' => [
        'title' => 'Must roll back', 'metadata.summary' => '',
    ]])->assertOk()->json('errors');
    expect($errors)->toHaveKey('metadata.summary');
    expect($metadata->fresh()->summary)->toBe('Original summary')->and($post->fresh()->title)->toBe('Changed');
});

it('authorizes conditional singular deletion and rolls back earlier root and sibling writes on denial', function (bool $gate): void {
    Gate::define('remove-metadata', static fn (?object $user): bool => false);
    $post = PersistedPost::create(['title' => 'Original']);
    $metadata = $post->metadata()->create(['summary' => 'Protected summary']);
    $comment = $post->comments()->create(['body' => 'Original comment']);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title')->required(),
        Repeater::make('comments')->relationship('comments', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->schema([TextInput::make('body')]),
        Section::make('Metadata')->statePath('metadata')
            ->relationship('metadata', persistence: ModelPersistence::make()->authorizeUsing(static fn (Operation $operation): bool => $operation !== Operation::Delete || ($gate && Gate::authorize('remove-metadata')->allowed())), condition: false)
            ->schema([TextInput::make('summary')]),
    ]));
    $this->postJson('/admin/persistence', [...persistenceEdit(loadPersistenceForm()), 'state' => [
        'title' => 'Must roll back', 'comments' => ['a'], 'comments.a._record' => $comment->id, 'comments.a.body' => 'Must roll back', 'metadata.summary' => '',
    ]])->assertForbidden()->assertHeader('X-Filament-Edit-Refusal', 'operation');
    expect($post->fresh()->title)->toBe('Original')->and($comment->fresh()->body)->toBe('Original comment')
        ->and($metadata->fresh()->summary)->toBe('Protected summary');
})->with([false, true]);

it('rolls back the complete mapped tree on descendant denial or forged selectors', function (string $failure): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $comment = $post->comments()->create(['body' => 'Original child']);
    $reply = $comment->replies()->create(['body' => 'Protected descendant']);
    $other = PersistedPost::create(['title' => 'Other']);
    $foreign = $other->comments()->create(['body' => 'Foreign']);
    registerPersistenceForm(persistenceForm(
        postMapping(),
        ModelPersistence::make()->authorizeUsing(static fn (): bool => true),
        replies: ModelPersistence::make()->authorizeUsing(static fn (Operation $operation): bool => $operation !== Operation::Delete),
        subject: static fn (): PersistedPost => $post->fresh(),
    ));
    $state = ['headline' => 'Must roll back', 'comments' => []];

    if ($failure === 'foreign') {
        $state = [...$state, 'comments' => ['a'], 'comments.a._record' => $foreign->id, 'comments.a.body' => 'Forged'];
    } elseif ($failure === 'duplicate') {
        $state = [...$state, 'comments' => ['a', 'b'], 'comments.a._record' => $comment->id, 'comments.a.body' => 'One',
            'comments.a.replies' => ['r'], 'comments.a.replies.r._record' => $reply->id, 'comments.a.replies.r.body' => 'Protected descendant',
            'comments.b._record' => $comment->id, 'comments.b.body' => 'Two'];
    }
    $this->postJson('/admin/persistence', [...persistenceEdit(loadPersistenceForm()), 'state' => $state])
        ->assertStatus(match ($failure) {
            'foreign' => 404, 'duplicate' => 200, default => 403,
        });
    expect($post->fresh()->title)->toBe('Original')->and($comment->fresh()->body)->toBe('Original child')
        ->and($foreign->fresh()->body)->toBe('Foreign')->and(PersistedReply::count())->toBe(1);
})->with(['descendant', 'foreign', 'duplicate']);

it('reconstructs omitted rows from transformed attributes and defaults before authorizing descendant deletion', function (bool $allowed, bool $native, bool $changed = false): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $kept = $post->comments()->create(['body' => 'Keep']);
    $removed = $post->comments()->create(['body' => 'THREADED']);
    $reply = $removed->replies()->create(['body' => 'Owned reply']);
    $deletions = [];
    $replies = ModelPersistence::make()->authorizeUsing(static function (Operation $operation, PersistedReply $subject) use (&$deletions, $allowed): bool {
        if ($operation === Operation::Delete) {
            $deletions[] = $subject->getKey();

            return $allowed;
        }

        return true;
    });
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title'),
        Repeater::make('comments')->relationship('comments', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true))->schema(static function (Context $context) use ($native, $replies): array {
            expect($context->getSubjectType())->toBe(PersistedComment::class);
            expect($context->getItemKey())->not->toBeNull();
            $threaded = $context->getItemIndex() === 1 && $context->getString('kind') === 'threaded';

            return [
                TextInput::make('body')->belowContent(static fn (?string $state, ?PersistedComment $subject): ?Repeater => $threaded && $state === $subject?->body
                    ? Repeater::make('replies')->relationship('replies', persistence: $replies)->schema([TextInput::make('body')])
                    : null),
                TextInput::make('kind')->attribute($native ? 'body' : null)->default('THREADED')->fillUsing(static fn (string $state): string => strtolower($state))->submitted(false),
            ];
        }),
    ]));
    $loaded = loadPersistenceForm();
    expect($loaded['state']['comments.1.replies.0.body'])->toBe('Owned reply');

    if (! $changed) {
        $this->postJson('/admin/persistence', [...persistenceEdit($loaded), 'state' => $loaded['state']])->assertOk()->assertJsonStructure(['submitted']);
    }

    if ($changed) {
        $reply->update(['body' => 'Changed reply']);
    }
    $response = $this->postJson('/admin/persistence', [...persistenceEdit($loaded), 'state' => [
        'title' => 'Changed', 'comments' => ['kept'], 'comments.kept._record' => $kept->id, 'comments.kept.body' => 'Updated',
    ]])->assertStatus($allowed ? 200 : 403);

    if ($changed) {
        $response->assertJsonPath('conflict.reason', 'structure');
        expect($deletions)->toBe([])->and($removed->fresh())->not->toBeNull()->and($reply->fresh()->body)->toBe('Changed reply');

        return;
    }
    expect($deletions)->toBe([$reply->id])
        ->and($post->fresh()->title)->toBe($allowed ? 'Changed' : 'Post')
        ->and($kept->fresh()->body)->toBe($allowed ? 'Updated' : 'Keep')
        ->and($removed->fresh() === null)->toBe($allowed)
        ->and($reply->fresh() === null)->toBe($allowed);
})->with([[true, false], [false, false], [true, true], [false, true], [true, false, true], [true, true, true]]);

it("gives a removed row's subject-bound section its own subject before authorizing descendant deletion", function (bool $foreignKeys): void {
    DB::statement('PRAGMA foreign_keys = ' . ($foreignKeys ? 'ON' : 'OFF'));
    $post = PersistedPost::create(['title' => 'Post']);
    $comment = $post->comments()->create(['body' => 'First']);
    $reply = $comment->replies()->create(['body' => 'Reply']);
    $bound = new PersistedPost(['title' => 'Bound']);
    $deletions = [];
    $allowed = false;
    $replies = ModelPersistence::make()->authorizeUsing(static function (Operation $operation, PersistedReply $subject) use (&$deletions, &$allowed): bool {
        if ($operation === Operation::Delete) {
            $deletions[] = $subject->getKey();
        }

        return $operation !== Operation::Delete || $allowed;
    });
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        TextInput::make('title'),
        Repeater::make('comments')->relationship('comments', persistence: ModelPersistence::make()->authorizeUsing(static fn (): bool => true))->schema([
            TextInput::make('body'),
            // The replies exist only when the section's callback sees the section's own subject.
            Section::make('Replies')->subject($bound)->hidden()->afterHeader(static fn (Context $context): array => $context->getSubject() === $bound ? [
                Repeater::make('replies')->relationship('replies', persistence: $replies)->schema([TextInput::make('body')]),
            ] : []),
        ]),
    ]));

    $clear = ['title' => 'Changed', 'comments' => []];
    $this->postJson('/admin/persistence', [...persistenceEdit(loadPersistenceForm()), 'state' => $clear])->assertForbidden();

    expect($deletions)->toBe([$reply->id])
        ->and($post->fresh()->title)->toBe('Post')
        ->and($comment->fresh())->not->toBeNull()
        ->and($reply->fresh())->not->toBeNull();

    $allowed = true;
    $loaded = loadPersistenceForm();
    expect($loaded['state'])->not->toHaveKey('comments.0.afterHeader.replies');
    $reply->update(['body' => 'Concurrent edit']);
    $this->postJson('/admin/persistence', [...persistenceEdit($loaded), 'state' => $clear])
        ->assertOk()->assertJsonPath('conflict.reason', 'structure')->assertJsonMissingPath('submitted');
    expect($deletions)->toBe([$reply->id])
        ->and($post->fresh()->title)->toBe('Post')
        ->and($comment->fresh())->not->toBeNull()
        ->and($reply->fresh()->body)->toBe('Concurrent edit');

    $this->postJson('/admin/persistence', [...persistenceEdit(loadPersistenceForm()), 'state' => $clear])
        ->assertOk()->assertJsonStructure(['submitted']);
    expect($deletions)->toBe([$reply->id, $reply->id])
        ->and($post->fresh()->title)->toBe('Changed')
        ->and($comment->fresh())->toBeNull()
        ->and($reply->fresh())->toBeNull();
})->with(['without foreign keys' => [false], 'with restricting foreign keys' => [true]]);

it('reports a failed read after creation without returning form state or implying the write failed', function (): void {
    Exceptions::fake();
    registerPersistenceForm(Form::make('form')->subject(PersistedPost::class)
        ->persistence(ModelPersistence::make()->authorizeUsing(static fn (Operation $operation): bool => $operation === Operation::Create))
        ->schema([TextInput::make('title')->default('Private title')]));

    $this->postJson('/admin/persistence', ['component' => 'form', 'method' => 'submit'])
        ->assertOk()->assertExactJson(['result' => null, 'savedWithoutReload' => true]);
    expect(PersistedPost::sole()->title)->toBe('Private title');
    Exceptions::assertReported(static fn (RuntimeException $exception): bool => $exception->getPrevious() instanceof HttpException && $exception->getPrevious()->getStatusCode() === 403);
});

it('reports a successful insert even when encoding the submitted form fails', function (bool $surface): void {
    Exceptions::fake();
    $form = Form::make('form')->subject(PersistedPost::class)->persistence(postMapping())->schema([
        TextInput::make('title'),
        Text::make(static fn (?PersistedPost $subject): string => substr($subject?->title ?? '', 0, 1)),
    ]);
    registerPersistenceForm($surface ? Form::make('owner')->schema([Action::make('create')->modal(Modal::make()->schema([$form]))]) : $form);

    $submit = ['component' => 'form', 'method' => 'submit', 'state' => ['title' => 'Émile'], 'arguments' => (object) []];
    $saved = ['result' => null, 'savedWithoutReload' => true];
    $this->postJson('/admin/persistence', $surface ? [
        'component' => 'owner.create', 'method' => 'surface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => $submit],
    ] : $submit)->assertOk()->assertExactJson($surface ? ['result' => $saved] : $saved);
    expect(PersistedPost::sole()->title)->toBe('Émile');
    Exceptions::assertReported(static fn (RuntimeException $exception): bool => $exception->getPrevious() instanceof InvalidArgumentException);
})->with(['page' => false, 'surface' => true]);

it('reports a committed insert when a `ShouldHandleEventsAfterCommit` observer throws without an `afterSave()` hook', function (bool $validation, bool $nested): void {
    Exceptions::fake();
    $exception = $validation ? ValidationException::withMessages(['title' => 'Too late.']) : new RuntimeException('Observer failed.');
    app()->instance(FailingPostObserver::class, new FailingPostObserver($exception));
    PersistedPost::observe(FailingPostObserver::class);

    try {
        $mapping = postMapping();

        if ($nested) {
            $mapping->saveUsing(static function (array $data): PersistedPost {
                $post = new PersistedPost($data);
                $post->saveOrFail();

                return $post;
            });
        }

        registerPersistenceForm(Form::make('form')->subject(PersistedPost::class)->persistence($mapping)->schema([TextInput::make('title')]));
        $response = $this->postJson('/admin/persistence', ['component' => 'form', 'method' => 'submit', 'state' => ['title' => 'Saved']]);
        expect(PersistedPost::sole()->title)->toBe('Saved');
        $response->assertOk()->assertExactJson(['result' => null, 'savedWithoutReload' => true]);
        Exceptions::assertReported(static fn (AfterSaveException $reported): bool => $reported->getPrevious() === $exception);
    } finally {
        PersistedPost::flushEventListeners();
    }
})->with([false, true])->with(['default save' => false, '`saveOrFail()`' => true]);

it('distinguishes exceptions in `afterSave()` from rolled-back `saveUsing()` writes', function (bool $validation, bool $afterCommit): void {
    Exceptions::fake();
    $exception = $validation ? ValidationException::withMessages(['title' => 'Taken.']) : new RuntimeException('Private details');
    $mapping = postMapping()->saveUsing(static function (array $data) use ($exception, $afterCommit): PersistedPost {
        $post = PersistedPost::create($data);

        return $afterCommit ? $post : throw $exception;
    })->afterSave(static fn (): never => throw $exception);
    registerPersistenceForm(Form::make('form')->subject(PersistedPost::class)->persistence($mapping)->schema([TextInput::make('title')]));

    $response = $this->postJson('/admin/persistence', ['component' => 'form', 'method' => 'submit', 'state' => ['title' => 'Saved']]);

    if ($afterCommit) {
        expect(PersistedPost::sole()->title)->toBe('Saved');
        $response->assertOk()->assertExactJson(['result' => null, 'savedWithoutReload' => true]);
        Exceptions::assertReported(static fn (AfterSaveException $reported): bool => $reported->getPrevious() === $exception);
    } else {
        expect(PersistedPost::count())->toBe(0);
        $validation ? $response->assertOk()->assertExactJson(['result' => null, 'errors' => ['title' => 'Taken.']]) : $response->assertServerError();
    }
})->with([false, true])->with([false, true]);

it('rolls back `moveFiles()` with the record but keeps the file when `afterSave()` fails', function (): void {
    Exceptions::fake();
    $disk = Storage::fake('local');
    $upload = Upload::make('documents')->scopeUsing(static fn (): string => 'member')->acceptedFileTypes(['text/plain'])->directory('uploads');
    $mapping = postMapping()->saveUsing(static function (array $data): PersistedPost {
        $post = PersistedPost::create($data);

        if ($post->title === 'Taken') {
            throw ValidationException::withMessages(['title' => 'Taken.']);
        }

        return $post;
    })->afterSave(static fn (): never => throw new RuntimeException('Late failure.'));
    registerPersistenceForm(Form::make('form')->subject(PersistedPost::class)->persistence($mapping)->schema([
        TextInput::make('title'),
        FileUpload::make('notes')->multiple()->upload($upload)->moveFiles(),
    ]));
    $reference = $this->post('/admin/persistence', [
        'component' => 'form.notes', 'file' => UploadedFile::fake()->createWithContent('notes.txt', 'Meeting notes'),
    ], ['Accept' => 'application/json', 'Content-Type' => 'multipart/form-data; boundary=files', 'X-Filament-Upload' => 'upload'])->assertCreated()->json('reference');
    $submit = fn (string $title) => $this->postJson('/admin/persistence', [
        'component' => 'form', 'method' => 'submit', 'state' => ['title' => $title, 'notes' => [$reference]],
    ])->assertOk();

    $submit('Taken')->assertJsonPath('errors.title', 'Taken.');
    expect(PersistedPost::count())->toBe(0);
    $disk->assertDirectoryEmpty('uploads');
    $submit('Available')->assertJsonPath('savedWithoutReload', true);
    expect($disk->get(PersistedPost::sole()->notes[0]))->toBe('Meeting notes');
    $disk->assertDirectoryEmpty('filament-uploads');
});

it('preserves the original `afterSave()` failure when the application commits its own transaction', function (): void {
    $exception = ValidationException::withMessages(['title' => 'Late failure.']);
    registerPersistenceForm(Form::make('form')->subject(PersistedPost::class)
        ->persistence(postMapping()->afterSave(static fn (): never => throw $exception))
        ->schema([TextInput::make('title')]));

    DB::beginTransaction();
    $this->postJson('/admin/persistence', ['component' => 'form', 'method' => 'submit', 'state' => ['title' => 'Saved']])
        ->assertOk()->assertJsonStructure(['submitted']);
    expect(static fn () => DB::commit())->toThrow($exception);
    expect(PersistedPost::sole()->title)->toBe('Saved');
});

it('defers `afterSave()` until the outermost native commit and discards rolled-back hooks', function (): void {
    $committed = [];
    registerPersistenceForm(Form::make('form')->schema([TextInput::make('headline')->attribute('title')->required()])->subject(PersistedPost::class)
        ->persistence(postMapping()->afterSave(static function (PersistedPost $subject) use (&$committed): void {
            $committed[] = $subject->title;
        })));
    DB::beginTransaction();
    $this->postJson('/admin/persistence', ['component' => 'form', 'method' => 'submit', 'state' => ['headline' => 'Rollback']])->assertOk();
    expect($committed)->toBe([]);
    DB::rollBack();
    expect(PersistedPost::count())->toBe(0)->and($committed)->toBe([]);
    DB::beginTransaction();
    $this->postJson('/admin/persistence', ['component' => 'form', 'method' => 'submit', 'state' => ['headline' => 'Committed']])->assertOk();
    expect($committed)->toBe([]);
    DB::commit();
    expect($committed)->toBe(['Committed']);
});

it('rolls back earlier writes when a native child event cancels saving or deleting and permits a corrected retry', function (string $event): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $kept = $post->comments()->create(['body' => 'Keep']);
    $removed = $post->comments()->create(['body' => 'Remove']);
    $committed = [];
    $cancelled = true;
    PersistedComment::{$event}(static function (PersistedComment $subject) use (&$cancelled, $event, $removed): bool {
        return ! $cancelled || ($event === 'saving' ? $subject->body !== 'Reject' : $subject->id !== $removed->id);
    });
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping()
        ->afterSave(static function (PersistedPost $subject) use (&$committed): void {
            $committed[] = $subject->title;
        }))->schema([
            TextInput::make('title'),
            Repeater::make('comments')->relationship()->schema([TextInput::make('body')]),
        ]));
    $state = ['title' => 'Changed', 'comments' => ['kept'], 'comments.kept._record' => $kept->id, 'comments.kept.body' => 'Updated'];

    if ($event === 'saving') {
        $state = [...$state, 'comments' => ['kept', 'new'], 'comments.new.body' => 'Reject'];
    }

    try {
        $submit = [...persistenceEdit(loadPersistenceForm()), 'state' => $state];
        $this->postJson('/admin/persistence', $submit)->assertStatus(500);
        expect($post->fresh()->title)->toBe('Original')->and($kept->fresh()->body)->toBe('Keep')
            ->and($removed->fresh()->body)->toBe('Remove')->and(PersistedComment::count())->toBe(2)->and($committed)->toBe([]);

        $cancelled = false;
        $this->postJson('/admin/persistence', $submit)->assertOk()->assertJsonMissingPath('errors');
        expect($post->fresh()->title)->toBe('Changed')->and($kept->fresh()->body)->toBe('Updated')
            ->and($removed->fresh())->toBeNull()->and(PersistedComment::count())->toBe($event === 'saving' ? 2 : 1)->and($committed)->toBe(['Changed']);
    } finally {
        PersistedComment::flushEventListeners();
    }
})->with(['saving', 'deleting']);

it('rolls back a native database failure after earlier writes without running `afterSave()`', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $comment = $post->comments()->create(['body' => 'Original child']);
    $committed = [];
    $invalid = true;
    $child = ModelPersistence::make()->value('body', static function () use (&$invalid): ?string {
        return $invalid ? null : 'Corrected';
    });
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping()
        ->afterSave(static function (PersistedPost $subject) use (&$committed): void {
            $committed[] = $subject->title;
        }))->schema([
            TextInput::make('title'),
            Repeater::make('comments')->relationship(persistence: $child)->schema([TextInput::make('body')]),
        ]));
    $state = ['title' => 'Changed', 'comments' => ['existing'], 'comments.existing._record' => $comment->id, 'comments.existing.body' => 'Input'];
    $submit = [...persistenceEdit(loadPersistenceForm()), 'state' => $state];
    $this->postJson('/admin/persistence', $submit)->assertStatus(500);
    expect($post->fresh()->title)->toBe('Original')->and($comment->fresh()->body)->toBe('Original child')->and($committed)->toBe([]);
    $invalid = false;
    $this->postJson('/admin/persistence', $submit)->assertOk()->assertJsonMissingPath('errors');
    expect($post->fresh()->title)->toBe('Changed')->and($comment->fresh()->body)->toBe('Corrected')->and($committed)->toBe(['Changed']);
});

it('resolves a reused form against its current root and rejects stale related selectors', function (): void {
    $first = PersistedPost::create(['title' => 'First']);
    $second = PersistedPost::create(['title' => 'Second']);
    $firstComment = $first->comments()->create(['body' => 'First child']);
    $secondComment = $second->comments()->create(['body' => 'Second child']);
    $selected = $first;
    $subject = static function () use (&$selected): PersistedPost {
        return $selected->fresh();
    };
    registerPersistenceForm(Form::make('form')->subject($subject)->persistence(postMapping())->schema([
        TextInput::make('title'),
        Repeater::make('comments')->relationship()->schema([TextInput::make('body')]),
    ]));
    $firstState = loadPersistenceForm()['state'];
    expect($firstState['comments.0.body'])->toBe('First child');
    $selected = $second;
    $form = loadPersistenceForm();
    expect($form['state']['comments.0.body'])->toBe('Second child');
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [...$firstState, 'title' => 'Forged']])->assertNotFound();
    expect($first->fresh()->title)->toBe('First')->and($second->fresh()->title)->toBe('Second')
        ->and($firstComment->fresh()->body)->toBe('First child')->and($secondComment->fresh()->body)->toBe('Second child');
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [...$form['state'], 'title' => 'Updated second', 'comments.0.body' => 'Updated child']])->assertOk();
    expect($second->fresh()->title)->toBe('Updated second')->and($secondComment->fresh()->body)->toBe('Updated child')
        ->and($first->fresh()->title)->toBe('First')->and($firstComment->fresh()->body)->toBe('First child');
});

it('keeps custom saves inside authorization, ownership and the native transaction', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $other = PersistedPost::create(['title' => 'Other']);
    $foreign = $other->comments()->create(['body' => 'Foreign']);
    registerPersistenceForm(persistenceForm(postMapping(), ModelPersistence::make()->authorizeUsing(static fn (): bool => true)
        ->saveUsing(static fn (): PersistedComment => $foreign), subject: $post));
    $this->postJson('/admin/persistence', [...persistenceEdit(loadPersistenceForm()), 'state' => [
        'headline' => 'Rollback', 'comments' => ['a'], 'comments.a.body' => 'Ignored',
    ]])->assertNotFound();
    expect($post->fresh()->title)->toBe('Original')->and($foreign->fresh()->body)->toBe('Foreign');
});

it('requires an explicit authorization grant for both reads and writes', function (mixed $decision): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $readsAllowed = false;
    registerPersistenceForm(persistenceForm(postMapping()
        ->authorizeUsing(static function (Operation $operation) use (&$readsAllowed, $decision): mixed {
            return $operation === Operation::Read && $readsAllowed ? true : $decision;
        }), subject: static fn (): PersistedPost => $post->fresh()));
    $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertForbidden();
    $readsAllowed = true;
    $form = loadPersistenceForm();
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => ['headline' => 'Forbidden']])->assertForbidden();
    expect($post->fresh()->title)->toBe('Original');
})->with([null, false, 1, 'yes']);

it('keeps customized default repeater operations in the owner subject while customizing in the item subject', function (): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $comment = $post->comments()->create(['body' => 'Comment']);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        Repeater::make('comments')->relationship('comments')
            ->reorderable(static fn (PersistedPost $subject, Context $context): bool => $subject->id === $post->id && $context->getItemKey() === null)
            ->moveDownAction(static fn (Action $action, PersistedComment $subject): Action => $action->label('Move ' . $subject->body))
            ->schema([TextInput::make('body')]),
    ]));
    $second = $post->comments()->create(['body' => 'Second']);
    $response = $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk();
    $state = $response->json('props.page.schema.0.props.state');
    $item = $state['comments'][0];
    $this->postJson('/admin/persistence', [
        'component' => 'form.comments.' . $item . '.@moveDownButton.button', 'method' => 'action', 'state' => $state,
    ])->assertOk()->assertJsonPath('result', true)->assertJsonPath('state.comments', array_reverse($state['comments']));
    expect($comment->fresh()->body)->toBe('Comment')->and($second->fresh()->body)->toBe('Second');
});

it('rejects a different filter behind the same repeater path', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $post->comments()->create(['body' => 'Draft']);
    $post->comments()->create(['body' => 'Published']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        TextInput::make('mode')->submitted(false),
        Section::make('Details')->schema(static function (Get $get): array {
            $body = $get('mode') === 'published' ? 'Published' : 'Draft';

            return [Repeater::make('comments')->relationship('comments', persistence: postMapping()
                ->modifyQueryUsing(static fn (HasMany $query) => $query->where('body', $body)))->schema([TextInput::make('body')])];
        }),
    ]));
    $form = loadPersistenceForm();
    expect($form['state']['comments.0.body'])->toBe('Draft');
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => ['mode' => 'published', 'comments' => []]])
        ->assertOk()->assertJsonPath('conflict.reason', 'structure');
    expect($post->comments()->orderBy('id')->pluck('body')->all())->toBe(['Draft', 'Published']);
});

it('only deletes originally matching records in filtered sibling repeaters', function (bool $reverse): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $draft = $post->comments()->create(['body' => 'Draft']);
    $post->comments()->create(['body' => 'Removed']);
    $comments = static fn (string $path, string $operator): Repeater => Repeater::make($path)
        ->relationship('comments', persistence: postMapping()->modifyQueryUsing(static fn (HasMany $query) => $query->where('body', $operator, 'Draft')))
        ->schema([TextInput::make('body')]);
    $fields = [$comments('drafts', '='), $comments('published', '!=')];
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())
        ->persistence(postMapping())->schema($reverse ? array_reverse($fields) : $fields));

    $this->postJson('/admin/persistence', [...persistenceEdit(loadPersistenceForm()), 'state' => [
        'drafts' => ['old', 'new'], 'drafts.old._record' => $draft->id,
        'drafts.old.body' => 'Moved', 'drafts.new.body' => 'New', 'published' => [],
    ]])->assertOk()->assertJsonMissingPath('errors');

    expect($post->comments()->orderBy('id')->pluck('body')->all())->toBe(['Moved', 'New'])
        ->and($draft->fresh()->body)->toBe('Moved');
})->with([false, true]);

it('runs relationship data, query and record hooks while loading and saving a repeater and a section', function (): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $first = $post->comments()->create(['body' => 'first']);
    $hidden = $post->comments()->create(['body' => 'hidden']);
    $removed = $post->comments()->create(['body' => 'removed']);
    $skipped = $post->comments()->create(['body' => 'skipped']);
    $events = [];
    $log = static function (string $event) use (&$events): Closure {
        return static function (Model $subject) use ($event, &$events): void {
            $events[] = $event . ' ' . ($subject->body ?? $subject->summary) . (DB::transactionLevel() > 0 ? ' in transaction' : '');
        };
    };
    $comments = postMapping()
        ->modifyQueryUsing(static fn (HasMany $query) => $query->where('body', '!=', 'hidden'))
        ->modifyRecordsUsing(static fn (Collection $records): Collection => $records->reverse()->reject(static fn (Model $record): bool => $record->body === 'skipped'))
        ->mutateDataBeforeFillUsing(static fn (array $data): array => [...$data, 'body' => strtoupper($data['body'])])
        ->mutateDataBeforeCreateUsing(static fn (array $data): array => [...$data, 'body' => $data['body'] . ' (new)'])
        ->mutateDataBeforeSaveUsing(static fn (array $data): array => [...$data, 'body' => $data['body'] . ' (edited)'])
        ->afterCreate($log('created'))->afterUpdate($log('updated'))->afterDelete($log('deleted'));
    $metadata = postMapping()
        ->mutateDataBeforeCreateUsing(static fn (array $data): array => [...$data, 'summary' => trim($data['summary'])])
        ->afterCreate($log('created'));
    registerPersistenceForm(persistenceForm(postMapping(), comments: $comments, metadata: $metadata, subject: static fn (): PersistedPost => $post->fresh()));

    $page = $this->get('/admin/persistence', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state', static fn (array $state): bool => $state['comments'] === ['0', '1']
            && $state['comments.0._record'] === $removed->id && $state['comments.0.body'] === 'REMOVED'
            && $state['comments.1._record'] === $first->id && $state['comments.1.body'] === 'FIRST');

    $this->postJson('/admin/persistence', [...persistenceEdit($page->json('props.page.schema.0.props')), 'state' => [
        'headline' => 'Saved', 'metadata' => true, 'metadata.summary' => ' Summary ', 'comments' => ['first', 'new'],
        'comments.first._record' => $first->id, 'comments.first.body' => 'First', 'comments.first.replies' => [],
        'comments.new.body' => 'Second', 'comments.new.replies' => [],
    ]])->assertOk()->assertJsonMissingPath('errors');

    expect($post->comments()->orderBy('id')->pluck('body')->all())->toBe(['First (edited)', 'hidden', 'skipped', 'Second (new)'])
        ->and($removed->fresh())->toBeNull()
        ->and($post->metadata()->value('summary'))->toBe('Summary')
        ->and($events)->toEqualCanonicalizing(['created Summary in transaction', 'updated First (edited) in transaction', 'created Second (new) in transaction', 'deleted removed in transaction']);
});

it('rolls back related hooks and earlier writes without calling `afterSave()`', function (string $failure): void {
    $post = PersistedPost::create(['title' => 'Original']);
    $kept = $post->comments()->create(['body' => 'Keep']);
    $post->comments()->create(['body' => 'Remove']);
    $events = [];
    $hook = static function (string $event) use (&$events, $failure): Closure {
        return static function () use (&$events, $event, $failure): void {
            $events[] = $event;
            PersistedPost::create(['title' => $event]);

            if ($event === $failure) {
                throw new RuntimeException('Hook failed.');
            }
        };
    };
    $comments = postMapping()->afterUpdate($hook('update'))->afterCreate($hook('create'))->afterDelete($hook('delete'));
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())
        ->persistence(postMapping()->afterSave($hook('save')))->schema([
            TextInput::make('title'),
            Repeater::make('comments')->relationship(persistence: $comments)->schema([TextInput::make('body')]),
        ]));

    $form = loadPersistenceForm();
    $this->withoutExceptionHandling();
    expect(fn () => $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [
        'title' => 'Changed', 'comments' => ['kept', 'new'], 'comments.kept._record' => $kept->id,
        'comments.kept.body' => 'Updated', 'comments.new.body' => 'New',
    ]]))->toThrow(RuntimeException::class, 'Hook failed.');

    expect($events)->toBe(match ($failure) {
        'update' => ['update'], 'create' => ['update', 'create'], 'delete' => ['update', 'create', 'delete'],
    })->and(PersistedPost::pluck('title')->all())->toBe(['Original'])
        ->and($post->comments()->orderBy('id')->pluck('body')->all())->toBe(['Keep', 'Remove']);
})->with(['update', 'create', 'delete']);

it('rejects query and record modifiers on a singular relationship, which would hide its record and save a second one', function (string $modifier): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $post->metadata()->create(['summary' => 'Hidden']);
    registerPersistenceForm(persistenceForm(postMapping(), metadata: postMapping()->{$modifier}(static fn (mixed $value): mixed => $value), subject: static fn (): PersistedPost => $post->fresh()));

    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/admin/persistence', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, 'A singular relationship does not support `modifyQueryUsing()` or `modifyRecordsUsing()`.');
})->with(['modifyQueryUsing', 'modifyRecordsUsing']);

it('rejects a submission that drops an item `deletable()` protects or reorders items past `reorderable(false)`', function (): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $locked = $post->comments()->create(['body' => 'locked', 'position' => 1]);
    $first = $post->comments()->create(['body' => 'first', 'position' => 2]);
    $second = $post->comments()->create(['body' => 'second', 'position' => 3]);
    registerPersistenceForm(Form::make('form')->subject(static fn (): PersistedPost => $post->fresh())->persistence(postMapping())->schema([
        Repeater::make('comments')->relationship('comments')->orderColumn('position')
            ->deletable(static fn (Get $get): bool => $get('body') !== 'locked')
            ->reorderable(false)
            ->schema([TextInput::make('body')]),
    ]));
    $form = loadPersistenceForm();
    $submit = fn (array $records) => $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => [
        'comments' => array_map(strval(...), array_keys($records)),
        ...array_merge(...array_map(static fn (int $key, PersistedComment $record): array => [
            "comments.{$key}._record" => $record->id, "comments.{$key}.body" => $record->body,
        ], array_keys($records), $records)),
    ]]);

    $submit([$first, $second])->assertOk()->assertJsonPath('errors.comments', 'The items cannot be deleted.');
    $submit([$locked, $second, $first])->assertOk()->assertJsonPath('errors.comments', 'The items cannot be reordered.');
    expect($post->comments()->orderBy('position')->pluck('body')->all())->toBe(['locked', 'first', 'second']);

    $submit([$locked, $second])->assertOk()->assertJsonMissingPath('errors');
    expect($post->comments()->orderBy('position')->pluck('body')->all())->toBe(['locked', 'second']);
});

it('checks descendants of a filtered-out row before deleting its parent', function (): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $comment = $post->comments()->create(['body' => 'Visible']);
    $hidden = $comment->replies()->create(['body' => 'Hidden']);
    $followup = $hidden->followups()->create(['comment_id' => $comment->id, 'body' => 'Original']);
    registerPersistenceForm(Form::make('form')->subject($post)->persistence(postMapping())->schema([
        Repeater::make('comments')->relationship()->schema([
            Repeater::make('replies')->relationship(persistence: postMapping()->modifyQueryUsing(static fn (HasMany $query) => $query->where('body', 'Shown')))->schema([
                Repeater::make('followups')->relationship()->schema([TextInput::make('body')]),
            ]),
        ]),
    ]));
    $form = loadPersistenceForm();
    $followup->update(['body' => 'Edited']);
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => ['comments' => []]])
        ->assertOk()->assertJsonPath('conflict.reason', 'structure');
    expect($followup->fresh()->body)->toBe('Edited');
});

it('refuses parent removal before saving when a hidden relationship withholds descendants', function (bool $singular, bool $nested): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $comment = $post->comments()->create(['body' => 'Visible']);
    $hidden = $comment->replies()->create(['body' => 'Hidden']);
    // Keep the followup out of the immediate `replies()` query.
    $other = PersistedPost::create(['title' => 'Other'])->comments()->create(['body' => 'Other']);
    $saves = 0;
    $schemas = 0;
    $mapping = postMapping()->saveUsing(static function (PersistedPost $subject) use (&$saves): PersistedPost {
        $saves++;

        return $subject;
    });
    $schema = static function () use (&$schemas): array {
        $schemas++;

        return [Repeater::make('followups')->relationship()->schema([TextInput::make('body')])];
    };
    $relationship = $singular ? Section::make('Reply')->relationship('reply') : Repeater::make('replies')->relationship();
    registerPersistenceForm(Form::make('form')->subject($post)->persistence($mapping)->schema([
        Repeater::make('comments')->relationship()->schema([
            TextInput::make('body'),
            $relationship->hidden()->schema($nested ? [Section::make('Details')->schema($schema)] : $schema),
        ]),
    ]));
    $form = loadPersistenceForm();
    expect($schemas)->toBe(0);
    $followup = $hidden->followups()->create(['comment_id' => $other->id, 'body' => 'New']);
    $this->postJson('/admin/persistence', [...persistenceEdit($form), 'state' => ['comments' => []]])
        ->assertOk()->assertJsonPath('conflict.reason', 'structure');
    expect($saves)->toBe(0)->and($schemas)->toBe(0)
        ->and($comment->fresh())->not->toBeNull()->and($hidden->fresh())->not->toBeNull()->and($followup->fresh())->not->toBeNull();
})->with([false, true])->with([false, true]);

it('only updates related records the repeater loaded, and deletes every child of a removed item', function (): void {
    $post = PersistedPost::create(['title' => 'Post']);
    $comment = $post->comments()->create(['body' => 'comment']);
    $skipped = $post->comments()->create(['body' => 'skipped']);
    $shownReply = $comment->replies()->create(['body' => 'shown']);
    $hiddenReply = $comment->replies()->create(['body' => 'hidden']);
    registerPersistenceForm(persistenceForm(
        postMapping(),
        comments: postMapping()->modifyRecordsUsing(static fn (Collection $records): Collection => $records->reject(static fn (Model $record): bool => $record->body === 'skipped')),
        replies: postMapping()->modifyQueryUsing(static fn (HasMany $query) => $query->where('body', '!=', 'hidden')),
        subject: static fn (): PersistedPost => $post->fresh(),
    ));

    $submit = persistenceEdit(loadPersistenceForm());
    $this->postJson('/admin/persistence', [...$submit, 'state' => [
        'headline' => 'Post', 'comments' => ['forged'],
        'comments.forged._record' => $skipped->id, 'comments.forged.body' => 'Overwritten', 'comments.forged.replies' => [],
    ]])->assertNotFound();
    expect($skipped->fresh()->body)->toBe('skipped')->and($comment->fresh())->not->toBeNull();

    $added = $comment->replies()->create(['body' => 'hidden']);
    $this->postJson('/admin/persistence', [...$submit, 'state' => [
        'headline' => 'Post', 'comments' => [],
    ]])->assertOk()->assertJsonPath('conflict.reason', 'structure');
    expect($added->fresh())->not->toBeNull();

    $this->postJson('/admin/persistence', [...persistenceEdit(loadPersistenceForm()), 'state' => [
        'headline' => 'Post', 'comments' => [],
    ]])->assertOk()->assertJsonStructure(['submitted']);
    expect($comment->fresh())->toBeNull()
        ->and($shownReply->fresh())->toBeNull()
        ->and($hiddenReply->fresh())->toBeNull()
        ->and($added->fresh())->toBeNull()
        ->and($skipped->fresh())->not->toBeNull();
});
