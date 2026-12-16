<?php

namespace Filament\Schemas\Components;

use BackedEnum;
use Closure;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\FontFamily;
use Filament\FontWeight;
use Filament\Html;
use Filament\IconPosition;
use Filament\IconSize;
use Filament\Schemas\Concerns\HasIcon;
use Filament\Schemas\Concerns\HasTextSize;
use Illuminate\Contracts\Support\Htmlable;
use LogicException;

class Text extends Component
{
    use HasIcon;
    use HasTextSize;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $color = null;

    /** @var FontWeight | string | Expression<FontWeight | string | null> | Closure(mixed ...): (FontWeight | string | null) | null */
    protected FontWeight | string | Expression | Closure | null $weight = null;

    /** @var FontFamily | string | Expression<FontFamily | string | null> | Closure(mixed ...): (FontFamily | string | null) | null */
    protected FontFamily | string | Expression | Closure | null $fontFamily = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isBadge = false;

    /** @var IconPosition | string | Expression<IconPosition | string | null> | Closure(mixed ...): (IconPosition | string | null) | null */
    protected IconPosition | string | Expression | Closure | null $iconPosition = null;

    /** @var IconSize | string | Expression<IconSize | string | null> | Closure(mixed ...): (IconSize | string | null) | null */
    protected IconSize | string | Expression | Closure | null $iconSize = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $tooltip = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isCopyable = false;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $copyMessage = null;

    /** @var int | Closure(mixed ...): (int | null) | null */
    protected int | Closure | null $copyMessageDuration = null;

    /** @param string | Htmlable | Expression<string> | Closure | null $content */
    public function __construct(protected string | Htmlable | Expression | Closure | null $content) {}

    /** @param string | Htmlable | Expression<string> | Closure | null $content */
    public static function make(string | Htmlable | Expression | Closure | null $content): static
    {
        return app(static::class, ['content' => $content]);
    }

    /** @param string | Htmlable | Expression<string> | Closure | null $content */
    public function content(string | Htmlable | Expression | Closure | null $content): static
    {
        $this->content = $content;

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function color(string | BackedEnum | Expression | Closure | null $color): static
    {
        $this->color = $color instanceof Expression ? $color->orIfNull('gray') : $color;

        return $this;
    }

    /** @param FontWeight | string | Expression<FontWeight | string | null> | Closure | null $weight */
    public function weight(FontWeight | string | Expression | Closure | null $weight): static
    {
        $this->weight = $weight;

        return $this;
    }

    /** @param FontFamily | string | Expression<FontFamily | string | null> | Closure | null $family */
    public function fontFamily(FontFamily | string | Expression | Closure | null $family): static
    {
        $this->fontFamily = $family;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function badge(bool | Expression | Closure $condition = true): static
    {
        $this->isBadge = $condition;

        return $this;
    }

    /** @param IconPosition | string | Expression<IconPosition | string | null> | Closure | null $position */
    public function iconPosition(IconPosition | string | Expression | Closure | null $position): static
    {
        $this->iconPosition = $position;

        return $this;
    }

    /** @param IconSize | string | Expression<IconSize | string | null> | Closure | null $size */
    public function iconSize(IconSize | string | Expression | Closure | null $size): static
    {
        $this->iconSize = $size;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $tooltip */
    public function tooltip(string | Expression | Closure | null $tooltip): static
    {
        $this->tooltip = $tooltip;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function copyable(bool | Expression | Closure $condition = true): static
    {
        $this->isCopyable = $condition;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $message */
    public function copyMessage(string | Expression | Closure | null $message): static
    {
        $this->copyMessage = $message;

        return $this;
    }

    public function copyMessageDuration(int | Closure | null $duration): static
    {
        $this->copyMessageDuration = $duration;

        return $this;
    }

    public function getType(): string
    {
        return 'text';
    }

    public function getProps(Context $context): array
    {
        $color = $context->prop('color', $this->color, $this) ?? 'gray';
        $content = $this->content;

        if ($content instanceof Expression) {
            $content = $content->mapResults(static fn (mixed $value): string => is_string($value)
                ? $value
                : throw new LogicException('Text content expressions must return strings.'));
        }

        $content = $context->prop('content', $content, $this) ?? '';

        if (! is_string($content) && ! ($content instanceof Htmlable)) {
            throw new LogicException('Text content must be a string, an Htmlable or null.');
        }

        $props = [
            'content' => Html::content($content),
            'color' => Color::resolveName($color, 'text'),
            'size' => $this->getSize($context),
            'weight' => FontWeight::resolve($this->weight, $context, 'weight', $this),
            'badge' => $this->evaluateBoolean($this->isBadge, $context, 'badge'),
            ...$this->getIconProps($context, $this),
        ];

        if ($this->fontFamily !== null) {
            $props['fontFamily'] = $this->resolveOption($this->fontFamily, $context, 'fontFamily', array_column(FontFamily::cases(), 'value'), 'font family');
        }

        if ($this->iconPosition !== null) {
            $props['iconPosition'] = IconPosition::resolve($this->iconPosition, $context, 'iconPosition', $this);
        }

        if ($this->iconSize !== null) {
            $props['iconSize'] = $this->resolveOption($this->iconSize, $context, 'iconSize', ['sm', 'md', 'lg'], 'text icon size');
        }

        if ($this->tooltip !== null) {
            $props['tooltip'] = $context->prop('tooltip', $this->tooltip, $this);
        }

        if ($this->isCopyable !== false) {
            $props['copyable'] = $this->evaluateBoolean($this->isCopyable, $context, 'copyable');
            $props['copyMessage'] = $context->prop('copyMessage', $this->copyMessage, $this);
            $duration = $this->evaluate($this->copyMessageDuration, $context);

            if (($duration !== null) && ($duration < 1)) {
                throw new LogicException('A text\'s copy message duration must be a positive number of milliseconds.');
            }

            $props['copyMessageDuration'] = $duration ?? 2000;
        }

        return $props;
    }

    /** @param list<string> $options */
    protected function resolveOption(mixed $value, Context $context, string $prop, array $options, string $name): ?string
    {
        $normalize = static function (mixed $option) use ($options, $name): ?string {
            if ($option instanceof BackedEnum) {
                $option = $option->value;
            }

            if ($option !== null && (! in_array($option, $options, true))) {
                throw new LogicException(sprintf('Unsupported %s [%s].', $name, var_export($option, true)));
            }

            return $option;
        };

        if ($value instanceof Expression) {
            $value = $value->mapResults($normalize);
        }

        return $normalize($context->prop($prop, $value, $this));
    }
}
