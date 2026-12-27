<?php

namespace App\Filament;

use App\Models\User;
use Filament\Pages\Tenancy\RegisterTenant;
use Filament\Persistence\ModelPersistence;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Support\Str;

class RegisterOrganization extends RegisterTenant
{
    public function getLabel(): string
    {
        return 'Create workspace';
    }

    public function configurePersistence(ModelPersistence $persistence): ModelPersistence
    {
        return $persistence
            ->value('user_id', static fn (#[CurrentUser] User $user): int => $user->id)
            ->value('slug', static fn (): string => (string) Str::ulid());
    }
}
