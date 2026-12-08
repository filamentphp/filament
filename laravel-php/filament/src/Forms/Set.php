<?php

namespace Filament\Laravel\Forms;

use Filament\Laravel\Context;

class Set
{
    public function __construct(protected Context $context) {}

    public function __invoke(string $path, mixed $value): void
    {
        $this->context->set($path, $value);
    }
}
