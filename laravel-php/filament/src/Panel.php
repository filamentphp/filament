<?php

namespace Filament;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Concerns\HasActions;
use Filament\Agents\Agent;
use Filament\Agents\Concerns\HasAgent;
use Filament\Agents\Conversations;
use Filament\Auth\Pages\AuthPage;
use Filament\Http\AuthenticatePanel;
use Filament\Http\DownloadFile;
use Filament\Http\IdentifyTenant;
use Filament\Http\MethodController;
use Filament\Http\PageController;
use Filament\Http\SchemaController;
use Filament\Http\SetUpPanel;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Notifications\Notification;
use Filament\Panel\Concerns\CanBeInspected;
use Filament\Panel\Concerns\HasAuth;
use Filament\Panel\Concerns\HasBrandLogo;
use Filament\Panel\Concerns\HasBrandName;
use Filament\Panel\Concerns\HasDarkMode;
use Filament\Panel\Concerns\HasDataSources;
use Filament\Panel\Concerns\HasErrorNotifications;
use Filament\Panel\Concerns\HasFavicon;
use Filament\Panel\Concerns\HasGlobalSearch;
use Filament\Panel\Concerns\HasMultiFactorAuthentication;
use Filament\Panel\Concerns\HasNotifications;
use Filament\Panel\Concerns\HasPlugins;
use Filament\Panel\Concerns\HasProfile;
use Filament\Panel\Concerns\HasRealtimeNavigationBadges;
use Filament\Panel\Concerns\HasResourceApi;
use Filament\Panel\Concerns\HasSidebar;
use Filament\Panel\Concerns\HasSubNavigation;
use Filament\Panel\Concerns\HasTenancy;
use Filament\Panel\Concerns\HasTenantMenu;
use Filament\Panel\Concerns\HasTopNavigation;
use Filament\Panel\Concerns\HasUnsavedChangesAlerts;
use Filament\Panel\Concerns\HasUserMenu;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Pages\RecordPage;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Resource;
use Filament\Schemas\ComponentOrigin;
use Illuminate\Auth\Access\Response as AccessResponse;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use UnitEnum;

class Panel
{
    use CanBeInspected;
    use HasActions;
    use HasAgent;
    use HasAuth;
    use HasBrandLogo;
    use HasBrandName;
    use HasDarkMode;
    use HasDataSources;
    use HasErrorNotifications;
    use HasFavicon;
    use HasGlobalSearch;
    use HasMultiFactorAuthentication;
    use HasNotifications;
    use HasPlugins;
    use HasProfile;
    use HasRealtimeNavigationBadges;
    use HasResourceApi;
    use HasSidebar;
    use HasSubNavigation;
    use HasTenancy;
    use HasTenantMenu;
    use HasTopNavigation;
    use HasUnsavedChangesAlerts;
    use HasUserMenu;

    protected string $path;

    /** @var array<string, int | string> */
    protected array $notifications = [];

    protected string $viteTheme = 'node_modules/@filament-hq/ui/core/theme.css';

    protected string $middlewareGroup = 'web';

    /** @var list<string> */
    protected array $middleware = [];

    /** @var list<Page> */
    protected array $pages;

    /** @var array<string, Resources\Resource> */
    protected array $resources = [];

    /** @var array<string, array<string, Closure>> */
    protected array $participantAuthorization = [];

    /** @var list<Schema> */
    protected array $embeddableSchemas = [];

    /** @var array<string | int, NavigationGroup | string> */
    protected array $navigationGroups = [];

    /** @var list<NavigationItem> */
    protected array $navigationItems = [];

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $hasReadOnlyRelationManagersOnResourceViewPagesByDefault = true;

    public function __construct(
        protected string $id,
    ) {
        $this->path = '/' . trim($id, '/');
        $this->pages([Page::make('dashboard')]);
    }

    public static function make(string $id): static
    {
        return app(static::class, ['id' => $id]);
    }

    public function readOnlyRelationManagersOnResourceViewPagesByDefault(bool | Closure $condition = true): static
    {
        $this->hasReadOnlyRelationManagersOnResourceViewPagesByDefault = $condition;

        return $this;
    }

    public function hasReadOnlyRelationManagersOnResourceViewPagesByDefault(): bool
    {
        return app(Context::class)->evaluate($this->hasReadOnlyRelationManagersOnResourceViewPagesByDefault);
    }

    public function getId(): string
    {
        return $this->id;
    }

    /** @internal */
    public static function fromRequest(Request $request): self
    {
        /** @var string $id */
        $id = $request->route('filamentPanel');
        /** @var self $panel */
        $panel = app('filament.panels.' . $id);

        return $panel;
    }

    public function path(string $path): static
    {
        $this->path = '/' . trim($path, '/');

        return $this;
    }

    public function notificationDuration(int $milliseconds): static
    {
        if ($milliseconds < 1 || $milliseconds > 2147483647) {
            throw new LogicException('Invalid notification duration.');
        }

        $this->notifications['duration'] = $milliseconds;

        return $this;
    }

    public function notificationsAlignment(Alignment $alignment): static
    {
        if (in_array($alignment, [Alignment::Between, Alignment::Justify], true)) {
            throw new LogicException('Invalid notification alignment.');
        }

        $this->notifications['alignment'] = $alignment->value;

        return $this;
    }

    public function notificationsVerticalAlignment(VerticalAlignment $alignment): static
    {
        $this->notifications['verticalAlignment'] = $alignment->value;

        return $this;
    }

    public function viteTheme(string $path): static
    {
        $this->viteTheme = $path;

        return $this;
    }

    public function middlewareGroup(string $middlewareGroup): static
    {
        $this->middlewareGroup = $middlewareGroup;

        return $this;
    }

    /** @param list<string> $middleware */
    public function middleware(array $middleware): static
    {
        $this->middleware = [...$this->middleware, ...$middleware];

        return $this;
    }

    /** @param list<Schema> $schemas */
    public function embeddableSchemas(array $schemas): static
    {
        $this->embeddableSchemas = $schemas;

        return $this;
    }

    /**
     * Replaces the panel's pages. Inside a plugin's `register()`, replaces that plugin's pages instead.
     *
     * @param  list<Page | class-string<Page>>  $pages
     */
    public function pages(array $pages): static
    {
        $pages = array_map(static function (Page | string $page): Page {
            if (is_string($page) && ! is_a($page, AuthPage::class, true)) {
                $page = app($page);
            }

            if ($page instanceof ResourcePage) {
                throw new LogicException('Register resource pages on their resource.');
            }

            if (is_string($page) || $page instanceof AuthPage) {
                throw new LogicException('Register account pages using their authentication methods instead of `pages()`.');
            }

            return $page;
        }, $pages);

        if ($this->registeringPlugin !== null) {
            $this->pluginPages[$this->registeringPlugin] = $pages;
        } else {
            $this->pages = $pages;
        }

        return $this;
    }

    /** @param list<Resources\Resource | class-string<Resources\Resource>> $resources */
    public function resources(array $resources): static
    {
        foreach ($resources as $resource) {
            $resource = is_string($resource) ? app($resource) : $resource;
            $slug = $resource->getSlug();

            if (isset($this->resources[$slug])) {
                throw new LogicException("Panel [{$this->id}] has more than one resource with the slug [{$slug}].");
            }

            $resource->registerOnPanel($this, $slug);
            $this->resources[$slug] = $resource;
            $this->registerResourceApi($slug, $resource);
            $this->registerResourceDataSource($slug, $resource);
        }

        return $this;
    }

    /** @internal */
    final public function hasRegisteredResource(Resource $resource): bool
    {
        return ($this->resources[$resource->getSlug()] ?? null) === $resource;
    }

    /**
     * @template TResource of Resources\Resource
     *
     * @param  string | class-string<TResource>  $slug
     * @return ($slug is class-string<TResource> ? TResource : Resources\Resource)
     */
    public function getResource(string $slug): Resources\Resource
    {
        if (is_subclass_of($slug, Resources\Resource::class)) {
            $resources = array_filter($this->resources, static fn (Resources\Resource $resource): bool => $resource::class === $slug);

            if (count($resources) !== 1) {
                throw new LogicException("Panel [{$this->id}] needs exactly one resource of class [{$slug}]. Look it up by slug instead.");
            }

            $slug = array_key_first($resources);
        }

        $resource = $this->resources[$slug] ?? throw new LogicException("Panel [{$this->id}] has no resource with the slug [{$slug}].");

        if ($resource->getSlug() !== $slug) {
            throw new LogicException("The slug of resource [{$slug}] changed after registration.");
        }

        return $resource;
    }

    /** @internal */
    public function getParticipantAuthorizationCallback(Model $record, ?string $name): ?Closure
    {
        return $this->participantAuthorization[$record->getMorphClass()][json_encode($name, JSON_THROW_ON_ERROR)] ?? null;
    }

    public function register(): void
    {
        if (app()->bound('filament.panels.' . $this->id)) {
            throw new LogicException("More than one panel has the ID [{$this->id}]. Give one of them another ID.");
        }

        $slugs = $this->validateAuth();
        $this->validateProfile($slugs);
        $this->validateTenantPages($slugs);
        $this->validateTenantMenu();
        $this->validateUserMenu();

        // Name a misconfigured live badge at boot instead of failing every page.
        foreach ($this->getRealtimeNavigationBadges() as $resource) {
            if ($this->getResource($resource)->getSource() !== null) {
                throw new LogicException("Panel [{$this->id}] can't refresh navigation badges from data source resource [{$resource}]. Poll the page instead.");
            }
        }

        array_push($this->pages, ...array_merge(...array_values($this->pluginPages)));

        // Register literal paths before record parameters, regardless of declaration order.
        $parameterPages = [];

        foreach ($this->resources as $resource) {
            // Name a misspelled sub-navigation page at boot instead of failing its record pages.
            $resource->validateRecordSubNavigation();

            if (($registration = $resource->resolveParentRegistration()) !== null) {
                $parent = $registration->getParentResource($this);

                if (! $this->hasRegisteredResource($parent)) {
                    throw new LogicException("Register the parent of resource [{$resource->getSlug()}] on panel [{$this->id}].");
                }

                if ($parent->getSource() !== null) {
                    throw new LogicException("The parent of resource [{$resource->getSlug()}] must be backed by an Eloquent model.");
                }

                $resource->getRoutePath($this);

                if ($resource->getSource() === null) {
                    $registration->getRelationship(app($parent->getModel()));
                } elseif ($registration->getPivotAttributes() !== []) {
                    throw new LogicException('Pivot attributes require a many-to-many relationship.');
                } elseif (! $resource->getSource()->requestsInEveryCallback('parentRecord')) {
                    throw new LogicException("Request `\$parentRecord` in each callback of the data source behind resource [{$resource->getSlug()}], and limit the service request to that parent's records.");
                }
            }

            app(Realtime::class)->registerResource($this, $resource);

            if ($checks = $resource->getParticipantAuthorizationCallbacks()) {
                $model = app($resource->getModel())->getMorphClass();

                foreach ($checks as $name => $check) {
                    if (isset($this->participantAuthorization[$model][$name])) {
                        throw new LogicException("Panel [{$this->id}] has more than one participant check for [{$model}] and audience [{$name}].");
                    }

                    $this->participantAuthorization[$model][$name] = $check;
                }
            }

            foreach ($resource->getPages() as $name => $page) {
                $page = (clone $page)->registerOnResource($resource, $name, $this);

                if (! str_contains($page->getSlug(), '{')) {
                    $this->pages[] = $page;

                    continue;
                }

                foreach ($parameterPages as $other) {
                    if ($page->overlaps($other)) {
                        throw new LogicException("Resource page [{$page->getSlug()}] overlaps [{$other->getSlug()}].");
                    }
                }

                $parameterPages[] = $page;
            }
        }

        // Pages without a record come first, so their literal segments win over a record key.
        $isRecordPage = static fn (Page $page): bool => str_contains($page->getSlug(), '{record}');
        array_push($this->pages, ...array_filter($parameterPages, static fn (Page $page): bool => ! $isRecordPage($page)), ...array_filter($parameterPages, $isRecordPage));

        foreach ($this->pages as $page) {
            if (isset($slugs[$page->getSlug()])) {
                throw new LogicException("Panel [{$this->id}] has more than one page with the slug [{$page->getSlug()}].");
            }

            $slugs[$page->getSlug()] = true;
            $page->validate();
        }

        $this->validateResourceApiPaths($slugs);

        foreach (array_keys($slugs) as $slug) {
            if (str_starts_with(ltrim((string) $slug, '/'), '_files/')) {
                throw new LogicException('The `_files/` prefix is reserved for file downloads.');
            }

            if ($this->resources === [] && $this->embeddableSchemas === []) {
                continue;
            }

            if (str_starts_with((string) $slug, '_schemas/')) {
                throw new LogicException('The `_schemas/` prefix is reserved for embedded schemas.');
            }

            if (str_starts_with((string) $slug, '_data/')) {
                throw new LogicException('The `_data/` prefix is reserved for data requests.');
            }
        }

        foreach ($this->embeddableSchemas as $schema) {
            SchemaController::bind($schema, $this);
        }

        app()->instance('filament.panels.' . $this->id, $this);

        if ($this->hasTenancy()) {
            $this->bootTenancy();
        }

        if (app()->routesAreCached()) {
            return;
        }

        $this->registerResourceApiRoutes();

        $middleware = [$this->middlewareGroup, ...($this->plugins === [] ? [] : [SetUpPanel::class]), ...$this->middleware];

        if ($this->authPages !== []) {
            Route::middleware($middleware)->prefix($this->path)->name('filament.' . $this->id . '.auth.')->group($this->registerAuthRoutes(...));
        }

        if ($this->canAccessPanel !== null) {
            $middleware[] = AuthenticatePanel::class;
        }

        if ($this->hasProfile()) {
            Route::middleware($middleware)->prefix($this->path)->name('filament.' . $this->id . '.auth.')->group($this->registerProfileRoutes(...));
        }

        if ($registration = $this->getTenantRegistrationPage()) {
            Route::match(['GET', 'POST'], rtrim($this->path, '/') . '/' . $registration->getSlug(), static fn (Request $request) => Panel::fromRequest($request)->tenantForm($request))
                ->middleware($middleware)
                ->defaults('filamentPanel', $this->id)
                ->name("filament.{$this->id}.tenant.registration");
        }

        if ($this->getHomeUrl() === null && $this->resources === [] && $this->embeddableSchemas === []) {
            return;
        }

        $routes = $this->tenantRoutes($middleware)->name('filament.' . $this->id);

        $routes->prefix($this->tenantRoutePath($this->path))->group(function (): void {
            foreach ($this->embeddableSchemas as $schema) {
                SchemaController::routes($schema, $this);
            }

            foreach ($this->resources as $resource) {
                SchemaController::routes($resource, $this);
            }

            $this->registerDataSourceRoutes();

            Route::get('_files/download', DownloadFile::class)
                ->defaults('filamentPanel', $this->id)
                ->name('.files.download');

            if ($this->getHomeUrl() === null) {
                return;
            }

            Route::get('/', static fn (Request $request): HttpResponse => Panel::fromRequest($request)->redirectToFirstPage($request))
                ->defaults('filamentPanel', $this->id)
                ->name($this->hasTenancy() ? '.tenant' : '.home');

            if ($profile = $this->getTenantProfilePage()) {
                Route::match(['GET', 'POST'], $profile->getSlug(), static fn (Request $request) => Panel::fromRequest($request)->tenantForm($request))
                    ->defaults('filamentPanel', $this->id)
                    ->name('.tenant.profile');
            }

            foreach ($this->pages as $page) {
                $name = $page instanceof ResourcePage
                    ? '.resources.' . $page->getResource()->getSlug() . '.' . $page->getName()
                    : '.pages.' . $page->getSlug();

                Route::get($page->getSlug(), PageController::class)
                    ->defaults('filamentPanel', $this->id)
                    ->defaults('filamentPage', $page->getSlug())
                    ->name($name);

                Route::post($page->getSlug(), MethodController::class)
                    ->defaults('filamentPanel', $this->id)
                    ->defaults('filamentPage', $page->getSlug())
                    ->name($name . '.methods');
            }
        });

        if ($this->hasTenancy() && $this->getHomeUrl() !== null) {
            Route::get($this->path, static fn (Request $request): HttpResponse => Panel::fromRequest($request)->redirectToFirstPage($request))
                ->middleware([...$middleware, IdentifyTenant::class])
                ->defaults('filamentPanel', $this->id)
                ->name("filament.{$this->id}.home");
        }
    }

    public function getHomeUrl(): ?string
    {
        return $this->pages === [] && $this->getNavigationItems() === [] && ! $this->hasTenantRegistration() && ! $this->hasTenantProfile() ? null : $this->currentPath();
    }

    protected function redirectToFirstPage(Request $request): HttpResponse
    {
        $first = null;

        foreach ($this->getNavigation() as $group) {
            foreach ($group['items'] as $item) {
                foreach ([$item, ...$item->getChildItems()] as $entry) {
                    if (($first = $entry->getPage()) !== null) {
                        break 3;
                    }
                }
            }
        }

        $first ??= array_find($this->pages, static fn (Page $page): bool => (! ($page instanceof ResourcePage) || ($page->getName() === 'index' && ! $page->getResource()->isNested() && $page->getResource()->canViewAny())) && $page->canAccess())
            ?? ($this->getTenantProfilePage()?->canView() ? $this->getTenantProfilePage() : null)
            ?? abort(403);
        $tenant = $request->attributes->get('filament.tenant');
        $path = $tenant instanceof Model ? $this->tenantPath($tenant, $this->hasTenantDomain()) : $this->path;
        $url = rtrim($path, '/') . '/' . $first->getSlug();

        if ($this->hasTenantDomain() && ! str_starts_with($url, $request->getSchemeAndHttpHost() . '/')) {
            return Inertia::location($url);
        }

        return app(RedirectResponse::class, ['url' => $url]);
    }

    public function render(Request $request, string $slug): Response
    {
        $page = $this->getPage($slug);

        return $this->renderPage($request, $page, $this->pageUrl($request, $page), $this->getProps($page));
    }

    /** @internal */
    public function pageUrl(Request $request, Page $page): string
    {
        if ($this->hasTenancy()) {
            return $request->attributes->getString('filament.pageUrl');
        }

        $query = $request->getQueryString() ?? '';
        $path = $page instanceof ResourcePage ? $request->getBaseUrl() . $request->getPathInfo() : $this->url($page);

        return $path . ($query === '' ? '' : '?' . $query);
    }

    /** @internal */
    public function getResourcePage(Resource $resource, string $name): ResourcePage
    {
        $page = array_find($this->pages, static fn (Page $page): bool => $page instanceof ResourcePage && $page->getResource() === $resource && $page->getName() === $name);

        if (! $page instanceof ResourcePage) {
            throw new LogicException("Resource [{$resource->getSlug()}] has no page [{$name}] on panel [{$this->id}].");
        }

        return $page;
    }

    /**
     * @param  array<string, string>  $parents
     *
     * @internal
     */
    public function canAccessPageDestination(Page $page, ?string $key, string $query = '', ?Model $record = null, array $parents = []): bool
    {
        if ($key !== null && ! self::isValidRecordRouteKey($key)) {
            return false;
        }

        parse_str($query, $parameters);

        return ComponentOrigin::resolvePage(app(Context::class), [
            'route' => $page instanceof ResourcePage
                ? "filament.{$this->id}.resources.{$page->getResource()->getSlug()}.{$page->getName()}"
                : "filament.{$this->id}.pages.{$page->getSlug()}",
            'page' => $page->getSlug(),
            'record' => $key,
            'parents' => $parents,
            'query' => $parameters,
        ], static function (Context $context, Page $page) use ($record, $key): bool {
            if (! $page instanceof ResourcePage) {
                return true;
            }

            if ($page instanceof ViewRecord) {
                if ($key === null) {
                    return false;
                }

                $page = $record && $page->getResource()->canReuseRouteRecord($record, $key) ? $page->withRecord($record) : $page->forRecord($key);

                if ($page->getRecordAuthorizationResponse()->denied()) {
                    return false;
                }
            }

            if ($page instanceof RecordPage) {
                return ! $record || $record->is($page->getRecord());
            }

            return ! $record || ($page->getResource()->canView($record) && ($page->getName() !== 'edit' || $page->getResource()->canEdit($record)));
        }, destination: true) === true;
    }

    private static function isValidRecordRouteKey(mixed $key): bool
    {
        return is_int($key) || (is_string($key) && ! in_array($key, ['', '.', '..'], true) && strpbrk($key, '/\\') === false);
    }

    /**
     * @internal
     *
     * @param  array<mixed>  $parameters
     */
    public function resourcePageUrl(Resource $resource, string $name, array $parameters, bool $isAbsolute, ?Model $tenant): string
    {
        $page = $this->getResourcePage($resource, $name);

        if (str_contains($page->getSlug(), '{record}')) {
            $record = $parameters['record'] ?? null;
            $key = match (true) {
                $record instanceof Resources\Record => $record->key,
                $record instanceof Model => $record->getRouteKey(),
                default => $record,
            };

            if (! self::isValidRecordRouteKey($key)) {
                throw new LogicException("Supply a record key for page [{$name}].");
            }

            $parameters['record'] = $key;
        }

        foreach ($resource->getParentRouteParameters($this) as $parameter => $parent) {
            $value = $parameters[$parameter] ?? $this->getCurrentParentRecord($parent) ?? throw new LogicException("Supply the [{$parameter}] parent for page [{$name}] of resource [{$resource->getSlug()}].");
            // Parents are always models, so a parent is a record or its route key.
            $key = $value instanceof Model ? $value->getRouteKey() : $value;

            if ((! is_int($key) && ! is_string($key)) || in_array($key, ['', '.', '..'], true) || strpbrk((string) $key, '/\\') !== false) {
                throw new LogicException("Supply a key for the [{$parameter}] parent of resource [{$resource->getSlug()}].");
            }

            $parameters[$parameter] = $key;
        }

        if ($this->hasTenancy()) {
            $tenant ??= request()->attributes->get('filament.tenant');
            $model = $this->getTenantModel();

            if (! $model || ! $tenant instanceof $model) {
                throw new LogicException("Supply a tenant for panel [{$this->id}].");
            }

            $slug = $this->getTenantSlugAttribute();
            $parameters['tenant'] = $slug === null ? $tenant->getRouteKey() : $tenant->getAttribute($slug);
            $isAbsolute = $isAbsolute || $this->hasTenantDomain();
        }

        return route("filament.{$this->id}.resources.{$resource->getSlug()}.{$name}", $parameters, $isAbsolute);
    }

    /**
     * The resource that owns the current request's page, data, API or embedded table route.
     *
     * @internal
     */
    public function getCurrentResource(): ?Resource
    {
        $route = request()->route();

        if ($route?->parameter('filamentPanel') !== $this->id) {
            return null;
        }

        return match (true) {
            is_string($slug = $route->defaults['filamentPage'] ?? null) => ($page = array_find($this->pages, static fn (Page $page): bool => $page->getSlug() === $slug)) instanceof ResourcePage ? $page->getResource() : null,
            is_string($slug = $route->defaults['filamentResource'] ?? $route->defaults['filamentResourceData'] ?? null) => $this->resources[$slug] ?? null,
            ($route->defaults['filamentResourceTable'] ?? false) && is_string($slug = $route->defaults['filamentSchema'] ?? null) => $this->resources[$slug] ?? null,
            default => null,
        };
    }

    /**
     * The current request's verified record of a parent resource, or its key on the parent's own record page, so links stay under the same parent.
     *
     * @internal
     */
    public function getCurrentParentRecord(Resource $parent): Model | string | null
    {
        for ($resource = $this->getCurrentResource(); ($registration = $resource?->resolveParentRegistration()) !== null; $resource = $registration->getParentResource($this)) {
            if ($registration->getParentResource($this) === $parent) {
                return $resource->getParentRecord();
            }
        }

        return $parent->getCurrentRecordPageKey();
    }

    /** @internal */
    public function getAgentConversations(Context $context, Page $page): ?Conversations
    {
        $user = $context->request->user();

        if (! $user instanceof Authenticatable || $page->isSimple() || ! $context->request->route('filamentPage')) {
            return null;
        }

        if (! array_any($this->pages, fn (Page $candidate): bool => Agent::forPage($this, $candidate) !== null)) {
            return null;
        }

        return new Conversations($context, $page, $user);
    }

    /** @param array<string, mixed> $panel */
    protected function renderPage(Request $request, Page $page, string $url, array $panel): Response
    {
        if ($this->notifications !== []) {
            $panel['notifications'] = $this->notifications;
        }

        $context = app(Context::class, ['request' => $request]);
        $props = $page->getProps($context, $url);

        if (! app()->hasDebugModeEnabled() && $page->hasErrorNotifications()) {
            $props['errorNotifications'] = $page->getErrorNotifications();
        }

        $database = $page->isSimple() ? null : $this->getDatabaseNotifications($context);

        if ($database) {
            $panel['databaseNotifications'] = ['scope' => $database->token(), 'unreadCount' => $database->unreadCount()];
        }

        if (! $page->isSimple() && ($subscription = $this->getBroadcastNotifications($context))) {
            $panel['broadcastNotifications'] = $subscription;
        }

        if (! $page->isSimple() && $request->route('filamentPage') && ($subscriptions = $this->getRealtimeNavigationSubscriptions($context))) {
            $panel['realtimeNavigationBadges'] = $subscriptions;
        }

        if (! $page->isSimple() && $request->route('filamentPage') && $this->isGlobalSearchEnabled()) {
            $panel['globalSearch'] = ['keyBindings' => $this->getGlobalSearchKeyBindings(), 'debounce' => $this->getGlobalSearchDebounce($context)];
        }

        if ($conversations = $this->getAgentConversations($context, $page)) {
            $panel['agent'] = $conversations->props();
        }

        $themeMode = $this->resolveThemeMode();

        if ($themeMode['switcher'] && isset($panel['userMenu']) && is_array($panel['userMenu'])) {
            $panel['userMenu']['themeSwitcher'] = ['defaultThemeMode' => $themeMode['mode']->value];
        }

        $response = Inertia::render('filament/Page', [
            'localization' => Inertia::always(Localization::getProps()),
            'panel' => $panel,
            'page' => $props,
        ])->withViewData('filament', [
            'theme' => $this->viteTheme,
            'page' => 'node_modules/@filament-hq/ui/react/pages/page.tsx',
            'themeMode' => ['panel' => $this->id, 'mode' => $themeMode['mode']->value, 'switcher' => $themeMode['switcher']],
        ]);

        $notifications = Notification::pull($request);

        if ($database && $request->isMethod('GET') && ! $request->prefetch() && ! $request->headers->has('X-Inertia-Partial-Component')) {
            array_push($notifications, ...$database->pullPopups());
        }

        if ($notifications !== []) {
            $response->flash('filamentNotifications', $notifications);
        }

        return $response;
    }

    protected function url(Page $page): string
    {
        return rtrim($this->currentPath(), '/') . '/' . $page->getSlug();
    }

    private function currentPath(): string
    {
        $tenant = request()->attributes->get('filament.tenant');

        return $this->hasTenancy() && $tenant instanceof Model ? $this->tenantPath($tenant) : $this->path;
    }

    /** @internal */
    final public function getRegisteredPage(string $slug): Page
    {
        return array_find($this->pages, static fn (Page $page): bool => $page->getSlug() === $slug) ?? abort(404);
    }

    public function getPage(string $slug): Page
    {
        $page = $this->getRegisteredPage($slug);

        // A nested page needs an accessible parent before anything else about it.
        if ($page instanceof ResourcePage) {
            $page->getResource()->getParentRecord();
        }

        $this->getPageAuthorizationResponse($page)->authorize();

        if ($page instanceof RecordPage) {
            $key = request()->route('record');
            $page = $page->forRecord(is_string($key) ? $key : abort(404));
            $page->getRecordAuthorizationResponse()->authorize();
        }

        return $page;
    }

    /** @internal */
    final public function getPageAuthorizationResponse(Page $page): AccessResponse
    {
        if ($page instanceof ResourcePage) {
            $access = $page->getResource()->getViewAnyAuthorizationResponse();

            if ($access->denied()) {
                return $access;
            }
        }

        if (($page instanceof CreateRecord || $page instanceof EditRecord) && Context::currentUser() === null) {
            return AccessResponse::denyWithStatus(401);
        }

        if (($page instanceof ViewRecord || $page instanceof ManageRelatedRecords) && Context::currentUser() === null) {
            return AccessResponse::denyAsNotFound();
        }

        if ($page instanceof CreateRecord) {
            $access = $page->getResource()->getCreateAuthorizationResponse();

            if ($access->denied()) {
                return $access;
            }
        }

        if ($page instanceof RecordPage) {
            // A record page's record and own checks need its record, so check them with `getRecordAuthorizationResponse()` once it's bound, or with `Resource::canAccessRecordPage()`.
            return AccessResponse::allow();
        }

        return $page->getAccessAuthorizationResponse();
    }

    /** @param array<string | int, NavigationGroup | string> | class-string<UnitEnum> $groups */
    public function navigationGroups(array | string $groups): static
    {
        if (is_string($groups)) {
            if (! enum_exists($groups)) {
                throw new LogicException("Enum class [{$groups}] does not exist for navigation groups.");
            }

            $groups = array_combine(
                array_map(static fn (UnitEnum $case): string => $case->name, $groups::cases()),
                array_map(NavigationGroup::fromEnum(...), $groups::cases()),
            );
        }

        $this->navigationGroups = [...$this->navigationGroups, ...$groups];

        return $this;
    }

    /** @return array<string | int, NavigationGroup | string> */
    public function getNavigationGroups(): array
    {
        return $this->navigationGroups;
    }

    /** @param list<NavigationItem> $items */
    public function navigationItems(array $items): static
    {
        array_push($this->navigationItems, ...$items);

        return $this;
    }

    /** @return list<NavigationItem> */
    public function getNavigationItems(): array
    {
        return $this->navigationItems;
    }

    /** @return list<array{key: ?string, label: ?string, icon: string | BackedEnum | null, group: ?NavigationGroup, items: list<NavigationItem>}> */
    public function getNavigation(?Page $current = null): array
    {
        $items = [];

        foreach ($this->getNavigationItems() as $item) {
            if ($item->isVisible()) {
                $items[] = $item->resolve();
            }
        }

        foreach ($this->pages as $page) {
            // Other resource pages belong to their record's sub-navigation.
            if (($page instanceof ResourcePage && $page->getName() !== 'index') || ! $page->shouldRegisterNavigation() || ($page instanceof ResourcePage && ! $page->getResource()->canViewAny()) || ! $page->canAccess()) {
                continue;
            }

            $items[] = NavigationItem::fromPage($page, $this->url($page), $current);
        }

        return $this->groupNavigation($items, $this->getNavigationGroups());
    }

    /**
     * @internal
     *
     * @param  list<NavigationItem>  $items
     * @param  array<string | int, NavigationGroup | string>  $registered
     * @return list<array{key: ?string, label: ?string, icon: string | BackedEnum | null, group: ?NavigationGroup, items: list<NavigationItem>}>
     */
    public function groupNavigation(array $items, array $registered = []): array
    {
        $bySort = static fn (NavigationItem $first, NavigationItem $second): int => $first->getSort() <=> $second->getSort();
        usort($items, $bySort);

        $groups = [];
        $children = [];

        foreach ($items as $item) {
            $group = $item->getGroup();
            $identifier = $group instanceof UnitEnum ? $group::class . '::' . $group->name : $group;
            // Prefixed keys stay strings, so numeric labels aren't renumbered.
            $key = 'group:' . $identifier;
            $groups[$key] ??= ['key' => $identifier, ...$this->resolveNavigationGroup($group, $registered)];

            if (($parent = $item->getParentItem()) !== null) {
                $children[$key][] = [$parent, $item];
            } else {
                $groups[$key]['items'][] = $item;
            }
        }

        foreach ($groups as $key => $group) {
            $parents = [];
            $nested = [];

            foreach ($group['items'] as $index => $item) {
                $parents[$item->getKey()] ??= $index;
                $parents[$item->getLabel()] ??= $index;

                if (($page = $item->getPage()) !== null) {
                    $parents[$page::class] ??= $index;
                }

                $nested[$index] = [];

                foreach ($item->getChildItems() as $child) {
                    if ($child->isVisible() && filled(($resolved = $child->resolve())->getUrl())) {
                        $nested[$index][] = $resolved->childItems([]);
                    }
                }
            }

            foreach ($children[$key] ?? [] as [$parent, $child]) {
                if (isset($parents[$parent]) && filled($child->getUrl())) {
                    $nested[$parents[$parent]][] = $child->childItems([]);
                }
            }

            $groups[$key]['items'] = [];

            foreach ($group['items'] as $index => $item) {
                if ($nested[$index] !== [] || filled($item->getUrl())) {
                    usort($nested[$index], $bySort);
                    $groups[$key]['items'][] = $item->childItems($nested[$index]);
                }
            }

            if ($groups[$key]['items'] === []) {
                unset($groups[$key]);
            }
        }

        $groups = array_values($groups);
        // Stable, so groups with the same position keep the order of their first page.
        usort($groups, static fn (array $first, array $second): int => $first['sort'] <=> $second['sort']);

        return array_map(static fn (array $group): array => [
            'key' => $group['key'],
            'label' => $group['label'],
            'icon' => $group['icon'],
            'group' => $group['group'],
            'items' => $group['items'],
        ], $groups);
    }

    /**
     * @param  array<string | int, NavigationGroup | string>  $registered
     * @return array{label: ?string, icon: string | BackedEnum | null, group: ?NavigationGroup, sort: int, items: list<NavigationItem>}
     */
    protected function resolveNavigationGroup(string | UnitEnum | null $group, array $registered): array
    {
        if ($group === null) {
            return ['label' => null, 'icon' => null, 'group' => null, 'sort' => -1, 'items' => []];
        }

        $name = $group instanceof UnitEnum ? $group->name : $group;
        $position = 0;
        $match = null;

        // Like Classic, a group matches a `navigationGroups()` entry by its key, a string entry, or its label.
        foreach ($registered as $key => $entry) {
            if ($key === $name || $entry === $name || ($entry instanceof NavigationGroup && $entry->getLabel() === $name)) {
                $match = $entry;

                break;
            }

            $position++;
        }

        $resolved = $match instanceof NavigationGroup ? $match : (
            $group instanceof UnitEnum ? NavigationGroup::fromEnum($group) : NavigationGroup::make($name)
        );

        if ($group instanceof UnitEnum) {
            // Like Classic, enum groups follow the order of their cases.
            $sort = array_search($group, $group::cases(), strict: true);
        } else {
            $sort = $match === null ? count($registered) : $position;
        }

        return [
            'label' => $resolved->getLabel() ?? $name,
            'icon' => $resolved->getIcon(),
            'group' => $resolved,
            'sort' => (int) $sort,
            'items' => [],
        ];
    }

    /** @return array<string, mixed> */
    public function getProps(?Page $current, bool $showUserMenu = true): array
    {
        $showNavigation = $current !== null && ! $current->isSimple();
        $navigation = $current === null ? [] : $this->getNavigationProps($current);

        return [
            'id' => $this->id,
            'path' => $this->currentPath(),
            'brandName' => $this->getBrandName(),
            ...array_filter([
                'brandLogo' => $this->getBrandLogo(),
                'darkModeBrandLogo' => $this->getDarkModeBrandLogo(),
                'favicon' => $this->getFavicon(),
            ]),
            ...$this->tenantMenuProps($current),
            ...($showUserMenu ? $this->userMenuProps($current) : []),
            ...($showNavigation && $this->hasTopNavigation() ? ['topNavigation' => true] : []),
            ...($showNavigation && $this->isSidebarCollapsibleOnDesktop() ? ['sidebarCollapsibleOnDesktop' => true] : []),
            ...($showNavigation && $this->isSidebarFullyCollapsibleOnDesktop() ? ['sidebarFullyCollapsibleOnDesktop' => true] : []),
            ...($current !== null && $this->hasUnsavedChangesAlerts() ? ['unsavedChangesAlerts' => true] : []),
            'navigation' => $navigation,
        ];
    }

    /** Panel menus only link, including with POST, since their actions can't call the server. */
    private function validateMenuItem(mixed $item, string $menu): Action
    {
        if (! $item instanceof Action || ! $item->isUrlAction()) {
            throw new LogicException("{$menu} items must be URL actions without a modal.");
        }

        Schema::validate([(clone $item)->inMenu()]);

        return $item;
    }

    /**
     * @param  array<int, list<Action>>  $items
     * @return list<array<string, mixed>>
     */
    private function renderMenuItems(array $items): array
    {
        if ($items === []) {
            return [];
        }

        ksort($items);
        $actions = array_map(static fn (Action $action): Action => (clone $action)->inMenu(), array_merge(...$items));
        $rendered = Schema::render($actions, app(Context::class));

        return array_values(array_filter($rendered, static fn (array $item): bool => ! ($item['hidden'] ?? false)));
    }

    /**
     * @internal
     *
     * @return list<array<string, mixed>>
     */
    public function getNavigationProps(Page $current): array
    {
        return static::serializeNavigation($this->getNavigation($current), withGroupState: ! $current->isSimple());
    }

    /**
     * @internal
     *
     * @param  list<array{key: ?string, label: ?string, icon: string | BackedEnum | null, group: ?NavigationGroup, items: list<NavigationItem>}>  $navigation
     * @return list<array<string, mixed>>
     */
    public static function serializeNavigation(array $navigation, bool $withGroupState = true): array
    {
        return array_map(static fn (array $group): array => [
            ...($group['key'] === $group['label'] ? [] : ['key' => $group['key']]),
            ...($group['label'] === null ? [] : ['label' => $group['label']]),
            ...($group['icon'] === null ? [] : ['icon' => static::serializeIcon($group['icon'])]),
            ...($withGroupState && $group['group']?->isCollapsible() === false ? ['collapsible' => false] : []),
            ...($withGroupState && $group['group']?->isCollapsed() ? ['collapsed' => true] : []),
            'items' => array_map(static fn (NavigationItem $item): array => $item->getProps(), $group['items']),
        ], $navigation);
    }

    protected static function serializeIcon(string | BackedEnum $icon): string
    {
        return $icon instanceof BackedEnum ? (string) $icon->value : $icon;
    }
}
