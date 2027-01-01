<?php

namespace Filament\Schemas;

use Closure;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Http\PageContinuation;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Pages\RecordPage;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

/** @internal */
class ComponentOrigin
{
    public static function key(Context $context): ?string
    {
        $path = $context->getComponentDefinitionPath();

        // Another request cannot reconstruct a mounted surface or browser item keys.
        return count($path) === 1 && ! str_contains($path[0], '*') ? $path[0] : null;
    }

    /** @return array{route: string, page: string, record: ?string, component: string, source: string} */
    public static function capture(Context $context, string $componentKey, string $sourceKey): array
    {
        return [...self::capturePage($context), 'component' => $componentKey, 'source' => $sourceKey];
    }

    /** @return array{route: string, page: string, record: ?string, parents?: array<string, string>} */
    public static function capturePage(Context $context): array
    {
        $request = $context->request;
        $name = (string) $request->route()?->getName();
        /** @var string $page */
        $page = $request->route('filamentPage');
        /** @var ?string $record */
        $record = $request->route()?->originalParameter('record');
        $parents = self::parentParameters($request->route());

        return [
            'page' => $page,
            'route' => $request->isMethod('POST') ? Str::chopEnd($name, '.methods') : $name,
            'record' => $record,
            ...($parents === [] ? [] : ['parents' => $parents]),
        ];
    }

    /**
     * The current page's parent record keys, which a nested resource page needs alongside its own record, sorted by parameter name.
     *
     * @return array<string, string>
     */
    public static function parentParameters(?Route $route): array
    {
        $parameters = [];

        foreach ($route?->parameterNames() ?? [] as $name) {
            if (! is_string($name) || in_array($name, ['tenant', 'record'], true)) {
                continue;
            }

            $value = $route->originalParameter($name);

            if (is_string($value)) {
                $parameters[$name] = $value;
            }
        }

        ksort($parameters);

        return $parameters;
    }

    /**
     * Parent record keys from a client payload, sorted by parameter name, or `null` when any is malformed.
     *
     * @return array<string, string>|null
     */
    public static function parentsFrom(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $parents = [];

        foreach ($value as $name => $key) {
            if (! is_string($name) || ! is_string($key) || in_array($name, ['tenant', 'record'], true)) {
                return null;
            }

            $parents[$name] = $key;
        }

        ksort($parents);

        return $parents;
    }

    /**
     * @template T
     *
     * @param  array{route: string, page: string, record: ?string, parents?: array<string, string>, component: string, query?: array<array-key, mixed>}  $data
     * @param  Closure(Context, Component, Page, Closure(): ?string): T  $resolve
     * @return T|null
     */
    public static function resolve(Context $current, array $data, Closure $resolve, bool $write = false): mixed
    {
        return self::resolvePage($current, $data, static fn (Context $context, Page $page) => self::resolveComponent($context, $page, $data['component'], $resolve, $write), $write);
    }

    /**
     * @template T
     *
     * @param  array{route: string, page: string, record: ?string, parents?: array<string, string>, query?: array<array-key, mixed>}  $data
     * @param  Closure(Context, Page): T  $resolve
     * @return T|null
     */
    public static function resolvePage(Context $current, array $data, Closure $resolve, bool $write = false, bool $destination = false): mixed
    {
        $request = $current->request;
        $panel = Panel::fromRequest($request);

        try {
            $routes = app(Router::class)->getRoutes();
            $registered = $routes->getByName($data['route']);

            if (! $registered || ($registered->defaults['filamentPanel'] ?? null) !== $panel->getId() || ($registered->defaults['filamentPage'] ?? null) !== $data['page']) {
                return null;
            }

            $tenant = $request->attributes->get('filament.tenant');
            $parameters = $tenant instanceof Model ? ['tenant' => $tenant->getAttribute($panel->getTenantSlugAttribute() ?? $tenant->getRouteKeyName())] : [];

            if (str_contains($data['page'], '{record}')) {
                if (! is_string($data['record'])) {
                    return null;
                }

                $parameters['record'] = $data['record'];
            }

            $parents = self::parentsFrom($data['parents'] ?? []);

            if ($parents === null) {
                return null;
            }

            $parameters += $parents;

            $origin = Request::create(route($data['route'], $parameters), 'GET', $data['query'] ?? []);

            // A literal route can take over a record URL. Match without rebinding the live request's route.
            if (! $registered->matches($origin) || ! self::matches($request, $origin, $data['route'])) {
                return null;
            }

            $route = (clone $registered)->bind($origin);

            if (($route->parameter('record') !== $data['record']) || (self::parentParameters($route) !== $parents)) {
                return null;
            }

            $origin->setRouteResolver(static fn () => $route);

            if ($request->hasSession()) {
                $origin->setLaravelSession($request->session());
            }
        } catch (HttpExceptionInterface $exception) {
            self::throwUnlessInaccessible($exception);

            return null;
        }

        // Laravel resolves `#[RouteParameter]` through the container's request.
        $previous = request();
        $previousResolver = $previous->getUserResolver();

        try {
            app()->instance('request', $origin);
            $origin->setUserResolver($request->getUserResolver());

            if ($tenant instanceof Model) {
                if ($write) {
                    $currentTenant = $panel->identifyTenant($origin);

                    if (! $currentTenant?->is($tenant)) {
                        return null;
                    }

                    $tenant = $currentTenant;
                }

                $route->setParameter('tenant', $tenant);
                $origin->attributes->set('filament.tenant', $tenant);
                $origin->attributes->set('filament.pageUrl', PageContinuation::url($origin, $tenant));
            }

            // Check the viewer's access without passing gateway grants on to other participants.
            $page = $panel->getRegisteredPage($data['page']);

            if ($destination || $page instanceof RecordPage) {
                $visit = clone $origin;

                foreach ($request->headers->all() as $name => $values) {
                    if (Str::startsWith($name, ['content-', 'x-inertia', 'x-filament-']) || in_array($name, [
                        'accept', 'connection', 'expect', 'host', 'transfer-encoding', 'x-csrf-token', 'x-forwarded-proto', 'x-http-method-override', 'x-requested-with', 'x-xsrf-token',
                    ], true)) {
                        continue;
                    }

                    $visit->headers->set($name, array_filter($values, is_string(...)));
                }

                app()->instance('request', $visit);
                $visit->setUserResolver($request->getUserResolver());
            }

            // Only a native denial makes a page inaccessible. Policy failures must propagate.
            if ($destination && $page instanceof ViewRecord) {
                // Row and search destinations check their scoped record without a query per row.
                $panel->getPageAuthorizationResponse($page)->authorize();
            } else {
                $page = $panel->getPage($data['page']);
            }

            if (isset($visit) && ! $destination) {
                app()->instance('request', $origin);
                $origin->setUserResolver($request->getUserResolver());
            }

            try {
                $context = app(Context::class, ['request' => $origin]);

                return $resolve($context, $page);
            } catch (ModelNotFoundException | ValidationException) {
                return null;
            } catch (HttpExceptionInterface $exception) {
                self::throwUnlessInaccessible($exception);

                return null;
            }
        } catch (AuthorizationException) {
            return null;
        } finally {
            app()->instance('request', $previous);
            $previous->setUserResolver($previousResolver);
        }
    }

    /**
     * @template T
     *
     * @param  Closure(Context, Component, Page, Closure(): ?string): T  $resolve
     * @return T|null
     */
    private static function resolveComponent(Context $context, Page $page, string $component, Closure $resolve, bool $write): mixed
    {
        $pageContext = $context;
        $state = $context->state;
        $tree = new Tree($page->getPageSchema(), $context, $state);
        $owner = $tree->formFor($component);

        if ($owner?->component instanceof Form) {
            if ($owner->isHidden($context, $state) || ($write && $owner->isDisabled($context, $state))) {
                return null;
            }

            [$context, $state, $tree] = $owner->component->resolveInitialState($context, $owner->key);
        }

        $entry = $tree->find($component);

        if (! $entry || $entry->isHidden($context, $state) || ($write && $entry->isDisabled($context, $state))) {
            return null;
        }

        $heading = static function () use ($entry, $context, $state, $owner, $pageContext): ?string {
            $isSection = static fn (ResolvedComponent $ancestor): bool => $ancestor->component instanceof Section;
            $section = array_find(array_reverse($entry->ancestors), $isSection);

            if (! $section && $owner) {
                $section = array_find(array_reverse($owner->ancestors), $isSection);
                $context = $pageContext;
                $state = $pageContext->state;
            }

            if (! $section) {
                return null;
            }

            $heading = $section->component->getProps($section->context($context, $state))['heading'] ?? null;

            return is_string($heading) && filled($heading) ? $heading : null;
        };

        return $resolve($entry->context($context, $state), $entry->component, $page, $heading);
    }

    public static function matches(Request $request, Request $origin, string $name): bool
    {
        $matcher = $request->attributes->get('filament.originMatcher');

        if (! $matcher instanceof CompiledUrlMatcher) {
            $routes = new RouteCollection;

            foreach (app(Router::class)->getRoutes()->get('GET') as $key => $route) {
                if (! $route->isFallback) {
                    $routes->add((string) $key, $route->toSymfonyRoute()->setDefault('_origin', $route->getName()));
                }
            }

            $matcher = new CompiledUrlMatcher(new CompiledUrlMatcherDumper($routes)->getCompiledRoutes(), new RequestContext);
            $request->attributes->set('filament.originMatcher', $matcher);
        }

        $matcher->getContext()->fromRequest($origin);

        try {
            return ($matcher->matchRequest($origin)['_origin'] ?? null) === $name;
        } catch (RoutingException) {
            return false;
        }
    }

    public static function throwUnlessInaccessible(HttpExceptionInterface $exception): void
    {
        if (! in_array($exception->getStatusCode(), [400, 401, 403, 404, 422], true)) {
            throw $exception;
        }
    }
}
