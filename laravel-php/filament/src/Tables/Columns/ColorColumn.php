<?php

namespace Filament\Tables\Columns;

use Closure;
use Filament\Concerns\EvaluatesStringSettings;
use Filament\Context;
use Filament\Expression;
use Filament\Localization;
use Filament\Resources\Record;
use LogicException;
use Stringable;

class ColorColumn extends Column
{
    use EvaluatesStringSettings;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $tooltip = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $emptyTooltip = null;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $canWrap = false;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isCopyable = false;

    protected string | Closure | null $copyableState = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $copyMessage = null;

    protected string | Closure | null $separator = null;

    public function getType(): string
    {
        return 'color-column';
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

    /** @param bool | Expression<bool> | Closure $condition */
    public function wrap(bool | Expression | Closure $condition = true): static
    {
        $this->canWrap = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function copyable(bool | Expression | Closure $condition = true): static
    {
        $this->isCopyable = $condition;

        return $this;
    }

    public function copyableState(string | Closure | null $state): static
    {
        $this->copyableState = $state;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $message */
    public function copyMessage(string | Expression | Closure | null $message): static
    {
        $this->copyMessage = $message;

        return $this;
    }

    public function separator(string | Closure | null $separator = ','): static
    {
        $this->separator = $separator;

        return $this;
    }

    public function needsBoundAttributes(): bool
    {
        return parent::needsBoundAttributes() || array_any(
            [$this->tooltip, $this->emptyTooltip, $this->canWrap, $this->isCopyable, $this->copyableState, $this->copyMessage, $this->separator],
            fn (mixed $setting): bool => $this->usesRecord($setting),
        );
    }

    protected function getCellProps(Context $context, mixed $state, Record $record): array
    {
        if ($this->formatStateUsing !== null) {
            $state = $this->evaluate($this->formatStateUsing, $context, ['record' => $record, 'state' => $state]);
        }

        $parameters = ['record' => $record, 'state' => $state];
        $separator = is_string($state) ? $this->evaluateString($this->separator, $context, $parameters) : null;

        $state = match (true) {
            ($separator !== null) && ($separator !== '') => explode($separator, $state),
            is_iterable($state) => iterator_to_array($state, preserve_keys: false),
            default => $state,
        };

        // A list keeps its blank items as empty swatches, so each color stays in its place.
        $colors = is_array($state) ? array_map($this->getColor(...), $state) : $this->getColor($state);

        if ((! is_array($colors)) ? ($colors === null) : (! array_any($colors, static fn (?string $color): bool => $color !== null))) {
            $parameters['state'] = null;

            return ['state' => null, ...array_filter([
                'placeholder' => $this->getPlaceholder($context, $parameters),
                'emptyTooltip' => $this->resolveText($this->emptyTooltip, $context, $parameters),
            ], static fn (?string $value): bool => $value !== null)];
        }

        $props = is_array($colors)
            ? ['state' => null, 'items' => array_map(fn (?string $color): array => $this->getItem($context, $color, $record), $colors)]
            : $this->getItem($context, $colors, $record);

        if ($context->evaluateBoolean($this->canWrap, parameters: ['column' => $this, ...$parameters])) {
            $props['wrap'] = true;
        }

        return $props;
    }

    /**
     * The original value, which the browser paints only when it is a literal CSS color.
     *
     * @return array{state: ?string, tooltip?: string, copyable?: true, copyMessage?: string, copyableState?: string}
     */
    protected function getItem(Context $context, ?string $state, Record $record): array
    {
        $parameters = ['record' => $record, 'state' => $state];
        $props = ['state' => $state];

        // An empty swatch has nothing to describe or copy.
        if ($state === null) {
            return $props;
        }

        if (($tooltip = $this->resolveText($this->tooltip, $context, $parameters)) !== null) {
            $props['tooltip'] = $tooltip;
        }

        if (! $context->evaluateBoolean($this->isCopyable, parameters: ['column' => $this, ...$parameters])) {
            return $props;
        }

        $message = $this->resolveText($this->copyMessage, $context, $parameters);
        $props['copyable'] = true;
        $props['copyMessage'] = $message ?? Localization::get('filament::components/copyable.messages.copied');

        if (filled($copyableState = $this->evaluateString($this->copyableState, $context, $parameters))) {
            $props['copyableState'] = $copyableState;
        }

        return $props;
    }

    /** One color as trimmed text, or `null` when it's blank. `false` is blank and `true` is `1`, as PHP casts them. */
    protected function getColor(mixed $item): ?string
    {
        $color = trim((string) $this->normalizeState($item));

        return ($color === '') ? null : $color;
    }

    /**
     * Blank text is left out.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function resolveText(mixed $setting, Context $context, array $parameters): ?string
    {
        $value = $this->evaluate($setting, $context, $parameters);

        if (($value !== null) && (! is_scalar($value)) && (! $value instanceof Stringable)) {
            throw new LogicException('A color column setting must be text.');
        }

        return filled($value) ? (string) $value : null;
    }
}
