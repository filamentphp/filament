<?php

namespace Filament\Resources\Concerns;

use Filament\Models\TenantOwnership;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

trait BelongsToTenant
{
    protected bool $isScopedToTenant = true;

    protected ?string $tenantOwnershipRelationshipName = null;

    public function scopeToTenant(bool $condition = true): static
    {
        $this->isScopedToTenant = $condition;

        return $this;
    }

    public function isScopedToTenant(): bool
    {
        return $this->isScopedToTenant;
    }

    public function tenantOwnershipRelationshipName(?string $name): static
    {
        $this->tenantOwnershipRelationshipName = $name;

        return $this;
    }

    public function getTenantOwnershipRelationshipName(): string
    {
        return $this->tenantOwnershipRelationshipName ?? Panel::fromRequest(request())->getTenantOwnershipRelationshipName($this->getModel());
    }

    /** @internal */
    public function getListTenantColumn(Panel $panel): string | false | null
    {
        if (! $panel->hasTenancy() || ! $this->isScopedToTenant()) {
            return null;
        }

        $model = app($this->getModel());

        if ($model::class === $panel->getTenantModel()) {
            return $model->getKeyName();
        }

        // Observers can run outside a panel request. Supply its default without changing the shared resource.
        $resource = clone $this;
        $resource->tenantOwnershipRelationshipName ??= $panel->getTenantOwnershipRelationshipName($model::class);
        $name = $resource->getTenantOwnershipRelationshipName();
        $relationship = $model->isRelation($name) ? $model->{$name}() : null;

        if (! $relationship instanceof BelongsTo || $relationship instanceof MorphTo || ($relationship->getRelated()::class !== $panel->getTenantModel()) || ($relationship->getOwnerKeyName() !== $relationship->getRelated()->getKeyName())) {
            return false;
        }

        return $relationship->getForeignKeyName();
    }

    /** @param Builder<Model> $query */
    private function prepareTenantQuery(Builder $query): ?TenantOwnership
    {
        $id = request()->route('filamentPanel');
        $panel = is_string($id) ? ($this->panels[$id] ?? null) : null;

        if ($panel === null) {
            foreach ($this->panels as $registered) {
                abort_if($this->isScopedToTenant() && $registered->hasTenancy(), 403);
            }

            return null;
        }

        if (! $panel->hasTenancy()) {
            return null;
        }

        // @phpstan-ignore filament.directQuery (The resource's own ownership rule replaces the model default, including for shared resources.)
        $query->withoutGlobalScope($panel->getTenancyScopeName());

        if (! $this->isScopedToTenant()) {
            return null;
        }

        $tenant = request()->attributes->get('filament.tenant');

        if (! $tenant instanceof Model) {
            abort(403);
        }

        return new TenantOwnership($tenant, $this->getTenantOwnershipRelationshipName());
    }
}
