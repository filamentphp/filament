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

    /** @var array<string, mixed> */
    private array $browser = [];

    public function set(string $path, mixed $value): void
    {
        // An explicit clear can equal the hidden helper's empty default.
        $this->writes[$path] = true;
        parent::set($path, $value);
    }

    /** @param array<string, mixed> $browser */
    public function revealRelationship(string $path, array $browser): void
    {
        if (isset($this->writes[$path])) {
            return;
        }

        Arr::forget($this->values, $path);

        if (array_key_exists($path, $browser)) {
            $this->retained[$path] = true;
            $this->browser = $browser;
        }
    }

    /** @return array{array<string, true>, array<string, mixed>} */
    public function getRetainedInput(): array
    {
        return [$this->retained, $this->browser];
    }
}
