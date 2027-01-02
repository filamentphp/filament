<?php

namespace Filament\SpatieLaravelMediaLibraryPlugin\Concerns;

use Closure;
use Filament\Context;
use Filament\Resources\Record;
use Filament\SpatieLaravelMediaLibraryPlugin\Collections\AllMediaCollections;
use Filament\SpatieLaravelMediaLibraryPlugin\MediaUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use LogicException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use WeakMap;

/**
 * Shows a record's media as images, read from a model's `media` relationship or from the `media.*` lists of a resource record.
 */
trait DisplaysMedia
{
    use HasMediaFilter;

    /** The columns of the `media` relationship that a resource record needs to show its media. */
    public const array MEDIA_ATTRIBUTES = [
        'media.id', 'media.uuid', 'media.model_type', 'media.model_id', 'media.collection_name', 'media.name', 'media.file_name',
        'media.mime_type', 'media.disk', 'media.conversions_disk', 'media.size', 'media.manipulations', 'media.custom_properties', 'media.generated_conversions',
        'media.order_column',
    ];

    /** @var string | AllMediaCollections | Closure(mixed ...): (string | AllMediaCollections | null) | null */
    protected string | AllMediaCollections | Closure | null $collection = null;

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $conversion = null;

    /** @var WeakMap<object, Collection<int, Media>> | null */
    private ?WeakMap $displayedMedia = null;

    /** Shows the media of one collection. `null` means the `default` collection, and `AllMediaCollections::make()` means every collection. */
    public function collection(string | AllMediaCollections | Closure | null $collection): static
    {
        $this->collection = $collection;

        return $this;
    }

    public function allCollections(): static
    {
        return $this->collection(AllMediaCollections::make());
    }

    /** Shows a conversion of each image once it's generated, or the original until then. */
    public function conversion(string | Closure | null $conversion): static
    {
        $this->conversion = $conversion;

        return $this;
    }

    /** Each media item has its own disk. */
    public function disk(string | Closure | null $disk): static
    {
        if ($disk !== null) {
            throw new LogicException("A media library image reads each media item from its own disk, so it can't use `disk()`.");
        }

        return $this;
    }

    /** Media rows already record the files they hold. */
    public function checkFileExistence(bool | Closure $condition = true): static
    {
        if ($condition !== false) {
            throw new LogicException("A media library image shows the media the record has, so it can't use `checkFileExistence()`.");
        }

        return $this;
    }

    /** @param array<string, mixed> $parameters */
    public function getCollection(Context $context, array $parameters = []): string | AllMediaCollections
    {
        $collection = $this->evaluate($this->collection, $context, $parameters) ?? 'default';

        if ((! is_string($collection)) && (! $collection instanceof AllMediaCollections)) {
            throw new LogicException('A media collection must be a name, `null` or `AllMediaCollections::make()`.');
        }

        return $collection;
    }

    /** @param array<string, mixed> $parameters */
    public function getConversion(Context $context, array $parameters = []): ?string
    {
        $conversion = $this->evaluate($this->conversion, $context, $parameters);

        if (($conversion !== null) && (! is_string($conversion))) {
            throw new LogicException('A media conversion must be a name or `null`.');
        }

        return filled($conversion) ? $conversion : null;
    }

    public function getRequiredAttributes(Context $context): ?array
    {
        return [...(parent::getRequiredAttributes($context) ?? []), ...self::MEDIA_ATTRIBUTES];
    }

    /**
     * The media the component shows from a model or a resource record, in order.
     *
     * @return Collection<int, Media>
     */
    protected function getDisplayedMedia(Context $context, mixed $source): Collection
    {
        if (is_object($source) && isset($this->displayedMedia[$source])) {
            return $this->displayedMedia[$source];
        }

        // Callbacks can request the table row's `$record`, like other column settings.
        $parameters = ($source instanceof Record) ? ['record' => $source] : [];
        $collection = $this->getCollection($context, $parameters);
        $collection = ($collection instanceof AllMediaCollections) ? null : $collection;

        $media = ($source instanceof Model)
            ? MediaUrl::inCollection(MediaUrl::record($source), $collection)
            : static::hydrateMedia(($source instanceof Record) ? $source->attributes : [])
                ->filter(static fn (Media $item): bool => ($collection === null) || ($item->collection_name === $collection))
                ->sortBy('order_column')
                ->values();

        $media = $this->filterMedia($context, $media, $parameters);

        if (is_object($source)) {
            $this->displayedMedia ??= new WeakMap;
            $this->displayedMedia[$source] = $media;
        }

        return $media;
    }

    /** @return list<string> */
    protected function getMediaState(Context $context, mixed $source): array
    {
        return array_values(array_unique($this->getDisplayedMedia($context, $source)->map(static fn (Media $media): string => $media->uuid)->all()));
    }

    /**
     * The model or resource record the component reads media from.
     *
     * @param  array<string, mixed>  $parameters
     */
    abstract protected function getMediaSource(Context $context, array $parameters): mixed;

    protected function getImageUrl(Context $context, string $state, array $parameters): ?string
    {
        $media = $this->getDisplayedMedia($context, $this->getMediaSource($context, $parameters))
            ->first(static fn (Media $media): bool => strtolower($media->uuid) === strtolower($state));

        if (! $media instanceof Media) {
            return null;
        }

        $isPrivate = $this->getImageVisibility($context, $media->disk, $parameters) === 'private';

        if ($isPrivate && (! $this->canSignImage($context, $state))) {
            return null;
        }

        return MediaUrl::for($media, $this->getConversion($context, [...$parameters, 'media' => $media]), $isPrivate);
    }

    /** Without a default image URL, shows the collection's fallback URL from the model's media collection definitions. */
    protected function getDefaultImageUrl(Context $context, array $parameters): ?string
    {
        if ($this->defaultImageUrl !== null) {
            return parent::getDefaultImageUrl($context, $parameters);
        }

        $source = $this->getMediaSource($context, $parameters);
        $model = ($source instanceof Model) ? $source::class : ($context->getSubjectType() ?? $context->getResourcePage()?->getResource()->getModel());
        $collection = $this->getCollection($context, $parameters);

        if ((! is_string($model)) || (! is_a($model, HasMedia::class, true)) || (! is_a($model, Model::class, true)) || (! is_string($collection))) {
            return null;
        }

        $url = app($model)->getFallbackMediaUrl($collection, $this->getConversion($context, $parameters) ?? '');

        return filled($url) ? $url : null;
    }

    /**
     * Rebuilds media items from the `media.*` lists of a resource record, which hold one value per related row.
     *
     * @param  array<string, mixed>  $attributes
     * @return Collection<int, Media>
     */
    protected static function hydrateMedia(array $attributes): Collection
    {
        $columns = [];

        foreach (self::MEDIA_ATTRIBUTES as $path) {
            $values = $attributes[$path] ?? Arr::get($attributes, $path);

            if (! is_array($values)) {
                // Without every list, such as when the resource can't read one, there is no media to show.
                return collect();
            }

            $columns[substr($path, strlen('media.'))] = array_values($values);
        }

        $count = count($columns['uuid']);

        if (array_any($columns, static fn (array $values): bool => count($values) !== $count)) {
            return collect();
        }

        $class = config('media-library.media_model', Media::class);

        if ((! is_string($class)) || (! is_a($class, Media::class, true))) {
            throw new LogicException('The media model must extend `' . Media::class . '`.');
        }

        $media = [];

        for ($index = 0; $index < $count; $index++) {
            if (! is_string($columns['uuid'][$index])) {
                continue;
            }

            $item = new $class;
            $item->exists = true;
            $item->forceFill(array_map(static fn (array $values): mixed => $values[$index], $columns));
            $item->syncOriginal();
            $media[] = $item;
        }

        return collect($media);
    }
}
