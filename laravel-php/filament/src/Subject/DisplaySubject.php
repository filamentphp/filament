<?php

namespace Filament\Subject;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/** @internal */
class DisplaySubject
{
    /** @var array<string, mixed> */
    private array $values = [];

    /** @var array<string, true> */
    private array $requested = [];

    private bool $complete = false;

    /** @var list<string> | null */
    private ?array $pending = [];

    /**
     * @param  Closure(list<string>|null): array<string, mixed>  $read
     * @param  (Closure(): (object | null)) | null  $record
     * @param  class-string<Model> | null  $model
     */
    public function __construct(
        private readonly Closure $read,
        private readonly ?Closure $record = null,
        public readonly ?string $model = null,
    ) {}

    /** The record for access checks, which never reaches the browser. */
    public function getRecord(): ?object
    {
        return $this->record === null ? null : ($this->record)();
    }

    /** @param list<string> | null $paths */
    public function request(?array $paths): void
    {
        $this->pending = ($paths === null || $this->pending === null) ? null : [...$this->pending, ...$paths];
    }

    /**
     * @param  list<string> | null  $paths
     * @return array<array-key, mixed>
     */
    public function read(?array $paths): array
    {
        $this->request($paths);
        $this->load($this->pending);
        $this->pending = [];

        return Arr::undot($paths === null ? $this->values : array_intersect_key($this->values, array_flip($paths)));
    }

    /** @param list<string> | null $paths */
    private function load(?array $paths): void
    {
        if ($this->complete) {
            return;
        }

        if ($paths === null) {
            $this->complete = true;
        } else {
            $paths = array_values(array_diff($paths, array_keys($this->requested)));

            if (! $paths) {
                return;
            }

            $this->requested += array_fill_keys($paths, true);
        }

        $this->values += ($this->read)($paths);
    }
}
