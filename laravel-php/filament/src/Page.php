<?php

namespace Filament;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Agents\AgentContext;
use Filament\Agents\Concerns\HasAgent;
use Filament\Collaboration\PresenceSession;
use Filament\Forms\Components\Form;
use Filament\Forms\FormState;
use Filament\Http\UploadRequest;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Concerns\HasErrorNotifications;
use Filament\Pages\Concerns\HasFilters;
use Filament\Pages\Concerns\HasUnsavedDataChangesAlert;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Resources\Concerns\EvaluatesResourceCallbacks;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Pages\RecordPage;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\PageStateReads;
use Filament\Schemas\Tree;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use LogicException;
use ReflectionMethod;
use UnitEnum;

class Page
{
    use EvaluatesResourceCallbacks;
    use HasAgent;
    use HasErrorNotifications;
    use HasFilters;
    use HasUnsavedDataChangesAlert;

    /** @var Response | (Closure(mixed ...): Response) | null */
    protected Response | Closure | null $accessAuthorization = null;

    protected ?AgentContext $agentContext = null;

    protected ?string $title = null;

    protected ?string $heading = null;

    protected ?Schema $headingSchema = null;

    protected ?string $subheading = null;

    protected ?Schema $subheadingSchema = null;

    protected ?string $breadcrumb = null;

    /** @var array<string | Htmlable> | (Closure(mixed ...): array<string | Htmlable>) | null */
    protected array | Closure | null $breadcrumbs = null;

    /** @var list<Component | string | Htmlable> | Schema */
    protected array | Schema $header = [];

    protected ?Schema $headerActions = null;

    /** @var list<Component | string | Htmlable> | Schema */
    protected array | Schema $footer = [];

    protected ?string $navigationLabel = null;

    protected string | BackedEnum | null $navigationIcon = null;

    protected string | BackedEnum | null $activeNavigationIcon = null;

    protected ?int $navigationSort = null;

    protected string | UnitEnum | null $navigationGroup = null;

    /** @var string | (Closure(mixed ...): ?string) | null */
    protected string | Closure | null $navigationParentItem = null;

    /** @var string | int | (Closure(mixed ...): (string | int | null)) | null */
    protected string | int | Closure | null $navigationBadge = null;

    /** @var string | BackedEnum | (Closure(mixed ...): (string | BackedEnum | null)) | null */
    protected string | BackedEnum | Closure | null $navigationBadgeColor = null;

    /** @var string | (Closure(mixed ...): ?string) | null */
    protected string | Closure | null $navigationBadgeTooltip = null;

    /** @var bool | (Closure(mixed ...): bool) */
    protected bool | Closure $shouldRegisterNavigation = true;

    protected ?SubNavigationPosition $subNavigationPosition = null;

    /** @var list<Component | string | Htmlable> | Schema */
    protected array | Schema $content = [];

    public function __construct(
        protected ?string $slug = null,
    ) {}

    public static function make(?string $slug = null): static
    {
        return app(static::class, ['slug' => $slug]);
    }

    public function agentContext(?AgentContext $context): static
    {
        $this->agentContext = $context;

        return $this;
    }

    public function getAgentContext(): AgentContext
    {
        return $this->configureAgentContext(clone ($this->agentContext ?? AgentContext::make()));
    }

    public function configureAgentContext(AgentContext $context): AgentContext
    {
        return $context;
    }

    public function authorizeAccess(Response | Closure | null $authorization): static
    {
        $this->accessAuthorization = $authorization;

        return $this;
    }

    public function getAccessAuthorizationResponse(): Response
    {
        if (! $this->accessAuthorization instanceof Closure) {
            return $this->accessAuthorization ?? Response::allow();
        }

        try {
            return $this->evaluate($this->accessAuthorization, ['page' => $this]);
        } catch (AuthorizationException $exception) {
            return $exception->toResponse();
        }
    }

    final public function canAccess(): bool
    {
        return $this->getAccessAuthorizationResponse()->allowed();
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     */
    final public function inspectAccess(Inspection $inspection): array
    {
        // A record page's own check receives its record, which inspection doesn't have.
        $resolve = $this instanceof RecordPage ? null : $this->canAccess(...);

        if (new ReflectionMethod($this, 'getAccessAuthorizationResponse')->getDeclaringClass()->getName() !== self::class) {
            return $inspection->dynamic('getAccessAuthorizationResponse()', $resolve);
        }

        return match (true) {
            $this->accessAuthorization instanceof Closure => $inspection->dynamic('authorizeAccess() callback', $resolve),
            $this->accessAuthorization instanceof Response => Inspection::fixed($this->accessAuthorization->allowed()),
            default => Inspection::none(),
        };
    }

    public function title(?string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getTitle(): string
    {
        if (filled($this->title)) {
            return $this->title;
        }

        $slug = $this->getSlug();

        return $slug === 'dashboard' ? Localization::get('filament-panels::pages/dashboard.title') : ucwords(str_replace('-', ' ', $slug));
    }

    public function getSlug(): string
    {
        return $this->slug ?? Str::kebab(class_basename(static::class));
    }

    /** @param list<Component | string | Htmlable> | Schema | string | Htmlable | null $heading */
    public function heading(array | Schema | string | Htmlable | null $heading): static
    {
        $this->heading = is_string($heading) ? $heading : null;
        $this->headingSchema = is_string($heading) || $heading === null ? null : Schema::from($heading instanceof Htmlable ? [$heading] : $heading);

        return $this;
    }

    public function getHeading(): string | Htmlable | null
    {
        return filled($this->heading) ? $this->heading : $this->getDefaultHeading();
    }

    protected function getDefaultHeading(): string
    {
        return $this->getTitle();
    }

    /** @param list<Component | string | Htmlable> | Schema | string | Htmlable | null $subheading */
    public function subheading(array | Schema | string | Htmlable | null $subheading): static
    {
        $this->subheading = is_string($subheading) ? $subheading : null;
        $this->subheadingSchema = is_string($subheading) || $subheading === null ? null : Schema::from($subheading instanceof Htmlable ? [$subheading] : $subheading);

        return $this;
    }

    public function getSubheading(): string | Htmlable | null
    {
        return filled($this->subheading) ? $this->subheading : null;
    }

    public function breadcrumb(?string $label): static
    {
        $this->breadcrumb = $label;

        return $this;
    }

    public function getBreadcrumb(): ?string
    {
        return $this->breadcrumb;
    }

    /** @param array<string | Htmlable> | Closure | null $breadcrumbs */
    public function breadcrumbs(array | Closure | null $breadcrumbs): static
    {
        $this->breadcrumbs = $breadcrumbs;

        return $this;
    }

    /** @return array<string | Htmlable> */
    public function getBreadcrumbs(): array
    {
        if ($this->breadcrumbs instanceof Closure) {
            return $this->evaluate($this->breadcrumbs, ['page' => $this]);
        }

        return $this->breadcrumbs ?? $this->getDefaultBreadcrumbs();
    }

    /** @return array<string | Htmlable> */
    protected function getDefaultBreadcrumbs(): array
    {
        $breadcrumb = $this->getBreadcrumb();

        return $breadcrumb === null ? [] : [$breadcrumb];
    }

    /** @param list<Component | string | Htmlable> | Schema $components */
    public function header(array | Schema $components): static
    {
        $this->header = Schema::from($components);

        return $this;
    }

    public function getHeader(): Schema
    {
        return $this->configureHeader($this->schemaForConfiguration($this->header, 'configureHeader'));
    }

    public function configureHeader(Schema $schema): Schema
    {
        return $schema;
    }

    /** @param list<Component | string | Htmlable> | Schema $actions */
    public function headerActions(array | Schema $actions): static
    {
        $this->headerActions = Schema::from($actions);

        return $this;
    }

    /** @return list<Component | string | Htmlable> */
    public function getHeaderActions(): array
    {
        return $this->headerActions?->getComponents() ?? [];
    }

    protected function getHeaderActionsForSchema(): Schema
    {
        return Schema::from($this->headerActions ?? [])->components($this->getHeaderActions());
    }

    /** @param list<Component | string | Htmlable> | Schema $components */
    public function footer(array | Schema $components): static
    {
        $this->footer = Schema::from($components);

        return $this;
    }

    public function getFooter(): Schema
    {
        return $this->configureFooter($this->schemaForConfiguration($this->footer, 'configureFooter'));
    }

    public function configureFooter(Schema $schema): Schema
    {
        return $schema;
    }

    public function navigationLabel(?string $label): static
    {
        $this->navigationLabel = $label;

        return $this;
    }

    public function getNavigationLabel(): string
    {
        return filled($this->navigationLabel) ? $this->navigationLabel : $this->getTitle();
    }

    public function navigationIcon(string | BackedEnum | null $icon): static
    {
        $this->navigationIcon = $icon;

        return $this;
    }

    public function getNavigationIcon(): string | BackedEnum | null
    {
        return filled($this->navigationIcon) ? $this->navigationIcon : null;
    }

    public function activeNavigationIcon(string | BackedEnum | null $icon): static
    {
        $this->activeNavigationIcon = $icon;

        return $this;
    }

    public function getActiveNavigationIcon(): string | BackedEnum | null
    {
        return filled($this->activeNavigationIcon) ? $this->activeNavigationIcon : $this->getNavigationIcon();
    }

    public function navigationSort(?int $sort): static
    {
        $this->navigationSort = $sort;

        return $this;
    }

    public function getNavigationSort(): ?int
    {
        return $this->navigationSort;
    }

    public function navigationGroup(string | UnitEnum | null $group): static
    {
        $this->navigationGroup = $group;

        return $this;
    }

    public function getNavigationGroup(): string | UnitEnum | null
    {
        return filled($this->navigationGroup) ? $this->navigationGroup : null;
    }

    public function navigationParentItem(string | Closure | null $item): static
    {
        $this->navigationParentItem = $item;

        return $this;
    }

    public function getNavigationParentItem(): ?string
    {
        return $this->navigationParentItem instanceof Closure ? $this->evaluate($this->navigationParentItem) : $this->navigationParentItem;
    }

    public function navigationBadge(string | int | Closure | null $badge): static
    {
        $this->navigationBadge = $badge;

        return $this;
    }

    public function getNavigationBadge(): ?string
    {
        $badge = $this->navigationBadge instanceof Closure ? $this->evaluate($this->navigationBadge) : $this->navigationBadge;

        return filled($badge) ? (string) $badge : null;
    }

    public function navigationBadgeColor(string | BackedEnum | Closure | null $color): static
    {
        $this->navigationBadgeColor = $color;

        return $this;
    }

    public function getNavigationBadgeColor(): string | BackedEnum | null
    {
        return $this->navigationBadgeColor instanceof Closure ? $this->evaluate($this->navigationBadgeColor) : $this->navigationBadgeColor;
    }

    public function navigationBadgeTooltip(string | Closure | null $tooltip): static
    {
        $this->navigationBadgeTooltip = $tooltip;

        return $this;
    }

    public function getNavigationBadgeTooltip(): ?string
    {
        return $this->navigationBadgeTooltip instanceof Closure ? $this->evaluate($this->navigationBadgeTooltip) : $this->navigationBadgeTooltip;
    }

    public function registerNavigation(bool | Closure $condition = true): static
    {
        $this->shouldRegisterNavigation = $condition;

        return $this;
    }

    public function shouldRegisterNavigation(): bool
    {
        return $this->shouldRegisterNavigation instanceof Closure ? $this->evaluate($this->shouldRegisterNavigation) : $this->shouldRegisterNavigation;
    }

    public function subNavigationPosition(?SubNavigationPosition $position): static
    {
        $this->subNavigationPosition = $position;

        return $this;
    }

    public function getSubNavigationPosition(): SubNavigationPosition
    {
        return $this->subNavigationPosition ?? Panel::fromRequest(request())->getSubNavigationPosition();
    }

    /** @return array<NavigationItem> */
    public function getSubNavigation(): array
    {
        return [];
    }

    /** @return list<array<string, mixed>> */
    private function getSubNavigationProps(): array
    {
        $items = [];

        foreach ($this->getSubNavigation() as $item) {
            if ($item->isVisible()) {
                $items[] = $item->resolve();
            }
        }

        // A page without sub-navigation can render outside a panel.
        if ($items === []) {
            return [];
        }

        $navigation = Panel::fromRequest(request())->groupNavigation($items);
        $count = 0;

        foreach ($navigation as $group) {
            foreach ($group['items'] as $item) {
                $count += (filled($item->getUrl()) ? 1 : 0) + count($item->getChildItems());
            }
        }

        // One remaining entry has nowhere else to go.
        return $count > 1 ? Panel::serializeNavigation($navigation) : [];
    }

    /** @param list<Component | string | Htmlable> | Schema $components */
    public function content(array | Schema $components): static
    {
        $this->content = Schema::from($components);

        return $this;
    }

    public function getContent(): Schema
    {
        return $this->configureContent($this->schemaForConfiguration($this->content, 'configureContent'));
    }

    /** @param list<Component | string | Htmlable> | Schema $components */
    private function schemaForConfiguration(array | Schema $components, string $hook): Schema
    {
        // Only copy existing components when a page hook can modify them.
        return match (true) {
            $components === [] => Schema::make(),
            new ReflectionMethod($this, $hook)->getDeclaringClass()->name === self::class => Schema::from($components),
            default => Schema::forConfiguration($components),
        };
    }

    public function configureContent(Schema $schema): Schema
    {
        return $schema;
    }

    /** @internal */
    public function getPageSchema(): Schema
    {
        return $this->pageSchemaWithAreas($this->getContent())[0];
    }

    /** @return array{Schema, array<string, Schema>} */
    private function pageSchemaWithAreas(Schema $content): array
    {
        if ($this instanceof ResourcePage && $this->getResource()->shouldProtectAgainstConflicts()) {
            $content = clone $content;
            $content->protectsEditorsByDefault = true;
        }

        $areas = [];

        if (! $this->isSimple()) {
            $header = $this->getHeader();

            if ($header->getComponents() !== []) {
                $areas['header'] = $header;
            } else {
                // Overridden text getters replace configured schemas but can only run during rendering.
                if ($this->headingSchema !== null && new ReflectionMethod($this, 'getHeading')->getDeclaringClass()->name === self::class) {
                    $areas['heading'] = $this->headingSchema;
                }

                if ($this->subheadingSchema !== null && new ReflectionMethod($this, 'getSubheading')->getDeclaringClass()->name === self::class) {
                    $areas['subheading'] = $this->subheadingSchema;
                }

                $areas['headerActions'] = $this->getHeaderActionsForSchema();
            }
        }

        $areas['footer'] = $this->getFooter();
        $areas = array_filter($areas, static fn (Schema $area): bool => $area->getRootComponents() !== []);

        // Append the keyed areas so content keeps its original keys and positions.
        if ($areas !== []) {
            $components = $content->getComponents();

            foreach ($areas as $key => $area) {
                $components[] = Flex::make($area)->key($key);
            }

            $content = (clone $content)->components($components);
        }

        return [$content, $areas];
    }

    public function validate(): void
    {
        Schema::validate($this->getPageSchema());
    }

    /**
     * @param  UploadRequest | array{component: string, form?: ?string, method: string, arguments: array<string, mixed>, state: array<string, mixed>, updated: list<string>, old: array<string, mixed>}  $request
     * @return ($request is UploadRequest ? Upload : array<string, mixed>)
     */
    public function call(Context $context, array | UploadRequest $request, bool $readOnly = false): array | Upload
    {
        if ($readOnly) {
            abort_if($request instanceof UploadRequest || in_array($request['method'], ['action', 'prepareSurface', 'readSurface', 'surface', 'applySurface'], true), 403);
        }

        if (is_array($request) && $request['component'] === 'filament:pageFilters') {
            abort_if($readOnly || $this->isSimple(), 404);

            return ['result' => $this->applyFilters($context, $request['method'], $request['arguments'])];
        }

        $state = new FormState;
        $tree = new Tree($this->getPageSchema(), $context, $state);
        $component = $request instanceof UploadRequest ? $request->component : $request['component'];
        $form = $request instanceof UploadRequest ? $request->form : ($request['form'] ?? null);

        if (is_array($request) && $request['method'] === 'filament:presence') {
            return ['result' => new PresenceSession($context, $tree, $state)->handle($component, $form, $request['arguments'])];
        }

        if (is_array($request) && in_array($request['method'], ['filament:authorizeRealtime', 'filament:refreshSubject'], true)) {
            $entry = $tree->find($component) ?? abort(404);
            abort_if($form !== null || $entry->isHidden($context, $state), 404);
            $updates = $tree->realtimeSubscription($entry, $entry->context($context, $state)) ?? abort(404);
            abort_unless($updates['scope'] === ($request['arguments']['scope'] ?? null), 404);

            return ['result' => $request['method'] === 'filament:refreshSubject'
                ? $tree->renderNode($entry, $context, $state, updates: $updates)
                : app(Realtime::class)->authorize($updates['channel'], $request['arguments']['socketId'] ?? null)];
        }

        if (is_array($request) && $request['method'] === 'filament:notificationAction') {
            // A notification button names an action on this page, which checks access as its own button would.
            $entry = $tree->findAction($component);
            $action = $entry?->component;

            if (! $action instanceof Action || filled($form) || $tree->formFor($entry->key) !== null || $entry->isHidden($context, $state) || ! $action->canRunFromNotification()) {
                abort(404);
            }

            $feedback = $action->getNotificationFeedback($entry->context($context, $state));

            return [
                ...$this->call($context, ['component' => $entry->key, 'method' => 'action', 'arguments' => [], 'state' => [], 'updated' => [], 'old' => []], $readOnly),
                ...$feedback !== [] ? ['feedback' => $feedback] : [],
            ];
        }

        // Dotted keys can share a prefix across forms. Resolve only the requested form.
        if ($form !== null && $form !== '') {
            $entry = $tree->find($form);
            abort_unless($entry?->component instanceof Form && ($component === $form || str_starts_with($component, $form . '.')), 404);
        } else {
            // A removed page target must not move its batch into a same-prefix form.
            $entry = is_array($request) && in_array($request['method'], ['filament:refresh', 'filament:load'], true) && $form === ''
                ? null
                : $tree->formFor($component);
        }

        if ($entry?->component instanceof Form) {
            abort_if($entry->component->shouldSubmitDirectly() || $entry->isHidden($context, $state), 404);

            return $entry->component->call($context, $entry->key, $request, $entry->isDisabled($context, $state), $readOnly);
        }

        if (is_array($request) && $request['method'] === 'filament:load') {
            return ['result' => $tree->load($component, $context, $state, $request['arguments'])];
        }

        if (is_array($request) && $request['method'] === 'filament:refresh') {
            return ['result' => $tree->refresh($component, $context, $state, $request['arguments'])];
        }

        if ($request instanceof UploadRequest) {
            return $request->resolve($tree->find($component), $context, $state);
        }

        return $tree->callComponent($context, $state, $request, $readOnly);
    }

    public function isSimple(): bool
    {
        return $this instanceof SimplePage;
    }

    /** @return array<string, mixed> */
    public function getProps(Context $context, string $url): array
    {
        $content = $this->getContent();
        [$page, $areas] = $this->pageSchemaWithAreas($content);
        $heading = $this->getHeading();
        $subheading = $this->getSubheading();
        $props = [];
        $schema = [];

        if (! $this->isSimple() && ! isset($areas['header'])) {
            if ($heading instanceof Htmlable) {
                $props['headingSchema'] = Schema::render([$heading], $context);
            }

            if ($subheading instanceof Htmlable) {
                $props['subheadingSchema'] = Schema::render([$subheading], $context);
            }

            foreach ($this->getBreadcrumbs() as $link => $label) {
                $props['breadcrumbs'][] = ['label' => Html::content($label), ...(is_string($link) ? ['url' => $link] : [])];
            }
        }

        $filters = $this->isSimple() ? [] : $this->getFiltersProps($context);
        $reads = PageStateReads::of($context->request);
        $reads->takeUnclaimed();
        $tree = new Tree($page, $context, $context->state);

        foreach ($tree->entries as $entry) {
            if ($entry->ancestors !== []) {
                continue;
            }

            $key = $entry->key;

            if (! isset($areas[$key])) {
                $schema[] = $tree->renderNode($entry, $context, $context->state);

                continue;
            }

            $props[in_array($key, ['heading', 'subheading'], true) ? $key . 'Schema' : $key] = $tree->render($context, $context->state, $entry);

            $layout = $entry->layoutSchema?->getLayoutProps($entry->context($context, $context->state), $entry->component);

            if (isset($layout['schemaLayout'])) {
                $props[$key . 'Layout'] = $layout['schemaLayout'];
            }
        }

        $subNavigation = $this->isSimple() ? [] : $this->getSubNavigationProps();

        if ($subNavigation !== []) {
            $props['subNavigation'] = $subNavigation;
            $position = $this->getSubNavigationPosition();

            if ($position !== SubNavigationPosition::Start) {
                $props['subNavigationPosition'] = $position->value;
            }
        }

        if ($reads->takeUnclaimed() !== []) {
            throw new LogicException('A component that reads page state, such as page filters, needs a key() and must be read-only, so it can refresh when the state changes.');
        }

        return [
            'title' => $this->getTitle(),
            ...($this->isSimple() ? ['simple' => true] : []),
            ...($this->hasUnsavedDataChangesAlert() ? ['unsavedDataChangesAlert' => true] : []),
            'heading' => is_string($heading) && filled($heading) ? $heading : $this->getTitle(),
            ...(is_string($subheading) ? ['subheading' => $subheading] : []),
            ...$props,
            ...$filters,
            'methodsUrl' => $url,
            'schema' => $schema,
            ...$content->getLayoutProps($context),
        ];
    }
}
