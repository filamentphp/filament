<?php

namespace Filament\Agents;

use Closure;
use Filament\Context;
use Filament\Panel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Laravel\Ai\Contracts\Tool;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

class ResourceTools
{
    public const OPERATIONS = ['read', 'list', 'create', 'update'];

    /** @param array<array-key, mixed> $resources */
    public function __construct(
        protected array $resources,
    ) {}

    /** @param array<string, list<string>> $resources */
    public static function make(array $resources): static
    {
        return app(static::class, ['resources' => $resources]);
    }

    /**
     * Returns the tools for the authenticated user in a panel, for a Laravel AI agent outside the panel's pages.
     *
     * @return list<Tool>
     */
    public function getTools(string | Panel $panel, ?Model $tenant = null): array
    {
        if (is_string($panel)) {
            $resolved = app()->bound("filament.panels.{$panel}") ? app("filament.panels.{$panel}") : null;
            $panel = $resolved instanceof Panel ? $resolved : throw new LogicException("Register panel [{$panel}] before using its agent tools.");
        }

        if ($panel->hasTenancy() !== ($tenant !== null)) {
            throw new LogicException($tenant === null ? "Pass the tenant for panel [{$panel->getId()}]." : "Panel [{$panel->getId()}] doesn't have tenancy.");
        }

        $user = Context::currentUser() ?? throw new AuthenticationException;
        $request = request()->duplicate();
        $route = new Route(['GET'], '', []);
        $route->bind($request);
        $route->setParameter('filamentPanel', $panel->getId());
        $request->setRouteResolver(static fn (): Route => $route);
        $request->setUserResolver(static fn (): Authenticatable => $user);

        if ($tenant !== null) {
            $route->setParameter('tenant', $tenant);
            $request->attributes->set('filament.tenant', $tenant);
        }

        $scope = (fn (Closure $callback): mixed => $this->scope($panel, $request, $user, $tenant, static fn (): mixed => $callback()));
        $context = app(Context::class, ['request' => $request]);

        return array_values($this->scope($panel, $request, $user, $tenant, fn (): array => $this->resolve($context, $scope)));
    }

    /**
     * Returns the tools the current user may use, by name.
     *
     * @param  (Closure(Closure(): mixed): mixed) | null  $scope
     * @return array<string, ResourceTool>
     *
     * @internal
     */
    public function resolve(Context $context, ?Closure $scope = null): array
    {
        $panel = Panel::fromRequest($context->request);
        $tools = [];
        $names = [];

        foreach ($this->resources as $slug => $operations) {
            if (! is_string($slug) || ! preg_match('/\A[a-zA-Z0-9_-]+\z/', $slug) || ! is_array($operations) || ! array_is_list($operations) || ! array_all($operations, static fn (mixed $operation): bool => in_array($operation, self::OPERATIONS, true)) || count(array_unique(array_filter($operations, is_string(...)))) !== count($operations)) {
                throw new LogicException('Agent resource tools map resource slugs to a list of `read`, `list`, `create` and `update`.');
            }

            $resource = $panel->getResource($slug);
            $api = $panel->getResourceToolApi($slug);

            // A nested resource's tools take each ancestor's key as an argument named after its route parameter.
            foreach (array_keys($resource->getParentRouteParameters($panel)) as $parameter) {
                if (in_array($parameter, ResourceTool::ARGUMENTS, true)) {
                    throw new LogicException("The agent tools on [{$slug}] can't take the parent argument [{$parameter}], because another argument has that name. Set `inverseRelationship()` on its parent registration.");
                }
            }

            // A data source decides which operations exist, as it does for the API.
            $source = $resource->getSource();

            foreach ($operations as $operation) {
                $lists = [null];

                if (in_array($operation, ['create', 'update'], true)) {
                    $source?->requireWrite($operation);
                    $panel->getResourceToolAction($slug, $operation);
                } elseif ($operation === 'read') {
                    if ($source?->hasRecord() === false) {
                        throw new LogicException("The `read` agent tool on [{$slug}] requires record lookups on its data source.");
                    }
                } else {
                    $lists = (($source?->hasDefaultList() ?? true) && ($resource->withoutTableDefaults($resource->getList(...)) !== null)) ? [null] : [];

                    foreach ($api->getLists() as $list) {
                        $lists[] = (isset($resource->getLists()[$list]) && preg_match('/\A[a-zA-Z0-9_-]+\z/', $list)) ? $list : throw new LogicException("Unknown or invalid API list [{$list}] on resource [{$slug}].");
                    }

                    if ($lists === []) {
                        throw new LogicException("Resource [{$slug}] has no list for its `list` agent tool.");
                    }
                }

                $allowed = $operation === 'create' ? $resource->canCreate() : $resource->canViewAny();

                foreach ($lists as $list) {
                    $tool = app(ResourceTool::class, ['context' => $context, 'slug' => $slug, 'operation' => $operation, 'list' => $list, 'scope' => $scope]);
                    $name = $tool->name();

                    if (isset($names[$name])) {
                        throw new LogicException("Agent resource tools use the name [{$name}] twice.");
                    }

                    $names[$name] = true;

                    if ($allowed) {
                        $tools[$name] = $tool;
                    }
                }
            }
        }

        return $tools;
    }

    /**
     * Checks the panel and tenant again, then runs the callback as if the panel served it.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    private function scope(Panel $panel, Request $request, Authenticatable $user, ?Model $tenant, Closure $callback): mixed
    {
        // As in the API, the access and email verification checks apply with `canAccessPanel()`.
        $verified = ! $panel->hasEmailVerification() || ($user instanceof MustVerifyEmail && ($user->hasVerifiedEmail() || ! $panel->isEmailVerificationRequired()));
        $model = $panel->getTenantModel();
        $member = ($tenant === null) || (($model !== null) && ($tenant instanceof $model) && $tenant->exists && method_exists($user, 'canAccessTenant') && ($user->canAccessTenant($tenant) === true));

        if ($panel->hasAccessCheck() && (! $panel->allowsAccess($user) || ! $verified)) {
            throw new AuthorizationException;
        }

        // As in the API, a tenant the user can't access is unknown.
        abort_unless($member, 404);

        $previous = app('request');
        app()->instance('request', $request);

        try {
            // The panel's shared and tenant middleware run as they do for the API.
            $results = [];
            $router = app('router');
            $response = new Pipeline(app())
                ->send($request)
                ->through($router instanceof Router ? $router->resolveMiddleware($panel->getResourceToolMiddleware()) : [])
                ->then(static function () use ($callback, &$results): Response {
                    $results[] = $callback();

                    return new Response;
                });

            if ($results === []) {
                $status = $response instanceof Response ? $response->getStatusCode() : 403;
                abort($status >= 400 ? $status : 403);
            }

            return $results[0];
        } finally {
            app()->instance('request', $previous);
        }
    }
}
