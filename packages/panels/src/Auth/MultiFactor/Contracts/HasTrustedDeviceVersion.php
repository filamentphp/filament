<?php

namespace Filament\Auth\MultiFactor\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

interface HasTrustedDeviceVersion
{
    /**
     * Return a stable version that changes whenever the factor's credentials or configuration change.
     * Returning null requires a multi-factor challenge.
     */
    public function getTrustedDeviceVersion(Authenticatable $user): ?string;
}
