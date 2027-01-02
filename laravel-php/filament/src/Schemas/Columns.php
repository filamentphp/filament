<?php

namespace Filament\Schemas;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Schemas\Components\Component;
use LogicException;
use stdClass;

/**
 * @internal
 *
 * @phpstan-type Declarations array<int | string, int | 'full' | Expression<mixed> | Closure | null>
 * @phpstan-type Setting 'columns' | 'columnSpan' | 'columnStart' | 'columnOrder'
 * @phpstan-type Responsive array<string, int | 'full'> | list<array<string, mixed>>
 */
class Columns
{
    private const array BREAKPOINTS = [
        'default', 'sm', 'md', 'lg', 'xl', '2xl',
        '@3xs', '@2xs', '@xs', '@sm', '@md', '@lg', '@xl', '@2xl', '@3xl', '@4xl', '@5xl', '@6xl', '@7xl',
        '!@sm', '!@md', '!@lg', '!@xl', '!@2xl',
    ];

    /**
     * @param  Declarations  $previous
     * @param  Setting  $setting
     * @return Declarations
     */
    public static function add(array $previous, mixed $value, string $setting = 'columns'): array
    {
        if ($value instanceof Expression) {
            $expression = $value->mapResults(static fn (mixed $result): array => self::map($result instanceof stdClass ? (array) $result : $result, $setting));

            if ($expression === $value) {
                throw new LogicException("A {$setting} expression must return a responsive value.");
            }

            $previous[] = $expression;
        } elseif ($value instanceof Closure) {
            $previous[] = $value;
        } else {
            $map = self::map($value, $setting, allowCallbacks: true);

            // Put replacements after intervening callbacks and expressions, not at the old key's position.
            if (isset($previous[0])) {
                $previous = array_diff_key($previous, $map);
            }

            $previous = [...$previous, ...$map];
        }

        return $previous;
    }

    /**
     * @param  Declarations  $declarations
     * @param  Setting  $setting
     * @param  array<string, mixed>  $parameters
     * @return Responsive
     */
    public static function resolve(array $declarations, string $setting, ?Context $context, ?Component $component, array $parameters = []): array
    {
        if ($declarations === []) {
            return [];
        }

        $parts = [];
        $map = [];

        foreach ($declarations as $key => $value) {
            if ($value instanceof Expression) {
                if ($map !== []) {
                    $parts[] = self::part($map);
                    $map = [];
                }

                $parts[] = $value->toArray($context?->getContainer() ?? '');
            } elseif ($value instanceof Closure) {
                if ($context === null) {
                    throw new LogicException("A {$setting} callback requires a context.");
                }

                $result = $context->inside('')->evaluate($value, $component, $parameters + $context->layoutParameters);
                $map = [...$map, ...self::map(is_string($key) ? [$key => $result] : $result, $setting)];
            } else {
                $map[(string) $key] = $value;
            }
        }

        if ($parts === []) {
            return array_filter($map, static fn ($value): bool => $value !== null);
        }

        if ($map !== []) {
            $parts[] = self::part($map);
        }

        return $parts;
    }

    /**
     * A reset after an expression must clear the breakpoint even if that expression supplied it.
     *
     * @param  array<string, int | 'full' | null>  $map
     * @return array<string, mixed>
     */
    private static function part(array $map): array
    {
        return in_array(needle: null, haystack: $map, strict: true) ? ['value' => (object) $map] : $map;
    }

    /**
     * @param  Setting  $setting
     * @return ($nullable is false ? ($setting is 'columnSpan' ? array<string, int | 'full'> : array<string, int>) : ($allowCallbacks is true ? array<string, int | 'full' | Closure | null> : array<string, int | 'full' | null>))
     */
    private static function map(mixed $value, string $setting, bool $allowCallbacks = false, bool $nullable = true): array
    {
        if (! is_array($value)) {
            $value = $setting === 'columnSpan' ? ['default' => 1, 'lg' => $value] : ['lg' => $value];
        } elseif ($value === []) {
            throw new LogicException('Specify at least one column breakpoint.');
        }

        foreach ($value as $breakpoint => $count) {
            if (! in_array($breakpoint, self::BREAKPOINTS, true)) {
                throw new LogicException("Unsupported column breakpoint [{$breakpoint}].");
            }

            if (($nullable && $count === null) || ($allowCallbacks && $count instanceof Closure) || ($setting === 'columnSpan' && $count === 'full')) {
                continue;
            }

            if (! is_int($count) || ($setting !== 'columnOrder' && $count < 1)) {
                throw new LogicException(match ($setting) {
                    'columnSpan' => "The column span at [{$breakpoint}] must be a positive integer or 'full'.",
                    'columnOrder' => "The column order at [{$breakpoint}] must be an integer.",
                    'columnStart' => "The column start at [{$breakpoint}] must be a positive integer.",
                    'columns' => "The column count at [{$breakpoint}] must be a positive integer.",
                });
            }
        }

        return $value;
    }

    /**
     * @param  array<string, int | 'full'>  $previous
     * @param  array<string, int | 'full' | Closure | null> | int  $columns
     * @return ($allowFull is true ? array<string, int | 'full'> : array<string, int>)
     */
    public static function merge(array $previous, array | int $columns, bool $allowFull = false): array
    {
        return [...$previous, ...self::map($columns, $allowFull ? 'columnSpan' : 'columns', nullable: false)];
    }

    /**
     * @param  array<string, int | Closure | null> | int  $columns
     * @return array<string, int>
     */
    public static function normalize(array | int $columns): array
    {
        if ($columns === 1) {
            return [];
        }

        return self::map($columns, 'columns', nullable: false);
    }
}
