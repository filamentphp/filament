<?php

namespace Filament\Schemas\Components;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Color;
use Filament\Context;
use Filament\Html;
use Filament\Localization;
use Filament\Resources\Filters\FilterForm;
use Filament\Schema;
use Filament\Schemas\ChartPlot;
use Filament\Schemas\Method;
use Filament\Schemas\Slot;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rule;
use LogicException;
use WeakMap;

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

    /** @var array<array-key, string> | Closure(mixed ...): (array<array-key, string> | null) | null */
    protected array | Closure | null $filterOptions = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $defaultFilter = null;

    /** @var list<Component> | Closure(mixed ...): (list<Component> | null) | null */
    protected array | Closure | null $filtersFormSchema = null;

    protected bool | Closure $hasDeferredFilters = false;

    protected ?Closure $filtersTriggerAction = null;

    /** @var WeakMap<Request, array<string, array{?string, array<array-key, mixed>, array<string, mixed>, array<string, mixed>}>> | null */
    private static ?WeakMap $resolvedFilters = null;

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

    /** @param  array<array-key, string> | Closure | null  $options */
    public function filters(array | Closure | null $options): static
    {
        $this->filterOptions = $options;

        return $this;
    }

    public function filter(string | Closure | null $default): static
    {
        $this->defaultFilter = $default;

        return $this;
    }

    /** @param  list<Component> | Closure | null  $components */
    public function filtersForm(array | Closure | null $components): static
    {
        $this->filtersFormSchema = $components;

        return $this;
    }

    public function deferFilters(bool | Closure $condition = true): static
    {
        $this->hasDeferredFilters = $condition;

        return $this;
    }

    public function filtersTriggerAction(?Closure $callback): static
    {
        $this->filtersTriggerAction = $callback;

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
        return $this->isPlotLazyLoaded !== false || $this->plotPollingInterval !== null || $this->hasFilters() || parent::needsKey();
    }

    public function getKey(): ?string
    {
        return parent::getKey() ?? $this->inferKeyFromHeading($this->heading, 'chart', isDynamic: $this->data instanceof Closure);
    }

    protected function hasFilters(): bool
    {
        return $this->filterOptions !== null || $this->filtersFormSchema !== null;
    }

    public function getMethods(): array
    {
        if (! $this->hasFilters()) {
            return parent::getMethods();
        }

        return [
            ...parent::getMethods(),
            'applyFilters' => Method::make(function (Context $context, array $arguments): array {
                [$filter, $filters] = [$arguments['filter'] ?? null, $arguments['filters'] ?? null];

                if (($filter !== null && ! is_string($filter)) || ($filters !== null && ! is_array($filters))) {
                    abort(422);
                }

                $this->validateFilter($context, $filter);
                $form = $this->getFilterForm($context);

                if ($form !== null && ($arguments['reset'] ?? false) === true) {
                    [$filters, , $drafts] = $form->resolveInitialInput($context, null);

                    return ['filters' => (object) $filters, ...$drafts === [] ? [] : ['drafts' => (object) $drafts]];
                }

                // Defaults that don't pass validation are shown without being applied, so nothing is.
                if ($filters !== null && ($filters !== [] || $form?->resolveInitialInput($context, null)[0] !== [])) {
                    $form?->validatedRequestData($filters);
                }

                return ['filters' => (object) ($filters ?? [])];
            }),
        ];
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
        } elseif (filled($this->getKey()) && ($this->data instanceof Closure || $this->hasFilters())) {
            // The plot refreshes on its own when the filters or page state it reads change.
            $plot->key('plot');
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
            ...$this->getFilterProps($context),
        ];
    }

    /** @return array<string, mixed> */
    protected function getFilterProps(Context $context): array
    {
        if (! $this->hasFilters()) {
            return [];
        }

        // The frame shows the applied filters but only the plot refreshes when they change.
        [$filter, , $input, $drafts] = $this->resolveFilters($context, track: false);
        $props = [];
        $options = $this->getFilterOptions($context);

        if ($options !== null) {
            $props['filter'] = [
                'options' => array_map(static fn (string | int $value, string $label): array => ['value' => (string) $value, 'label' => $label], array_keys($options), $options),
                'value' => $filter,
            ];
        }

        if (($form = $this->getFilterForm($context)) !== null) {
            $action = Action::make('openFilters')
                ->label(Localization::get('filament-widgets::chart.actions.filter.label'))
                ->iconButton()
                ->icon('widgets::chart-widget.filter')
                ->color('gray');
            $action = $context->evaluate($this->filtersTriggerAction, $this, ['action' => $action]) ?? $action;

            if (! $action instanceof Action) {
                throw new LogicException('Return the filters trigger action or nothing.');
            }

            $props['filtersForm'] = [
                ...$form->getFiltersProps($context, $input, $drafts),
                ...$this->evaluateBoolean($this->hasDeferredFilters, $context, 'deferFilters') ? ['deferred' => true] : [],
                'triggerAction' => $action->renderStandaloneTrigger($context),
            ];
        }

        return $props;
    }

    /** @return array<array-key, string> | null */
    protected function getFilterOptions(Context $context): ?array
    {
        return $context->prop('filters', $this->filterOptions, $this);
    }

    protected function getFilterForm(Context $context): ?FilterForm
    {
        $schema = $context->prop('filtersForm', $this->filtersFormSchema, $this);

        return $schema === null ? null : FilterForm::make('filters')->submitAction(false)->submitDirectly()->schema($schema);
    }

    protected function validateFilter(Context $context, ?string $filter): void
    {
        Validator::make(['filter' => $filter], ['filter' => ['nullable', Rule::in(array_map(strval(...), array_keys($this->getFilterOptions($context) ?? [])))]])->validate();
    }

    /**
     * The chart's applied filters: the choice and form values validated for callbacks, then the form input and invalid defaults for the browser.
     *
     * @return array{?string, array<array-key, mixed>, array<string, mixed>, array<string, mixed>}
     */
    protected function resolveFilters(Context $context, bool $track = true): array
    {
        $chart = $context->getResolvedComponent();

        while ($chart !== null && $chart->component !== $this) {
            $chart = $chart->ancestors === [] ? null : $chart->ancestors[array_key_last($chart->ancestors)];
        }

        if ($chart === null || ! $this->hasFilters()) {
            return [null, [], [], []];
        }

        $sent = $context->readPageState('chartFilters.' . $chart->key, $track);
        $resolved = self::$resolvedFilters[$context->request][$chart->key] ?? null;

        if ($resolved !== null) {
            return $resolved;
        }

        $options = $this->getFilterOptions($context);
        $filter = null;

        if ($options !== null) {
            if (is_array($sent) && array_key_exists('filter', $sent)) {
                $filter = is_string($sent['filter']) || $sent['filter'] === null ? $sent['filter'] : abort(422);
                $filter = $filter === '' ? null : $filter;
                $this->validateFilter($context, $filter);
            } else {
                $filter = $context->prop('filter', $this->defaultFilter, $this);
                $filter = $filter !== null && array_key_exists($filter, $options) ? $filter : null;
            }
        }

        $form = $this->getFilterForm($context);

        if ($form === null) {
            $result = [$filter, [], [], []];
        } elseif (is_array($sent) && ($sent['filters'] ?? null) === [] && ($initial = $form->resolveInitialInput($context, null))[0] === []) {
            // Defaults that don't pass validation are shown without being applied, so nothing is.
            $result = [$filter, $initial[1], [], []];
        } elseif (is_array($sent) && is_array($sent['filters'] ?? null)) {
            $result = [$filter, $form->validatedRequestData($sent['filters']), FilterForm::named($sent['filters']) ?? [], []];
        } else {
            [$input, $values, $drafts] = $form->resolveInitialInput($context, null);
            $result = [$filter, $values, $input, $drafts];
        }

        $resolved = self::$resolvedFilters ??= new WeakMap;
        $resolved[$context->request] = [...$resolved[$context->request] ?? [], $chart->key => $result];

        return $result;
    }

    /** @return array{filter: ?string, filters: array<array-key, mixed>} */
    protected function getFilterParameters(Context $context): array
    {
        [$filter, $filters] = $this->resolveFilters($context);

        return ['filter' => $filter, 'filters' => $filters];
    }

    /** @return array<string, mixed> */
    protected function getData(Context $context): array
    {
        return $context->prop('data', $this->data, $this, $this->getFilterParameters($context));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> | null
     */
    protected function getOptions(Context $context, array $data): ?array
    {
        return $context->prop('options', $this->options, $this, ['data' => $data, ...$this->getFilterParameters($context)]);
    }

    /** @return array<string, mixed> */
    public function getPlotProps(Context $context): array
    {
        $type = $context->prop('chartType', $this->chartType, $this);

        if (! in_array($type, ['line', 'bar', 'pie', 'doughnut', 'scatter', 'bubble', 'radar', 'polarArea'], true)) {
            throw new LogicException("Unsupported chart type [{$type}].");
        }

        $data = $this->getData($context);
        $parameters = ['data' => $data, ...$this->getFilterParameters($context)];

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
