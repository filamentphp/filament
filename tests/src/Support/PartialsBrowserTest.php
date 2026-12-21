<?php

namespace Filament\Tests\Support;

use Filament\Support\Livewire\Partials\PartialsComponentHook;
use Filament\Tests\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Livewire\Component;
use Livewire\Livewire;

uses(TestCase::class);

beforeEach(function (): void {
    Artisan::call('filament:assets');

    Livewire::component('partials-key-parent', PartialsKeyParent::class);
    Livewire::component('partials-key-child', PartialsKeyChild::class);

    Route::get('/partials-child-key-test', static fn () => Blade::render(<<<'BLADE'
        <!DOCTYPE html>
        <html lang="en">
            <head>
                <title>Nested child keys</title>
                @livewireStyles
            </head>
            <body>
                <main>
                    <livewire:partials-key-parent
                        :child-key="request('key', 'child-1')"
                        :partially-render="request()->boolean('partial')"
                    />
                </main>
                @filamentScripts
                @livewireScripts
            </body>
        </html>
        BLADE));
});

it('preserves keyed children across parent renders', function (string $key, bool $partiallyRender): void {
    $page = visit('/partials-child-key-test?key=' . $key . '&partial=' . (int) $partiallyRender);

    $page
        ->click('Open child')
        ->assertSee('Count: 0')
        ->click('Plus')
        ->assertSee('Count: 1')
        ->click('Plus')
        ->assertSee('Count: 2')
        ->click('Refresh parent')
        ->assertSee('Child revision: 1')
        ->assertSee('Parent revision: ' . ($partiallyRender ? 0 : 1))
        ->assertSee('Count: 2')
        ->click('Plus')
        ->assertSee('Count: 3')
        ->assertNoAccessibilityIssues()
        ->assertNoJavaScriptErrors();

    $page->inDarkMode()
        ->click('Open child')
        ->assertSee('Count: 0')
        ->assertNoAccessibilityIssues();
})->with([
    'zero key' => '0',
    'numeric key' => '1',
    'sparse numeric key' => '42',
    'leading zero string key' => '01',
    'prefixed string key' => 'child-1',
])->with(['full render' => false, 'partial render' => true]);

it('allows removing and remounting a numeric keyed child', function (bool $partiallyRender): void {
    visit('/partials-child-key-test?key=1&partial=' . (int) $partiallyRender)
        ->click('Open child')
        ->click('Plus')
        ->assertSee('Count: 1')
        ->click('Close child')
        ->assertSee('No child')
        ->assertDontSee('Count:')
        ->click('Open child')
        ->assertSee('Count: 0')
        ->click('Plus')
        ->assertSee('Count: 1')
        ->assertNoJavaScriptErrors();
})->with(['full render' => false, 'partial render' => true]);

class PartialsKeyParent extends Component
{
    public string $childKey;

    public bool $partiallyRender = false;

    public bool $isOpen = false;

    public int $revision = 0;

    public function open(): void
    {
        $this->isOpen = true;

        $this->renderChildren();
    }

    public function close(): void
    {
        $this->isOpen = false;

        $this->renderChildren();
    }

    public function refresh(): void
    {
        $this->revision++;

        $this->renderChildren();
    }

    protected function renderChildren(): void
    {
        if (! $this->partiallyRender) {
            return;
        }

        app(PartialsComponentHook::class)->renderPartial($this, fn (): array => [
            'children' => view('partials-key-children', [
                'revision' => $this->revision,
                'isOpen' => $this->isOpen,
                'childKey' => $this->childKey,
            ]),
        ]);
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                <span>Parent revision: {{ $revision }}</span>
                <button wire:click="open">Open child</button>
                <button wire:click="close">Close child</button>
                <button wire:click="refresh">Refresh parent</button>

                @include('partials-key-children')
            </div>
            BLADE;
    }
}

class PartialsKeyChild extends Component
{
    public int $count = 0;

    public function increment(): void
    {
        $this->count++;
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                <span>Count: {{ $count }}</span>
                <button wire:click="increment">Plus</button>
            </div>
            BLADE;
    }
}
