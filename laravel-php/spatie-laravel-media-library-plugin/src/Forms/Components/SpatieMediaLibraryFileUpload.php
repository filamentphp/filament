<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Localization;
use Filament\SpatieLaravelMediaLibraryPlugin\CollectionSizeLimit;
use Filament\SpatieLaravelMediaLibraryPlugin\Concerns\HasMediaFilter;
use Filament\SpatieLaravelMediaLibraryPlugin\MediaUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Uploads files to a record's Spatie media collection. The field's state holds the UUIDs of the record's media, and
 * saving the record adds new uploads, deletes removed media once the save commits and keeps the upload order.
 */
class SpatieMediaLibraryFileUpload extends FileUpload
{
    use HasMediaFilter;

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $collection = null;

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $conversion = null;

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $mediaDiskName = null;

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $conversionsDiskName = null;

    protected bool | Closure $hasResponsiveImages = false;

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $mediaName = null;

    /** @var array<string, mixed> | Closure(mixed ...): ?array<string, mixed> | null */
    protected array | Closure | null $customHeaders = null;

    /** @var array<string, mixed> | Closure(mixed ...): ?array<string, mixed> | null */
    protected array | Closure | null $customProperties = null;

    /** @var array<string, array<string, list<mixed>>> | Closure(mixed ...): ?array<string, array<string, list<mixed>>> | null */
    protected array | Closure | null $manipulations = null;

    /** @var array<string, mixed> | Closure(mixed ...): ?array<string, mixed> | null */
    protected array | Closure | null $properties = null;

    public function __construct(string $name)
    {
        parent::__construct($name);

        // New uploads are stored in the media library when the record saves, not as paths.
        $this->shouldStoreFiles = false;
        // An existing file is read from its own media's disk, and a new one is stored on the field's disk.
        $this->uploadSettings['disk'] = static fn (SpatieMediaLibraryFileUpload $component, Context $context, ?string $reference = null): string => (($reference === null) ? null : $component->findMedia($context, $reference)?->disk) ?? $component->getDiskName($context);
        $this->uploadSettings['resolveExistingUsing'] = static fn (SpatieMediaLibraryFileUpload $component, Context $context, string $reference): ?string => $component->resolveMediaPath($context, $reference);
        $this->uploadSettings['previewUrlUsing'] = static fn (SpatieMediaLibraryFileUpload $component, Context $context, string $reference): ?string => $component->getMediaUrl($context, $reference, conversion: false);
        $this->uploadSettings['thumbnailUrlUsing'] = static fn (SpatieMediaLibraryFileUpload $component, Context $context, string $reference): ?string => $component->getMediaUrl($context, $reference, conversion: true);

        $this->loadStateFromRelationshipsUsing(static fn (SpatieMediaLibraryFileUpload $component, Context $context, Model $record): mixed => $component->getMediaState($context, $record));
        $this->saveRelationshipsUsing(static function (SpatieMediaLibraryFileUpload $component, Context $context, Model $record, mixed $state): void {
            $component->saveMedia($context, $record, $state);
        });
    }

    public function collection(string | Closure | null $collection): static
    {
        $this->collection = $collection;

        return $this;
    }

    /** Previews each file with a conversion once it's generated, or the original until then. */
    public function conversion(string | Closure | null $conversion): static
    {
        $this->conversion = $conversion;

        return $this;
    }

    public function disk(string | Closure | null $name): static
    {
        $this->mediaDiskName = $name;

        return $this;
    }

    public function conversionsDisk(string | Closure | null $disk): static
    {
        $this->conversionsDiskName = $disk;

        return $this;
    }

    public function responsiveImages(bool | Closure $condition = true): static
    {
        $this->hasResponsiveImages = $condition;

        return $this;
    }

    public function mediaName(string | Closure | null $name): static
    {
        $this->mediaName = $name;

        return $this;
    }

    /** @param array<string, mixed> | Closure | null $headers */
    public function customHeaders(array | Closure | null $headers): static
    {
        $this->customHeaders = $headers;

        return $this;
    }

    /** @param array<string, mixed> | Closure | null $properties */
    public function customProperties(array | Closure | null $properties): static
    {
        $this->customProperties = $properties;

        return $this;
    }

    /** @param array<string, array<string, list<mixed>>> | Closure | null $manipulations */
    public function manipulations(array | Closure | null $manipulations): static
    {
        $this->manipulations = $manipulations;

        return $this;
    }

    /** @param array<string, mixed> | Closure | null $properties */
    public function properties(array | Closure | null $properties): static
    {
        $this->properties = $properties;

        return $this;
    }

    /** Spatie's path generator chooses each file's directory. */
    public function directory(string | Closure | null $directory): static
    {
        if ($directory !== null) {
            throw new LogicException("A media library file upload stores files where Spatie's path generator places them, so it can't use `directory()`.");
        }

        return $this;
    }

    public function storeFiles(bool | Closure $condition = true): static
    {
        throw new LogicException("A media library file upload stores new files in the media library when the record saves, so it can't use `storeFiles()`.");
    }

    public function saveUploadedFileUsing(?Closure $callback): static
    {
        if ($callback !== null) {
            throw new LogicException("A media library file upload saves new files as media, so it can't use `saveUploadedFileUsing()`.");
        }

        return $this;
    }

    /** @internal */
    public function savesUploadedFilesWithCallback(): bool
    {
        // Existing values are media UUIDs, which `resolveExistingUsing()` turns into paths.
        return true;
    }

    public function getCollection(Context $context): string
    {
        $collection = $this->evaluate($this->collection, $context);

        return filled($collection) ? $collection : 'default';
    }

    /** @param array<string, mixed> $parameters */
    public function getConversion(Context $context, array $parameters = []): ?string
    {
        $conversion = $this->evaluate($this->conversion, $context, $parameters);

        return filled($conversion) ? $conversion : null;
    }

    /**
     * The disk new media is stored on: the field's `disk()`, then the disk the model registers for the collection,
     * then the default disk. Unless `disk()` is set, private visibility stores files on `local` instead of `public`.
     */
    public function getDiskName(Context $context): string
    {
        $disk = $this->evaluate($this->mediaDiskName, $context);

        if (filled($disk)) {
            return $disk;
        }

        $model = $context->getSubject() ?? $context->getSubjectType();
        $model = is_string($model) ? (is_a($model, Model::class, true) ? app($model) : null) : $model;
        $disk = ($model instanceof HasMedia) ? MediaUrl::registeredCollection($model, $this->getCollection($context))?->diskName : null;

        $disk = filled($disk) ? $disk : config('filesystems.default');

        if (! is_string($disk)) {
            throw new LogicException('The media disk must be a disk name.');
        }

        return (($disk === 'public') && ($this->getVisibility($context) === 'private')) ? 'local' : $disk;
    }

    /** The visibility the field sets with `visibility()`, or `null` to follow each media item's disk. */
    public function getVisibility(Context $context): ?string
    {
        $visibility = $this->evaluate($this->uploadSettings['visibility'] ?? null, $context);

        return (is_string($visibility) && ($visibility !== '')) ? $visibility : null;
    }

    public function getConversionsDiskName(Context $context): ?string
    {
        $disk = $this->evaluate($this->conversionsDiskName, $context);

        return (is_string($disk) && ($disk !== '')) ? $disk : null;
    }

    public function hasResponsiveImages(Context $context): bool
    {
        return (bool) $this->evaluate($this->hasResponsiveImages, $context);
    }

    /**
     * The record's media that the field manages: its collection, narrowed by `filterMediaUsing()`, in order.
     *
     * @return Collection<int, Media>
     */
    public function getScopedMedia(Context $context, Model $record, bool $fresh = false): Collection
    {
        $record = MediaUrl::record($record);

        return $this->filterMedia($context, MediaUrl::inCollection($record, $this->getCollection($context), $fresh), ['record' => $record]);
    }

    public function getMediaState(Context $context, Model $record): mixed
    {
        $files = $this->getScopedMedia($context, $record, fresh: true)
            ->map(fn (Media $media): string | array => $this->hasFileNames() ? ['reference' => $media->uuid, 'name' => static::getDisplayName($media)] : $media->uuid)
            ->values()
            ->all();

        return $this->isMultiple($context) ? $files : ($files[0] ?? null);
    }

    /** The path of one of the record's media, when the current user's form is editing that record. */
    public function resolveMediaPath(Context $context, string $reference): ?string
    {
        return $this->findMedia($context, $reference)?->getPathRelativeToRoot();
    }

    /** A display name that a file upload accepts back, since media names may contain slashes or control characters. */
    protected static function getDisplayName(Media $media): string
    {
        foreach ([$media->name, $media->file_name] as $name) {
            $name = trim(preg_replace('~[\\\\/\x00-\x1f\x7f]+~', ' ', (string) $name) ?? '');

            if ($name !== '') {
                return mb_strcut($name, 0, 255);
            }
        }

        return $media->uuid;
    }

    public function getMediaUrl(Context $context, string $reference, bool $conversion): ?string
    {
        $media = $this->findMedia($context, $reference);

        if ($media === null) {
            return null;
        }

        return MediaUrl::for(
            $media,
            $conversion ? $this->getConversion($context, ['media' => $media]) : null,
            MediaUrl::visibility($this->getVisibility($context), $media->disk) === 'private',
        );
    }

    protected function findMedia(Context $context, string $reference): ?Media
    {
        $record = $context->getSubject();

        if (str_starts_with($reference, 'tmp:') || (! $record instanceof Model) || (! $record->exists)) {
            return null;
        }

        return $this->getScopedMedia($context, $record)->first(static fn (Media $media): bool => strtolower($media->uuid) === strtolower($reference));
    }

    /**
     * Saves the state to the record's media in the save transaction. New uploads become media in the state's order,
     * media missing from the state is deleted once the save commits, and a reorderable field saves the media order.
     */
    public function saveMedia(Context $context, Model $record, mixed $state): void
    {
        $record = MediaUrl::record($record);
        $files = $this->isMultiple($context) ? (is_array($state) ? $state : []) : (($state === null) ? [] : [$state]);
        $existing = $this->getScopedMedia($context, $record, fresh: true)->keyBy(static fn (Media $media): string => strtolower($media->uuid));
        $connection = $record->getConnection();
        $kept = [];
        $order = [];

        foreach ($files as $file) {
            $reference = is_array($file) ? ($file['reference'] ?? null) : $file;

            if (! is_string($reference)) {
                continue;
            }

            if (str_starts_with($reference, 'tmp:')) {
                $name = is_array($file) && is_string($file['name'] ?? null) ? $file['name'] : null;
                $order[] = $this->addMedia($context, $record, $reference, $name)->getKey();

                continue;
            }

            // Validation only accepts the record's own media in this collection. Media removed since then stays removed.
            $media = $existing->get(strtolower($reference));

            if ($media instanceof Media) {
                $kept[$media->uuid] = true;
                $order[] = $media->getKey();
            }
        }

        if ($this->evaluateBoolean($this->isDeletable, $context)) {
            foreach ($existing as $media) {
                if (! isset($kept[$media->uuid])) {
                    $connection->afterCommit(static fn () => $media->delete());
                }
            }
        }

        if ((count($order) > 1) && $this->evaluateBoolean($this->isReorderable, $context)) {
            /** @var Media $mediaModel */
            $mediaModel = $record->media()->getRelated();
            $mediaModel::setNewOrder($order);
        }

        $record->unsetRelation('media');
    }

    protected function addMedia(Context $context, Model & HasMedia $record, string $reference, ?string $name): Media
    {
        $upload = $context->upload();
        $file = $upload->temporaryFile($reference);
        $fileName = $upload->getUploadedFileNameForStorage($reference, $file);
        $parameters = ['reference' => $reference, 'mimeType' => $file['mimeType'], 'size' => $file['size'], 'record' => $record];

        $mediaName = $this->evaluate($this->mediaName, $context, $parameters);
        $mediaName = filled($mediaName) ? $mediaName : (filled($name) ? pathinfo($name, PATHINFO_FILENAME) : pathinfo($fileName, PATHINFO_FILENAME));

        $adder = $record->addMediaFromDisk($file['path'], $file['disk'])
            ->preservingOriginal()
            ->usingFileName($fileName)
            ->usingName((string) $mediaName)
            ->addCustomHeaders(['ContentType' => $file['mimeType'], ...($this->evaluate($this->customHeaders, $context, $parameters) ?? [])])
            ->storingConversionsOnDisk($this->getConversionsDiskName($context) ?? '')
            ->withCustomProperties($this->evaluate($this->customProperties, $context, $parameters) ?? [])
            ->withManipulations($this->evaluate($this->manipulations, $context, $parameters) ?? [])
            ->withResponsiveImagesIf($this->hasResponsiveImages($context))
            ->withProperties($this->evaluate($this->properties, $context, $parameters) ?? []);
        $collection = $this->getCollection($context);
        $media = CollectionSizeLimit::add($record, $collection, fn (): Media => $adder->toMediaCollection($collection, $this->getDiskName($context)));

        $connection = $record->getConnection();

        // A failed save rolls back the media row, so remove the files Spatie wrote for it.
        $connection->afterRollBack(static fn () => app(Filesystem::class)->removeAllFiles($media));

        if ($this->shouldMoveFiles($context)) {
            $connection->afterCommit(static fn () => rescue(static fn (): bool => Storage::disk($file['disk'])->delete($file['path']), report: false));
        }

        return $media;
    }

    public function getRules(Context $context): array
    {
        $rules = parent::getRules($context);

        if ($this->evaluateBoolean($this->isDeletable, $context)) {
            return $rules;
        }

        // Saving keeps the media missing from the state, so it still counts towards the maximum.
        $rules[] = function (string $attribute, mixed $value, Closure $fail) use ($context): void {
            $record = $context->getSubject();

            if ((! $record instanceof Model) || (! $record->exists)) {
                return;
            }

            $files = $this->isMultiple($context) ? (is_array($value) ? $value : []) : (($value === null) ? [] : [$value]);
            $references = array_map(static function (mixed $file): string {
                $reference = is_array($file) ? ($file['reference'] ?? null) : $file;

                return is_string($reference) ? strtolower($reference) : '';
            }, $files);
            $kept = $this->getScopedMedia($context, $record)->reject(static fn (Media $media): bool => in_array(strtolower($media->uuid), $references, true))->count();
            $max = $this->getMaxFiles($context);

            if (($kept + count($files)) > $max) {
                $fail(str_replace(':max', (string) $max, $this->getValidationMessages($context)['max'] ?? Localization::get('filament-forms::validation.file_upload.max')));
            }
        };

        return $rules;
    }
}
