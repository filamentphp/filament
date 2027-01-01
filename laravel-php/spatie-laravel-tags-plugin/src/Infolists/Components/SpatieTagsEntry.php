<?php

namespace Filament\Infolists\Components;

use Filament\Context;
use Filament\SpatieLaravelTagsPlugin\Concerns\HasTagType;

/** Shows the subject's Spatie tags of one type as badges. */
class SpatieTagsEntry extends TextEntry
{
    use HasTagType;

    public function __construct(string $name)
    {
        parent::__construct($name);

        $this->badge();
        $this->state(static fn (SpatieTagsEntry $component, Context $context, mixed $subject): array => $component->getTagNames($context, $subject));
    }

    public function getRequiredAttributes(Context $context): ?array
    {
        return [...(parent::getRequiredAttributes($context) ?? []), 'tags.name', 'tags.type'];
    }
}
