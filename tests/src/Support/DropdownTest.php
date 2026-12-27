<?php

use Filament\Support\Facades\FilamentView;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;

uses(TestCase::class);

it('uses menu behavior by default and supports opting out', function (): void {
    Artisan::call('filament:assets');

    $this->actingAs(User::factory()->create());

    $trigger = '[data-testid="menu-dropdown-trigger"]';
    $firstItem = '[data-testid="menu-dropdown-first-item"]';
    $disabledItem = '[data-testid="menu-dropdown-disabled-item"]';
    $lastItem = '[data-testid="menu-dropdown-last-item"]';

    visit('/dropdown-browser-test')
        ->assertAttribute($trigger, 'aria-haspopup', 'menu')
        ->assertAttributeMissing('[data-testid="dropdown-trigger"]', 'aria-haspopup')
        ->keys($trigger, 'Enter')
        ->assertPresent($firstItem . ':focus')
        ->assertAttribute($firstItem, 'role', 'menuitem')
        ->assertAttribute($firstItem, 'tabindex', '-1')
        ->keys($firstItem, 'ArrowDown')
        ->assertPresent($disabledItem . ':focus')
        ->assertAttribute($disabledItem, 'aria-disabled', 'true')
        ->assertAttributeMissing($disabledItem, 'disabled')
        ->keys($disabledItem, 'Enter')
        ->assertVisible($lastItem)
        ->keys($disabledItem, 'ArrowDown')
        ->assertPresent($lastItem . ':focus')
        ->keys($lastItem, 'ArrowDown')
        ->assertPresent($firstItem . ':focus')
        ->keys($firstItem, 'Escape')
        ->assertMissing($firstItem)
        ->assertPresent($trigger . ':focus')
        ->click($trigger)
        ->assertVisible($firstItem)
        ->keys($trigger, 'Tab')
        ->assertMissing($firstItem)
        ->assertPresent('[data-testid="refresh"]:focus')
        ->click($trigger)
        ->assertVisible($firstItem)
        ->keys($trigger, 'Shift+Tab')
        ->assertMissing($firstItem)
        ->assertPresent('[data-testid="dropdown-trigger"]:focus')
        ->click('[data-testid="dropdown-trigger"]')
        ->assertScript("document.getElementById(document.querySelector('[data-testid=\"dropdown-trigger\"]').getAttribute('aria-controls')).contains(document.querySelector('[data-testid=\"outer-dropdown-action\"]'))", true)
        ->assertScript("!document.getElementById(document.querySelector('[data-testid=\"dropdown-trigger\"]').getAttribute('aria-controls')).hasAttribute('role')", true)
        ->assertNoSmoke();
});

it('keeps dropdown images inside one CSS URL without changing layout or requested URLs', function (): void {
    Artisan::call('filament:assets');
    $this->actingAs(User::factory()->create());

    // Block external requests without preventing inline CSS from being parsed.
    FilamentView::registerRenderHook(PanelsRenderHook::HEAD_START, static fn (): string => '<meta http-equiv="Content-Security-Policy" content="default-src \'self\' data: \'unsafe-inline\' \'unsafe-eval\'">');
    Route::get('/dropdown-avatar.svg', static fn () => response('<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" fill="green"/></svg>', 200, ['Content-Type' => 'image/svg+xml']));

    $images = [
        '/dropdown-avatar.svg?name=ordinary&size=32',
        "/dropdown-avatar.svg?name=');position:fixed;inset:0;z-index:2147483647;/*",
        "/dropdown-avatar.svg?name=O'Reilly\"\\a&literal=&quot;&encoded=%27&unicode=é\r\n\fend",
    ];

    $page = visit('/dropdown-browser-test?' . http_build_query(['images' => $images]));
    $page->click('[data-testid="menu-dropdown-trigger"]');

    foreach ($images as $index => $image) {
        $page->assertVisible('[data-testid="image-item-' . $index . '"]')
            ->assertScript('getComputedStyle(document.querySelector(\'[data-testid="image-item-' . $index . '"] > div\')).position', 'static')
            ->assertScript('document.querySelector(\'[data-testid="image-item-' . $index . '"] > div\').style.length', 1)
            ->assertScript('performance.getEntriesByType("resource").some(entry => entry.name === new URL(' . json_encode($image) . ', location.href).href)', true);
    }

    $page->assertNoAccessibilityIssues();
    $page->inDarkMode()
        ->click('[data-testid="menu-dropdown-trigger"]')
        ->assertVisible('[data-testid="image-item-0"]')
        ->assertNoAccessibilityIssues();
});

it('keeps an opted-out popup open when closing a nested menu', function (): void {
    Artisan::call('filament:assets');

    $this->actingAs(User::factory()->create());

    visit('/dropdown-browser-test')
        ->click('[data-testid="dropdown-trigger"]')
        ->assertVisible('[data-testid="nested-menu-trigger"]')
        ->keys('[data-testid="nested-menu-trigger"]', 'Enter')
        ->assertPresent('[data-testid="nested-menu-item"]:focus')
        ->keys('[data-testid="nested-menu-item"]', 'Tab')
        ->assertMissing('[data-testid="nested-menu-item"]')
        ->assertVisible('button[aria-haspopup="listbox"]')
        ->assertAttribute('[data-testid="dropdown-trigger"]', 'aria-expanded', 'true')
        ->assertPresent('[data-testid="after-nested-menu"]:focus')
        ->assertNoSmoke();
});

it('closes nested form controls before their dropdown on `Escape`', function (): void {
    Artisan::call('filament:assets');

    $this->actingAs(User::factory()->create());

    $page = visit('/dropdown-browser-test');

    $select = 'button[aria-haspopup="listbox"]';
    $search = 'input[role="combobox"]:not([aria-haspopup="dialog"])';
    $date = 'input[aria-haspopup="dialog"]';

    $page
        ->click('[data-testid="dropdown-trigger"]')
        ->click($select)
        ->type($search, 'Draft')
        ->assertVisible($search)
        ->assertNoAccessibilityIssues()
        ->keys($search, 'Escape')
        ->assertVisible($select)
        ->assertAttribute($select, 'aria-expanded', 'false')
        ->assertMissing($search)
        ->assertPresent($select . ':focus')
        ->keys($select, 'Escape')
        ->assertMissing($select)
        ->assertPresent('[data-testid="dropdown-trigger"]:focus')
        ->keys('[data-testid="dropdown-trigger"]', 'Enter')
        ->assertVisible($select)
        ->click($select)
        ->assertValue($search, '')
        ->assertVisible('[role="option"][data-value="published"]')
        ->click($select)
        ->assertMissing($search)
        ->click($date)
        ->assertVisible('[role="dialog"]')
        ->assertNoAccessibilityIssues()
        ->keys('[role="dialog"] input[type="number"]', 'Escape')
        ->assertMissing('[role="dialog"]')
        ->assertVisible($date)
        ->assertAttribute('[data-testid="dropdown-trigger"]', 'aria-expanded', 'true')
        ->assertPresent($date . ':focus')
        ->keys($date, 'Escape')
        ->assertMissing($date)
        ->assertPresent('[data-testid="dropdown-trigger"]:focus')
        ->assertNoSmoke();

    $page->inDarkMode()
        ->click('[data-testid="dropdown-trigger"]')
        ->click($select)
        ->assertVisible($search)
        ->assertNoAccessibilityIssues()
        ->keys($search, 'Escape')
        ->click($date)
        ->assertVisible('[role="dialog"]')
        ->assertNoAccessibilityIssues();
});

it('keeps `aria-expanded` in sync with the panel after a Livewire request', function (): void {
    Artisan::call('filament:assets');

    $this->actingAs(User::factory()->create());

    $page = visit('/dropdown-browser-test');

    $page
        ->click('[data-testid="refresh"]')
        ->assertSee('Refreshed 1 times')
        ->click('[data-testid="dropdown-trigger"]')
        ->assertVisible('button[aria-haspopup="listbox"]')
        ->assertAttribute('[data-testid="dropdown-trigger"]', 'aria-expanded', 'true')
        ->click('nav[aria-label="Topbar"]')
        ->assertMissing('button[aria-haspopup="listbox"]')
        ->assertAttribute('[data-testid="dropdown-trigger"]', 'aria-expanded', 'false')
        ->assertNoSmoke();
});

it('does not freeze the page when a dropdown is removed along with an ancestor outside of Alpine', function (): void {
    Artisan::call('filament:assets');

    $this->actingAs(User::factory()->create());

    // Alpine only destroys the components inside a removed element if it has initialized that element,
    // so the dropdown must be outside of any Alpine or Livewire component.
    FilamentView::registerRenderHook(PanelsRenderHook::BODY_END, static fn (): string => Blade::render(<<<'BLADE'
        <div data-testid="removable-container">
            <x-filament::dropdown>
                <x-slot name="trigger">
                    <x-filament::button data-testid="removable-dropdown-trigger">
                        Removable
                    </x-filament::button>
                </x-slot>

                Content
            </x-filament::dropdown>
        </div>
        BLADE));

    $page = visit('/dropdown-browser-test')
        ->assertAttribute('[data-testid="removable-dropdown-trigger"]', 'aria-expanded', 'false');

    $page->script('document.querySelector(\'[data-testid="removable-container"]\').remove()');

    $page
        ->assertNotPresent('[data-testid="removable-container"]')
        ->click('[data-testid="menu-dropdown-trigger"]')
        ->assertVisible('[data-testid="menu-dropdown-first-item"]')
        ->assertNoSmoke();
});

it('only closes the owning dynamically mounted dropdown on `Escape`', function (): void {
    Artisan::call('filament:assets');

    $this->actingAs(User::factory()->create());

    $page = visit('/dropdown-browser-test');

    $page
        ->click('[data-testid="dropdown-trigger"]')
        ->assertVisible('button[aria-haspopup="listbox"]')
        ->click('[data-testid="show-secondary-dropdown"]')
        ->assertVisible('[data-testid="secondary-dropdown-trigger"]')
        ->assertVisible('button[aria-haspopup="listbox"]')
        ->keys('[data-testid="secondary-dropdown-trigger"]', 'Enter')
        ->assertVisible('[data-testid="secondary-dropdown-content"]')
        ->assertVisible('button[aria-haspopup="listbox"]')
        ->hover('[data-testid="secondary-dropdown-content-button"]')
        ->assertVisible('[data-tippy-root]')
        ->keys('[data-testid="secondary-dropdown-content-button"]', 'Escape')
        ->assertMissing('[data-tippy-root]')
        ->assertVisible('[data-testid="secondary-dropdown-content"]')
        ->assertVisible('button[aria-haspopup="listbox"]')
        ->keys('[data-testid="secondary-dropdown-content-button"]', 'Escape')
        ->assertPresent('[data-testid="secondary-dropdown-trigger"]:focus')
        ->assertMissing('[data-testid="secondary-dropdown-content"]')
        ->assertVisible('button[aria-haspopup="listbox"]')
        ->keys('[data-testid="secondary-dropdown-trigger"]', 'Escape')
        ->assertMissing('button[aria-haspopup="listbox"]')
        ->assertPresent('[data-testid="dropdown-trigger"]:focus');
});

it('closes nested dropdowns when their parent closes', function (): void {
    Artisan::call('filament:assets');

    $this->actingAs(User::factory()->create());

    visit('/dropdown-browser-test')
        ->click('[data-testid="dropdown-trigger"]')
        ->click('[data-testid="show-secondary-dropdown"]')
        ->assertVisible('[data-testid="secondary-dropdown-trigger"]')
        ->keys('[data-testid="secondary-dropdown-trigger"]', 'Enter')
        ->assertVisible('[data-testid="secondary-dropdown-content"]')
        ->keys('[data-testid="secondary-dropdown-content-button"]', 'Enter')
        ->assertVisible('[data-testid="tertiary-dropdown-content"]')
        ->click('[data-testid="outer-dropdown-action"]')
        ->keys('[data-testid="outer-dropdown-action"]', 'Escape')
        ->assertAttribute('[data-testid="dropdown-trigger"]', 'aria-expanded', 'false')
        ->assertMissing('button[aria-haspopup="listbox"]')
        ->keys('[data-testid="dropdown-trigger"]', 'Enter')
        ->assertVisible('button[aria-haspopup="listbox"]')
        ->assertMissing('[data-testid="secondary-dropdown-content"]')
        ->assertMissing('[data-testid="tertiary-dropdown-content"]')
        ->keys('[data-testid="secondary-dropdown-trigger"]', 'Enter')
        ->assertVisible('[data-testid="secondary-dropdown-content"]')
        ->keys('[data-testid="secondary-dropdown-content-button"]', 'Enter')
        ->assertVisible('[data-testid="tertiary-dropdown-content"]')
        ->assertNoSmoke();
});

it('closes a rich editor toolbar menu before its dropdown on `Escape`', function (): void {
    Artisan::call('filament:assets');

    $this->actingAs(User::factory()->create());

    $page = visit('/dropdown-browser-test');

    $content = '[data-testid="rich-editor-content"]';
    $trigger = '[data-rich-editor-tool="Headings"]';
    $menu = '[role="menu"]:visible';

    $page
        ->click('[data-testid="dropdown-trigger"]')
        ->type($content, 'Draft content')
        ->assertSeeIn($content, 'Draft content')
        ->click($trigger)
        ->assertVisible($menu)
        ->assertNoAccessibilityIssues()
        ->keys($trigger, 'Escape')
        ->assertMissing($menu)
        ->assertVisible($trigger)
        ->assertPresent($trigger . ':focus')
        ->assertAttribute('[data-testid="dropdown-trigger"]', 'aria-expanded', 'true')
        ->keys($trigger, 'Escape')
        ->assertMissing($trigger)
        ->assertAttribute('[data-testid="dropdown-trigger"]', 'aria-expanded', 'false')
        ->assertNoSmoke();

    $page->inDarkMode()
        ->click('[data-testid="dropdown-trigger"]')
        ->type($content, 'Draft content')
        ->assertSeeIn($content, 'Draft content')
        ->click($trigger)
        ->assertVisible($menu)
        ->assertNoAccessibilityIssues();
});
