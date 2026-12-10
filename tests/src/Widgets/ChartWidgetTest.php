<?php

namespace Filament\Tests\Widgets;

use DOMDocument;
use DOMXPath;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\HtmlString;
use Livewire\Livewire;

uses(TestCase::class);

it('has deferred filters disabled by default', function (): void {
    $widget = Livewire::test(TestChartWidgetDefault::class);

    expect($widget->instance()->hasDeferredFilters())->toBeFalse();
});

it('can enable deferred filters via `$hasDeferredFilters` property', function (): void {
    $widget = Livewire::test(TestChartWidgetWithDeferredFiltersProperty::class);

    expect($widget->instance()->hasDeferredFilters())->toBeTrue();
});

it('initializes both `$filters` and `$deferredFilters` on mount when deferred', function (): void {
    Livewire::test(TestChartWidgetWithDeferredFiltersProperty::class)
        ->assertSet('filters', ['year' => '2024'])
        ->assertSet('deferredFilters', ['year' => '2024']);
});

it('updates `$filters` immediately without exposing `filtersForm()` when deferred is disabled', function (): void {
    Livewire::test(TestChartWidgetDefault::class)
        ->assertSet('filters', ['year' => '2024'])
        ->set('filters.year', '2023')
        ->assertSet('filters', ['year' => '2023'])
        ->call('filtersForm')
        ->assertForbidden();
});

it('updates only `$deferredFilters` when changed with deferred enabled', function (): void {
    Livewire::test(TestChartWidgetWithDeferredFiltersProperty::class)
        ->assertSet('filters', ['year' => '2024'])
        ->assertSet('deferredFilters', ['year' => '2024'])
        ->set('deferredFilters.year', '2023')
        ->assertSet('filters', ['year' => '2024'])
        ->assertSet('deferredFilters', ['year' => '2023']);
});

it('applies deferred filters when `applyFilters()` is called', function (): void {
    Livewire::test(TestChartWidgetWithDeferredFiltersProperty::class)
        ->set('deferredFilters.year', '2023')
        ->call('applyFilters')
        ->assertSet('filters', ['year' => '2023'])
        ->assertSet('deferredFilters', ['year' => '2023']);
});

it('resets filters to defaults', function (string $widgetClass, bool $isDeferred, string $method): void {
    $widget = Livewire::test($widgetClass)
        ->set($isDeferred ? 'deferredFilters.year' : 'filters.year', '2022');

    if ($isDeferred) {
        $widget->call('applyFilters');
    }

    $widget->assertSet('filters', ['year' => '2022'])
        ->assertDispatched('updateChartData', data: [
            'datasets' => [['label' => 'Data for 2022', 'data' => [10, 20, 30]]],
            'labels' => ['Jan', 'Feb', 'Mar'],
        ])
        ->call($method)
        ->assertSet('filters', ['year' => '2024'])
        ->assertDispatched('updateChartData', data: [
            'datasets' => [['label' => 'Data for 2024', 'data' => [10, 20, 30]]],
            'labels' => ['Jan', 'Feb', 'Mar'],
        ]);

    if ($isDeferred) {
        $widget->assertSet('deferredFilters', ['year' => '2024']);
    }
})->with([
    'immediate' => [TestChartWidgetDefault::class, false],
    'deferred' => [TestChartWidgetWithDeferredFiltersProperty::class, true],
])->with(['resetFilters', 'resetFiltersForm']);

it('can override `hasDeferredFilters()` for dynamic behavior', function (): void {
    $widget = Livewire::test(TestChartWidgetWithDynamicDeferredFilters::class);

    expect($widget->instance()->hasDeferredFilters())->toBeTrue();
});

it('uses `statePath("deferredFilters")` when deferred', function (): void {
    $widget = Livewire::test(TestChartWidgetWithDeferredFiltersProperty::class);

    expect($widget->instance()->getFiltersForm()->getStatePath())->toBe('deferredFilters');
});

it('uses `statePath("filters")` when not deferred', function (): void {
    $widget = Livewire::test(TestChartWidgetDefault::class);

    expect($widget->instance()->getFiltersForm()->getStatePath())->toBe('filters');
});

it('returns `primary` as default value from `getColor()`', function (): void {
    $widget = Livewire::test(TestChartWidgetDefault::class);

    expect($widget->instance()->getColor())->toBe('primary');
});

it('returns custom color from `getColor()` when `$color` is overridden', function (): void {
    $widget = Livewire::test(TestChartWidgetWithCustomColor::class);

    expect($widget->instance()->getColor())->toBe('success');
});

it('returns `false` from `isCollapsible()` by default', function (): void {
    $widget = Livewire::test(TestChartWidgetDefault::class);

    expect($widget->instance()->isCollapsible())->toBeFalse();
});

it('returns `true` from `isCollapsible()` when `$isCollapsible` is overridden', function (): void {
    $widget = Livewire::test(TestChartWidgetCollapsible::class);

    expect($widget->instance()->isCollapsible())->toBeTrue();
});

it('returns heading from `getHeading()`', function (): void {
    $widget = Livewire::test(TestChartWidgetWithHeading::class);

    expect($widget->instance()->getHeading())->toBe('Sales over time');
});

it('returns `null` from `getHeading()` by default', function (): void {
    $widget = Livewire::test(TestChartWidgetDefault::class);

    expect($widget->instance()->getHeading())->toBeNull();
});

it('returns description from `getDescription()`', function (): void {
    $widget = Livewire::test(TestChartWidgetWithDescription::class);

    expect($widget->instance()->getDescription())->toBe('A summary of sales');
});

it('returns `null` from `getDescription()` by default', function (): void {
    $widget = Livewire::test(TestChartWidgetDefault::class);

    expect($widget->instance()->getDescription())->toBeNull();
});

it('returns `null` from `getChartAssistiveContent()` by default', function (): void {
    $widget = Livewire::test(TestChartWidgetDefault::class);

    expect($widget->instance()->getChartAssistiveContent())->toBeNull();
});

it('renders an escaped string from `getChartAssistiveContent()`', function (): void {
    Livewire::test(TestChartWidgetWithStringAssistiveContent::class)
        ->assertSeeHtml('class="fi-wi-chart-assistive-content fi-sr-only"')
        ->assertSee('<strong>Sales increased</strong>')
        ->assertDontSeeHtml('<strong>Sales increased</strong>');
});

it('renders an `Htmlable` from `getChartAssistiveContent()`', function (): void {
    Livewire::test(TestChartWidgetWithHtmlableAssistiveContent::class)
        ->assertSeeHtml('<strong>Sales increased</strong>');
});

it('renders a `View` from `getChartAssistiveContent()`', function (): void {
    Livewire::test(TestChartWidgetWithViewAssistiveContent::class)
        ->assertSeeHtml('<caption>Monthly sales</caption>')
        ->assertSeeHtml('<th scope="col">Month</th>')
        ->assertSeeHtml('<th scope="row">January</th>');
});

it('renders a `View` from `getChartAssistiveContent()` once', function (): void {
    $renderCount = 0;

    app('view')->composer('widgets.chart-assistive-content', function () use (&$renderCount): void {
        $renderCount++;
    });

    Livewire::test(TestChartWidgetWithViewAssistiveContent::class);

    expect($renderCount)->toBe(1);
});

it('does not render `getChartAssistiveContent()` in the empty state', function (): void {
    Livewire::test(TestEmptyChartWidgetWithAssistiveContent::class)
        ->assertDontSee('There is no chart data.');
});

it('exposes the chart wrapper as an image and hides the canvas', function (): void {
    $document = new DOMDocument;
    @$document->loadHTML(Livewire::test(TestChartWidgetWithDescription::class)->html());
    $xpath = new DOMXPath($document);

    expect($xpath->query('//*[@role="img" and @aria-label="A summary of sales"]//canvas[@aria-hidden="true"]')->length)
        ->toBe(1);
});

it('renders a custom loading `View` while an eager chart initializes in the browser', function (): void {
    $widget = new class extends TestChartWidgetDefault
    {
        protected static ?bool $isLazyLoaded = false;

        public function getLoadingPlaceholder(): View | Htmlable | null
        {
            return view('loading-placeholder', ['label' => 'Chart <loading>']);
        }
    };

    Livewire::component('chart-with-loading-placeholder', $widget::class);

    Livewire::test('chart-with-loading-placeholder')
        ->assertSeeHtml('data-testid="custom-loading-placeholder"')
        ->assertSeeHtml('Chart &lt;loading&gt;')
        ->assertDontSeeHtml('&lt;div data-testid=');
});

it('keeps the accessible name and alternative synchronized when the chart data is unchanged', function (): void {
    Livewire::test(TestChartWidgetWithDynamicAssistiveContent::class)
        ->assertSeeHtml('aria-label="Sales. Sales for 2024"')
        ->assertSee('The monthly sales total for 2024 is 60.')
        ->set('filter', '2023')
        ->assertSeeHtml('aria-label="Sales. Sales for 2023"')
        ->assertSee('The monthly sales total for 2023 is 60.');
});

it('keeps chart alternatives accessible when changing filters', function (): void {
    Artisan::call('filament:assets');
    $this->actingAs(User::factory()->create());

    $page = visit('/chart-widget-browser-test', ['reducedMotion' => 'reduce']);

    $page
        ->assertAttribute('[role="img"]', 'aria-label', 'Sales. Sales for 2024')
        ->assertAttribute('[role="img"] canvas', 'aria-hidden', 'true')
        ->assertSee('Monthly sales for 2024')
        ->select('select[aria-label]', '2023')
        ->assertAttribute('[role="img"]', 'aria-label', 'Sales. Sales for 2023')
        ->assertSee('Monthly sales for 2023')
        ->assertNoJavaScriptErrors()
        ->assertNoAccessibilityIssues();

    $page->inDarkMode()->assertNoAccessibilityIssues();
});

it('updates chart configuration independently of its data', function (): void {
    Artisan::call('filament:assets');
    $this->actingAs(User::factory()->create());

    $page = visit('/chart-widget-browser-test', ['reducedMotion' => 'reduce']);

    $getChartColors = <<<'JS'
        () => {
            const canvas = document.querySelector('[role="img"] canvas');
            const pixels = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data;
            const colors = { green: false, red: false, blue: false };

            for (let index = 0; index < pixels.length; index += 4) {
                const [red, green, blue, alpha] = pixels.slice(index, index + 4);

                if (alpha < 100) {
                    continue;
                }

                colors.green ||= (green > red * 1.4) && (green > blue * 1.2);
                colors.red ||= (red > green * 1.4) && (red > blue * 1.2);
                colors.blue ||= (blue > red * 1.4) && (blue > green * 1.4);
            }

            return colors;
        }
        JS;

    $page->assertScript($getChartColors, ['green' => true, 'red' => false, 'blue' => false]);

    foreach ([
        '2023' => ['green' => false, 'red' => true, 'blue' => false],
        'options' => ['green' => false, 'red' => false, 'blue' => true],
        'raw-options' => ['green' => false, 'red' => true, 'blue' => false],
        'updated-raw-options' => ['green' => false, 'red' => false, 'blue' => true],
        '2024' => ['green' => true, 'red' => false, 'blue' => false],
    ] as $filter => $colors) {
        $page->select('select[aria-label]', (string) $filter)
            ->assertScript($getChartColors, $colors);
    }

    $page->select('select[aria-label]', 'bar')
        ->assertAttribute('[data-chart-type]', 'data-chart-type', 'bar')
        ->assertScript($getChartColors, ['green' => true, 'red' => false, 'blue' => false]);

    $page->select('select[aria-label]', 'short')
        ->assertAttribute('[data-chart-type]', 'data-chart-type', 'line')
        ->assertScript('() => document.querySelector("[role=img] canvas").getBoundingClientRect().height <= 150', true)
        ->assertScript($getChartColors, ['green' => true, 'red' => false, 'blue' => false]);

    $page->select('select[aria-label]', '2024')
        ->assertScript('() => document.querySelector("[role=img] canvas").getBoundingClientRect().height > 150', true)
        ->assertScript($getChartColors, ['green' => true, 'red' => false, 'blue' => false])
        ->assertNoJavaScriptErrors();
});

class TestChartWidgetDefault extends ChartWidget
{
    use ChartWidget\Concerns\HasFiltersForm;

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        $year = (int) ($this->filters['year'] ?? 2024);

        return [
            'datasets' => [
                [
                    'label' => "Data for {$year}",
                    'data' => [10, 20, 30],
                ],
            ],
            'labels' => ['Jan', 'Feb', 'Mar'],
        ];
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('year')
                    ->options([
                        '2024' => '2024',
                        '2023' => '2023',
                        '2022' => '2022',
                    ])
                    ->default('2024'),
            ]);
    }
}

class TestChartWidgetWithDeferredFiltersProperty extends ChartWidget
{
    use ChartWidget\Concerns\HasFiltersForm;

    protected bool $hasDeferredFilters = true;

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        $year = (int) ($this->filters['year'] ?? 2024);

        return [
            'datasets' => [
                [
                    'label' => "Data for {$year}",
                    'data' => [10, 20, 30],
                ],
            ],
            'labels' => ['Jan', 'Feb', 'Mar'],
        ];
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('year')
                    ->options([
                        '2024' => '2024',
                        '2023' => '2023',
                        '2022' => '2022',
                    ])
                    ->default('2024'),
            ]);
    }
}

class TestChartWidgetWithDynamicDeferredFilters extends ChartWidget
{
    use ChartWidget\Concerns\HasFiltersForm;

    protected function getType(): string
    {
        return 'line';
    }

    #[Unexposed]
    public function hasDeferredFilters(): bool
    {
        return true;
    }

    protected function getData(): array
    {
        return [
            'datasets' => [['data' => [10, 20, 30]]],
            'labels' => ['Jan', 'Feb', 'Mar'],
        ];
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('year')->options(['2024' => '2024', '2023' => '2023'])->default('2024'),
            ]);
    }
}

class TestChartWidgetWithCustomColor extends ChartWidget
{
    protected string $color = 'success';

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        return ['datasets' => [], 'labels' => []];
    }
}

class TestChartWidgetCollapsible extends ChartWidget
{
    protected bool $isCollapsible = true;

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        return ['datasets' => [], 'labels' => []];
    }
}

class TestChartWidgetWithHeading extends ChartWidget
{
    protected ?string $heading = 'Sales over time';

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        return ['datasets' => [], 'labels' => []];
    }
}

class TestChartWidgetWithDescription extends ChartWidget
{
    protected ?string $description = 'A summary of sales';

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        return ['datasets' => [], 'labels' => []];
    }
}

abstract class TestChartWidgetWithAssistiveContent extends ChartWidget
{
    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        return ['datasets' => [['data' => [10]]], 'labels' => ['January']];
    }
}

class TestChartWidgetWithStringAssistiveContent extends TestChartWidgetWithAssistiveContent
{
    public function getChartAssistiveContent(): string
    {
        return '<strong>Sales increased</strong>';
    }
}

class TestChartWidgetWithHtmlableAssistiveContent extends TestChartWidgetWithAssistiveContent
{
    public function getChartAssistiveContent(): HtmlString
    {
        return new HtmlString('<strong>Sales increased</strong>');
    }
}

class TestChartWidgetWithViewAssistiveContent extends TestChartWidgetWithAssistiveContent
{
    public function getChartAssistiveContent(): View
    {
        return view('widgets.chart-assistive-content');
    }
}

class TestChartWidgetWithDynamicAssistiveContent extends TestChartWidgetWithAssistiveContent
{
    protected ?string $heading = 'Sales';

    public ?string $filter = '2024';

    public function getDescription(): string
    {
        return "Sales for {$this->filter}";
    }

    public function getChartAssistiveContent(): string
    {
        return "The monthly sales total for {$this->filter} is 60.";
    }
}

class TestEmptyChartWidgetWithAssistiveContent extends TestChartWidgetWithStringAssistiveContent
{
    protected function getData(): array
    {
        return [];
    }

    public function getChartAssistiveContent(): string
    {
        return 'There is no chart data.';
    }
}
