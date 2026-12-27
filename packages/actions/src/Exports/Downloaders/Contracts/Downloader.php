<?php

declare(strict_types=1);

namespace Filament\Actions\Exports\Downloaders\Contracts;

use Filament\Actions\Exports\Models\Export;
use Symfony\Component\HttpFoundation\Response;

interface Downloader
{
    public function __invoke(Export $export): Response;
}
