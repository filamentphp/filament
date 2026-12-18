<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Context;
use Filament\Http\IdentifyTenant;
use Filament\Models\Contracts\HasDefaultTenant;
use Filament\Models\Contracts\HasTenants;
use Filament\Models\TenantOwnership;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteRegistrar;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use LogicException;

trait HasTenancy
{
    /** @var class-string<Model> | null */
    protected ?string $tenantModel = null;

    protected ?string $tenantSlugAttribute = null;

    protected ?string $tenantOwnershipRelationshipName = null;

    /** @var array<class-string<Model>, string | null> */
    protected array $tenantScopedModels = [];

    protected ?string $tenantDomain = null;

    protected ?string $tenantRoutePrefix = null;

    protected ?Closure $resolveTenantUsing = null;

    /** @var list<string> */
    protected array $tenantMiddleware = [];

    /** @param class-string<Model> | null $model */
    public function tenant(?string $model, ?string $slugAttribute = null, ?string $ownershipRelationship = null): static
    {
        $this->tenantModel = $model;
        $this->tenantSlugAttribute = $slugAttribute;
        $this->tenantOwnershipRelationshipName = $ownershipRelationship;

        return $this;
    }

    public function hasTenancy(): bool
    {
        return filled($this->getTenantModel());
    }

    /** @return class-string<Model> | null */
    public function getTenantModel(): ?string
    {
        return $this->tenantModel;
    }

    public function getTenantSlugAttribute(): ?string
    {
        return $this->tenantSlugAttribute ?? (Str::match('/\{tenant:(\w+)\}/', $this->getTenantDomain() ?? '') ?: null);
    }

    public function tenantRoutePrefix(?string $prefix): static
    {
        $this->tenantRoutePrefix = $prefix;

        return $this;
    }

    public function getTenantRoutePrefix(): ?string
    {
        return $this->tenantRoutePrefix;
    }

    public function hasTenantRoutePrefix(): bool
    {
        return filled($this->getTenantRoutePrefix());
    }

    public function tenantDomain(?string $domain): static
    {
        $this->tenantDomain = $domain;

        return $this;
    }

    public function getTenantDomain(): ?string
    {
        return $this->tenantDomain;
    }

    public function hasTenantDomain(): bool
    {
        return filled($this->getTenantDomain());
    }

    /** @param list<string> $middleware */
    public function tenantMiddleware(array $middleware): static
    {
        $this->tenantMiddleware = [...$this->tenantMiddleware, ...$middleware];

        return $this;
    }

    public function resolveTenantUsing(?Closure $callback): static
    {
        $this->resolveTenantUsing = $callback;

        return $this;
    }

    /** @param class-string<Model> $model */
    public function scopeModelToTenant(string $model, ?string $ownershipRelationship = null): static
    {
        $this->tenantScopedModels[$model] = $ownershipRelationship;

        return $this;
    }

    protected function bootTenancy(): void
    {
        foreach ($this->resources as $resource) {
            if ($resource->isScopedToTenant()) {
                $this->tenantScopedModels[$resource->getModel()] ??= null;
            }
        }

        foreach (array_keys($this->tenantScopedModels) as $model) {
            $model::addGlobalScope($this->getTenancyScopeName(), function (Builder $query) use ($model): void {
                $this->getTenantOwnershipForModel($model, request())?->scope($query);
            });

            $model::creating(function (Model $record): void {
                $this->getTenantOwnershipForModel($record::class, request())?->associate($record);
            });

            $model::created(function (Model $record): void {
                $this->getTenantOwnershipForModel($record::class, request())?->attach($record);
            });
        }
    }

    public function getTenancyScopeName(): string
    {
        // Eloquent reads dots in scope names as nested array keys.
        return strtr($this->getId(), ['%' => '%25', '.' => '%2E']) . '_tenancy';
    }

    public function getTenantOwnershipRelationshipName(?string $model = null): string
    {
        return $this->tenantScopedModels[$model] ?? $this->tenantOwnershipRelationshipName ?? Str::camel(class_basename((string) $this->getTenantModel()));
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @return Builder<TModel>
     */
    public function newQueryForTenant(string $model, Model $tenant): Builder
    {
        $tenantModel = $this->getTenantModel();

        if ($tenantModel === null || ! $tenant instanceof $tenantModel || ! $tenant->exists || $tenant->getKey() === null) {
            throw new LogicException("Panel [{$this->id}] requires a persisted tenant of its configured model.");
        }

        // @phpstan-ignore filament.directQuery (This factory binds an explicit tenant independently of the request.)
        $query = $model::query();

        if (request()->attributes->has('filament.tenant') && request()->route('filamentPanel') !== $this->getId()) {
            // @phpstan-ignore filament.directQuery (Replace the other panel's ownership relationship with this panel's.)
            $query->withoutGlobalScope(static::fromRequest(request())->getTenancyScopeName());
        }

        $ownership = new TenantOwnership($tenant, $this->getTenantOwnershipRelationshipName($model));

        return $query->withGlobalScope($this->getTenancyScopeName(), $ownership->scope(...));
    }

    /** @internal */
    public function getTenantOwnershipForModel(string $model, Request $request): ?TenantOwnership
    {
        $tenant = $request->attributes->get('filament.tenant');

        return $tenant instanceof Model && $request->route('filamentPanel') === $this->getId() && array_key_exists($model, $this->tenantScopedModels)
            ? new TenantOwnership($tenant, $this->getTenantOwnershipRelationshipName($model))
            : null;
    }

    private function tenantRoutePath(string $path): string
    {
        if (! $this->hasTenancy() || $this->hasTenantDomain()) {
            return $path;
        }

        $prefix = trim($this->getTenantRoutePrefix() ?? '', '/');
        $slug = $this->getTenantSlugAttribute();

        return rtrim($path, '/') . '/' . ($prefix === '' ? '' : $prefix . '/') . ($slug === null ? '{tenant}' : "{tenant:{$slug}}");
    }

    /** @param list<string> $middleware */
    private function tenantRoutes(array $middleware): RouteRegistrar
    {
        if (! $this->hasTenancy()) {
            return Route::middleware($middleware);
        }

        $routes = Route::middleware([...$middleware, IdentifyTenant::class, ...$this->tenantMiddleware]);

        $domain = $this->getTenantDomain();

        if (filled($domain)) {
            if (! preg_match('/\{tenant(?::\w+)?\}/', $domain)) {
                throw new LogicException('The tenant domain must contain a tenant parameter.');
            }

            $routes->domain($domain);

            if (! str_contains($domain, '.')) {
                $routes->where(['tenant' => '[a-zA-Z0-9.\-]+']);
            }
        }

        return $routes;
    }

    public function getTenant(string $key): Model
    {
        $model = $this->getTenantModel() ?? throw new LogicException("Panel [{$this->id}] does not use tenancy.");
        $tenant = $this->resolveTenantUsing === null
            // @phpstan-ignore filament.directQuery (Resolve the candidate tenant before checking membership.)
            ? app($model)->resolveRouteBinding($key, $this->getTenantSlugAttribute())
            : app(Context::class)->evaluate($this->resolveTenantUsing, parameters: ['key' => $key]);

        if (! $tenant instanceof $model || ! $tenant->exists) {
            abort(404);
        }

        return $tenant;
    }

    /** @internal */
    public function identifyTenant(Request $request): Model
    {
        $user = $request->user();

        if (! $user instanceof HasTenants) {
            abort(404);
        }

        $key = $request->route('tenant');

        if ($key === null) {
            abort_unless($request->routeIs("filament.{$this->id}.home"), 404);

            $tenant = $user instanceof HasDefaultTenant ? $user->getDefaultTenant($this) : null;
            $tenant ??= Arr::first($user->getTenants($this));
        } elseif (is_string($key)) {
            $tenant = $this->getTenant($key);
        } else {
            $tenant = $key;
        }

        $model = $this->getTenantModel();

        if ($model === null || ! $tenant instanceof $model || ! $tenant->exists || ! $user->canAccessTenant($tenant)) {
            abort(404);
        }

        return $tenant;
    }

    protected function tenantPath(Model $tenant, bool $absolute = false): string
    {
        $slug = $this->getTenantSlugAttribute();
        $key = $slug === null ? $tenant->getRouteKey() : $tenant->getAttribute($slug);

        return route("filament.{$this->id}.tenant", ['tenant' => $key], $absolute);
    }
}
