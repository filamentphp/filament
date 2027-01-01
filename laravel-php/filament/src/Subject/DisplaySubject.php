<?php

namespace Filament\Subject;

use Closure;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Resources\Resource;
use Filament\Schemas\ResolvedComponent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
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

    /** @var array<string, list<self>> */
    public array $items = [];

    /**
     * @param  Closure(list<string>|null): array<string, mixed>  $read
     * @param  (Closure(): (object | null)) | null  $record
     * @param  class-string<Model> | null  $model
     */
    public function __construct(
        private readonly Closure $read,
        private readonly ?Closure $record = null,
        private readonly ?Resource $resource = null,
        public readonly ?string $model = null,
    ) {}

    public function canViewRelationship(string $name): bool
    {
        return ($record = $this->getRecord()) instanceof Model && $this->resource?->canViewRelationship($record, $name);
    }

    /** @return array{bool, mixed} */
    public function fieldValue(Context $context, ResolvedComponent $entry): array
    {
        /** @var Field $field */
        $field = $entry->component;

        if (! $field->canPreserveValue($context) || $field->getAttributeViewResponse($context)->denied()) {
            return [false, null];
        }

        $record = $context->getSubject();

        if ($record instanceof Model && ($configuration = $field->getRelationship($record::class)) !== null && $this->resource !== null) {
            $name = $configuration['name'];
            $records = $configuration['mapping']->getDisplayRecords($context, $record, $name);
            $this->items[$entry->path] = array_map(fn (Model $item): self => $this->resource->getViewItem($record, $name, $item), $records);

            // Only the row positions go into form state. The records stay on the server.
            return [true, array_fill(0, count($records), [])];
        }

        $association = $field->getAssociation();
        $relationship = $record instanceof Model ? $association?->getOptionRelationship($context, $record) : null;

        if ($relationship instanceof BelongsToMany) {
            $allowed = $record === $this->getRecord() && $this->resource?->canViewRelationship($record, $relationship->getRelationName(), $relationship->getRelatedKeyName());

            return [true, $allowed ? $association->getLinkedOptionKeys($context, $relationship) : []];
        }

        $path = $relationship?->getForeignKeyName() ?? $field->getAttribute();

        foreach (array_reverse($entry->getStateAncestors()) as $ancestor) {
            if ($ancestor->isCollectionField()) {
                break;
            }

            if (($parent = $ancestor->component->getRelationship()) !== null) {
                $path = $parent['name'] . '.' . $path;
            }
        }

        $data = $this->read([$path]);
        $value = Arr::get($data, $path);

        if ($value !== null && $relationship !== null && ! in_array($value, $association->getLinkedOptionKeys($context, $relationship), true)) {
            $value = null;
        }

        return [Arr::has($data, $path), $value];
    }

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

            if ($paths === []) {
                return;
            }

            $this->requested += array_fill_keys($paths, true);
        }

        $this->values += ($this->read)($paths);
    }
}
