<?php

use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\DatabaseMigrations;

use function Filament\Testing\page;

uses(DatabaseMigrations::class);

it('opens the new workspace list and keeps profile edits in the original tab until access is revoked', function (): void {
    $this->seed();
    $member = User::where('email', 'test@example.com')->sole();
    $this->actingAs($member)->get('/workspace')->assertRedirect('/workspace/new');
    $registration = $this->get('/workspace/new')->assertOk()->viewData('page')['props']['page']['methodsUrl'];
    $response = $this->postJson($registration, ['name' => 'East', 'slug' => 'new']);
    $east = $member->organizations()->sole();
    expect($east->slug)->not->toBe('new');
    $response->assertRedirect("/workspace/{$east->slug}/projects/list");
    $profile = $this->get("/workspace/{$east->slug}/profile")->assertOk()->viewData('page')['props'];
    expect($profile['panel']['tenantMenu']['tenants'])->toBe([])
        ->and(data_get($profile, 'panel.tenantMenu.groups.*.*.key'))->toBe(['profile', 'register']);

    $west = $member->organizations()->forceCreate(['slug' => 'west', 'name' => 'West']);
    $list = $this->get("/workspace/{$east->slug}/projects/list")->assertOk()->viewData('page')['props'];
    expect(data_get($list, 'page.headerActions.*.props.label'))->not->toContain('New project');
    $this->get("/workspace/{$east->slug}/projects/create")->assertForbidden();
    $this->get($list['panel']['tenantMenu']['tenants'][0]['url'])->assertOk();
    $url = $profile['page']['methodsUrl'];
    $this->postJson($url, ['name' => 'East studio'])->assertRedirect("/workspace/{$east->slug}/profile");
    expect($east->refresh()->name)->toBe('East studio')->and($west->refresh()->name)->toBe('West');

    $east->user_id = User::where('email', 'admin@example.com')->sole()->id;
    $east->save();
    $this->postJson($url, ['name' => 'Lost access'])->assertNotFound();
    expect($east->refresh()->name)->toBe('East studio');
});

it('shares templates with members but only lists an administrator’s own organizations', function (): void {
    $this->seed();
    $member = User::where('email', 'test@example.com')->sole();
    $member->organizations()->forceCreate(['slug' => 'east']);

    $this->get('/app/project-templates')->assertUnauthorized();
    $templates = $this->actingAs($member)->get('/app/project-templates')->assertOk()->viewData('page')['props'];
    expect(data_get($templates, 'page.schema.0.props.records.*.cells.0.props.state'))->toBe(['Design review', 'Product launch', 'Team retreat'])
        ->and(data_get($templates, 'panel.navigation.0.items.*.label'))->not->toContain('Workspaces');
    $this->get('/app/organizations')->assertForbidden();
    $this->postJson('/app/organizations', ['component' => 'organizations', 'method' => 'getRecords'])->assertForbidden();

    $admin = User::where('email', 'admin@example.com')->sole();
    $organizations = $this->actingAs($admin)->get('/app/organizations')->assertOk()->viewData('page')['props'];
    expect(data_get($organizations, 'page.title'))->toBe('Workspaces');
    $records = data_get($organizations, 'page.schema.0.props.records');
    expect(data_get($records, '*.cells.0.props.state'))->toBe(['north', 'south']);
    $this->postJson('/app/organizations', [
        'component' => 'organizations', 'method' => 'openRecord', 'arguments' => ['key' => $records[1]['key']],
    ])->assertOk()->assertJsonPath('result', url('/workspace/south/projects/list'));
});

it('keeps membership roles separate from workspace access', function (): void {
    $this->seed();
    $admin = User::where('email', 'admin@example.com')->sole();
    $colleague = User::where('email', 'colleague@example.com')->sole();
    $workspaces = page($this->actingAs($admin), '/app/organizations');

    foreach (['north' => 'manager', 'south' => 'manager'] as $slug => $role) {
        $workspace = $admin->organizations()->where('slug', $slug)->sole();
        $workspaces->callAction(TestAction::make('attach')->table($workspace), data: ['recordId' => (string) $colleague->id, 'role' => $role])
            ->assertHasNoActionErrors();
        $this->assertDatabaseHas('organization_user', ['organization_id' => $workspace->getKey(), 'user_id' => $colleague->id, 'role' => $role]);
    }

    $this->actingAs($colleague)->get('/workspace/north/projects')->assertNotFound();

    $north = $admin->organizations()->where('slug', 'north')->sole();
    $south = $admin->organizations()->where('slug', 'south')->sole();
    $edit = TestAction::make('edit')->table($colleague);

    // The edit form changes only the membership, never the shared account's name.
    page($this->actingAs($admin), "/app/organizations/{$south->getKey()}")
        ->assertTableColumnStateSet('pivot.role', 'manager', $colleague)
        ->mountAction($edit)
        ->assertSchemaStateSet(['pivot.role' => 'manager'])
        ->assertFormFieldExists('pivot.role')
        ->assertFormFieldDoesNotExist('name')
        ->unmountAction()
        ->callAction($edit, data: ['pivot.role' => 'contributor'])
        ->assertHasNoActionErrors()
        ->callAction('attach', data: ['recordId' => (string) $admin->id, 'role' => 'manager'])
        ->assertHasNoActionErrors();

    $this->assertDatabaseHas('organization_user', ['organization_id' => $north->getKey(), 'user_id' => $colleague->id, 'role' => 'manager'])
        ->assertDatabaseHas('organization_user', ['organization_id' => $south->getKey(), 'user_id' => $colleague->id, 'role' => 'contributor'])
        ->assertDatabaseHas('organization_user', ['organization_id' => $south->getKey(), 'user_id' => $admin->id, 'role' => 'manager']);
    expect($colleague->refresh()->name)->toBe('Demo Colleague');
});
