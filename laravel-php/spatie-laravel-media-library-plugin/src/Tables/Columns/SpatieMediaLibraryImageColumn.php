<?php

namespace Filament\Tables\Columns;

use Filament\Context;
use Filament\Resources\Record;
use Filament\SpatieLaravelMediaLibraryPlugin\Concerns\DisplaysMedia;

/** Shows the record's Spatie media of one collection as images, read through the resource's `media` relationship. */
class SpatieMediaLibraryImageColumn extends ImageColumn
{
    use DisplaysMedia;

    public function __construct(string $name)
    {
        parent::__construct($name);

        $this->state(static fn (SpatieMediaLibraryImageColumn $column, Context $context, Record $record): array => $column->getMediaState($context, $record));
    }

    /** @param array<string, mixed> $parameters */
    protected function getMediaSource(Context $context, array $parameters): mixed
    {
        return $parameters['record'] ?? null;
    }
}
