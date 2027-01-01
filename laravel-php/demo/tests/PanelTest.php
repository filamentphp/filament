<?php

use App\Models\User;
use Filament\Page;
use Filament\Panel;
use Illuminate\Support\Facades\Vite;

it('renders the shared panel page and only loads its selected theme', function (): void {
    $response = $this->get('/admin/dashboard')->assertOk()
        ->assertViewHas('filament.theme', 'resources/css/filament/admin/theme.css')
        ->assertViewHas('filament.page', 'node_modules/@filament-hq/ui/react/pages/page.tsx')
        ->assertSee(Vite::asset('resources/css/filament/admin/theme.css'), escape: false)
        ->assertDontSee(Vite::asset('resources/css/app.css'), escape: false);

    $this->get('/admin/site', [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $response->viewData('page')['version'],
    ])
        ->assertOk()
        ->assertJsonPath('component', 'filament/Page')
        ->assertJsonPath('props.panel.sidebarCollapsibleOnDesktop', true)
        ->assertJsonPath('props.panel.navigation.1.collapsed', true)
        ->assertJsonPath('props.panel.navigation.3.label', 'Settings')
        ->assertJsonPath('props.panel.navigation.3.icon', 'heroicon-o-cog-6-tooth')
        ->assertJsonPath('props.panel.navigation.3.items.0.active', true)
        ->assertJsonPath('props.page.schema.0.props.heading', 'Site settings');

    $this->get('/')->assertOk()
        ->assertSee(Vite::asset('resources/css/app.css'), escape: false)
        ->assertDontSee(Vite::asset('node_modules/@filament-hq/ui/core/theme.css'), escape: false);
});

it('loads an application theme when the panel selects it with `viteTheme()`', function (): void {
    Panel::make('branded')
        ->viteTheme('resources/css/app.css')
        ->pages([Page::make('dashboard')])
        ->register();

    $this->get('/branded/dashboard')->assertOk()
        ->assertViewHas('filament.theme', 'resources/css/app.css')
        ->assertViewHas('filament.page', 'node_modules/@filament-hq/ui/react/pages/page.tsx')
        ->assertSee(Vite::asset('resources/css/app.css'), escape: false)
        ->assertDontSee(Vite::asset('node_modules/@filament-hq/ui/core/theme.css'), escape: false);
});

it('saves the sections example independently of the billing page', function (): void {
    $page = $this->get('/admin/sections')->assertOk();
    $data = ['presentation' => 'aside', 'billing_email' => 'finance@example.com', 'reference' => 'ACME-1234'];

    $this->postJson('/admin/sections', ['component' => 'billing', 'method' => 'submit', 'state' => $data])
        ->assertOk()->assertJsonPath('submitted.state', $data)->assertSessionMissing('billing');

    $this->get('/admin/sections', ['X-Inertia' => 'true', 'X-Inertia-Version' => $page->viewData('page')['version']])
        ->assertOk()->assertJsonPath('props.page.schema.3.props.state', $data);
});

it('runs live hooks, displays native validation errors and reloads session-backed settings', function (): void {
    $this->postJson('/admin/site', [
        'component' => 'settings', 'method' => 'afterStateUpdated', 'updated' => ['site_name'],
        'old' => ['site_name' => 'Acme Studio'],
        'state' => ['site_name' => 'North Studio', 'slug' => 'acme-studio', 'support_email' => 'hello@example.com'],
    ])->assertOk()->assertJsonPath('state.slug', 'north-studio')
        ->assertJsonPath('schema.3.props.state', 'North Studio')
        ->assertJsonPath('schema.3.expressions.state.entryState.0.state', 'site_name')
        ->assertJsonPath('schema.4.props.state', 'Customers can contact you by email.');

    $this->postJson('/admin/site', [
        'component' => 'settings', 'method' => 'submit',
        'state' => ['site_name' => 'admin', 'slug' => 'admin', 'support_email' => 'hello@example.com'],
    ])->assertOk()->assertJsonStructure(['errors' => ['site_name']])->assertSessionMissing('site-settings');

    $this->postJson('/admin/site', [
        'component' => 'settings', 'method' => 'submit',
        'state' => ['site_name' => 'North Studio', 'slug' => 'north-studio', 'support_email' => 'hello@example.com', 'brand_color' => 'blue'],
    ])->assertOk()->assertJsonStructure(['errors' => ['brand_color']])->assertSessionMissing('site-settings');

    $this->postJson('/admin/site', [
        'component' => 'settings', 'method' => 'submit',
        'state' => ['site_name' => 'North Studio', 'slug' => 'North Studio', 'support_email' => 'hello@example.com'],
    ])->assertOk()->assertJsonPath('errors.slug', 'Use lowercase letters, numbers and single dashes.')->assertSessionMissing('site-settings');

    $this->postJson('/admin/site', [
        'component' => 'settings', 'method' => 'submit',
        'state' => ['site_name' => 'North Studio', 'slug' => 'north-studio', 'support_email' => 'team@example.com', 'brand_color' => '#16a34a'],
    ])->assertOk()->assertJsonPath('submitted.state.site_name', 'North Studio')->assertSessionHas('site-settings', [
        'site_name' => 'North Studio', 'slug' => 'north-studio', 'support_email' => 'team@example.com', 'brand_color' => '#16a34a',
    ]);

    $this->postJson('/admin/site', [
        'component' => 'settings', 'method' => 'submit',
        'state' => ['site_name' => 'North Studio', 'slug' => 'north-studio', 'support_email' => '', 'support_phone' => ''],
    ])->assertOk()->assertJsonStructure(['errors' => ['support_phone']]);

    $this->postJson('/admin/site', [
        'component' => 'settings', 'method' => 'submit',
        'state' => ['site_name' => 'North Studio', 'slug' => 'north-studio', 'support_email' => '', 'support_phone' => '+44 20 7946 0000'],
    ])->assertOk()->assertJsonPath('submitted.state.support_phone', '+44 20 7946 0000')
        ->assertJsonPath('submitted.schema.4.props.state', null)
        ->assertJsonPath('submitted.schema.4.props.placeholder', 'Customers can contact you by phone.')
        ->assertJsonMissingPath('submitted.state.contact_method')
        ->assertSessionHas('site-settings.support_phone', '+44 20 7946 0000');
});

it('searches reviewers and saves only valid publication choices to the session', function (): void {
    $page = $this->get('/admin/publishing')->assertOk();

    $this->postJson('/admin/publishing', [
        'component' => 'publishing.reviewer', 'method' => 'search', 'arguments' => ['search' => 'Grace'],
    ])->assertOk()->assertExactJson(['result' => [['value' => '3', 'label' => 'Grace Hopper']]]);

    $data = ['status' => 'review', 'visibility' => 'unlisted', 'country' => 'fr', 'city' => 'paris', 'topics' => ['guides', 'news'], 'reviewer' => '3'];
    $this->postJson('/admin/publishing', [
        'component' => 'publishing', 'method' => 'submit', 'state' => [...$data, 'status' => 'published', 'visibility' => 'secret', 'city' => 'london', 'reviewer' => '99'],
    ])->assertOk()->assertJsonPath('errors', [
        'status' => 'The selected status is invalid.', 'visibility' => 'The selected visibility is invalid.', 'city' => 'The selected city is invalid.', 'reviewer' => 'The selected reviewer is invalid.',
    ])->assertSessionMissing('publication');

    $this->postJson('/admin/publishing', ['component' => 'publishing', 'method' => 'submit', 'state' => $data])
        ->assertOk()->assertJsonMissingPath('errors')->assertSessionHas('publication', $data);
    $this->get('/admin/publishing', ['X-Inertia' => 'true', 'X-Inertia-Version' => $page->viewData('page')['version']])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.state', $data)
        ->assertJsonPath('props.page.schema.0.schema.0.schema.5.props.optionLabels.3', 'Grace Hopper');
});

it('saves nested teams as ordered lists and reloads them with fresh item keys', function (): void {
    $page = $this->get('/admin/teams')->assertOk();
    $this->postJson('/admin/teams', ['component' => 'teams', 'method' => 'submit', 'state' => [
        'teams' => ['support', 'engineering'], 'teams.support.name' => 'Support', 'teams.support.members' => [],
        'teams.engineering.name' => 'Engineering', 'teams.engineering.members' => ['ada'],
        'teams.engineering.members.ada.name' => 'Ada Lovelace', 'teams.engineering.members.ada.role' => 'lead',
    ]])->assertOk()->assertJsonMissingPath('errors')->assertSessionHas('workspace-teams', [
        'teams' => [['name' => 'Support', 'members' => []], ['name' => 'Engineering', 'members' => [['name' => 'Ada Lovelace', 'role' => 'lead']]]],
    ]);
    $response = $this->get('/admin/teams', ['X-Inertia' => 'true', 'X-Inertia-Version' => $page->viewData('page')['version']])->assertOk();
    expect($response->json('props.page.schema.0.schema.0.props.state'))->toBe([
        'teams' => ['0', '1'], 'teams.0.name' => 'Support', 'teams.0.members' => [], 'teams.1.name' => 'Engineering',
        'teams.1.members' => ['0'], 'teams.1.members.0.name' => 'Ada Lovelace', 'teams.1.members.0.role' => 'lead',
    ]);
});

it('previews the submitted email unless preparing another invitation', function (): void {
    $email = 'ada@example.com';
    $invite = fn (array $arguments) => $this->postJson('/admin/teams', [
        'component' => 'shortcuts.tools.invite', 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) $arguments, 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['email' => $email], 'arguments' => (object) $arguments,
        ]],
    ])->assertOk()->assertJsonPath('result.result', $email);

    $invite(['repeat' => true])->assertJsonMissingPath('result.replacement');
    $response = $invite([])
        ->assertJsonPath('result.replacement', ['action' => 'review', 'arguments' => ['email' => $email]]);

    $this->postJson('/admin/teams', [
        'component' => 'shortcuts.tools.review', 'method' => 'prepareSurface',
        'arguments' => ['surface' => 'modal', 'mount' => $response->json('result.replacement.arguments')],
    ])->assertOk()->assertJsonPath('result.schema.0.props.content', 'Prepared for ' . $email);
});

it('opens the product selected in global search', function (): void {
    $url = $this->postJson('/admin/dashboard', [
        'component' => 'filament:globalSearch', 'method' => 'getResults', 'arguments' => ['search' => 'desk'],
    ])->assertOk()
        ->assertJsonPath('result.0.results.1.title', 'Felt desk mat')
        ->assertJsonPath('result.0.results.1.details.0.value', '0')
        ->json('result.0.results.1.url');

    expect(data_get($this->get($url)->assertOk()->viewData('page'), 'props.page.schema.2.props.heading'))->toBe('Felt desk mat');
});

it('applies a product correction with a decimal price and zero stock', function (): void {
    $correct = function (string $component, string $surface, string $form, array $mount, ?array $state = null): void {
        $opened = $this->postJson('/admin/products', [
            'component' => $component, 'method' => 'prepareSurface',
            'arguments' => ['surface' => $surface, 'mount' => (object) $mount],
        ])->assertOk()->json('result.schema.0.props');

        $this->postJson('/admin/products', [
            'component' => $component, 'method' => 'applySurface',
            'arguments' => ['surface' => $surface, 'key' => $surface, 'mount' => (object) $mount, 'request' => [
                'component' => $form, 'method' => 'submit', 'state' => $state ?? $opened['state'],
                'arguments' => (object) [], 'editBaseline' => $opened['editBaseline'],
            ]],
        ])->assertOk()->assertJsonMissingPath('result.errors');
    };

    $this->actingAs(User::where('email', 'colleague@example.com')->sole());
    $correct('product.correct', 'modal', 'form', [], ['price' => 0.01, 'stock' => 0]);
    $this->assertDatabaseHas('products', ['name' => 'Oak desk lamp', 'price' => 89, 'stock' => 24]);

    $this->actingAs(User::where('email', 'admin@example.com')->sole());
    $source = data_get($this->get('/admin/products')->assertOk()->viewData('page'), 'props.page.schema.2.schema.3.props.sources.0');
    $correct('product.timeline', 'applyApproval', 'approval', ['id' => $source['entries'][0]['id']]);
    $this->assertDatabaseHas('products', ['name' => 'Oak desk lamp', 'price' => 0.01, 'stock' => 0]);
});
