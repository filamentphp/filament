<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Width;
use LogicException;

/** How a dropdown opens from its trigger: where, how wide and how tall. An action group opens its actions in one. */
class Dropdown
{
    /** @var list<string> */
    protected const array PLACEMENTS = ['top', 'top-start', 'top-end', 'right', 'right-start', 'right-end', 'bottom', 'bottom-start', 'bottom-end', 'left', 'left-start', 'left-end', 'auto'];

    /** @var string | Expression<string | null> | Closure | null */
    protected string | Expression | Closure | null $placement = null;

    /** @var Width | string | Expression<Width | string | null> | Closure | null */
    protected Width | string | Expression | Closure | null $width = null;

    protected int | Closure | null $offset = null;

    protected string | Closure | null $maxHeight = null;

    /** @var list<array<string, scalar | null> | Closure(mixed ...): array<string, scalar | null>> */
    protected array $extraAttributes = [];

    public static function make(): static
    {
        return app(static::class);
    }

    /** @param string | Expression<string | null> | Closure | null $placement */
    public function placement(string | Expression | Closure | null $placement): static
    {
        $this->placement = $placement;

        return $this;
    }

    /** Opens on the side with more room. */
    public function autoPlacement(): static
    {
        return $this->placement('auto');
    }

    /** @param Width | string | Expression<Width | string | null> | Closure | null $width */
    public function width(Width | string | Expression | Closure | null $width): static
    {
        $this->width = $width;

        return $this;
    }

    /** The distance from the trigger, in pixels. */
    public function offset(int | Closure | null $offset): static
    {
        $this->offset = $offset;

        return $this;
    }

    /** A single CSS length, such as `20rem`, after which the content scrolls. */
    public function maxHeight(string | Closure | null $height): static
    {
        $this->maxHeight = $height;

        return $this;
    }

    /** @param array<string, scalar | null> | Closure(mixed ...): array<string, scalar | null> $attributes */
    public function extraAttributes(array | Closure $attributes, bool $merge = false): static
    {
        if (! $merge) {
            $this->extraAttributes = [];
        }

        $this->extraAttributes[] = $attributes;

        return $this;
    }

    /**
     * @internal
     *
     * @param  Closure(list<array<string, scalar | null> | Closure>): array<string, string | true>  $attributes
     * @return array<string, mixed>
     */
    public function getProps(Context $context, Component $owner, Closure $attributes): array
    {
        $props = [];

        if ($this->placement !== null) {
            $normalize = static function (mixed $placement): ?string {
                if (($placement !== null) && (! in_array($placement, self::PLACEMENTS, true))) {
                    throw new LogicException(sprintf('Unsupported dropdown placement [%s].', var_export($placement, true)));
                }

                return $placement;
            };
            $placement = $this->placement instanceof Expression ? $this->placement->mapResults($normalize) : $this->placement;
            $props['dropdownPlacement'] = $normalize($context->prop('dropdownPlacement', $placement, $owner));
        }

        if ($this->width !== null) {
            $props['dropdownWidth'] = Width::resolve($this->width, $context, 'dropdownWidth', $owner);
        }

        if ($this->offset !== null) {
            $offset = $owner->evaluate($this->offset, $context->inside(''));

            if (($offset !== null) && (! is_int($offset))) {
                throw new LogicException('A dropdown offset must be an integer.');
            }

            $props['dropdownOffset'] = $offset;
        }

        if ($this->maxHeight !== null) {
            $height = $owner->evaluate($this->maxHeight, $context->inside(''));

            // The height reaches a style property, so only allow a single CSS length.
            if (($height !== null) && ((! is_string($height)) || (! preg_match('/^\d+(\.\d+)?(px|rem|em|vh|dvh|svh|lvh|%)$/D', $height)))) {
                throw new LogicException(sprintf('Unsupported dropdown max height [%s].', var_export($height, true)));
            }

            $props['dropdownMaxHeight'] = $height;
        }

        if ($this->extraAttributes !== []) {
            $props['extraDropdownAttributes'] = $attributes($this->extraAttributes);
        }

        return $props;
    }
}
