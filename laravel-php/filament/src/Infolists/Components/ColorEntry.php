<?php

namespace Filament\Infolists\Components;

use BackedEnum;
use Closure;
use Filament\Concerns\EvaluatesStringSettings;
use Filament\Context;
use Filament\Expression;
use Filament\Infolists\Concerns\CanBeCopied;
use Filament\Infolists\Concerns\HasSeparatedEntryList;
use UnitEnum;

class ColorEntry extends Entry
{
    use CanBeCopied;
    use EvaluatesStringSettings;
    use HasSeparatedEntryList;

    public function getType(): string
    {
        return 'color-entry';
    }

    protected function canDisplayStateInBrowser(): bool
    {
        return $this->separator === null && $this->copyableState === null
            && ! $this->tooltip instanceof Closure && ! $this->isCopyable instanceof Closure && ! $this->copyMessage instanceof Closure
            && ! $this->default instanceof UnitEnum && ! is_iterable($this->default);
    }

    protected function normalizeResolvedState(mixed $state, Context $context): mixed
    {
        return $this->normalizeList($state, preserveBlankItems: true);
    }

    protected function resolveState(Context $context): array
    {
        [$state, $usesDefault, $statePath] = parent::resolveState($context);

        // The separator splits the original value but not the default.
        return [$usesDefault ? $state : $this->splitState($state, $context), $usesDefault, $statePath];
    }

    protected function getValueProps(Context $context, mixed $state, array $parameters): array
    {
        if (is_array($state) || $state instanceof UnitEnum) {
            $context->setEntryStateExpression(null);
        }

        $props = [
            'wrap' => $this->evaluateBoolean($this->canWrap, $context, 'wrap', $parameters),
            'openUrlInNewTab' => $this->evaluateBoolean($this->shouldOpenUrlInNewTab, $context, 'openUrlInNewTab', $parameters),
            'url' => $this->evaluateText($this->url, $context, 'url', $parameters),
            'tooltip' => null,
        ];

        if (is_array($state)) {
            foreach ($state as $item) {
                $props['items'][] = $this->getItem($context->inside(''), $item);
            }

            return $props;
        }

        if ($this->emptyTooltip !== null) {
            $props['emptyTooltip'] = $this->evaluateText($this->emptyTooltip, $context, 'emptyTooltip', $parameters);
        }

        if ($state === null && ! isset($context->getExpressions()['state'])) {
            if ($this->isCopyable instanceof Expression) {
                $this->isCopyable->assertBooleanResult();
            }

            return $props;
        }

        return [...$props, ...$this->getItem($context, $state)];
    }

    /** @return array<string, mixed> */
    protected function getItem(Context $context, mixed $state): array
    {
        $parameters = ['state' => $state];
        $props = [
            'state' => static::browserState($state instanceof BackedEnum ? $state->value : $state),
            'tooltip' => $this->evaluateText($this->tooltip, $context, 'tooltip', $parameters),
        ];

        if (static::normalizeState($props['state']) === null && ! isset($context->getExpressions()['state'])) {
            return $props;
        }

        $copy = $this->getCopyProps($context, $parameters);

        if (! $copy['copyable'] && ! $this->isCopyable instanceof Expression) {
            return $props;
        }

        $copyableState = $this->evaluateString($this->copyableState, $context, $parameters);

        return [...$props, ...$copy, ...($copyableState === null ? [] : ['copyableState' => $copyableState])];
    }
}
