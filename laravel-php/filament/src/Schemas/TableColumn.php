<?php

namespace Filament\Schemas;

use Closure;
use Filament\Alignment;
use Filament\Context;
use Filament\Schemas\Components\Component;
use Filament\VerticalAlignment;
use LogicException;

class TableColumn
{
    protected bool | Closure $isHeaderLabelHidden = false;

    protected bool | Closure $isMarkedAsRequired = false;

    protected bool | Closure $canHeaderWrap = false;

    protected Alignment | Closure $alignment = Alignment::Start;

    /** Set by a shortcut such as `alignCenter()`: while it's false, the column uses the default alignment. */
    protected bool | Closure $alignmentCondition = true;

    protected VerticalAlignment | Closure $verticalAlignment = VerticalAlignment::Start;

    protected bool | Closure $verticalAlignmentCondition = true;

    protected int | string | Closure | null $width = null;

    public function __construct(
        protected string | Closure $label,
    ) {}

    public static function make(string | Closure $label): static
    {
        return app(static::class, ['label' => $label]);
    }

    public function hiddenHeaderLabel(bool | Closure $condition = true): static
    {
        $this->isHeaderLabelHidden = $condition;

        return $this;
    }

    public function markAsRequired(bool | Closure $condition = true): static
    {
        $this->isMarkedAsRequired = $condition;

        return $this;
    }

    public function wrapHeader(bool | Closure $condition = true): static
    {
        $this->canHeaderWrap = $condition;

        return $this;
    }

    public function alignment(Alignment | Closure $alignment): static
    {
        $this->alignment = $alignment;
        $this->alignmentCondition = true;

        return $this;
    }

    public function alignStart(bool | Closure $condition = true): static
    {
        $this->alignment(Alignment::Start);
        $this->alignmentCondition = $condition;

        return $this;
    }

    public function alignCenter(bool | Closure $condition = true): static
    {
        $this->alignment(Alignment::Center);
        $this->alignmentCondition = $condition;

        return $this;
    }

    public function alignEnd(bool | Closure $condition = true): static
    {
        $this->alignment(Alignment::End);
        $this->alignmentCondition = $condition;

        return $this;
    }

    public function alignJustify(bool | Closure $condition = true): static
    {
        $this->alignment(Alignment::Justify);
        $this->alignmentCondition = $condition;

        return $this;
    }

    public function alignBetween(bool | Closure $condition = true): static
    {
        $this->alignment(Alignment::Between);
        $this->alignmentCondition = $condition;

        return $this;
    }

    public function alignLeft(bool | Closure $condition = true): static
    {
        $this->alignment(Alignment::Left);
        $this->alignmentCondition = $condition;

        return $this;
    }

    public function alignRight(bool | Closure $condition = true): static
    {
        $this->alignment(Alignment::Right);
        $this->alignmentCondition = $condition;

        return $this;
    }

    public function verticalAlignment(VerticalAlignment | Closure $alignment): static
    {
        $this->verticalAlignment = $alignment;
        $this->verticalAlignmentCondition = true;

        return $this;
    }

    public function verticallyAlignStart(bool | Closure $condition = true): static
    {
        $this->verticalAlignment(VerticalAlignment::Start);
        $this->verticalAlignmentCondition = $condition;

        return $this;
    }

    public function verticallyAlignCenter(bool | Closure $condition = true): static
    {
        $this->verticalAlignment(VerticalAlignment::Center);
        $this->verticalAlignmentCondition = $condition;

        return $this;
    }

    public function verticallyAlignEnd(bool | Closure $condition = true): static
    {
        $this->verticalAlignment(VerticalAlignment::End);
        $this->verticalAlignmentCondition = $condition;

        return $this;
    }

    public function width(int | string | Closure | null $width): static
    {
        $this->width = $width;

        return $this;
    }

    /** @internal */
    public function supportsLocalItems(): bool
    {
        return static::class === self::class && ! array_any(get_object_vars($this), static fn (mixed $setting): bool => $setting instanceof Closure);
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    public function getProps(Context $context, Component $component, array $parameters): array
    {
        $parameters['column'] = $this;
        $resolve = static fn (mixed $setting): mixed => $setting instanceof Closure ? $component->evaluate($setting, $context->inside(''), $parameters) : $setting;
        $label = $resolve($this->label);
        $alignment = $resolve($this->alignmentCondition) ? $resolve($this->alignment) : Alignment::Start;
        $verticalAlignment = $resolve($this->verticalAlignmentCondition) ? $resolve($this->verticalAlignment) : VerticalAlignment::Start;
        $width = $resolve($this->width);

        if (! is_string($label) || blank($label) || ! $alignment instanceof Alignment || ! $verticalAlignment instanceof VerticalAlignment || ($width !== null && ! is_string($width) && ! is_int($width))) {
            throw new LogicException('A table column requires a nonblank label, an Alignment, a VerticalAlignment and an optional width.');
        }

        return [
            'label' => $label,
            'hiddenHeaderLabel' => (bool) $resolve($this->isHeaderLabelHidden),
            'wrapHeader' => (bool) $resolve($this->canHeaderWrap),
            'alignment' => $alignment->value,
            'verticalAlignment' => $verticalAlignment->value,
            'width' => is_int($width) ? "{$width}px" : $width,
            ...($resolve($this->isMarkedAsRequired) ? ['required' => true] : []),
        ];
    }
}
