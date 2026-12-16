<?php

declare(strict_types=1);

namespace App\Livewire;

use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class ComponentsDemo extends Component
{
    public string $component = 'button';

    public function mount(string $component = 'button'): void
    {
        $this->component = $component;
    }

    public function render(): Factory | View
    {
        return view('livewire.components-demo', [
            'component' => $this->component,
        ]);
    }
}
