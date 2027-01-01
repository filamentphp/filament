<?php

declare(strict_types=1);

namespace Filament\Models\Contracts;

use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

interface HasTenants
{
    public function canAccessTenant(Model $tenant): bool;

    /** @return array<array-key, Model> | Collection<array-key, Model> */
    public function getTenants(Panel $panel): array | Collection;
}
