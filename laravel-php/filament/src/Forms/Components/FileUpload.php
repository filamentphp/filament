<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\FileUploadImage;
use Filament\Forms\Rules\FileUploadValue;
use Filament\Upload;
use LogicException;
use stdClass;

class FileUpload extends Field
{
    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var array<array-key, string> */
    protected array $mimeTypeMap = [];

    protected bool $isMultiple = false;

    protected bool $hasDefault = false;

    protected int $minFiles = 0;

    protected ?int $maxFiles = null;

    protected int $maxParallelUploads = 2;

    protected bool $withFileNames = false;

    protected bool | Closure $storeFiles = false;

    protected bool $fetchFileInformation = true;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $appendFiles = true;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isReorderable = false;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isRemovable = true;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isPasteable = true;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isPreviewable = true;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isOpenable = false;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isDownloadable = false;

    protected string $layout = 'list';

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $placeholder = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $uploadingMessage = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $uploadFailedMessage = null;

    protected ?FileUploadImage $image = null;

    public function getType(): string
    {
        return 'file-upload';
    }

    /** @param array<string, string> $map */
    public function mimeTypeMap(array $map): static
    {
        $this->mimeTypeMap = $map;

        return $this;
    }

    public function multiple(bool $condition = true): static
    {
        $this->isMultiple = $condition;

        return $this;
    }

    public function isMultiple(): bool
    {
        return $this->isMultiple;
    }

    public function default(mixed $value): static
    {
        $this->hasDefault = true;

        return parent::default($value);
    }

    public function getDefault(Context $context): mixed
    {
        return (! $this->hasDefault && $this->isMultiple())
            ? $this->fillValue($context, [])
            : parent::getDefault($context);
    }

    public function minFiles(int $minimum): static
    {
        $this->minFiles = $minimum;

        return $this;
    }

    public function getMinFiles(): int
    {
        return $this->minFiles;
    }

    public function maxFiles(?int $maximum): static
    {
        $this->maxFiles = $maximum;

        return $this;
    }

    public function getMaxFiles(): int
    {
        return $this->maxFiles ?? ($this->isMultiple() ? 30 : 1);
    }

    public function maxParallelUploads(int $maximum): static
    {
        $this->maxParallelUploads = $maximum;

        return $this;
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

    public function storeFiles(bool $condition = true): static
    {
        $this->storeFiles = $condition;

        return $this;
    }

    public function storeFileUsing(?Closure $callback): static
    {
        $this->storeFiles = $callback ?? false;

        return $this;
    }

    public function fetchFileInformation(bool $condition = true): static
    {
        $this->fetchFileInformation = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function appendFiles(bool | Expression | Closure $condition = true): static
    {
        $this->appendFiles = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function reorderable(bool | Expression | Closure $condition = true): static
    {
        $this->isReorderable = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function removable(bool | Expression | Closure $condition = true): static
    {
        $this->isRemovable = $condition;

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

    public function layout(string $layout): static
    {
        $this->layout = $layout;

        return $this;
    }

    public function avatar(): static
    {
        return $this->multiple(false)
            ->maxFiles(1)
            ->layout('avatar')
            ->image(FileUploadImage::make(aspectRatio: 1, resizeWidth: 500, resizeHeight: 500, resizeMode: 'cover'));
    }

    /** @param string | Expression<string> | Closure | null $text */
    public function placeholder(string | Expression | Closure | null $text): static
    {
        $this->placeholder = $text;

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

    public function image(?FileUploadImage $options): static
    {
        $this->image = $options;

        return $this;
    }

    public function getImage(): ?FileUploadImage
    {
        return $this->image;
    }

    public function validate(): void
    {
        $upload = $this->getUpload();

        if ($this->getMaxFiles() < 1 || (! $this->isMultiple() && $this->getMaxFiles() !== 1)) {
            throw new LogicException('maxFiles() must be positive and exactly one unless multiple() is enabled.');
        }

        if ($this->getMinFiles() < 0 || $this->getMinFiles() > $this->getMaxFiles()) {
            throw new LogicException('minFiles() must be between zero and maxFiles().');
        }

        if ($this->maxParallelUploads < 1) {
            throw new LogicException('maxParallelUploads() must be positive.');
        }

        if (! in_array($this->layout, ['list', 'grid', 'avatar'], true)) {
            throw new LogicException('layout() must be list, grid or avatar.');
        }

        if ($this->layout === 'avatar' && $this->getMaxFiles() > 1) {
            throw new LogicException('The avatar layout allows at most one file.');
        }

        $this->getImage()?->validate();

        foreach ($this->mimeTypeMap as $extension => $mimeType) {
            if (! is_string($extension) || ! preg_match('/\A[a-z0-9]+\z/', $extension) || ! in_array($mimeType, $upload->getAcceptedMimeTypes(), true)) {
                throw new LogicException('mimeTypeMap() requires lowercase alphanumeric extensions mapped to accepted MIME types.');
            }
        }

        $this->getImage()?->validateForUpload($upload);
    }

    public function getUpload(): Upload
    {
        return parent::getUpload() ?? throw new LogicException('A file upload requires an upload policy.');
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        return $value === null && $this->isMultiple() ? [] : $value;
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
        $storage = $this->storeFiles;

        if ($context->isSubmitting && $storage !== false && $value !== null) {
            $upload = $context->upload();
            /** @var list<string | array{reference: string, name: string}> $files */
            $files = $this->isMultiple() ? $value : [$value];

            foreach ($files as $index => $file) {
                $reference = is_array($file) ? $file['reference'] : $file;
                $stored = $storage === true ? $upload->store($reference) : $upload->storeNewUsing($reference, $storage);
                $files[$index] = is_array($file) ? [...$file, 'reference' => $stored] : $stored;
            }

            $value = $this->isMultiple() ? $files : $files[0];
        }

        return parent::submitValue($context, $value);
    }

    public function getProps(Context $context): array
    {
        $upload = $this->getUpload();

        return [
            ...parent::getProps($context),
            'direct' => $upload->isDirect(),
            'acceptedMimeTypes' => $upload->getAcceptedMimeTypes(),
            'mimeTypeMap' => (object) $this->mimeTypeMap,
            'minBytes' => $upload->getMinBytes(),
            'maxBytes' => $upload->getMaxBytes(),
            'chunkBytes' => $upload->getChunkBytes(),
            'fetchFileInformation' => $this->fetchFileInformation,
            'multiple' => $this->isMultiple(),
            'minFiles' => $this->getMinFiles(),
            'maxFiles' => $this->getMaxFiles(),
            'maxParallelUploads' => $this->maxParallelUploads,
            'withFileNames' => $this->hasFileNames(),
            'appendFiles' => $this->evaluateBoolean($this->appendFiles, $context, 'appendFiles'),
            'reorderable' => $this->evaluateBoolean($this->isReorderable, $context, 'reorderable'),
            'removable' => $this->evaluateBoolean($this->isRemovable, $context, 'removable'),
            'pasteable' => $this->evaluateBoolean($this->isPasteable, $context, 'pasteable'),
            'previewable' => $this->evaluateBoolean($this->isPreviewable, $context, 'previewable'),
            'openable' => $this->evaluateBoolean($this->isOpenable, $context, 'openable'),
            'downloadable' => $this->evaluateBoolean($this->isDownloadable, $context, 'downloadable'),
            'layout' => $this->layout,
            'placeholder' => $this->evaluateText($this->placeholder, $context, 'placeholder'),
            'uploadingMessage' => $this->evaluateText($this->uploadingMessage, $context, 'uploadingMessage'),
            'uploadFailedMessage' => $this->evaluateText($this->uploadFailedMessage, $context, 'uploadFailedMessage'),
            'image' => $this->getImage()?->getProps(),
        ];
    }
}
