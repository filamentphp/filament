<?php

namespace Filament;

use BackedEnum;
use Closure;
use Filament\Actions\ActionTrigger;
use Filament\Agents\AgentContext;
use Filament\Agents\Concerns\HasAgent;
use Filament\Collaboration\PresenceSession;
use Filament\Forms\Components\Form;
use Filament\Forms\FormState;
use Filament\Http\UploadRequest;
use Filament\Pages\Concerns\HasErrorNotifications;
use Filament\Resources\Concerns\EvaluatesResourceCallbacks;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Tree;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use ReflectionMethod;
use UnitEnum;

/** @phpstan-import-type Layout from Schema */
class Page
{
    use EvaluatesResourceCallbacks;
    use HasAgent;
    use HasErrorNotifications;

    /** @var Response | (Closure(mixed ...): Response) | null */
    protected Response | Closure | null $accessAuthorization = null;

    protected ?AgentContext $agentContext = null;

    protected ?string $title = null;

    protected ?string $heading = null;

    protected ?string $subheading = null;

    /** @var list<Component | string | Htmlable> | Schema */
    protected array | Schema $header = [];

    /** @var list<ActionTrigger> */
    protected array $headerActions = [];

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
        if (new ReflectionMethod($this, 'getAccessAuthorizationResponse')->getDeclaringClass()->getName() !== self::class) {
            return $inspection->dynamic('getAccessAuthorizationResponse()', $this->canAccess(...));
        }

        return match (true) {
            $this->accessAuthorization instanceof Closure => $inspection->dynamic('authorizeAccess() callback', $this->canAccess(...)),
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

    public function heading(?string $heading): static
    {
        $this->heading = $heading;

        return $this;
    }

    public function getHeading(): string
    {
        return filled($this->heading) ? $this->heading : $this->getTitle();
    }

    public function subheading(?string $subheading): static
    {
        $this->subheading = $subheading;

        return $this;
    }

    public function getSubheading(): ?string
    {
        return filled($this->subheading) ? $this->subheading : null;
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

    /** @param list<ActionTrigger> $actions */
    public function headerActions(array $actions): static
    {
        $this->headerActions = $actions;

        return $this;
    }

    /** @return list<ActionTrigger> */
    public function getHeaderActions(): array
    {
        return $this->headerActions;
    }

    /** @return list<ActionTrigger> */
    protected function getHeaderActionsForSchema(): array
    {
        return $this->getHeaderActions();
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
        return $this->pageSchemaWithHeader()[0];
    }

    /** @return array{Schema, 'header' | 'headerActions' | null} */
    private function pageSchemaWithHeader(): array
    {
        $content = $this->getContent();

        if ($this instanceof ResourcePage && $this->getResource()->shouldProtectAgainstConflicts()) {
            $content = clone $content;
            $content->protectsEditorsByDefault = true;
        }

        if ($this->isSimple()) {
            return [$content, null];
        }

        $header = $this->getHeader();
        $key = 'header';

        if ($header->getComponents() === []) {
            $header = $this->getHeaderActionsForSchema();
            $key = 'headerActions';

            if ($header === []) {
                return [$content, null];
            }
        }

        // Append the keyed container so content keeps its original keys and positions.
        return [(clone $content)->components([...$content->getComponents(), Flex::make($header)->key($key)]), $key];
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

    /** @return array{title: string, simple?: true, heading: string, subheading?: string, header?: list<array<string, mixed>>, headerLayout?: Layout, headerActions?: list<array<string, mixed>>, methodsUrl: string, schema: list<array<string, mixed>>, schemaLayout?: Layout} */
    public function getProps(Context $context, string $url): array
    {
        [$content, $headerKey] = $this->pageSchemaWithHeader();
        $tree = new Tree($content, $context, $context->state);
        $subheading = $this->getSubheading();
        $header = [];
        $schema = [];

        foreach ($tree->entries as $entry) {
            if ($entry->ancestors !== []) {
                continue;
            }

            if ($entry->key !== $headerKey) {
                $schema[] = $tree->renderNode($entry, $context, $context->state);

                continue;
            }

            $header[$headerKey] = $tree->render($context, $context->state, $entry);

            $layout = $entry->layoutSchema?->getLayoutProps($entry->context($context, $context->state), $entry->component);

            if (isset($layout['schemaLayout'])) {
                $header['headerLayout'] = $layout['schemaLayout'];
            }
        }

        return [
            'title' => $this->getTitle(),
            ...($this->isSimple() ? ['simple' => true] : []),
            'heading' => $this->getHeading(),
            ...($subheading === null ? [] : ['subheading' => $subheading]),
            ...$header,
            'methodsUrl' => $url,
            'schema' => $schema,
            ...$content->getLayoutProps($context),
        ];
    }
}
