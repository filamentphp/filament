<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Widgets;

use Filament\Support\Colors\Color;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class StatsOverviewWidgetWithTrend extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    /**
     * @return array<Stat>
     */
    protected function getStats(): array
    {
        $isFalling = (bool) ($this->pageFilters['isFalling'] ?? false);

        return [
            Stat::make('Orders', $isFalling ? 80 : 120)
                ->chart([13, 4, 21, 9])
                ->chartColor($isFalling ? 'danger' : 'success')
                ->extraAttributes(['data-testid' => 'trend-stat']),
            Stat::make('Revenue', $isFalling ? 160 : 240)
                ->chart([7, 19, 3, 11])
                ->chartColor($isFalling ? Color::Red : Color::Green)
                ->extraAttributes(['data-testid' => 'palette-trend-stat']),
        ];
    }
}
