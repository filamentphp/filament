<?php

namespace Filament;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

class Actor
{
    public function __construct(
        public readonly string $kind,
        public readonly string $name,
        public readonly ?string $guard = null,
        public readonly ?string $type = null,
    ) {
        if (blank($name)) {
            throw new InvalidArgumentException('An actor needs an identifier.');
        }
    }

    public static function user(Authenticatable $user, ?string $guard = null): static
    {
        $id = $user->getAuthIdentifier();

        if (! is_string($id) && ! is_int($id)) {
            throw new InvalidArgumentException('A user needs a string or integer identifier.');
        }

        return app(static::class, ['kind' => 'user', 'name' => (string) $id, 'guard' => $guard ?? Auth::getDefaultDriver(), 'type' => $user instanceof Model ? $user->getMorphClass() : $user::class]);
    }

    public static function process(string $name): static
    {
        return app(static::class, ['kind' => 'process', 'name' => $name]);
    }

    public static function agent(string $name): static
    {
        return app(static::class, ['kind' => 'agent', 'name' => $name]);
    }
}
