<?php

namespace WizardActions;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Expression;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Project extends Model
{
    public $timestamps = false;
}

function submitDialog(string $action, array $state): array
{
    return [
        'component' => $action, 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => $state, 'arguments' => (object) [],
        ]],
    ];
}

it('validates only the current dialog step on Next and runs the action once after full validation', function (): void {
    $sent = [];
    $invite = Action::make('invite')
        ->modifyWizardUsing(static function (Wizard $wizard): void {
            $wizard->key('wizard')->label('Invite a colleague');
        })
        ->steps([
            Step::make('Contact')->key('contact')->schema([TextInput::make('email')->required()]),
            Step::make('Access')->key('access')->schema([TextInput::make('role')->required()]),
        ])
        ->skippableSteps()->skippableSteps(false)
        ->action(static function (array $data) use (&$sent): void {
            $sent[] = $data;
        });
    Panel::make('admin')->pages([Page::make('team')->content([$invite])])->register();

    $this->postJson('/admin/team', ['component' => 'invite', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])
        ->assertOk()->assertJsonPath('result.schema.0.schema.0.type', 'wizard')
        ->assertJsonPath('result.schema.0.schema.0.props.label', 'Invite a colleague')
        ->assertJsonPath('result.schema.0.schema.0.props.contained', false)
        ->assertJsonPath('result.schema.0.schema.0.props.usesFormActions', true);

    $next = fn (string $email) => $this->postJson('/admin/team', [
        'component' => 'invite', 'method' => 'surface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
            'component' => 'form.wizard.nextAction.next', 'method' => 'action', 'state' => ['email' => $email],
            'arguments' => ['currentStepIndex' => 0, 'currentStepKey' => 'form.wizard.contact'],
        ]],
    ]);
    $next('')->assertOk()->assertJsonPath('result.validatedPaths', ['email'])
        ->assertJsonStructure(['result' => ['errors' => ['email']]])->assertJsonMissingPath('result.errors.role');
    $next('ada@example.org')->assertOk()->assertJsonPath('result.result', true);
    $this->postJson('/admin/team', submitDialog('invite', ['role' => 'Editor']))->assertOk()
        ->assertJsonStructure(['result' => ['errors' => ['email']]]);
    expect($sent)->toBeEmpty();

    $data = ['email' => 'ada@example.org', 'role' => 'Editor'];
    $this->postJson('/admin/team', submitDialog('invite', $data))->assertOk();
    expect($sent)->toBe([$data]);
});

it('resolves wizard settings against the dialog draft and clears a replaced modifier', function (): void {
    $invite = Action::make('invite')
        ->steps([Step::make('Contact')->key('contact')->schema([TextInput::make('email')]), Step::make('Access')->key('access')])
        ->startOnStep(Expression::when(Expression::state('email')->is('ada@example.org'), then: 2, otherwise: 1))
        ->skippableSteps(static fn (Action $action, Get $get): bool => $action->getKey() === 'invite' && filled($get('email')))
        ->modifyWizardUsing(static fn (Wizard $wizard): Wizard => $wizard->contained())
        ->modifyWizardUsing(null)
        ->fillForm(static fn (): array => ['email' => 'ada@example.org'])
        ->action(static fn (): null => null);
    Panel::make('admin')->pages([Page::make('team')->content([$invite])])->register();

    $this->postJson('/admin/team', ['component' => 'invite', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])
        ->assertOk()->assertJsonPath('result.schema.0.schema.0.props.startStep', 2)
        ->assertJsonPath('result.schema.0.schema.0.props.skippable', true)
        ->assertJsonPath('result.schema.0.schema.0.props.contained', false);
});

it('prefills existing repeater fields before choosing the first step without replacing sibling rows', function (): void {
    $this->actingAs(new GenericUser(['id' => 7]));
    $projects = Resource::make(Project::class)->actions([CreateAction::make()
        ->steps([
            Step::make('Team')->schema([Repeater::make('members')->defaultItems(2)->schema([TextInput::make('name')->default('Guest')])]),
            Step::make('Review'),
        ])
        ->startOnStep(static fn (Get $get): int => $get('members.0.name') === 'Atlas' ? 2 : 1)
        ->fillForm(['members.0.name' => 'Atlas', 'members.1.name' => Expression::state('manager')])]);
    $create = $projects->getAction('create');
    Panel::make('admin')->resources([$projects])->pages([
        Page::make('projects')->content([$create]),
        Page::make('new')->content([$create->getForm()]),
    ])->register();

    $dialog = $this->postJson('/admin/projects', ['component' => 'create', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])
        ->assertOk()->json('result');
    $page = $this->get('/admin/new', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0');

    foreach ([$dialog['schema'][0], $page] as $form) {
        expect($form['props']['state'])->toMatchArray(['members' => ['0', '1'], 'members.0.name' => 'Atlas', 'members.1.name' => 'Guest'])
            ->and($form['schema'][0]['props']['startStep'])->toBe(2);
    }
    expect($dialog['fill']['form']['members.1.name'])->toBe(['state' => 'manager']);
});

it('validates a retryable create page step without claiming the final submission', function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    DB::statement('create table projects (id integer primary key, name text, owner text)');
    $this->actingAs(new GenericUser(['id' => 7]));
    $projects = Resource::make(Project::class)
        ->actions([CreateAction::make()->retryable()->authorizeResultUsing(static fn (): bool => true)->steps([
            Step::make('Project')->key('project')->schema([TextInput::make('name')->required()]),
            Step::make('Owner')->schema([TextInput::make('owner')->required()]),
        ])])
        ->pages(['index' => ListRecords::route('/')->content(['Projects']), 'create' => CreateRecord::route('/new')]);
    Panel::make('admin')->resources([$projects])->register();

    $url = $this->get('/admin/projects/new', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.requiresRequestId', true)
        ->assertJsonPath('props.page.schema.0.schema.0.type', 'wizard')
        ->assertSee('create.footer.cancel')->json('props.page.methodsUrl');
    $this->postJson($url, [
        'component' => 'create.wizard.nextAction.next', 'method' => 'action', 'state' => ['name' => 'Atlas'],
        'arguments' => ['currentStepIndex' => 0, 'currentStepKey' => 'create.wizard.project'],
    ])->assertOk()->assertJsonPath('validatedPaths', ['name'])->assertJsonPath('result', true);
    expect(Project::count())->toBe(0);

    $submit = ['component' => 'create', 'method' => 'submit', 'state' => ['name' => 'Atlas', 'owner' => 'Ada'], 'arguments' => ['requestId' => 'first']];
    $this->postJson($url, $submit)->assertOk();
    $this->postJson($url, $submit)->assertOk();
    expect(Project::sole()->owner)->toBe('Ada');
});

it('shares dynamic `CreateAction::steps()` with the dialog and page without bypassing validation or authorization', function (string $prefill): void {
    DB::statement('create table projects (id integer primary key, name text, owner text)');
    $this->actingAs(new GenericUser(['id' => 7]));
    $projects = Resource::make(Project::class)->actions([CreateAction::make()
        ->startOnStep(static fn (Get $get): int => $get('name') ? 2 : 1)
        ->skippableSteps(Expression::state('name')->is('Atlas'))
        ->steps(static fn (CreateAction $action): array => [
            Step::make('Project')->key($action->getKey() . '-project')->schema([TextInput::make('name')->required()]),
            Step::make('Owner')->key('owner')->schema([TextInput::make('owner')->required()]),
        ])
        ->fillForm(match ($prefill) {
            'callback' => static fn (): array => ['name' => 'Atlas'],
            'fixed' => ['name' => 'Atlas'],
            'mixed' => ['name' => Expression::value('Atlas'), 'owner' => Expression::state('manager')],
        })
        ->modifyWizardUsing(static fn (Wizard $wizard): Wizard => $wizard->hiddenHeader())]);
    $create = $projects->getAction('create');
    Panel::make('admin')->resources([$projects])->pages([
        Page::make('projects')->content([$create]),
        Page::make('new')->content([$create->getForm()]),
    ])->register();

    $dialog = $this->postJson('/admin/projects', ['component' => 'create', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])
        ->assertOk()->assertSee('createAnother')->json('result.schema.0.schema.0');
    $page = $this->get('/admin/new', ['X-Inertia' => 'true'])->assertOk()->assertSee('createAnother')->json('props.page.schema.0.schema.0');

    foreach ([$dialog, $page] as $wizard) {
        expect($wizard['type'])->toBe('wizard')
            ->and($wizard['props'])->toMatchArray(['startStep' => 2, 'skippable' => true, 'usesFormActions' => true, 'hiddenHeader' => true]);
    }

    $submitPage = fn (array $state) => $this->postJson('/admin/new', [
        'component' => 'create', 'method' => 'submit', 'state' => $state, 'arguments' => (object) [],
    ]);
    $submitPage(['name' => 'Atlas'])->assertOk()->assertJsonStructure(['errors' => ['owner']]);
    $this->postJson('/admin/projects', submitDialog('create', ['name' => '', 'owner' => 'Ada']))->assertOk()
        ->assertJsonStructure(['result' => ['errors' => ['name']]]);
    expect(Project::count())->toBe(0);

    $submitPage(['name' => 'Atlas', 'owner' => 'Ada'])->assertOk();
    $this->postJson('/admin/projects', submitDialog('create', ['name' => 'Meridian', 'owner' => 'Sam']))->assertOk();
    $projects->authorizeCreateUsing(static fn (): bool => false);
    $submitPage(['name' => 'Denied', 'owner' => 'Ada'])->assertNotFound();
    $this->postJson('/admin/projects', submitDialog('create', ['name' => 'Denied', 'owner' => 'Sam']))->assertNotFound();
    expect(Project::pluck('owner', 'name')->all())->toBe(['Atlas' => 'Ada', 'Meridian' => 'Sam']);
})->with(['callback', 'fixed', 'mixed']);
