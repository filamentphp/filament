<?php

namespace Filament\Infolists\Components;

use Closure;
use Filament\Actions\Action;
use Filament\Alignment;
use Filament\Context;
use Filament\Expression;
use Filament\Infolists\Concerns\HasEntryName;
use Filament\Infolists\Concerns\HasEntrySlots;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Slot;
use Filament\Subject\HasRequiredAttributes;
use Filament\Support\State\LazyLoadedStateGroup;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use ReflectionMethod;
use stdClass;
use UnitEnum;

abstract class Entry extends Component
{
    use HasEntryName {
        getSlots as getEntrySlots;
    }
    use HasEntrySlots;
    use HasRequiredAttributes;

    /** @var array<class-string, bool> */
    private static array $lazyLoadedStateOverrides = [];

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isStateLazyLoaded = false;

    protected ?LazyLoadedStateGroup $lazyLoadedStateGroup = null;

    /** @var string | Closure(mixed ...): string | null */
    protected string | Closure | null $lazyLoadedStateKey = null;

    protected bool $hasState = false;

    // Keep `Stringable` objects intact until `getState()` can reject them instead of coercing records to JSON.
    /** @var string | int | float | bool | iterable<array-key, mixed> | stdClass | Expression<string | int | float | bool | null> | Closure | null */
    protected mixed $state = null;

    /** @var string | int | float | bool | iterable<array-key, mixed> | stdClass | Expression<string | int | float | bool | null> | Closure | null */
    protected mixed $default = null;

    /** @var Alignment | Expression<Alignment | string> | Closure(mixed ...): (Alignment | string) */
    protected Alignment | Expression | Closure $alignment = Alignment::Start;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $tooltip = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $emptyTooltip = null;

    protected ?Action $action = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $url = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $shouldOpenUrlInNewTab = false;

    protected function needsKey(): bool
    {
        return $this->hasLazyLoadedStateConfiguration() || parent::needsKey();
    }

    public function lazyLoadedState(bool | Closure $condition = true, ?LazyLoadedStateGroup $group = null, string | Closure | null $key = null): static
    {
        $this->isStateLazyLoaded = $condition;
        $this->lazyLoadedStateGroup = $group;
        $this->lazyLoadedStateKey = $key;

        return $this;
    }

    /** @internal */
    public function hasLazyLoadedStateConfiguration(): bool
    {
        return $this->isStateLazyLoaded !== false
            || (self::$lazyLoadedStateOverrides[static::class] ??= new ReflectionMethod($this, 'isStateLazyLoaded')->getDeclaringClass()->name !== self::class);
    }

    public function isStateLazyLoaded(Context $context): bool
    {
        return $this->evaluateBoolean($this->isStateLazyLoaded, $context);
    }

    public function getLazyLoadedStateGroup(): ?LazyLoadedStateGroup
    {
        return $this->lazyLoadedStateGroup;
    }

    public function getLazyLoadedStateKey(Context $context): string
    {
        return (string) ($this->evaluate($this->lazyLoadedStateKey, $context) ?? $this->getName());
    }

    /** @internal */
    public function hasDynamicLazyLoadedStateMetadata(): bool
    {
        return $this->isStateLazyLoaded instanceof Closure
            || $this->label instanceof Closure
            || $this->isLabelHidden instanceof Closure
            || $this->isLabelInline instanceof Closure
            || $this->lazyLoadedStateGroup?->hasDynamicName()
            || $this->lazyLoadedStateKey instanceof Closure;
    }

    /**
     * @return list<string> | null
     *
     * @internal
     */
    public function displayAttributes(Context $context): ?array
    {
        $required = $this->getRequiredAttributes($context);

        if ($this->hasState) {
            return $required ?? ($this->state instanceof Closure ? null : []);
        }

        return ($context->getEntryScope()['fromState'] ?? false) ? ($required ?? []) : [$this->getEntryPath($context), ...($required ?? [])];
    }

    /** @param string | int | float | bool | UnitEnum | iterable<array-key, mixed> | stdClass | Expression<string | int | float | bool | null> | Closure | null $state */
    public function state(mixed $state): static
    {
        $this->hasState = true;
        $this->state = $state;

        return $this;
    }

    /** @param string | int | float | bool | UnitEnum | iterable<array-key, mixed> | stdClass | Expression<string | int | float | bool | null> | Closure | null $state */
    public function default(mixed $state): static
    {
        $this->default = $state;

        return $this;
    }

    /** @param Alignment | Expression<Alignment | string> | Closure $alignment */
    public function alignment(Alignment | Expression | Closure $alignment): static
    {
        $this->alignment = $alignment;

        return $this;
    }

    public function alignStart(bool | Closure $condition = true): static
    {
        return $this->alignWhen(Alignment::Start, $condition);
    }

    public function alignCenter(bool | Closure $condition = true): static
    {
        return $this->alignWhen(Alignment::Center, $condition);
    }

    public function alignEnd(bool | Closure $condition = true): static
    {
        return $this->alignWhen(Alignment::End, $condition);
    }

    public function alignLeft(bool | Closure $condition = true): static
    {
        return $this->alignWhen(Alignment::Left, $condition);
    }

    public function alignRight(bool | Closure $condition = true): static
    {
        return $this->alignWhen(Alignment::Right, $condition);
    }

    public function alignJustify(bool | Closure $condition = true): static
    {
        return $this->alignWhen(Alignment::Justify, $condition);
    }

    public function alignBetween(bool | Closure $condition = true): static
    {
        return $this->alignWhen(Alignment::Between, $condition);
    }

    protected function alignWhen(Alignment $alignment, bool | Closure $condition): static
    {
        return $this->alignment($condition instanceof Closure
            ? static fn (Context $context, Entry $component, mixed $state): Alignment => $component->evaluate($condition, $context, ['state' => $state]) ? $alignment : Alignment::Start
            : ($condition ? $alignment : Alignment::Start));
    }

    /** @param string | Expression<string | null> | Closure | null $tooltip */
    public function tooltip(string | Expression | Closure | null $tooltip): static
    {
        $this->tooltip = $tooltip;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $tooltip */
    public function emptyTooltip(string | Expression | Closure | null $tooltip): static
    {
        $this->emptyTooltip = $tooltip;

        return $this;
    }

    /** Runs the action when the entry's value is clicked. A URL takes precedence. */
    public function action(?Action $action): static
    {
        $this->action = $action;

        return $this;
    }

    public function getSlots(): array
    {
        if ($this->action === null) {
            return $this->getEntrySlots();
        }

        return [
            ...$this->getEntrySlots(),
            app(Slot::class, ['name' => 'action', 'owner' => $this])->key($this->getActionSlotKey('action'))->statePath('')->schema([$this->action]),
        ];
    }

    /**
     * @param  string | Expression<string | null> | Closure | null  $url
     * @param  bool | Expression<bool> | Closure | null  $shouldOpenInNewTab
     */
    public function url(string | Expression | Closure | null $url, bool | Expression | Closure | null $shouldOpenInNewTab = null): static
    {
        if ($shouldOpenInNewTab !== null) {
            $this->openUrlInNewTab($shouldOpenInNewTab);
        }

        $this->url = $url;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function openUrlInNewTab(bool | Expression | Closure $condition = true): static
    {
        $this->shouldOpenUrlInNewTab = $condition;

        return $this;
    }

    public function getState(Context $context): mixed
    {
        return $this->isStateLazyLoaded($context) ? null : $this->resolveState($context)[0];
    }

    /** @return array{0: mixed, 1: bool, 2: ?string, 3?: list<Model>} */
    protected function resolveState(Context $context): array
    {
        $scope = $context->getEntryScope();
        $statePath = null;

        if ($this->hasState) {
            $state = $this->evaluate($this->state, $context->inside(''));
        } elseif ($scope['fromState'] ?? false) {
            $path = $this->getName();
            $statePath = $context->hasEntryField($path) ? $path : null;
            $state = $statePath === null ? null : $context->getExpressionValue($statePath);
            $state = is_scalar($state) ? $state : null;
        } else {
            $state = $this->getSubjectState($context);
        }

        $state = $this->normalizeResolvedState($state, $context);

        return [
            $state ?? $this->normalizeResolvedState($this->evaluate($this->default, $context->inside('')), $context),
            $state === null,
            $statePath,
        ];
    }

    protected static function normalizeState(mixed $state): string | int | float | bool | null
    {
        if (($state !== null && ! is_scalar($state)) || (is_float($state) && ! is_finite($state))) {
            throw new LogicException('An entry value must be a string, finite number, boolean or null.');
        }

        return is_string($state) && static::isBlank($state) ? null : $state;
    }

    /** Normalizes the state and the default before rendering. */
    protected function normalizeResolvedState(mixed $state, Context $context): mixed
    {
        return static::normalizeState($state);
    }

    /** Whether the browser can display the state itself, so it can follow a state expression. */
    protected function canDisplayStateInBrowser(): bool
    {
        return true;
    }

    protected static function browserState(mixed $state): string | int | float | bool | null
    {
        if ($state !== null && ! is_scalar($state)) {
            return null;
        }

        return is_int($state) && abs($state) > 9_007_199_254_740_991 ? (string) $state : $state;
    }

    /** @return array<string, mixed> | null */
    protected function getStateExpression(Context $context, bool $usesDefault, ?string $statePath): ?array
    {
        if ($this->default instanceof Closure) {
            return null;
        }

        $scalar = static fn (mixed $state): string | int | float | bool | null => static::browserState(static::normalizeState($state));
        $source = match (true) {
            $this->state instanceof Expression => $this->state->mapResults($scalar),
            $statePath !== null => Expression::state($statePath),
            $usesDefault && $this->default instanceof Expression => Expression::value(null),
            default => null,
        };

        if ($source === null) {
            return null;
        }

        $fallback = $this->default instanceof Expression ? $this->default->mapResults($scalar) : Expression::value($scalar($this->default));

        return ['entryState' => [$source->toArray($context->getContainer()), $fallback->toArray($context->getContainer())]];
    }

    public function getProps(Context $context): array
    {
        // A browser rule can't reproduce a custom `getState()` projection.
        if (new ReflectionMethod($this, 'getState')->getDeclaringClass()->name === self::class) {
            $resolved = $this->resolveState($context);
            [$state, $usesDefault, $statePath] = $resolved;
            $context->setEntryStateExpression($this->canDisplayStateInBrowser() ? $this->getStateExpression($context, $usesDefault, $statePath) : null);
        } else {
            $state = $this->getState($context);
            $context->setEntryStateExpression(null);
        }

        $parameters = ['state' => $state];
        $context->layoutParameters = $parameters;

        if (isset($resolved[3])) {
            $parameters['relatedRecords'] = $resolved[3];
        }

        return [
            ...$this->getEntryProps($context, $parameters, ['state' => static::browserState($state)]),
            'alignment' => Alignment::resolve($this->alignment, $context, 'alignment', $this, $parameters),
            ...$this->getValueProps($context, $state, $parameters),
        ];
    }

    /**
     * @param  array{state: mixed, relatedRecords?: list<Model>}  $parameters
     * @return array<string, mixed>
     */
    protected function getValueProps(Context $context, mixed $state, array $parameters): array
    {
        return [
            'tooltip' => $this->evaluateText($this->tooltip, $context, 'tooltip', $parameters),
            ...($this->emptyTooltip === null ? [] : ['emptyTooltip' => $this->evaluateText($this->emptyTooltip, $context, 'emptyTooltip', $parameters)]),
            'url' => $this->evaluateText($this->url, $context, 'url', $parameters),
            'openUrlInNewTab' => $this->evaluateBoolean($this->shouldOpenUrlInNewTab, $context, 'openUrlInNewTab', $parameters),
        ];
    }
}
