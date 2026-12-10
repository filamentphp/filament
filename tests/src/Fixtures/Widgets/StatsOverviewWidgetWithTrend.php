<?php

namespace Filament\Tests\Fixtures\Widgets;

use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class StatsOverviewWidgetWithTrend extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        $isFalling = (bool) ($this->pageFilters['isFalling'] ?? false);

        return [
            Stat::make('Orders', $isFalling ? 80 : 120)
                ->chart([13, 4, 21, 9])
                ->chartColor($isFalling ? 'danger' : 'success')
                ->extraAttributes(['data-testid' => 'trend-stat']),
        ];
    }
}
