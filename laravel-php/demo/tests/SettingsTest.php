<?php

use Illuminate\Support\Facades\Cache;

it('loads defaults and caches settings without the mail secret or inactive fields', function (): void {
    $page = $this->get('/admin/settings')->assertOk()->viewData('page');
    $load = fn () => $this->get('/admin/settings', ['X-Inertia' => 'true', 'X-Inertia-Version' => $page['version']])
        ->assertOk()->json('props.page.schema.0');
    $form = $load();
    expect($form['props']['state'])->toMatchArray([
        'site_name' => 'Filament Demo', 'keywords' => ['admin', 'laravel'], 'contact_by' => 'email', 'mail_authentication' => 'password', 'tags' => [], 'members' => [],
    ])->and($form['schema'][0]['type'])->toBe('presence')
        ->and($form['schema'][1]['schema'][2]['type'])->toBe('tags-input')
        ->and($form['schema'][1]['schema'][3]['type'])->toBe('rating')
        ->and($form['schema'][1]['schema'][3]['props']['stars'])->toBe(5);

    $this->postJson('/admin/settings', [
        'component' => 'settings.owner', 'method' => 'search', 'arguments' => ['search' => 'hamilton'],
    ])->assertOk()->assertExactJson(['result' => [['value' => '6', 'label' => 'Margaret Hamilton']]]);

    $this->postJson('/admin/settings', ['component' => 'settings', 'method' => 'submit', 'state' => [
        'site_name' => 'Studio', 'contact_by' => 'phone', 'contact' => '0123456789', 'agency_contact' => 'Hidden',
        'country' => 'gb', 'city' => 'London', 'owner' => '6', 'tags' => ['releases'], 'satisfaction' => 4,
        'members' => ['first'], 'members.first.name' => 'Ada', 'members.first.links' => ['homepage'],
        'members.first.links.homepage.url' => 'https://example.com',
        'billing_type' => 'company', 'company_name' => 'Studio Ltd', 'billing_name' => 'Inactive',
        'mail_authentication' => 'token', 'mail_secret' => 'not-for-storage',
    ]])->assertOk()->assertJsonMissingPath('errors');

    expect(Cache::get('admin.settings'))->not->toHaveKeys(['agency_contact', 'billing_name', 'mail_secret']);
    $this->flushSession();
    expect($load()['props']['state'])->toMatchArray([
        'site_name' => 'Studio', 'city' => 'London', 'owner' => '6', 'tags' => ['releases'], 'satisfaction' => 4,
        'company_name' => 'Studio Ltd', 'mail_authentication' => 'token', 'mail_secret' => '',
        'members.0.links.0.url' => 'https://example.com',
    ]);
});

it('validates ratings, contact details, location, tags and billing before saving', function (): void {
    $this->postJson('/admin/settings', ['component' => 'settings', 'method' => 'submit', 'state' => [
        'site_name' => 'Studio', 'country' => 'fr', 'city' => 'London', 'tags' => ['releases'], 'satisfaction' => 6,
        'contact_by' => 'email', 'contact' => 'not an email', 'agency' => 'Studio', 'billing_type' => 'person',
    ]])->assertOk()->assertJsonStructure(['errors' => ['satisfaction', 'city', 'tags', 'contact', 'agency_contact', 'billing_name']]);

    expect(Cache::has('admin.settings'))->toBeFalse();
});

it('clears the city when the country changes', function (): void {
    $this->postJson('/admin/settings', [
        'component' => 'settings', 'method' => 'afterStateUpdated', 'updated' => ['country'],
        'old' => ['country' => 'gb'], 'state' => ['country' => 'fr', 'city' => 'London'],
    ])->assertOk()->assertJsonPath('state.city', null);
});
