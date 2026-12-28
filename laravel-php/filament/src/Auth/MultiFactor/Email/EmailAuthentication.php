<?php

namespace Filament\Auth\MultiFactor\Email;

use Filament\Auth\MultiFactor\Email\Contracts\EmailCodeProvider;
use LogicException;

class EmailAuthentication
{
    public static function make(): static
    {
        return app(static::class);
    }

    /** @internal */
    public function getProvider(): EmailCodeProvider
    {
        if (! app()->bound(EmailCodeProvider::class)) {
            throw new LogicException('Bind `EmailCodeProvider` to your application’s email code service to use email authentication.');
        }

        return app(EmailCodeProvider::class);
    }
}
