<?php

declare(strict_types=1);

namespace Filament\Support\Commands\FileGenerators\Contracts;

interface HasSkippedColumns
{
    /**
     * @return array<string, string>
     */
    public function getSkippedColumns(): array;
}
