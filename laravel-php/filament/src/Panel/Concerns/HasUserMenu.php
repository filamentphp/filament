<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Auth\Pages\EditProfile;
use Filament\Context;
use Filament\Heroicon;
use Filament\Localization;
use Filament\Models\Contracts\HasAvatar;
use Filament\Models\Contracts\HasName;
use Filament\Page;
use Filament\UserMenuPosition;
use Illuminate\Contracts\Auth\Authenticatable;
use LogicException;

trait HasUserMenu
{
    protected bool | Closure $hasUserMenu = true;

    protected UserMenuPosition | Closure | null $userMenuPosition = null;

    /** @var list<array<array-key, Action | Closure>> */
    protected array $userMenuItemGroups = [];

    public function userMenu(bool | Closure $condition = true, UserMenuPosition | Closure | null $position = null): static
    {
        $this->hasUserMenu = $condition;
        $this->userMenuPosition = $position;

        return $this;
    }

    public function hasUserMenu(): bool
    {
        return app(Context::class)->evaluateBoolean($this->hasUserMenu);
    }

    public function getUserMenuPosition(): UserMenuPosition
    {
        $position = app(Context::class)->evaluate($this->userMenuPosition);

        if ($position !== null && ! $position instanceof UserMenuPosition) {
            throw new LogicException('The user menu position must be a `UserMenuPosition`.');
        }

        return $position ?? UserMenuPosition::Topbar;
    }

    /** @param array<array-key, Action | Closure> | list<array<array-key, Action | Closure>> $items */
    public function userMenuItems(array $items): static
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
            throw new LogicException('Group all user menu items or none of them.');
        }

        if ($groups !== []) {
            array_push($this->userMenuItemGroups, ...$groups);
        } else {
            $last = array_pop($this->userMenuItemGroups) ?? [];
            $this->userMenuItemGroups[] = [...$last, ...$actions];
        }

        return $this;
    }

    public function hasMultipleUserMenuItemGroups(): bool
    {
        return count($this->userMenuItemGroups) > 1;
    }

    /** @return list<array<array-key, Action>> */
    public function getUserMenuItemGroups(): array
    {
        $defaults = [];
        $profile = $this->getProfilePage();

        if ($profile?->canAccess()) {
            $defaults['profile'] = Action::make('profile')->label($profile->getTitle(...))->icon(Heroicon::UserCircle)->url($this->getProfileUrl())->sort(-1);
        }

        if (isset($this->authPages['login'])) {
            $defaults['logout'] = Action::make('logout')
                ->label(static fn (): string => Localization::get('filament-panels::layout.actions.logout.label'))
                ->icon(Heroicon::ArrowLeftEndOnRectangle)
                ->url($this->authUrl('logout'))
                ->postToUrl()
                ->sort(PHP_INT_MAX);
        }

        $groups = [];
        $context = app(Context::class);

        foreach ($this->userMenuItemGroups ?: [[]] as $group) {
            $items = [];

            foreach ($group as $key => $item) {
                if ($item instanceof Closure) {
                    if (in_array($key, ['profile', 'logout'], true)) {
                        if (! isset($defaults[$key])) {
                            continue;
                        }

                        $item = $context->evaluate($item, parameters: ['action' => $defaults[$key]]) ?? $defaults[$key];
                        unset($defaults[$key]);
                    } else {
                        $item = $context->evaluate($item);
                    }

                    $item = $this->validateMenuItem($item, 'User menu');
                }

                $items[$item->getKey()] = $item;
                unset($defaults[$item->getKey()]);
            }

            $groups[] = $items;
        }

        if (isset($defaults['profile'])) {
            $groups[0] = ['profile' => $defaults['profile']] + $groups[0];
        }

        if (isset($defaults['logout'])) {
            $groups[array_key_last($groups)]['logout'] = $defaults['logout'];
        }

        return $groups;
    }

    /** @return array<array-key, Action> */
    public function getUserMenuItems(): array
    {
        $context = app(Context::class);

        return collect(array_merge(...$this->getUserMenuItemGroups()))
            ->reject(static fn (Action $action): bool => $action->isHidden($context))
            ->sortBy(static fn (Action $action): int => $action->getSort())
            ->all();
    }

    public function getUserName(Authenticatable $user): string
    {
        if ($user instanceof HasName) {
            return $user->getFilamentName();
        }

        $name = $user->name ?? $user->email ?? null;

        if (is_scalar($name) && $name !== '') {
            return (string) $name;
        }

        $identifier = $user->getAuthIdentifier();

        return is_scalar($identifier) && mb_check_encoding((string) $identifier, 'UTF-8') ? (string) $identifier : '';
    }

    public function getUserAvatarUrl(Authenticatable $user): ?string
    {
        $avatar = $user instanceof HasAvatar ? $user->getFilamentAvatarUrl() : ($user->avatar_url ?? null);

        return is_string($avatar) && $avatar !== '' ? $avatar : null;
    }

    private function validateUserMenu(): void
    {
        foreach ($this->userMenuItemGroups as $group) {
            foreach ($group as $item) {
                if ($item instanceof Action) {
                    $this->validateMenuItem($item, 'User menu');
                }
            }
        }
    }

    /** @return array<string, mixed> */
    protected function userMenuProps(?Page $current): array
    {
        $user = Context::currentUser();

        if (! $user instanceof Authenticatable || ! $this->hasUserMenu()) {
            return [];
        }

        $before = [];
        $groups = [];

        foreach ($this->getUserMenuItemGroups() as $group) {
            $items = [];

            foreach ($group as $key => $item) {
                // The profile link only leads somewhere from an ordinary page other than the profile.
                if ($key === 'profile' && ($current === null || $current instanceof EditProfile)) {
                    continue;
                }

                $sort = $item->getSort();

                if ($key === 'profile') {
                    $before[PHP_INT_MIN][] = $item;
                } elseif ($sort < 0) {
                    $before[$sort][] = $item;
                } else {
                    $items[$sort][] = $item;
                }
            }

            if ($rendered = $this->renderMenuItems($items)) {
                $groups[] = $rendered;
            }
        }

        $avatar = $this->getUserAvatarUrl($user);

        return ['userMenu' => [
            'name' => $this->getUserName($user),
            ...($avatar ? ['avatarUrl' => $avatar] : []),
            ...($current !== null && ! $current->isSimple() && $this->getUserMenuPosition() === UserMenuPosition::Sidebar ? ['position' => UserMenuPosition::Sidebar->value] : []),
            'before' => $this->renderMenuItems($before),
            'groups' => $groups,
        ]];
    }
}
