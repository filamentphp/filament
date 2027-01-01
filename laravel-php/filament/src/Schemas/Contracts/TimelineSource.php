<?php

declare(strict_types=1);

namespace Filament\Schemas\Contracts;

use Filament\Context;
use Filament\Schemas\Method;
use Filament\Schemas\TimelinePage;

interface TimelineSource
{
    public function getKey(): string;

    public function getType(): string;

    /** @return array<string, Method> */
    public function getMethods(): array;

    public function getPage(Context $context, ?string $cursor, ?string $focus): ?TimelinePage;
}
