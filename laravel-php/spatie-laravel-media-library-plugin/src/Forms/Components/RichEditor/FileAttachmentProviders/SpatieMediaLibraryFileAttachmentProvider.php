<?php

namespace Filament\Forms\Components\RichEditor\FileAttachmentProviders;

use Closure;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\SpatieMediaLibraryRichEditor;
use Filament\Schemas\Components\Component;
use Filament\Schemas\ResolvedComponent;
use Filament\SpatieLaravelMediaLibraryPlugin\CollectionSizeLimit;
use Filament\SpatieLaravelMediaLibraryPlugin\MediaUrl;
use Filament\Upload;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use LogicException;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * An upload policy that stores rich editor images in the record's Spatie media collection. Share it through
 * `RichContent::upload()` with a `SpatieMediaLibraryRichEditor` and the entries that render the content.
 */
class SpatieMediaLibraryFileAttachmentProvider extends Upload
{
    protected ?string $collection = null;

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $conversion = null;

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $mediaName = null;

    /** @var array<string, mixed> | Closure(mixed ...): ?array<string, mixed> | null */
    protected array | Closure | null $customProperties = null;

    public function __construct(string $name = 'media-library-attachments')
    {
        parent::__construct($name);

        // Only the record's own media in the collection resolves, so these callbacks are reserved.
        $this->resolveExistingUsing = fn (Context $context, string $reference, ?Component $component = null): ?string => $this->findMedia($context, $reference, $component)?->getPathRelativeToRoot();
        $this->previewUrlUsing = fn (Context $context, string $reference, string $disk, string $file, ?Component $component = null): ?string => $this->getAttachmentUrl($context, $reference, $disk, $file, $component);
    }

    public static function make(string $name = 'media-library-attachments'): static
    {
        return app(static::class, ['name' => $name]);
    }

    /** The collection that holds the attachments. Defaults to the name of the field or entry. It must hold only these attachments, since saving deletes the rest. */
    public function collection(?string $collection): static
    {
        $this->collection = $collection;

        return $this;
    }

    /** Shows a conversion of each image, in the editor and in rendered content, once it's generated. */
    public function conversion(string | Closure | null $conversion): static
    {
        $this->conversion = $conversion;

        return $this;
    }

    public function mediaName(string | Closure | null $name): static
    {
        $this->mediaName = $name;

        return $this;
    }

    /** @param array<string, mixed> | Closure | null $properties */
    public function customProperties(array | Closure | null $properties): static
    {
        $this->customProperties = $properties;

        return $this;
    }

    public function resolveExistingUsing(?Closure $callback): static
    {
        throw new LogicException("A media library file attachment provider only resolves the record's own media, so it can't use `resolveExistingUsing()`.");
    }

    public function previewUrlUsing(?Closure $callback): static
    {
        throw new LogicException("A media library file attachment provider shows media through its own URLs, so it can't use `previewUrlUsing()`. Use `conversion()` or `visibility()` instead.");
    }

    /** Spatie's path generator chooses each file's directory. */
    public function directory(string | Closure | null $directory): static
    {
        if ($directory !== null) {
            throw new LogicException("A media library file attachment provider stores files where Spatie's path generator places them, so it can't use `directory()`.");
        }

        return $this;
    }

    /** @internal */
    public function bind(Context $context, ResolvedComponent $entry): static
    {
        if (($entry->component instanceof RichEditor) && (! $entry->component instanceof SpatieMediaLibraryRichEditor)) {
            throw new LogicException('A media library file attachment provider stores images through a `' . SpatieMediaLibraryRichEditor::class . '`.');
        }

        return parent::bind($context, $entry);
    }

    public function getCollection(?Component $component = null): string
    {
        $component ??= $this->entry->component ?? null;
        $name = match (true) {
            $this->collection !== null => $this->collection,
            $component instanceof Field => $component->getAttribute(),
            ($component !== null) && method_exists($component, 'getName') => $component->getName(),
            default => null,
        };

        return is_string($name) ? $name : throw new LogicException('Pass a media collection to `collection()`.');
    }

    /** Stores a checked temporary upload as a media item of the record, returning the media's UUID. */
    public function storeAttachment(Model & HasMedia $record, string $reference): string
    {
        $context = $this->context();
        $file = $this->temporaryFile($reference);
        $fileName = $this->getUploadedFileNameForStorage($reference, $file);
        $parameters = ['reference' => $reference, 'mimeType' => $file['mimeType'], 'size' => $file['size'], 'record' => $record];
        $name = $this->evaluate($context, $this->mediaName, $parameters);
        $properties = $this->evaluate($context, $this->customProperties, $parameters);

        $adder = $record->addMediaFromDisk($file['path'], $file['disk'])
            ->preservingOriginal()
            ->usingFileName($fileName)
            ->usingName(filled($name) && is_string($name) ? $name : pathinfo($fileName, PATHINFO_FILENAME))
            ->addCustomHeaders(['ContentType' => $file['mimeType']])
            ->withCustomProperties(is_array($properties) ? $properties : []);
        $collection = $this->getCollection();
        $media = CollectionSizeLimit::add($record, $collection, fn (): Media => $adder->toMediaCollection($collection, $this->permanentDisk($context)));

        // A failed save rolls back the media row, so remove the files Spatie wrote for it.
        $record->getConnection()->afterRollBack(static fn () => app(Filesystem::class)->removeAllFiles($media));

        return $media->uuid;
    }

    /** @param list<string> $kept */
    public function deleteUnusedAttachments(Model & HasMedia $record, array $kept): void
    {
        $kept = array_map(strtolower(...), $kept);

        foreach (MediaUrl::inCollection($record, $this->getCollection(), fresh: true) as $media) {
            if (! in_array(strtolower($media->uuid), $kept, true)) {
                $media->delete();
            }
        }
    }

    protected function findMedia(Context $context, string $reference, ?Component $component): ?Media
    {
        $record = $context->getSubject();

        if (str_starts_with($reference, 'tmp:') || (! $record instanceof Model) || (! $record instanceof HasMedia) || (! $record->exists)) {
            return null;
        }

        return MediaUrl::inCollection($record, $this->getCollection($component))
            ->first(static fn (Media $media): bool => strtolower($media->uuid) === strtolower($reference));
    }

    /**
     * Reads an existing image from its media's disk. New images go on the provider's `disk()`, then the disk the
     * model registers for the collection, then the default disk.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function permanentDisk(Context $context, array $parameters = []): string
    {
        $reference = $parameters['reference'] ?? null;
        // A rendering entry uses the policy without binding it, like the callbacks it evaluates.
        $component = $this->entry->component ?? $context->getResolvedComponent()?->component;

        if (is_string($reference) && (($media = $this->findMedia($context, $reference, $component)) !== null)) {
            return $media->disk;
        }

        if ($this->diskName !== null) {
            return parent::permanentDisk($context, $parameters);
        }

        $record = $context->getSubject() ?? $context->getSubjectType();
        $record = is_string($record) ? (is_a($record, Model::class, true) ? app($record) : null) : $record;

        if ($record instanceof HasMedia) {
            $disk = MediaUrl::registeredCollection($record, $this->getCollection($component))?->diskName;

            if (is_string($disk) && ($disk !== '')) {
                return $disk;
            }
        }

        return parent::permanentDisk($context, $parameters);
    }

    protected function getAttachmentUrl(Context $context, string $reference, string $disk, string $file, ?Component $component): ?string
    {
        if (str_starts_with($reference, 'tmp:')) {
            // A new upload previews from its private temporary file until the record saves.
            try {
                /** @var FilesystemAdapter $storage */
                $storage = Storage::disk($disk);

                return $storage->temporaryUrl($file, now()->addMinutes(30)->endOfHour());
            } catch (FilesystemException | RuntimeException) {
                return null;
            }
        }

        $media = $this->findMedia($context, $reference, $component);

        if ($media === null) {
            return null;
        }

        $visibility = $this->evaluate($context, $this->visibility);
        $conversion = $this->evaluate($context, $this->conversion, ['media' => $media]);

        return MediaUrl::for(
            $media,
            is_string($conversion) ? $conversion : null,
            MediaUrl::visibility(is_string($visibility) ? $visibility : null, $media->disk) === 'private',
        );
    }
}
