<?php

namespace Filament\Schemas\Components;

use BackedEnum;
use Closure;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\FontWeight;
use Filament\Schemas\Concerns\HasTextSize;

class Text extends Component
{
    use HasTextSize;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $color = null;

    /** @var FontWeight | string | Expression<FontWeight | string | null> | Closure(mixed ...): (FontWeight | string | null) | null */
    protected FontWeight | string | Expression | Closure | null $weight = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isBadge = false;

    /** @param string | Expression<string> | Closure $content */
    public function __construct(protected string | Expression | Closure $content) {}

    /** @param string | Expression<string> | Closure $content */
    public static function make(string | Expression | Closure $content): static
    {
        return app(static::class, ['content' => $content]);
    }

    /** @param string | Expression<string> | Closure $content */
    public function content(string | Expression | Closure $content): static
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

    /** @param bool | Expression<bool> | Closure $condition */
    public function badge(bool | Expression | Closure $condition = true): static
    {
        $this->isBadge = $condition;

        return $this;
    }

    public function getType(): string
    {
        return 'text';
    }

    public function getProps(Context $context): array
    {
        $color = $context->prop('color', $this->color, $this) ?? 'gray';
        $size = $this->getSize($context);
        $weight = FontWeight::resolve($this->weight, $context, 'weight', $this);

        $color = Color::resolveName($color, 'text');

        return [
            'content' => $context->prop('content', $this->content, $this),
            'color' => $color,
            'size' => $size,
            'weight' => $weight,
            'badge' => $this->evaluateBoolean($this->isBadge, $context, 'badge'),
        ];
    }
}
