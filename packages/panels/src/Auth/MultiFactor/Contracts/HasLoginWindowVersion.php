<?php

namespace Filament\Auth\MultiFactor\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

interface HasLoginWindowVersion
{
    /**
     * Return a stable version of the enrolled factor, changing whenever its
     * credentials or configuration change. A null version requires MFA.
     */
    public function getLoginWindowVersion(Authenticatable $user): ?string;
}
