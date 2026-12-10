<?php

namespace Filament\Tests\Widgets;

use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Filament\Widgets\View\Components\StatsOverviewWidgetComponent\StatComponent\ChartComponent;
use Filament\Widgets\View\Components\StatsOverviewWidgetComponent\StatComponent\StatsOverviewWidgetStatChartComponent;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;

uses(TestCase::class);

beforeEach(function (): void {
    Artisan::call('filament:assets');
});

it('returns `null` from `getHeading()` by default', function (): void {
    $widget = Livewire::test(TestStatsOverviewWidgetDefault::class);

    expect($widget->instance()->getSectionContentComponent()->getHeading())->toBeNull();
});

it('returns heading from `getSectionContentComponent()` when `$heading` is set', function (): void {
    $widget = Livewire::test(TestStatsOverviewWidgetWithHeading::class);

    expect($widget->instance()->getSectionContentComponent()->getHeading())->toBe('Overview');
});

it('returns `null` from `getDescription()` by default', function (): void {
    $widget = Livewire::test(TestStatsOverviewWidgetDefault::class);

    expect($widget->instance()->getSectionContentComponent()->getDescription())->toBeNull();
});

it('returns description from `getSectionContentComponent()` when `$description` is set', function (): void {
    $widget = Livewire::test(TestStatsOverviewWidgetWithDescription::class);

    expect($widget->instance()->getSectionContentComponent()->getDescription())->toBe('Key metrics');
});

it('returns a 3-column layout for fewer than 3 stats via `getColumns()`', function (): void {
    $widgetWithNoStats = Livewire::test(TestStatsOverviewWidgetDefault::class);
    $widgetWithOneStat = Livewire::test(TestStatsOverviewWidgetOneStat::class);
    $widgetWithTwoStats = Livewire::test(TestStatsOverviewWidgetTwoStats::class);

    expect($widgetWithNoStats->instance()->getSectionContentComponent()->getColumns())
        ->toBe(['@xl' => 3, '!@lg' => 3])
        ->and($widgetWithOneStat->instance()->getSectionContentComponent()->getColumns())
        ->toBe(['@xl' => 3, '!@lg' => 3])
        ->and($widgetWithTwoStats->instance()->getSectionContentComponent()->getColumns())
        ->toBe(['@xl' => 3, '!@lg' => 3]);
});

it('returns a 4-column layout when stat count mod 3 is 1 via `getColumns()`', function (): void {
    $widget = Livewire::test(TestStatsOverviewWidgetFourStats::class);

    expect($widget->instance()->getSectionContentComponent()->getColumns())
        ->toBe(['@xl' => 4, '!@lg' => 4]);
});

it('returns a 3-column layout when stat count mod 3 is not 1 via `getColumns()`', function (): void {
    $widget = Livewire::test(TestStatsOverviewWidgetThreeStats::class);

    expect($widget->instance()->getSectionContentComponent()->getColumns())
        ->toBe(['@xl' => 3, '!@lg' => 3]);
});

it('returns `full` as the default `$columnSpan`', function (): void {
    $widget = Livewire::test(TestStatsOverviewWidgetDefault::class);

    expect($widget->instance()->getColumnSpan())->toBe('full');
});

it('initializes `$chartDataChecksums` on mount via `mountHasChartData()`', function (): void {
    TestStatsOverviewWidgetWithChart::$chartData = [1, 2, 3];

    $widget = Livewire::test(TestStatsOverviewWidgetWithChart::class);

    $chartDataChecksums = $widget->get('chartDataChecksums');

    expect($chartDataChecksums)->toHaveKey('stats-overview-stat-0')
        ->and($chartDataChecksums['stats-overview-stat-0'])->toBe(md5(json_encode([1, 2, 3])));
});

it('honors legacy and canonical chart container bindings', function (bool $hasLegacyBinding, bool $hasCanonicalBinding, ?string $expectedColorClass): void {
    expect(app(StatsOverviewWidgetStatChartComponent::class))->toBeInstanceOf(ChartComponent::class);

    if ($hasLegacyBinding) {
        app()->bind(StatsOverviewWidgetStatChartComponent::class, static fn (): object => new class extends StatsOverviewWidgetStatChartComponent
        {
            public function getColorMap(array $color): array
            {
                return ['bg' => 300];
            }
        });
    }

    if ($hasCanonicalBinding) {
        app()->bind(ChartComponent::class, static fn (): object => new class extends ChartComponent
        {
            public function getColorMap(array $color): array
            {
                return ['bg' => 700];
            }
        });
    }

    Stat::configureUsing(
        static fn (Stat $stat) => $stat->chartColor('success'),
        during: fn () => Livewire::test(TestStatsOverviewWidgetWithChart::class)
            ->when(
                $expectedColorClass !== null,
                fn ($livewire) => $livewire->assertSeeHtml($expectedColorClass),
                fn ($livewire) => $livewire
                    ->assertDontSeeHtml('fi-bg-color-300')
                    ->assertDontSeeHtml('fi-bg-color-700'),
            ),
    );
})->with([
    'default' => [false, false, null],
    'legacy binding' => [true, false, 'fi-bg-color-300'],
    'canonical binding' => [false, true, 'fi-bg-color-700'],
    'canonical binding takes precedence' => [true, true, 'fi-bg-color-700'],
]);

it('does not dispatch `updateStatsOverviewChartData` when chart data is unchanged', function (): void {
    TestStatsOverviewWidgetWithChart::$chartData = [1, 2, 3];

    Livewire::test(TestStatsOverviewWidgetWithChart::class)
        ->assertNotDispatched('updateStatsOverviewChartData')
        ->call('$refresh')
        ->assertNotDispatched('updateStatsOverviewChartData');
});

it('dispatches `updateStatsOverviewChartData` when chart data changes via `renderingHasChartData()`', function (): void {
    TestStatsOverviewWidgetWithChart::$chartData = [1, 2, 3];

    $widget = Livewire::test(TestStatsOverviewWidgetWithChart::class);

    TestStatsOverviewWidgetWithChart::$chartData = [4, 5, 6];

    $widget
        ->call('$refresh')
        ->assertDispatched('updateStatsOverviewChartData', key: 'stats-overview-stat-0', data: [4, 5, 6]);
});

it('only sends chart data for visible stats', function (): void {
    TestStatsOverviewWidgetWithHiddenChart::$chartData = [1, 2, 3];

    $widget = Livewire::test(TestStatsOverviewWidgetWithHiddenChart::class)
        ->assertSee('Visible')
        ->assertDontSee('Hidden');

    expect($widget->get('chartDataChecksums'))
        ->toHaveKey('stats-overview-stat-0')
        ->not->toHaveKey('stats-overview-stat-1');

    TestStatsOverviewWidgetWithHiddenChart::$chartData = [4, 5, 6];

    $widget
        ->call('$refresh')
        ->assertDispatched('updateStatsOverviewChartData', key: 'stats-overview-stat-0', data: [4, 5, 6])
        ->assertNotDispatched('updateStatsOverviewChartData', key: 'stats-overview-stat-1');
});

it('initializes `$chartColorChecksums` on mount via `mountHasChartData()`', function (): void {
    TestStatsOverviewWidgetWithChart::$chartData = [1, 2, 3];

    expect(Livewire::test(TestStatsOverviewWidgetWithChart::class)->get('chartColorChecksums'))
        ->toHaveKey('stats-overview-stat-0');
});

it('does not dispatch `updateStatsOverviewChartColor` when the chart color is unchanged', function (): void {
    TestStatsOverviewWidgetWithChartColor::$chartColor = 'success';

    Livewire::test(TestStatsOverviewWidgetWithChartColor::class)
        ->call('$refresh')
        ->assertNotDispatched('updateStatsOverviewChartColor');
});

it('dispatches `updateStatsOverviewChartColor` with the new classes when `chartColor()` changes', function (): void {
    TestStatsOverviewWidgetWithChartColor::$chartColor = 'success';

    $widget = Livewire::test(TestStatsOverviewWidgetWithChartColor::class);

    TestStatsOverviewWidgetWithChartColor::$chartColor = 'danger';

    $widget
        ->call('$refresh')
        ->assertDispatched(
            'updateStatsOverviewChartColor',
            static fn (string $event, array $parameters): bool => ($parameters['key'] === 'stats-overview-stat-0')
                && str_contains($parameters['class'], 'fi-wi-stats-overview-stat-chart')
                && str_contains($parameters['class'], 'fi-color-danger')
                && (! str_contains($parameters['class'], 'fi-color-success')),
        )
        ->assertNotDispatched('updateStatsOverviewChartData');
});

it('dispatches the custom color styles of an array `chartColor()` with `updateStatsOverviewChartColor`', function (): void {
    TestStatsOverviewWidgetWithChartColor::$chartColor = 'success';

    $widget = Livewire::test(TestStatsOverviewWidgetWithChartColor::class);

    TestStatsOverviewWidgetWithChartColor::$chartColor = [500 => 'oklch(0.5 0.2 30)'];

    $widget
        ->call('$refresh')
        ->assertDispatched(
            'updateStatsOverviewChartColor',
            static fn (string $event, array $parameters): bool => str_contains($parameters['class'], 'fi-color')
                && str_contains((string) $parameters['style'], 'oklch(0.5 0.2 30)'),
        );
});

it('renders values considered filled by `filled()` instead of the placeholder', function (mixed $value): void {
    TestStatsOverviewWidgetWithPlaceholder::$value = $value;

    Livewire::test(TestStatsOverviewWidgetWithPlaceholder::class)
        ->assertSeeHtml('class="fi-wi-stats-overview-stat-value"')
        ->assertDontSeeHtml('class="fi-wi-stats-overview-stat-placeholder"')
        ->assertDontSee('Not available');
})->with([
    'integer zero' => [0],
    'string zero' => ['0'],
    'false' => [false],
]);

it('renders `placeholder()` for values considered blank by `blank()`', function (mixed $value): void {
    TestStatsOverviewWidgetWithPlaceholder::$value = $value;

    Livewire::test(TestStatsOverviewWidgetWithPlaceholder::class)
        ->assertSeeHtml('class="fi-wi-stats-overview-stat-placeholder"')
        ->assertDontSeeHtml('class="fi-wi-stats-overview-stat-value"')
        ->assertSee('Not available');
})->with([
    'null' => [null],
    'empty string' => [''],
    'whitespace-only string' => ['   '],
]);

it('renders accessible charts in light and dark modes', function (): void {
    $this->actingAs(User::factory()->create());

    $page = visit('/stats-overview-widget-browser-test');

    $page
        ->assertVisible('[data-testid="orders-stat"] canvas')
        ->assertNoSmoke()
        ->assertNoAccessibilityIssues();

    $page->inDarkMode()
        ->assertVisible('[data-testid="orders-stat"] canvas')
        ->assertNoSmoke()
        ->assertNoAccessibilityIssues();
});

it('repaints the chart in the new `chartColor()` after a re-render', function (): void {
    $this->actingAs(User::factory()->create());

    $page = visit('/stats-overview-widget-trend-browser-test');

    $page->assertVisible('[data-testid="trend-stat"] canvas');

    $page->click('[data-testid="is-falling"]');

    // The chart is `wire:ignore`, so its color classes only change through `updateStatsOverviewChartColor`.
    $page->page()->locator('[data-testid="trend-stat"] .fi-wi-stats-overview-stat-chart.fi-color-danger')->waitFor();

    $page
        ->assertAttributeDoesntContain('[data-testid="trend-stat"] .fi-wi-stats-overview-stat-chart', 'class', 'fi-color-success')
        ->assertNoSmoke();
});

class TestStatsOverviewWidgetDefault extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        return [];
    }
}

class TestStatsOverviewWidgetWithHeading extends StatsOverviewWidget
{
    protected ?string $heading = 'Overview';

    protected function getStats(): array
    {
        return [];
    }
}

class TestStatsOverviewWidgetWithDescription extends StatsOverviewWidget
{
    protected ?string $description = 'Key metrics';

    protected function getStats(): array
    {
        return [];
    }
}

class TestStatsOverviewWidgetWithChart extends StatsOverviewWidget
{
    /**
     * @var array<int>
     */
    public static array $chartData = [1, 2, 3];

    protected function getStats(): array
    {
        return [
            Stat::make('Users', 100)
                ->chart(static::$chartData),
        ];
    }
}

class TestStatsOverviewWidgetWithHiddenChart extends StatsOverviewWidget
{
    /**
     * @var array<int>
     */
    public static array $chartData = [1, 2, 3];

    protected function getStats(): array
    {
        return [
            Stat::make('Visible', 100)
                ->chart(static::$chartData),
            Stat::make('Hidden', 200)
                ->chart(static::$chartData)
                ->hidden(fn (StatsOverviewWidget $livewire): bool => $livewire instanceof self),
        ];
    }
}

class TestStatsOverviewWidgetWithPlaceholder extends StatsOverviewWidget
{
    public static mixed $value = null;

    protected function getStats(): array
    {
        return [
            Stat::make('Value', static::$value)
                ->placeholder('Not available'),
        ];
    }
}

class TestStatsOverviewWidgetOneStat extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        return [
            Stat::make('Users', 100),
        ];
    }
}

class TestStatsOverviewWidgetTwoStats extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        return [
            Stat::make('Users', 100),
            Stat::make('Revenue', 200),
        ];
    }
}

class TestStatsOverviewWidgetThreeStats extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        return [
            Stat::make('Users', 100),
            Stat::make('Revenue', 200),
            Stat::make('Orders', 300),
        ];
    }
}

class TestStatsOverviewWidgetFourStats extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        return [
            Stat::make('Users', 100),
            Stat::make('Revenue', 200),
            Stat::make('Orders', 300),
            Stat::make('Returns', 50),
        ];
    }
}

class TestStatsOverviewWidgetWithChartColor extends StatsOverviewWidget
{
    /**
     * @var string | array<int, string>
     */
    public static string | array $chartColor = 'success';

    protected function getStats(): array
    {
        return [
            Stat::make('Users', 100)
                ->chart([1, 2, 3])
                ->chartColor(static::$chartColor),
        ];
    }
}
