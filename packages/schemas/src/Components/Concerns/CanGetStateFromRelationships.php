<?php

namespace Filament\Schemas\Components\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

trait CanGetStateFromRelationships
{
    protected ?bool $cachedHasMultipleStateRelationship = null;

    protected ?Relation $cachedStateRelationship = null;

    public function hasStateRelationship(Model $record): bool
    {
        return $this->getStateRelationship($record) instanceof Relation;
    }

    public function getStateRelationship(Model $record, ?string $statePath = null): ?Relation
    {
        if ($this->cachedStateRelationship instanceof Relation) {
            return $this->cachedStateRelationship;
        }

        if (blank($statePath) && (! str($this->getStateRelationshipPath())->contains('.'))) {
            return null;
        }

        $relationshipName = $statePath ?? $this->getStateRelationshipName(record: $record);

        if (blank($relationshipName)) {
            return null;
        }

        $relationship = null;

        foreach (explode('.', $relationshipName) as $nestedRelationshipName) {
            if ($record->hasAttribute($nestedRelationshipName)) {
                $relationship = null;

                break;
            }

            if (! $record->isRelation($nestedRelationshipName)) {
                $relationship = null;

                break;
            }

            $relationship = $record->{$nestedRelationshipName}();
            $record = $relationship->getRelated();
        }

        return $this->cachedStateRelationship = $relationship;
    }

    public function hasMultipleStateRelationship(Model $record): bool
    {
        if (isset($this->cachedHasMultipleStateRelationship)) {
            return $this->cachedHasMultipleStateRelationship;
        }

        $relationships = explode('.', $this->getStateRelationshipName(record: $record) ?? '');

        while (count($relationships)) {
            $currentRelationshipName = array_shift($relationships);

            $currentRelationshipValue = $record->getRelationValue($currentRelationshipName);

            if ($currentRelationshipValue instanceof Collection) {
                return $this->cachedHasMultipleStateRelationship = true;
            }

            if (! $currentRelationshipValue instanceof Model) {
                break;
            }

            if (! count($relationships)) {
                break;
            }

            $record = $currentRelationshipValue;
        }

        return $this->cachedHasMultipleStateRelationship = false;
    }

    /**
     * @param  array<string> | null  $relationships
     * @return array<Model>
     */
    public function getStateRelationshipResults(Model $record, ?array $relationships = null): array
    {
        $results = [];

        $relationships ??= explode('.', $this->getStateRelationshipName(record: $record));

        while (count($relationships)) {
            $currentRelationshipName = array_shift($relationships);

            $currentRelationshipValue = $record->getRelationValue($currentRelationshipName);

            if ($currentRelationshipValue instanceof Collection) {
                if (! count($relationships)) {
                    $results = [
                        ...$results,
                        ...$currentRelationshipValue->all(),
                    ];

                    continue;
                }

                foreach ($currentRelationshipValue as $valueRecord) {
                    $results = [
                        ...$results,
                        ...$this->getStateRelationshipResults(
                            $valueRecord,
                            $relationships,
                        ),
                    ];
                }

                break;
            }

            if (! $currentRelationshipValue instanceof Model) {
                break;
            }

            if (! count($relationships)) {
                $results[] = $currentRelationshipValue;

                break;
            }

            $record = $currentRelationshipValue;
        }

        return $results;
    }

    public function getStateRelationshipAttribute(?string $statePath = null, ?Model $record = null): string
    {
        $statePath ??= $this->getStateRelationshipPath();

        if ($record instanceof Model && filled($relationshipName = $this->getStateRelationshipName($statePath, $record))) {
            return (string) str($statePath)->after("{$relationshipName}.");
        }

        if (! str($statePath)->contains('.')) {
            return $statePath;
        }

        return (string) str($statePath)->afterLast('.');
    }

    public function getStateRelationshipName(?string $statePath = null, ?Model $record = null): ?string
    {
        $statePath ??= $this->getStateRelationshipPath();

        if (! str($statePath)->contains('.')) {
            return null;
        }

        if (! $record instanceof Model) {
            return (string) str($statePath)->beforeLast('.');
        }

        $statePathParts = explode('.', $statePath);
        array_pop($statePathParts);

        $relationshipParts = [];

        foreach ($statePathParts as $statePathPart) {
            if ($record->hasAttribute($statePathPart) || (! $record->isRelation($statePathPart))) {
                break;
            }

            $relationshipParts[] = $statePathPart;
            $record = $record->{$statePathPart}()->getRelated();
        }

        return filled($relationshipParts) ? implode('.', $relationshipParts) : null;
    }

    public function getStateRelationshipPath(): ?string
    {
        return $this->getStatePath(isAbsolute: false);
    }
}
