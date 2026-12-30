<?php

namespace Filament\Expression;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\FormState;
use InvalidArgumentException;
use LogicException;
use stdClass;

/** @template-covariant TValue = mixed */
class Operand
{
    /** @var array<array-key, class-string> */
    protected array $literalItemTypes = [];

    /**
     * @param  'state' | 'value' | 'if' | 'switch' | 'all' | 'any' | 'eq' | 'in' | 'gt' | 'lt' | 'filled' | 'not'  $operation
     * @param  list<self<mixed>>  $arguments
     * @param  list<array{mixed, self<mixed>}>  $cases
     */
    protected function __construct(
        protected string $operation,
        protected mixed $literal = null,
        protected string $path = '',
        protected array $arguments = [],
        protected array $cases = [],
    ) {}

    /** @return Expression<bool> */
    public function is(mixed $value): Expression
    {
        if ($value instanceof Expression) {
            throw new InvalidArgumentException('Comparison arguments must be literal JSON values or operands, not expressions.');
        }

        return new Expression('eq', arguments: [$this, $value instanceof self ? $value : Expression::value($value)]);
    }

    /** @return Expression<bool> */
    public function isNot(mixed $value): Expression
    {
        return $this->is($value)->not();
    }

    /**
     * @param  list<mixed>  $values
     * @return Expression<bool>
     */
    public function isIn(array $values): Expression
    {
        return new Expression('in', arguments: [$this, Expression::value($values)]);
    }

    /**
     * @param  list<mixed>  $values
     * @return Expression<bool>
     */
    public function isNotIn(array $values): Expression
    {
        return $this->isIn($values)->not();
    }

    /** @return Expression<bool> */
    public function isGreaterThan(float $value): Expression
    {
        return new Expression('gt', arguments: [$this, Expression::value($value)]);
    }

    /** @return Expression<bool> */
    public function isLessThan(float $value): Expression
    {
        return new Expression('lt', arguments: [$this, Expression::value($value)]);
    }

    /** @return Expression<bool> */
    public function isFilled(): Expression
    {
        return new Expression('filled', arguments: [$this]);
    }

    /** @return Expression<bool> */
    public function isBlank(): Expression
    {
        return $this->isFilled()->not();
    }

    /** @return Expression<bool> */
    public function isTrue(): Expression
    {
        return $this->is(true);
    }

    /** @internal */
    public function assertBooleanResult(): void
    {
        $results = match ($this->operation) {
            'eq', 'in', 'gt', 'lt', 'filled', 'not', 'all', 'any' => [],
            'if' => [$this->arguments[1], $this->arguments[2]],
            'switch' => [$this->arguments[1], ...array_column($this->cases, 1)],
            'value' => is_bool($this->literal) ? [] : null,
            default => null,
        };

        if ($results === null) {
            throw new LogicException('A boolean setting expression must return a boolean.');
        }

        foreach ($results as $result) {
            $result->assertBooleanResult();
        }
    }

    /** @return TValue */
    public function evaluate(Context $context): mixed
    {
        return match ($this->operation) {
            'state' => self::normalize($context->getExpressionValue($this->path)),
            'value' => self::normalize($this->literal),
            'eq' => self::same($this->arguments[0]->evaluate($context), $this->arguments[1]->evaluate($context)),
            'in' => $this->evaluateMembership($context),
            'gt', 'lt' => $this->evaluateComparison($context),
            'filled' => ! self::isBlankValue($this->arguments[0]->evaluate($context)),
            'not' => $this->arguments[0]->evaluate($context) !== true,
            'all' => $this->evaluateLogic($context, all: true),
            'any' => $this->evaluateLogic($context, all: false),
            'if' => $this->arguments[$this->arguments[0]->evaluate($context) === true ? 1 : 2]->evaluate($context),
            'switch' => $this->evaluateSwitch($context),
        };
    }

    /** @internal */
    public function scopedTo(string $container): static
    {
        return $this->mapPaths(static fn (string $path): string => '/' . FormState::relative($container, $path));
    }

    /**
     * @internal
     *
     * @param  Closure(string): string  $map
     */
    public function mapPaths(Closure $map): static
    {
        $expression = clone $this;

        if ($expression->operation === 'state') {
            $expression->path = $map($expression->path);
        }

        $expression->arguments = array_map(static fn (self $argument): self => $argument->mapPaths($map), $expression->arguments);
        $expression->cases = array_map(static fn (array $case): array => [$case[0], $case[1]->mapPaths($map)], $expression->cases);

        return $expression;
    }

    /** @return array<string, mixed> */
    public function toArray(string $container = ''): array
    {
        return match ($this->operation) {
            'state' => ['state' => FormState::relative($container, $this->path)],
            'value' => ['value' => self::normalize($this->literal)],
            'filled', 'not' => [$this->operation => $this->arguments[0]->toArray($container)],
            'switch' => [
                'switch' => $this->arguments[0]->toArray($container),
                'cases' => array_map(static fn (array $case): array => [self::normalize($case[0]), $case[1]->toArray($container)], $this->cases),
                'otherwise' => $this->arguments[1]->toArray($container),
            ],
            default => [$this->operation => array_map(static fn (self $argument): array => $argument->toArray($container), $this->arguments)],
        };
    }

    protected static function normalize(mixed $value): mixed
    {
        // Keep JSON objects distinct from lists, and detach them from their owner.
        return json_decode(json_encode($value, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
    }

    protected static function same(mixed $left, mixed $right): bool
    {
        if (is_int($left) || is_float($left)) {
            return (is_int($right) || is_float($right)) && ((float) $left === (float) $right);
        }

        if (is_array($left) || is_array($right)) {
            if (! is_array($left) || ! is_array($right) || count($left) !== count($right)) {
                return false;
            }

            return array_all($left, static fn (mixed $value, int | string $index): bool => self::same($value, $right[$index]));
        }

        if ($left instanceof stdClass || $right instanceof stdClass) {
            if (! $left instanceof stdClass || ! $right instanceof stdClass || count(get_object_vars($left)) !== count(get_object_vars($right))) {
                return false;
            }

            return array_all(get_object_vars($left), static fn (mixed $value, int | string $key): bool => property_exists($right, (string) $key) && self::same($value, $right->{$key}));
        }

        return $left === $right;
    }

    protected static function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        return is_string($value) && preg_match('/\A-?[0-9]+(?:\.[0-9]+)?\z/D', $value) ? (float) $value : null;
    }

    protected static function isBlankValue(mixed $value): bool
    {
        return match (true) {
            $value === null => true,
            is_string($value) => preg_match('/\A[\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]*\z/u', $value) === 1,
            is_array($value) => $value === [],
            $value instanceof stdClass => get_object_vars($value) === [],
            default => false,
        };
    }

    protected function evaluateMembership(Context $context): bool
    {
        $value = $this->arguments[0]->evaluate($context);
        $options = $this->arguments[1]->evaluate($context);

        foreach (is_array($value) ? $value : [$value] as $item) {
            foreach (is_array($options) ? $options : [] as $option) {
                if (self::same($item, $option)) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function evaluateComparison(Context $context): bool
    {
        $left = self::number($this->arguments[0]->evaluate($context));
        $right = self::number($this->arguments[1]->evaluate($context));

        return $left !== null && $right !== null && ($this->operation === 'gt' ? $left > $right : $left < $right);
    }

    protected function evaluateLogic(Context $context, bool $all): bool
    {
        foreach ($this->arguments as $argument) {
            if (($argument->evaluate($context) === true) !== $all) {
                return ! $all;
            }
        }

        return $all;
    }

    protected function evaluateSwitch(Context $context): mixed
    {
        $subject = $this->arguments[0]->evaluate($context);

        foreach ($this->cases as [$when, $then]) {
            if (self::same($subject, $when)) {
                return $then->evaluate($context);
            }
        }

        return $this->arguments[1]->evaluate($context);
    }
}
