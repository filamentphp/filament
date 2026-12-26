<?php

namespace Filament\Resources\Pages;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\IconPosition;
use Filament\Schemas\Concerns\HasIcon;
use Filament\Schemas\Concerns\HasTriggerIconPosition;
use Illuminate\Support\Str;

class ListTab
{
    use HasIcon;
    use HasTriggerIconPosition;

    protected ?string $list = null;

    protected ?Closure $modifyQueryUsing = null;

    protected bool | Closure $hasBadge = false;

    /** @var IconPosition | string | Expression<IconPosition | string | null> | Closure | null */
    protected IconPosition | string | Expression | Closure | null $iconPosition = null;

    /** @var list<array<string, scalar | null> | Closure> */
    protected array $extraAttributes = [];

    /** @var string | Expression<string | null> | Closure | null */
    protected string | Expression | Closure | null $label = null;

    /** @param string | Expression<string | null> | Closure | null $label */
    public static function make(string | Expression | Closure | null $label = null): static
    {
        return app(static::class)->label($label);
    }

    /** @param string | Expression<string | null> | Closure | null $label */
    public function label(string | Expression | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function list(?string $name): static
    {
        $this->list = $name;

        return $this;
    }

    public function getList(): ?string
    {
        return $this->list;
    }

    public function modifyQueryUsing(?Closure $callback): static
    {
        $this->modifyQueryUsing = $callback;

        return $this;
    }

    public function getModifyQueryUsing(): ?Closure
    {
        return $this->modifyQueryUsing;
    }

    public function badge(bool | Closure $condition = true): static
    {
        $this->hasBadge = $condition;

        return $this;
    }

    public function hasBadge(Context $context): bool
    {
        return $context->evaluateBoolean($this->hasBadge, parameters: ['tab' => $this]);
    }

    /** @param array<string, scalar | null> | Closure $attributes */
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
    public function getProps(Context $context, string $key, Closure $attributes): array
    {
        $parameters = ['tab' => $this];
        $label = $context->evaluate($this->label, parameters: $parameters);
        $position = IconPosition::resolve($this->iconPosition, $context, 'iconPosition', parameters: $parameters);

        return [
            'key' => $key,
            'label' => $label ?? Str::ucfirst(str_replace(['_', '-'], ' ', $key)),
            ...$this->getIconProps($context, parameters: $parameters),
            ...$position === null ? [] : ['iconPosition' => $position],
            ...$this->hasBadge($context) ? ['hasBadge' => true] : [],
            ...$this->extraAttributes === [] ? [] : ['extraAttributes' => $attributes($this->extraAttributes)],
        ];
    }
}
