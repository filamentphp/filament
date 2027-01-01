<?php

namespace App\Filament;

use App\Models\Organization;
use App\Models\User;
use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Lang;

enum MembershipAttribute: string implements HasAttribute
{
    case Role = 'role';

    public function getAttribute(): Attribute
    {
        return Attribute::make($this)
            ->label(static fn (): string => Lang::string('Role'))
            ->rules(['required', 'string'])
            ->options(static fn (): array => ['manager' => Lang::string('Manager'), 'contributor' => Lang::string('Contributor')])
            ->authorizeUpdate(static fn (User $user, ?Organization $record): Response => $user->is_admin && $record?->user_id === $user->id ? Response::allow() : Response::deny());
    }
}
