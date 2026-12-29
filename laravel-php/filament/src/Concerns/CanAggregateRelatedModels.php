<?php

namespace Filament\Concerns;

use Closure;
use Filament\Context;
use LogicException;

trait CanAggregateRelatedModels
{
    /** @var array{string, string | array{string} | array<string, Closure> | Closure, string | Closure} | null */
    protected ?array $aggregate = null;

    /** @param array{string} | array<string, Closure> | string | Closure | null $relationships */
    public function counts(array | string | Closure | null $relationships): static
    {
        return $this->aggregate('count', $relationships, '*');
    }

    /** @param array{string} | array<string, Closure> | string | Closure | null $relationships */
    public function exists(array | string | Closure | null $relationships): static
    {
        return $this->aggregate('exists', $relationships, '*');
    }

    /** @param array{string} | array<string, Closure> | string | Closure | null $relationship */
    public function avg(array | string | Closure | null $relationship, string | Closure | null $column): static
    {
        return $this->aggregate('avg', $relationship, $column);
    }

    /** @param array{string} | array<string, Closure> | string | Closure | null $relationship */
    public function sum(array | string | Closure | null $relationship, string | Closure | null $column): static
    {
        return $this->aggregate('sum', $relationship, $column);
    }

    /** @param array{string} | array<string, Closure> | string | Closure | null $relationship */
    public function min(array | string | Closure | null $relationship, string | Closure | null $column): static
    {
        return $this->aggregate('min', $relationship, $column);
    }

    /** @param array{string} | array<string, Closure> | string | Closure | null $relationship */
    public function max(array | string | Closure | null $relationship, string | Closure | null $column): static
    {
        return $this->aggregate('max', $relationship, $column);
    }

    /** @param array{string} | array<string, Closure> | string | Closure | null $relationship */
    protected function aggregate(string $operation, array | string | Closure | null $relationship, string | Closure | null $column): static
    {
        $this->aggregate = ($relationship === null || $column === null) ? null : [$operation, $relationship, $column];
        $this->hasState = false;
        $this->state = null;

        return $this;
    }

    /** @internal */
    public function hasAggregate(): bool
    {
        return $this->aggregate !== null;
    }

    /** @return array{string, string, string, ?Closure} | null */
    public function getAggregate(Context $context): ?array
    {
        if ($this->aggregate === null) {
            return null;
        }

        [$operation, $relationship, $column] = $this->aggregate;
        $relationship = $context->evaluate($relationship, parameters: $this->parameters());

        if ($relationship === null || ($column = $context->evaluate($column, parameters: $this->parameters())) === null) {
            return null;
        }

        $constraint = null;

        if (is_array($relationship)) {
            if (count($relationship) !== 1) {
                throw new LogicException('Expected one relationship per aggregate column.');
            }

            if (array_is_list($relationship)) {
                $relationship = $relationship[0];
            } elseif (($constraint = reset($relationship)) instanceof Closure) {
                $relationship = array_key_first($relationship);
            } else {
                throw new LogicException('Expected a query callback keyed by the relationship name.');
            }
        }

        if (! is_string($relationship) || ! is_string($column) || (! in_array($operation, ['count', 'exists'], true) && ! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $column))) {
            throw new LogicException('Expected a relationship and a column name.');
        }

        return [$operation, $relationship, $column, $constraint];
    }
}
