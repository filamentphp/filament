<?php

namespace Filament\Schemas\Components;

use BackedEnum;
use Closure;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\IconSize;
use Filament\Schema;
use Filament\Schemas\Concerns\HasIcon;
use Filament\Schemas\HeadingLevel;
use LogicException;

class Section extends Component
{
    use HasIcon;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $description = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $label = null;

    /** @var HeadingLevel | Expression<HeadingLevel | string> | Closure(mixed ...): HeadingLevel */
    protected HeadingLevel | Expression | Closure $headingLevel = HeadingLevel::H2;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $iconColor = null;

    /** @var IconSize | string | Expression<IconSize | string | null> | Closure(mixed ...): (IconSize | string | null) | null */
    protected IconSize | string | Expression | Closure | null $iconSize = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isAside = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isContentBefore = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool | null */
    protected bool | Expression | Closure | null $isCollapsible = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isCollapsed = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $shouldPersistCollapsed = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isCompact = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isSecondary = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isDivided = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isContained = true;

    /** @param string | Expression<string | null> | Closure | null $heading */
    public function __construct(protected string | Expression | Closure | null $heading = null) {}

    /** @param string | Expression<string | null> | Closure | null $heading */
    public static function make(string | Expression | Closure | null $heading = null): static
    {
        return app(static::class, ['heading' => $heading]);
    }

    /** @param string | Expression<string | null> | Closure | null $heading */
    public function heading(string | Expression | Closure | null $heading): static
    {
        $this->heading = $heading;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $description */
    public function description(string | Expression | Closure | null $description): static
    {
        $this->description = $description;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $label */
    public function label(string | Expression | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    /** @param HeadingLevel | Expression<HeadingLevel | string> | Closure $level */
    public function headingLevel(HeadingLevel | Expression | Closure $level): static
    {
        $this->headingLevel = $level;

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function iconColor(string | BackedEnum | Expression | Closure | null $color): static
    {
        $this->iconColor = $color;

        return $this;
    }

    /** @param IconSize | string | Expression<IconSize | string | null> | Closure | null $size */
    public function iconSize(IconSize | string | Expression | Closure | null $size): static
    {
        $this->iconSize = $size;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function aside(bool | Expression | Closure $condition = true): static
    {
        $this->isAside = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function contentBefore(bool | Expression | Closure $condition = true): static
    {
        $this->isContentBefore = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure | null $condition */
    public function collapsible(bool | Expression | Closure | null $condition = true): static
    {
        $this->isCollapsible = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function collapsed(bool | Expression | Closure $condition = true, bool $shouldMakeComponentCollapsible = true): static
    {
        $this->isCollapsed = $condition;

        if ($shouldMakeComponentCollapsible && ($this->isCollapsible === null)) {
            $this->collapsible();
        }

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function persistCollapsed(bool | Expression | Closure $condition = true): static
    {
        $this->shouldPersistCollapsed = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function compact(bool | Expression | Closure $condition = true): static
    {
        $this->isCompact = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function secondary(bool | Expression | Closure $condition = true): static
    {
        $this->isSecondary = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function divided(bool | Expression | Closure $condition = true): static
    {
        $this->isDivided = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function contained(bool | Expression | Closure $condition = true): static
    {
        $this->isContained = $condition;

        return $this;
    }

    /** @param list<Component> | Schema | Closure $components */
    public function afterHeader(array | Schema | Closure $components): static
    {
        return $this->slot('afterHeader', $components);
    }

    /** @param list<Component> | Schema | Closure $components */
    public function footer(array | Schema | Closure $components): static
    {
        return $this->slot('footer', $components);
    }

    /** @param list<Component> | Schema | Closure $components */
    public function beforeLabel(array | Schema | Closure $components): static
    {
        $this->slot('beforeLabel', $components);
        $this->slots['beforeLabel']->smallActionTriggers();

        return $this;
    }

    /** @param list<Component> | Schema | Closure $components */
    public function afterLabel(array | Schema | Closure $components): static
    {
        $this->slot('afterLabel', $components);
        $this->slots['afterLabel']->smallActionTriggers();

        return $this;
    }

    /** @param list<Component> | Schema | Closure $components */
    public function aboveContent(array | Schema | Closure $components): static
    {
        $this->slot('aboveContent', $components);
        $this->slots['aboveContent']->smallActionTriggers();

        return $this;
    }

    /** @param list<Component> | Schema | Closure $components */
    public function belowContent(array | Schema | Closure $components): static
    {
        $this->slot('belowContent', $components);
        $this->slots['belowContent']->smallActionTriggers();

        return $this;
    }

    public function getType(): string
    {
        return 'section';
    }

    public function validate(): void
    {
        if (($this->shouldPersistCollapsed !== false) && blank($this->getKey())) {
            throw new LogicException('A section needs a key() to persist whether it is collapsed.');
        }
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }

    public function getProps(Context $context): array
    {
        $headingLevel = $context->prop('headingLevel', $this->headingLevel, $this);
        $headingLevel = $headingLevel instanceof HeadingLevel ? $headingLevel->value : $headingLevel;

        if (HeadingLevel::tryFrom($headingLevel) === null) {
            throw new LogicException("Unsupported section heading level [{$headingLevel}].");
        }

        $heading = $context->prop('heading', $this->heading, $this);
        $description = $context->prop('description', $this->description, $this);

        $props = [
            'heading' => $heading === '' ? null : $heading,
            'description' => $description === '' ? null : $description,
            ...$this->getIconProps($context, $this),
        ];

        if (($this->label !== null) && ($this->label !== '')) {
            $label = $context->prop('label', $this->label, $this);
            $props['label'] = $label === '' ? null : $label;
        }

        if ($this->headingLevel !== HeadingLevel::H2) {
            $props['headingLevel'] = $headingLevel;
        }

        if ($this->iconColor !== null) {
            $color = $context->prop('iconColor', $this->iconColor, $this);
            $props['iconColor'] = $color === null ? null : Color::resolveName($color, 'section icon');
        }

        if ($this->iconSize !== null) {
            $props['iconSize'] = $this->getIconSize($context);
        }

        if ($this->isCollapsible !== null && $this->isCollapsible !== false) {
            $props['collapsible'] = $this->evaluateBoolean($this->isCollapsible, $context, 'collapsible');
        }

        foreach ([
            'aside' => $this->isAside,
            'contentBefore' => $this->isContentBefore,
            'collapsed' => $this->isCollapsed,
            'persistCollapsed' => $this->shouldPersistCollapsed,
            'compact' => $this->isCompact,
            'secondary' => $this->isSecondary,
            'divided' => $this->isDivided,
        ] as $prop => $value) {
            if ($value !== false) {
                $props[$prop] = $this->evaluateBoolean($value, $context, $prop);
            }
        }

        if ($this->isContained !== true) {
            $props['contained'] = $this->evaluateBoolean($this->isContained, $context, 'contained');
        }

        return $props;
    }

    protected function getIconSize(Context $context): ?string
    {
        $normalize = static function (mixed $size): ?string {
            if ($size instanceof IconSize) {
                $size = $size->value;
            }

            if (! in_array($size, [null, 'sm', 'md', 'lg'], true)) {
                throw new LogicException(sprintf('Unsupported section icon size [%s].', var_export($size, true)));
            }

            return $size;
        };
        $size = $this->iconSize instanceof Expression ? $this->iconSize->mapResults($normalize) : $this->iconSize;

        return $normalize($context->prop('iconSize', $size, $this));
    }
}
