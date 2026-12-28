<?php

namespace Filament\Subject;

use Filament\Resources\Resource;

/** @internal */
class SubjectScope
{
    public int $revision = 0;

    public int $resolution = 0;

    /**
     * @param  class-string | null  $type
     * @param  array<array-key, mixed> | object | null  $instance
     */
    public function __construct(
        public ?string $type,
        public array | object | null $instance,
        public ?self $parent = null,
        public ?Resource $resource = null,
        public ?DisplaySubject $display = null,
    ) {}

    public function getDisplaySubject(): ?DisplaySubject
    {
        return $this->instance instanceof DisplaySubject ? $this->instance : $this->display;
    }
}
