<?php

namespace Filament\Forms;

use Illuminate\Support\Arr;

/** @internal */
class HookState extends State
{
    /** @var array<string, true> */
    private array $writes = [];

    /** @var array<string, true> */
    private array $retained = [];

    /**
     * @param  array<array-key, mixed>  $values
     * @param  array<string, mixed>  $browser
     */
    public function __construct(array $values, private array $browser)
    {
        parent::__construct($values);
    }

    public function set(string $path, mixed $value): void
    {
        // An explicit clear can equal the hidden helper's empty default.
        $this->writes[$path] = true;
        parent::set($path, $value);
    }

    public function revealRelationship(string $path): void
    {
        if (isset($this->writes[$path])) {
            return;
        }

        Arr::forget($this->values, $path);

        if (array_key_exists($path, $this->browser)) {
            $this->retained[$path] = true;
        }
    }

    /** @return array{bool, mixed} */
    public function retainedScalar(string $path): array
    {
        if (! array_key_exists($path, $this->browser)) {
            return [false, null];
        }

        // A replacement row can reuse the previous row's key without owning its edits.
        $parent = $path;

        while (($separator = strrpos($parent, '.')) !== false) {
            $parent = substr($parent, 0, $separator);
            $selector = $parent . '._record';

            if ($this->get($selector) !== ($this->browser[$selector] ?? null)) {
                return [false, null];
            }
        }

        return [true, $this->browser[$path]];
    }

    /** @return array{array<string, true>, array<string, mixed>} */
    public function getRetainedInput(): array
    {
        return [$this->retained, $this->browser];
    }
}
