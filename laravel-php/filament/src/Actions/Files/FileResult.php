<?php

declare(strict_types=1);

namespace Filament\Actions\Files;

/** @internal The job takes ownership of the completed local temporary file. */
class FileResult
{
    public function __construct(
        public readonly string $disk,
        public readonly string $name,
        public readonly ?string $path,
        public readonly int $rows,
        public readonly string $title,
        public readonly string $body,
        public readonly int $failed = 0,
        public readonly int $skipped = 0,
    ) {}
}
