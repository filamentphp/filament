<?php

namespace Filament;

use Closure;
use Filament\Expression\Operand;
use Illuminate\Contracts\Support\Htmlable;
use InvalidArgumentException;

/**
 * @template-covariant TValue = mixed
 *
 * @extends Operand<TValue>
 */
class Expression extends Operand
{
    /** @return Operand<mixed> */
    public static function state(string $path): Operand
    {
        return new Operand('state', path: $path);
    }

    /**
     * @template TResult
     *
     * @param  TResult  $value
     * @return Operand<TResult>
     */
    public static function value(mixed $value): Operand
    {
        if ($value instanceof Operand) {
            throw new InvalidArgumentException('Expression results must be literal JSON values, not operands or expressions.');
        }

        // Preserve rich text in value-to-text maps before JSON turns `HtmlString` into an empty object.
        if (is_array($value)) {
            $value = array_map(static fn (mixed $item): mixed => $item instanceof Htmlable ? Html::content($item) : $item, $value);
        }

        return new Operand('value', literal: self::normalize($value));
    }

    /**
     * @template TResult
     *
     * @param  self<bool>  $condition
     * @param  TResult  $then
     * @param  TResult  $otherwise
     * @return self<TResult>
     */
    public static function when(self $condition, mixed $then, mixed $otherwise): self
    {
        return new self('if', arguments: [$condition, self::value($then), self::value($otherwise)]);
    }

    /**
     * @template TResult
     *
     * @param  Operand<mixed>  $subject
     * @param  TResult  $otherwise
     * @param  list<array{mixed, TResult}>  $cases
     * @return self<TResult>
     */
    public static function switch(Operand $subject, mixed $otherwise, array $cases): self
    {
        return new self('switch', arguments: [$subject, self::value($otherwise)], cases: array_map(
            static fn (array $case): array => [self::normalize($case[0]), self::value($case[1])],
            $cases,
        ));
    }

    /**
     * @param  self<bool>  ...$expressions
     * @return self<bool>
     */
    public static function all(self ...$expressions): self
    {
        return new self('all', arguments: array_values($expressions));
    }

    /**
     * @param  self<bool>  ...$expressions
     * @return self<bool>
     */
    public static function any(self ...$expressions): self
    {
        return new self('any', arguments: array_values($expressions));
    }

    /**
     * @param  self<bool>  $expression
     * @return self<bool>
     */
    public function and(self $expression): self
    {
        return new self('all', arguments: [$this, $expression]);
    }

    /**
     * @param  self<bool>  $expression
     * @return self<bool>
     */
    public function or(self $expression): self
    {
        return new self('any', arguments: [$this, $expression]);
    }

    /** @return self<bool> */
    public function not(): self
    {
        return new self('not', arguments: [$this]);
    }

    /**
     * @internal
     *
     * @return self<TValue | string>
     */
    public function orIfBlank(string $fallback): self
    {
        return new self('if', arguments: [$this->isFilled(), $this, self::value($fallback)]);
    }

    /**
     * @internal
     *
     * @return self<TValue | string>
     */
    public function orIfNull(string $fallback): self
    {
        return $this->mapResults(static fn (mixed $value): mixed => $value ?? $fallback);
    }

    /**
     * @internal
     *
     * @param  Closure(mixed): mixed  $map
     * @return self<mixed>
     */
    public function mapResults(Closure $map): self
    {
        $result = static fn (Operand $operand): Operand => $operand->operation === 'value' ? self::value($map($operand->literal)) : $operand;

        return match ($this->operation) {
            'if' => new self('if', arguments: [$this->arguments[0], $result($this->arguments[1]), $result($this->arguments[2])]),
            'switch' => new self('switch', arguments: [$this->arguments[0], $result($this->arguments[1])], cases: array_map(
                static fn (array $case): array => [$case[0], $result($case[1])],
                $this->cases,
            )),
            default => $this,
        };
    }
}
