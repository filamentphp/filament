<?php

namespace Filament\Infolists\Components;

use Closure;
use Filament\Schemas\Schema;
use Filament\Support\Components\Contracts\HasEmbeddedView;
use Filament\Support\Concerns\CanWrap;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\TextSize;
use Filament\Support\View\ComponentAttributeBag as FilamentComponentAttributeBag;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;
use Illuminate\View\ComponentAttributeBag;
use League\Flysystem\FilesystemException;
use Throwable;

use function Filament\Support\generate_href_html;

class ImageEntry extends Entry implements HasEmbeddedView
{
    use CanWrap;

    protected string | Closure | null $diskName = null;

    protected int | string | Closure | null $imageHeight = null;

    protected int | string | Closure | null $imageWidth = null;

    protected bool | Closure $isCircular = false;

    protected bool | Closure $isSquare = false;

    protected string | Closure | null $visibility = null;

    protected int | string | Closure | null $width = null;

    /**
     * @var array<mixed> | Closure
     */
    protected array | Closure $extraImgAttributes = [];

    protected string | Closure | null $alt = null;

    protected string | Closure | null $defaultImageUrl = null;

    protected bool | Closure $isStacked = false;

    protected int | Closure | null $overlap = null;

    protected int | Closure | null $ring = null;

    protected int | Closure | null $limit = null;

    protected bool | Closure $hasLimitedRemainingText = false;

    protected bool | Closure $isLimitedRemainingTextSeparate = false;

    protected TextSize | string | Closure | null $limitedRemainingTextSize = null;

    protected string | Htmlable | Closure | null $limitedRemainingTextTooltip = null;

    protected bool | Closure $shouldCheckFileExistence = true;

    public function disk(string | Closure | null $disk): static
    {
        $this->diskName = $disk;

        return $this;
    }

    public function imageHeight(int | string | Closure | null $height): static
    {
        $this->imageHeight = $height;

        return $this;
    }

    /**
     * @deprecated Use `imageHeight()` instead.
     */
    public function height(int | string | Closure | null $height): static
    {
        $this->imageHeight($height);

        return $this;
    }

    public function imageSize(int | string | Closure $size): static
    {
        $this->imageWidth($size);
        $this->imageHeight($size);

        return $this;
    }

    /**
     * @deprecated Use `imageSize()` instead.
     */
    public function size(int | string | Closure $size): static
    {
        $this->imageSize($size);

        return $this;
    }

    public function circular(bool | Closure $condition = true): static
    {
        $this->isCircular = $condition;

        return $this;
    }

    public function square(bool | Closure $condition = true): static
    {
        $this->isSquare = $condition;

        return $this;
    }

    public function visibility(string | Closure | null $visibility): static
    {
        $this->visibility = $visibility;

        return $this;
    }

    public function imageWidth(int | string | Closure | null $width): static
    {
        $this->imageWidth = $width;

        return $this;
    }

    /**
     * @deprecated Use `imageWidth()` instead.
     */
    public function width(int | string | Closure | null $width): static
    {
        $this->imageWidth($width);

        return $this;
    }

    public function getDisk(mixed $state = null, ?Model $relatedRecord = null): Filesystem
    {
        return Storage::disk(func_num_args()
            ? $this->getDiskName($state, $relatedRecord)
            : $this->getDiskName());
    }

    public function getDiskName(mixed $state = null, ?Model $relatedRecord = null): string
    {
        $hasState = func_num_args() > 0;
        $name = $this->evaluate(
            $this->diskName,
            $this->getStateEvaluationParameters($state, $relatedRecord, $hasState),
        );

        if (filled($name)) {
            return $name;
        }

        $defaultName = config('filament.default_filesystem_disk');

        if (
            ($defaultName === 'public')
            && (($hasState ? $this->getCustomVisibility($state, $relatedRecord) : $this->getCustomVisibility()) === 'private')
        ) {
            return 'local';
        }

        return $defaultName;
    }

    public function getImageHeight(): ?string
    {
        $height = $this->evaluate($this->imageHeight);

        if ($height === null) {
            return null;
        }

        if (is_int($height)) {
            return "{$height}px";
        }

        return $height;
    }

    /**
     * @deprecated Use `getImageHeight()` instead.
     */
    public function getHeight(): ?string
    {
        return $this->getImageHeight();
    }

    public function defaultImageUrl(string | Closure | null $url): static
    {
        $this->defaultImageUrl = $url;

        return $this;
    }

    public function alt(string | Closure | null $alt): static
    {
        $this->alt = $alt;

        return $this;
    }

    public function getAlt(mixed $state = null, ?Model $relatedRecord = null): ?string
    {
        return $this->evaluate($this->alt, [
            'state' => $state,
            'relatedRecord' => $relatedRecord,
        ]);
    }

    public function getImageUrl(?string $state = null, ?Model $relatedRecord = null): ?string
    {
        if ((filter_var($state, FILTER_VALIDATE_URL) !== false) || str($state)->startsWith('data:')) {
            return $state;
        }

        $hasState = func_num_args() > 0;

        /** @var FilesystemAdapter $storage */
        $storage = $hasState ? $this->getDisk($state, $relatedRecord) : $this->getDisk();
        $visibility = $hasState ? $this->getVisibility($state, $relatedRecord) : $this->getVisibility();

        // Form state inside repeater and builder items can be changed in the browser, so
        // temporary URLs are only generated for paths that are stored on the record.
        if (
            ($visibility === 'private') &&
            filled($state) &&
            $this->isConstantStateFromRawState() &&
            (! in_array($state, $this->getStoredFilePaths(), strict: true))
        ) {
            return null;
        }

        if ($hasState ? $this->shouldCheckFileExistence($state, $relatedRecord) : $this->shouldCheckFileExistence()) {
            try {
                if (! $storage->exists($state)) {
                    return null;
                }
            } catch (FilesystemException) {
                return null;
            }
        }

        if ($visibility === 'private') {
            try {
                return $storage->temporaryUrl(
                    $state,
                    now()->addMinutes(config('filament.temporary_file_url_expiry_minutes', 30))->endOfHour(),
                );
            } catch (Throwable) {
                // This driver does not support creating temporary URLs.
            }
        }

        return $storage->url($state);
    }

    /**
     * @return array<string>
     */
    protected function getStoredFilePaths(): array
    {
        $record = $this->getRecord();

        if (! $record instanceof Model) {
            return [];
        }

        $modelRootContainer = $this->getModelRootContainer();
        $statePathSegments = explode('.', $this->getStatePath());

        // Repeater and builder item keys are generated in the browser, so they match any key in the stored state.
        $container = $this->getContainer();

        while ($container instanceof Schema && ($container !== $modelRootContainer)) {
            if ($container->isConstantStateFromRawState() && filled($itemStatePath = $container->getStatePath(isAbsolute: false))) {
                $statePathSegments[count(explode('.', $container->getStatePath())) - count(explode('.', $itemStatePath))] = '*';
            }

            $container = $container->getParentComponent()?->getContainer();
        }

        if (filled($modelStatePath = $modelRootContainer->getStatePath())) {
            $statePathSegments = array_slice($statePathSegments, count(explode('.', $modelStatePath)));
        }

        $separator = $this->getSeparator();
        $originalState = $record->getOriginal((string) array_shift($statePathSegments));

        if (is_object($originalState)) {
            $originalState = json_decode(json_encode($originalState), associative: true);
        }

        return collect(Arr::flatten(Arr::wrap(data_get($originalState, $statePathSegments))))
            ->filter(static fn (mixed $path): bool => is_string($path) && filled($path))
            ->flatMap(static fn (string $path): array => filled($separator) ? explode($separator, $path) : [$path])
            ->values()
            ->all();
    }

    public function getDefaultImageUrl(mixed $state = null, ?Model $relatedRecord = null): ?string
    {
        return $this->evaluate(
            $this->defaultImageUrl,
            $this->getStateEvaluationParameters($state, $relatedRecord, hasState: func_num_args() > 0),
        );
    }

    public function getVisibility(mixed $state = null, ?Model $relatedRecord = null): string
    {
        $hasState = func_num_args() > 0;
        $visibility = $hasState
            ? $this->getCustomVisibility($state, $relatedRecord)
            : $this->getCustomVisibility();

        if (filled($visibility)) {
            return $visibility;
        }

        $diskName = $hasState
            ? $this->getDiskName($state, $relatedRecord)
            : $this->getDiskName();

        return ($diskName === 'public') ? 'public' : 'private';
    }

    public function getCustomVisibility(mixed $state = null, ?Model $relatedRecord = null): ?string
    {
        return $this->evaluate(
            $this->visibility,
            $this->getStateEvaluationParameters($state, $relatedRecord, hasState: func_num_args() > 0),
        );
    }

    public function getImageWidth(): ?string
    {
        $width = $this->evaluate($this->imageWidth);

        if ($width === null) {
            return null;
        }

        if (is_int($width)) {
            return "{$width}px";
        }

        return $width;
    }

    /**
     * @deprecated Use `getImageWidth()` instead.
     */
    public function getWidth(): ?string
    {
        return $this->getImageWidth();
    }

    public function isCircular(): bool
    {
        return (bool) $this->evaluate($this->isCircular);
    }

    public function isSquare(): bool
    {
        return (bool) $this->evaluate($this->isSquare);
    }

    /**
     * @param  array<mixed> | Closure  $attributes
     */
    public function extraImgAttributes(array | Closure $attributes): static
    {
        // Security: Attribute values are not escaped when rendered. Never
        // pass unsanitized user input as attribute names or values.

        $this->extraImgAttributes = $attributes;

        return $this;
    }

    /**
     * @return array<mixed>
     */
    public function getExtraImgAttributes(mixed $state = null, ?Model $relatedRecord = null): array
    {
        return $this->evaluate(
            $this->extraImgAttributes,
            $this->getStateEvaluationParameters($state, $relatedRecord, hasState: func_num_args() > 0),
        );
    }

    public function getExtraImgAttributeBag(mixed $state = null, ?Model $relatedRecord = null): ComponentAttributeBag
    {
        return new FilamentComponentAttributeBag(func_num_args()
            ? $this->getExtraImgAttributes($state, $relatedRecord)
            : $this->getExtraImgAttributes());
    }

    public function stacked(bool | Closure $condition = true): static
    {
        $this->isStacked = $condition;

        return $this;
    }

    public function isStacked(): bool
    {
        return (bool) $this->evaluate($this->isStacked);
    }

    public function overlap(int | Closure | null $overlap): static
    {
        $this->overlap = $overlap;

        return $this;
    }

    public function getOverlap(): ?int
    {
        return $this->evaluate($this->overlap);
    }

    public function ring(int | string | Closure | null $ring): static
    {
        $this->ring = $ring;

        return $this;
    }

    public function getRing(): ?int
    {
        return $this->evaluate($this->ring);
    }

    public function limit(int | Closure | null $limit = 3): static
    {
        $this->limit = $limit;

        return $this;
    }

    public function getLimit(): ?int
    {
        return $this->evaluate($this->limit);
    }

    public function limitedRemainingText(bool | Closure $condition = true, bool | Closure $isSeparate = false, TextSize | string | Closure | null $size = null): static
    {
        $this->hasLimitedRemainingText = $condition;
        $this->limitedRemainingTextSeparate($isSeparate);
        $this->limitedRemainingTextSize($size);

        return $this;
    }

    public function limitedRemainingTextSeparate(bool | Closure $condition = true): static
    {
        $this->isLimitedRemainingTextSeparate = $condition;

        return $this;
    }

    public function hasLimitedRemainingText(): bool
    {
        return (bool) $this->evaluate($this->hasLimitedRemainingText);
    }

    public function isLimitedRemainingTextSeparate(): bool
    {
        return (bool) $this->evaluate($this->isLimitedRemainingTextSeparate);
    }

    public function limitedRemainingTextTooltip(string | Htmlable | Closure | null $tooltip): static
    {
        $this->limitedRemainingTextTooltip = $tooltip;

        return $this;
    }

    public function getLimitedRemainingTextTooltip(): string | Htmlable | null
    {
        return $this->evaluate($this->limitedRemainingTextTooltip);
    }

    public function limitedRemainingTextSize(TextSize | string | Closure | null $size): static
    {
        $this->limitedRemainingTextSize = $size;

        return $this;
    }

    public function getLimitedRemainingTextSize(): TextSize | string | null
    {
        $size = $this->evaluate($this->limitedRemainingTextSize);

        if (blank($size)) {
            return null;
        }

        if (is_string($size)) {
            $size = TextSize::tryFrom($size) ?? $size;
        }

        return $size;
    }

    public function checkFileExistence(bool | Closure $condition = true): static
    {
        $this->shouldCheckFileExistence = $condition;

        return $this;
    }

    public function shouldCheckFileExistence(mixed $state = null, ?Model $relatedRecord = null): bool
    {
        return (bool) $this->evaluate(
            $this->shouldCheckFileExistence,
            $this->getStateEvaluationParameters($state, $relatedRecord, hasState: func_num_args() > 0),
        );
    }

    public function toEmbeddedHtml(): string
    {
        $state = $this->getState();

        if ($state instanceof Collection) {
            $state = $state->all();
        }

        $attributes = $this->getExtraAttributeBag()
            ->class([
                'fi-in-image',
            ]);

        $defaultImageUrl = null;

        if (blank($state)) {
            $defaultImageUrl = $this->getDefaultImageUrl($state, $this->getRelatedRecord());

            if (filled($defaultImageUrl)) {
                $state = [null];
            }
        }

        if (blank($state)) {
            $attributes = $attributes
                ->merge([
                    'x-tooltip' => filled($tooltip = $this->getEmptyTooltip())
                        ? '{
                            content: ' . Js::from($tooltip) . ',
                            theme: $store.theme,
                            allowHTML: ' . Js::from($tooltip instanceof Htmlable) . ',

                        }'
                        : null,
                ], escape: false);

            $placeholder = $this->getPlaceholder();

            ob_start(); ?>

            <div <?= $attributes->toHtml() ?>>
                <?php if (filled($placeholder)) { ?>
                    <p class="fi-in-placeholder">
                        <?= e($placeholder) ?>
                    </p>
                <?php } ?>
            </div>

            <?php return $this->wrapEmbeddedHtml(ob_get_clean());
        }

        $state = Arr::wrap($state);
        $relatedRecords = $this->getRelatedRecordsForState($state);
        $stateCount = count($state);

        $limit = $this->getLimit() ?? $stateCount;

        $stateOverLimitCount = ($limit && ($stateCount > $limit))
            ? ($stateCount - $limit)
            : 0;

        if ($stateOverLimitCount) {
            $state = array_slice($state, 0, $limit);
            $relatedRecords = array_slice($relatedRecords, 0, $limit);
        }

        $alignment = $this->getAlignment();
        $isCircular = $this->isCircular();
        $isSquare = $this->isSquare();
        $isStacked = $this->isStacked();
        $hasLimitedRemainingText = $stateOverLimitCount && $this->hasLimitedRemainingText();
        $limitedRemainingTextSize = $this->getLimitedRemainingTextSize();
        $height = $this->getImageHeight() ?? ($isStacked ? '2.5rem' : '8rem');
        $width = $this->getImageWidth() ?? (($isCircular || $isSquare) ? $height : null);

        $attributes = $attributes
            ->class([
                'fi-circular' => $isCircular,
                'fi-wrapped' => $this->canWrap(),
                'fi-stacked' => $isStacked,
                ($isStacked && is_int($ring = $this->getRing())) ? "fi-in-image-ring fi-in-image-ring-{$ring}" : '',
                ($isStacked && ($overlap = ($this->getOverlap() ?? 2))) ? "fi-in-image-overlap-{$overlap}" : '',
                ($alignment instanceof Alignment) ? "fi-align-{$alignment->value}" : (is_string($alignment) ? $alignment : ''),
            ]);

        $shouldOpenUrlInNewTab = $this->shouldOpenUrlInNewTab();

        $formatState = function (mixed $stateItem, ?Model $relatedRecord) use ($defaultImageUrl, $width, $height, $shouldOpenUrlInNewTab): string {
            $stateItemDefaultImageUrl = $defaultImageUrl ?? $this->getDefaultImageUrl($stateItem, $relatedRecord);

            $item = '<img ' . $this->getExtraImgAttributeBag($stateItem, $relatedRecord)
                ->merge([
                    'alt' => e($this->getAlt($stateItem, $relatedRecord) ?? ''),
                    'src' => e(filled($stateItem) ? ($this->getImageUrl($stateItem, $relatedRecord) ?? $stateItemDefaultImageUrl) : $stateItemDefaultImageUrl),
                    'x-tooltip' => filled($tooltip = $this->getTooltip($stateItem, $relatedRecord))
                        ? '{
                                content: ' . Js::from($tooltip) . ',
                                theme: $store.theme,
                                allowHTML: ' . Js::from($tooltip instanceof Htmlable) . ',
                            }'
                        : null,
                ], escape: false)
                ->style([
                    ('height: ' . e($height)) => $height,
                    ('width: ' . e($width)) => $width,
                ])
                ->toHtml()
                . ' />';

            if (filled($url = $this->getUrl($stateItem, $relatedRecord))) {
                $item = '<a ' . generate_href_html($url, $shouldOpenUrlInNewTab)->toHtml() . '>' . $item . '</a>';
            }

            return $item;
        };

        ob_start(); ?>

        <div <?= $attributes->toHtml() ?>>
            <?php foreach ($state as $stateItemIndex => $stateItem) { ?>
                <?= $formatState($stateItem, $relatedRecords[$stateItemIndex] ?? null) ?>
            <?php } ?>

            <?php if ($hasLimitedRemainingText) { ?>
                <div <?= (new FilamentComponentAttributeBag)
                ->merge([
                    'x-tooltip' => filled($tooltip = $this->getLimitedRemainingTextTooltip())
                        ? '{
                                content: ' . Js::from($tooltip instanceof Htmlable ? $tooltip->toHtml() : $tooltip) . ',
                                theme: $store.theme,
                                allowHTML: ' . Js::from($tooltip instanceof Htmlable) . ',
                            }'
                        : null,
                ], escape: false)
                ->class([
                    'fi-in-image-limited-remaining-text',
                    (($limitedRemainingTextSize instanceof TextSize) ? "fi-size-{$limitedRemainingTextSize->value}" : $limitedRemainingTextSize) => $limitedRemainingTextSize,
                ])
                ->style([
                    ('height: ' . e($height)) => $height,
                    ('width: ' . e($width)) => $width,
                ])
                ->toHtml() ?>>
                    +<?= $stateOverLimitCount ?>
                </div>
            <?php } ?>
        </div>

        <?php return $this->wrapEmbeddedHtml(ob_get_clean());
    }

    public function canWrapByDefault(): bool
    {
        return true;
    }
}
