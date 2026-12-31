<?php

use App\Models\Project;
use App\Models\ProjectBrief;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;

use function Filament\Testing\page;

uses(DatabaseMigrations::class);

beforeEach(function (): void {
    $this->seed();

    // These tests count and edit the projects they create, so start without the seeded samples.
    Task::query()->delete();
    ProjectBrief::query()->delete();
    Project::query()->delete();
});

it('only opens project pages available to the signed-in member', function (): void {
    $member = User::where('email', 'test@example.com')->sole();
    $member->organizations()->forceCreate(['slug' => 'east']);
    $admin = User::where('email', 'admin@example.com')->sole();
    $north = $admin->organizations()->where('slug', 'north')->sole();
    $projects = app('filament.panels.workspace')->getResource('projects')->getUrl(tenant: $north);
    $panel = app('filament.panels.app');
    $templates = $panel->getResource('project-templates')->getUrl();

    page($this, $templates)->response->assertUnauthorized();
    page($this->actingAs($member), $templates)->assertOk();
    page($this, $panel->getResource('organizations')->getUrl())->response->assertForbidden();
    page($this, $projects)->response->assertNotFound();
    page($this->actingAs($admin), $projects)->assertOk();
});

it('validates the project brief and saves it only in the selected workspace', function (): void {
    $admin = User::where('email', 'admin@example.com')->sole();
    page($this->actingAs($admin), '/workspace/north/projects')
        ->assertOk()
        ->assertSchemaExists('project')
        ->fillForm(['name' => 'Launch'])
        ->submitForm()
        ->assertHasFormErrors(['brief.summary'])
        ->assertHasNoFormErrors(['name'])
        ->fillForm(['brief.summary' => 'Open the pier'])
        ->submitForm()
        ->assertHasNoFormErrors();

    $project = Project::sole();
    expect($project->organization_id)->toBe($admin->organizations()->where('slug', 'north')->sole()->id)
        ->and($project->name)->toBe('Launch')
        ->and($project->brief->summary)->toBe('Open the pier');
});

it('edits the remaining task after removing the first one', function (): void {
    page($this->actingAs(User::where('email', 'admin@example.com')->sole()), '/admin/projects')
        ->assertOk()
        ->fillForm(['name' => 'Release', 'tasks.0.name' => 'Draft'])
        ->addRepeaterItem('tasks')
        ->submitForm()
        ->assertHasFormErrors(['tasks.1.name'])
        ->removeRepeaterItem('tasks', 1)
        ->assertHasNoFormErrors()
        ->addRepeaterItem('tasks')
        ->fillForm(['tasks.1.name' => 'Review'])
        ->submitForm()
        ->assertHasNoFormErrors()
        ->removeRepeaterItem('tasks', 0)
        ->assertFormFieldDoesNotExist('tasks.1.name')
        ->assertSchemaStateSet(['tasks.0.name' => 'Review'])
        ->fillForm(['tasks.0.name' => 'Publish'])
        ->submitForm()
        ->assertHasNoFormErrors();

    expect(Task::sole()->name)->toBe('Publish');
});

it('returns the administrator to the requested project page after login', function (): void {
    page($this, '/admin/projects')->assertRedirect('/admin/login');
    page($this, '/admin/login')
        ->fillForm(['email' => 'admin@example.com', 'password' => 'wrong'])
        ->submitForm()
        ->assertHasFormErrors(['email'])
        ->fillForm(['password' => 'password'])
        ->submitForm()
        ->assertHasNoFormErrors()
        ->assertRedirect('/admin/projects');
});

it('registers a workspace and edits only its own profile', function (): void {
    $member = User::where('email', 'test@example.com')->sole();
    page($this->actingAs($member), '/workspace')->assertRedirect('/workspace/new');
    $registration = page($this, '/workspace/new')
        ->assertFormFieldExists('name', static fn (array $props): bool => $props['required'])
        ->submitForm()
        ->assertHasFormErrors(['name' => 'The name field is required.'])
        ->fillForm(['name' => 'East'])
        ->submitForm()
        ->assertHasNoFormErrors();
    $east = $member->organizations()->sole();
    $registration->assertRedirect("/workspace/{$east->slug}/projects/list");

    page($this, "/workspace/{$east->slug}/profile")
        ->assertSchemaStateSet(['name' => 'East'])
        ->fillForm(['name' => 'East studio'])
        ->submitForm()
        ->assertHasNoFormErrors()
        ->assertRedirect("/workspace/{$east->slug}/profile");
    expect($east->refresh()->name)->toBe('East studio');
    page($this, '/workspace/north/profile')->response->assertNotFound();
});
