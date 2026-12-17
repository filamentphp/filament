<?php

namespace Filament\Panel\Concerns;

use Filament\Http\AuthenticatePanel;
use Filament\Http\JsonApi;
use Filament\Http\RequireApiUser;
use Filament\Http\RequireJson;
use Filament\Http\ResourceController;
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

    /** @var list<string> */
    private array $browserPathsUnderApi = [];

    /** @param list<string> $middleware */
    public function apiMiddleware(array $middleware): static
    {
        $this->apiMiddleware = [...$this->apiMiddleware, ...$middleware];

        return $this;
    }

    private function registerResourceApi(string $slug, Resource $resource): void
    {
        $api = $resource->resolveApi();

        if (! $api->isEnabled()) {
            return;
        }

        foreach ([$this->id, $slug, ...$api->getLists()] as $segment) {
            if (! preg_match('/\A[a-zA-Z0-9_-]+\z/', $segment)) {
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

        if ($api->hasDefaultList() && ($resource->getList() === null)) {
            $api->defaultList(false);
        }

        $this->resourceApis[$slug] = $api;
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

        foreach (array_keys($slugs) as $slug) {
            $path = rtrim($this->path, '/') . ($slug === '' ? '' : "/{$slug}");

            if (str_starts_with($path, '/api/')) {
                $this->browserPathsUnderApi[] = $path;
            }
        }

        if (($this->browserPathsUnderApi === []) && ($this->resourceApis === [])) {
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

        foreach ($paths as $path) {
            if (! str_starts_with($path, $prefix)) {
                continue;
            }

            [$resource, $key, $list] = explode('/', substr($path, strlen($prefix)), 3) + [1 => null, 2 => null];
            $api = $this->resourceApis[$resource] ?? null;

            if ($api && match (true) {
                $key === null => $api->hasDefaultList(),
                $list === null => $api->hasRecord(),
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

    private function registerResourceApiRoutes(): void
    {
        $middleware = [RequireJson::class, 'api', ...$this->apiMiddleware, RequireApiUser::class, ...$this->middleware];

        if ($this->canAccessPanel !== null) {
            $middleware[] = AuthenticatePanel::class . ':api';
        }

        foreach ($this->resourceApis as $slug => $api) {
            Route::middleware($middleware)
                ->prefix("api/{$this->id}/{$slug}")
                ->name("filament.{$this->id}.api.{$slug}.")
                ->group(function () use ($slug, $api): void {
                    $defaults = ['filamentPanel' => $this->id, 'filamentResource' => (string) $slug];

                    if ($api->hasDefaultList()) {
                        Route::get('/', ResourceController::class)->setDefaults($defaults)->name('index');
                    }

                    if ($api->hasRecord()) {
                        Route::get('{key}', ResourceController::class)->setDefaults($defaults)->name('show');
                    }

                    foreach ($api->getLists() as $name) {
                        Route::get("lists/{$name}", ResourceController::class)
                            ->setDefaults([...$defaults, 'filamentList' => $name])
                            ->name("lists.{$name}");
                    }
                });
        }
    }
}
