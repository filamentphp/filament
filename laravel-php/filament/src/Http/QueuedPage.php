<?php

namespace Filament\Http;

use Closure;
use Filament\Actor;
use Filament\Context;
use Filament\Panel;
use Filament\Schemas\ComponentOrigin;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\NullDispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request as RequestFacade;
use Illuminate\Support\Traits\Localizable;
use RuntimeException;

/** @internal */
class QueuedPage
{
    use Localizable;

    /** @return array<string, string | array<string, string> | null> */
    public static function capture(Context $context): array
    {
        $request = $context->request;
        $user = $request->user();

        if (! $user instanceof Authenticatable) {
            abort(401);
        }

        $actor = Actor::user($user);
        $tenant = $request->attributes->get('filament.tenant');
        $tenant = $tenant instanceof Model ? $tenant : null;
        /** @var ?string $key */
        $key = $request->route()?->originalParameter('tenant');

        return [
            ...self::origin($context),
            'panel' => Panel::fromRequest($request)->getId(),
            'guard' => $actor->guard,
            'requesterType' => $actor->type,
            'requesterId' => $actor->name,
            'tenant' => $key,
            'tenantType' => $tenant?->getMorphClass(),
            'tenantId' => self::tenantId($tenant),
            'locale' => app()->getLocale(),
        ];
    }

    /** @return array{route: string, page: string, record: ?string, parents?: array<string, string>, query: string} */
    public static function origin(Context $context): array
    {
        return [...ComponentOrigin::capturePage($context), 'query' => $context->request->server->getString('QUERY_STRING')];
    }

    private static function tenantId(?Model $tenant): ?string
    {
        if ($tenant === null) {
            return null;
        }

        $key = $tenant->getKey();

        return is_string($key) || is_int($key) ? (string) $key : abort(404);
    }

    /**
     * Only restore server-stored identities. The caller must still authorize the page and operation.
     *
     * @param  array<string, mixed>  $identity
     * @param  Closure(Context, Authenticatable): void  $run
     */
    public static function run(array $identity, Closure $run): void
    {
        $panel = $identity['panel'] ?? null;
        $tenant = $identity['tenant'] ?? null;
        $locale = $identity['locale'] ?? null;

        if (! is_string($panel) || ! is_string($locale) || (! is_string($tenant) && ! is_int($tenant) && $tenant !== null)) {
            abort(404);
        }

        self::onPage($panel, $identity, $tenant === null ? null : (string) $tenant, static function (Request $request, Panel $panel) use ($identity, $locale, $run): void {
            app(self::class)->withLocale($locale, static fn () => self::asRequester($request, $panel, $identity, $run));
        });
    }

    /**
     * @param  array<string, mixed>  $origin
     * @param  Closure(Request, Panel): void  $run
     */
    public static function onPage(string $panel, array $origin, ?string $tenant, Closure $run): void
    {
        $page = $origin['page'] ?? null;
        $record = $origin['record'] ?? null;
        $routes = app(Router::class)->getRoutes();

        if (! is_string($page) || (str_contains($page, '{record}') ? ! is_string($record) : $record !== null)) {
            abort(404);
        }

        $isPage = static fn (Route $route): bool => ($route->defaults['filamentPanel'] ?? null) === $panel && ($route->defaults['filamentPage'] ?? null) === $page;
        $registered = is_string($origin['route'] ?? null) ? $routes->getByName($origin['route']) : array_find($routes->get('GET'), $isPage);
        $name = $registered?->getName() ?? abort(404);
        abort_unless($isPage($registered), 404);

        $query = $origin['query'] ?? '';

        if (! is_string($query)) {
            abort(404);
        }

        // A nested page carries its parents, which the worker verifies again like any request.
        $parents = ComponentOrigin::parentsFrom($origin['parents'] ?? []) ?? abort(404);

        $request = Request::create(route($name, [...$parents, ...array_filter(['tenant' => $tenant, 'record' => $record], is_string(...))]) . ($query === '' ? '' : '?' . $query));
        $route = (clone $registered)->bind($request);
        abort_unless($route->matches($request) && $route->parameter('tenant') === $tenant && $route->parameter('record') === $record && (ComponentOrigin::parentParameters($route) === $parents), 404);
        abort_if($record !== null && ! ComponentOrigin::matches(request(), $request, $name), 404);
        $request->setRouteResolver(static fn (): Route => $route);

        // Policies, route parameters and tenancy scopes all read the container's current request.
        $previous = request();
        $resolver = $previous->getUserResolver();

        try {
            RequestFacade::swap($request);
            $run($request, Panel::fromRequest($request));
        } finally {
            RequestFacade::swap($previous);
            $previous->setUserResolver($resolver);
        }
    }

    /**
     * @param  array<string, mixed>  $identity
     * @param  Closure(Context, Authenticatable): void  $run
     */
    private static function asRequester(Request $request, Panel $panel, array $identity, Closure $run): void
    {
        $driver = $identity['guard'] ?? null;

        if (! is_string($driver)) {
            abort(404);
        }

        $previousDriver = Auth::getDefaultDriver();
        $resolver = Auth::userResolver();
        $guard = Auth::guard($driver);
        $previous = $guard->hasUser() ? $guard->user() : null;
        $events = $guard instanceof SessionGuard ? $guard->getDispatcher() : null;

        if (! method_exists($guard, 'forgetUser')) {
            throw new RuntimeException('Queued pages require a guard that can forget the requester.');
        }

        try {
            Auth::shouldUse($driver);

            // Restoring a requester is not a new sign-in.
            if ($guard instanceof SessionGuard && $events !== null) {
                $guard->setDispatcher(new NullDispatcher($events));
            }

            $user = self::refreshRequester($request, $identity, boot: $panel);
            $tenant = $panel->hasTenancy() ? $panel->identifyTenant($request) : null;
            abort_unless($tenant?->getMorphClass() === $identity['tenantType'] && self::tenantId($tenant) === $identity['tenantId'], 404);

            if ($tenant !== null) {
                self::bindTenant($request, $tenant);
            }

            $run(app(Context::class, ['request' => $request]), $user);
        } finally {
            Auth::setDefaultDriver($previousDriver);
            Auth::resolveUsersUsing($resolver);

            if ($previous === null) {
                $guard->forgetUser();
            } else {
                $guard->setUser($previous);
            }

            if ($guard instanceof SessionGuard && $events !== null) {
                $guard->setDispatcher($events);
            }
        }
    }

    /** @param array<string, mixed> $identity */
    public static function refreshRequester(Request $request, array $identity, ?Panel $boot = null): Authenticatable
    {
        $driver = Auth::getDefaultDriver();
        $id = $identity['requesterId'] ?? null;

        if ($driver !== $identity['guard'] || ! is_string($id)) {
            abort(404);
        }

        $provider = config()->string("auth.guards.{$driver}.provider");
        $user = Auth::createUserProvider($provider)?->retrieveById($id);

        if (! $user || ($user instanceof Model && ! $user->exists)) {
            abort(404);
        }

        $actor = Actor::user($user, $driver);
        abort_unless($actor->type === $identity['requesterType'] && $actor->name === $id, 404);
        Auth::guard($driver)->setUser($user);
        $request->setUserResolver(Auth::userResolver());
        $boot?->bootPlugins();

        // Replay authorization without running session or other HTTP-only middleware in the worker.
        foreach (app(Router::class)->gatherRouteMiddleware($request->route() ?? abort(404)) as $middleware) {
            if ($middleware === AuthenticatePanel::class) {
                app(AuthenticatePanel::class)->handle($request, static fn () => response()->noContent(), 'api');
            } elseif (is_string($middleware) && str_starts_with($middleware, Authenticate::class . ':')) {
                abort_unless(in_array($driver, explode(',', substr($middleware, strlen(Authenticate::class) + 1)), true), 403);
            } elseif (is_string($middleware) && str_starts_with($middleware, Authorize::class . ':')) {
                app(Authorize::class)->handle($request, static fn () => response()->noContent(), ...explode(',', substr($middleware, strlen(Authorize::class) + 1)));
            }
        }

        return $user;
    }

    public static function bindTenant(Request $request, Model $tenant): void
    {
        $request->attributes->set('filament.tenant', $tenant);
        $request->attributes->set('filament.pageUrl', PageContinuation::url($request, $tenant));
        $request->route()?->setParameter('tenant', $tenant);
    }
}
