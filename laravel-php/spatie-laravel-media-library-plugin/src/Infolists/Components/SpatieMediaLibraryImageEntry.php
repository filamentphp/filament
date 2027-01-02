<?php

namespace Filament\Infolists\Components;

use Filament\Context;
use Filament\SpatieLaravelMediaLibraryPlugin\Concerns\DisplaysMedia;

/** Shows the subject's Spatie media of one collection as images. */
class SpatieMediaLibraryImageEntry extends ImageEntry
{
    use DisplaysMedia;

    public function __construct(string $name)
    {
        parent::__construct($name);

        $this->state(static fn (SpatieMediaLibraryImageEntry $component, Context $context, mixed $subject): array => $component->getMediaState($context, $subject));
    }

    /** @param array<string, mixed> $parameters */
    protected function getMediaSource(Context $context, array $parameters): mixed
    {
        return $context->getSubject();
    }
}
