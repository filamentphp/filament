<?php

use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Livewire\Sidebar;
use Filament\Livewire\Topbar;
use Filament\Models\Contracts\HasName;
use Filament\Pages\Dashboard;
use Filament\Support\Facades\FilamentView;
use Filament\Tests\Fixtures\Models\Team;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;

use function Filament\Tests\livewire;
use function Pest\Laravel\actingAs;

uses(TestCase::class);

beforeEach(function (): void {
    actingAs(User::factory()->create());

    // Grant access so the injected `profile` and `register` items resolve as visible.
    Gate::before(fn (): bool => true);
});

it('preserves `Htmlable` tenant names and uses plain text for default avatars and user names', function (): void {
    $tenant = new class extends Team implements HasName
    {
        public function getFilamentName(): Htmlable
        {
            return new class implements Htmlable
            {
                public function toHtml(): string
                {
                    return '<strong>Research &amp; billing</strong>';
                }
            };
        }
    };

    Filament::getCurrentOrDefaultPanel()->tenant($tenant::class);

    expect(Filament::getTenantName($tenant))->toBeInstanceOf(Htmlable::class)
        ->and(Filament::getTenantName($tenant)->toHtml())->toBe('<strong>Research &amp; billing</strong>')
        ->and(Filament::getNameForDefaultAvatar($tenant))->toBe('Research & billing')
        ->and(Filament::getUserName($tenant))->toBe('Research & billing');
});

it('renders and searches `Htmlable` tenant names while escaping string names', function (): void {
    Artisan::call('filament:assets');
    $this->withoutMiddleware(Authenticate::class);

    Filament::setCurrentPanel('tenant-menu-flat');
    Filament::getCurrentPanel()->sidebarCollapsibleOnDesktop()->searchableTenantMenu();

    $tenant = Team::factory()->create(['name' => '<b>Research &amp; billing</b>']);
    $switchableTenant = Team::factory()->create(['name' => '<b>Support &amp; sales</b>']);
    $literalTenant = Team::factory()->create(['name' => '<b>Archives</b>']);
    $accentedTenant = Team::factory()->create(['name' => 'Málaga']);

    Team::retrieved(static function (Team $team) use ($literalTenant): void {
        if (! $team->is($literalTenant)) {
            $team->name = new HtmlString($team->name);
        }
    });

    $page = visit(Dashboard::getUrl(panel: 'tenant-menu-flat', tenant: $tenant));
    $tenantTrigger = 'button:has(img[alt*="Research"])';

    $page->assertSeeIn("{$tenantTrigger} b", 'Research & billing');
    $page->assertNoAccessibilityIssues();
    $page->inDarkMode()->assertNoAccessibilityIssues();
    $page->click('button[aria-label="' . __('filament-panels::layout.actions.sidebar.collapse.label') . '"]:visible')
        ->hover($tenantTrigger)
        ->assertSeeIn('[role="tooltip"] b', 'Research & billing');

    $tenantMenu = '#' . $page->attribute($tenantTrigger, 'aria-controls');
    $switchableTenantLink = $tenantMenu . ' a[href="' . Filament::getUrl($switchableTenant) . '"]';
    $literalTenantLink = $tenantMenu . ' a[href="' . Filament::getUrl($literalTenant) . '"]';
    $accentedTenantLink = $tenantMenu . ' a[href="' . Filament::getUrl($accentedTenant) . '"]';

    $page->click($tenantTrigger)
        ->assertSeeIn($literalTenantLink, '<b>Archives</b>')
        ->assertMissing("{$literalTenantLink} b")
        ->type('input[type="search"]:visible', 'Support & sales')
        ->assertVisible($switchableTenantLink)
        ->assertMissing("{$literalTenantLink}:visible")
        ->type('input[type="search"]:visible', 'MALAGA')
        ->assertVisible($accentedTenantLink)
        ->assertMissing("{$switchableTenantLink}:visible")
        ->assertSeeIn($accentedTenantLink, 'Málaga')
        ->fill('input[type="search"]:visible', "Ma\u{0301}laga")
        ->assertVisible($accentedTenantLink)
        ->fill('input[type="search"]:visible', 'Súppórt & sales')
        ->assertVisible($switchableTenantLink)
        ->assertMissing("{$accentedTenantLink}:visible")
        ->clear('input[type="search"]:visible')
        ->assertVisible($accentedTenantLink)
        ->assertVisible($switchableTenantLink)
        ->assertVisible($literalTenantLink)
        ->type('input[type="search"]:visible', '<b>Archives</b>')
        ->assertVisible($literalTenantLink)
        ->assertMissing("{$switchableTenantLink}:visible")
        ->click($literalTenantLink)
        ->hover('button:has(img[alt*="Archives"])')
        ->assertSeeIn('[role="tooltip"]', '<b>Archives</b>')
        ->assertMissing('[role="tooltip"] b');
});

it('keeps tenant avatar URLs inside one CSS URL in open tenant menus', function (bool $isSearchable): void {
    Artisan::call('filament:assets');
    $this->withoutMiddleware(Authenticate::class);
    Filament::setCurrentPanel('tenant-menu-flat');
    Filament::getCurrentPanel()->searchableTenantMenu($isSearchable);

    // Block external requests, but allow the browser to parse inline styles normally.
    FilamentView::registerRenderHook(PanelsRenderHook::HEAD_START, static fn (): string => '<meta http-equiv="Content-Security-Policy" content="default-src \'self\' data: \'unsafe-inline\' \'unsafe-eval\'">');
    Route::get('/tenant-avatar.svg', static fn () => response('<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" fill="green"/></svg>', 200, ['Content-Type' => 'image/svg+xml']));

    $tenant = Team::factory()->create(['name' => 'Current team']);
    $switchableTenant = Team::factory()->create(['name' => 'Switchable team']);
    $image = "/tenant-avatar.svg?name=');position:fixed;inset:0;z-index:2147483647;/*";
    Team::retrieved(static fn (Team $team) => $team->setAttribute('avatar_url', $team->is($tenant) ? '/tenant-avatar.svg?name=current' : $image));

    $page = visit(Dashboard::getUrl(panel: 'tenant-menu-flat', tenant: $tenant));
    $trigger = 'button:has(img[alt*="Current team"])';
    $page->click($trigger);
    // The brand logo can link to the same tenant, so scope the link to the trigger's menu.
    $switchableTenantLink = 'a[href="' . Filament::getUrl($switchableTenant) . '"]';
    $link = '#' . $page->attribute($trigger, 'aria-controls') . " {$switchableTenantLink}";

    $page->assertVisible($link)
        ->assertScript('getComputedStyle(document.querySelector(' . json_encode($link . ' > div') . ')).position', 'static')
        ->assertScript('document.querySelector(' . json_encode($link . ' > div') . ').style.length', 1)
        ->assertScript('performance.getEntriesByType("resource").some(entry => entry.initiatorType === "css" && entry.name === new URL(' . json_encode($image) . ', location.href).href)', true)
        ->assertNoAccessibilityIssues();
    $darkPage = $page->inDarkMode()->click($trigger);
    $darkPage->assertVisible('#' . $darkPage->attribute($trigger, 'aria-controls') . " {$switchableTenantLink}")
        ->assertNoAccessibilityIssues();
})->with(['ordinary' => false, 'searchable' => true]);

describe('grouped tenant menu items', function (): void {
    beforeEach(function (): void {
        Filament::setCurrentPanel('tenant-menu-grouping');

        // A second tenant makes the switcher available, so the identity items (like `profile`) are rendered
        // before it rather than in the grouped lists.
        Team::factory()->count(2)->create();
        Filament::setTenant(Team::query()->first());
    });

    it('renders each registration group as a separate list, with `register` in the last group', function (): void {
        $groups = livewire(Topbar::class)->instance()->getTenantMenuItemGroupsAfterSwitcher();

        expect($groups)->toHaveCount(2)
            ->and($groups[0]->keys()->all())->toBe(['alpha', 'beta'])
            ->and($groups[1]->keys()->all())->toBe(['gamma', 'register']);
    });

    it('runs actions from different groups using `callAction()`', function (): void {
        livewire(Topbar::class)
            ->callAction('alpha')
            ->assertNotified('alpha ran')
            ->callAction('gamma')
            ->assertNotified('gamma ran');
    });

    it('keeps `profile` above the tenant switcher, out of the grouped lists', function (): void {
        $groupedNames = collect(livewire(Topbar::class)->instance()->getTenantMenuItemGroupsAfterSwitcher())
            ->flatMap(fn (Collection $group): array => $group->keys()->all())
            ->all();

        expect(array_keys(Filament::getCurrentPanel()->getTenantMenuItems()))->toContain('profile')
            ->and($groupedNames)->not->toContain('profile');
    });
});

describe('explicit `register` placement', function (): void {
    beforeEach(function (): void {
        Filament::setCurrentPanel('tenant-menu-register-placement');

        Team::factory()->count(2)->create();
        Filament::setTenant(Team::query()->first());
    });

    it('keeps a registered `register` in its group instead of appending it to the last group', function (): void {
        $groups = livewire(Topbar::class)->instance()->getTenantMenuItemGroupsAfterSwitcher();

        expect($groups[0]->keys()->all())->toBe(['settings', 'register'])
            ->and($groups[array_key_last($groups)]->has('register'))->toBeFalse();
    });
});

describe('flat tenant menu items', function (): void {
    beforeEach(function (): void {
        Filament::setCurrentPanel('tenant-menu-flat');

        Team::factory()->count(2)->create();
        Filament::setTenant(Team::query()->first());
    });

    it('renders a single list, merging items from successive `tenantMenuItems()` calls', function (): void {
        expect(Filament::getCurrentPanel()->hasMultipleTenantMenuItemGroups())->toBeFalse()
            ->and(array_keys(Filament::getCurrentPanel()->getTenantMenuItems()))->toContain('first', 'second');
    });

    it('runs actions using `callAction()`', function (): void {
        livewire(Topbar::class)
            ->callAction('first')
            ->assertNotified('first ran')
            ->callAction('second')
            ->assertNotified('second ran');
    });

    it('keeps searchable tenant popup controls in the tab order without menu semantics', function (): void {
        Filament::getCurrentPanel()->searchableTenantMenu();

        $document = new DOMDocument;
        @$document->loadHTML(livewire(Sidebar::class)->html());

        $xpath = new DOMXPath($document);
        $tenantMenu = $xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' fi-tenant-menu ')]")->item(0);

        expect($tenantMenu)->not->toBeNull()
            ->and($xpath->query('.//*[@role="menuitem"]', $tenantMenu))->toHaveCount(0)
            ->and($xpath->query('.//*[@role="button" and @tabindex="0"]', $tenantMenu))->toHaveCount(2)
            ->and($xpath->query('.//a[contains(concat(" ", normalize-space(@class), " "), " fi-dropdown-list-item ") and not(@tabindex)]', $tenantMenu))->toHaveCount(1);
    });
});
