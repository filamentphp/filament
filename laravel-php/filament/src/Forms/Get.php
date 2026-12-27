<?php

namespace Filament\Forms;

use Filament\Context;

class Get
{
    public function __construct(
        protected Context $context,
    ) {}

    public function __invoke(string $path): mixed
    {
        return $this->context->get($path);
    }
}
