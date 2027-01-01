<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Agents\Agent;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Inspection;
use Filament\Page;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Schemas\Components\Component;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Route;
use LogicException;

trait CanBeInspected
{
    public function inspect(): Inspection
    {
        if (! app()->bound('filament.panels.' . $this->id)) {
            throw new LogicException("Register panel [{$this->id}] before inspecting it.");
        }

        return Inspection::make($this);
    }

    /**
     * @return array<string, mixed>
     *
     * @internal
     */
    public function getInspectionFacts(Inspection $inspection): array
    {
        // Some routes are named after they're added, which Laravel indexes only after the app boots.
        Route::getRoutes()->refreshNameLookups();

        /** @var array{actions: array<string, array<string, array<string, string>>>, controls: array<string, array<string, list<Action>>>, reads: array<string, array<string, array<string, string>>>, unknown: array<string, string>} $placements */
        $placements = ['actions' => [], 'controls' => [], 'reads' => [], 'unknown' => []];
        $pageAccess = [];
        $pages = [];

        foreach ($this->pages as $page) {
            $fact = $page->inspectAccess($inspection);
            $pageAccess[$page->getSlug()] = $fact;

            if ($inspection->isResolved() && (($fact['resolved'] ?? $fact['value'] ?? null) === false)) {
                continue;
            }

            $pages[] = $page;
            $this->findPlacements($page->getPageSchema()->getComponents(), $page->getSlug(), $placements);
        }

        // Embedded schemas place components outside any page.
        foreach ($this->embeddableSchemas as $schema) {
            $this->findPlacements($schema->getComponents(), '_schemas/' . $schema->getName(), $placements);
        }

        $access = match (true) {
            $this->canAccessPanel === null => Inspection::none(),
            is_bool($this->canAccessPanel) => Inspection::fixed($this->canAccessPanel),
            default => $inspection->dynamic('canAccessPanel() callback', fn (): bool => ($user = Context::currentUser()) !== null && $this->allowsAccess($user)),
        };
        $verification = match (true) {
            ! $this->hasEmailVerification() => [],
            $this->isEmailVerificationRequired instanceof Closure => ['emailVerification' => $inspection->dynamic('requiresEmailVerification() callback', fn (): bool => $this->isEmailVerificationRequired())],
            default => ['emailVerification' => Inspection::fixed($this->isEmailVerificationRequired)],
        };
        $interfaces = ['ui' => [
            'path' => $this->path,
            'authentication' => $this->canAccessPanel === null ? Inspection::none() : Inspection::fixed('user'),
            'access' => $access,
            'pageAccess' => $pageAccess,
            ...$verification,
            'middleware' => $this->middlewareFact([...($this->middlewareGroup === 'web' ? [] : [$this->middlewareGroup]), ...$this->middleware]),
        ]];

        if (($this->resourceApis !== []) || $this->hasOpenApi) {
            $interfaces['api'] = [
                'path' => '/' . $this->tenantRoutePath("api/{$this->id}"),
                'authentication' => Inspection::fixed('user'),
                'access' => $access,
                ...$verification,
                'middleware' => $this->middlewareFact([...$this->apiMiddleware, ...$this->middleware]),
                'openApi' => $this->hasOpenApi,
            ];
        }

        [$agentTools, $agentLocations] = $this->inspectAgentTools($pages);

        if ($agentLocations !== []) {
            $interfaces['agent'] = ['resourceTools' => $agentLocations];
        }

        $resources = [];

        foreach ($this->resources as $slug => $resource) {
            $api = $this->resourceApis[$slug] ?? null;
            $routes = [];

            foreach ($api?->getRoutes() ?? [] as $operation => $definition) {
                $routes[isset($definition['list']) ? "lists.{$definition['list']}" : ($operation === 'show' ? 'record' : 'list')] = $this->describeRoute("filament.{$this->id}.api.{$slug}.{$operation}");
            }

            $ui = [];

            foreach ($placements['reads'][$slug] ?? [] as $list => $slugs) {
                $ui[$list === '' ? 'list' : "lists.{$list}"] = $this->uiPlacementFact($placements, $slugs);
            }

            // Record pages come from routes, so callbacks can't add more.
            $recordPages = [];

            foreach ($pages as $page) {
                if ($page instanceof ResourcePage && ($page->getResource() === $resource) && str_contains($page->getSlug(), '{record}')) {
                    $recordPages[] = $page->getSlug();
                }
            }

            if ($recordPages !== []) {
                $ui['record'] = ['pages' => $recordPages];
            }

            $facts = $resource->getInspectionFacts($inspection, $this, $api, array_filter($routes), $ui, $this->uiPlacementFact($placements, null), $this->describeRoute("filament.{$this->id}.schemas.resources.{$slug}"), $this->describeRoute("filament.{$this->id}.data.{$slug}"), $agentTools[$slug] ?? []);
            $actions = [];

            foreach ($resource->getRegisteredActionNames() as $name) {
                $action = $resource->getAction($name);
                $prefix = "filament.{$this->id}.api.{$slug}";
                $operation = array_find_key($this->apiWrites[$slug] ?? [], static fn (Action $write): bool => $write->getKey() === $name);
                $routes = array_filter([
                    'route' => $this->describeRoute("{$prefix}.actions.{$name}"),
                    'results' => $this->describeRoute("{$prefix}.results.{$name}"),
                    'write' => $operation === null ? null : $this->describeRoute("{$prefix}.{$operation}"),
                ]);
                $actions[$name] = $action->getInspectionFacts(
                    $inspection,
                    $this->uiPlacementFact($placements, $placements['actions'][$slug][$name] ?? null),
                    $routes ?: null,
                    $placements['controls'][$slug][$name] ?? [],
                );
                $tool = match (true) {
                    $action instanceof CreateAction && ($name === CreateAction::getDefaultName()) => 'create',
                    $action instanceof EditAction && ($name === EditAction::getDefaultName()) => 'update',
                    default => null,
                };

                if (isset($agentTools[$slug][$tool])) {
                    // Writable attributes depend on access, as for API writes.
                    $actions[$name]['agent'] = ['tool' => "{$slug}_{$tool}", 'agents' => $agentTools[$slug][$tool], 'input' => $inspection->dynamic('attribute access')];
                }
            }

            if ($actions !== []) {
                $facts['actions'] = $actions;
            }

            $resources[$slug] = $facts;
        }

        $actions = [];

        foreach ($this->getRegisteredActionNames() as $name) {
            $actions[$name] = $this->getAction($name)->getInspectionFacts($inspection, $this->uiPlacementFact($placements, $placements['actions'][''][$name] ?? null), null);
        }

        return array_filter([
            'panel' => $this->id,
            'interfaces' => $interfaces,
            'resources' => $resources,
            'actions' => $actions,
        ], static fn (mixed $value): bool => $value !== []);
    }

    /**
     * Lists where agents offer each resource tool, without running `resourceTools()` callbacks.
     *
     * @param  list<Page>  $pages
     * @return array{array<string, array<string, list<string>>>, array<string, array<string, mixed>>}
     */
    private function inspectAgentTools(array $pages): array
    {
        $owners = ['panel' => $this];

        foreach ($this->resources as $slug => $resource) {
            $owners["resources.{$slug}"] = $resource;
        }

        foreach ($pages as $page) {
            $owners["pages.{$page->getSlug()}"] = $page;
        }

        $tools = [];
        $locations = [];

        foreach ($owners as $location => $owner) {
            $agent = $owner->getAgent();

            if (! $agent instanceof Agent || ($agent->getResourceTools() === [])) {
                continue;
            }

            $resources = $agent->getResourceTools();

            if ($resources instanceof Closure) {
                $locations[$location] = Inspection::unknown('resourceTools() lists the tools in a callback.');

                continue;
            }

            $locations[$location] = Inspection::fixed($resources);

            foreach ($resources as $slug => $operations) {
                foreach (is_array($operations) ? $operations : [] as $operation) {
                    if (is_string($operation)) {
                        $tools[(string) $slug][$operation][] = $location;
                    }
                }
            }
        }

        return [$tools, $locations];
    }

    /**
     * @param  list<Component>  $components
     * @param  array{actions: array<string, array<string, array<string, string>>>, controls: array<string, array<string, list<Action>>>, reads: array<string, array<string, array<string, string>>>, unknown: array<string, string>}  $placements
     */
    private function findPlacements(array $components, string $page, array &$placements, ?string $tableResource = null): void
    {
        foreach ($components as $component) {
            if ($component instanceof Action) {
                $registration = ($component instanceof BulkAction && ! $component->hasBulkHandler() && $tableResource !== null)
                    ? [$tableResource, $component->getRecordActionName()]
                    : $component->getRegistration();

                if ($registration !== null) {
                    [$owner, $name] = $registration;
                    $placements['actions'][$owner ?? ''][$name][$page] = $page;
                    $placements['controls'][$owner ?? ''][$name][] = $component;
                }
            }

            if (($component instanceof Table) && (($slug = $component->getResourceSlug()) !== null)) {
                foreach ($component->getListNames() as $list) {
                    $placements['reads'][$slug][$list ?? ''][$page] = $page;
                }
            }

            foreach ($component->getSurfaces() as $surface) {
                $children = $surface->getFixedComponents();

                if ($children === null) {
                    $placements['unknown'][$page] = $page;
                } else {
                    $this->findPlacements($children, $page, $placements);
                }
            }

            foreach ($component->getSlots() as $slot) {
                $owner = $component instanceof Table && in_array($slot->getKey(), ['headerActions', 'toolbarActions', 'header', 'footer'], true) ? $component->getResourceSlug() : null;
                $this->findPlacements([$slot], $page, $placements, $owner);
            }

            if ($component->hasDynamicSchema()) {
                $placements['unknown'][$page] = $page;

                continue;
            }

            $schema = match (true) {
                $component instanceof Form => $component->getSchemaWithActions(),
                $component instanceof Field => $component->getItemSchema() ?? $component->getSchema(),
                default => $component->getSchema(),
            };

            $this->findPlacements($schema->getComponents(), $page, $placements, $tableResource);
        }
    }

    /**
     * Lists the pages that place a read or action, or explains why Filament can't tell.
     *
     * @param  array{unknown: array<string, string>}  $placements
     * @param  array<string, string> | null  $pages
     * @return array<string, mixed> | null
     */
    private function uiPlacementFact(array $placements, ?array $pages): ?array
    {
        // A page built in a callback may also place it, so a list of other pages is incomplete.
        $unknown = array_diff_key($placements['unknown'], $pages ?? []);

        if ($unknown === []) {
            return ($pages === null) ? null : ['pages' => array_values($pages)];
        }

        $unknownPages = implode(', ', $unknown);
        $reason = (count($unknown) === 1)
            ? "Page [{$unknownPages}] builds part of its content in a callback."
            : "Pages [{$unknownPages}] build part of their content in a callback.";

        return ['pages' => Inspection::unknown(($pages === null) ? $reason : 'Placed on [' . implode(', ', $pages) . "]. {$reason}")];
    }

    private function describeRoute(string $name): ?string
    {
        $route = Route::getRoutes()->getByName($name);

        if ($route === null) {
            return null;
        }

        /** @var list<string> $methods */
        $methods = $route->methods();

        return implode('|', array_diff($methods, ['HEAD'])) . ' /' . $route->uri();
    }

    /**
     * @param  list<string>  $middleware
     * @return array<string, mixed>
     */
    private function middlewareFact(array $middleware): array
    {
        return $middleware === []
            ? Inspection::none()
            : Inspection::unknown("Filament can't tell what [" . implode(', ', $middleware) . '] checks.');
    }
}
