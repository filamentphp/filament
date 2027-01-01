<?php

declare(strict_types=1);

namespace Filament\Actions\Exports\Enums;

enum ExportFormat: string
{
    case Csv = 'csv';
    case Xlsx = 'xlsx';
}
