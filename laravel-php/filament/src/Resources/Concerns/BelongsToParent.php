<?php

namespace Filament\Resources\Concerns;

use Closure;
use Filament\Context;
use Filament\Panel;
use Filament\Resources\Pages\Page;
use Filament\Resources\ParentResourceRegistration;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use LogicException;

trait BelongsToParent
{
    /** @var class-string<\Filament\Resources\Resource> | null */
    protected ?string $parentResource = null;

    private ?ParentResourceRegistration $parentResourceRegistration = null;

    private int $explicitParentRuns = 0;

    /** @param \Filament\Resources\Resource | ParentResourceRegistration | class-string<\Filament\Resources\Resource> | null $resource */
    public function parentResource(Resource | ParentResourceRegistration | string | null $resource): static
    {
        if ($this->registeredSlug !== null) {
            throw new LogicException('Set the parent resource before registering the resource on a panel.');
        }

        $this->parentResource = is_string($resource) ? $resource : null;
        $this->parentResourceRegistration = $resource instanceof Resource ? $resource->asParent() : ($resource instanceof ParentResourceRegistration ? clone $resource : null);

        // A previously resolved action must not retain the old parent scope.
        if ($this->registeredActions !== null) {
            $this->actions(array_values($this->actions));
        }

        return $this;
    }

    /**
     * Runs an action bound with `forParent()`, whose relationship checks each record's membership instead of the current route's parent.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $run
     * @return TResult
     *
     * @internal
     */
    final public function withExplicitParent(Closure $run): mixed
    {
        $this->explicitParentRuns++;

        try {
            return $run();
        } finally {
            $this->explicitParentRuns--;
        }
    }

    public function asParent(): ParentResourceRegistration
    {
        return ParentResourceRegistration::make($this);
    }

    public function getParentResourceRegistration(): ?ParentResourceRegistration
    {
        return $this->parentResourceRegistration ?? ($this->parentResource === null ? null : ParentResourceRegistration::make($this->parentResource));
    }

    /**
     * The parent registration with this resource as its child.
     *
     * @internal
     */
    final public function resolveParentRegistration(): ?ParentResourceRegistration
    {
        return $this->getParentResourceRegistration()?->forChild($this);
    }

    /** @internal */
    final public function isNested(): bool
    {
        return $this->getParentResourceRegistration() !== null;
    }

    /**
     * The verified parent record of the current request, or `null` when the resource isn't nested or the code runs without a route.
     *
     * When a request's URL doesn't name an accessible parent, a nested resource refuses instead of reading every record.
     */
    final public function getParentRecord(): ?Model
    {
        $registration = $this->resolveParentRegistration();

        if ($registration === null) {
            return null;
        }

        $request = request();

        // Code that runs without a route, such as a console command calling an action, has no current parent. An action's `forParent()` scopes its own records instead of the route's parent.
        if (($request->route() === null) || ($this->explicitParentRuns > 0)) {
            return null;
        }

        /** @var array<int, Model> $resolved */
        $resolved = $request->attributes->get('filament.parentRecords', []);
        $id = spl_object_id($this);

        if (isset($resolved[$id])) {
            return $resolved[$id];
        }

        $parentResource = $registration->getParentResource();
        $key = $this->getCurrentParentKey($registration);

        if (($key === null) || ($key === '')) {
            throw new ModelNotFoundException;
        }

        $parentResource->authorizeViewAny();
        $panel = $request->route('filamentPanel');
        $isApi = is_string($panel) && str_starts_with((string) $request->route()->getName(), "filament.{$panel}.api.");
        $parentRecord = $isApi ? $parentResource->resolveRecord($key) : $parentResource->resolveRecordRouteBinding($key);

        $parentResource->authorizeView($parentRecord ?? throw new ModelNotFoundException);

        /** @var array<int, Model> $resolved */
        $resolved = $request->attributes->get('filament.parentRecords', []);
        $resolved[$id] = $parentRecord;
        $request->attributes->set('filament.parentRecords', $resolved);

        return $parentRecord;
    }

    /**
     * Whether the current route names every ancestor, so the resource can read without refusing.
     *
     * @internal
     */
    final public function hasCurrentParentRecord(): bool
    {
        for ($resource = $this; $registration = $resource->resolveParentRegistration(); $resource = $registration->getParentResource()) {
            if ($resource->getCurrentParentKey($registration) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * The parent key in the current route, when the route's resource is this resource or one of its descendants, or the record of a parent's own record page, which nested tables can list under.
     */
    private function getCurrentParentKey(ParentResourceRegistration $registration): ?string
    {
        $route = request()->route();

        if (! is_string($route?->parameter('filamentPanel'))) {
            return null;
        }

        for ($resource = Panel::fromRequest(request())->getCurrentResource(); ($chain = $resource?->resolveParentRegistration()) !== null; $resource = $chain->getParentResource()) {
            if ($resource === $this) {
                $key = $route->originalParameter($registration->getParentRouteParameterName());

                return is_string($key) ? $key : null;
            }
        }

        return $registration->getParentResource()->getCurrentRecordPageKey();
    }

    /**
     * The record key of the current request when it opens one of this resource's record pages.
     *
     * @internal
     */
    final public function getCurrentRecordPageKey(): ?string
    {
        $route = request()->route();
        $key = $route?->originalParameter('record');

        return is_string($key) && is_string($route->parameter('filamentPanel')) && isset($route->defaults['filamentPage']) && (Panel::fromRequest(request())->getCurrentResource() === $this) ? $key : null;
    }

    /**
     * The URL path of the resource's pages, including each ancestor's parameter.
     *
     * @internal
     */
    final public function getRoutePath(?Panel $panel = null): string
    {
        $path = $this->getSlug();
        $resource = $this;
        $parameters = [];

        while ($registration = $resource->resolveParentRegistration()) {
            $parent = $registration->getParentResource($panel);
            $parameter = $registration->getParentRouteParameterName($panel);

            if (in_array($parameter, ['record', 'tenant', 'key', 'file'], true) || in_array($parameter, $parameters, true) || ! preg_match('/\A[a-z][a-z0-9_]*\z/', $parameter)) {
                throw new LogicException("Resource [{$this->getSlug()}] needs a distinct parent route parameter instead of [{$parameter}]. Set `inverseRelationship()` on its parent registration.");
            }

            if (count($parameters) >= 8) {
                throw new LogicException("Resource [{$this->getSlug()}] has too many parent resources. Check that parents don't nest under each other.");
            }

            $parameters[] = $parameter;
            $path = "{$parent->getSlug()}/{{$parameter}}/{$path}";
            $resource = $parent;
        }

        return $path;
    }

    /**
     * Each ancestor's route parameter, from the outermost.
     *
     * @return array<string, \Filament\Resources\Resource>
     *
     * @internal
     */
    final public function getParentRouteParameters(?Panel $panel = null): array
    {
        $parameters = [];
        $resource = $this;

        while ($registration = $resource->resolveParentRegistration()) {
            $resource = $registration->getParentResource($panel);
            $parameters = [$registration->getParentRouteParameterName($panel) => $resource, ...$parameters];
        }

        return $parameters;
    }

    /**
     * Each ancestor's list and record, linked where the user can open them.
     *
     * @return array<string>
     *
     * @internal
     */
    final public function getParentBreadcrumbs(Context $context): array
    {
        $registration = $this->resolveParentRegistration();

        if ($registration === null) {
            return [];
        }

        $parent = $registration->getParentResource();
        $parentRecord = $this->getParentRecord() ?? abort(404);
        $breadcrumbs = $parent->getParentBreadcrumbs($context);
        $index = $parent->getAccessiblePageUrl($context, 'index', isAbsolute: false);
        $record = $parent->getAccessiblePageUrl($context, 'view', $parentRecord, isAbsolute: false) ?? $parent->getAccessiblePageUrl($context, 'edit', $parentRecord, isAbsolute: false);

        foreach ([[$index, $parent->getBreadcrumb()], [$record, $parent->getRecordTitle($parentRecord)]] as [$url, $label]) {
            if ($url === null) {
                $breadcrumbs[] = $label;
            } else {
                $breadcrumbs[$url] = $label;
            }
        }

        return $breadcrumbs;
    }

    /**
     * The route keys of the current request's verified ancestors, from the outermost.
     *
     * @return array<string, string>
     *
     * @internal
     */
    final public function getParentRouteKeys(): array
    {
        $keys = [];
        $resource = $this;

        while ($registration = $resource->resolveParentRegistration()) {
            $key = $resource->getParentRecord()?->getRouteKey();
            $keys = [$registration->getParentRouteParameterName() => is_int($key) ? (string) $key : (is_string($key) ? $key : abort(404)), ...$keys];
            $resource = $registration->getParentResource();
        }

        return $keys;
    }

    /**
     * The pivot values the caller may view on each record's link to the current parent, keyed by record key.
     *
     * @param  array<int | string>  $keys
     * @return array<int | string, array<string, mixed>>
     *
     * @internal
     */
    final public function getParentPivotValues(array $keys, bool $useWritePdo = false): array
    {
        $registration = $this->resolveParentRegistration();

        if (($registration === null) || ($registration->getPivotAttributes() === []) || ($this->getSource() !== null)) {
            return [];
        }

        $parentRecord = $this->getParentRecord();

        return $parentRecord === null ? [] : $registration->getPivotValues($parentRecord, $keys, $useWritePdo);
    }

    /**
     * @param  Builder<Model>  $query
     *
     * @internal
     */
    final public function scopeQueryToParent(Builder $query, Model $parentRecord): void
    {
        $relationship = $this->resolveParentRegistration()?->getRelationship($parentRecord) ?? throw new LogicException('The resource has no parent.');

        // @phpstan-ignore filament.directQuery (This subquery only selects member keys. The outer scoped query applies the child model's scopes, including whether trashed records count.)
        $members = $relationship->getQuery()->withoutGlobalScope(SoftDeletingScope::class)->toBase()->reorder()->select($relationship->getRelated()->getQualifiedKeyName());

        // Compare keys so the relationship's own constraints can't combine with the requested record's conditions.
        $query->whereIn($query->qualifyColumn($query->getModel()->getKeyName()), $members);
    }
}
