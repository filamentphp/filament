<?php

namespace Filament\SpatieLaravelMediaLibraryPlugin;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use League\Flysystem\FilesystemException;
use LogicException;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\MediaCollection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** @internal */
class MediaUrl
{
    /**
     * The URL of a media item, or of its conversion once generated. A private item gets a temporary URL, or none
     * when its disk can't sign one, rather than a permanent URL.
     */
    public static function for(Media $media, ?string $conversion, bool $isPrivate): ?string
    {
        $conversion = (filled($conversion) && $media->hasGeneratedConversion($conversion)) ? $conversion : '';

        try {
            return $isPrivate
                ? $media->getTemporaryUrl(now()->addMinutes(30)->endOfHour(), $conversion)
                : $media->getUrl($conversion);
        } catch (FilesystemException | RuntimeException) {
            // Laravel's temporary URLs on the local disk need `'serve' => true`, and some drivers can't sign at all.
            return null;
        }
    }

    /** The visibility a media item's disk implies when the component doesn't set one. */
    public static function visibility(?string $visibility, string $disk): string
    {
        $visibility ??= ($disk === 'public') ? 'public' : 'private';

        if (! in_array($visibility, ['public', 'private'], true)) {
            throw new LogicException('The media visibility must be `public` or `private`.');
        }

        return $visibility;
    }

    /** @return Model&HasMedia */
    public static function record(mixed $record): Model
    {
        if ((! $record instanceof Model) || (! $record instanceof HasMedia)) {
            throw new LogicException('A media library component requires a model that implements `' . HasMedia::class . '`.');
        }

        return $record;
    }

    /**
     * The record's media in a collection, in its order, loading the relationship when it isn't loaded.
     *
     * @return Collection<int, Media>
     */
    public static function inCollection(Model & HasMedia $record, ?string $collection, bool $fresh = false): Collection
    {
        if ($fresh || (! $record->relationLoaded('media'))) {
            $record->load('media');
        }

        /** @var Collection<int, Media> $media */
        $media = $record->getRelationValue('media');

        return $media
            ->filter(static fn (Media $item): bool => ($collection === null) || ($item->collection_name === $collection))
            ->sortBy('order_column')
            ->values();
    }

    /** The collection the model registers with this name, if any. */
    public static function registeredCollection(HasMedia $record, string $name): ?MediaCollection
    {
        /** @var Collection<int, MediaCollection> $collections */
        $collections = $record->getRegisteredMediaCollections();

        return $collections->first(static fn (MediaCollection $collection): bool => $collection->name === $name);
    }
}
