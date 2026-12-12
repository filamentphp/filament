<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Pages;

use Filament\Forms\Components\Toggle;
use Filament\Pages\Dashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Schema;
use Filament\Tests\Fixtures\Widgets\StatsOverviewWidgetWithTrend;

class StatsOverviewWidgetTrendBrowserTest extends Dashboard
{
    use HasFiltersForm;

    protected static string $routePath = 'stats-overview-widget-trend-browser-test';

    protected static bool $shouldRegisterNavigation = false;

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->components([
            Toggle::make('isFalling')
                ->extraAttributes(['data-testid' => 'is-falling']),
        ]);
    }

    public function getWidgets(): array
    {
        return [
            StatsOverviewWidgetWithTrend::class,
        ];
    }
}
