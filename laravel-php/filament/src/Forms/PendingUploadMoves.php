<?php

namespace Filament\Forms;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** @internal */
class PendingUploadMoves
{
    /** @var list<array{string, string, string, string}> */
    protected array $moves = [];

    public function __construct(
        public bool $canStore = true,
    ) {}

    public function add(string $sourceDisk, string $source, string $destinationDisk, string $destination): void
    {
        $this->moves[] = [$sourceDisk, $source, $destinationDisk, $destination];
    }

    public function finish(bool $saved): void
    {
        foreach ($this->moves as [$sourceDisk, $source, $destinationDisk, $destination]) {
            // A cleanup failure must not turn a completed save into a retry.
            rescue(static function () use ($saved, $sourceDisk, $source, $destinationDisk, $destination): void {
                if (! Storage::disk($saved ? $sourceDisk : $destinationDisk)->delete($saved ? $source : $destination)) {
                    throw new RuntimeException('Could not clean up a file upload.');
                }
            });
        }
    }
}
