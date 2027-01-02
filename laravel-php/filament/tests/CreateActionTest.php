<?php

namespace Creation;

use Filament\Actions\ActionFailed;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Expression;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Upload;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;

use function Filament\Testing\page;

class Project extends Model
{
    public $timestamps = false;
}

class ProjectResource extends Resource
{
    protected ?string $model = Project::class;

    public function configureForm(Schema $schema): Schema
    {
        return $schema->components([TextInput::make('name')->required(), TextInput::make('owner')->default('Team')]);
    }
}

beforeEach(function (): void {
    DB::statement('create table projects (id integer primary key, name text unique, owner text, status text)');
    $this->actingAs(new GenericUser(['id' => 7]));
    $this->projects = ProjectResource::make()->actions([CreateAction::make()]);
});

it('validates a registered create without a page and never mass assigns extra attributes', function (): void {
    $create = $this->projects->getAction('create');
    expect(fn () => $create->run())->toThrow(ValidationException::class);
    $record = $create->run(data: ['name' => 'Test', 'status' => 'forged']);
    expect($record)->toBeInstanceOf(Project::class)->and($record->refresh()->status)->toBeNull();
    $this->projects->authorizeCreateUsing(static fn (): bool => false);
    expect(fn () => $create->run(data: ['name' => 'Denied']))->toThrow(AuthorizationException::class);
    expect(Project::count())->toBe(1);
});

it('runs `before()` once after validation and mutation for direct and modal creation', function (): void {
    $names = [];
    $this->projects->actions([CreateAction::make()
        ->mutateDataUsing(static fn (array $data): array => [...$data, 'name' => strtoupper($data['name'])])
        ->before(static function (array $data) use (&$names): void {
            $names[] = $data['name'] ?? null;
        })]);
    $create = $this->projects->getAction('create');
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$create]),
    ])->register();

    expect(fn () => $create->run())->toThrow(ValidationException::class);
    $create->run(data: ['name' => 'Direct']);
    $this->postJson('/studio/projects', submitProject(''))->assertOk();
    $this->postJson('/studio/projects', submitProject('Dialog'))->assertOk();
    expect($names)->toBe(['DIRECT', 'DIALOG']);
});

it('runs mutation, replacement write and after hook once and rolls back a rejected write', function (): void {
    $seen = [];
    $this->projects->actions([CreateAction::make()
        ->mutateDataUsing(static fn (array $data): array => [...$data, 'name' => $data['name'] . '!'])
        ->using(static fn (array $data, string $model) => $model::forceCreate([...$data, 'status' => 'new']))
        ->after(static function (Project $record) use (&$seen): void {
            $seen[] = $record->name;

            if ($record->name === 'Reject!') {
                throw new ActionFailed('Write rejected.');
            }
        })]);
    $create = $this->projects->getAction('create');
    expect($create->run(data: ['name' => 'First'])->status)->toBe('new');
    expect(fn () => $create->run(data: ['name' => 'Reject']))->toThrow(ActionFailed::class);
    expect($seen)->toBe(['First!', 'Reject!'])->and(Project::pluck('name')->all())->toBe(['First!']);
});

it('uses the registered action on a custom list and create page', function (): void {
    $list = new class extends ListRecords
    {
        public function getHeaderActions(): array
        {
            return [$this->getResource()->getAction('create')];
        }
    };
    $this->projects->actions([CreateAction::make()
        ->using(static fn (array $data): Project => Project::forceCreate([...$data, 'status' => 'pending']))
        ->successNotification(null)
        ->successRedirectUrl(null)
        ->createAnother(false)])
        ->pages(['index' => $list->content(['Projects']), 'create' => CreateRecord::route('/new')]);
    Panel::make('studio')->resources([$this->projects])->register();

    $url = $this->get('/studio/projects', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.breadcrumbs', [['label' => 'Projects', 'url' => '/studio/projects'], ['label' => 'List']])
        ->json('props.page.headerActions.0.props.url');
    expect($url)->toBe(url('/studio/projects/new'));
    $this->get($url, ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.breadcrumbs.1.label', 'Create');
    $page = page($this, $url);
    $page->response->assertDontSee('Create & create another', false);
    $page->fillForm(['name' => 'Atlas'])->submitForm()->assertHasNoFormErrors()->response
        ->assertJsonMissingPath('notifications')->assertJsonMissingPath('actionSuccess.redirectUrl');
    expect(Project::sole()->status)->toBe('pending');

    $this->actingAsGuest()->getJson($url)->assertUnauthorized();
});

it('redirects to the edit page only when the new record is editable and within the resource query', function (): void {
    $this->projects->actions([CreateAction::make(), EditAction::make()->authorize(static fn (Project $record): Response => $record->name === 'Locked' ? Response::denyAsNotFound() : Response::allow())])
        ->modifyQueryUsing(static fn ($query) => $query->where('name', '!=', 'Hidden'))
        ->pages([
            'index' => ListRecords::route('/')->content(['Projects']),
            'create' => CreateRecord::route('/new'),
            'edit' => EditRecord::route('/{record}/edit')->authorizeAccess(static fn (): Response => request()->route('record') === '4' ? Response::deny() : Response::allow()),
        ]);
    Panel::make('studio')->resources([$this->projects])->register();

    foreach (['Atlas' => '/studio/projects/1/edit', 'Locked' => '/studio/projects', 'Hidden' => '/studio/projects', 'Restricted' => '/studio/projects'] as $name => $destination) {
        page($this, '/studio/projects/new')->fillForm(['name' => $name])->submitForm()->assertHasNoFormErrors()->response
            ->assertJsonPath('actionSuccess.redirectUrl', url($destination));
    }

    $this->getJson('/studio/projects/2/edit')->assertNotFound();
    $this->getJson('/studio/projects/3/edit')->assertNotFound();
    $this->getJson('/studio/projects/4/edit')->assertForbidden();
});

it('asks before leaving create and edit pages with unsaved changes when the panel enables it', function (): void {
    DB::table('projects')->insert(['id' => 1, 'name' => 'Atlas']);
    $this->projects->actions([CreateAction::make(), EditAction::make()])->pages([
        'index' => ListRecords::route('/')->content(['Projects']),
        'create' => CreateRecord::route('/new'),
        'edit' => EditRecord::route('/{record}/edit'),
        'rename' => EditRecord::route('/{record}/rename')->unsavedDataChangesAlert(false),
    ]);
    Panel::make('studio')->unsavedChangesAlerts(static fn (): bool => request()->hasHeader('X-Alerts'))->resources([$this->projects])
        ->pages([Page::make('notes')->unsavedDataChangesAlert()])->register();

    foreach ([true, false] as $enabled) {
        $alerts = [];

        foreach (['/studio/projects', '/studio/projects/new', '/studio/projects/1/edit', '/studio/projects/1/rename', '/studio/notes'] as $url) {
            $props = $this->get($url, ['X-Inertia' => 'true', ...($enabled ? ['X-Alerts' => '1'] : [])])->assertOk()->json('props');
            expect($props['panel']['unsavedChangesAlerts'] ?? false)->toBe($enabled);
            $alerts[$url] = $props['page']['unsavedDataChangesAlert'] ?? false;
        }

        expect($alerts)->toBe([
            '/studio/projects' => false,
            '/studio/projects/new' => $enabled,
            '/studio/projects/1/edit' => $enabled,
            '/studio/projects/1/rename' => false,
            '/studio/notes' => true,
        ]);
    }
});

it('rejects `submitDirectly()` on a retryable create page form', function (): void {
    $this->projects->actions([CreateAction::make()->retryable()->authorizeResultUsing(static fn (): bool => true)]);
    $page = new class extends CreateRecord
    {
        public function configureContent(Schema $schema): Schema
        {
            return $schema->components([$this->getFormContentComponent()->submitDirectly()]);
        }
    };
    $this->projects->pages(['create' => $page]);
    expect(fn () => Panel::make('studio')->resources([$this->projects])->register())->toThrow(LogicException::class, 'submitDirectly()');
});

it('keeps the moved file if the create page fails after commit', function (string $failure): void {
    $disk = Storage::fake('local');
    $upload = Upload::make('documents')->scopeUsing(static fn (): string => 'member')->acceptedFileTypes(['text/plain'])->directory('uploads');
    $create = CreateAction::make()->schema([FileUpload::make('name')->upload($upload)->moveFiles()]);
    $fail = static fn (): never => throw new RuntimeException('Post-commit failure.');

    if ($failure === 'callback') {
        $create->after(static fn () => DB::afterCommit($fail));
    } else {
        (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
        $create->retryable()->authorizeResultUsing(static fn (): bool => true)->resultDataUsing($fail);
    }
    $this->projects->actions([$create])
        ->pages(['create' => CreateRecord::route('/new')]);
    Panel::make('studio')->resources([$this->projects])->register();

    $reference = $this->post('/studio/projects/new', [
        'component' => 'create.name', 'file' => UploadedFile::fake()->createWithContent('notes.txt', 'Meeting notes'),
    ], ['Accept' => 'application/json', 'Content-Type' => 'multipart/form-data; boundary=files', 'X-Filament-Upload' => 'upload'])->assertCreated()->json('reference');
    $this->postJson('/studio/projects/new', [
        'component' => 'create', 'method' => 'submit', 'state' => ['name' => $reference], 'arguments' => $failure === 'receipt' ? ['requestId' => 'upload'] : (object) [],
    ])->assertOk()->assertJsonPath($failure === 'receipt' ? 'savedWithoutReload' : 'outcome', $failure === 'receipt' ?: 'unknown');
    expect($disk->get(Project::sole()->name))->toBe('Meeting notes');
})->with(['callback', 'receipt']);

it('shares the resource form with a page and a dialog without serializing the saved model', function (): void {
    $this->projects->actions([CreateAction::make()
        ->mutateDataUsing(static fn (array $data): array => [...$data, 'status' => 'secret'])
        ->successRedirectUrl(static fn (Project $record): string => '/studio/projects?created=' . $record->getKey())]);
    $create = $this->projects->getAction('create');
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$create]),
        Page::make('new')->content([$create->getForm()]),
    ])->register();
    $this->get('/studio/projects', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.label', 'New project');
    $this->postJson('/studio/projects', [
        'component' => 'create', 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['name' => 'Dialog'], 'arguments' => (object) [],
        ]],
    ])->assertOk()->assertJsonPath('notifications.0.title', 'Created')->assertJsonPath('result.actionSuccess.redirectUrl', '/studio/projects?created=1')->assertDontSee('secret');
    $this->postJson('/studio/new', [
        'component' => 'create', 'method' => 'submit', 'state' => ['name' => 'Page'], 'arguments' => (object) [],
    ])->assertOk()->assertJsonPath('actionSuccess.redirectUrl', '/studio/projects?created=2')->assertDontSee('secret');
    expect(Project::pluck('status', 'name')->all())->toBe(['Dialog' => 'secret', 'Page' => 'secret']);
});

/** @return array<string, mixed> */
function submitProject(string $name, bool $another = false): array
{
    return [
        'component' => 'create', 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['name' => $name, 'owner' => 'North'], 'arguments' => ['another' => $another],
        ]],
    ];
}

it('checks permission when opening the dialog and again when submitting it', function (): void {
    $allowed = false;
    $this->projects->authorizeCreateUsing(static function () use (&$allowed): bool {
        return $allowed;
    });
    $create = $this->projects->getAction('create');
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$create]),
        Page::make('new')->content([$create->getForm()]),
    ])->register();
    $open = ['component' => 'create', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']];
    $this->postJson('/studio/projects', $open)->assertNotFound();
    $allowed = true;
    $this->postJson('/studio/projects', $open)->assertOk();
    $allowed = false;
    $this->postJson('/studio/projects', submitProject('Denied'))->assertNotFound();
    $this->postJson('/studio/new', ['component' => 'create', 'method' => 'submit', 'state' => ['name' => 'Denied'], 'arguments' => (object) []])->assertNotFound();
    expect(Project::count())->toBe(0);
});

it('rejects a disabled repeat and lets a normal create finish without a notification', function (): void {
    $this->projects->actions([CreateAction::make()->createAnother(false)->successNotificationTitle(null)]);
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$this->projects->getAction('create')]),
    ])->register();

    $this->postJson('/studio/projects', ['component' => 'create', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])
        ->assertOk()->assertDontSee('createAnother');
    $this->postJson('/studio/projects', submitProject('Rejected', true))->assertForbidden();
    $this->postJson('/studio/projects', submitProject('Allowed'))->assertOk()
        ->assertJsonMissingPath('notifications');
    expect(Project::pluck('name')->all())->toBe(['Allowed']);
});

it('does not invite a retry when a success callback throws a validation error', function (): void {
    $this->projects->actions([CreateAction::make()->successRedirectUrl(static fn (): never => throw ValidationException::withMessages(['name' => 'Already saved.']))]);
    $create = $this->projects->getAction('create');
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$create]),
        Page::make('new')->content([$create->getForm()]),
    ])->register();
    $this->postJson('/studio/projects', submitProject('Dialog'))->assertOk()->assertJsonPath('result.savedWithoutReload', true);
    $this->postJson('/studio/new', ['component' => 'create', 'method' => 'submit', 'state' => ['name' => 'Page'], 'arguments' => (object) []])
        ->assertOk()->assertJsonPath('savedWithoutReload', true);
    expect(Project::pluck('name')->all())->toBe(['Dialog', 'Page']);
});

it('projects retained repeater values onto visible non-password field paths', function (bool $callback): void {
    $this->projects->actions([CreateAction::make()
        ->schema([
            TextInput::make('name'),
            Repeater::make('members')->schema([
                TextInput::make('email'),
                TextInput::make('password')->password(),
                Hidden::make('token')->default('private'),
                TextInput::make('internal')->hidden()->default('secret'),
            ]),
        ])
        ->using(static fn (array $data): Project => Project::forceCreate(['name' => $data['name']]))
        ->preserveFormDataWhenCreatingAnother($callback ? static fn (array $data): array => $data : ['name', 'members'])]);
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$this->projects->getAction('create')]),
    ])->register();
    $request = submitProject('Atlas', true);
    $request['arguments']['request']['state'] = ['name' => 'Atlas', 'members' => ['a'], 'members.a.email' => 'ada@example.org', 'members.a.password' => 'private'];
    $response = $this->postJson('/studio/projects', $request)->assertOk();
    expect($response->json('result.actionSuccess.preserve'))->toEqual([
        'name' => 'Atlas', 'members' => ['a'], 'members.a.email' => 'ada@example.org',
    ]);
})->with(['callback' => true, 'listed fields' => false]);

it('rejects `requiresConfirmation()` because a create action always opens its form', function (): void {
    expect(fn (): CreateAction => CreateAction::make()->requiresConfirmation())->toThrow(LogicException::class, 'Create actions always open their form');
});

it('shows and accepts `createAnother()` from an expression', function (): void {
    $this->projects->actions([CreateAction::make()
        ->schema([TextInput::make('name'), TextInput::make('owner')])
        ->createAnother(Expression::state('owner')->is('North'))]);
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$this->projects->getAction('create')]),
    ])->register();
    $request = submitProject('Atlas', true);
    $request['arguments']['request']['state'] = ['name' => 'Atlas', 'owner' => 'South'];
    $this->postJson('/studio/projects', $request)->assertForbidden();
    $request['arguments']['request']['state']['owner'] = 'North';
    $this->postJson('/studio/projects', $request)->assertOk()->assertJsonPath('notifications.0.title', 'Created');
    expect(Project::pluck('name')->all())->toBe(['Atlas']);
});

it('fills a create modal from the surrounding draft', function (bool $callback): void {
    $create = $this->projects->getAction('create')->fillForm($callback
        ? static fn (Get $get): array => ['name' => $get('title')]
        : ['name' => Expression::state('title')]);
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([Form::make('settings')->schema([TextInput::make('title'), $create])]),
    ])->register();

    $this->postJson('/studio/projects', [
        'component' => 'settings.create', 'method' => 'prepareSurface', 'state' => ['title' => 'Atlas'],
        'arguments' => ['surface' => 'modal'],
    ])->assertOk()->assertJsonPath($callback ? 'result.schema.0.props.state.name' : 'result.fill.form.name.state', $callback ? 'Atlas' : 'title');
})->with([true, false]);

it('recovers a retryable create without writing the project twice', function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    $this->projects->actions([CreateAction::make()->retryable()->authorizeResultUsing(static fn (?string $key): bool => $key === null)]);
    expect(fn () => $this->projects->getAction('create')->getForm())->toThrow(LogicException::class, 'Retryable create actions require a modal, slide-over or create page.');
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$this->projects->getAction('create')]),
    ])->register();
    $request = submitProject('Atlas');
    $request['arguments']['mount'] = ['requestId' => 'create-project-1'];
    $this->postJson('/studio/projects', $request)->assertOk()->assertJsonPath('notifications.0.title', 'Created');
    $this->postJson('/studio/projects', $request)->assertOk()->assertJsonStructure(['result' => ['submitted']])
        ->assertJsonMissingPath('result.savedWithoutReload')->assertJsonMissingPath('result.actionSuccess')->assertJsonMissingPath('notifications');
    $this->postJson('/studio/projects', ['component' => 'create', 'method' => 'actionResult', 'arguments' => $request['arguments']['mount']])
        ->assertOk()->assertJsonPath('result.outcome', 'success');
    expect(Project::count())->toBe(1);
});

it('keeps a rejected draft open and resets only after a successful create', function (): void {
    $fixture = json_decode(file_get_contents(__DIR__ . '/../../../conformance/create-action.json'), true, flags: JSON_THROW_ON_ERROR);
    $this->projects->actions([CreateAction::make()
        ->before(static function (CreateAction $action, array $data): void {
            if ($data['name'] === 'Paused') {
                $action->failure('Check your plan.');
                $action->halt();
            }
        })
        ->after(static function (Project $record): void {
            if ($record->name === 'Rollback') {
                throw new ActionFailed('The record could not be created.');
            }
        })
        ->preserveFormDataWhenCreatingAnother(static fn (array $data): array => ['owner' => $data['owner']])
        ->successRedirectUrl('/studio/projects')]);
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$this->projects->getAction('create')]),
    ])->register();
    $this->get('/studio/projects', ['X-Inertia' => 'true'])->assertJsonPath('props.page.schema.0.props.label', $fixture['label']);

    foreach ($fixture['cases'] as $case) {
        $response = $this->postJson('/studio/projects', submitProject($case['name'], $case['another'] ?? false))->assertOk();
        match ($case['outcome']) {
            'validation' => $response->assertJsonStructure(['result' => ['errors' => ['name']]]),
            'halt' => $response->assertJsonPath('result.outcome', 'halt')->assertJsonPath('result.message', $case['message'])->assertJsonMissingPath('notifications'),
            'failure' => $response->assertJsonPath('result.outcome', 'failure')->assertJsonPath('result.message', $fixture['failure'])->assertJsonMissingPath('notifications'),
            'success' => $response->assertJsonPath('notifications.0.title', $fixture['notification'])->assertJsonPath('notifications.0.status', 'success')
                ->assertJsonPath('result.actionSuccess.redirectUrl', ($case['another'] ?? false) ? null : '/studio/projects'),
        };

        if ($case['another'] ?? false) {
            $response->assertJsonPath('result.actionSuccess.preserve', ['owner' => 'North']);
        }
        expect(Project::count())->toBe($case['count']);
    }
    $this->projects->authorizeCreateUsing(static fn (): bool => false);
    $this->postJson('/studio/projects', ['component' => 'create', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])->assertStatus($fixture['denied']);
    $this->postJson('/studio/projects', submitProject('Denied'))->assertStatus($fixture['denied']);
    expect(Project::count())->toBe(end($fixture['cases'])['count']);
});

it('sends a success notification built from the created record', function (): void {
    $this->projects->actions([CreateAction::make()
        ->successNotificationTitle('Ignored')
        ->successNotification(static fn (Notification $notification, Project $record): Notification => $notification
            ->title("Created {$record->name}")
            ->body('Invite your team next.'))]);
    Panel::make('studio')->resources([$this->projects])->pages([
        Page::make('projects')->content([$this->projects->getAction('create')]),
    ])->register();
    $this->postJson('/studio/projects', submitProject('Atlas'))->assertOk()
        ->assertJsonPath('notifications.0.title', 'Created Atlas')
        ->assertJsonPath('notifications.0.body', 'Invite your team next.')
        ->assertJsonPath('notifications.0.status', 'success')
        ->assertJsonCount(1, 'notifications');
});
