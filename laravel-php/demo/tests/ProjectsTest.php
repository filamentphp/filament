<?php

use App\Models\Project;
use App\Models\ProjectBrief;
use App\Models\Task;
use Illuminate\Foundation\Testing\DatabaseMigrations;

uses(DatabaseMigrations::class);

function loadProjectForm(): array
{
    $page = test()->get('/admin/projects')->assertOk();

    return test()->get('/admin/projects', ['X-Inertia' => 'true', 'X-Inertia-Version' => $page->viewData('page')['version']])
        ->assertOk()->json('props.page.schema.0.schema.0.props');
}

function projectEdit(array $form): array
{
    return ['component' => 'project', 'method' => 'submit', 'editBaseline' => $form['editBaseline']];
}

it('creates a project with owned tasks and continues editing through a server session', function (): void {
    $this->withSession(['project-owner' => 'visitor']);
    $created = $this->postJson('/admin/projects', ['component' => 'project', 'method' => 'submit', 'state' => [
        'name' => 'Release checklist', 'owner' => 'forged', 'tasks' => ['new'], 'tasks.new.name' => 'Review the changelog',
    ]])->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('submitted.state.name', 'Release checklist');
    $project = Project::sole();
    $task = Task::sole();
    expect($project->owner)->toBe('visitor')->and($task->project_id)->toBe($project->id);
    expect(session('project-id'))->toBe($project->id);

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
    $brief->is_locked = false;
    $brief->saveOrFail();
    $submit(loadProjectForm(), '')->assertOk()->assertJsonStructure(['submitted']);
    expect(ProjectBrief::count())->toBe(0)->and(Project::count())->toBe(1);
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
