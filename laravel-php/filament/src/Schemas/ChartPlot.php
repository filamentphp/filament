<?php

namespace Filament\Schemas;

use Filament\Context;
use Filament\Schemas\Components\Chart;
use Filament\Schemas\Components\Component;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;

/** @internal */
class ChartPlot extends Component
{
    protected const bool CAN_CONTAIN_CHILDREN = false;

    public function __construct(
        protected Chart $chart,
    ) {}

    public function getType(): string
    {
        return 'chart-plot';
    }

    public function hasLazyLoadingConfiguration(): bool
    {
        return $this->isLazyLoaded !== false;
    }

    public function isLazyLoaded(Context $context): bool
    {
        return $context->forComponent($this->chart)->evaluateBoolean($this->isLazyLoaded, $this->chart, 'lazyLoaded');
    }

    public function getLazyLoadingPlaceholder(Context $context): View | Htmlable | null
    {
        return $this->chart->getLazyLoadingPlaceholder($context->forComponent($this->chart)->inside(''));
    }

    public function getPollingInterval(Context $context): ?string
    {
        return $context->forComponent($this->chart)->prop('pollingInterval', $this->pollingInterval, $this->chart);
    }

    public function getProps(Context $context): array
    {
        return $this->chart->getPlotProps($context->forComponent($this->chart));
    }
}
