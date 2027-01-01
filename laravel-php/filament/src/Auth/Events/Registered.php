<?php

declare(strict_types=1);

namespace Filament\Auth\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Queue\SerializesModels;

// Laravel's `Registered` listener would also send a link to the application's verification route.
class Registered
{
    use SerializesModels;

    public function __construct(
        protected Authenticatable $user,
    ) {}

    public function getUser(): Authenticatable
    {
        return $this->user;
    }
}
