<?php

namespace Filament\Tests\Fixtures\Widgets;

use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\View\View;

class ChartWidgetWithAssistiveContent extends ChartWidget
{
    protected static bool $isLazy = false;

    protected ?string $heading = 'Sales';

    protected ?string $pollingInterval = null;

    public ?string $filter = '2024';

    public function getColor(): string
    {
        return $this->filter === '2023' ? 'danger' : 'success';
    }

    public function getDescription(): string
    {
        return "Sales for {$this->filter}";
    }

    public function getChartAssistiveContent(): View
    {
        return view()->file(dirname(__DIR__, 3) . '/resources/views/widgets/chart-assistive-content.blade.php', [
            'year' => $this->filter,
        ]);
    }

    protected function getData(): array
    {
        return [
            'datasets' => [
                [
                    'label' => 'Sales',
                    'data' => [10, 20, 30],
                ],
            ],
            'labels' => ['January', 'February', 'March'],
        ];
    }

    protected function getFilters(): array
    {
        return [
            '2024' => '2024',
            '2023' => '2023',
            'options' => 'Array options',
            'raw-options' => 'JavaScript options',
            'updated-raw-options' => 'Updated JavaScript options',
            'bar' => 'Bar chart',
            'short' => 'Short chart',
        ];
    }

    protected function getOptions(): array | RawJs | null
    {
        return match ($this->filter) {
            'options' => ['borderColor' => '#0000ff', 'pointBackgroundColor' => '#0000ff'],
            'raw-options' => RawJs::make("{borderColor: () => '#ff0000', pointBackgroundColor: '#ff0000'}"),
            'updated-raw-options' => RawJs::make("{borderColor: () => '#0000ff', pointBackgroundColor: '#0000ff'}"),
            default => null,
        };
    }

    protected function getMaxHeight(): ?string
    {
        return $this->filter === 'short' ? '150px' : null;
    }

    protected function getType(): string
    {
        return $this->filter === 'bar' ? 'bar' : 'line';
    }
}
