<?php

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;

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
