<?php

namespace Filament\Schema\Components;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Schema;
use LogicException;

class Text extends Component
{
    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $color = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $size = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $weight = null;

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

    /** @param string | Expression<string> | Closure | null $size */
    public function size(string | Expression | Closure | null $size): static
    {
        $this->size = $size;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $weight */
    public function weight(string | Expression | Closure | null $weight): static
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

    public function schema(array | Schema | Closure $components): static
    {
        if ($components instanceof Closure || Schema::from($components)->getComponents() !== []) {
            throw new LogicException('Text cannot contain child components. Put them in a section.');
        }

        return parent::schema($components);
    }

    public function getProps(Context $context): array
    {
        $color = $context->prop('color', $this->color, $this) ?? 'gray';
        $size = $context->prop('size', $this->size, $this);
        $weight = $context->prop('weight', $this->weight, $this);

        if ($color instanceof BackedEnum) {
            $color = $color->value;
        }

        if (! is_string($color) || ! preg_match('/^[a-z][a-z0-9-]*$/D', $color)) {
            throw new LogicException(sprintf('Unsupported text color [%s].', var_export($color, true)));
        }

        if (! in_array($size, [null, 'xs', 'sm', 'md', 'lg', 'xl'], true)) {
            throw new LogicException(sprintf('Unsupported text size [%s].', var_export($size, true)));
        }

        if (! in_array($weight, [null, 'normal', 'medium', 'semibold', 'bold'], true)) {
            throw new LogicException(sprintf('Unsupported text weight [%s].', var_export($weight, true)));
        }

        return [
            'content' => $context->prop('content', $this->content, $this),
            'color' => $color,
            'size' => $size,
            'weight' => $weight,
            'badge' => $this->evaluateBoolean($this->isBadge, $context, 'badge'),
        ];
    }
}
