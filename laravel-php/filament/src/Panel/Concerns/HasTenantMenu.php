<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Context;
use Filament\Heroicon;
use Filament\Models\Contracts\HasAvatar;
use Filament\Models\Contracts\HasCurrentTenantLabel;
use Filament\Models\Contracts\HasName;
use Filament\Models\Contracts\HasTenants;
use Filament\Page;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Schema;
use Illuminate\Database\Eloquent\Model;
use LogicException;

trait HasTenantMenu
{
    protected bool | Closure $hasTenantMenu = true;

    protected bool | Closure $hasTenantSwitcher = true;

    protected bool | Closure | null $isTenantMenuSearchable = null;

    /** @var list<array<array-key, Action | Closure>> */
    protected array $tenantMenuItemGroups = [];

    public function tenantMenu(bool | Closure $condition = true): static
    {
        $this->hasTenantMenu = $condition;

        return $this;
    }

    public function hasTenantMenu(): bool
    {
        return app(Context::class)->evaluateBoolean($this->hasTenantMenu);
    }

    public function tenantSwitcher(bool | Closure $condition = true): static
    {
        $this->hasTenantSwitcher = $condition;

        return $this;
    }

    public function hasTenantSwitcher(): bool
    {
        return app(Context::class)->evaluateBoolean($this->hasTenantSwitcher);
    }

    public function searchableTenantMenu(bool | Closure | null $condition = true): static
    {
        $this->isTenantMenuSearchable = $condition;

        return $this;
    }

    public function isTenantMenuSearchable(): ?bool
    {
        $searchable = app(Context::class)->evaluate($this->isTenantMenuSearchable);

        return $searchable === null ? null : (bool) $searchable;
    }

    /** @param array<array-key, Action | Closure> | list<array<array-key, Action | Closure>> $items */
    public function tenantMenuItems(array $items): static
    {
        if ($items === []) {
            return $this;
        }

        $groups = [];
        $actions = [];

        foreach ($items as $key => $item) {
            if (is_array($item)) {
                $groups[] = $item;
            } else {
                $actions[$key] = $item;
            }
        }

        if ($groups !== [] && $actions !== []) {
            throw new LogicException('Group all tenant menu items or none of them.');
        }

        if ($groups !== []) {
            array_push($this->tenantMenuItemGroups, ...$groups);
        } else {
            $last = array_pop($this->tenantMenuItemGroups) ?? [];
            $this->tenantMenuItemGroups[] = [...$last, ...$actions];
        }

        return $this;
    }

    public function hasMultipleTenantMenuItemGroups(): bool
    {
        return count($this->tenantMenuItemGroups) > 1;
    }

    private function validateTenantMenu(): void
    {
        foreach ($this->tenantMenuItemGroups as $group) {
            foreach ($group as $item) {
                if ($item instanceof Action) {
                    $this->validateTenantMenuItem($item);
                }
            }
        }
    }

    private function validateTenantMenuItem(mixed $item): Action
    {
        if (! $item instanceof Action || ! $item->isUrlAction()) {
            throw new LogicException('Tenant menu items must be URL actions without a modal.');
        }

        Schema::validate([(clone $item)->inMenu()]);

        return $item;
    }

    public function getTenantName(Model $tenant): string
    {
        if ($tenant instanceof HasName) {
            return $tenant->getFilamentName();
        }

        $name = $tenant->name ?? $tenant->getAttribute($this->getTenantSlugAttribute() ?? $tenant->getRouteKeyName());

        return is_scalar($name) ? (string) $name : throw new LogicException('The tenant needs a name.');
    }

    public function getTenantAvatarUrl(Model $tenant): ?string
    {
        $avatar = $tenant instanceof HasAvatar ? $tenant->getFilamentAvatarUrl() : ($tenant->avatar_url ?? null);

        return is_string($avatar) ? $avatar : null;
    }

    /** @return array{name: string, avatarUrl?: string} */
    private function tenantIdentity(Model $tenant): array
    {
        $avatar = $this->getTenantAvatarUrl($tenant);

        return ['name' => $this->getTenantName($tenant), ...($avatar ? ['avatarUrl' => $avatar] : [])];
    }

    /** @return array<string, mixed> */
    protected function tenantMenuProps(?Page $current): array
    {
        $model = $this->getTenantModel();
        $tenant = request()->attributes->get('filament.tenant');

        if (! $model || ! $tenant instanceof $model || ! $this->hasTenantMenu()) {
            return [];
        }

        $user = request()->user();
        $tenants = [];

        if ($user instanceof HasTenants && $this->hasTenantSwitcher()) {
            $resource = $current instanceof ResourcePage ? $current->getResource() : null;

            // A nested resource's parent belongs to this tenant, so switch to its outermost ancestor's list instead.
            while (($registration = $resource?->resolveParentRegistration()) !== null) {
                $resource = $registration->getParentResource($this);
            }

            foreach ($user->getTenants($this) as $other) {
                if (! $other instanceof $model || ! $other->exists || $tenant->is($other) || ! $user->canAccessTenant($other)) {
                    continue;
                }

                $tenants[] = [
                    ...$this->tenantIdentity($other),
                    'url' => $resource?->hasPage('index')
                        ? $resource->getUrl('index', isAbsolute: $this->hasTenantDomain(), tenant: $other)
                        : $this->getTenantUrl($other),
                ];
            }
        }

        $before = [];
        $groups = [];

        foreach ($this->getTenantMenuItemGroups() as $group) {
            $items = [];

            foreach ($group as $item) {
                $sort = $item->getSort();

                if ($tenants !== [] && $sort < 0) {
                    $before[$sort][] = $item;
                } else {
                    $items[$sort][] = $item;
                }
            }

            if ($rendered = $this->renderMenuItems($items)) {
                $groups[] = $rendered;
            }
        }

        return ['tenantMenu' => [
            'current' => [
                ...$this->tenantIdentity($tenant),
                ...($tenant instanceof HasCurrentTenantLabel ? ['label' => $tenant->getCurrentTenantLabel()] : []),
            ],
            'tenants' => $tenants,
            'searchable' => $tenants !== [] && ($this->isTenantMenuSearchable() ?? count($tenants) >= 10),
            'before' => $this->renderMenuItems($before),
            'groups' => $groups,
        ]];
    }

    /** @return array<array-key, Action> */
    public function getTenantMenuItems(): array
    {
        $context = app(Context::class);

        return collect(array_merge(...$this->getTenantMenuItemGroups()))
            ->reject(static fn (Action $action): bool => $action->isHidden($context))
            ->sortBy(static fn (Action $action): int => $action->getSort())
            ->all();
    }

    /** @return list<array<array-key, Action>> */
    public function getTenantMenuItemGroups(): array
    {
        $defaults = [];
        $profile = $this->getTenantProfilePage();

        if ($profile?->canView()) {
            $defaults['profile'] = Action::make('profile')->label($profile->getLabel())->icon(Heroicon::Cog6Tooth)->url($this->getTenantProfileUrl())->sort(-2);
        }

        $registration = $this->getTenantRegistrationPage();

        if ($registration?->canView()) {
            $defaults['register'] = Action::make('register')->label($registration->getLabel())->icon(Heroicon::Plus)->url($this->getTenantRegistrationUrl())->sort(PHP_INT_MAX);
        }

        $groups = [];
        $context = app(Context::class);

        foreach ($this->tenantMenuItemGroups ?: [[]] as $group) {
            $items = [];

            foreach ($group as $key => $item) {
                if ($item instanceof Closure) {
                    if (in_array($key, ['profile', 'register'], true)) {
                        if (! isset($defaults[$key])) {
                            continue;
                        }

                        $item = $context->evaluate($item, parameters: ['action' => $defaults[$key]]) ?? $defaults[$key];
                        unset($defaults[$key]);
                    } else {
                        $item = $context->evaluate($item);
                    }

                    $item = $this->validateTenantMenuItem($item);
                }

                $items[$item->getKey()] = $item;
                unset($defaults[$item->getKey()]);
            }
            $groups[] = $items;
        }

        if (isset($defaults['profile'])) {
            $groups[0] = ['profile' => $defaults['profile']] + $groups[0];
        }

        if (isset($defaults['register'])) {
            $groups[array_key_last($groups)]['register'] = $defaults['register'];
        }

        return $groups;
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
}
