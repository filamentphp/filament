<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Alignment;
use Filament\Context;
use Filament\Expression;
use LogicException;

class Image extends Component
{
    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var int | string | Expression<int | string | null> | Closure | null */
    protected int | string | Expression | Closure | null $imageWidth = null;

    /** @var int | string | Expression<int | string | null> | Closure | null */
    protected int | string | Expression | Closure | null $imageHeight = null;

    /** @var Alignment | Expression<Alignment | string> | Closure */
    protected Alignment | Expression | Closure $alignment = Alignment::Start;

    /** @var string | Expression<string | null> | Closure | null */
    protected string | Expression | Closure | null $tooltip = null;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isCircular = false;

    /**
     * @param  string | Expression<string> | Closure  $url
     * @param  string | Expression<string> | Closure  $alt
     */
    public function __construct(
        protected string | Expression | Closure $url,
        protected string | Expression | Closure $alt,
    ) {}

    /**
     * @param  string | Expression<string> | Closure  $url
     * @param  string | Expression<string> | Closure  $alt
     */
    public static function make(string | Expression | Closure $url, string | Expression | Closure $alt): static
    {
        return app(static::class, ['url' => $url, 'alt' => $alt]);
    }

    /** @param string | Expression<string> | Closure $url */
    public function url(string | Expression | Closure $url): static
    {
        $this->url = $url;

        return $this;
    }

    /** @param string | Expression<string> | Closure $alt */
    public function alt(string | Expression | Closure $alt): static
    {
        $this->alt = $alt;

        return $this;
    }

    /** @param int | string | Expression<int | string | null> | Closure | null $width */
    public function imageWidth(int | string | Expression | Closure | null $width): static
    {
        $this->imageWidth = $width;

        return $this;
    }

    /** @param int | string | Expression<int | string | null> | Closure | null $height */
    public function imageHeight(int | string | Expression | Closure | null $height): static
    {
        $this->imageHeight = $height;

        return $this;
    }

    /** @param int | string | Expression<int | string | null> | Closure $size */
    public function imageSize(int | string | Expression | Closure $size): static
    {
        return $this->imageWidth($size)->imageHeight($size);
    }

    /** @param Alignment | Expression<Alignment | string> | Closure $alignment */
    public function alignment(Alignment | Expression | Closure $alignment): static
    {
        $this->alignment = $alignment;

        return $this;
    }

    public function alignStart(bool | Closure $condition = true): static
    {
        return $this->alignWhen(Alignment::Start, $condition);
    }

    public function alignCenter(bool | Closure $condition = true): static
    {
        return $this->alignWhen(Alignment::Center, $condition);
    }

    public function alignEnd(bool | Closure $condition = true): static
    {
        return $this->alignWhen(Alignment::End, $condition);
    }

    public function alignLeft(bool | Closure $condition = true): static
    {
        return $this->alignWhen(Alignment::Left, $condition);
    }

    public function alignRight(bool | Closure $condition = true): static
    {
        return $this->alignWhen(Alignment::Right, $condition);
    }

    protected function alignWhen(Alignment $alignment, bool | Closure $condition): static
    {
        return $this->alignment($condition instanceof Closure
            ? static fn (Context $context, Image $component): Alignment => $component->evaluate($condition, $context) ? $alignment : Alignment::Start
            : ($condition ? $alignment : Alignment::Start));
    }

    /** @param string | Expression<string | null> | Closure | null $tooltip */
    public function tooltip(string | Expression | Closure | null $tooltip): static
    {
        $this->tooltip = $tooltip;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function circular(bool | Expression | Closure $condition = true): static
    {
        $this->isCircular = $condition;

        return $this;
    }

    public function getType(): string
    {
        return 'image';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }

    public function getProps(Context $context): array
    {
        return [
            'url' => $this->getTextProp($context, 'url', $this->url),
            'alt' => $this->getTextProp($context, 'alt', $this->alt),
            'imageWidth' => $context->prop('imageWidth', $this->imageWidth, $this),
            'imageHeight' => $context->prop('imageHeight', $this->imageHeight, $this) ?? '8rem',
            'alignment' => Alignment::resolve($this->alignment, $context, 'alignment', $this),
            'tooltip' => $this->getTextProp($context, 'tooltip', $this->tooltip),
            'circular' => $this->evaluateBoolean($this->isCircular, $context, 'circular'),
        ];
    }

    /** @param string | Expression<string | null> | Closure | null $setting */
    protected function getTextProp(Context $context, string $name, string | Expression | Closure | null $setting): ?string
    {
        $normalize = static fn (mixed $value): ?string => is_string($value) || (($name === 'tooltip') && ($value === null))
            ? $value
            : throw new LogicException("The image {$name} must be a string" . (($name === 'tooltip') ? ' or null.' : '.'));

        if ($setting instanceof Expression) {
            $setting = $setting->mapResults($normalize);
        }

        return $normalize($context->prop($name, $setting, $this));
    }
}
