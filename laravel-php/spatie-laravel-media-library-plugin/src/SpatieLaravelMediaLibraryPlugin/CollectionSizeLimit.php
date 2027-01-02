<?php

namespace Filament\SpatieLaravelMediaLibraryPlugin;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use WeakMap;

/**
 * Keeps Spatie from deleting the media a size-limited collection, such as a `singleFile()` one, replaces until the
 * save commits, so a failed save keeps the old files.
 *
 * @internal
 */
class CollectionSizeLimit
{
    /** @var array<string, true> */
    protected static array $adding = [];

    /** @var WeakMap<Dispatcher, true> | null */
    protected static ?WeakMap $listening = null;

    /** @param Closure(): Media $add */
    public static function add(Model & HasMedia $record, string $collection, Closure $add): Media
    {
        $limit = static::limit($record, $collection);

        if ($limit === null) {
            return $add();
        }

        $class = config('media-library.media_model', Media::class);

        if ((! is_string($class)) || (! is_a($class, Media::class, true))) {
            throw new LogicException('The media model must extend `' . Media::class . '`.');
        }

        static::listen($class);
        $key = static::key($record->getMorphClass(), $record->getKey(), $collection);
        static::$adding[$key] = true;

        try {
            $media = $add();
        } finally {
            unset(static::$adding[$key]);
        }

        $record->getConnection()->afterCommit(static function () use ($record, $collection, $limit, $media): void {
            $record->unsetRelation('media');
            $others = $record->getMedia($collection)->reject(static fn (Media $item): bool => $item->is($media));

            if ($others->count() >= $limit) {
                $record->clearMediaCollectionExcept($collection, $others->sortByDesc($media->getKeyName())->take($limit - 1)->push($media));
            }
        });

        return $media;
    }

    protected static function limit(Model & HasMedia $record, string $collection): ?int
    {
        $limit = MediaUrl::registeredCollection($record, $collection)?->collectionSizeLimit;

        return is_int($limit) ? $limit : null;
    }

    /** @param class-string<Media> $class */
    protected static function listen(string $class): void
    {
        $dispatcher = $class::getEventDispatcher();

        if ($dispatcher === null) {
            return;
        }

        static::$listening ??= new WeakMap;

        if (isset(static::$listening[$dispatcher])) {
            return;
        }

        static::$listening[$dispatcher] = true;

        $class::deleting(static fn (Media $media): ?bool => isset(static::$adding[static::key((string) $media->model_type, $media->model_id, (string) $media->collection_name)]) ? false : null);
    }

    protected static function key(string $type, mixed $id, string $collection): string
    {
        return $type . "\0" . (is_scalar($id) ? (string) $id : '') . "\0" . $collection;
    }
}
