<?php

namespace Filament\Schemas;

use Illuminate\Http\Request;

/**
 * Records which page-state fields each rendered component reads, so the browser can refresh it when they change.
 *
 * @internal
 */
class PageStateReads
{
    /** @var array<string, true> */
    private array $unclaimed = [];

    /** @var list<array<string, true>> */
    private array $frames = [];

    public static function of(Request $request): self
    {
        $reads = $request->attributes->get('filament.pageStateReads');

        if (! $reads instanceof self) {
            $reads = new self;
            $request->attributes->set('filament.pageStateReads', $reads);
        }

        return $reads;
    }

    public function record(string $path): void
    {
        $frame = array_pop($this->frames);

        if ($frame === null) {
            $this->unclaimed[$path] = true;

            return;
        }

        $frame[$path] = true;
        $this->frames[] = $frame;
    }

    public function enter(): void
    {
        $this->frames[] = [];
    }

    /** @return list<string> */
    public function leave(): array
    {
        return array_keys(array_pop($this->frames) ?? []);
    }

    /** @param  list<string>  $paths */
    public function propagate(array $paths): void
    {
        foreach ($paths as $path) {
            $this->record($path);
        }
    }

    /** @return list<string> Reads that no keyed, read-only component claimed. */
    public function takeUnclaimed(): array
    {
        $paths = array_keys($this->unclaimed);
        $this->unclaimed = [];

        return $paths;
    }
}
