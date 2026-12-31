<?php

namespace Filament\Schemas\Components\Tabs;

use BackedEnum;
use Closure;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\Html;
use Filament\IconPosition;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Concerns\EntanglesStateWithSingularRelationship;
use Filament\Schemas\Concerns\HasIcon;
use Filament\Schemas\Concerns\HasTabLabel;
use Filament\Schemas\Concerns\HasTriggerBadge;
use Filament\Schemas\Concerns\HasTriggerIconPosition;
use Filament\Schemas\Method;
use Illuminate\Contracts\Support\Htmlable;
use LogicException;

class Tab extends Component
{
    use EntanglesStateWithSingularRelationship;
    use HasIcon;
    use HasTabLabel;
    use HasTriggerBadge;
    use HasTriggerIconPosition;

    /** @var IconPosition | string | Expression<IconPosition | string | null> | Closure(mixed ...): (IconPosition | string | null) | null */
    protected IconPosition | string | Expression | Closure | null $iconPosition = null;

    /** @var string | int | float | Expression<string | int | float | null> | Closure(mixed ...): (string | int | float | null) | null */
    protected string | int | float | Expression | Closure | null $badge = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $badgeColor = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $badgeIcon = null;

    /** @var IconPosition | string | Expression<IconPosition | string | null> | Closure(mixed ...): (IconPosition | string | null) | null */
    protected IconPosition | string | Expression | Closure | null $badgeIconPosition = null;

    /** @var string | Htmlable | Expression<string | null> | Closure(mixed ...): (string | Htmlable | null) | null */
    protected string | Htmlable | Expression | Closure | null $badgeTooltip = null;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isBadgeLazyLoaded = false;

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $icon */
    public function badgeIcon(string | BackedEnum | Expression | Closure | null $icon): static
    {
        $this->badgeIcon = $icon;

        return $this;
    }

    /** @param IconPosition | string | Expression<IconPosition | string | null> | Closure | null $position */
    public function badgeIconPosition(IconPosition | string | Expression | Closure | null $position): static
    {
        $this->badgeIconPosition = $position;

        return $this;
    }

    /** @param string | Htmlable | Expression<string | null> | Closure | null $tooltip */
    public function badgeTooltip(string | Htmlable | Expression | Closure | null $tooltip): static
    {
        $this->badgeTooltip = $tooltip;

        return $this;
    }

    /** @param bool | Closure(mixed ...): bool $condition */
    public function lazyLoadedBadge(bool | Closure $condition = true): static
    {
        $this->isBadgeLazyLoaded = $condition;

        return $this;
    }

    public function getType(): string
    {
        return 'tab';
    }

    public function validate(): void
    {
        if (blank($this->getKey())) {
            throw new LogicException('A tab needs a key() or a fixed label.');
        }
    }

    public function getMethods(): array
    {
        if ($this->isBadgeLazyLoaded === false) {
            return parent::getMethods();
        }

        return [...parent::getMethods(), 'getBadge' => Method::make(function (Context $context): array {
            abort_unless($this->evaluateBoolean($this->isBadgeLazyLoaded, $context, 'lazyLoadedBadge'), 404);

            $props = $this->getBadgeProps($context);

            return [
                'props' => (object) $props,
                ...($context->getExpressions() ? ['expressions' => $context->getExpressions()] : []),
            ];
        })];
    }

    public function getExtraAttributes(Context $context): array
    {
        return $this->evaluateAttributes($this->extraAttributes, $context);
    }

    public function getProps(Context $context): array
    {
        $key = $this->getKey();
        $id = $this->getId($context->inside(''));

        return [
            ...$this->getLabelProps($context),
            ...($key !== null && str_contains($key, '.') ? ['tabKey' => $key] : []),
            ...($id === null ? [] : ['extraPanelAttributes' => ['id' => $id]]),
            ...$this->getIconProps($context, $this),
            ...($this->iconPosition === null ? [] : ['iconPosition' => IconPosition::resolve($this->iconPosition, $context, 'iconPosition', $this)]),
            ...($this->evaluateBoolean($this->isBadgeLazyLoaded, $context, 'lazyLoadedBadge') ? ['lazyLoadedBadge' => true] : $this->getBadgeProps($context)),
        ];
    }

    /** @return array<string, mixed> */
    protected function getBadgeProps(Context $context): array
    {
        if ($this->badge === null) {
            return [];
        }

        $badge = $context->prop('badge', $this->badge, $this);
        $parameters = ['badge' => $badge === null ? null : (string) $badge];
        $props = ['badge' => $badge];

        if ($this->badgeColor !== null) {
            $color = $context->prop('badgeColor', $this->badgeColor, $this, $parameters);
            $props['badgeColor'] = $color === null ? null : Color::resolveName($color, 'tab badge');
        }

        if ($this->badgeIcon !== null) {
            $icon = $context->prop('badgeIcon', $this->badgeIcon, $this, $parameters);
            $props['badgeIcon'] = $icon instanceof BackedEnum ? $icon->value : $icon;
        }

        if ($this->badgeIconPosition !== null) {
            $props['badgeIconPosition'] = IconPosition::resolve($this->badgeIconPosition, $context, 'badgeIconPosition', $this, $parameters);
        }

        if ($this->badgeTooltip !== null) {
            $tooltip = $context->prop('badgeTooltip', $this->badgeTooltip, $this, $parameters);
            $content = $tooltip instanceof Htmlable ? Html::content($tooltip) : $tooltip;
            $props['badgeTooltip'] = is_array($content) ? $content['plain'] : $content;
        }

        return $props;
    }
}
