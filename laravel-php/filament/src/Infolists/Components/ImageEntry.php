<?php

namespace Filament\Infolists\Components;

use Closure;
use Filament\Concerns\CanDisplayImages;
use Filament\Context;
use Filament\Expression;

class ImageEntry extends Entry
{
    use CanDisplayImages;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $canWrap = true;

    public function getType(): string
    {
        return 'image-entry';
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function wrap(bool | Expression | Closure $condition = true): static
    {
        $this->canWrap = $condition;

        return $this;
    }

    protected function normalizeResolvedState(mixed $state, Context $context): mixed
    {
        // The browser can send any value in a form's state, so only a string is an image.
        if ($this->readsFormState($context) && is_scalar($state) && (! is_string($state))) {
            $state = null;
        }

        return $this->normalizeImages($state);
    }

    // Expressions only return literal values, so only a preview of the form's state can hold a path the browser chose.
    protected function readsFormState(Context $context): bool
    {
        return ($context->getEntryScope()['fromState'] ?? false) && (! $this->hasState);
    }

    // The server resolves each image's URL, so the browser can't display the state itself.
    protected function canDisplayStateInBrowser(): bool
    {
        return false;
    }

    protected function canSignImage(Context $context, string $state): bool
    {
        // A page visit renders the state the server filled. A form request's state comes from the browser,
        // so it only shows the file the server filled into the field this entry previews.
        if ((! $this->readsFormState($context)) || in_array($context->request->getMethod(), ['GET', 'HEAD'], true)) {
            return true;
        }

        // Without an image in its field, the entry shows its own default, which the browser can't choose.
        if ($this->resolveState($context)[1]) {
            return true;
        }

        $filled = $context->filled();

        return ($filled !== null) && in_array($state, $this->normalizeImages($this->resolveState($filled)[0]) ?? [], true);
    }

    protected function getValueProps(Context $context, mixed $state, array $parameters): array
    {
        $props = [
            'state' => null,
            'tooltip' => null,
            'url' => null,
            'openUrlInNewTab' => $this->evaluateBoolean($this->shouldOpenUrlInNewTab, $context, 'openUrlInNewTab', $parameters),
            'wrap' => $this->evaluateBoolean($this->canWrap, $context, 'wrap', $parameters),
            ...$this->getImageProps($context, $this->normalizeImages($state), $parameters),
        ];

        // Without an image, the placeholder takes the entry's link and empty tooltip.
        if ($props['items'] === []) {
            $props['url'] = $this->evaluateText($this->url, $context, 'url', $parameters);

            if ($this->emptyTooltip !== null) {
                $props['emptyTooltip'] = $this->evaluateText($this->emptyTooltip, $context, 'emptyTooltip', $parameters);
            }
        }

        return $props;
    }

    protected function resolveImageProp(string $prop, mixed $setting, Context $context, array $parameters): mixed
    {
        return $context->prop($prop, $setting, $this, $parameters);
    }

    protected function getImageItemProps(Context $context, array $parameters): array
    {
        return [
            'tooltip' => $this->evaluateText($this->tooltip, $context, 'tooltip', $parameters),
            'url' => $this->evaluateText($this->url, $context, 'url', $parameters),
        ];
    }
}
