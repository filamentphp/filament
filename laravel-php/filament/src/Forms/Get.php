<?php

namespace Filament\Laravel\Forms;

use Filament\Laravel\Context;

class Get
{
    public function __construct(protected Context $context) {}

    public function __invoke(string $path): mixed
    {
        return $this->context->get($path);
    }
}
