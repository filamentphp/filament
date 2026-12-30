<?php

namespace Filament\Resources\Concerns;

use Closure;
use Filament\Resources\Attribute;
use Filament\Resources\InvalidSelection;
use Filament\Resources\ListSelection;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Grouping\Group;
use InvalidArgumentException;

trait GroupsRecords
{
    /** @var list<string | Group> | Closure | null */
    protected array | Closure | null $groups = null;

    /** @var array{string | Group | Closure | null, string | Closure | null} | null */
    protected ?array $defaultGroup = null;

    /** @param list<string | Group> | Closure $groups */
    public function groups(array | Closure $groups): static
    {
        $this->groups = $groups;

        return $this;
    }

    public function defaultGroup(string | Group | Closure | null $group, string | Closure | null $direction = 'asc'): static
    {
        $this->defaultGroup = [$group, $direction];

        return $this;
    }

    /** @return array<string, Group> */
    public function getGroups(): array
    {
        return $this->resolveGroups(is_array($this->groups) && ! $this->isNarrowed ? [] : ($this->defaults?->getGroups() ?? []));
    }

    /**
     * @param  array<string, Group>  $source
     * @return array<string, Group>
     */
    private function resolveGroups(array $source): array
    {
        if ($this->groups === null) {
            return $source;
        }

        $definitions = $this->groups instanceof Closure
            ? $this->evaluate($this->groups, ['groups' => array_values(array_map(static fn (Group $group): Group => clone $group, $source))])
            : $this->groups;
        $groups = [];

        if (! is_array($definitions)) {
            throw new InvalidArgumentException('Return an array of groups.');
        }

        foreach ($definitions as $group) {
            $group = is_string($group) ? Group::make($group) : $group;

            if (! $group instanceof Group) {
                throw new InvalidArgumentException('Expected a group or group name.');
            }

            $groups[$group->getId()] = $group;
        }

        return $this->isNarrowed ? array_intersect_key($source, $groups) : $groups;
    }

    /** @return array{string | Group | null, 'asc' | 'desc'} */
    public function getDefaultGroup(): array
    {
        if ($this->defaultGroup === null) {
            return $this->defaults?->getDefaultGroup() ?? [null, 'asc'];
        }

        [$group, $direction] = $this->defaultGroup;
        $direction = ($direction instanceof Closure ? $this->evaluate($direction) : $direction) ?? 'asc';

        if (! is_string($direction) || ! in_array($direction = strtolower($direction), ['asc', 'desc'], true)) {
            throw new InvalidArgumentException('Invalid default grouping direction.');
        }

        $group = $group instanceof Closure ? $this->evaluate($group, compact('direction')) : $group;

        if ($group !== null && ! is_string($group) && ! $group instanceof Group) {
            throw new InvalidArgumentException('Return a group, group name or null.');
        }

        return [$group, $direction];
    }

    /**
     * @param  Closure(array<string, Attribute>): array<string, Attribute> | null  $groupAttributes
     * @param  list<string> | null  $only
     */
    private function selectGrouping(ListSelection $selection, ?string $grouping, ?string $direction, ?Closure $groupAttributes, ?array $only): void
    {
        if ($direction !== null && (blank($grouping) || ! in_array($direction, ['asc', 'desc'], true))) {
            throw new InvalidSelection('groupingDirection');
        }

        $source = $this->isNarrowed ? ($this->defaults ?? $this) : $this;
        $groups = $source->getGroups();
        [$default, $defaultDirection] = $source->getDefaultGroup();
        $id = $default instanceof Group ? $default->getId() : $default;
        $fixed = ($id !== null) && ! isset($groups[$id]);

        if ($fixed) {
            $groups[$id] = $default instanceof Group ? $default : Group::make($id);
        }

        if ($this->isNarrowed) {
            $groups = $this->resolveGroups($groups);

            if ($this->defaultGroup !== null) {
                [$default, $defaultDirection] = $this->getDefaultGroup();
                $id = $default instanceof Group ? $default->getId() : $default;
            }
        }

        if ($selection->paginationMode === PaginationMode::Cursor) {
            if ($grouping === null && $id !== null && isset($groups[$id])) {
                throw new InvalidArgumentException('Cursor pagination does not support grouping.');
            }

            $groups = [];
        }

        $requested = [];

        foreach ($groups as $group) {
            $column = $group->getColumn();
            $requested[$column] = $selection->attributes[$column] ?? Attribute::make($column);
        }

        $attributes = $selection->attributes;

        if ($requested && $groupAttributes !== null) {
            $attributes = $groupAttributes($requested);

            foreach ([$only, $this->hasExplicitOnly() ? $this->getOnly() : null, $this->isNarrowed && $source->hasExplicitOnly() ? $source->getOnly() : null] as $allowed) {
                if ($allowed !== null) {
                    $attributes = array_intersect_key($attributes, array_flip($allowed));
                }
            }
        }

        $selection->groups = array_filter($groups, static fn (Group $group): bool => isset($attributes[$group->getColumn()]));

        if ($grouping !== null && $grouping !== '' && ! isset($selection->groups[$grouping])) {
            throw new InvalidSelection('grouping');
        }

        $selection->grouping = $selection->groups[$grouping ?? $id] ?? null;

        if ($selection->grouping !== null) {
            // Keep private column requirements and provider extras out of grouping callbacks.
            $column = $selection->grouping->getColumn();
            $selection->groupingInputs = [$column => $attributes[$column]] + $selection->attributes;
            $selection->groupingDirection = $direction ?? ($grouping === null ? $defaultDirection : 'asc');
        }

        $selection->fixedGrouping = $fixed && isset($selection->groups[$id]);
    }
}
