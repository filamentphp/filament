<?php

declare(strict_types=1);

namespace Filament\Auth\MultiFactor\Email\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

interface EmailCodeProvider
{
    public function isEnabled(Authenticatable $user): bool;

    public function send(Authenticatable $user): void;

    public function verify(Authenticatable $user, string $code): bool;

    public function enable(Authenticatable $user): void;

    public function disable(Authenticatable $user): void;
}
