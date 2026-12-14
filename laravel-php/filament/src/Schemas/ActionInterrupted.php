<?php

namespace Filament\Schemas;

use RuntimeException;

/** @internal */
class ActionInterrupted extends RuntimeException
{
    /** @param 'halt' | 'cancel' $outcome */
    public function __construct(public string $outcome, public bool $rollBack)
    {
        parent::__construct($outcome);
    }
}
