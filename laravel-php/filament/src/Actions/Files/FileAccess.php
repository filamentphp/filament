<?php

namespace Filament\Actions\Files;

use Closure;
use Filament\Context;
use Filament\Http\PageContinuation;
use Filament\Panel;
use Filament\Schemas\ComponentOrigin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Request as RequestFacade;
use LogicException;

/** @internal */
class FileAccess
{
    /** @return array{route: string, page: string, record: ?string, query: string} */
    public static function capture(Context $context): array
    {
        return [...ComponentOrigin::capturePage($context), 'query' => $context->request->server->getString('QUERY_STRING')];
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

        $request = Request::create(route($name, array_filter(compact('tenant', 'record'), is_string(...))) . ($query === '' ? '' : '?' . $query));
        $route = (clone $registered)->bind($request);
        abort_unless($route->matches($request) && $route->parameter('tenant') === $tenant && $route->parameter('record') === $record, 404);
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

    /** @return array{FileAction, Context} */
    public static function resolve(Context $context, ?Model $tenant, ?string $resource, string $action, string $component, ?string $mount, bool $import): array
    {
        $request = $context->request;
        $panel = Panel::fromRequest($request);

        if ($tenant !== null) {
            $request->attributes->set('filament.tenant', $tenant);
            $request->attributes->set('filament.pageUrl', PageContinuation::url($request, $tenant));
            $request->route()?->setParameter('tenant', $tenant);
        }

        /** @var string $slug */
        $slug = $request->route('filamentPage');
        $page = $panel->getPage($slug);

        if ($resource === null) {
            abort_if($mount === null, 404);
            [$mounted, $context] = FileAction::resolveMountedAction($context, $page, $component, null, $mount, $import);
            abort_unless($mounted->getKey() === $action, 404);

            return [$mounted, $context];
        }

        try {
            $owner = $panel->getResource($resource);
            $registered = $owner->getAction($action);
        } catch (LogicException) {
            abort(404);
        }

        if (! $panel->hasRegisteredResource($owner) || ! $registered instanceof FileAction
            || $registered->getRegistration() !== [$resource, $action] || $registered->isHidden($context) || $registered->isDisabled($context)) {
            abort(404);
        }

        return FileAction::resolveMountedAction($context, $page, $component, $registered, $mount, $import);
    }
}
