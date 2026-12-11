<?php

namespace Filament\Contracts;

/**
 * A value with a label the user sees, such as a backed enum whose cases are a select's options.
 */
interface HasLabel
{
    public function getLabel(): string;
}
