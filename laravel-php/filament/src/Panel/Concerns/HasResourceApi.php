<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Http\ActionController;
use Filament\Http\AuthenticatePanel;
use Filament\Http\JsonApi;
use Filament\Http\OpenApiController;
use Filament\Http\RequireApiUser;
use Filament\Http\RequireJson;
use Filament\Http\ResourceController;
use Filament\Http\SetUpPanel;
use Filament\Page;
use Filament\Resources\Api;
use Filament\Resources\Resource;
use Illuminate\Support\Facades\Route;
use LogicException;

trait HasResourceApi
{
    /** @var list<string> */
    protected array $apiMiddleware = [];

    /** @var array<string, Api> */
    private array $resourceApis = [];

    /** @var array<string, array<string, Action>> */
    private array $apiActions = [];

    /** @var array<string, array<string, CreateAction | EditAction | DeleteAction>> */
    private array $apiWrites = [];

    /** @var list<string> */
    private array $browserPathsUnderApi = [];

    protected bool $hasOpenApi = false;

    /** @var (Closure(array<string, mixed>): array<string, mixed>) | null */
    protected ?Closure $modifyOpenApiUsing = null;

    public function openApi(bool $condition = true): static
    {
        $this->hasOpenApi = $condition;

        return $this;
    }

    /** @param (Closure(array<string, mixed>): array<string, mixed>) | null $callback */
    public function modifyOpenApiUsing(?Closure $callback): static
    {
        $this->modifyOpenApiUsing = $callback;

        return $this;
    }

    /**
     * @return list<string>
     *
     * @internal
     */
    public function getOpenApiResourceSlugs(): array
    {
        abort_unless($this->hasOpenApi, 404);

        return array_map(strval(...), array_keys($this->resourceApis));
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     *
     * @internal
     */
    public function modifyOpenApi(array $document): array
    {
        return $this->modifyOpenApiUsing === null ? $document : ($this->modifyOpenApiUsing)($document);
    }

    /** @param list<string> $middleware */
    public function apiMiddleware(array $middleware): static
    {
        $this->apiMiddleware = [...$this->apiMiddleware, ...$middleware];

        return $this;
    }

    private function registerResourceApi(string $slug, Resource $resource): void
    {
        $api = $resource->resolveApi();
        $source = $resource->getSource();

        if ($api->isEnabled() && $source !== null) {
            foreach (array_keys($api->getWriteRoutes()) as $operation) {
                $source->requireWrite($operation);
            }

            if (! $source->hasRecord()) {
                $api->record(false);
            }

            if (! $source->hasDefaultList()) {
                $api->defaultList(false);
            }
        }

        foreach ($resource->getRegisteredActionNames() as $name) {
            $action = $resource->getAction($name);
            $exposed = $api->isEnabled() && $action->getApi() !== null;

            if ($action->isReadIdentifierRequired() || $exposed) {
                $action->prepareRecordAction();
            }

            if ($exposed) {
                $this->apiActions[$slug][$name] = $action;
            }
        }

        if (! $api->isEnabled()) {
            return;
        }

        foreach ([$this->id, $slug, ...$api->getLists(), ...array_keys($this->apiActions[$slug] ?? [])] as $segment) {
            if (! preg_match('/\A[a-zA-Z0-9_-]+\z/', (string) $segment)) {
                throw new LogicException("Invalid resource API path segment [{$segment}].");
            }
        }

        if (! JsonApi::isMember($slug)) {
            throw new LogicException("Invalid JSON:API resource type [{$slug}].");
        }

        $names = [];

        foreach ($api->getLists() as $name) {
            if (isset($names[$name]) || ! isset($resource->getLists()[$name])) {
                throw new LogicException("Unknown or duplicate API list [{$name}] on resource [{$slug}].");
            }

            $names[$name] = true;
        }

        if (! $resource->hasDeclaredAttributes()) {
            $api->record(false)->defaultList(false)->lists([])->only([])->create(false)->update(false);
        } elseif ($api->hasDefaultList() && ($resource->withoutTableDefaults($resource->getList(...)) === null)) {
            $api->defaultList(false);
        }

        foreach ($api->getWriteRoutes() as $operation => $route) {
            $this->apiWrites[$slug][$operation] = $this->resolveWriteAction($resource, $slug, $operation, $route['action'], 'route');
        }

        if (($api->getRoutes() !== []) || isset($this->apiActions[$slug]) || isset($this->apiWrites[$slug])) {
            $this->resourceApis[$slug] = $api;
        }
    }

    /** @param array<string, bool> $slugs */
    private function validateResourceApiPaths(array $slugs): void
    {
        $this->browserPathsUnderApi = [];

        if (isset($this->authPages['login'])) {
            unset($slugs['logout']); // POST only.
        }

        if ($this->pages !== []) {
            $slugs[''] = true;
        }

        $pages = array_flip(array_map(static fn (Page $page): string => $page->getSlug(), $this->pages));

        foreach (array_keys($slugs) as $slug) {
            $paths = [rtrim($this->path, '/') . ($slug === '' ? '' : "/{$slug}")];

            // Pages on a tenant panel also live under the tenant route.
            if (($slug === '' || isset($pages[$slug])) && $this->hasTenancy() && ! $this->hasTenantDomain()) {
                $paths[] = rtrim($this->tenantRoutePath($this->path), '/') . ($slug === '' ? '' : "/{$slug}");
            }

            foreach ($paths as $path) {
                if (str_starts_with($path, '/api/')) {
                    $this->browserPathsUnderApi[] = $path;
                }
            }
        }

        if ($this->hasOpenApi && ! preg_match('/\A[a-zA-Z0-9_-]+\z/', $this->id)) {
            throw new LogicException("Invalid resource API path segment [{$this->id}].");
        }

        if ((! $this->hasOpenApi) && ($this->browserPathsUnderApi === []) && ($this->resourceApis === [])) {
            return;
        }

        $this->checkApiOverlap($this->browserPathsUnderApi);

        /** @var self $panel */
        foreach (app()->tagged('filament.api-panels') as $panel) {
            $this->checkApiOverlap($panel->browserPathsUnderApi);
            $panel->checkApiOverlap($this->browserPathsUnderApi);
        }

        app()->tag('filament.panels.' . $this->id, 'filament.api-panels');
    }

    /** @param list<string> $paths */
    private function checkApiOverlap(array $paths): void
    {
        $prefix = "/api/{$this->id}/";
        $tenantPrefix = trim($this->getTenantRoutePrefix() ?? '', '/');
        // Path-based tenancy puts any tenant segment between the panel ID and the API route.
        $hasTenantSegment = $this->hasTenancy() && ! $this->hasTenantDomain();

        if ($hasTenantSegment && ($tenantPrefix !== '')) {
            $prefix .= "{$tenantPrefix}/";
        }

        foreach ($paths as $path) {
            if (! str_starts_with($path, $prefix)) {
                continue;
            }

            if ($hasTenantSegment) {
                [$tenant, $route] = explode('/', substr($path, strlen($prefix)), 2) + [1 => null];

                if (($tenant === '') || ($route === null)) {
                    continue;
                }

                $path = $prefix . $route;
            }

            if ($this->hasOpenApi && ($path === $prefix . 'openapi.json')) {
                throw new LogicException("Panel path [{$path}] overlaps the OpenAPI document.");
            }

            [$resource, $key, $list] = explode('/', substr($path, strlen($prefix)), 3) + [1 => null, 2 => null];
            $api = $this->resourceApis[$resource] ?? null;

            foreach ($this->apiWrites as $slug => $writes) {
                foreach ($writes as $operation => $action) {
                    $base = preg_replace('~\{[a-z][a-z0-9_]*\}~', '[^/]+', $this->apiWritePath((string) $slug, $action));
                    $target = $operation === 'create' ? '' : '/[^/]+';
                    $result = $action->hasResultAuthorization() ? '|/actions/' . $action->getKey() . '/results/[^/]+' : '';

                    if (preg_match("~^{$base}(?:{$target}{$result})$~", substr($path, strlen($prefix)))) {
                        throw new LogicException("Panel path [{$path}] overlaps a resource API route.");
                    }
                }
            }

            if ($api && match (true) {
                $key === null => $api->hasDefaultList(),
                $list === null => $api->hasRecord(),
                $key === 'actions' && preg_match('~^([^/]+)/results/[^/]+$~', $list, $matches) === 1 => ($this->apiActions[$resource][$matches[1]] ?? null)?->hasResultAuthorization(),
                str_starts_with($list, 'actions/') => isset($this->apiActions[$resource][substr($list, 8)]),
                default => ($key === 'lists') && in_array($list, $api->getLists(), true),
            }) {
                throw new LogicException("Panel path [{$path}] overlaps a resource API route.");
            }
        }
    }

    /** @internal */
    public function getResourceApi(string $slug): Api
    {
        return clone ($this->resourceApis[$slug] ?? abort(404));
    }

    /**
     * @return list<string>
     *
     * @internal
     */
    public function getApiActionNames(string $slug): array
    {
        return array_map(strval(...), array_keys($this->apiActions[$slug] ?? []));
    }

    /** @internal */
    public function getApiAction(string $slug, string $name): Action
    {
        return ($this->apiActions[$slug][$name] ?? abort(404))->copyForConfiguration();
    }

    /** @internal */
    public function getApiWriteAction(string $slug, string $operation): CreateAction | EditAction | DeleteAction
    {
        return ($this->apiWrites[$slug][$operation] ?? abort(404))->copyForConfiguration();
    }

    private function apiWritePath(string $slug, CreateAction | EditAction | DeleteAction $action): string
    {
        $relationship = $action->getParentRelationship();
        $parent = $relationship?->registration?->getParentResource($this);

        if (($relationship !== null) && (($parent === null) || ! $this->hasRegisteredResource($parent) || ! preg_match('/\A[a-zA-Z0-9_-]+\z/', $parent->getSlug()))) {
            throw new LogicException('Register the parent resource with a valid API slug on the same panel.');
        }

        // A nested resource writes under the same path as its reads, including a nested data source.
        return $this->resources[$slug]->getRoutePath($this);
    }

    /**
     * The resource's API settings for its agent tools, which don't need API routes.
     *
     * @internal
     */
    public function getResourceToolApi(string $slug): Api
    {
        $resource = $this->getResource($slug);

        if (! $resource->hasDeclaredAttributes()) {
            throw new LogicException("Agent tools on resource [{$slug}] need declared attributes.");
        }

        return $resource->resolveApi();
    }

    /**
     * The registered action that an agent tool runs to create or update a record.
     *
     * @internal
     */
    public function getResourceToolAction(string $slug, string $operation): CreateAction | EditAction
    {
        $class = $operation === 'create' ? CreateAction::class : EditAction::class;
        $resource = $this->getResource($slug);
        $action = $this->resolveWriteAction($resource, $slug, $operation, $class, 'agent tool');
        $registration = $action->getParentRelationship()?->registration;
        $hasParentArgument = ($registration !== null) && $this->hasRegisteredResource($registration->getParentResource($this))
            && array_key_exists($registration->getParentRouteParameterName($this), $resource->getParentRouteParameters($this));

        // As in the API, the write runs under the parent record, which the tool takes as an argument.
        if (($action->getParentRelationship() !== null) && ! $hasParentArgument) {
            throw new LogicException("The [{$operation}] agent tool on [{$slug}] can't run an action that belongs to a parent resource the tool has no argument for.");
        }

        return $action;
    }

    /**
     * @template TAction of CreateAction | EditAction | DeleteAction
     *
     * @param  class-string<TAction>  $class
     * @return TAction
     */
    private function resolveWriteAction(Resource $resource, string $slug, string $operation, string $class, string $interface): CreateAction | EditAction | DeleteAction
    {
        $action = $resource->getAction($class::getDefaultName());

        if (! $action instanceof $class) {
            throw new LogicException("The [{$operation}] {$interface} on [{$slug}] requires [{$class}].");
        }

        return $action;
    }

    /**
     * The middleware an agent tool call runs, as the API's tenant routes do without the API's own middleware.
     *
     * @return list<string>
     *
     * @internal
     */
    public function getResourceToolMiddleware(): array
    {
        return [...($this->plugins === [] ? [] : [SetUpPanel::class]), ...$this->middleware, ...($this->hasTenancy() ? $this->tenantMiddleware : [])];
    }

    private function registerResourceApiRoutes(): void
    {
        $middleware = ['api', ...($this->plugins === [] ? [] : [SetUpPanel::class]), ...$this->apiMiddleware, RequireApiUser::class, ...$this->middleware];

        if ($this->canAccessPanel !== null) {
            $middleware[] = AuthenticatePanel::class . ':api';
        }

        // On a tenant panel, the API follows the same tenant route, domain and
        // middleware as pages, outside page routing and its continuation signing.
        $prefix = $this->tenantRoutePath("api/{$this->id}");

        if ($this->hasOpenApi) {
            $this->tenantRoutes([RequireJson::class . ':openapi', ...$middleware])
                ->get("{$prefix}/openapi.json", OpenApiController::class)
                ->defaults('filamentPanel', $this->id)
                ->name("filament.{$this->id}.api.openapi");
        }

        foreach ($this->resourceApis as $slug => $api) {
            $this->tenantRoutes([RequireJson::class, ...$middleware])
                ->prefix($prefix)
                ->name("filament.{$this->id}.api.{$slug}.")
                ->group(function () use ($slug, $api): void {
                    $defaults = ['filamentPanel' => $this->id, 'filamentResource' => (string) $slug];
                    // A nested resource's routes follow each ancestor's slug and record.
                    $path = $this->resources[$slug]->getRoutePath($this);

                    foreach ($api->getRoutes() as $name => $route) {
                        Route::get($path . '/' . ltrim($route['path'], '/'), ['uses' => ResourceController::class, 'as' => $name])
                            ->setDefaults(isset($route['list']) ? [...$defaults, 'filamentList' => $route['list']] : $defaults);
                    }

                    foreach ($api->getWriteRoutes() as $operation => $route) {
                        $action = $this->apiWrites[$slug][$operation];
                        Route::match([$route['method']], $this->apiWritePath((string) $slug, $action) . '/' . ltrim($route['path'], '/'), ['uses' => ActionController::class, 'as' => $operation])
                            ->setDefaults([...$defaults, 'filamentWrite' => $operation]);

                        $name = $action->getKey();

                        if ($action->hasResultAuthorization() && ! isset($this->apiActions[$slug][$name])) {
                            Route::get($path . '/actions/' . $name . '/results/{requestId}', ['uses' => ActionController::class, 'as' => 'results.' . $name])
                                ->setDefaults([...$defaults, 'filamentWrite' => $operation]);
                        }
                    }

                    foreach ($this->apiActions[$slug] ?? [] as $name => $action) {
                        Route::post($path . '/{key}/actions/' . $name, ['uses' => ActionController::class, 'as' => 'actions.' . $name])
                            ->setDefaults([...$defaults, 'filamentAction' => (string) $name]);

                        if ($action->hasResultAuthorization()) {
                            Route::get($path . '/actions/' . $name . '/results/{requestId}', ['uses' => ActionController::class, 'as' => 'results.' . $name])
                                ->setDefaults([...$defaults, 'filamentAction' => (string) $name]);
                        }
                    }
                });
        }
    }
}
