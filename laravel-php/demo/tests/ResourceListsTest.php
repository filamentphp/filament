<?php

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;

uses(DatabaseMigrations::class);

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

    $admin = User::where('is_admin', true)->sole();
    $organizations = $this->actingAs($admin)->get('/app/organizations')->assertOk()->viewData('page')['props'];
    expect(data_get($organizations, 'page.title'))->toBe('Workspaces');
    $records = data_get($organizations, 'page.schema.0.props.records');
    expect(data_get($records, '*.cells.0.props.state'))->toBe(['north', 'south']);
    $this->postJson('/app/organizations', [
        'component' => 'organizations', 'method' => 'openRecord', 'arguments' => ['key' => $records[1]['key']],
    ])->assertOk()->assertJsonPath('result', url('/workspace/south/projects/list'));
});
