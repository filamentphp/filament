<?php

namespace Filament\Schemas\Components;

use BackedEnum;
use Closure;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\Html;
use Filament\IconSize;
use Filament\Schema;
use Filament\Schemas\Concerns\HasIcon;
use Filament\Schemas\HeadingLevel;
use Filament\Schemas\Slot;
use Illuminate\Contracts\Support\Htmlable;
use LogicException;

class EmptyState extends Component
{
    use HasIcon;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var string | Htmlable | Expression<string | null> | Closure(mixed ...): (string | Htmlable | null) | null */
    protected string | Htmlable | Expression | Closure | null $description = null;

    /** @var HeadingLevel | Expression<HeadingLevel | string> | Closure(mixed ...): HeadingLevel */
    protected HeadingLevel | Expression | Closure $headingLevel = HeadingLevel::H2;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $iconColor = null;

    /** @var IconSize | string | Expression<IconSize | string | null> | Closure(mixed ...): (IconSize | string | null) | null */
    protected IconSize | string | Expression | Closure | null $iconSize = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isCompact = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isContained = true;

    /** @param string | Htmlable | Expression<string> | Closure $heading */
    public function __construct(
        protected string | Htmlable | Expression | Closure $heading,
    ) {}

    /** @param string | Htmlable | Expression<string> | Closure $heading */
    public static function make(string | Htmlable | Expression | Closure $heading): static
    {
        return app(static::class, ['heading' => $heading]);
    }

    /** @param string | Htmlable | Expression<string> | Closure $heading */
    public function heading(string | Htmlable | Expression | Closure $heading): static
    {
        $this->heading = $heading;

        return $this;
    }

    /** @param HeadingLevel | Expression<HeadingLevel | string> | Closure $level */
    public function headingLevel(HeadingLevel | Expression | Closure $level): static
    {
        $this->headingLevel = $level;

        return $this;
    }

    /** @param string | Htmlable | Expression<string | null> | Closure | null $description */
    public function description(string | Htmlable | Expression | Closure | null $description = null): static
    {
        $this->description = $description;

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
    public function compact(bool | Expression | Closure $condition = true): static
    {
        $this->isCompact = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function contained(bool | Expression | Closure $condition = true): static
    {
        $this->isContained = $condition;

        return $this;
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure(mixed ...): (list<Component | string | Htmlable> | Schema | Component | string | Htmlable | null) | null $components */
    public function footer(array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        if ($components === null) {
            unset($this->slots['footer']);

            return $this;
        }

        return $this->slot('footer', $components instanceof Closure
            ? static fn (Context $context, EmptyState $component): Schema => Slot::toContentSchema($component->evaluate($components, $context))
            : Slot::toContentSchema($components));
    }

    protected function assertCanUseSlot(string $name): void
    {
        if ($name !== 'footer') {
            throw new LogicException("Unsupported slot [{$name}] on [empty-state].");
        }
    }

    public function getType(): string
    {
        return 'empty-state';
    }

    public function getProps(Context $context): array
    {
        $props = [
            'heading' => $this->getTextProp($context, 'heading', $this->heading),
            'description' => $this->getTextProp($context, 'description', $this->description),
            ...$this->getIconProps($context, $this),
        ];

        if ($this->headingLevel !== HeadingLevel::H2) {
            $level = $context->prop('headingLevel', $this->headingLevel, $this);
            $level = $level instanceof HeadingLevel ? $level->value : $level;

            if (HeadingLevel::tryFrom($level) === null) {
                throw new LogicException("Unsupported empty state heading level [{$level}].");
            }

            $props['headingLevel'] = $level;
        }

        if ($this->iconColor !== null) {
            $color = $context->prop('iconColor', $this->iconColor, $this);
            $props['iconColor'] = $color === null ? null : Color::resolveName($color, 'empty state icon');
        }

        if ($this->iconSize !== null) {
            $normalize = static function (mixed $size): ?string {
                $size = $size instanceof IconSize ? $size->value : $size;

                if (! in_array($size, [null, 'sm', 'md', 'lg'], true)) {
                    throw new LogicException(sprintf('Unsupported empty state icon size [%s].', var_export($size, true)));
                }

                return $size;
            };
            $size = $this->iconSize instanceof Expression ? $this->iconSize->mapResults($normalize) : $this->iconSize;
            $props['iconSize'] = $normalize($context->prop('iconSize', $size, $this));
        }

        if ($this->isCompact !== false) {
            $props['compact'] = $this->evaluateBoolean($this->isCompact, $context, 'compact');
        }

        if ($this->isContained !== true) {
            $props['contained'] = $this->evaluateBoolean($this->isContained, $context, 'contained');
        }

        return $props;
    }

    /**
     * @param  'heading' | 'description'  $name
     * @param  string | Htmlable | Expression<string | null> | Closure | null  $setting
     * @return string | array{html: string, plain: string} | null
     */
    protected function getTextProp(Context $context, string $name, string | Htmlable | Expression | Closure | null $setting): string | array | null
    {
        if ($setting instanceof Expression) {
            $setting = $setting->mapResults(static fn (mixed $value): ?string => is_string($value) || (($name === 'description') && ($value === null))
                ? $value
                : throw new LogicException("Empty state {$name} expressions must return text."));
        }

        $value = $context->prop($name, $setting, $this);

        if (($name === 'description') && (($value === null) || ($value === ''))) {
            return null;
        }

        if (! is_string($value) && ! ($value instanceof Htmlable)) {
            throw new LogicException("The empty state {$name} must be a string or an Htmlable.");
        }

        return Html::content($value);
    }
}
