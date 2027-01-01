<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Support\Concerns\HasMediaFilter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use League\Flysystem\UnableToCheckFileExistence;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\FileAdder;
use Spatie\MediaLibrary\MediaCollections\MediaCollection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

class SpatieMediaLibraryFileUpload extends FileUpload
{
    use HasMediaFilter;

    protected string | Closure | null $collection = null;

    protected string | Closure | null $conversion = null;

    protected string | Closure | null $conversionsDiskName = null;

    protected bool | Closure $hasResponsiveImages = false;

    protected string | Closure | null $mediaName = null;

    /**
     * @var array<string, mixed> | Closure | null
     */
    protected array | Closure | null $customHeaders = null;

    /**
     * @var array<string, mixed> | Closure | null
     */
    protected array | Closure | null $customProperties = null;

    /**
     * @var array<string, array<string, string>> | Closure | null
     */
    protected array | Closure | null $manipulations = null;

    /**
     * @var array<string, mixed> | Closure | null
     */
    protected array | Closure | null $properties = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->preventFilePathTampering(false);

        $this->loadStateFromRelationshipsUsing(static function (SpatieMediaLibraryFileUpload $component, HasMedia $record): void {
            /** @var Model&HasMedia $record */
            $record->load('media');

            $media = $component->getScopedMedia()
                ->when(
                    ! $component->isMultiple(),
                    fn (Collection $media): Collection => $media->take(1),
                )
                ->mapWithKeys(function (Media $media): array {
                    $uuid = $media->getAttributeValue('uuid');

                    return [$uuid => $uuid];
                })
                ->toArray();

            $component->rawState($media);
        });

        $this->afterStateHydrated(null);

        $this->beforeStateDehydrated(null);

        $this->dehydrated(false);

        $this->getUploadedFileUsing(static function (SpatieMediaLibraryFileUpload $component, string $file): ?array {
            /** @var ?Media $media */
            $media = $component->getScopedMedia()->first(static fn (Media $media): bool => strtolower($media->uuid) === strtolower($file));

            if (! $media) {
                return null;
            }

            $url = null;

            if ($component->getVisibility() === 'private') {
                $conversion = $component->getConversion();

                try {
                    $url = $media->getTemporaryUrl(
                        now()->addMinutes(config('filament.temporary_file_url_expiry_minutes', 30))->endOfHour(),
                        (filled($conversion) && $media->hasGeneratedConversion($conversion)) ? $conversion : '',
                    );
                } catch (Throwable) {
                    // This driver does not support creating temporary URLs.
                }
            }

            if ($component->getConversion() && $media->hasGeneratedConversion($component->getConversion())) {
                $url ??= $media->getUrl($component->getConversion());
            }

            $url ??= $media->getUrl();

            return [
                'name' => $media->getAttributeValue('name') ?? $media->getAttributeValue('file_name'),
                'size' => $media->getAttributeValue('size'),
                'type' => $media->getAttributeValue('mime_type'),
                'url' => Str::sanitizeUrl($url),
            ];
        });

        $this->saveRelationshipsUsing(static function (SpatieMediaLibraryFileUpload $component): void {
            if ($component->isDisabled()) {
                // A disabled field can't receive new uploads, so only files that already exist are kept.
                $component->rawState(array_filter(
                    Arr::wrap($component->getRawState()),
                    static fn (mixed $file): bool => is_string($file) && filled($file),
                ));
            }

            $component->deleteAbandonedFiles();
            $component->saveUploadedFiles();
        });

        $this->saveUploadedFileUsing(static function (SpatieMediaLibraryFileUpload $component, TemporaryUploadedFile $file, ?Model $record): ?string {
            if (! method_exists($record, 'addMediaFromString')) {
                return $file;
            }

            try {
                if (! $file->exists()) {
                    return null;
                }
            } catch (UnableToCheckFileExistence) {
                return null;
            }

            /** @var FileAdder $mediaAdder */
            $mediaAdder = $record->addMediaFromString($file->get());

            $filename = $component->getUploadedFileNameForStorage($file);

            $media = $mediaAdder
                ->addCustomHeaders([...['ContentType' => $file->getMimeType()], ...$component->getCustomHeaders()])
                ->usingFileName($filename)
                ->usingName($component->getMediaName($file) ?? pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME))
                ->storingConversionsOnDisk($component->getConversionsDiskName() ?? '')
                ->withCustomProperties($component->getCustomProperties($file))
                ->withManipulations($component->getManipulations())
                ->withResponsiveImagesIf($component->hasResponsiveImages())
                ->withProperties($component->getProperties())
                ->toMediaCollection($component->getCollection() ?? 'default', $component->getDiskName());

            return $media->getAttributeValue('uuid');
        });

        $this->reorderUploadedFilesUsing(static function (SpatieMediaLibraryFileUpload $component, ?Model $record, array $rawState): array {
            // New uploads have been replaced with the UUID of their stored media,
            // but they keep the key that was generated when they were uploaded.
            $uuids = array_map(strtolower(...), array_filter($rawState, is_string(...)));

            // The loaded relationship does not contain the media of new uploads.
            $record?->load('media');

            $recordMediaUuids = $component->getScopedMedia()
                ->pluck('uuid')
                ->mapWithKeys(static fn (string $uuid): array => [strtolower($uuid) => $uuid])
                ->all();

            $uuids = array_values(array_filter(
                $uuids,
                static fn (string $uuid): bool => array_key_exists($uuid, $recordMediaUuids),
            ));

            if ($uuids === []) {
                return $rawState;
            }

            $mediaClass = ($record instanceof Model && method_exists($record, 'getMediaModel')) ? $record->getMediaModel() : null;
            $mediaClass ??= config('media-library.media_model', Media::class);

            $mappedIds = array_change_key_case($mediaClass::query()
                ->whereIn('uuid', array_map(static fn (string $uuid): string => $recordMediaUuids[$uuid], $uuids))
                ->pluck(app($mediaClass)->getKeyName(), 'uuid')
                ->all());
            $orderedIds = [];

            foreach (array_unique($uuids) as $uuid) {
                if (array_key_exists($uuid, $mappedIds)) {
                    $orderedIds[] = $mappedIds[$uuid];
                }
            }

            $mediaClass::setNewOrder($orderedIds);

            return $rawState;
        });
    }

    public function collection(string | Closure | null $collection): static
    {
        $this->collection = $collection;

        return $this;
    }

    public function conversion(string | Closure | null $conversion): static
    {
        $this->conversion = $conversion;

        return $this;
    }

    public function conversionsDisk(string | Closure | null $disk): static
    {
        $this->conversionsDiskName = $disk;

        return $this;
    }

    /**
     * @param  array<string, mixed> | Closure | null  $headers
     */
    public function customHeaders(array | Closure | null $headers): static
    {
        $this->customHeaders = $headers;

        return $this;
    }

    /**
     * @param  array<string, mixed> | Closure | null  $properties
     */
    public function customProperties(array | Closure | null $properties): static
    {
        $this->customProperties = $properties;

        return $this;
    }

    /**
     * @param  array<string, array<string, string>> | Closure | null  $manipulations
     */
    public function manipulations(array | Closure | null $manipulations): static
    {
        $this->manipulations = $manipulations;

        return $this;
    }

    /**
     * @param  array<string, mixed> | Closure | null  $properties
     */
    public function properties(array | Closure | null $properties): static
    {
        $this->properties = $properties;

        return $this;
    }

    public function responsiveImages(bool | Closure $condition = true): static
    {
        $this->hasResponsiveImages = $condition;

        return $this;
    }

    /**
     * @return array<mixed>
     */
    public function getValidationRules(): array
    {
        $rules = parent::getValidationRules();

        if (blank($maxFiles = $this->getMaxFiles())) {
            return $rules;
        }

        $rules[] = function (string $attribute, mixed $value, Closure $fail) use ($maxFiles): void {
            if (! is_array($value)) {
                return;
            }

            // Count the files that saving will store: every new upload, whatever its key, and
            // the existing media that is kept, which is all of it when files cannot be deleted.
            $keyLookup = array_fill_keys(array_map(static fn (int | string $key): string => strtolower((string) $key), array_keys($value)), true);
            $keptMediaCount = $this->getScopedMedia()
                ->filter(fn (Media $media): bool => (! $this->isDeletable()) || isset($keyLookup[strtolower($media->uuid)]))
                ->count();
            $newFilesCount = count(array_filter($value, static fn (mixed $file): bool => $file instanceof TemporaryUploadedFile));

            if (($keptMediaCount + $newFilesCount) <= $maxFiles) {
                return;
            }

            $fail(__($this->getValidationMessages()['max'] ?? 'validation.max.array', [
                'attribute' => $this->getValidationAttribute(),
                'max' => $maxFiles,
            ]));
        };

        return $rules;
    }

    public function deleteAbandonedFiles(): void
    {
        if (! $this->isDeletable()) {
            return;
        }

        $uuidLookup = array_fill_keys(array_map(strtolower(...), array_keys($this->getRawState() ?? [])), true);

        $this->getScopedMedia()
            ->reject(static fn (Media $media): bool => isset($uuidLookup[strtolower($media->uuid)]))
            ->each(fn (Media $media) => $media->delete());
    }

    /**
     * @return Collection<int, Media>
     */
    protected function getScopedMedia(): Collection
    {
        /** @var (Model&HasMedia) | null $record */
        $record = $this->getRecord();

        if (! $record) {
            return collect();
        }

        return $record->getMedia($this->getCollection() ?? 'default')
            ->when($this->hasMediaFilter(), fn (Collection $media): Collection => $this->filterMedia($media));
    }

    public function getDiskName(): string
    {
        $name = $this->evaluate($this->diskName);

        if (filled($name)) {
            return $name;
        }

        /** @var Model&HasMedia $model */
        $model = $this->getModelInstance();

        $collection = $this->getCollection() ?? 'default';

        $diskNameFromRegisteredConversions = $model
            ->getRegisteredMediaCollections() /** @phpstan-ignore method.notFound */
            ->filter(fn (MediaCollection $mediaCollection): bool => $mediaCollection->name === $collection)
            ->first()
            ?->diskName;

        if (
            ($diskNameFromRegisteredConversions === 'public')
            && ($this->getCustomVisibility() === 'private')
        ) {
            return 'local';
        }

        if (filled($diskNameFromRegisteredConversions)) {
            return $diskNameFromRegisteredConversions;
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

    public function getCollection(): ?string
    {
        return $this->evaluate($this->collection);
    }

    public function getConversion(): ?string
    {
        return $this->evaluate($this->conversion);
    }

    /**
     * @deprecated Use `getConversionsDiskName()` instead.
     */
    public function getConversionsDisk(): ?string
    {
        return $this->getConversionsDiskName();
    }

    public function getConversionsDiskName(): ?string
    {
        return $this->evaluate($this->conversionsDiskName);
    }

    /**
     * @return array<string, mixed>
     */
    public function getCustomHeaders(): array
    {
        return $this->evaluate($this->customHeaders) ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getCustomProperties(TemporaryUploadedFile $file): array
    {
        return $this->evaluate($this->customProperties, [
            'file' => $file,
        ]) ?? [];
    }

    /**
     * @return array<string, array<string, string>>
     */
    public function getManipulations(): array
    {
        return $this->evaluate($this->manipulations) ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getProperties(): array
    {
        return $this->evaluate($this->properties) ?? [];
    }

    public function hasResponsiveImages(): bool
    {
        return (bool) $this->evaluate($this->hasResponsiveImages);
    }

    public function mediaName(string | Closure | null $name): static
    {
        $this->mediaName = $name;

        return $this;
    }

    public function getMediaName(TemporaryUploadedFile $file): ?string
    {
        return $this->evaluate($this->mediaName, [
            'file' => $file,
        ]);
    }
}
