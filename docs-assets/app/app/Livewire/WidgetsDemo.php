<?php

declare(strict_types=1);

namespace App\Livewire;

use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class WidgetsDemo extends Component
{
    public function render(): Factory | View
    {
        return view('livewire.widgets-demo');
    }
}
