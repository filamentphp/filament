<?php

namespace Filament\Forms;

use Filament\Schema\ResolvedComponent;

/** @internal */
class HookState extends State
{
    /** @var array<string, true> */
    private array $writes = [];

    /**
     * @param  array<array-key, mixed>  $values
     * @param  array<string, list<ResolvedComponent>>  $fields
     * @param  array<string, mixed>  $browser
     */
    public function __construct(array $values, private array $fields, private array $browser)
    {
        parent::__construct($values);
    }

    public function set(string $path, mixed $value): void
    {
        // An explicit clear can equal the hidden helper's empty default.
        $this->writes[$path] = true;
        parent::set($path, $value);
    }

    /** @param array<array-key, array<array-key, mixed>> $items */
    public function setNormalizedItems(string $path, array $items): void
    {
        // Normalizing an object row must not register a write to its entire list.
        parent::set($path, $items);
    }

    /** @param array<string, true> $revealed */
    public function wasWritten(string $path, array $revealed): bool
    {
        // A nearer retained list may supply the children of a partially written row.
        while (! isset($this->writes[$path])) {
            $separator = strrpos($path, '.');

            if ($separator === false || isset($revealed[$path])) {
                return false;
            }

            $path = substr($path, 0, $separator);
        }

        return true;
    }

    public function isRevealedRelationship(string $path, bool $wasWritten): bool
    {
        // Writing one item creates its container in state without replacing the retained list.
        return array_all($this->fields[$path] ?? [], static fn (ResolvedComponent $entry): bool => $entry->isAttributeCollection())
            && (! $wasWritten || ! $this->has($path));
    }

    /** @return array{bool, mixed} */
    public function retainedValue(string $path, State $state): array
    {
        if (! array_key_exists($path, $this->browser)) {
            return [false, null];
        }

        // A replacement row can reuse the previous row's key without owning its edits.
        $parent = $path;

        while (($separator = strrpos($parent, '.')) !== false) {
            $parent = substr($parent, 0, $separator);
            $selector = $parent . '._record';

            if ($selector !== $path && $state->get($selector) !== ($this->browser[$selector] ?? null)) {
                return [false, null];
            }
        }

        return [true, $this->browser[$path]];
    }
}
