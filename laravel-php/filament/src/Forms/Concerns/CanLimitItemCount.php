<?php

namespace Filament\Forms\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;
use Illuminate\Translation\PotentiallyTranslatedString;
use LogicException;

/**
 * Validates how many items a field holds, separately from `itemLimit()`, which bounds what a request may hold.
 * The limits may follow the submitted state, so they never raise that processing bound.
 */
trait CanLimitItemCount
{
    /** @var int | Expression<int> | Closure | null */
    protected int | Expression | Closure | null $minItems = null;

    /** @var int | Expression<int> | Closure | null */
    protected int | Expression | Closure | null $maxItems = null;

    /** @param int | Expression<int> | Closure | null $count */
    public function minItems(int | Expression | Closure | null $count): static
    {
        $this->minItems = $count;

        return $this;
    }

    /** @param int | Expression<int> | Closure | null $count */
    public function maxItems(int | Expression | Closure | null $count): static
    {
        $this->maxItems = $count;

        return $this;
    }

    public function getMinItems(Context $context): ?int
    {
        return $this->toItemCount($this->evaluate($this->minItems, $context), 'minItems');
    }

    public function getMaxItems(Context $context): ?int
    {
        return $this->toItemCount($this->evaluate($this->maxItems, $context), 'maxItems');
    }

    /** @return array{minItems: ?int, maxItems: ?int} */
    protected function getItemCountProps(Context $context): array
    {
        return [
            'minItems' => $this->toItemCount($context->prop('minItems', $this->minItems, $this), 'minItems'),
            'maxItems' => $this->toItemCount($context->prop('maxItems', $this->maxItems, $this), 'maxItems'),
        ];
    }

    protected function validateItemCountConfiguration(): void
    {
        if (is_int($this->minItems) && $this->minItems < 0) {
            throw new LogicException('minItems() must be a non-negative integer, or null for no minimum.');
        }

        if (is_int($this->maxItems) && $this->maxItems < 1) {
            throw new LogicException('maxItems() must be a positive integer, or null for no maximum.');
        }

        if (is_int($this->minItems) && is_int($this->maxItems) && $this->minItems > $this->maxItems) {
            throw new LogicException('minItems() must not be greater than maxItems().');
        }
    }

    /**
     * Fails with the `min` or `max` message, overridable with `validationMessages()`, when `$count` is outside the limits.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validateItemCount(Context $context, int $count, Closure $fail): bool
    {
        $messages = $this->getValidationMessages($context);
        $minimum = $this->getMinItems($context);

        if ($minimum !== null && $count < $minimum) {
            filled($messages['min'] ?? null)
                ? $fail(strtr($messages['min'], [':min' => (string) $minimum]))
                : $fail('validation.min.array')->translate(['min' => $minimum]);

            return false;
        }

        $maximum = $this->getMaxItems($context);

        if ($maximum !== null && $count > $maximum) {
            filled($messages['max'] ?? null)
                ? $fail(strtr($messages['max'], [':max' => (string) $maximum]))
                : $fail('validation.max.array')->translate(['max' => $maximum]);

            return false;
        }

        return true;
    }

    /** A count that isn't positive means no limit, as `null` does. */
    protected function toItemCount(mixed $count, string $name): ?int
    {
        if ($count !== null && ! is_int($count)) {
            throw new LogicException("{$name}() must resolve to an integer or null.");
        }

        return $count !== null && $count > 0 ? $count : null;
    }
}
