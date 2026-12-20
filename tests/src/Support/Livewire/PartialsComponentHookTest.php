<?php

use Filament\Support\Livewire\Partials\PartialsComponentHook;
use Filament\Tests\TestCase;
use Livewire\Component;
use Livewire\Mechanisms\HandleComponents\ComponentContext;

use function Livewire\store;

uses(TestCase::class);

it('preserves numeric `previousChildren` keys when `dehydrate()` runs', function (): void {
    $component = new class extends Component
    {
        public function render(): string
        {
            return '<div></div>';
        }
    };

    store($component)->set('children', [1 => ['div', 'child-id']]);

    $hook = app(PartialsComponentHook::class);
    $hook->setComponent($component);
    $hook->dehydrate(new ComponentContext($component));

    expect(store($component)->get('previousChildren'))
        ->toBe([1 => ['div', 'child-id']]);
});
