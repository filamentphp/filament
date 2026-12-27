<?php

namespace Filament\Resources\Pages\Concerns;

use Filament\Resources\ParentResourceRegistration;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Livewire\Attributes\Locked;
use Livewire\Mechanisms\HandleRequests\HandleRequests;

use function Filament\Support\original_request;

trait InteractsWithParentRecord
{
    protected bool $hasResolvedParentRecordForRequest = false;

    /**
     * @var array<class-string, Model>
     */
    protected array $resolvedParentRecords = [];

    #[Locked]
    public ?Model $parentRecord = null;

    #[Unexposed]
    public function bootInteractsWithParentRecord(): void
    {
        // Use the matched route, not the `X-Livewire` header, so page loads always resolve the parent record.
        if (app(HandleRequests::class)->isLivewireRoute()) {
            return;
        }

        $this->mountParentRecord();
    }

    #[Unexposed]
    public function hydrateInteractsWithParentRecord(): void
    {
        if (! static::getParentResource()) {
            return;
        }

        $this->authorizeParentRecordAccess();
    }

    #[Unexposed]
    public function mountParentRecord(): void
    {
        if ($this->hasResolvedParentRecordForRequest) {
            return;
        }

        $parentResourceRegistration = static::getResource()::getParentResourceRegistration();

        if (! $parentResourceRegistration) {
            $this->hasResolvedParentRecordForRequest = true;

            return;
        }

        $this->parentRecord = $this->resolveParentRecord($this->getParentRecordRouteParameters());

        $this->hasResolvedParentRecordForRequest = true;

        $this->authorizeParentRecordAccess();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getParentRecordRouteParameters(): array
    {
        return original_request()->route()?->parameters() ?? [];
    }

    protected function authorizeParentRecordAccess(): void
    {
        $parentResourceRegistration = static::getResource()::getParentResourceRegistration();

        while ($parentResourceRegistration) {
            $parentResource = $parentResourceRegistration->getParentResource();

            abort_unless($parentResource::canAccess(), 403);

            $parentResourceRegistration = $parentResource::getParentResourceRegistration();
        }
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    protected function resolveParentRecord(array $parameters): Model
    {
        $modifyQuery = fn (Builder $query): Builder => $query->useWritePdo();

        $parentResourceRegistration = static::getResource()::getParentResourceRegistration();
        $parentRecord = null;
        $parentResourceRegistrations = [];
        $hasParentRecordRouteParameters = false;

        while ($parentResourceRegistration) {
            $parentResourceRegistrations[] = $parentResourceRegistration;

            if (array_key_exists($parentResourceRegistration->getParentRouteParameterName(), $parameters)) {
                $hasParentRecordRouteParameters = true;
            }

            $parentResourceRegistration = $parentResourceRegistration->getParentResource()::getParentResourceRegistration();
        }

        if ((! $hasParentRecordRouteParameters) && $this->parentRecord instanceof Model) {
            $parentResource = $parentResourceRegistrations[0]->getParentResource();
            $parentRecordKey = filled($routeKeyName = $parentResource::getRecordRouteKeyName())
                ? $this->parentRecord->getAttribute($routeKeyName)
                : $this->parentRecord->getRouteKey();

            if ((! is_int($parentRecordKey)) && (! is_string($parentRecordKey))) {
                throw (new ModelNotFoundException)->setModel($parentResource::getModel());
            }

            $parentRecord = $parentResource::resolveRecordRouteBinding(
                $parentRecordKey,
                fn (Builder $query): Builder => $query->useWritePdo()->whereKey($this->parentRecord->getKey()),
            );

            if (($parentRecord === null)
                || ($parentRecord::class !== $this->parentRecord::class)
                || ((string) $parentRecord->getKey() !== (string) $this->parentRecord->getKey())) {
                throw (new ModelNotFoundException)->setModel($parentResource::getModel(), [$parentRecordKey]);
            }

            return $parentRecord;
        }

        if (count($parentResourceRegistrations)) {
            $parentResourceRegistrations = array_reverse($parentResourceRegistrations);
            $parentRecord = null;
            $previousParentResourceRegistration = null;

            foreach ($parentResourceRegistrations as $parentResourceRegistration) {
                $previousParentRecord = $parentRecord;

                $parentResource = $parentResourceRegistration->getParentResource();
                $parentRecordKey = $parameters[$parentResourceRegistration->getParentRouteParameterName()] ?? null;

                if ($parentRecordKey instanceof Model) {
                    $parentRecordKey = filled($routeKeyName = $parentResource::getRecordRouteKeyName())
                        ? $parentRecordKey->getAttribute($routeKeyName)
                        : $parentRecordKey->getRouteKey();
                }

                if ((! is_int($parentRecordKey)) && (! is_string($parentRecordKey))) {
                    throw (new ModelNotFoundException)->setModel($parentResource::getModel());
                }

                $parentRecord = $parentResource::resolveRecordRouteBinding(
                    $parentRecordKey,
                    $modifyQuery,
                );

                if ($parentRecord === null) {
                    throw (new ModelNotFoundException)->setModel($parentResource::getModel(), [$parentRecordKey]);
                }

                $this->resolvedParentRecords[$parentResource] = $parentRecord;

                if ($previousParentRecord) {
                    $this->cacheParentRecordInInverseRelationship($previousParentResourceRegistration, $parentRecord, $previousParentRecord);
                }

                $modifyQuery = fn (Builder $query): Builder => $parentResourceRegistration->getChildResource()::scopeEloquentQueryToParent($query->useWritePdo(), $parentRecord);

                $previousParentResourceRegistration = $parentResourceRegistration;
            }
        }

        return $parentRecord;
    }

    protected function cacheParentRecordInInverseRelationship(ParentResourceRegistration $parentResourceRegistration, Model $record, Model $parentRecord): void
    {
        $inverseRelationshipName = $parentResourceRegistration->getInverseRelationshipName();

        // Only a defined `BelongsTo` inverse that already points at the parent can hold it. The parent relationship may include records whose inverse points at another record, and those load their real inverse instead. To-many inverses keep their real collections, and missing or other inverses are left alone.
        if (! $record->isRelation($inverseRelationshipName)) {
            return;
        }

        $inverseRelationship = $record->{$inverseRelationshipName}();

        if (! ($inverseRelationship instanceof BelongsTo)) {
            return;
        }

        if (! $inverseRelationship->is($parentRecord)) {
            return;
        }

        $record->setRelation($inverseRelationshipName, $parentRecord);
    }

    #[Unexposed]
    public function getParentRecord(): ?Model
    {
        return $this->parentRecord;
    }

    #[Unexposed]
    public function getParentRecordTitle(): string | Htmlable | null
    {
        $resource = static::getParentResource();

        if (! $resource::hasRecordTitle()) {
            return $resource::getTitleCaseModelLabel();
        }

        return $resource::getRecordTitle($this->getParentRecord());
    }

    #[Unexposed]
    public static function getParentResource(): ?string
    {
        return static::getResource()::getParentResourceRegistration()?->getParentResource();
    }
}
