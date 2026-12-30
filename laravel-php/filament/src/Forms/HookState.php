<?php

namespace Filament\Forms;

use Filament\Forms\Components\Field;
use Filament\Schemas\ResolvedComponent;

/** @internal */
class HookState extends FormState
{
    /** @var array<string, bool> */
    private array $writes = [];

    /**
     * @param  array<array-key, mixed>  $values
     * @param  array<string, list<ResolvedComponent>>  $fields
     * @param  array<string, mixed>  $browser
     */
    public function __construct(
        array $values,
        private readonly array $fields,
        private readonly array $browser,
    ) {
        parent::__construct($values);
    }

    public function set(string $path, mixed $value): void
    {
        if (is_array($this->get($path))) {
            foreach ($this->writes as $write => $_) {
                if (str_starts_with($write, $path . '.')) {
                    unset($this->writes[$write]);
                }
            }
        }

        // Creating a missing container to reach a field does not replace its stored rows.
        $parent = $path;

        while (($separator = strrpos($parent, '.')) !== false) {
            $parent = substr($parent, 0, $separator);

            if ($this->has($parent)) {
                break;
            }

            $this->writes[$parent] = false;
        }

        $this->writes[$path] = true;
        parent::set($path, $value);
    }

    /** @param array<array-key, array<array-key, mixed>> $items */
    public function setNormalizedItems(string $path, array $items): void
    {
        // Normalizing an object row must not register a write to its entire list.
        parent::set($path, $items);
    }

    /**
     * @param  array<array-key, array<array-key, mixed>>  $items
     * @return array<array-key, array{}>
     */
    public function writtenItems(string $path, array $items): array
    {
        $written = [];
        $prefix = $path . '.';

        // The state itself may also contain rows from a helper sharing this path.
        foreach ($this->writes as $write => $_) {
            if (! str_starts_with($write, $prefix)) {
                continue;
            }

            $key = explode('.', substr($write, strlen($prefix)), 2)[0];

            if (isset($items[$key])) {
                $written[$key] = [];
            }
        }

        return $written;
    }

    /** @param array<string, array<array-key, mixed>> $revealed */
    public function wasWritten(string $path, array $revealed): bool
    {
        // A nearer retained list may supply the children of a partially written row.
        while (! ($this->writes[$path] ?? false)) {
            $separator = strrpos($path, '.');

            if ($separator === false || isset($revealed[$path])) {
                return false;
            }

            $path = substr($path, 0, $separator);
        }

        return true;
    }

    public function isRevealedCollection(string $path, bool $wasWritten, bool $isRelationship): bool
    {
        // Writing one item creates its container in state without replacing the retained list.
        if (($this->writes[$path] ?? null) === false) {
            return true;
        }

        if ($wasWritten && $this->has($path)) {
            return false;
        }

        return ! isset($this->fields[$path]) || ($isRelationship && array_all($this->fields[$path], static fn (ResolvedComponent $entry): bool => $entry->isAttributeCollection()));
    }

    /**
     * @param  array<string, array<array-key, mixed>>  $revealed
     * @return array{bool, mixed}
     */
    public function retainedValue(string $path, FormState $state, array $revealed): array
    {
        if (! array_key_exists($path, $this->browser)) {
            return [false, null];
        }

        // A replacement row can reuse the previous row's key without owning its edits.
        $parent = $path;

        while (($separator = strrpos($parent, '.')) !== false) {
            $key = substr($parent, $separator + 1);
            $parent = substr($parent, 0, $separator);

            if (isset($revealed[$parent]) && ! isset($revealed[$parent][$key])) {
                return [false, null];
            }

            $selector = $parent . '._record';

            if ($selector !== $path && $state->get($selector) !== ($this->browser[$selector] ?? null)) {
                return [false, null];
            }

            if (array_any($this->fields[$parent] ?? [], static fn (ResolvedComponent $entry): bool => $entry->component instanceof Field && $entry->component->getItemIdentity() === 'type')) {
                $selector = "{$parent}.{$key}.type";

                if ($selector !== $path && $state->get($selector) !== ($this->browser[$selector] ?? null)) {
                    return [false, null];
                }
            }
        }

        return [true, $this->browser[$path]];
    }
}
