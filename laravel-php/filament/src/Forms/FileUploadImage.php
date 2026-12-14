<?php

namespace Filament\Forms;

use Filament\Upload;
use LogicException;

class FileUploadImage
{
    /** @param array<int | float> $aspectRatioOptions */
    public function __construct(
        protected bool $editor,
        protected bool $circle,
        protected ?float $aspectRatio,
        protected array $aspectRatioOptions,
        protected ?int $resizeWidth,
        protected ?int $resizeHeight,
        protected string $resizeMode,
        protected bool $upscale,
        protected int $viewportWidth,
        protected int $viewportHeight,
        protected ?string $fillColor,
        protected bool $importSvg = false,
        protected bool $cropOnly = false,
        protected bool $validateOnly = false,
        protected ?int $minWidth = null,
        protected ?int $maxWidth = null,
        protected ?int $minHeight = null,
        protected ?int $maxHeight = null,
        protected bool $orientFromExif = true,
    ) {
        if ($this->fillColor === '') {
            $this->fillColor = null;
        }
    }

    /** @param list<int | float> $aspectRatioOptions */
    public static function make(
        bool $editor = false,
        bool $circle = false,
        ?float $aspectRatio = null,
        array $aspectRatioOptions = [],
        ?int $resizeWidth = null,
        ?int $resizeHeight = null,
        string $resizeMode = 'contain',
        bool $upscale = false,
        int $viewportWidth = 600,
        int $viewportHeight = 400,
        ?string $fillColor = null,
        bool $importSvg = false,
        bool $cropOnly = false,
        bool $validateOnly = false,
        ?int $minWidth = null,
        ?int $maxWidth = null,
        ?int $minHeight = null,
        ?int $maxHeight = null,
        bool $orientFromExif = true,
    ): static {
        return app(static::class, compact(
            'editor',
            'circle',
            'aspectRatio',
            'aspectRatioOptions',
            'resizeWidth',
            'resizeHeight',
            'resizeMode',
            'upscale',
            'viewportWidth',
            'viewportHeight',
            'fillColor',
            'importSvg',
            'cropOnly',
            'validateOnly',
            'minWidth',
            'maxWidth',
            'minHeight',
            'maxHeight',
            'orientFromExif',
        ));
    }

    public function validate(): void
    {
        $validRatio = static fn (mixed $ratio): bool => (is_int($ratio) || is_float($ratio)) && is_finite($ratio) && $ratio > 0;

        if ($this->aspectRatio !== null && ! $validRatio($this->aspectRatio)) {
            throw new LogicException('The image aspect ratio must be finite and positive or null for a free crop.');
        }

        if ($this->validateOnly && ($this->editor || $this->cropOnly || $this->circle || $this->importSvg
            || $this->resizeWidth !== null || $this->resizeHeight !== null || $this->fillColor !== null)) {
            throw new LogicException('validateOnly cannot be combined with the editor, cropping, SVG import, resizing or a fill color.');
        }

        if ($this->importSvg && ! $this->editor) {
            throw new LogicException('importSvg requires the image editor.');
        }

        if ($this->cropOnly && ($this->aspectRatio === null || $this->editor)) {
            throw new LogicException('cropOnly requires a fixed aspect ratio with the image editor disabled.');
        }

        if ($this->circle && $this->aspectRatio !== 1.0) {
            throw new LogicException('A circular crop requires an aspect ratio of 1.');
        }

        $allowsAspectRatioOptions = $this->validateOnly ? $this->aspectRatio !== null : $this->editor && ! $this->circle;

        if ($this->aspectRatioOptions !== [] && ! $allowsAspectRatioOptions) {
            throw new LogicException('Aspect ratio options require an editor without a circular crop or validateOnly with a required aspect ratio.');
        }

        if (! array_is_list($this->aspectRatioOptions) || ! array_all($this->aspectRatioOptions, $validRatio)) {
            throw new LogicException('Aspect ratio options must be a list of finite positive numbers.');
        }

        foreach ([[$this->minWidth, $this->maxWidth], [$this->minHeight, $this->maxHeight]] as [$minimum, $maximum]) {
            $minimum ??= 1;

            if ($minimum < 1 || $minimum > ($maximum ?? PHP_INT_MAX)) {
                throw new LogicException('Image dimension limits must be positive and the minimum cannot exceed the maximum.');
            }
        }

        if (($this->resizeWidth ?? 1) < 1 || ($this->resizeHeight ?? 1) < 1 || $this->viewportWidth < 1 || $this->viewportHeight < 1) {
            throw new LogicException('Image resize and viewport dimensions must be positive.');
        }

        if (! in_array($this->resizeMode, ['contain', 'cover', 'force'], true)) {
            throw new LogicException('The image resize mode must be contain, cover or force.');
        }
    }

    public function validateForUpload(Upload $upload): void
    {
        $acceptedMimeTypes = $upload->getAcceptedMimeTypes();

        if (array_diff($acceptedMimeTypes, ['image/png', 'image/jpeg', 'image/webp']) !== []) {
            throw new LogicException('image() requires an upload accepting only image/png, image/jpeg or image/webp.');
        }

        if ($this->importSvg && ! in_array('image/png', $acceptedMimeTypes, true)) {
            throw new LogicException('importSvg requires an upload accepting image/png.');
        }
    }

    public function accepts(string $contents): bool
    {
        return $this->acceptsDimensions(@getimagesizefromstring($contents));
    }

    /**
     * @internal
     *
     * @param  array{0: int, 1: int, 2: int} | false  $dimensions
     */
    public function acceptsDimensions(array | false $dimensions): bool
    {
        if ($dimensions === false || ! in_array($dimensions[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
            return false;
        }

        [$width, $height] = $dimensions;

        if ($width < ($this->minWidth ?? 1) || $width > ($this->maxWidth ?? PHP_INT_MAX)
            || $height < ($this->minHeight ?? 1) || $height > ($this->maxHeight ?? PHP_INT_MAX)) {
            return false;
        }

        // Allow half a pixel on the short edge, plus floating-point error.
        return $this->aspectRatio === null || array_any(
            [$this->aspectRatio, ...$this->aspectRatioOptions],
            static fn (float $ratio): bool => abs($ratio >= 1 ? $height - $width / $ratio : $width - $height * $ratio) <= 0.500001,
        );
    }

    /** @return array<string, bool | int | float | array<int | float> | string | null> */
    public function getProps(): array
    {
        return [
            'editor' => $this->editor,
            'importSvg' => $this->importSvg,
            'cropOnly' => $this->cropOnly,
            'validateOnly' => $this->validateOnly,
            'orientFromExif' => $this->orientFromExif,
            'circle' => $this->circle,
            'aspectRatio' => $this->aspectRatio,
            'aspectRatioOptions' => $this->aspectRatioOptions,
            'resizeWidth' => $this->resizeWidth,
            'resizeHeight' => $this->resizeHeight,
            'resizeMode' => $this->resizeMode,
            'upscale' => $this->upscale,
            'viewportWidth' => $this->viewportWidth,
            'viewportHeight' => $this->viewportHeight,
            'fillColor' => $this->fillColor,
        ];
    }
}
