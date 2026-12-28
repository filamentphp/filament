<?php

namespace Filament\Actions;

use Filament\Context;
use Filament\Localization;

class ExportBulkAction extends ExportAction
{
    public static function getDefaultName(): string
    {
        return 'exportSelected';
    }

    public static function make(?string $key = null): static
    {
        return parent::make($key)->label(static fn (): string => Localization::get('filament-actions::export.bulk_label'));
    }

    public function getProps(Context $context): array
    {
        return [...parent::getProps($context), 'bulk' => true];
    }
}
