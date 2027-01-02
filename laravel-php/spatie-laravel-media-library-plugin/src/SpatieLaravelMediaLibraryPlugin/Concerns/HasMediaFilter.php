<?php

namespace Filament\SpatieLaravelMediaLibraryPlugin\Concerns;

use Closure;
use Filament\Context;
use Illuminate\Support\Collection;
use LogicException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

trait HasMediaFilter
{
    protected ?Closure $filterMediaUsing = null;

    /** Limits the component to a subset of the collection's media. The callback receives and returns the `$media` collection. */
    public function filterMediaUsing(?Closure $callback): static
    {
        $this->filterMediaUsing = $callback;

        return $this;
    }

    /**
     * @param  Collection<int, Media>  $media
     * @param  array<string, mixed>  $parameters
     * @return Collection<int, Media>
     */
    public function filterMedia(Context $context, Collection $media, array $parameters = []): Collection
    {
        if ($this->filterMediaUsing === null) {
            return $media;
        }

        $filtered = $this->evaluate($this->filterMediaUsing, $context, [...$parameters, 'media' => $media]);

        if (! $filtered instanceof Collection) {
            throw new LogicException('`filterMediaUsing()` must return a collection of media.');
        }

        /** @var Collection<int, Media> $filtered */
        return $filtered->values();
    }
}
