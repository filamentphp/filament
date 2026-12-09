<?php

namespace Filament\Laravel;

/** @internal */
class BindingScope
{
    public int $revision = 0;

    public int $resolution = 0;

    /** @param class-string $model */
    public function __construct(public string $model, public ?object $record, public ?self $parent = null) {}
}
