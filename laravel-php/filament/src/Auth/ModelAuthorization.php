<?php

namespace Filament\Auth;

use Closure;
use Filament\Context;
use Filament\Resources\Record;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use ReflectionMethod;
use ReflectionProperty;

/** @internal */
class ModelAuthorization
{
    /** @param class-string<Model | Record> | Model | Record $subject */
    public static function inspect(string $ability, string | Model | Record $subject, ?Closure $callback): Response
    {
        return self::inspectFor(Context::currentUser(), $ability, $subject, $callback);
    }

    /** @param class-string<Model | Record> | Model | Record $subject */
    public static function inspectFor(?Authenticatable $user, string $ability, string | Model | Record $subject, ?Closure $callback = null): Response
    {
        $gate = Gate::forUser($user);
        $policy = $gate->getPolicyFor($subject);

        if (is_object($policy) && method_exists($policy, $ability)) {
            $response = $gate->inspect($ability, $subject);
        } else {
            // Honor `Gate::before()` without reporting a policy evaluation when the method is missing.
            try {
                $result = new ReflectionMethod($gate, 'callBeforeCallbacks')->invoke($gate, $user, $ability, [$subject]);
            } catch (AuthorizationException $exception) {
                return $exception->toResponse();
            }

            if (($result !== null) && (! $result)) {
                $denial = new ReflectionProperty($gate, 'defaultDenialResponse')->getValue($gate);

                return $denial instanceof Response ? $denial : Response::deny();
            }

            $response = $result instanceof Response ? $result : Response::allow();
        }

        if ($response->denied() || ($callback === null)) {
            return $response;
        }

        try {
            $result = $callback();
        } catch (AuthorizationException $exception) {
            return $exception->toResponse();
        }

        if ($result instanceof Response) {
            return $result;
        }

        return $result === true ? $response : Response::deny();
    }
}
