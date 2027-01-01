<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Schemas\Components\StateCasts\FileUploadStateCast;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Services\FilesystemPathResolver;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use League\Flysystem\CorruptedPathDetected;
use League\Flysystem\FilesystemException;
use League\Flysystem\PathTraversalDetected;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToMoveFile;
use Livewire\Attributes\Renderless;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

class BaseFileUpload extends Field implements Contracts\HasNestedRecursiveValidationRules
{
    use Concerns\HasNestedRecursiveValidationRules;
    use Concerns\HasUploadingMessage;

    /**
     * @var array<string> | Arrayable | Closure | null
     */
    protected array | Arrayable | Closure | null $acceptedFileTypes = null;

    protected bool | Closure $isDeletable = true;

    protected bool | Closure $isDownloadable = false;

    protected bool | Closure $isOpenable = false;

    protected bool | Closure $isPasteable = true;

    protected bool | Closure $isPreviewable = true;

    protected bool | Closure $isReorderable = false;

    protected string | Closure | null $directory = null;

    protected string | Closure | null $diskName = null;

    protected ?Filesystem $cachedDisk = null;

    protected bool | Closure $isMultiple = false;

    protected int | Closure | null $maxSize = null;

    protected int | Closure | null $minSize = null;

    protected int | Closure | null $maxParallelUploads = null;

    protected int | Closure | null $maxFiles = null;

    protected int | Closure | null $minFiles = null;

    protected bool | Closure $shouldPreserveFilenames = false;

    protected bool | Closure $shouldPreventFileOverwriting = false;

    protected bool | Closure $shouldMoveFiles = false;

    protected bool | Closure $shouldMoveFilesToRecordDirectory = false;

    /**
     * @var array<string>
     */
    protected array $filesStoredWithoutRecord = [];

    protected bool | Closure $shouldStoreFiles = true;

    protected bool | Closure $shouldFetchFileInformation = true;

    protected bool | Closure $shouldPreventFilePathTampering = false;

    protected ?Closure $allowFilePathUsing = null;

    protected string | Closure | null $fileNamesStatePath = null;

    protected string | Closure | null $visibility = null;

    protected ?Closure $deleteUploadedFileUsing = null;

    protected ?Closure $getUploadedFileNameForStorageUsing = null;

    protected ?Closure $getUploadedFileUsing = null;

    protected ?Closure $getOpenableFileUrlUsing = null;

    protected ?Closure $getDownloadableFileUrlUsing = null;

    protected ?Closure $reorderUploadedFilesUsing = null;

    protected ?Closure $saveUploadedFileUsing = null;

    /**
     * @var string | array<string> | Closure | null
     */
    protected string | array | Closure | null $imageAspectRatio = null;

    /**
     * @var array<string>
     */
    protected const ARRAY_VALIDATION_RULES = [
        'filled',
        'prohibited',
        'prohibited_if',
        'prohibited_unless',
        'required_if',
        'required_if_accepted',
        'required_if_declined',
        'required_unless',
        'required_with',
        'required_with_all',
        'required_without',
        'required_without_all',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // This disk-existence check only runs when state is hydrated from the record
        // (initial form load), not when state is later updated from a Livewire request.
        // It is therefore not a security boundary for submitted paths — see the note in
        // `saveUploadedFiles()` and the file upload documentation.
        $this->afterStateHydrated(static function (BaseFileUpload $component): void {
            $component->hydrateFiles();
        });

        $this->beforeStateDehydrated(static function (BaseFileUpload $component): void {
            if ($component->isDisabled()) {
                // A disabled field can't receive new uploads, so only files that already exist are kept.
                $component->rawState(array_filter(
                    Arr::wrap($component->getRawState()),
                    static fn (mixed $file): bool => is_string($file) && filled($file),
                ));

                return;
            }

            $component->saveUploadedFiles();
        }, shouldUpdateValidatedStateAfter: true);

        $this->getUploadedFileUsing(static function (BaseFileUpload $component, string $file, string | array | null $storedFileNames): ?array {
            return $component->getUploadedFile($file, $storedFileNames);
        });

        $this->getUploadedFileNameForStorageUsing(static function (BaseFileUpload $component, TemporaryUploadedFile $file) {
            return $component->shouldPreserveFilenames() ? $file->getClientOriginalName() : $file->hashName();
        });

        $this->saveUploadedFileUsing(static function (BaseFileUpload $component, TemporaryUploadedFile $file): ?string {
            return $component->saveUploadedFile($file);
        });

        $this->saveRelationshipsUsing(static function (BaseFileUpload $component): void {
            $component->moveFilesStoredWithoutRecordToRecordDirectory();
        });
    }

    public function hydrateFiles(): void
    {
        $shouldFetchFileInformation = $this->shouldFetchFileInformation();

        $this->rawState(
            array_filter(Arr::wrap($this->getRawState()), function (string $file) use ($shouldFetchFileInformation): bool {
                if (blank($file)) {
                    return false;
                }

                if (! $shouldFetchFileInformation) {
                    return true;
                }

                return ! $this->isStoredFileMissing($file);
            }),
        );
    }

    protected function isStoredFileMissing(string $file): bool
    {
        try {
            return ! $this->getDisk()->exists($file);
        } catch (CorruptedPathDetected | PathTraversalDetected) {
            return true;
        } catch (FilesystemException) {
            // The disk could not be reached or refused to answer, so the file may still exist. If it
            // was treated as missing, saving the form would remove its path from the record.
            return false;
        }
    }

    /**
     * @param  string | array<string, string> | null  $storedFileNames
     * @return array{name: string, size: int, type: ?string, url: ?string} | null
     */
    public function getUploadedFile(string $file, string | array | null $storedFileNames): ?array
    {
        /** @var FilesystemAdapter $storage */
        $storage = $this->getDisk();

        $shouldFetchFileInformation = $this->shouldFetchFileInformation();

        $size = 0;
        $type = null;

        if ($shouldFetchFileInformation) {
            try {
                $size = $storage->size($file);
                $type = $storage->mimeType($file);
            } catch (FilesystemException) {
                if ($this->isStoredFileMissing($file)) {
                    return null;
                }

                // FilePond loads the contents of files without a type, or with a previewable image, audio
                // or video type, before they can be removed, which would fail as well.
                $type = 'application/octet-stream';
            }
        }

        $url = null;

        if ($this->getVisibility() === 'private') {
            try {
                $url = $storage->temporaryUrl(
                    $file,
                    now()->addMinutes(config('filament.temporary_file_url_expiry_minutes', 30))->endOfHour(),
                );
            } catch (Throwable) {
                // This driver does not support creating temporary URLs.
            }
        }

        $url ??= str_replace(' ', '%20', $storage->url($file));

        return [
            'name' => ($this->isMultiple() ? ($storedFileNames[$file] ?? null) : $storedFileNames) ?? basename($file),
            'size' => $size,
            'type' => $type,
            'url' => Str::sanitizeUrl($url),
        ];
    }

    public function saveUploadedFile(TemporaryUploadedFile $file): ?string
    {
        try {
            if (! $file->exists()) {
                return null;
            }
        } catch (UnableToCheckFileExistence $exception) {
            return null;
        }

        $newPath = app(FilesystemPathResolver::class)->resolveWithinDirectory(
            $this->getDirectory() ?? '',
            $this->getUploadedFileNameForStorage($file),
        );

        // Files stored before the record exists are moved later, so they must
        // never replace a file that another record uses.
        if (
            $this->shouldPreventFileOverwriting() ||
            ($this->shouldMoveFilesToRecordDirectory() && (! $this->getRecord() instanceof Model))
        ) {
            $newPath = $this->getAvailableFilePath($newPath);
        }

        if (
            $this->shouldMoveFiles() &&
            ($this->getDiskName() === (fn (): string => $this->disk)->call($file))
        ) {
            $disk = $this->getDisk();
            $temporaryPath = (fn (): string => $this->path)->call($file);

            if ($disk instanceof FilesystemAdapter) {
                // Laravel's `move()` does not accept options, so the driver is called directly
                // to store the detected MIME type instead of the temporary file's metadata.
                try {
                    $disk->getDriver()->move($temporaryPath, $newPath, [
                        'mimetype' => $file->getMimeType(),
                        'MetadataDirective' => 'REPLACE',
                    ]);

                    $hasMoved = true;
                } catch (UnableToMoveFile $exception) {
                    throw_if($disk->getConfig()['throw'] ?? false, $exception);

                    if ($disk->getConfig()['report'] ?? false) {
                        report($exception);
                    }

                    $hasMoved = false;
                }
            } else {
                $hasMoved = $disk->move($temporaryPath, $newPath);
            }

            if ($hasMoved && ($this->getVisibility() === 'public')) {
                rescue(fn () => $this->getDisk()->setVisibility($newPath, 'public'), report: false);
            }

            return $newPath;
        }

        $path = $file->storeAs(
            '',
            $newPath,
            [
                'disk' => $this->getDiskName(),
                'mimetype' => $file->getMimeType(),
            ],
        );

        if ($this->getVisibility() === 'public') {
            rescue(fn () => $this->getDisk()->setVisibility($path, 'public'), report: false);
        }

        return $path;
    }

    /**
     * @param  array<string> | Arrayable | Closure  $types
     */
    public function acceptedFileTypes(array | Arrayable | Closure $types): static
    {
        $this->acceptedFileTypes = $types;

        $this->rule(static function (BaseFileUpload $component): string {
            $types = implode(',', ($component->getAcceptedFileTypes() ?? []));

            return "mimetypes:{$types}";
        });

        return $this;
    }

    public function deletable(bool | Closure $condition = true): static
    {
        $this->isDeletable = $condition;

        return $this;
    }

    public function directory(string | Closure | null $directory): static
    {
        $this->directory = $directory;

        return $this;
    }

    public function disk(string | Closure | null $name): static
    {
        $this->diskName = $name;

        $this->cachedDisk = null;

        return $this;
    }

    public function downloadable(bool | Closure $condition = true): static
    {
        $this->isDownloadable = $condition;

        return $this;
    }

    public function openable(bool | Closure $condition = true): static
    {
        $this->isOpenable = $condition;

        return $this;
    }

    public function reorderable(bool | Closure $condition = true): static
    {
        $this->isReorderable = $condition;

        return $this;
    }

    public function pasteable(bool | Closure $condition = true): static
    {
        $this->isPasteable = $condition;

        return $this;
    }

    public function previewable(bool | Closure $condition = true): static
    {
        $this->isPreviewable = $condition;

        return $this;
    }

    /**
     * @deprecated Use `downloadable()` instead.
     */
    public function enableDownload(bool | Closure $condition = true): static
    {
        $this->downloadable($condition);

        return $this;
    }

    /**
     * @deprecated Use `openable()` instead.
     */
    public function enableOpen(bool | Closure $condition = true): static
    {
        $this->openable($condition);

        return $this;
    }

    /**
     * @deprecated Use `reorderable()` instead.
     */
    public function enableReordering(bool | Closure $condition = true): static
    {
        $this->reorderable($condition);

        return $this;
    }

    /**
     * @deprecated Use `previewable()` instead.
     */
    public function disablePreview(bool | Closure $condition = true): static
    {
        $this->previewable(static fn (BaseFileUpload $component): bool => ! $component->evaluate($condition));

        return $this;
    }

    public function storeFileNamesIn(string | Closure | null $statePath): static
    {
        $this->fileNamesStatePath = $statePath;

        return $this;
    }

    public function preserveFilenames(bool | Closure $condition = true): static
    {
        // Security: Preserving user-provided filenames on local or public
        // disks can allow PHP file execution (e.g. uploading `.php`
        // files). `acceptedFileTypes()` validates MIME type but not
        // extension. Use S3 or keep the default random filenames.
        // Only use this with trusted users.

        $this->shouldPreserveFilenames = $condition;

        return $this;
    }

    public function preventFileOverwriting(bool | Closure $condition = true): static
    {
        $this->shouldPreventFileOverwriting = $condition;

        return $this;
    }

    public function moveFiles(bool | Closure $condition = true): static
    {
        $this->shouldMoveFiles = $condition;

        return $this;
    }

    public function moveFilesToRecordDirectory(bool | Closure $condition = true): static
    {
        $this->shouldMoveFilesToRecordDirectory = $condition;

        return $this;
    }

    /**
     * @deprecated Use `moveFiles()` instead.
     */
    public function moveFile(bool | Closure $condition = true): static
    {
        $this->moveFiles($condition);

        return $this;
    }

    public function fetchFileInformation(bool | Closure $condition = true): static
    {
        $this->shouldFetchFileInformation = $condition;

        return $this;
    }

    public function maxSize(int | Closure | null $size): static
    {
        $this->maxSize = $size;

        $this->rule(static function (BaseFileUpload $component): string | array {
            $size = $component->getMaxSize();

            return $size === null ? [] : "max:{$size}";
        });

        return $this;
    }

    public function minSize(int | Closure | null $size): static
    {
        $this->minSize = $size;

        $this->rule(static function (BaseFileUpload $component): string | array {
            $size = $component->getMinSize();

            return $size === null ? [] : "min:{$size}";
        });

        return $this;
    }

    public function maxParallelUploads(int | Closure | null $count): static
    {
        $this->maxParallelUploads = $count;

        return $this;
    }

    public function maxFiles(int | Closure | null $count): static
    {
        $this->maxFiles = $count;

        return $this;
    }

    public function minFiles(int | Closure | null $count): static
    {
        $this->minFiles = $count;

        return $this;
    }

    public function multiple(bool | Closure $condition = true): static
    {
        $this->isMultiple = $condition;

        return $this;
    }

    public function storeFiles(bool | Closure $condition = true): static
    {
        $this->shouldStoreFiles = $condition;

        return $this;
    }

    public function preventFilePathTampering(bool | Closure $condition = true, ?Closure $allowFilePathUsing = null): static
    {
        $this->shouldPreventFilePathTampering = $condition;
        $this->allowFilePathUsing = $allowFilePathUsing;

        return $this;
    }

    /**
     * @deprecated Use `storeFiles()` instead.
     */
    public function storeFile(bool | Closure $condition = true): static
    {
        $this->storeFiles($condition);

        return $this;
    }

    public function visibility(string | Closure | null $visibility): static
    {
        // Security: Default visibility is `private` (except on the `public`
        // disk). Always use `acceptedFileTypes()` and `maxSize()` for
        // server-side validation regardless of visibility setting.

        $this->visibility = $visibility;

        return $this;
    }

    public function deleteUploadedFileUsing(?Closure $callback): static
    {
        $this->deleteUploadedFileUsing = $callback;

        return $this;
    }

    public function getUploadedFileUsing(?Closure $callback): static
    {
        $this->getUploadedFileUsing = $callback;

        return $this;
    }

    public function getOpenableFileUrlUsing(?Closure $callback): static
    {
        $this->getOpenableFileUrlUsing = $callback;

        return $this;
    }

    public function getDownloadableFileUrlUsing(?Closure $callback): static
    {
        $this->getDownloadableFileUrlUsing = $callback;

        return $this;
    }

    public function reorderUploadedFilesUsing(?Closure $callback): static
    {
        $this->reorderUploadedFilesUsing = $callback;

        return $this;
    }

    public function saveUploadedFileUsing(?Closure $callback): static
    {
        $this->saveUploadedFileUsing = $callback;

        return $this;
    }

    public function isDeletable(): bool
    {
        return (bool) $this->evaluate($this->isDeletable);
    }

    public function isDownloadable(): bool
    {
        return (bool) $this->evaluate($this->isDownloadable);
    }

    public function isOpenable(): bool
    {
        return (bool) $this->evaluate($this->isOpenable);
    }

    public function isPasteable(): bool
    {
        return (bool) $this->evaluate($this->isPasteable);
    }

    public function isPreviewable(): bool
    {
        return (bool) $this->evaluate($this->isPreviewable);
    }

    public function isReorderable(): bool
    {
        return (bool) $this->evaluate($this->isReorderable);
    }

    /**
     * @return array<string> | null
     */
    public function getAcceptedFileTypes(): ?array
    {
        $types = $this->evaluate($this->acceptedFileTypes);

        if ($types instanceof Arrayable) {
            $types = $types->toArray();
        }

        return $types;
    }

    public function getDirectory(): ?string
    {
        return $this->evaluate($this->directory);
    }

    public function getDisk(): Filesystem
    {
        return $this->cachedDisk ??= Storage::disk($this->getDiskName());
    }

    public function getDiskName(): string
    {
        $name = $this->evaluate($this->diskName);

        if (filled($name)) {
            return $name;
        }

        $defaultName = config('filament.default_filesystem_disk');

        if (
            ($defaultName === 'public')
            && ($this->getCustomVisibility() === 'private')
        ) {
            return 'local';
        }

        return $defaultName;
    }

    public function getMaxFiles(): ?int
    {
        return $this->evaluate($this->maxFiles);
    }

    public function getMinFiles(): ?int
    {
        return $this->evaluate($this->minFiles);
    }

    public function getMaxSize(): ?int
    {
        return $this->evaluate($this->maxSize);
    }

    public function getMinSize(): ?int
    {
        return $this->evaluate($this->minSize);
    }

    public function getMaxParallelUploads(): ?int
    {
        return $this->evaluate($this->maxParallelUploads);
    }

    public function getVisibility(): string
    {
        $visibility = $this->getCustomVisibility();

        if (filled($visibility)) {
            return $visibility;
        }

        return ($this->getDiskName() === 'public') ? 'public' : 'private';
    }

    public function getCustomVisibility(): ?string
    {
        return $this->evaluate($this->visibility);
    }

    public function shouldPreserveFilenames(): bool
    {
        return (bool) $this->evaluate($this->shouldPreserveFilenames);
    }

    public function shouldPreventFileOverwriting(): bool
    {
        return (bool) $this->evaluate($this->shouldPreventFileOverwriting);
    }

    public function shouldMoveFiles(): bool
    {
        return (bool) $this->evaluate($this->shouldMoveFiles);
    }

    public function shouldMoveFilesToRecordDirectory(): bool
    {
        return (bool) $this->evaluate($this->shouldMoveFilesToRecordDirectory);
    }

    public function shouldFetchFileInformation(): bool
    {
        return (bool) $this->evaluate($this->shouldFetchFileInformation);
    }

    public function shouldStoreFiles(): bool
    {
        return (bool) $this->evaluate($this->shouldStoreFiles);
    }

    public function shouldPreventFilePathTampering(): bool
    {
        return (bool) $this->evaluate($this->shouldPreventFilePathTampering);
    }

    public function getFileNamesStatePath(bool $isAbsolute = true): ?string
    {
        $statePath = $this->evaluate($this->fileNamesStatePath);

        if (! $isAbsolute) {
            return $statePath;
        }

        if (! $statePath) {
            return null;
        }

        return $this->resolveRelativeStatePath($statePath);
    }

    /**
     * @return array<mixed>
     */
    public function getValidationRules(): array
    {
        $rules = [
            $this->getRequiredValidationRule(),
            'array',
        ];

        if (filled($count = $this->getMaxFiles())) {
            $rules[] = "max:{$count}";
        }

        if (filled($count = $this->getMinFiles())) {
            $rules[] = "min:{$count}";
        }

        $arrayRules = [];
        $fileRules = [];

        foreach (parent::getValidationRules() as $rule) {
            if ($this->isArrayValidationRule($rule)) {
                $arrayRules[] = $rule;
            } else {
                $fileRules[] = $rule;
            }
        }

        $rules = [
            ...$rules,
            ...$arrayRules,
        ];

        if ($this->shouldPreventFilePathTampering()) {
            $rules[] = function (string $attribute, mixed $value, Closure $fail): void {
                $originalPaths = $this->getOriginalFilePaths();

                foreach (Arr::wrap($value) as $file) {
                    if ($file instanceof TemporaryUploadedFile) {
                        continue;
                    }

                    // Any value that is not a temporary upload is saved as an existing file
                    // path, and a non-string value, such as a JSON number, would be converted
                    // into one. Only allowed string paths are accepted.
                    if (is_string($file) && $this->isFilePathAuthorized($file, $originalPaths)) {
                        continue;
                    }

                    $fail(__($this->getValidationMessages()['tampered'] ?? 'filament-forms::validation.tampered_file_path', ['attribute' => $this->getValidationAttribute()]));

                    return;
                }
            };
        }

        $rules[] = function (string $attribute, array $value, Closure $fail) use ($fileRules): void {
            $files = array_filter($value, fn (TemporaryUploadedFile | string $file): bool => $file instanceof TemporaryUploadedFile);

            $name = Str::afterLast($this->getName(), '.');

            $validationMessages = $this->getValidationMessages();

            $validator = Validator::make(
                [$name => $files],
                ["{$name}.*" => ['file', ...$fileRules]],
                $validationMessages !== [] ? ["{$name}.*" => $validationMessages] : [],
                ["{$name}.*" => $this->getValidationAttribute()],
            );

            if (! $validator->fails()) {
                return;
            }

            $fail($validator->errors()->first());
        };

        return $rules;
    }

    protected function isArrayValidationRule(mixed $rule): bool
    {
        if (! is_string($rule)) {
            return false;
        }

        $ruleName = strtolower(explode(':', $rule)[0]);

        return in_array($ruleName, static::ARRAY_VALIDATION_RULES, strict: true);
    }

    #[Exposed]
    #[Renderless]
    public function deleteUploadedFile(string $fileKey): static
    {
        $file = $this->removeUploadedFile($fileKey);

        if (blank($file)) {
            return $this;
        }

        $callback = $this->deleteUploadedFileUsing;

        if (! $callback instanceof Closure) {
            return $this;
        }

        $this->evaluate($callback, [
            'file' => $file,
        ]);

        return $this;
    }

    #[Exposed]
    #[Renderless]
    public function removeUploadedFile(string $fileKey): string | TemporaryUploadedFile | null
    {
        if ($this->isDisabled()) {
            return null;
        }

        if (! $this->isDeletable()) {
            return null;
        }

        $files = $this->getRawState();
        $file = $files[$fileKey] ?? null;

        if (! $file) {
            return null;
        }

        // When `preventFilePathTampering()` is enabled, any value that is not a temporary
        // upload must be a string path from the record (or approved by `allowFilePathUsing`).
        // Other values are not passed to the `deleteUploadedFileUsing` callback or removed
        // from state.
        if (
            (! $file instanceof TemporaryUploadedFile) &&
            $this->shouldPreventFilePathTampering() &&
            ((! is_string($file)) || (! $this->isFilePathAuthorized($file)))
        ) {
            return null;
        }

        if (is_string($file)) {
            $this->removeStoredFileName($file);
        } elseif ($file instanceof TemporaryUploadedFile) {
            $file->delete();
        }

        unset($files[$fileKey]);

        $this->rawState($files);
        $this->callAfterStateUpdated();

        return $file;
    }

    public function removeStoredFileName(string $file): void
    {
        $statePath = $this->getFileNamesStatePath(isAbsolute: false);

        if (blank($statePath)) {
            return;
        }

        $set = $this->makeSetUtility();

        if (! $this->isMultiple()) {
            $set($statePath, null);

            return;
        }

        $get = $this->makeGetUtility();

        $fileNames = $get($statePath) ?? [];

        if (array_key_exists($file, $fileNames)) {
            unset($fileNames[$file]);
        }

        $set($statePath, $fileNames);
    }

    /**
     * @param  array<array-key>  $fileKeys
     */
    #[Exposed]
    #[Renderless]
    public function reorderUploadedFiles(array $fileKeys): void
    {
        if ($this->isDisabled()) {
            return;
        }

        if (! $this->isReorderable()) {
            return;
        }

        $fileKeys = array_flip($fileKeys);

        $rawState = collect($this->getRawState())
            ->sortBy(static fn ($file, $fileKey) => $fileKeys[$fileKey] ?? null) // $fileKey may not be present in $fileKeys if it was added to the state during the reorder call
            ->all();

        $this->rawState($rawState);
        $this->callAfterStateUpdated();
    }

    /**
     * @return array<array{name: string, size: int, type: string, url: string, openableUrl?: string, downloadableUrl?: string} | null> | null
     */
    #[Exposed]
    #[Renderless]
    public function getUploadedFiles(): ?array
    {
        $urls = [];

        $shouldCheckAuthorization = $this->shouldPreventFilePathTampering();
        $originalPaths = $shouldCheckAuthorization ? $this->getOriginalFilePaths() : [];
        $callback = $this->getUploadedFileUsing;
        $storedFileNames = $this->getStoredFileNames();
        $openableFileUrlCallback = $this->isOpenable() ? $this->getOpenableFileUrlUsing : null;
        $downloadableFileUrlCallback = $this->isDownloadable() ? $this->getDownloadableFileUrlUsing : null;

        foreach ($this->getRawState() ?? [] as $fileKey => $file) {
            if ($file instanceof TemporaryUploadedFile) {
                $urls[$fileKey] = null;

                continue;
            }

            if ($shouldCheckAuthorization && ((! is_string($file)) || (! $this->isFilePathAuthorized($file, $originalPaths)))) {
                $urls[$fileKey] = null;

                continue;
            }

            if (! $callback instanceof Closure) {
                $urls[$fileKey] = null;

                continue;
            }

            $urls[$fileKey] = $this->evaluate($callback, [
                'file' => $file,
                'storedFileNames' => $storedFileNames,
            ]) ?: null;

            if ($urls[$fileKey] === null) {
                continue;
            }

            if (array_key_exists('url', $urls[$fileKey])) {
                $urls[$fileKey]['url'] = Str::sanitizeUrl($urls[$fileKey]['url']);
            }

            if ($openableFileUrlCallback instanceof Closure) {
                $openableUrl = Str::sanitizeUrl($this->evaluate($openableFileUrlCallback, [
                    'file' => $file,
                    'storedFileNames' => $storedFileNames,
                ]));

                if ($openableUrl !== null) {
                    $urls[$fileKey]['openableUrl'] = $openableUrl;
                }
            }

            if ($downloadableFileUrlCallback instanceof Closure) {
                $downloadableUrl = Str::sanitizeUrl($this->evaluate($downloadableFileUrlCallback, [
                    'file' => $file,
                    'storedFileNames' => $storedFileNames,
                ]));

                if ($downloadableUrl !== null) {
                    $urls[$fileKey]['downloadableUrl'] = $downloadableUrl;
                }
            }
        }

        return $urls;
    }

    public function saveUploadedFiles(): void
    {
        if (blank($this->getRawState())) {
            $this->rawState([]);

            return;
        }

        if (! $this->shouldStoreFiles()) {
            return;
        }

        $rawState = array_filter(array_map(function (TemporaryUploadedFile | string $file) {
            // String values represent paths to files that already exist on the disk, and
            // are passed through unchanged. Like any Livewire form field value, this
            // string is client-controllable, so applications that serve files from
            // per-user or otherwise restricted locations must authorize the submitted
            // path at the application level. See the "Authorizing existing file paths"
            // section of the file upload documentation.
            if (! $file instanceof TemporaryUploadedFile) {
                return $file;
            }

            $callback = $this->saveUploadedFileUsing;

            if (! $callback instanceof Closure) {
                $file->delete();

                return $file;
            }

            $storedFile = $this->evaluate($callback, [
                'file' => $file,
            ]);

            if ($storedFile === null) {
                return null;
            }

            $this->storeFileName($storedFile, $file->getClientOriginalName());

            if ($this->shouldMoveFilesToRecordDirectory() && (! $this->getRecord() instanceof Model)) {
                $this->filesStoredWithoutRecord[] = $storedFile;
            }

            $file->delete();

            return $storedFile;
        }, Arr::wrap($this->getRawState())));

        if ($this->isReorderable() && ($callback = $this->reorderUploadedFilesUsing)) {
            $rawState = $this->evaluate($callback, [
                'rawState' => $rawState,
                // The `state` injection is deprecated, as this value is raw state that
                // has not been processed by state casts. It must remain uncast, since
                // the callback's return value is written straight back to raw state.
                'state' => $rawState,
            ]);
        }

        $this->rawState($rawState);
        $this->callAfterStateUpdated();
    }

    /**
     * Files uploaded before the record existed (on a create page) were stored in the directory
     * resolved without a record. Once the record is saved, move them to the directory resolved
     * with it, and point the record's attribute to the new paths. If a file cannot be moved or
     * a model event cancels the save, the files are moved back and the record keeps its paths.
     */
    public function moveFilesStoredWithoutRecordToRecordDirectory(): void
    {
        $files = array_unique($this->filesStoredWithoutRecord);
        $this->filesStoredWithoutRecord = [];

        $record = $this->getRecord();

        if (blank($files) || (! $record instanceof Model) || (! $record->wasRecentlyCreated)) {
            return;
        }

        $attribute = $this->getStatePath();

        if (filled($modelStatePath = $this->getModelRootContainer()->getStatePath())) {
            $attribute = (string) str($attribute)->after("{$modelStatePath}.");
        }

        // Only attributes stored directly on the record can be updated, not
        // nested state such as a JSON repeater item. Those keep their paths.
        if (str_contains($attribute, '.') || (! array_key_exists($attribute, $record->getAttributes()))) {
            return;
        }

        $value = $record->getAttribute($attribute);

        if ($value instanceof Arrayable) {
            $value = $value->toArray();
        }

        // Files that the attribute does not reference, such as when its value was changed before
        // the record was created, are left where they are, so that no reference breaks.
        if ((! is_string($value)) && (! is_array($value))) {
            return;
        }

        $files = array_intersect($files, Arr::wrap($value));

        if (blank($files)) {
            return;
        }

        $fileNamesAttribute = $this->getFileNamesStatePath(isAbsolute: false);
        $originalAttributes = Arr::only($record->getAttributes(), array_filter([$attribute, $fileNamesAttribute]));

        $storage = $this->getDisk();
        $directory = $this->getDirectory() ?? '';

        /** @var array<string, string> $movedFiles */
        $movedFiles = [];

        $restore = static function () use (&$movedFiles, $originalAttributes, $record, $storage): void {
            foreach ($movedFiles as $file => $newPath) {
                rescue(static fn () => $storage->move($newPath, $file), report: false);
            }

            $record->setRawAttributes([...$record->getAttributes(), ...$originalAttributes]);
        };

        foreach ($files as $file) {
            $newPath = app(FilesystemPathResolver::class)->resolveWithinDirectory($directory, basename($file));

            if ($newPath === $file) {
                continue;
            }

            if ($this->shouldPreventFileOverwriting()) {
                $newPath = $this->getAvailableFilePath($newPath);
            }

            // Moving is not essential to saving the record, so a failure does not stop it.
            if (! rescue(static fn (): bool => $storage->move($file, $newPath), false)) {
                $restore();

                return;
            }

            $movedFiles[$file] = $newPath;
        }

        if (blank($movedFiles)) {
            return;
        }

        $replacePath = static fn (mixed $path): mixed => is_string($path) ? ($movedFiles[$path] ?? $path) : $path;

        $record->setAttribute($attribute, is_array($value) ? array_map($replacePath, $value) : $replacePath($value));

        if (
            filled($fileNamesAttribute) &&
            array_key_exists($fileNamesAttribute, $record->getAttributes()) &&
            is_array($fileNames = $record->getAttribute($fileNamesAttribute))
        ) {
            $record->setAttribute($fileNamesAttribute, collect($fileNames)
                ->mapWithKeys(static fn (mixed $name, string | int $path): array => [$replacePath($path) => $name])
                ->all());
        }

        try {
            $isSaved = $record->save();
        } catch (Throwable $exception) {
            $restore();

            throw $exception;
        }

        // A model event, such as an `updating` observer returning `false`, can cancel the save.
        if (! $isSaved) {
            $restore();

            return;
        }

        $this->rawState(array_map($replacePath, Arr::wrap($this->getRawState())));
    }

    /**
     * @param  array<string> | null  $originalPaths
     */
    public function isFilePathAuthorized(string $file, ?array $originalPaths = null): bool
    {
        if (in_array($file, $originalPaths ?? $this->getOriginalFilePaths(), strict: true)) {
            return true;
        }

        if ($this->allowFilePathUsing instanceof Closure) {
            return (bool) $this->evaluate($this->allowFilePathUsing, [
                'file' => $file,
            ]);
        }

        return false;
    }

    /**
     * @return array<string>
     */
    public function getOriginalFilePaths(): array
    {
        $record = $this->getRecord();

        if (! $record instanceof Model) {
            return [];
        }

        $statePath = $this->getStatePath();

        if (filled($modelStatePath = $this->getModelRootContainer()->getStatePath())) {
            $statePath = (string) str($statePath)->after("{$modelStatePath}.");
        }

        $attribute = explode('.', $statePath)[0];
        $originalState = [
            $attribute => str_contains($statePath, '.')
                ? $record->getOriginal($attribute)
                : $record->getOriginal($attribute, $record->hasAttribute($attribute) ? $record->getAttribute($attribute) : null),
        ];

        return array_values(array_filter(
            Arr::wrap(Arr::get($originalState, $statePath)),
            static fn (mixed $path): bool => is_string($path) && filled($path),
        ));
    }

    public function storeFileName(string $file, string $fileName): void
    {
        $statePath = $this->getFileNamesStatePath(isAbsolute: false);

        if (blank($statePath)) {
            return;
        }

        $set = $this->makeSetUtility();

        if (! $this->isMultiple()) {
            $set($statePath, $fileName);

            return;
        }

        $get = $this->makeGetUtility();

        $fileNames = $get($statePath) ?? [];
        $fileNames[$file] = $fileName;

        $set($statePath, $fileNames);
    }

    /**
     * @return string | array<string, string> | null
     */
    public function getStoredFileNames(): string | array | null
    {
        $rawState = null;
        $statePath = $this->getFileNamesStatePath(isAbsolute: false);

        if (filled($statePath)) {
            $rawState = $this->makeGetUtility()($statePath);
        }

        if (blank($rawState) && $this->isMultiple()) {
            return [];
        }

        return $rawState;
    }

    /**
     * Only keeps the stored file names of files in the field, so names can't be submitted for other files.
     *
     * @param  array<mixed>  $files
     * @return string | array<string, string> | null
     */
    protected function getStoredFileNamesOfFiles(array $files): string | array | null
    {
        $storedFileNames = $this->getStoredFileNames();
        $files = array_filter($files, static fn (mixed $file): bool => is_string($file) && filled($file));

        if (! $this->isMultiple()) {
            return filled($files) ? $storedFileNames : null;
        }

        if (! is_array($storedFileNames)) {
            return [];
        }

        return array_intersect_key($storedFileNames, array_flip($files));
    }

    public function isMultiple(): bool
    {
        return (bool) $this->evaluate($this->isMultiple);
    }

    public function getUploadedFileNameForStorageUsing(?Closure $callback): static
    {
        // Security: Custom storage filenames carry the same risk as
        // `preserveFilenames()` — user-controlled names on local
        // or public disks can enable PHP execution.

        $this->getUploadedFileNameForStorageUsing = $callback;

        return $this;
    }

    public function getUploadedFileNameForStorage(TemporaryUploadedFile $file): string
    {
        return $this->evaluate($this->getUploadedFileNameForStorageUsing, [
            'file' => $file,
        ]);
    }

    /**
     * Returns the path unchanged if no file exists there, otherwise the first
     * free path with a numeric suffix (`image.png` becomes `image-1.png`).
     */
    public function getAvailableFilePath(string $path): string
    {
        $storage = $this->getDisk();

        if (! $storage->exists($path)) {
            return $path;
        }

        $directory = pathinfo($path, PATHINFO_DIRNAME);
        $directory = in_array($directory, ['', '.'], true) ? '' : "{$directory}/";
        $name = pathinfo($path, PATHINFO_FILENAME);
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $extension = filled($extension) ? ".{$extension}" : '';

        $suffix = 1;

        do {
            $availablePath = "{$directory}{$name}-{$suffix}{$extension}";
            $suffix++;
        } while ($storage->exists($availablePath));

        return $availablePath;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function dehydrateState(array &$state, bool $isDehydrated = true): void
    {
        $isDehydrated = $isDehydrated && $this->isDehydrated();

        parent::dehydrateState($state, $isDehydrated);

        if ((! $isDehydrated) && ($fileNamesStatePath = $this->getFileNamesStatePath())) {
            $this->forgetState($state, $fileNamesStatePath);
        }
    }

    /**
     * @return array<string, string>
     */
    public function getStateToDehydrate(mixed $state): array
    {
        $files = Arr::wrap($state);

        $state = parent::getStateToDehydrate($state);

        if ($fileNamesStatePath = $this->getFileNamesStatePath()) {
            $state = [
                ...$state,
                $fileNamesStatePath => $this->getStoredFileNamesOfFiles($files),
            ];
        }

        return $state;
    }

    /**
     * @param  array<string, array<mixed>>  $rules
     */
    public function dehydrateValidationRules(array &$rules): void
    {
        parent::dehydrateValidationRules($rules);

        if ($fileNamesStatePath = $this->getFileNamesStatePath()) {
            $rules[$fileNamesStatePath] = ['nullable'];
        }
    }

    /**
     * @param  string | array<string> | Closure | null  $ratio
     */
    public function imageAspectRatio(string | array | Closure | null $ratio): static
    {
        $this->imageAspectRatio = $ratio;

        $this->rule(static function (BaseFileUpload $component): Closure {
            /** @var array<string> $ratios */
            $ratios = Arr::wrap($component->getImageAspectRatio());

            return static function (string $attribute, mixed $value, Closure $fail) use ($component, $ratios): void {
                if (blank($value)) {
                    return;
                }

                foreach ($ratios as $ratio) {
                    $ratio = $component->calculateAspectRatio($ratio);

                    if ($ratio === null) {
                        continue;
                    }

                    if (Validator::make(
                        ['file' => $value],
                        ['file' => Rule::dimensions()->ratio($ratio)],
                    )->passes()) {
                        return;
                    }
                }

                $fail('validation.dimensions')->translate();
            };
        }, static function (BaseFileUpload $component): bool {
            return filled($component->getImageAspectRatio());
        });

        return $this;
    }

    /**
     * @return string | array<string> | null
     */
    public function getImageAspectRatio(): string | array | null
    {
        $ratio = $this->evaluate($this->imageAspectRatio);

        if (is_array($ratio)) {
            return array_filter(array_map(
                $this->normalizeAspectRatio(...),
                $ratio,
            ));
        }

        return $this->normalizeAspectRatio($ratio);
    }

    protected function calculateAspectRatio(?string $ratio): ?float
    {
        if ($ratio === null) {
            return null;
        }

        $parts = explode(':', $ratio);

        if (count($parts) !== 2) {
            return null;
        }

        [$numerator, $denominator] = $parts;

        if (! is_numeric($numerator) || ! is_numeric($denominator) || ((float) $denominator === 0.0)) {
            return null;
        }

        return (float) $numerator / (float) $denominator;
    }

    protected function normalizeAspectRatio(?string $ratio): ?string
    {
        if (blank($ratio)) {
            return null;
        }

        if (str_contains($ratio, ':')) {
            return $ratio;
        }

        if (str_contains($ratio, '/')) {
            return str_replace('/', ':', $ratio);
        }

        if (is_numeric($ratio)) {
            return "{$ratio}:1";
        }

        return null;
    }

    public function getDefaultStateCasts(): array
    {
        return [
            ...parent::getDefaultStateCasts(),
            app(FileUploadStateCast::class, ['isMultiple' => $this->isMultiple()]),
        ];
    }
}
