<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Widgets;

use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class StatsOverviewWidgetWithPlaceholder extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    /**
     * @return array<Stat>
     */
    protected function getStats(): array
    {
        return [
            Stat::make('Total orders', 0)
                ->chart([13, 4, 21, 9])
                ->extraAttributes(['data-testid' => 'orders-stat']),
            Stat::make('Conversion rate', null)
                ->placeholder('Not available'),
        ];
    }
}
