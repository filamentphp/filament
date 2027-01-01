<?php

namespace Filament\Tables\Columns;

use Filament\Context;
use Filament\Resources\Record;
use Filament\SpatieLaravelTagsPlugin\Concerns\HasTagType;

/** Shows the record's Spatie tags of one type as badges, read through the resource's `tags` relationship. */
class SpatieTagsColumn extends TextColumn
{
    use HasTagType;

    public function __construct(string $name)
    {
        parent::__construct($name);

        $this->badge();
        $this->state(static fn (SpatieTagsColumn $column, Context $context, Record $record): array => $column->getTagNames($context, $record));
    }

    public function getRequiredAttributes(Context $context): ?array
    {
        return [...(parent::getRequiredAttributes($context) ?? []), 'tags.name', 'tags.type'];
    }
}
