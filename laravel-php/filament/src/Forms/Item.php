<?php

namespace Filament\Laravel\Forms;

use Filament\Laravel\Context;
use Filament\Laravel\Schema\Component;

/** @internal */
class Item extends Component
{
    public function __construct(string $key)
    {
        $this->key = $key;
        $this->statePath = $key;
    }

    public function getType(): string
    {
        return 'repeater-item';
    }

    public function getProps(Context $context): array
    {
        return ['item' => $this->getKey()];
    }
}
