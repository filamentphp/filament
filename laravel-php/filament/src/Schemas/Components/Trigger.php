<?php

namespace Filament\Schemas\Components;

use BackedEnum;
use Closure;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\IconPosition;
use Filament\IconSize;
use Filament\Size;
use LogicException;

/**
 * How an action or an action group is drawn: a button, link, icon button, badge or dropdown item.
 * Settings that only change the drawing live here. The label, color and icon stay on the action,
 * since they also present its modal.
 */
abstract class Trigger
{
    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $tooltip = null;

    /** @var IconSize | string | Expression<IconSize | string | null> | Closure(mixed ...): (IconSize | string | null) | null */
    protected IconSize | string | Expression | Closure | null $iconSize = null;

    /** @var Size | string | Expression<Size | string | null> | Closure(mixed ...): (Size | string | null) | null */
    protected Size | string | Expression | Closure | null $size = null;

    /** @var IconPosition | string | Expression<IconPosition | string | null> | Closure(mixed ...): (IconPosition | string | null) | null */
    protected IconPosition | string | Expression | Closure | null $iconPosition = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $labeledFrom = null;

    /** @var string | int | float | Expression<string | int | float | null> | Closure(mixed ...): (string | int | float | null) | null */
    protected string | int | float | Expression | Closure | null $badge = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $badgeColor = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool | null */
    protected bool | Expression | Closure | null $isOutlined = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool | null */
    protected bool | Expression | Closure | null $isLabelHidden = null;

    public static function make(): static
    {
        return app(static::class);
    }

    /** @internal */
    abstract public function getKind(): string;

    /** @param string | Expression<string | null> | Closure | null $tooltip */
    public function tooltip(string | Expression | Closure | null $tooltip): static
    {
        $this->tooltip = $tooltip;

        return $this;
    }

    /** @param IconSize | string | Expression<IconSize | string | null> | Closure | null $size */
    public function iconSize(IconSize | string | Expression | Closure | null $size): static
    {
        $this->iconSize = $size;

        return $this;
    }

    /** @internal Uses the size of `$trigger`, such as a slot's small default, unless this trigger sets its own. */
    public function defaultSizeFrom(self $trigger): static
    {
        $this->size ??= $trigger->size;

        return $this;
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     */
    public function getProps(Context $context, Component $owner): array
    {
        $props = ['trigger' => $this->getKind()];

        if ($this->tooltip !== null) {
            $props['tooltip'] = $context->prop('tooltip', $this->tooltip, $owner);
        }

        if ($this->size !== null) {
            $props['size'] = Size::resolve($this->size, $context, 'size', $owner);
        }

        if ($this->iconSize !== null) {
            $props['iconSize'] = $this->resolveChoice($this->iconSize, $context, $owner, 'iconSize', ['sm', 'md', 'lg'], 'trigger icon size');
        }

        if ($this->iconPosition !== null) {
            $props['iconPosition'] = IconPosition::resolve($this->iconPosition, $context, 'iconPosition', $owner);
        }

        if ($this->labeledFrom !== null) {
            $props['labeledFrom'] = $this->resolveChoice($this->labeledFrom, $context, $owner, 'labeledFrom', ['sm', 'md', 'lg', 'xl', '2xl'], 'breakpoint');
        }

        if ($this->badge !== null) {
            $props['badge'] = $context->prop('badge', $this->badge, $owner);
        }

        if ($this->badgeColor !== null) {
            $color = $context->prop('badgeColor', $this->badgeColor, $owner);
            $props['badgeColor'] = ($color === null) ? null : Color::resolveName($color, 'badge');
        }

        if ($this->isOutlined !== null) {
            $props['outlined'] = $context->evaluateBoolean($this->isOutlined, $owner, 'outlined');
        }

        if ($this->isLabelHidden !== null) {
            $props['hiddenLabel'] = $context->evaluateBoolean($this->isLabelHidden, $owner, 'hiddenLabel');
        }

        return $props;
    }

    /**
     * @param  BackedEnum | string | Expression<BackedEnum | string | null> | Closure(mixed ...): (BackedEnum | string | null)  $setting
     * @param  list<string>  $choices
     */
    protected function resolveChoice(BackedEnum | string | Expression | Closure $setting, Context $context, Component $owner, string $prop, array $choices, string $name): ?string
    {
        $normalize = static function (mixed $value) use ($choices, $name): ?string {
            $value = $value instanceof BackedEnum ? $value->value : $value;

            if (($value !== null) && (! in_array($value, $choices, true))) {
                throw new LogicException(sprintf('Unsupported %s [%s].', $name, var_export($value, true)));
            }

            return $value;
        };

        // Check every result an expression could send to the browser.
        if ($setting instanceof Expression) {
            $setting = $setting->mapResults($normalize);
        }

        return $normalize($context->prop($prop, $setting, $owner));
    }
}
