<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Policies;

use Filament\Tests\Fixtures\Models\User;
use Illuminate\Database\Eloquent\Model;

class RelationshipActionsPolicy
{
    public function associate(User $user): bool
    {
        return false;
    }

    public function attach(User $user): bool
    {
        return false;
    }

    public function detach(User $user, Model $record): bool
    {
        return false;
    }

    public function detachAny(User $user): bool
    {
        return false;
    }

    public function dissociate(User $user, Model $record): bool
    {
        return false;
    }

    public function dissociateAny(User $user): bool
    {
        return false;
    }
}
