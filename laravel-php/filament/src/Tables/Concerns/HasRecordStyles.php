<?php

namespace Filament\Tables\Concerns;

use BackedEnum;
use Closure;
use Filament\Color;
use Filament\Context;
use Filament\Resources\Record;
use Illuminate\Support\Arr;
use LogicException;

trait HasRecordStyles
{
    protected string | BackedEnum | Closure | null $recordColor = null;

    /** @var array<string | int, bool | string> | string | Closure | null */
    protected array | string | Closure | null $recordClasses = null;

    /** @var list<array<string, scalar | null> | Closure> */
    protected array $extraRecordAttributes = [];

    protected string | Closure | null $recordDescription = null;

    protected bool | Closure $isStriped = false;

    public function recordColor(string | BackedEnum | Closure | null $color): static
    {
        $this->recordColor = $color;

        return $this;
    }

    /** @param  array<string | int, bool | string> | string | Closure | null  $classes */
    public function recordClasses(array | string | Closure | null $classes): static
    {
        $this->recordClasses = $classes;

        return $this;
    }

    /** @param  array<string, scalar | null> | Closure  $attributes */
    public function extraRecordAttributes(array | Closure $attributes, bool $merge = false): static
    {
        if (! $merge) {
            $this->extraRecordAttributes = [];
        }

        $this->extraRecordAttributes[] = $attributes;

        return $this;
    }

    public function recordDescription(string | Closure | null $description): static
    {
        $this->recordDescription = $description;

        return $this;
    }

    public function striped(bool | Closure $condition = true): static
    {
        $this->isStriped = $condition;

        return $this;
    }

    public function isStriped(Context $context): bool
    {
        return $context->evaluateBoolean($this->isStriped, $this, parameters: ['table' => $this]);
    }

    /** A row callback may read any of the table's attributes, not only the shown columns'. */
    private function stylesRecordsByRecord(): bool
    {
        return $this->recordColor instanceof Closure
            || $this->recordClasses instanceof Closure
            || $this->recordDescription instanceof Closure
            || array_any($this->extraRecordAttributes, static fn (array | Closure $attributes): bool => $attributes instanceof Closure);
    }

    /** @return array{color?: string, extraAttributes?: array<string, string | true>, description?: string} */
    private function getRecordStyleProps(Context $context, Record $record): array
    {
        $parameters = ['record' => $record];
        $color = $context->evaluate($this->recordColor, $this, $parameters);
        $attributes = $this->evaluateAttributes($this->extraRecordAttributes, $context, $parameters);
        $classes = [];
        $description = $context->evaluate($this->recordDescription, $this, $parameters);

        // A string key is a class that applies when its value is true, as in `Arr::toCssClasses()`.
        foreach (Arr::wrap($context->evaluate($this->recordClasses, $this, $parameters)) as $key => $value) {
            $class = is_int($key) ? $value : ($value ? $key : null);

            if (is_string($class) && $class !== '') {
                $classes[] = $class;
            }
        }

        if ($classes !== []) {
            $attributes['class'] = implode(' ', [...$classes, ...isset($attributes['class']) && is_string($attributes['class']) ? [$attributes['class']] : []]);
        }

        if ($description !== null && ! is_string($description)) {
            throw new LogicException('A record description must be a string or `null`.');
        }

        return [
            ...$color === null ? [] : ['color' => Color::resolveName($color, 'record')],
            ...$attributes === [] ? [] : ['extraAttributes' => $attributes],
            ...($description === null || trim($description) === '') ? [] : ['description' => $description],
        ];
    }
}
