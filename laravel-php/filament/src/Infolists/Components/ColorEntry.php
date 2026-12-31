<?php

namespace Filament\Infolists\Components;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Infolists\Concerns\CanBeCopied;
use Filament\Infolists\Concerns\HasSeparatedEntryList;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use UnitEnum;

class ColorEntry extends Entry
{
    use CanBeCopied;
    use HasSeparatedEntryList;

    /** @var bool | Expression<bool> | Closure(mixed ...): (bool | null) */
    protected bool | Expression | Closure $canWrap = true;

    protected bool | Closure $isDistinctList = false;

    public function getType(): string
    {
        return 'color-entry';
    }

    public function distinctList(bool | Closure $condition = true): static
    {
        $this->isDistinctList = $condition;

        return $this;
    }

    protected function canDisplayStateInBrowser(): bool
    {
        return $this->separator === null && $this->copyableState === null
            && ! $this->default instanceof UnitEnum && ! is_iterable($this->default);
    }

    protected function normalizeResolvedState(mixed $state, Context $context): mixed
    {
        return $this->normalizeList($state, preserveBlankItems: true);
    }

    /** @return array{mixed, bool, ?string} */
    protected function resolvePalette(Context $context, bool $fromRelationship = false): array
    {
        [$state, $usesDefault, $statePath] = parent::resolveState($context);

        if (! $usesDefault) {
            if ($fromRelationship && is_array($state) && $this->evaluateBoolean($this->isDistinctList, $context)) {
                $state = collect($state)->uniqueStrict()->values()->all();
            }

            $state = $this->splitState($state, $context);
        }

        return [$state, $usesDefault, $statePath];
    }

    protected function resolveState(Context $context): array
    {
        $path = $this->getEntryPath($context);

        if ($this->hasState || ($context->getEntryScope()['fromState'] ?? false) || ! str_contains($path, '.')) {
            return $this->resolvePalette($context);
        }

        // A resource projects only authorized values, without the related models.
        $scope = $context->getSubjectScope();

        if ($scope?->displayModel || $scope?->getDisplaySubject()) {
            return $this->resolvePalette($context, fromRelationship: true);
        }

        if (! ($subject = $context->getSubject()) instanceof Model) {
            return $this->resolvePalette($context);
        }

        $attribute = explode('.', $path);
        $records = [$subject];
        $multiple = false;

        // The remaining segments may point inside a cast attribute on the related model.
        while (count($attribute) > 1 && $records) {
            $relationship = $attribute[0];
            $related = [];

            foreach ($records as $record) {
                if ($record->hasAttribute($relationship) || (! $record->relationLoaded($relationship) && ! $record->isRelation($relationship))) {
                    break 2;
                }

                $value = $record->getAttribute($relationship);
                $multiple = $multiple || $value instanceof Collection;

                foreach (Collection::wrap($value) as $item) {
                    if ($item instanceof Model) {
                        $related[] = $item;
                    }
                }
            }

            array_shift($attribute);
            $records = $related;
        }

        if (! $multiple) {
            $resolved = $this->resolvePalette($context);

            if (! $records || $records[0] === $subject) {
                return $resolved;
            }

            if (is_array($resolved[0])) {
                $records = array_fill(0, count($resolved[0]), $records[0]);
            }

            return [...$resolved, $records];
        }

        $distinct = $this->evaluateBoolean($this->isDistinctList, $context);
        $items = $relatedRecords = [];

        foreach ($records as $record) {
            $item = $this->normalizeItem(data_get($record, $attribute));

            if ($item === null || ($distinct && in_array($item, $items, true))) {
                continue;
            }

            $items[] = $item;
            $relatedRecords[] = $record;
        }

        if ($items === []) {
            return [$this->normalizeResolvedState($this->evaluate($this->default, $context->inside('')), $context), true, null];
        }

        return [$items, false, null, $relatedRecords];
    }

    protected function getValueProps(Context $context, mixed $state, array $parameters): array
    {
        if (is_array($state) || $state instanceof UnitEnum) {
            $context->setEntryStateExpression(null);
        }

        $wrap = $this->canWrap;

        if ($wrap instanceof Closure) {
            $wrap = $this->evaluate($wrap, $context->inside(''), $parameters) ?? true;
        }

        $props = [
            'wrap' => $this->evaluateBoolean($wrap, $context, 'wrap', $parameters),
            'openUrlInNewTab' => $this->evaluateBoolean($this->shouldOpenUrlInNewTab, $context, 'openUrlInNewTab', $parameters),
            'url' => $this->evaluateText($this->url, $context, 'url', $parameters),
            'tooltip' => null,
        ];

        if (is_array($state)) {
            foreach ($state as $index => $item) {
                $props['items'][] = $this->getItem($context->inside(''), $item, $parameters['relatedRecords'][$index] ?? null);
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

        return [...$props, ...$this->getItem($context, $state, $parameters['relatedRecords'][0] ?? null)];
    }

    /** @return array<string, mixed> */
    protected function getItem(Context $context, mixed $state, ?Model $relatedRecord): array
    {
        $parameters = ['state' => $state, 'relatedRecord' => $relatedRecord];
        $props = [
            'state' => static::browserState($state instanceof BackedEnum ? $state->value : $state),
            'tooltip' => $this->evaluateText($this->tooltip, $context, 'tooltip', $parameters),
        ];
        $copy = $this->getCopyProps($context, $parameters);

        if (! $copy['copyable'] && ! $this->isCopyable instanceof Expression) {
            return $props;
        }

        $copyableState = $this->evaluateString($this->copyableState, $context, $parameters);

        return [...$props, ...$copy, ...($copyableState === null ? [] : ['copyableState' => $copyableState])];
    }
}
