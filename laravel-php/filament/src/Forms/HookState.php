<?php

namespace Filament\Forms;

use Filament\Schema\ResolvedComponent;

/** @internal */
class HookState extends State
{
    /** @var array<string, true> */
    private array $writes = [];

    /**
     * @param  array<string, list<ResolvedComponent>>  $fields
     * @param  array<string, mixed>  $browser
     */
    public function __construct(private readonly State $before, private array $fields, private array $browser)
    {
        parent::__construct($before->all());
    }

    public function set(string $path, mixed $value): void
    {
        // An explicit clear can equal the hidden helper's empty default.
        $this->writes[$path] = true;
        parent::set($path, $value);
    }

    public function isRevealedRelationship(string $path): bool
    {
        // A plain helper at the same path didn't own the relationship's rows.
        return ! isset($this->writes[$path])
            && array_all($this->fields[$path] ?? [], static fn (ResolvedComponent $entry): bool => $entry->isAttributeCollection())
            && $this->before->get($path) === $this->get($path);
    }

    /** @return array{bool, mixed} */
    public function retainedValue(string $path): array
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

    /** @return array<string, mixed> */
    public function getBrowserInput(): array
    {
        return $this->browser;
    }
}
