<?php

namespace Filament\Http;

use Filament\Context;
use Filament\Localization;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Resource;
use Filament\Schema;
use Illuminate\Container\Attributes\RouteParameter;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/** @internal */
class SchemaController
{
    public static function register(Schema $schema): void
    {
        self::bind($schema);

        if (! app()->routesAreCached()) {
            Route::middleware('web')->group(static fn () => self::routes($schema));
        }
    }

    public static function bind(Schema $schema, ?Panel $panel = null): void
    {
        $name = $schema->getName();
        $key = 'filament.schemas.' . $panel?->getId() . '.' . $name;

        if (! preg_match('/\A[\w-]+\z/', (string) $name) || app()->bound($key)) {
            throw new LogicException('Embeddable schemas need unique names containing only letters, numbers, underscores and hyphens.');
        }

        Schema::validate($schema);
        app()->instance($key, $schema);
    }

    public static function routes(Schema | Resource $definition, ?Panel $panel = null): void
    {
        $isResource = $definition instanceof Resource;
        $name = $isResource ? $definition->getSlug() : $definition->getName();

        if ($isResource && ! preg_match('~\A[\w-]+(?:/[\w-]+)*\z~', $name)) {
            throw new LogicException("Invalid resource slug [{$name}].");
        }

        $path = $isResource ? '_schemas/resources/' . $definition->getRoutePath($panel) : "_schemas/{$name}";

        foreach (['get', 'post'] as $method) {
            $route = Route::{$method}($path, self::class)
                ->defaults('filamentSchema', $name)
                ->defaults('filamentResourceTable', $isResource)
                ->name(($panel ? '.' : 'filament.') . ($isResource ? 'schemas.resources.' : 'schemas.') . $name . ($method === 'post' ? '.methods' : ''));

            if ($panel) {
                $route->defaults('filamentPanel', $panel->getId());
            }
        }
    }

    public function __invoke(Request $request, MethodController $methods, #[RouteParameter] string $filamentSchema): Response
    {
        $context = app(Context::class, ['request' => $request]);
        $inputs = $request->query->all();

        if ($request->route('filamentResourceTable')) {
            abort_unless($request->user() instanceof Authenticatable, 401);
            abort_if($inputs !== [], 422);
            $resource = Panel::fromRequest($request)->getResource($filamentSchema);
            $resource->authorizeViewAny();
            abort_if($resource->getList() === null, 404);
            $table = $resource->getTable();
            abort_unless($table->getColumns() && $table->isEmbeddable($context), 404);
            $schema = Schema::make()->components([$table]);
        } else {
            $panel = $request->route('filamentPanel') === null ? null : Panel::fromRequest($request);
            /** @var Schema $schema */
            $schema = app('filament.schemas.' . $panel?->getId() . '.' . $filamentSchema);
            $rules = $schema->getInputs();
            $query = $request->server->getString('QUERY_STRING');
            abort_if(array_diff_key($inputs, $rules) !== [] || array_any($inputs, static fn (mixed $value): bool => is_array($value)), 422);
            abort_if($query !== '' && count(explode('&', $query)) !== count($inputs), 422);
            Validator::make($inputs, $rules)->validate();
        }

        if ($request->isMethod('POST')) {
            return $methods->handle($request, Page::make()->content($schema), readOnly: true) ?? abort(404);
        }

        $url = $request->attributes->get('filament.pageUrl') ?? $request->getRequestUri();

        return response()->json([
            'localization' => Localization::getProps(),
            'methodsUrl' => $url,
            'schema' => Schema::render($schema, $context),
            ...$schema->getLayoutProps($context),
        ], headers: ['Cache-Control' => 'private, no-store']);
    }
}
