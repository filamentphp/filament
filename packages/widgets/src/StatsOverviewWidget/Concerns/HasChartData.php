<?php

namespace Filament\Widgets\StatsOverviewWidget\Concerns;

use Filament\Support\Components\Attributes\Unexposed;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Livewire\Attributes\Locked;

trait HasChartData
{
    /**
     * @var array<string, string>
     */
    #[Locked]
    public array $chartDataChecksums = [];

    #[Unexposed]
    public function mountHasChartData(): void
    {
        $this->chartDataChecksums = $this->getStatChartDataChecksums();
    }

    #[Unexposed]
    public function renderingHasChartData(): void
    {
        $this->updateChartData();
    }

    #[Unexposed]
    public function updateChartData(): void
    {
        foreach ($this->getVisibleStatsWithCharts() as $stat) {
            $key = $stat->getKey(isAbsolute: false);

            if ($key === null) {
                continue;
            }

            $newChecksum = $stat->generateChartDataChecksum();

            if (($this->chartDataChecksums[$key] ?? null) === $newChecksum) {
                continue;
            }

            $this->chartDataChecksums[$key] = $newChecksum;

            $this->dispatch('updateStatsOverviewChartData', key: $key, data: array_values($stat->getChart()));
        }
    }

    /**
     * @return array<string, string>
     */
    protected function getStatChartDataChecksums(): array
    {
        $checksums = [];

        foreach ($this->getVisibleStatsWithCharts() as $stat) {
            $key = $stat->getKey(isAbsolute: false);

            if ($key === null) {
                continue;
            }

            $checksums[$key] = $stat->generateChartDataChecksum();
        }

        return $checksums;
    }

    /**
     * @return array<Stat>
     */
    protected function getVisibleStatsWithCharts(): array
    {
        // Stats are rendered through the `content` schema, which leaves out hidden components, so chart data is only sent for the stats that it renders.
        return array_filter(
            $this->getSchema('content')?->getFlatComponents(withActions: false) ?? [],
            static fn (mixed $component): bool => ($component instanceof Stat) && ($component->getChart() !== null),
        );
    }
}
