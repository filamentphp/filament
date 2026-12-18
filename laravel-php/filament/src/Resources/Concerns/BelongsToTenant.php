<?php

namespace Filament\Resources\Concerns;

use Filament\Models\TenantOwnership;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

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
