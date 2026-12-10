<?php

namespace Filament\Forms;

class Live
{
    public function __construct(public bool $onBlur = false, public ?int $debounce = null) {}
}
