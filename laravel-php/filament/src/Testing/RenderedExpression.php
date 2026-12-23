<?php

namespace Filament\Testing;

use Filament\Context;
use Filament\Expression\Operand;
use Filament\Forms\FormState;

/** @internal */
class RenderedExpression extends Operand
{
    /**
     * @param  array<string, mixed>  $expression
     * @param  array<string, mixed>  $state
     */
    public static function resolve(array $expression, array $state): mixed
    {
        if (isset($expression['entryState'])) {
            /** @var list<array<string, mixed>> $candidates */
            $candidates = $expression['entryState'];

            foreach ($candidates as $candidate) {
                $value = self::resolve($candidate, $state);

                if (is_scalar($value) && ! self::isBlankValue($value)) {
                    return $value;
                }
            }

            return null;
        }

        return self::decode($expression)->evaluate(new Context(request(), new FormState($state)));
    }

    /** @param  array<string, mixed>  $expression */
    protected static function decode(array $expression): self
    {
        if (isset($expression['switch'])) {
            /** @var array{switch: array<string, mixed>, otherwise: array<string, mixed>, cases: list<array{mixed, array<string, mixed>}>} $expression */
            return new self('switch', arguments: [self::decode($expression['switch']), self::decode($expression['otherwise'])], cases: array_map(static fn (array $case): array => [$case[0], self::decode($case[1])], $expression['cases']));
        }

        if (is_string($expression['state'] ?? null)) {
            return new self('state', path: $expression['state']);
        }

        if (array_key_exists('value', $expression)) {
            return new self('value', $expression['value']);
        }

        /** @var 'filled'|'not'|'if'|'all'|'any'|'eq'|'in'|'gt'|'lt' $operation */
        $operation = array_key_first($expression);
        /** @var list<array<string, mixed>> $arguments */
        $arguments = in_array($operation, ['filled', 'not'], true) ? [$expression[$operation]] : $expression[$operation];

        return new self($operation, arguments: array_map(self::decode(...), $arguments));
    }
}
