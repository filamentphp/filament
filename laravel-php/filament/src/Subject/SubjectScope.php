<?php

declare(strict_types=1);

namespace Filament\Subject;

use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Model;

/** @internal */
class SubjectScope
{
    public int $revision = 0;

    public int $resolution = 0;

    /**
     * @param  class-string | null  $type
     * @param  array<array-key, mixed> | object | null  $instance
     * @param  class-string<Model> | null  $displayModel
     */
    public function __construct(
        public ?string $type,
        public array | object | null $instance,
        public ?self $parent = null,
        public ?Resource $resource = null,
        public ?DisplaySubject $display = null,
        public ?string $displayModel = null,
    ) {}

    public function getDisplaySubject(): ?DisplaySubject
    {
        return $this->instance instanceof DisplaySubject ? $this->instance : $this->display;
    }
}
