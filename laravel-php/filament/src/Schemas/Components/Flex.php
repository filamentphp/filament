<?php

namespace Filament\Schemas\Components;

use BackedEnum;
use Closure;
use Filament\Alignment;
use Filament\Breakpoint;
use Filament\Context;
use Filament\Expression;
use Filament\Schema;
use Filament\Schemas\Concerns\EntanglesStateWithSingularRelationship;
use Filament\VerticalAlignment;
use Illuminate\Contracts\Support\Htmlable;
use LogicException;

class Flex extends Component
{
    use EntanglesStateWithSingularRelationship;

    /** @var Breakpoint | string | Expression<Breakpoint | string | null> | Closure(mixed ...): (Breakpoint | string | null) | null */
    protected Breakpoint | string | Expression | Closure | null $fromBreakpoint = null;

    /** @var Alignment | Expression<Alignment | string | null> | Closure(mixed ...): (Alignment | string | null) | null */
    protected Alignment | Expression | Closure | null $alignment = null;

    /** @var VerticalAlignment | Expression<VerticalAlignment | string | null> | Closure(mixed ...): (VerticalAlignment | string | null) | null */
    protected VerticalAlignment | Expression | Closure | null $verticalAlignment = null;

    /** @param list<Component | string | Htmlable> | Schema | Closure $schema */
    public static function make(array | Schema | Closure $schema = []): static
    {
        return app(static::class)->schema($schema);
    }

    /** @param Breakpoint | string | Expression<Breakpoint | string | null> | Closure | null $breakpoint */
    public function from(Breakpoint | string | Expression | Closure | null $breakpoint): static
    {
        $this->fromBreakpoint = $breakpoint;

        return $this;
    }

    /** @param Alignment | Expression<Alignment | string | null> | Closure | null $alignment */
    public function alignment(Alignment | Expression | Closure | null $alignment): static
    {
        $this->alignment = $alignment;

        return $this;
    }

    public function alignStart(bool | Closure $condition = true): static
    {
        if (is_bool($condition)) {
            return $this->alignment($condition ? Alignment::Start : null);
        }

        return $this->alignment(static fn (Context $context, Component $component): ?Alignment => $component->evaluateBoolean($condition, $context) ? Alignment::Start : null);
    }

    public function alignCenter(bool | Closure $condition = true): static
    {
        if (is_bool($condition)) {
            return $this->alignment($condition ? Alignment::Center : null);
        }

        return $this->alignment(static fn (Context $context, Component $component): ?Alignment => $component->evaluateBoolean($condition, $context) ? Alignment::Center : null);
    }

    public function alignEnd(bool | Closure $condition = true): static
    {
        if (is_bool($condition)) {
            return $this->alignment($condition ? Alignment::End : null);
        }

        return $this->alignment(static fn (Context $context, Component $component): ?Alignment => $component->evaluateBoolean($condition, $context) ? Alignment::End : null);
    }

    public function alignBetween(bool | Closure $condition = true): static
    {
        if (is_bool($condition)) {
            return $this->alignment($condition ? Alignment::Between : null);
        }

        return $this->alignment(static fn (Context $context, Component $component): ?Alignment => $component->evaluateBoolean($condition, $context) ? Alignment::Between : null);
    }

    public function alignJustify(bool | Closure $condition = true): static
    {
        if (is_bool($condition)) {
            return $this->alignment($condition ? Alignment::Justify : null);
        }

        return $this->alignment(static fn (Context $context, Component $component): ?Alignment => $component->evaluateBoolean($condition, $context) ? Alignment::Justify : null);
    }

    public function alignLeft(bool | Closure $condition = true): static
    {
        if (is_bool($condition)) {
            return $this->alignment($condition ? Alignment::Left : null);
        }

        return $this->alignment(static fn (Context $context, Component $component): ?Alignment => $component->evaluateBoolean($condition, $context) ? Alignment::Left : null);
    }

    public function alignRight(bool | Closure $condition = true): static
    {
        if (is_bool($condition)) {
            return $this->alignment($condition ? Alignment::Right : null);
        }

        return $this->alignment(static fn (Context $context, Component $component): ?Alignment => $component->evaluateBoolean($condition, $context) ? Alignment::Right : null);
    }

    /** @param VerticalAlignment | Expression<VerticalAlignment | string | null> | Closure | null $alignment */
    public function verticalAlignment(VerticalAlignment | Expression | Closure | null $alignment): static
    {
        $this->verticalAlignment = $alignment;

        return $this;
    }

    public function verticallyAlignStart(bool | Closure $condition = true): static
    {
        if (is_bool($condition)) {
            return $this->verticalAlignment($condition ? VerticalAlignment::Start : null);
        }

        return $this->verticalAlignment(static fn (Context $context, Component $component): ?VerticalAlignment => $component->evaluateBoolean($condition, $context) ? VerticalAlignment::Start : null);
    }

    public function verticallyAlignCenter(bool | Closure $condition = true): static
    {
        if (is_bool($condition)) {
            return $this->verticalAlignment($condition ? VerticalAlignment::Center : null);
        }

        return $this->verticalAlignment(static fn (Context $context, Component $component): ?VerticalAlignment => $component->evaluateBoolean($condition, $context) ? VerticalAlignment::Center : null);
    }

    public function verticallyAlignEnd(bool | Closure $condition = true): static
    {
        if (is_bool($condition)) {
            return $this->verticalAlignment($condition ? VerticalAlignment::End : null);
        }

        return $this->verticalAlignment(static fn (Context $context, Component $component): ?VerticalAlignment => $component->evaluateBoolean($condition, $context) ? VerticalAlignment::End : null);
    }

    public function getType(): string
    {
        return 'flex';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }

    public function getProps(Context $context): array
    {
        $props = [];

        foreach ([
            'from' => [$this->fromBreakpoint, 'default', array_column(Breakpoint::cases(), 'value')],
            'alignment' => [$this->alignment, 'start', array_column(Alignment::cases(), 'value')],
            'verticalAlignment' => [$this->verticalAlignment, 'start', array_column(VerticalAlignment::cases(), 'value')],
        ] as $name => [$setting, $default, $choices]) {
            $normalize = static function (mixed $value) use ($default, $choices, $name): string {
                $value = ($value instanceof BackedEnum ? $value->value : $value) ?? $default;

                if (! is_string($value) || ! in_array($value, $choices, true)) {
                    throw new LogicException("Unsupported flex {$name}.");
                }

                return $value;
            };

            $props[$name] = $normalize($context->prop($name, $setting instanceof Expression ? $setting->mapResults($normalize) : $setting, $this));
        }

        return $props;
    }
}
