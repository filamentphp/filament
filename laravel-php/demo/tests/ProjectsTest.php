<?php

use App\Models\Project;
use App\Models\ProjectBrief;
use App\Models\Task;
use App\Models\User;
use Filament\Facades\FilamentRealtime;

// These tests count and edit the projects they create, so start without the seeded samples.
beforeEach(function (): void {
    Task::query()->delete();
    ProjectBrief::query()->delete();
    Project::query()->delete();
});

it('rechecks the signed-in administrator on shared project joins and refreshes', function (): void {
    $shared = Project::forceCreate(['name' => 'Shared plan', 'owner' => 'other']);
    config([
        'app.shared_project' => $shared->id,
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb' => ['driver' => 'reverb', 'app_id' => 'test', 'key' => 'test-key', 'secret' => 'test-secret'],
    ]);
    FilamentRealtime::observe(Project::class);

    $admin = User::where('email', 'admin@example.com')->sole();
    $page = $this->get('/admin/projects')->assertOk()->viewData('page');
    $request = [
        'component' => 'summary',
        'arguments' => ['scope' => $page['props']['page']['schema'][0]['realtime']['scope'], 'socketId' => '12.34'],
    ];
    $refresh = ['method' => 'filament:refreshSubject', ...$request];
    $join = ['method' => 'filament:authorizeRealtime', ...$request];
    $this->postJson('/admin/projects', $join)->assertOk()->assertJsonStructure(['result' => ['auth']]);
    $this->postJson('/admin/projects', $refresh)->assertOk()->assertJsonPath('result.schema.0.props.content', 'Shared plan');

    $this->post('/admin/logout')->assertRedirect('/admin/login');
    $this->postJson('/admin/projects', $join)->assertUnauthorized();
    $this->postJson('/admin/projects', $refresh)->assertUnauthorized();

    $other = $admin->replicate();
    $other->email = 'other@example.com';
    $other->saveOrFail();
    $this->actingAs($other);
    $this->get('/admin/projects')->assertOk();
    $this->postJson('/admin/projects', $join)->assertNotFound();
    $this->postJson('/admin/projects', $refresh)->assertNotFound();

    $admin->is_admin = false;
    $admin->saveOrFail();
    $this->actingAs($admin);
    $this->postJson('/admin/projects', $join)->assertForbidden();
    $this->postJson('/admin/projects', $refresh)->assertForbidden();
});

it('keeps workspace projects out of the shared summary and the session editor', function (): void {
    $workspace = Project::forceCreate(['name' => 'Workspace plan', 'owner' => 'visitor', 'organization_id' => User::where('email', 'admin@example.com')->sole()->organizations()->firstOrFail()->id]);
    config(['app.shared_project' => $workspace->id]);
    $this->withSession(['project-owner' => 'visitor']);
    $this->get('/admin/projects')->assertOk()->assertDontSee('Workspace plan');
    $this->withSession(['project-id' => $workspace->id])->get('/admin/projects')->assertNotFound();
});

it('can still save a private draft after the shared project disappears', function (): void {
    $shared = new Project;
    $shared->forceFill(['name' => 'Shared plan', 'owner' => 'other'])->saveOrFail();
    config(['app.shared_project' => $shared->id]);
    FilamentRealtime::observe(Project::class);

    $page = $this->get('/admin/projects')->assertOk()->viewData('page');
    $summary = $this->get('/admin/projects', ['X-Inertia' => 'true', 'X-Inertia-Version' => $page['version']])
        ->assertOk()->json('props.page.schema.0');
    expect($summary['schema'][0]['props']['content'])->toBe('Shared plan');
    $shared->delete();
    $this->postJson('/admin/projects', [
        'component' => 'summary', 'method' => 'filament:refreshSubject', 'arguments' => ['scope' => $summary['realtime']['scope']],
    ])->assertNotFound();
    $this->postJson('/admin/projects', [
        'component' => 'project', 'method' => 'submit', 'state' => ['name' => 'Private draft', 'tasks' => []],
    ])->assertOk()->assertJsonMissingPath('errors');
    expect(Project::sole()->name)->toBe('Private draft');
});

/** @return array<string, mixed> */
function loadProjectForm(): array
{
    $page = test()->get('/admin/projects')->assertOk();

    return test()->get('/admin/projects', ['X-Inertia' => 'true', 'X-Inertia-Version' => $page->viewData('page')['version']])
        ->assertOk()->json('props.page.schema.0.schema.0.props');
}

/**
 * @param  array<string, mixed>  $form
 * @return array<string, mixed>
 */
function projectEdit(array $form): array
{
    return ['component' => 'project', 'method' => 'submit', 'editBaseline' => $form['editBaseline']];
}

it('keeps the brief open in each organization while sharing the template catalogue', function (): void {
    $this->get('/workspace')->assertRedirect('/workspace/north/projects');
    $north = $this->get('/workspace/north/projects')->assertOk()->viewData('page')['props']['page'];
    $south = $this->get('/workspace/south/projects')->assertOk()->viewData('page')['props']['page'];

    foreach ([$north, $south] as $page) {
        expect(data_get($page, 'schema.1.schema.0.props.content'))->toBe('Product launch · Design review · Team retreat');
    }

    $save = fn (array $page, string $name, string $summary) => $this->postJson($page['methodsUrl'], [
        'component' => 'project', 'method' => 'submit', 'state' => ['name' => $name, 'brief.summary' => $summary],
    ])->assertOk()->assertJsonMissingPath('errors');
    $save($south, 'Orchard', 'Harvest');
    $save($north, 'Harbour', 'Opening day');
    $save($north, 'Harbour', 'Open the pier');

    expect(Project::count())->toBe(2)
        ->and(Project::whereRelation('organization', 'slug', 'north')->sole()->brief->summary)->toBe('Open the pier')
        ->and(Project::whereRelation('organization', 'slug', 'south')->sole()->brief->summary)->toBe('Harvest');

    foreach (['north' => 'Harbour', 'south' => 'Orchard'] as $slug => $name) {
        $list = $this->get("/workspace/{$slug}/projects/list")->assertOk()->viewData('page')['props']['page'];
        expect(data_get($list, 'schema.0.props.records.*.cells.0.props.state'))->toBe([$name]);

        $page = $this->get(data_get($list, 'headerActions.0.props.url'))->assertOk()->viewData('page')['props']['page'];
        $response = $this->postJson($page['methodsUrl'], [
            'component' => 'create', 'method' => 'submit', 'arguments' => ['requestId' => 'new-project'],
            'state' => ['name' => 'New project', 'brief.summary' => $name, 'owner' => 'forged', 'organization_id' => 99],
        ])->assertOk()->assertJsonPath('notifications.0.title', 'Created');

        $created = Project::whereRelation('organization', 'slug', $slug)->where('name', 'New project')->sole();
        $edit = url("/workspace/{$slug}/projects/{$created->id}/edit");
        $response->assertJsonPath('actionSuccess.redirectUrl', $edit);
        $editor = $this->get($edit)->assertOk()->viewData('page')['props']['page'];
        expect($editor['title'])->toBe('Edit New project')
            ->and($editor['schema'][0]['props']['state']->{'brief.summary'})->toBe($name);
        expect($created->owner)->toBe((string) User::where('email', 'admin@example.com')->sole()->id)
            ->and($created->brief->summary)->toBe($name);
    }
});

it('limits inbox follow-ups, destinations and writes to the current workspace and owner', function (): void {
    $user = User::where('email', 'admin@example.com')->sole();
    $project = Project::forceCreate(['owner' => $user->id, 'organization_id' => $user->organizations()->where('slug', 'north')->sole()->id, 'name' => 'Harbour']);
    $inbox = '/workspace/north/inbox';
    $method = static fn (string $name): array => ['component' => "inbox.call-{$project->id}.{$name}", 'method' => 'action'];
    $south = $this->get('/workspace/south/inbox')->assertOk()->assertDontSee('Harbour')->viewData('page')['props']['page']['methodsUrl'];
    $this->get("/workspace/south/projects?project={$project->id}")->assertNotFound();
    $this->postJson($south, $method('complete'))->assertNotFound();
    $north = $this->get($inbox)->assertOk()->assertSee('Follow up on Harbour')->viewData('page')['props']['page']['methodsUrl'];
    $this->postJson($north, $method('assignToMe'))->assertOk();
    expect($project->refresh()->follow_up)->toBe('owner');
    $this->postJson($north, $method('assignToSales'))->assertOk();
    expect($project->refresh()->follow_up)->toBe('sales');
    $project->forceFill(['owner' => 'other'])->save();
    $this->get($inbox)->assertOk()->assertDontSee('Harbour');
    $this->postJson($north, $method('complete'))->assertNotFound();
    $project->forceFill(['owner' => $user->id])->save();
    $this->postJson($north, $method('complete'))->assertOk();
    expect($project->refresh()->follow_up)->toBe('completed');
    $this->get($inbox)->assertOk()->assertDontSee('Harbour');
});

it('creates a project with owned tasks and continues editing through a server session', function (): void {
    $this->withSession(['project-owner' => 'visitor']);
    $created = $this->postJson('/admin/projects', ['component' => 'project', 'method' => 'submit', 'state' => [
        'name' => 'Release checklist', 'owner' => 'forged', 'tasks' => ['new'], 'tasks.new.name' => 'Review the changelog',
    ]])->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('submitted.state.name', 'Release checklist');
    $project = Project::sole();
    $task = Task::sole();
    expect($project->owner)->toBe('visitor')->and($task->project_id)->toBe($project->id);
    expect(session('project-id'))->toBe($project->id);

    // A concurrent refresh can save the session as it was before the first save.
    session()->forget('project-id');
    $this->postJson('/admin/projects', [...projectEdit($created->json('submitted')), 'state' => [
        'name' => 'Release preparation', 'id' => 999, 'tasks' => ['new', 'retained'],
        'tasks.retained._record' => $task->id, 'tasks.retained.name' => 'Approve the changelog', 'tasks.new.name' => 'Publish release notes',
    ]])->assertOk()->assertJsonMissingPath('errors');
    expect(Project::count())->toBe(1)->and($project->fresh()->name)->toBe('Release preparation')
        ->and($task->fresh()->name)->toBe('Approve the changelog')->and(Task::count())->toBe(2);
    $form = loadProjectForm();
    $state = $form['state'];
    expect($state['tasks.0.name'])->toBe('Publish release notes')
        ->and($state['tasks.1._record'])->toBe($task->id)->and($state['tasks.1.name'])->toBe('Approve the changelog');
    $tables = $this->get('/admin/tables')->assertOk()->viewData('page')['props']['page']['schema'];
    expect(data_get($tables, '3.schema.0.props.records.0.cells.0.props.state'))->toBe('Release preparation')
        ->and(data_get($tables, '4.schema.0.props.records.0.cells.1.props.state'))->toBe('Publish release notes');

    $this->postJson('/admin/projects', [...projectEdit($form), 'state' => ['name' => 'Release preparation', 'tasks' => []]])->assertOk();
    expect(Task::count())->toBe(0);
});

it('loads and persists an optional brief while rolling back a denied conditional deletion', function (): void {
    $this->withSession(['project-owner' => 'visitor']);
    $state = ['name' => 'Release checklist', 'tasks' => [], 'brief.summary' => ''];
    $created = $this->postJson('/admin/projects', ['component' => 'project', 'method' => 'submit', 'state' => $state])
        ->assertOk()->assertJsonMissingPath('errors');
    $project = Project::sole();
    expect(ProjectBrief::count())->toBe(0);
    $submit = fn (array $form, string $summary, string $name = 'Release checklist') => $this->postJson('/admin/projects', [
        ...projectEdit($form), 'state' => ['name' => $name, 'tasks' => [], 'brief.summary' => $summary],
    ]);
    $submit($created->json('submitted'), 'Coordinate the December launch')->assertOk()->assertJsonMissingPath('errors');
    $brief = ProjectBrief::sole();
    expect($brief->getAttribute('project_id'))->toBe($project->id)->and($brief->summary)->toBe('Coordinate the December launch');

    $loaded = loadProjectForm();
    expect($loaded['state']['brief.summary'])->toBe('Coordinate the December launch');
    $saved = $submit($loaded, 'Coordinate the January launch')->assertOk()->assertJsonMissingPath('errors')->json('submitted');
    expect(ProjectBrief::count())->toBe(1)->and($brief->fresh()->summary)->toBe('Coordinate the January launch');

    $brief->is_locked = true;
    $brief->saveOrFail();
    $submit($saved, '', 'Must roll back')->assertOk()->assertJsonPath('conflict.reason', 'structure');
    $submit(loadProjectForm(), '', 'Must roll back')->assertForbidden()->assertHeader('X-Filament-Edit-Refusal', 'operation');
    expect($project->fresh()->name)->toBe('Release checklist')->and($brief->fresh()->summary)->toBe('Coordinate the January launch');
    $this->assertDatabaseCount('filament_history', 1);
    $this->get('/admin/projects')->assertOk()->assertSee('Release checklist')->assertDontSee('Must roll back');
    $brief->is_locked = false;
    $brief->saveOrFail();
    $submit(loadProjectForm(), '')->assertOk()->assertJsonStructure(['submitted']);
    expect(ProjectBrief::count())->toBe(0)->and(Project::count())->toBe(1);
});

it('does not guess which project to edit when the session lost its selection', function (): void {
    Project::forceCreate(['owner' => 'visitor', 'name' => 'First']);
    Project::forceCreate(['owner' => 'visitor', 'name' => 'Second']);
    $this->withSession(['project-owner' => 'visitor']);
    $this->postJson('/admin/projects', ['component' => 'project', 'method' => 'submit', 'state' => [
        'name' => 'Changed', 'tasks' => [],
    ]])->assertNotFound();
    expect(Project::orderBy('id')->pluck('name')->all())->toBe(['First', 'Second']);
});

it('rejects foreign task selectors and revoked project ownership without partial writes', function (): void {
    $project = new Project;
    $project->forceFill(['name' => 'Mine', 'owner' => 'visitor'])->saveOrFail();
    $other = new Project;
    $other->forceFill(['name' => 'Other', 'owner' => 'other'])->saveOrFail();
    $task = new Task;
    $task->name = 'Foreign';
    $other->tasks()->save($task);
    $this->withSession(['project-owner' => 'visitor', 'project-id' => $project->id]);
    $submit = projectEdit(loadProjectForm());
    $this->postJson('/admin/projects', [...$submit, 'state' => [
        'name' => 'Must roll back', 'tasks' => ['foreign'], 'tasks.foreign._record' => $task->id, 'tasks.foreign.name' => 'Forged',
    ]])->assertNotFound();
    expect($project->fresh()->name)->toBe('Mine')->and($task->fresh()->name)->toBe('Foreign');
    $project->owner = 'revoked';
    $project->saveOrFail();
    $this->get('/admin/projects')->assertNotFound();
    $this->postJson('/admin/projects', [...$submit, 'state' => ['name' => 'Revoked', 'tasks' => []]])->assertNotFound();
    expect($project->fresh()->name)->toBe('Mine');
});

it('replicates a workspace project with a renamed copy of its brief', function (): void {
    $user = User::where('email', 'admin@example.com')->sole();
    $project = Project::forceCreate(['owner' => $user->id, 'organization_id' => $user->organizations()->where('slug', 'north')->sole()->id, 'name' => 'Harbour']);
    $project->brief()->forceCreate(['summary' => 'Open the pier']);
    $edit = "/workspace/north/projects/{$project->id}/edit";
    $page = $this->get($edit)->assertOk()->viewData('page')['props']['page'];
    $button = collect($page['headerActions'])->firstWhere('props.actionName', 'replicate');
    $modal = $this->postJson($page['methodsUrl'], ['component' => $button['key'], 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])
        ->assertOk()->assertJsonPath('result.schema.1.schema.0.props.color', 'primary');
    $state = $modal->json('result.schema.0.props.state');
    expect($state)->toMatchArray(['name' => 'Harbour (copy)', 'brief.summary' => 'Open the pier']);

    $response = $this->postJson($page['methodsUrl'], ['component' => $button['key'], 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => [...$state, 'brief.summary' => 'Open the marina'], 'arguments' => (object) [],
    ]]])->assertOk()->assertJsonPath('notifications.0.title', 'Replicated');

    $copy = Project::where('name', 'Harbour (copy)')->sole();
    $response->assertJsonPath('result.actionSuccess.redirectUrl', url("/workspace/north/projects/{$copy->id}/edit"));
    expect($copy->organization_id)->toBe($project->organization_id)
        ->and($copy->brief->summary)->toBe('Open the marina')
        ->and($project->refresh()->brief->summary)->toBe('Open the pier');
});
