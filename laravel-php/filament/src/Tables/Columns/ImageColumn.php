<?php

namespace Filament\Tables\Columns;

use Closure;
use Filament\Concerns\CanDisplayImages;
use Filament\Context;
use Filament\Expression;
use Filament\Html;
use Filament\Resources\Record;
use LogicException;
use Stringable;

class ImageColumn extends Column
{
    use CanDisplayImages;

    /** @var string | Expression<string | null> | Closure | null */
    protected string | Expression | Closure | null $tooltip = null;

    /** @var string | Expression<string | null> | Closure | null */
    protected string | Expression | Closure | null $emptyTooltip = null;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $canWrap = false;

    public function getType(): string
    {
        return 'image-column';
    }

    /** @param string | Expression<string | null> | Closure | null $tooltip */
    public function tooltip(string | Expression | Closure | null $tooltip): static
    {
        $this->tooltip = $tooltip;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $tooltip */
    public function emptyTooltip(string | Expression | Closure | null $tooltip): static
    {
        $this->emptyTooltip = $tooltip;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function wrap(bool | Expression | Closure $condition = true): static
    {
        $this->canWrap = $condition;

        return $this;
    }

    public function needsBoundAttributes(): bool
    {
        if (parent::needsBoundAttributes()) {
            return true;
        }

        $settings = [
            $this->diskName, $this->visibility, $this->shouldCheckFileExistence, $this->imageWidth, $this->imageHeight,
            $this->isCircular, $this->isSquare, $this->isStacked, $this->alt, $this->defaultImageUrl, $this->limit,
            $this->hasLimitedRemainingText, $this->limitedRemainingTextTooltip, $this->tooltip, $this->emptyTooltip, $this->canWrap,
            ...$this->extraImgAttributes,
        ];

        return array_any($settings, fn (mixed $setting): bool => $this->usesRecord($setting));
    }

    protected function getCellProps(Context $context, mixed $state, Record $record): array
    {
        $parameters = ['record' => $record];
        $images = $this->normalizeImages($state);
        $parameters['state'] = $images;

        $props = [
            ...$this->getImageProps($context, $images, $parameters),
            'wrap' => $this->evaluateBoolean($this->canWrap, $context, 'wrap', $parameters),
        ];

        if ($props['items'] === []) {
            $props['placeholder'] = $this->getPlaceholder($context, $parameters);
            $props['emptyTooltip'] = $this->resolveText($this->emptyTooltip, $context, $parameters);
        }

        // Optional props are only sent when they differ from the browser's defaults.
        return array_filter($props, static fn (mixed $value, string $key): bool => ($key === 'items') || (($value !== null) && ($value !== false)), ARRAY_FILTER_USE_BOTH);
    }

    // A table reads every image from its records or the column's own callbacks, never from the browser.
    protected function canSignImage(Context $context, string $state): bool
    {
        return true;
    }

    // A table cell evaluates its settings on the server.
    protected function resolveImageProp(string $prop, mixed $setting, Context $context, array $parameters): mixed
    {
        return $this->evaluate($setting, $context, $parameters);
    }

    protected function getImageCallbackContext(Context $context): Context
    {
        return $context;
    }

    protected function getImageItemProps(Context $context, array $parameters): array
    {
        $tooltip = $this->resolveText($this->tooltip, $context, $parameters);

        return ($tooltip === null) ? [] : ['tooltip' => $tooltip];
    }

    /** @param  array<string, mixed>  $parameters */
    protected function resolveText(mixed $setting, Context $context, array $parameters): ?string
    {
        $value = $this->evaluate($setting, $context, $parameters);

        if (($value !== null) && (! is_scalar($value)) && (! $value instanceof Stringable)) {
            throw new LogicException('An image column tooltip must be text.');
        }

        return filled($value) ? (string) $value : null;
    }

    /**
     * @param  bool | Expression<bool> | Closure  $value
     * @param  array<string, mixed>  $parameters
     */
    protected function evaluateBoolean(bool | Expression | Closure $value, Context $context, ?string $prop = null, array $parameters = []): bool
    {
        return $context->evaluateBoolean($value, parameters: ['column' => $this, ...$parameters]);
    }

    /**
     * @param  list<array<string, scalar | null> | Closure(mixed ...): array<string, scalar | null>>  $registrations
     * @param  array<string, mixed>  $parameters
     * @return array<string, string | true>
     */
    protected function evaluateAttributes(array $registrations, Context $context, array $parameters = []): array
    {
        // `Context::evaluate()` keeps each registration's array type, which `Column::evaluate()` doesn't declare.
        return Html::mergeAttributes(array_map(fn (array | Closure $registration): array => $context->evaluate($registration, parameters: ['column' => $this, ...$parameters]), $registrations));
    }
}
