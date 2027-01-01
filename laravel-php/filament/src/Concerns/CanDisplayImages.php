<?php

namespace Filament\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use LogicException;
use RuntimeException;
use Traversable;

/**
 * @internal
 *
 * The image settings and storage access that image entries and image columns share. The component provides
 * `evaluate()`, `evaluateBoolean()` and `evaluateAttributes()`, decides in `resolveImageProp()` whether a setting can
 * follow an expression in the browser, and adds each image's own props in `getImageItemProps()`.
 */
trait CanDisplayImages
{
    protected string | Closure | null $diskName = null;

    protected string | Closure | null $visibility = null;

    protected bool | Closure $shouldCheckFileExistence = true;

    /** @var int | string | Expression<int | string | null> | Closure(mixed ...): (int | string | null) | null */
    protected int | string | Expression | Closure | null $imageWidth = null;

    /** @var int | string | Expression<int | string | null> | Closure(mixed ...): (int | string | null) | null */
    protected int | string | Expression | Closure | null $imageHeight = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isCircular = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isSquare = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isStacked = false;

    protected string | Closure | null $alt = null;

    protected string | Closure | null $defaultImageUrl = null;

    protected int | Closure | null $limit = null;

    protected bool | Closure $hasLimitedRemainingText = false;

    protected string | Closure | null $limitedRemainingTextTooltip = null;

    /** @var list<array<string, scalar | null> | Closure(mixed ...): array<string, scalar | null>> */
    protected array $extraImgAttributes = [];

    public function disk(string | Closure | null $disk): static
    {
        $this->diskName = $disk;

        return $this;
    }

    public function visibility(string | Closure | null $visibility): static
    {
        $this->visibility = $visibility;

        return $this;
    }

    public function checkFileExistence(bool | Closure $condition = true): static
    {
        $this->shouldCheckFileExistence = $condition;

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

    /** @param bool | Expression<bool> | Closure $condition */
    public function circular(bool | Expression | Closure $condition = true): static
    {
        $this->isCircular = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function square(bool | Expression | Closure $condition = true): static
    {
        $this->isSquare = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function stacked(bool | Expression | Closure $condition = true): static
    {
        $this->isStacked = $condition;

        return $this;
    }

    public function alt(string | Closure | null $alt): static
    {
        $this->alt = $alt;

        return $this;
    }

    public function defaultImageUrl(string | Closure | null $url): static
    {
        $this->defaultImageUrl = $url;

        return $this;
    }

    public function limit(int | Closure | null $limit = 3): static
    {
        $this->limit = $limit;

        return $this;
    }

    public function limitedRemainingText(bool | Closure $condition = true): static
    {
        $this->hasLimitedRemainingText = $condition;

        return $this;
    }

    public function limitedRemainingTextTooltip(string | Closure | null $tooltip): static
    {
        $this->limitedRemainingTextTooltip = $tooltip;

        return $this;
    }

    /** @param array<string, scalar | null> | Closure $attributes */
    public function extraImgAttributes(array | Closure $attributes, bool $merge = false): static
    {
        if (! $merge) {
            $this->extraImgAttributes = [];
        }

        $this->extraImgAttributes[] = $attributes;

        return $this;
    }

    /**
     * The props of one displayed image, such as its tooltip and link.
     *
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    abstract protected function getImageItemProps(Context $context, array $parameters): array;

    /**
     * Whether the current user may see a private stored file, so it can be signed. A signed URL alone grants no access.
     */
    abstract protected function canSignImage(Context $context, string $state): bool;

    /** @param array<string, mixed> $parameters */
    abstract protected function resolveImageProp(string $prop, mixed $setting, Context $context, array $parameters): mixed;

    /** The context that callbacks for each image run in. */
    protected function getImageCallbackContext(Context $context): Context
    {
        return $context->inside('');
    }

    /** @return list<string> | null */
    protected function normalizeImages(mixed $state): ?array
    {
        // A keyed array is usually a record, so only a list holds several images.
        $state = ($state instanceof Traversable) ? iterator_to_array($state) : $state;
        $items = (is_array($state) && array_is_list($state)) ? $state : [$state];
        $images = [];

        foreach ($items as $item) {
            if ($item === null || (is_string($item) && trim($item) === '')) {
                continue;
            }

            if (! is_string($item)) {
                throw new LogicException('An image must be a path or URL string.');
            }

            $images[] = $item;
        }

        return $images === [] ? null : $images;
    }

    /**
     * Resolves the images up to the limit.
     *
     * @param  list<string> | null  $state
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    protected function getImageProps(Context $context, ?array $state, array $parameters): array
    {
        $props = [
            'imageWidth' => $this->resolveImageDimension($context, 'imageWidth', $this->imageWidth, $parameters),
            'imageHeight' => $this->resolveImageDimension($context, 'imageHeight', $this->imageHeight, $parameters),
            'circular' => $this->evaluateBoolean($this->isCircular, $context, 'circular', $parameters),
            'square' => $this->evaluateBoolean($this->isSquare, $context, 'square', $parameters),
            'stacked' => $this->evaluateBoolean($this->isStacked, $context, 'stacked', $parameters),
        ];

        $itemContext = $this->getImageCallbackContext($context);

        if ($state === null) {
            $itemParameters = [...$parameters, 'state' => null];
            $url = $this->getDefaultImageUrl($itemContext, $itemParameters);
            $props['items'] = $url === null ? [] : [$this->getImageItem($itemContext, $url, $itemParameters)];

            return $props;
        }

        $limit = $this->evaluate($this->limit, $itemContext, $parameters);

        if (($limit !== null) && ((! is_int($limit)) || ($limit < 1))) {
            throw new LogicException('An image limit must be a positive integer.');
        }

        $remaining = ($limit === null) ? 0 : max(0, count($state) - $limit);
        $props['items'] = [];

        foreach (($remaining > 0) ? array_slice($state, 0, $limit) : $state as $image) {
            $itemParameters = [...$parameters, 'state' => $image];
            $url = $this->getImageUrl($itemContext, $image, $itemParameters);
            $url = (($url === null) || (trim($url) === '')) ? $this->getDefaultImageUrl($itemContext, $itemParameters) : $url;

            if ($url !== null) {
                $props['items'][] = $this->getImageItem($itemContext, $url, $itemParameters);
            }
        }

        if (($remaining > 0) && $this->evaluate($this->hasLimitedRemainingText, $itemContext, $parameters)) {
            $tooltip = $this->evaluate($this->limitedRemainingTextTooltip, $itemContext, $parameters);

            if (($tooltip !== null) && (! is_string($tooltip))) {
                throw new LogicException('The remaining images tooltip must be a string or null.');
            }

            $props['limitedRemainingCount'] = $remaining;
            $props['limitedRemainingTextTooltip'] = ($tooltip === '') ? null : $tooltip;
        }

        return $props;
    }

    /**
     * Returns the URL that displays an image, or `null` when it can't be shown. Override it to supply URLs from
     * another source, such as a media library.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function getImageUrl(Context $context, string $state, array $parameters): ?string
    {
        if (preg_match('~\A(?:https?://|data:image/)~i', $state) === 1) {
            return $state;
        }

        $disk = $this->getImageDiskName($context, $parameters);
        $isPrivate = $this->getImageVisibility($context, $disk, $parameters) === 'private';

        if ($isPrivate && (! $this->canSignImage($context, $state))) {
            return null;
        }

        /** @var FilesystemAdapter $storage */
        $storage = Storage::disk($disk);

        try {
            if ($this->evaluate($this->shouldCheckFileExistence, $context, $parameters) && (! $storage->exists($state))) {
                return null;
            }

            // Laravel's temporary URLs on the local disk need `'serve' => true`, and some drivers can't sign at all.
            // A private file that can't be signed isn't shown, rather than falling back to a permanent URL.
            return $isPrivate
                ? $storage->temporaryUrl($state, now()->addMinutes(30)->endOfHour())
                : $storage->url($state);
        } catch (FilesystemException | RuntimeException) {
            return null;
        }
    }

    /** @param array<string, mixed> $parameters */
    protected function getImageDiskName(Context $context, array $parameters): string
    {
        $disk = $this->evaluate($this->diskName, $context, $parameters) ?? config('filesystems.default');

        if ((! is_string($disk)) || ($disk === '')) {
            throw new LogicException('The image disk must be a disk name.');
        }

        return $disk;
    }

    /** @param array<string, mixed> $parameters */
    protected function getImageVisibility(Context $context, string $disk, array $parameters): string
    {
        $visibility = $this->evaluate($this->visibility, $context, $parameters) ?? (($disk === 'public') ? 'public' : 'private');

        if (! in_array($visibility, ['public', 'private'], true)) {
            throw new LogicException('The image visibility must be `public` or `private`.');
        }

        return $visibility;
    }

    /** @param array<string, mixed> $parameters */
    protected function getDefaultImageUrl(Context $context, array $parameters): ?string
    {
        $url = $this->evaluate($this->defaultImageUrl, $context, $parameters);

        if (($url !== null) && (! is_string($url))) {
            throw new LogicException('A default image URL must be a string or null.');
        }

        return (($url === null) || (trim($url) === '')) ? null : $url;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    protected function getImageItem(Context $context, string $url, array $parameters): array
    {
        $alt = $this->evaluate($this->alt, $context, $parameters);

        if (($alt !== null) && (! is_string($alt))) {
            throw new LogicException('Image alt text must be a string or null.');
        }

        $item = ['src' => $url, 'alt' => $alt ?? '', ...$this->getImageItemProps($context, $parameters)];

        if (($attributes = $this->evaluateAttributes($this->extraImgAttributes, $context, $parameters)) !== []) {
            $item['extraImgAttributes'] = $attributes;
        }

        return $item;
    }

    /**
     * @param  int | string | Expression<int | string | null> | Closure | null  $setting
     * @param  array<string, mixed>  $parameters
     */
    protected function resolveImageDimension(Context $context, string $name, int | string | Expression | Closure | null $setting, array $parameters): int | string | null
    {
        $normalize = static fn (mixed $value): int | string | null => (($value === null) || is_int($value) || is_string($value))
            ? (($value === '') ? null : $value)
            : throw new LogicException("The image {$name} must be a number of pixels, a CSS length or null.");

        if ($setting instanceof Expression) {
            $setting = $setting->mapResults($normalize);
        }

        return $normalize($this->resolveImageProp($name, $setting, $context, $parameters));
    }
}
