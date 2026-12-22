<?php

namespace Shared;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionApi;
use Filament\Actions\StaleRecord;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Http\JsonApi;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Modal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Auth\User as Member;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

class Project extends Model
{
    public $timestamps = false;
}

class Organization extends Model {}

class ProjectResource extends Resource
{
    protected ?string $model = Project::class;

    public function getActions(): array
    {
        return [
            ...parent::getActions(),
            Action::make('rename')->action(RenameProject::class),
        ];
    }
}

class User extends GenericUser
{
    public function __construct(
        public int $organization,
        public bool $editor,
    ) {
        parent::__construct(['id' => 10, 'memberships' => [$organization]]);
    }
}

class VerifyOrganization
{
    public function handle(Request $request, Closure $next)
    {
        $actor = $request->user() ?? abort(401);
        $organization = $request->integer('organization');
        abort_unless(in_array($organization, $actor->memberships, true), 403);
        $actor->organization = $organization;

        return $next($request);
    }
}

class ResolvePanelUser
{
    public function handle(Request $request, Closure $next)
    {
        $request->setUserResolver(static fn (): ?User => $request->is('*/guest') ? null : new User(7, true));

        return $next($request);
    }
}

class RenameProject
{
    public function __invoke(Project $project, array $data, Factory $validator, User $user): Project
    {
        if (! $user->editor) {
            throw new AuthorizationException;
        }

        $name = trim($validator->make($data, ['name' => 'required|string'])->validate()['name']);

        if (strtolower($name) === 'admin') {
            throw ValidationException::withMessages(['name' => 'Choose another name.']);
        }

        $project->name = $name;

        if (! $project->saveOrFail()) {
            throw ValidationException::withMessages(['name' => 'The project could not be renamed.']);
        }

        return $project;
    }
}

class ArchiveProject
{
    public function __invoke(Project $record): bool
    {
        return $record->name !== 'Original' && $record->delete();
    }
}

class SyncCatalogue
{
    public function __invoke(array $data, User $user): int
    {
        return $user->organization + ($data['offset'] ?? 0);
    }
}

class CompareMembers
{
    public function __invoke(Member $record, Organization $organization, Member $user): array
    {
        return [$record->getKey(), $organization->getKey(), $user->getKey()];
    }
}

class CurrentMember
{
    public function __invoke(#[CurrentUser] Member $actor): Member
    {
        return $actor;
    }
}

class AmbiguousMember
{
    public function __invoke(Member $member): Member
    {
        return $member;
    }
}

beforeEach(function (): void {
    $this->case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/shared-actions.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table projects (id integer primary key, organization integer, name text)');
    DB::table('projects')->insert(['id' => 42, 'organization' => 7, 'name' => 'Original']);
    $this->editor = new User(7, true);
    $this->projects = Resource::make(Project::class)
        ->modifyQueryUsing(static fn (Builder $query, User $user) => $query->where('organization', $user->organization))
        ->list(RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('id', 99)))
        ->authorizeRecordUsing(static fn (): bool => false)
        ->actions([
            Action::make('rename')
                ->schema([TextInput::make('name')->required()->maxLength(80)])
                ->action(RenameProject::class),
        ]);
});

it('runs the same project action over HTTP and rejects stale modal submissions', function (): void {
    $this->actingAs($this->editor);
    $rename = $this->projects->getActions()[0];
    $this->projects->authorizeRecordUsing(static fn (): bool => true)
        ->api()
        ->readIdentifierUsing(static fn (Project $record): string => $record->name)
        ->actions([
            (clone $rename)->key('private')->api()->api(false),
            (clone $rename)->key('optional')->api(),
            $rename->requiresReadIdentifier()->api(static fn (ActionApi $api) => $api
                ->input(['display_name' => 'name'])
                ->resultUsing(static fn (Project $result): array => ['name' => $result->name])),
        ]);
    $button = $this->projects->getAction('rename')->subject(static fn (): Project => Project::findOrFail(42));
    Panel::make('studio')->resources([$this->projects])->pages([Page::make('edit')->content([$button])])->register();
    $url = '/api/studio/projects/42';
    $read = fn () => $this->get($url)->assertOk()->json('data.meta.readIdentifier');
    $original = $read();
    expect($original)->toBeString()->not->toBeEmpty();
    $arguments = $this->get('/studio/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.arguments');
    expect($arguments['readIdentifier'])->toBe($original);
    $saved = 'Original';

    foreach (json_decode(file_get_contents(__DIR__ . '/../../../conformance/api-actions.json'), true, flags: JSON_THROW_ON_ERROR) as $case) {
        $meta = ['input' => (object) ($case['input'] ?? [])];

        if (isset($case['identifier'])) {
            $meta['readIdentifier'] = match ($case['identifier']) {
                'current' => $read(),
                'original' => $original,
                default => $case['identifier'],
            };
        }

        $response = $this->postJson($url . '/actions/' . $case['action'], ['meta' => $meta], ['Accept' => JsonApi::MEDIA_TYPE, 'Content-Type' => JsonApi::MEDIA_TYPE])->assertStatus($case['status']);

        if (isset($case['outcome'])) {
            $response->assertJsonPath('meta.outcome', $case['outcome'])->assertJsonPath('meta.result', $case['result'] ?? null)->assertJsonMissingPath('data');
        }

        if (isset($case['pointer'])) {
            $response->assertJsonPath('errors.0.source.pointer', $case['pointer']);
        }

        $saved = $case['saved'] ?? $saved;
        expect(DB::table('projects')->value('name'))->toBe($saved);
    }

    $submit = fn (array $mount) => $this->postJson('/studio/edit', [
        'component' => 'rename', 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => $mount, 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['name' => 'Panel'], 'arguments' => (object) [],
        ]],
    ]);
    $submit($arguments)->assertOk();
    expect(DB::table('projects')->value('name'))->toBe('Winter');
    $submit(['readIdentifier' => $read()])->assertOk();
    expect(DB::table('projects')->value('name'))->toBe('Panel');
    expect(fn () => $button->run(42, ['name' => 'Import'], $original))->toThrow(StaleRecord::class);
    expect(fn () => $button->requiresReadIdentifier(false))->toThrow(LogicException::class, 'before registering');
});

it('checks an HTTP receipt against current access without repeating a stale write', function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    $this->actingAs($this->editor);
    $calls = 0;
    Project::saved(static function () use (&$calls): void {
        $calls++;
    });
    $rename = $this->projects->getActions()[0];
    $this->projects->authorizeRecordUsing(static fn (): bool => true)
        ->attributes([Attribute::make('name'), Attribute::make('id')])
        ->api()
        ->readIdentifierUsing(static fn (Project $record): string => $record->name)
        ->actions([
            $rename->requiresReadIdentifier()->retryable()
                ->authorizeResultUsing(static function (User $user, ?array $data, string $requestId): bool {
                    if ($data === null && $requestId === 'broken-read') {
                        throw ValidationException::withMessages(['name' => 'Failed to check result.']);
                    }

                    return $user->editor;
                })
                ->resultDataUsing(static fn (Project $result): array => ['name' => $result->name, 'id' => $result->getKey()])
                ->api(static fn (ActionApi $api) => $api->input(['display_name' => 'name'])),
        ]);
    Panel::make('studio')->resources([$this->projects])->register();
    $url = '/api/studio/projects/42';
    $results = '/api/studio/projects/actions/rename/results/';
    $read = fn () => $this->get($url)->assertOk()->json('data.meta.readIdentifier');
    $original = $read();
    $post = fn (array $meta) => $this->postJson($url . '/actions/rename', ['meta' => $meta], ['Content-Type' => JsonApi::MEDIA_TYPE, 'Accept' => JsonApi::MEDIA_TYPE]);
    $post(['input' => (object) []])->assertBadRequest();
    $post(['input' => (object) [], 'requestId' => 'bad/id'])->assertBadRequest();

    foreach (json_decode(file_get_contents(__DIR__ . '/../../../conformance/api-receipts.json'), true, flags: JSON_THROW_ON_ERROR) as $case) {
        $response = $case['method'] === 'GET' ? $this->get($results . $case['requestId']) : $post([
            'input' => $case['input'],
            'requestId' => $case['requestId'],
            'readIdentifier' => $case['identifier'] === 'original' ? $original : $read(),
        ]);
        $response->assertStatus($case['status']);

        if (isset($case['outcome'])) {
            $response->assertJsonPath('meta.outcome', $case['outcome'])->assertJsonPath('meta.result', $case['result'] ?? null);
        }
    }

    $this->editor->editor = false;
    $this->get($results . 'rename-1')->assertForbidden();
    $post(['input' => ['display_name' => ' Spring '], 'requestId' => 'rename-1', 'readIdentifier' => $original])->assertForbidden();
    expect($calls)->toBe(1)->and(DB::table('projects')->value('name'))->toBe('Spring');

    $this->editor->editor = true;
    $meta = ['input' => ['display_name' => 'Winter'], 'requestId' => 'broken-read', 'readIdentifier' => $read()];
    $post($meta)->assertStatus(500)->assertJsonPath('meta.outcome', 'unknown');
    $post($meta)->assertStatus(500)->assertJsonPath('meta.outcome', 'unknown');
    expect($calls)->toBe(2)->and(DB::table('projects')->value('name'))->toBe('Winter');
});

it('locks the project on the connection selected by the resource', function (): void {
    $this->actingAs($this->editor);
    config(['database.connections.organization' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    $connection = DB::connection('organization');
    $connection->statement('create table projects (id integer primary key, name text)');
    $connection->table('projects')->insert(['id' => 42, 'name' => 'Original']);
    $projects = new class(Project::class) extends Resource
    {
        protected function getEloquentQuery(): Builder
        {
            return Project::on('organization');
        }
    };
    $projects->actions($this->projects->getActions())
        ->authorizeRecordUsing(static fn (): bool => true)
        ->readIdentifierUsing(static fn (Project $record): string => $record->name);
    $identifier = $projects->find(42)->readIdentifier;
    expect($identifier)->not->toBe($projects->getReadIdentifier(Project::findOrFail(42)));
    Project::retrieved(static function (Project $project): void {
        expect($project->getConnection()->transactionLevel())->toBeGreaterThan(0);
    });
    $projects->getAction('rename')->run(42, ['name' => 'Changed'], $identifier);
    expect($connection->table('projects')->value('name'))->toBe('Changed')
        ->and(DB::table('projects')->value('name'))->toBe('Original');

    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    $projects->actions([$projects->getActions()[0]->retryable()->authorizeResultUsing(static fn (): bool => true)]);
    $connection->transaction(function () use ($projects): void {
        expect(fn () => $projects->getAction('rename')->attempt(42, ['name' => 'Uncommitted'], 'nested'))
            ->toThrow(LogicException::class, 'outside the resource transaction');
    });
    expect(DB::table('filament_action_receipts')->count())->toBe(0);
});

it('keeps HTTP input and outcomes independent of UI hooks and never repeats an uncertain write', function (): void {
    $calls = 0;
    Project::saved(static function (Project $project) use (&$calls): void {
        $calls++;

        if ($project->name === 'Rejected') {
            throw ValidationException::withMessages(['title' => 'Choose another name.']);
        }
    });
    $fail = static fn () => throw new LogicException('Unexpected UI hook.');
    $action = Action::make('rename')->action(RenameProject::class)->before($fail)->after($fail)
        ->successRedirectUrl('/private')
        ->api(static fn (ActionApi $api) => $api
            ->inputUsing(static function (array $data, Project $project): array {
                expect($project->getKey())->toBe(42);
                abort_if($data['title'] === 'Denied', 403);
                $validated = validator($data, ['title' => 'required|string|max:20'])->validate();

                return ['name' => $validated['title']];
            })
            ->resultUsing(static function (Project $result, Action $action): array {
                if ($result->name === 'Lost') {
                    throw ValidationException::withMessages(['private' => 'Internal response error.']);
                }

                $action->partialSuccess('Saved. Notification failed.');

                return ['title' => $result->name];
            }));
    $this->projects->actions([$action])->api();
    Panel::make('studio')->resources([$this->projects])->pages([])->register();
    $post = fn (string $title) => $this->postJson('/api/studio/projects/42/actions/rename', ['meta' => ['input' => ['title' => $title]]], [
        'Accept' => JsonApi::MEDIA_TYPE, 'Content-Type' => JsonApi::MEDIA_TYPE,
    ]);
    $post('Guest')->assertUnauthorized();
    $this->actingAs(new User(8, true));
    $post('Other tenant')->assertNotFound();
    $this->actingAs(new User(7, false));
    $post('Viewer')->assertForbidden();
    $this->actingAs($this->editor);
    $post('Denied')->assertForbidden();
    $post(str_repeat('A', 21))->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/meta/input/title');
    expect($calls)->toBe(0);
    $post('Rejected')->assertUnprocessable()->assertJsonPath('meta.outcome', 'rejected');
    expect($calls)->toBe(1)->and(DB::table('projects')->value('name'))->toBe('Original');
    $post('Summer')->assertOk()->assertExactJson(['meta' => [
        'outcome' => 'partialSuccess', 'message' => 'Saved. Notification failed.', 'result' => ['title' => 'Summer'],
    ]]);
    $post('Lost')->assertStatus(500)->assertJsonPath('meta.outcome', 'unknown')->assertDontSee('Internal response error.');
    expect($calls)->toBe(3)->and(DB::table('projects')->value('name'))->toBe('Lost');
});

it('reports a confirmed failure without exposing the native result', function (): void {
    $this->actingAs($this->editor);
    $this->projects->api()->actions([
        Action::make('archive')->action(ArchiveProject::class)
            ->api(static fn (ActionApi $api) => $api->resultUsing(static function (bool $result, Action $action): void {
                if (! $result) {
                    $action->failure('The original project cannot be archived.');
                }
            })),
    ]);
    Panel::make('studio')->resources([$this->projects])->pages([])->register();
    $this->postJson('/api/studio/projects/42/actions/archive', ['meta' => ['input' => (object) []]], [
        'Accept' => JsonApi::MEDIA_TYPE, 'Content-Type' => JsonApi::MEDIA_TYPE,
    ])->assertOk()->assertExactJson(['meta' => ['outcome' => 'failure', 'message' => 'The original project cannot be archived.']]);
    expect(DB::table('projects')->count())->toBe(1);
});

it('binds read identifiers to the original record and caller even when optional', function (): void {
    $this->actingAs($this->editor);
    DB::table('projects')->insert(['id' => 43, 'organization' => 7, 'name' => 'Original']);
    $this->projects->authorizeRecordUsing(static fn (): bool => true)
        ->readIdentifierUsing(static fn (Project $record): string => $record->name);
    $rename = $this->projects->getAction('rename');
    $identifier = $this->projects->find(42)->readIdentifier;
    expect(fn () => $rename->run(43, ['name' => 'Wrong'], $identifier))->toThrow(StaleRecord::class);
    $other = new User(7, true);
    $other->id = 12;
    $this->actingAs($other);
    expect(fn () => $rename->run(42, ['name' => 'Wrong'], $identifier))->toThrow(StaleRecord::class);
    $this->actingAs($this->editor);
    expect($rename->run(42, ['name' => 'Right'], $identifier)->name)->toBe('Right');
});

it('runs against a fresh scoped record independently of reads and UI hooks', function (): void {
    $panel = Panel::make('studio')->pages([])->resources([$this->projects]);
    $panel->register();
    $this->get('/studio/projects/rename')->assertNotFound();

    $fail = static fn () => throw new LogicException('UI ran.');
    $rename = $panel->getResource('projects')->getAction($this->case['name'])->before($fail)->after($fail)->authorize($fail);
    expect(fn () => $rename->run(42, ['name' => 'Guest']))->toThrow(AuthenticationException::class);
    $this->actingAs($this->editor);
    expect($this->projects->find(42))->toBeNull();

    $saved = $rename->run('42', ['name' => $this->case['input'], 'organization' => 8]);
    expect($saved)->toBeInstanceOf(Project::class)
        ->and($saved->fresh()->name)->toBe($this->case['saved'])
        ->and($saved->fresh()->organization)->toBe(7);

    $this->actingAs(new User(7, false));
    expect(fn () => $rename->authorize(true)->run(42, ['name' => 'Rejected']))->toThrow(AuthorizationException::class);
    DB::table('projects')->update(['organization' => 8]);
    expect(fn () => $rename->run(42, ['name' => 'Moved']))->toThrow(ModelNotFoundException::class)
        ->and(DB::table('projects')->value('name'))->toBe($this->case['saved']);
});

it('resolves `getActions()` on resource classes and keeps the registration across lookups', function (): void {
    $this->actingAs($this->editor);
    $panel = Panel::make('studio')->resources([ProjectResource::class]);
    $projects = $panel->getResource('projects');
    $rename = $projects->getAction('rename');
    $projects->getAction('rename')->action(null);
    expect($rename->run(42, ['name' => 'First'])->name)->toBe('First');

    $projects->actions([Action::make('sync')->action(SyncCatalogue::class)]);
    $projects->getActions()[0]->action(null);
    expect(fn () => $rename->run(42, ['name' => 'Stale']))->toThrow(LogicException::class, 'no longer registered')
        ->and($projects->getAction('sync')->run())->toBe(7)
        ->and($projects->getAction('rename')->run(42, ['name' => 'Second'])->name)->toBe('Second');
});

it('rejects duplicate names across class and instance action definitions', function (): void {
    $projects = ProjectResource::make()->actions([Action::make('rename')]);

    expect(fn () => $projects->getAction('rename'))->toThrow(LogicException::class, 'duplicate action name');
});

it('does not expose a handler that only receives the `CurrentUser` as a record action', function (): void {
    $members = Resource::make(Member::class)->api()->actions([
        Action::make('current')->api()->action(CurrentMember::class),
    ]);

    expect(fn () => Panel::make('studio')->resources([$members])->pages([])->register())
        ->toThrow(LogicException::class, 'accepts the resource record');
});

it('distinguishes the authenticated `$user` from the scoped `$record` of the same type', function (): void {
    DB::statement('create table users (id integer primary key)');
    DB::table('users')->insert(['id' => 42]);
    $members = Resource::make(Member::class)->actions([
        Action::make('compare')->action(CompareMembers::class),
        Action::make('ambiguous')->action(AmbiguousMember::class),
    ]);
    $this->actingAs((new Member)->forceFill(['id' => 9]));
    app()->instance(Organization::class, (new Organization)->forceFill(['id' => 7]));

    expect($members->getAction('compare')->run(42, ['user' => 42, 'record' => 9]))->toBe([42, 7, 9])
        ->and(fn () => $members->getAction('ambiguous')->run(42))->toThrow(LogicException::class, 'Ambiguous');
});

it('uses the panel request user for both the handler and its query, including direct calls', function (): void {
    $this->actingAs(new User(8, false));
    Gate::define('rename', static fn (User $user): bool => $user->editor);
    $rename = $this->projects->getAction('rename');
    $sync = Action::make('sync')->action(SyncCatalogue::class);
    $direct = Action::make('direct')->authorize('rename')->action(static fn () => $rename->run(42, ['name' => 'Direct'])->name);
    Panel::make('studio')
        ->middleware([ResolvePanelUser::class])
        ->canAccessPanel(static fn (User $user): bool => $user->organization === 7)
        ->pages([
            Page::make('projects')->content([$direct, $sync]),
            Page::make('guest')->content([$sync]),
        ])->register();

    $this->postJson('/studio/projects', ['component' => 'direct', 'method' => 'action'])
        ->assertOk()->assertJsonPath('result', 'Direct');
    $this->postJson('/studio/guest', ['component' => 'sync', 'method' => 'action'])->assertUnauthorized();
});

it('rejects old copies after replacing or removing a registration', function (): void {
    $this->actingAs($this->editor);
    $sync = Action::make('sync')->action(SyncCatalogue::class);
    $panel = Panel::make('studio')->actions([$sync]);
    $copy = $panel->getAction('sync')->key('quick');
    expect($copy->run())->toBe(7);

    $panel->actions([$sync]);
    $replacement = $panel->getAction('sync');
    expect(fn () => $copy->run())->toThrow(LogicException::class)
        ->and($replacement->run())->toBe(7);

    $panel->actions([]);
    expect(fn () => $replacement->run())->toThrow(LogicException::class);
});

it('keeps a shared button bound to the panel that supplied it', function (): void {
    $this->actingAs($this->editor);
    $panel = Panel::make('studio')->actions([Action::make('sync')->action(SyncCatalogue::class)]);
    $calls = 0;
    $button = $panel->getAction('sync')->key('quick')->before(static function () use (&$calls): void {
        $calls++;
    });
    $panel->pages([Page::make('settings')->content([$button])])->register();
    Panel::make('other')->pages([Page::make('settings')->content([$button])])->register();

    $request = ['component' => 'quick', 'method' => 'action'];
    $this->postJson('/studio/settings', $request)->assertOk();
    $this->postJson('/other/settings', $request)->assertNotFound();
    expect($button->run())->toBe(7);
    $panel->actions([]);
    $this->postJson('/studio/settings', $request)->assertNotFound();
    expect($calls)->toBe(1);
});

it('isolates the registered surface from its original builder and other copies', function (): void {
    $preview = Modal::make()->key('original');
    $panel = Panel::make('studio')->actions([Action::make('help')->surface('preview', $preview)]);
    $preview->key('changed');
    $first = $panel->getAction('help');
    $second = $panel->getAction('help');
    $first->getSurfaces()['preview']->key('first');

    expect($second->getSurfaces()['preview']->getKey())->toBe('original')
        ->and($panel->getAction('help')->getSurfaces()['preview']->getKey())->toBe('original');
});

it('maps the same application error to a different form field', function (): void {
    $this->actingAs($this->editor);
    $rename = $this->projects->getAction('rename');
    $form = Form::make('edit')
        ->schema([TextInput::make('title')->required()])
        ->submitUsing(static function (array $data) use ($rename): void {
            try {
                $rename->run(42, ['name' => $data['title']]);
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages(['title' => $exception->errors()['name']]);
            }
        });
    Panel::make('studio')->pages([Page::make('projects')->content([$form])])->register();
    $submit = fn (string $title) => $this->postJson('/studio/projects', [
        'component' => 'edit', 'method' => 'submit', 'state' => ['title' => $title],
    ]);

    expect(fn () => $rename->run(42, ['name' => $this->case['reserved']]))->toThrow(ValidationException::class);
    $submit($this->case['reserved'])->assertOk()->assertJsonPath('errors.title', $this->case['error']);
    $submit($this->case['input'])->assertOk();
    expect(DB::table('projects')->value('name'))->toBe($this->case['saved']);
    $this->actingAs(new User(7, false));
    $submit('Rejected')->assertForbidden();
});

it('validates two modal placements separately and keeps the saved model off the wire', function (): void {
    $rename = $this->projects->getAction('rename');
    $project = Project::findOrFail(42);
    $normal = $this->projects->getAction('rename')->subject($project)->modal(Modal::make()->heading('Rename project'));
    $normal->after(static function (Project $result): void {
        expect($result->getKey())->toBe(42);
    });
    $quick = (clone $normal)->link()->schema([TextInput::make('name')->required()->maxLength(40)]);

    Panel::make('studio')
        ->middleware([VerifyOrganization::class])
        ->canAccessPanel(static fn (User $user): bool => $user->getAuthIdentifier() !== 3)
        ->pages([
            Page::make('projects')->content([$normal]),
            Page::make('quick')->content([$quick]),
        ])->register();

    $submit = fn (string $page, string $name) => $this->postJson('/studio/' . $page . '?organization=7', [
        'component' => 'rename', 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => ['key' => 99], 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['name' => $name], 'arguments' => (object) [],
        ]],
    ]);

    $submit('projects', 'Guest')->assertUnauthorized();
    $blocked = new User(7, true);
    $blocked->id = 3;
    $this->actingAs($blocked);
    $submit('projects', 'Blocked')->assertForbidden();
    $this->actingAs($this->editor);

    foreach (['projects' => $this->case['defaultLimit'], 'quick' => $this->case['quickLimit']] as $page => $limit) {
        $submit($page, str_repeat('x', $limit + 1))->assertOk()->assertJsonStructure(['result' => ['errors' => ['name']]]);
        $submit($page, str_repeat('x', $limit))->assertOk()->assertJsonMissingPath('result.result.organization');
        $submit($page, $this->case['reserved'])->assertOk()->assertJsonPath('result.errors.name', $this->case['error']);
        expect(DB::table('projects')->value('name'))->toBe(str_repeat('x', $limit));
    }

    $rename->run(42, ['name' => 'Import']);
    $this->actingAs(new User(7, false));
    $submit('projects', 'Viewer')->assertForbidden();
    $this->actingAs(new User(8, true));
    $submit('projects', 'Non-member')->assertForbidden();
    $this->actingAs($this->editor);
    DB::table('projects')->update(['organization' => 8]);
    $submit('projects', 'Moved')->assertNotFound();
    expect(DB::table('projects')->value('name'))->toBe('Import');
});

it('evaluates visibility on each placement of the same action', function (): void {
    $this->actingAs($this->editor);
    $panel = Panel::make('studio')->actions([
        Action::make('sync')
            ->visible(static fn (Action $component): bool => $component->getKey() === 'quick')
            ->action(SyncCatalogue::class),
    ]);
    $panel->pages([Page::make('dashboard')->content([
        $panel->getAction('sync'),
        $panel->getAction('sync')->key('quick')->link(),
    ])])->register();

    $this->get('/studio/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.hidden', true)
        ->assertJsonPath('props.page.schema.1.props.trigger', 'link');
    $this->postJson('/studio/dashboard', ['component' => 'quick', 'method' => 'action'])->assertOk();
});

it('lets the interface report an outcome without exposing the native result', function (): void {
    $this->actingAs($this->editor);
    $panel = Panel::make('studio')->actions([Action::make('sync')->action(SyncCatalogue::class)]);
    $sync = $panel->getAction('sync')
        ->before(static function (Action $action): void {
            $action->failure('Pending.');
        })
        ->after(static function (Action $action, int $result): void {
            $action->partialSuccess("Synced {$result} items. Report unavailable.");
        });
    $panel->pages([Page::make('dashboard')->content([$sync])])->register();

    $this->postJson('/studio/dashboard', ['component' => 'sync', 'method' => 'action', 'arguments' => ['offset' => 10]])
        ->assertOk()->assertExactJson(['result' => null, 'outcome' => 'partialSuccess', 'message' => 'Synced 7 items. Report unavailable.']);
    expect($sync->run(data: ['offset' => 10]))->toBe(17);
});

it('keeps panel registration independent of resource actions and page methods', function (): void {
    $sync = Action::make('sync')->action(SyncCatalogue::class);
    $panel = Panel::make('studio')->actions([$sync, $this->projects->getAction('rename')]);
    $this->projects->actions([$this->projects->getAction('rename'), $sync]);
    $sync->action(null);
    $registered = $panel->getAction('sync');
    $this->actingAs($this->editor);
    expect($registered->run())->toBe(7)
        ->and(fn () => $panel->getAction('rename')->run(42, ['name' => 'Wrong scope']))->toThrow(LogicException::class)
        ->and($this->projects->getAction('sync')->run(data: ['offset' => 2]))->toBe(9)
        ->and(fn () => $registered->run(42))->toThrow(LogicException::class)
        ->and(fn () => $this->projects->getAction('rename')->run())->toThrow(LogicException::class)
        ->and(fn () => $registered->action(static fn () => true)->run())->toThrow(LogicException::class)
        ->and(fn () => $panel->actions([$sync, $sync]))->toThrow(LogicException::class)
        ->and($panel->getAction('sync')->run())->toBe(7)
        ->and(fn () => $panel->actions([])->getAction('sync'))->toThrow(LogicException::class);
});
