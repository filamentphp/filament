<?php

namespace Filament\Subject;

/** @internal */
class SubjectScope
{
    public int $revision = 0;

    public int $resolution = 0;

    /** @param class-string $type */
    public function __construct(public string $type, public ?object $instance, public ?self $parent = null) {}
}
