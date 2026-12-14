<?php

namespace Filament\Schemas;

use Closure;
use Filament\Alignment;
use Filament\Context;
use Filament\Schemas\Components\Component;
use LogicException;

class TableColumn
{
    protected bool | Closure $isHeaderLabelHidden = false;

    protected bool | Closure $isMarkedAsRequired = false;

    protected bool | Closure $canHeaderWrap = false;

    protected Alignment | Closure $alignment = Alignment::Start;

    protected string | Closure | null $width = null;

    public function __construct(protected string | Closure $label) {}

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

        return $this;
    }

    public function width(string | Closure | null $width): static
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
        $alignment = $resolve($this->alignment);
        $width = $resolve($this->width);

        if (! is_string($label) || blank($label) || ! $alignment instanceof Alignment || ($width !== null && ! is_string($width))) {
            throw new LogicException('A table column requires a nonblank label, an Alignment and an optional width string.');
        }

        return [
            'label' => $label,
            'hiddenHeaderLabel' => (bool) $resolve($this->isHeaderLabelHidden),
            'wrapHeader' => (bool) $resolve($this->canHeaderWrap),
            'alignment' => $alignment->value,
            'width' => $width,
            ...($resolve($this->isMarkedAsRequired) ? ['required' => true] : []),
        ];
    }
}
