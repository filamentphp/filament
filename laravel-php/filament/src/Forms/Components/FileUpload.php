<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Rules\FileUploadValue;
use Filament\Upload;
use Illuminate\Http\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Dimensions;
use LogicException;
use stdClass;

class FileUpload extends Field
{
    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var list<string> */
    protected const array IMAGE_FILE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** @var array<array-key, string> | Closure(mixed ...): array<array-key, string> */
    protected array | Closure $mimeTypeMap = [];

    protected bool | Closure $isMultiple = false;

    protected bool $hasDefault = false;

    /** @var int | Closure(mixed ...): int */
    protected int | Closure $minFiles = 0;

    /** @var int | Closure(mixed ...): ?int | null */
    protected int | Closure | null $maxFiles = null;

    /** @var int | Closure(mixed ...): int */
    protected int | Closure $maxParallelUploads = 2;

    protected bool $withFileNames = false;

    protected bool | Closure $shouldStoreFiles = true;

    protected bool | Closure $shouldMoveFiles = false;

    protected ?Closure $saveUploadedFileUsing = null;

    protected bool | Closure $shouldFetchFileInformation = true;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isReorderable = false;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isDeletable = true;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isPasteable = true;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isPreviewable = true;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isOpenable = false;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isDownloadable = false;

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $panelLayout = null;

    protected bool $isAvatar = false;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $placeholder = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $uploadingMessage = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $uploadFailedMessage = null;

    /**
     * Settings that replace the policy's for this field, keyed by the `Upload` setter.
     *
     * @var array<string, mixed>
     */
    protected array $uploadSettings = [];

    protected bool | Closure $hasImageEditor = false;

    protected bool | Closure $hasCircleCropper = false;

    protected bool | Closure $canEditSvgs = false;

    protected bool | Closure $shouldOrientImagesFromExif = true;

    /** @var string | array<string> | Closure | null */
    protected string | array | Closure | null $imageAspectRatio = null;

    protected bool | Closure $shouldAutomaticallyCropImagesToAspectRatio = false;

    protected bool | Closure $shouldAutomaticallyOpenImageEditorForAspectRatio = false;

    /** @var array<string | null> | Closure */
    protected array | Closure $imageEditorAspectRatioOptions = [];

    protected string | Closure | null $automaticallyResizeImagesMode = null;

    protected int | Closure | null $automaticallyResizeImagesWidth = null;

    protected int | Closure | null $automaticallyResizeImagesHeight = null;

    protected bool | Closure $shouldAutomaticallyUpscaleImagesWhenResizing = true;

    protected int | Closure | null $imageEditorViewportWidth = null;

    protected int | Closure | null $imageEditorViewportHeight = null;

    protected string | Closure | null $imageEditorEmptyFillColor = null;

    public function getType(): string
    {
        return 'file-upload';
    }

    public function getUpload(): Upload
    {
        $upload = clone (parent::getUpload() ?? Upload::make('file-upload'));

        foreach ($this->uploadSettings as $setter => $value) {
            $upload->{$setter}($value);
        }

        return $upload;
    }

    public function disk(string | Closure | null $name): static
    {
        $this->uploadSettings['disk'] = $name;

        return $this;
    }

    public function directory(string | Closure | null $directory): static
    {
        $this->uploadSettings['directory'] = $directory;

        return $this;
    }

    public function visibility(string | Closure | null $visibility): static
    {
        $this->uploadSettings['visibility'] = $visibility;

        return $this;
    }

    /** @param array<string> $types */
    public function acceptedFileTypes(array $types): static
    {
        $this->uploadSettings['acceptedFileTypes'] = $types;

        return $this;
    }

    public function image(): static
    {
        return $this->acceptedFileTypes(static::IMAGE_FILE_TYPES);
    }

    public function maxSize(int $size): static
    {
        $this->uploadSettings['maxSize'] = $size;

        return $this;
    }

    public function minSize(?int $size): static
    {
        $this->uploadSettings['minSize'] = $size;

        return $this;
    }

    public function getUploadedFileNameForStorageUsing(?Closure $callback): static
    {
        $this->uploadSettings['getUploadedFileNameForStorageUsing'] = $callback;

        return $this;
    }

    public function getOpenableFileUrlUsing(?Closure $callback): static
    {
        $this->uploadSettings['getOpenableFileUrlUsing'] = $callback;

        return $this;
    }

    public function getDownloadableFileUrlUsing(?Closure $callback): static
    {
        $this->uploadSettings['getDownloadableFileUrlUsing'] = $callback;

        return $this;
    }

    /** @param array<string, string> | Closure $map */
    public function mimeTypeMap(array | Closure $map): static
    {
        $this->mimeTypeMap = $map;

        return $this;
    }

    /** @return array<array-key, string> */
    public function getMimeTypeMap(Context $context): array
    {
        return $this->evaluate($this->mimeTypeMap, $context);
    }

    public function multiple(bool | Closure $condition = true): static
    {
        $this->isMultiple = $condition;

        return $this;
    }

    public function isMultiple(Context $context): bool
    {
        return (bool) $this->evaluate($this->isMultiple, $context);
    }

    public function default(mixed $state): static
    {
        $this->hasDefault = true;

        return parent::default($state);
    }

    public function getDefault(Context $context): mixed
    {
        return (! $this->hasDefault && $this->isMultiple($context))
            ? $this->fillValue($context, [])
            : parent::getDefault($context);
    }

    public function minFiles(int | Closure $count): static
    {
        $this->minFiles = $count;

        return $this;
    }

    public function getMinFiles(Context $context): int
    {
        return $this->evaluate($this->minFiles, $context);
    }

    public function maxFiles(int | Closure | null $count): static
    {
        $this->maxFiles = $count;

        return $this;
    }

    public function getMaxFiles(Context $context): int
    {
        return $this->evaluate($this->maxFiles, $context) ?? ($this->isMultiple($context) ? 30 : 1);
    }

    public function maxParallelUploads(int | Closure $count): static
    {
        $this->maxParallelUploads = $count;

        return $this;
    }

    public function getMaxParallelUploads(Context $context): int
    {
        return $this->evaluate($this->maxParallelUploads, $context);
    }

    public function withFileNames(bool $condition = true): static
    {
        $this->withFileNames = $condition;

        return $this;
    }

    public function hasFileNames(): bool
    {
        return $this->withFileNames;
    }

    public function storeFiles(bool | Closure $condition = true): static
    {
        $this->shouldStoreFiles = $condition;

        return $this;
    }

    public function shouldStoreFiles(Context $context): bool
    {
        return (bool) $this->evaluate($this->shouldStoreFiles, $context);
    }

    public function moveFiles(bool | Closure $condition = true): static
    {
        $this->shouldMoveFiles = $condition;

        return $this;
    }

    public function shouldMoveFiles(Context $context): bool
    {
        return (bool) $this->evaluate($this->shouldMoveFiles, $context);
    }

    public function saveUploadedFileUsing(?Closure $callback): static
    {
        $this->saveUploadedFileUsing = $callback;

        return $this;
    }

    /** @internal */
    public function hasConstantDefault(): bool
    {
        return $this->hasDefault && $this->fillUsing === null && ! $this->default instanceof Closure;
    }

    /** @internal */
    public function savesUploadedFilesWithCallback(): bool
    {
        return $this->saveUploadedFileUsing !== null;
    }

    public function fetchFileInformation(bool | Closure $condition = true): static
    {
        $this->shouldFetchFileInformation = $condition;

        return $this;
    }

    public function shouldFetchFileInformation(Context $context): bool
    {
        return (bool) $this->evaluate($this->shouldFetchFileInformation, $context);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function reorderable(bool | Expression | Closure $condition = true): static
    {
        $this->isReorderable = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function deletable(bool | Expression | Closure $condition = true): static
    {
        $this->isDeletable = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function pasteable(bool | Expression | Closure $condition = true): static
    {
        $this->isPasteable = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function previewable(bool | Expression | Closure $condition = true): static
    {
        $this->isPreviewable = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function openable(bool | Expression | Closure $condition = true): static
    {
        $this->isOpenable = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function downloadable(bool | Expression | Closure $condition = true): static
    {
        $this->isDownloadable = $condition;

        return $this;
    }

    public function panelLayout(string | Closure | null $layout): static
    {
        $this->panelLayout = $layout;

        return $this;
    }

    public function getPanelLayout(Context $context): ?string
    {
        return $this->evaluate($this->panelLayout, $context);
    }

    public function avatar(): static
    {
        $this->isAvatar = true;

        return $this->multiple(false)
            ->maxFiles(1)
            ->image()
            ->imageAspectRatio('1:1')
            ->automaticallyCropImagesToAspectRatio()
            ->automaticallyResizeImagesMode('cover')
            ->automaticallyResizeImagesToWidth(500)
            ->automaticallyResizeImagesToHeight(500)
            ->automaticallyUpscaleImagesWhenResizing(false);
    }

    public function isAvatar(): bool
    {
        return $this->isAvatar;
    }

    /** @param string | Expression<string> | Closure | null $placeholder */
    public function placeholder(string | Expression | Closure | null $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $message */
    public function uploadingMessage(string | Expression | Closure | null $message): static
    {
        $this->uploadingMessage = $message;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $message */
    public function uploadFailedMessage(string | Expression | Closure | null $message): static
    {
        $this->uploadFailedMessage = $message;

        return $this;
    }

    public function imageEditor(bool | Closure $condition = true): static
    {
        $this->hasImageEditor = $condition;

        return $this;
    }

    public function circleCropper(bool | Closure $condition = true): static
    {
        $this->hasCircleCropper = $condition;

        return $this;
    }

    public function editableSvgs(bool | Closure $condition = true): static
    {
        $this->canEditSvgs = $condition;

        return $this;
    }

    public function orientImagesFromExif(bool | Closure $condition = true): static
    {
        $this->shouldOrientImagesFromExif = $condition;

        return $this;
    }

    /** @param string | array<string> | Closure | null $ratio */
    public function imageAspectRatio(string | array | Closure | null $ratio): static
    {
        $this->imageAspectRatio = $ratio;

        return $this;
    }

    public function automaticallyCropImagesToAspectRatio(bool | Closure $condition = true): static
    {
        $this->shouldAutomaticallyCropImagesToAspectRatio = $condition;

        return $this;
    }

    public function automaticallyOpenImageEditorForAspectRatio(bool | Closure $condition = true): static
    {
        $this->shouldAutomaticallyOpenImageEditorForAspectRatio = $condition;

        return $this;
    }

    /** @param array<string | null> | Closure $ratios */
    public function imageEditorAspectRatioOptions(array | Closure $ratios): static
    {
        $this->imageEditorAspectRatioOptions = $ratios;

        return $this;
    }

    public function automaticallyResizeImagesMode(string | Closure | null $mode): static
    {
        $this->automaticallyResizeImagesMode = $mode;

        return $this;
    }

    public function automaticallyResizeImagesToWidth(int | Closure | null $width): static
    {
        $this->automaticallyResizeImagesWidth = $width;

        return $this;
    }

    public function automaticallyResizeImagesToHeight(int | Closure | null $height): static
    {
        $this->automaticallyResizeImagesHeight = $height;

        return $this;
    }

    public function automaticallyUpscaleImagesWhenResizing(bool | Closure $condition = true): static
    {
        $this->shouldAutomaticallyUpscaleImagesWhenResizing = $condition;

        return $this;
    }

    public function imageEditorViewportWidth(int | Closure | null $width): static
    {
        $this->imageEditorViewportWidth = $width;

        return $this;
    }

    public function imageEditorViewportHeight(int | Closure | null $height): static
    {
        $this->imageEditorViewportHeight = $height;

        return $this;
    }

    public function imageEditorEmptyFillColor(string | Closure | null $color): static
    {
        $this->imageEditorEmptyFillColor = $color;

        return $this;
    }

    /** @return list<float> Each required ratio as width divided by height. */
    public function getImageAspectRatios(Context $context): array
    {
        return array_map(static::parseRatio(...), array_values((array) $this->evaluate($this->imageAspectRatio, $context)));
    }

    /**
     * @internal
     *
     * @return list<Dimensions | string>
     */
    public function getDimensionRules(Context $context): array
    {
        $rules = [];

        foreach (parent::getRules($context) as $rule) {
            if ($rule instanceof Dimensions || (is_string($rule) && static::isDimensionRule($rule))) {
                $rules[] = $rule;
            }
        }

        return $rules;
    }

    /** @return list<mixed> */
    public function getRules(Context $context): array
    {
        // Dimension rules check each file's checked bytes, not the submitted reference.
        return array_values(array_filter(parent::getRules($context), static fn (mixed $rule): bool => ! static::isDimensionRule($rule)));
    }

    protected static function isDimensionRule(mixed $rule): bool
    {
        return $rule instanceof Dimensions || (is_string($rule) && str_starts_with($rule, 'dimensions:'));
    }

    /**
     * @internal
     *
     * @return (Closure(string): bool) | null
     */
    public function getImageCheck(Context $context): ?Closure
    {
        $ratios = $this->getImageAspectRatios($context);
        $rules = $this->getDimensionRules($context);

        if ($ratios === [] && $rules === []) {
            return null;
        }

        return static function (string $path) use ($ratios, $rules): bool {
            $dimensions = @getimagesize($path);

            if ($dimensions === false || $dimensions[0] < 1 || $dimensions[1] < 1) {
                return false;
            }

            [$width, $height] = $dimensions;

            // Allow half a pixel on the short edge, plus floating-point error.
            if ($ratios !== [] && ! array_any($ratios, static fn (float $ratio): bool => abs($ratio >= 1 ? $height - $width / $ratio : $width - $height * $ratio) <= 0.500001)) {
                return false;
            }

            return $rules === [] || Validator::make(['file' => new File($path)], ['file' => $rules])->passes();
        };
    }

    public function validate(): void
    {
        $this->validateSettings(null);
    }

    /**
     * Checks fixed settings at startup, and every setting when `$context` resolves its callbacks.
     *
     * @return array<string, mixed> | null The browser's image settings, when known.
     */
    protected function validateSettings(?Context $context): ?array
    {
        $resolve = fn (mixed $value): mixed => $value instanceof Closure ? ($context === null ? $this : $this->evaluate($value, $context)) : $value;
        $known = fn (mixed ...$values): bool => ! in_array($this, $values, true);

        $upload = $this->getUpload();
        $acceptedFileTypes = $upload->getAcceptedFileTypes();
        $multiple = $resolve($this->isMultiple);
        $maxFiles = $resolve($this->maxFiles);
        $minFiles = $resolve($this->minFiles);
        $maxParallelUploads = $resolve($this->maxParallelUploads);
        $panelLayout = $resolve($this->panelLayout);
        $mimeTypeMap = $resolve($this->mimeTypeMap);

        if ($known($multiple, $maxFiles)) {
            $maxFiles ??= $multiple ? 30 : 1;

            if (! is_int($maxFiles) || $maxFiles < 1 || (! $multiple && $maxFiles !== 1)) {
                throw new LogicException('maxFiles() must be positive and exactly one unless multiple() is enabled.');
            }

            if ($this->isAvatar && $maxFiles > 1) {
                throw new LogicException('avatar() allows at most one file.');
            }

            if ($known($minFiles) && (! is_int($minFiles) || $minFiles < 0 || $minFiles > $maxFiles)) {
                throw new LogicException('minFiles() must be between zero and maxFiles().');
            }
        }

        if ($known($maxParallelUploads) && (! is_int($maxParallelUploads) || $maxParallelUploads < 1)) {
            throw new LogicException('maxParallelUploads() must be positive.');
        }

        if ($known($panelLayout) && ! in_array($panelLayout, [null, 'grid'], true)) {
            throw new LogicException('panelLayout() must be grid or null.');
        }

        if ($known($mimeTypeMap)) {
            foreach ((array) $mimeTypeMap as $extension => $mimeType) {
                if (! is_string($extension) || ! preg_match('/\A[a-z0-9]+\z/', $extension) || ! in_array($mimeType, $acceptedFileTypes, true)) {
                    throw new LogicException('mimeTypeMap() requires lowercase alphanumeric extensions mapped to accepted MIME types.');
                }
            }
        }

        $ratios = $resolve($this->imageAspectRatio);
        $options = $resolve($this->imageEditorAspectRatioOptions);

        if ($known($ratios)) {
            foreach ((array) $ratios as $ratio) {
                static::parseRatio($ratio);
            }
        }

        if ($known($options)) {
            if (! is_array($options) || ! array_is_list($options)) {
                throw new LogicException('imageEditorAspectRatioOptions() requires a list of ratios.');
            }

            foreach ($options as $option) {
                if ($option !== null) {
                    static::parseRatio($option);
                }
            }
        }

        $image = [
            'imageEditor' => $resolve($this->hasImageEditor),
            'circleCropper' => $resolve($this->hasCircleCropper),
            'editableSvgs' => $resolve($this->canEditSvgs),
            'orientImagesFromExif' => $resolve($this->shouldOrientImagesFromExif),
            'imageAspectRatio' => $known($ratios) ? (static::parseRatioOrNull(((array) $ratios)[0] ?? null)) : $this,
            'automaticallyCropImagesToAspectRatio' => $resolve($this->shouldAutomaticallyCropImagesToAspectRatio),
            'automaticallyOpenImageEditorForAspectRatio' => $resolve($this->shouldAutomaticallyOpenImageEditorForAspectRatio),
            'imageEditorAspectRatioOptions' => $known($options) ? array_map(static::parseRatioOrNull(...), $options) : $this,
            'automaticallyResizeImagesMode' => $known($mode = $resolve($this->automaticallyResizeImagesMode)) ? ($mode ?? 'cover') : $this,
            'automaticallyResizeImagesToWidth' => $resolve($this->automaticallyResizeImagesWidth),
            'automaticallyResizeImagesToHeight' => $resolve($this->automaticallyResizeImagesHeight),
            'automaticallyUpscaleImagesWhenResizing' => $resolve($this->shouldAutomaticallyUpscaleImagesWhenResizing),
            'imageEditorViewportWidth' => $known($width = $resolve($this->imageEditorViewportWidth)) ? ($width ?? 600) : $this,
            'imageEditorViewportHeight' => $known($height = $resolve($this->imageEditorViewportHeight)) ? ($height ?? 400) : $this,
            'imageEditorEmptyFillColor' => $known($color = $resolve($this->imageEditorEmptyFillColor)) ? (filled($color) ? $color : null) : $this,
        ];

        if ($known($image['automaticallyCropImagesToAspectRatio'], $image['automaticallyOpenImageEditorForAspectRatio'], $ratios)
            && ($image['automaticallyCropImagesToAspectRatio'] || $image['automaticallyOpenImageEditorForAspectRatio'])
            && count((array) $ratios) !== 1) {
            throw new LogicException('automaticallyCropImagesToAspectRatio() and automaticallyOpenImageEditorForAspectRatio() require exactly one imageAspectRatio().');
        }

        if ($known($image['editableSvgs'], $image['imageEditor']) && $image['editableSvgs']
            && (! $image['imageEditor'] || ! in_array('image/png', $acceptedFileTypes, true))) {
            throw new LogicException('editableSvgs() requires imageEditor() and an upload accepting image/png.');
        }

        foreach (['automaticallyResizeImagesToWidth', 'automaticallyResizeImagesToHeight'] as $name) {
            if ($known($image[$name]) && $image[$name] !== null && (! is_int($image[$name]) || $image[$name] < 1)) {
                throw new LogicException('Image resize dimensions must be positive.');
            }
        }

        foreach (['imageEditorViewportWidth', 'imageEditorViewportHeight'] as $name) {
            if ($known($image[$name]) && (! is_int($image[$name]) || $image[$name] < 1)) {
                throw new LogicException('Image editor viewport dimensions must be positive.');
            }
        }

        if ($known($image['automaticallyResizeImagesMode']) && ! in_array($image['automaticallyResizeImagesMode'], ['contain', 'cover', 'force'], true)) {
            throw new LogicException('automaticallyResizeImagesMode() must be contain, cover or force.');
        }

        if (! $known(...array_values($image))) {
            return null;
        }

        $processes = $image['imageEditor'] || $image['automaticallyCropImagesToAspectRatio'] || $image['automaticallyOpenImageEditorForAspectRatio']
            || $image['automaticallyResizeImagesToWidth'] !== null || $image['automaticallyResizeImagesToHeight'] !== null;

        if (! $processes) {
            return [];
        }

        if (array_diff($acceptedFileTypes, self::IMAGE_FILE_TYPES) !== []) {
            throw new LogicException('Image processing requires an upload accepting only image/jpeg, image/png or image/webp.');
        }

        return $image;
    }

    protected static function parseRatio(mixed $ratio): float
    {
        if (is_string($ratio) && preg_match('/\A([0-9]+(?:\.[0-9]+)?):([0-9]+(?:\.[0-9]+)?)\z/', $ratio, $matches)
            && (float) $matches[1] > 0 && (float) $matches[2] > 0 && is_finite((float) $matches[1] / (float) $matches[2]) && (float) $matches[1] / (float) $matches[2] > 0) {
            return (float) $matches[1] / (float) $matches[2];
        }

        throw new LogicException('Image aspect ratios must be strings such as 16:9 with positive numbers.');
    }

    protected static function parseRatioOrNull(mixed $ratio): ?float
    {
        return $ratio === null ? null : static::parseRatio($ratio);
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        return $value === null && $this->isMultiple($context) ? [] : $value;
    }

    public function getSubmissionRules(Context $context, mixed $wireValue): array
    {
        return [app(FileUploadValue::class, [
            'field' => $this,
            'context' => $context,
            'upload' => $context->upload(),
            'isObject' => $wireValue instanceof stdClass,
        ])];
    }

    public function submitValue(Context $context, mixed $value): mixed
    {
        if ($context->isSubmitting && $value !== null && $this->shouldStoreFiles($context)) {
            $upload = $context->upload();
            $multiple = $this->isMultiple($context);
            $move = $this->shouldMoveFiles($context);
            /** @var list<string | array{reference: string, name: string}> $files */
            $files = $multiple ? $value : [$value];

            foreach ($files as $index => $file) {
                $reference = is_array($file) ? $file['reference'] : $file;

                // Existing references keep the value the application filled.
                if (! str_starts_with($reference, 'tmp:')) {
                    continue;
                }

                $stored = match (true) {
                    $this->saveUploadedFileUsing !== null => $upload->storeNewUsing($reference, $this->saveUploadedFileUsing),
                    $move => $upload->move($reference),
                    default => $upload->store($reference),
                };
                $files[$index] = is_array($file) ? [...$file, 'reference' => $stored] : $stored;
            }

            $value = $multiple ? $files : $files[0];
        }

        return parent::submitValue($context, $value);
    }

    public function getProps(Context $context): array
    {
        $upload = $this->getUpload();
        $image = $this->validateSettings($context);
        $chunkSize = $upload->getChunkSize();

        return [
            ...parent::getProps($context),
            'direct' => $upload->isDirect(),
            'acceptedFileTypes' => $upload->getAcceptedFileTypes(),
            'mimeTypeMap' => (object) $this->getMimeTypeMap($context),
            'minSize' => $upload->getMinSize(),
            'maxSize' => $upload->getMaxSize(),
            'chunkSize' => $chunkSize,
            'fetchFileInformation' => $this->shouldFetchFileInformation($context),
            'multiple' => $this->isMultiple($context),
            'minFiles' => $this->getMinFiles($context),
            'maxFiles' => $this->getMaxFiles($context),
            'maxParallelUploads' => $this->getMaxParallelUploads($context),
            'withFileNames' => $this->hasFileNames(),
            'reorderable' => $this->evaluateBoolean($this->isReorderable, $context, 'reorderable'),
            'deletable' => $this->evaluateBoolean($this->isDeletable, $context, 'deletable'),
            'pasteable' => $this->evaluateBoolean($this->isPasteable, $context, 'pasteable'),
            'previewable' => $this->evaluateBoolean($this->isPreviewable, $context, 'previewable'),
            'openable' => $this->evaluateBoolean($this->isOpenable, $context, 'openable'),
            'downloadable' => $this->evaluateBoolean($this->isDownloadable, $context, 'downloadable'),
            'panelLayout' => $this->getPanelLayout($context),
            'avatar' => $this->isAvatar(),
            'placeholder' => $this->evaluateText($this->placeholder, $context, 'placeholder') ?? ($this->isMultiple($context) ? 'Choose files' : 'Choose file'),
            'uploadingMessage' => $this->evaluateText($this->uploadingMessage, $context, 'uploadingMessage') ?? 'Uploading file...',
            'uploadFailedMessage' => $this->evaluateText($this->uploadFailedMessage, $context, 'uploadFailedMessage') ?? 'Upload failed.',
            'image' => $image === [] ? null : $image,
        ];
    }
}
