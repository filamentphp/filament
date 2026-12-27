<?php

namespace Filament\Schemas\Components;

use BackedEnum;
use Closure;
use Filament\Color;
use Filament\Context;
use Filament\Html;
use Filament\Localization;
use Filament\Schema;
use Filament\Schemas\ChartPlot;
use Filament\Schemas\Slot;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\HtmlString;
use LogicException;

class Chart extends Component
{
    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var string | Htmlable | Closure(mixed ...): (string | Htmlable | null) | null */
    protected string | Htmlable | Closure | null $heading = null;

    /** @var string | Htmlable | Closure(mixed ...): (string | Htmlable | null) | null */
    protected string | Htmlable | Closure | null $description = null;

    protected bool | Closure $isCollapsible = false;

    protected string | BackedEnum | Closure $color = 'primary';

    protected string | Closure | null $maxHeight = null;

    /** @var array<string, mixed> | Closure(mixed ...): array<string, mixed> */
    protected array | Closure $data = [];

    /** @var array<string, mixed> | Closure(mixed ...): (array<string, mixed> | null) | null */
    protected array | Closure | null $options = null;

    /** @var string | View | Htmlable | Closure(mixed ...): (string | View | Htmlable | null) | null */
    protected string | View | Htmlable | Closure | null $chartAssistiveContent = null;

    protected bool | Closure | null $isEmpty = null;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isPlotLazyLoaded = false;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $plotPollingInterval = null;

    /** @param string | Closure(mixed ...): string $chartType */
    public function __construct(
        protected string | Closure $chartType,
    ) {}

    public static function make(string | Closure $type): static
    {
        return app(static::class, ['chartType' => $type]);
    }

    public function heading(string | Htmlable | Closure | null $heading): static
    {
        $this->heading = $heading;

        return $this;
    }

    public function description(string | Htmlable | Closure | null $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function collapsible(bool | Closure $condition = true): static
    {
        $this->isCollapsible = $condition;

        return $this;
    }

    public function color(string | BackedEnum | Closure $color): static
    {
        $this->color = $color;

        return $this;
    }

    public function maxHeight(string | Closure | null $height): static
    {
        $this->maxHeight = $height;

        return $this;
    }

    /** @param array<string, mixed> | Closure $data */
    public function data(array | Closure $data): static
    {
        $this->data = $data;

        return $this;
    }

    /** @param array<string, mixed> | Closure | null $options */
    public function options(array | Closure | null $options): static
    {
        $this->options = $options;

        return $this;
    }

    public function chartAssistiveContent(string | View | Htmlable | Closure | null $content): static
    {
        $this->chartAssistiveContent = $content;

        return $this;
    }

    public function empty(bool | Closure | null $condition = true): static
    {
        $this->isEmpty = $condition;

        return $this;
    }

    public function emptyState(Component | Closure | null $emptyState): static
    {
        if ($emptyState === null) {
            unset($this->slots['emptyState']);

            return $this;
        }

        $this->slots['emptyState'] = app(Slot::class, ['name' => 'emptyState', 'owner' => $this, 'allowsFields' => false])
            ->schema($emptyState instanceof Closure
                ? static function (Context $context, Chart $component) use ($emptyState): array {
                    $default = EmptyState::make(Localization::get('filament-widgets::chart.empty.heading'))->icon('schemas::chart.empty-state')->iconColor(Color::Gray)->contained(false);

                    $replacement = $context->forComponent($component)->prop('emptyState', $emptyState, $component, ['emptyState' => $default]) ?? $default;

                    if (! $replacement instanceof Component) {
                        throw new LogicException('The chart empty state callback must return a schema component or null.');
                    }

                    return [$replacement];
                }
                : [$emptyState]);

        return $this;
    }

    public function lazyLoaded(bool | Closure $condition = true): static
    {
        $this->isPlotLazyLoaded = $condition;

        return $this;
    }

    public function poll(string | Closure | null $interval): static
    {
        $this->plotPollingInterval = $interval;

        return $this;
    }

    public function getType(): string
    {
        return 'chart';
    }

    protected function needsKey(): bool
    {
        return $this->isPlotLazyLoaded !== false || $this->plotPollingInterval !== null || parent::needsKey();
    }

    public function getKey(): ?string
    {
        return parent::getKey() ?? $this->inferKeyFromHeading($this->heading, 'chart');
    }

    public function validate(): void
    {
        if ($this->needsKey() && blank($this->getKey())) {
            throw new LogicException('Give this chart a key() or a fixed heading.');
        }
    }

    public function getSchema(?Context $context = null, array $parameters = []): Schema
    {
        // Empty-state actions belong to the frame, outside the read-only refresh target.
        $plot = app(ChartPlot::class, ['chart' => $this]);

        if ($this->isPlotLazyLoaded !== false || $this->plotPollingInterval !== null) {
            $plot->key('plot')->lazyLoaded($this->isPlotLazyLoaded)->poll($this->plotPollingInterval);
        }

        return Schema::make()->components([$plot]);
    }

    public function getProps(Context $context): array
    {
        $heading = $context->prop('heading', $this->heading, $this);
        $description = $context->prop('description', $this->description, $this);

        return [
            'heading' => blank($heading) ? null : Html::content($heading),
            'description' => blank($description) ? null : Html::content($description),
            'collapsible' => $this->evaluateBoolean($this->isCollapsible, $context, 'collapsible'),
        ];
    }

    /** @return array<string, mixed> */
    protected function getData(Context $context): array
    {
        return $context->prop('data', $this->data, $this);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> | null
     */
    protected function getOptions(Context $context, array $data): ?array
    {
        return $context->prop('options', $this->options, $this, ['data' => $data]);
    }

    /** @return array<string, mixed> */
    public function getPlotProps(Context $context): array
    {
        $type = $context->prop('chartType', $this->chartType, $this);

        if (! in_array($type, ['line', 'bar', 'pie', 'doughnut', 'scatter', 'bubble', 'radar', 'polarArea'], true)) {
            throw new LogicException("Unsupported chart type [{$type}].");
        }

        $data = $this->getData($context);
        $parameters = ['data' => $data];

        if ($this->isEmpty === null ? $data === [] : $this->evaluateBoolean($this->isEmpty, $context, 'empty', $parameters)) {
            return ['emptyStateHeading' => Localization::get('filament-widgets::chart.empty.heading')];
        }

        $content = $context->prop('chartAssistiveContent', $this->chartAssistiveContent, $this, $parameters);

        if ($content instanceof View) {
            $content = new HtmlString($content->render());
        }

        $placeholder = $this->getLazyLoadingPlaceholder($context->inside(''));
        $options = $this->getOptions($context, $data);
        $maxHeight = $context->prop('maxHeight', $this->maxHeight, $this);

        return [
            'chartType' => $type,
            'data' => (object) $data,
            'color' => Color::resolveName($context->prop('color', $this->color, $this), 'chart'),
            'maxHeight' => blank($maxHeight) ? null : $maxHeight,
            'options' => $options === null ? null : (object) $options,
            'chartAssistiveContent' => $content === null ? null : Html::content($content),
            ...($placeholder === null ? [] : ['placeholder' => $placeholder instanceof View ? $placeholder->render() : $placeholder->toHtml()]),
        ];
    }
}
