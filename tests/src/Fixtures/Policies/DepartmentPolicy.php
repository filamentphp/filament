<?php

namespace Filament\Tests\Fixtures\Policies;

use Filament\Tests\Fixtures\Models\Department;
use Filament\Tests\Fixtures\Models\User;
use Illuminate\Auth\Access\Response;

class DepartmentPolicy
{
    public function viewAny(User $user): bool | Response
    {
        app()->bindIf(self::class . '::viewAny', fn (): bool => true);

        return app(self::class . '::viewAny');
    }

    public function view(User $user, Department $department): bool | Response
    {
        app()->bindIf(self::class . '::view', fn (): bool => true);

        return app(self::class . '::view');
    }

    public function create(User $user): bool | Response
    {
        app()->bindIf(self::class . '::create', fn (): bool => true);

        return app(self::class . '::create');
    }

    public function update(User $user, Department $department): bool | Response
    {
        app()->bindIf(self::class . '::update', fn (): bool => true);

        return app(self::class . '::update');
    }

    public function delete(User $user, Department $department): bool | Response
    {
        app()->bindIf(self::class . '::delete', fn (): bool => true);

        return app(self::class . '::delete');
    }

    public function deleteAny(User $user): bool | Response
    {
        app()->bindIf(self::class . '::deleteAny', fn (): bool => true);

        return app(self::class . '::deleteAny');
    }

    public function restore(User $user, Department $department): bool | Response
    {
        app()->bindIf(self::class . '::restore', fn (): bool => true);

        return app(self::class . '::restore');
    }

    public function restoreAny(User $user): bool | Response
    {
        app()->bindIf(self::class . '::restoreAny', fn (): bool => true);

        return app(self::class . '::restoreAny');
    }

    public function forceDelete(User $user, Department $department): bool | Response
    {
        app()->bindIf(self::class . '::forceDelete', fn (): bool => true);

        return app(self::class . '::forceDelete');
    }

    public function forceDeleteAny(User $user): bool | Response
    {
        app()->bindIf(self::class . '::forceDeleteAny', fn (): bool => true);

        return app(self::class . '::forceDeleteAny');
    }

    public function replicate(User $user, Department $ticket): bool | Response
    {
        app()->bindIf(self::class . '::replicate', fn (): bool => true);

        return app(self::class . '::replicate');
    }
}
