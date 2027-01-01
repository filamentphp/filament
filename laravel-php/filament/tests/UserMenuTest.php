<?php

use Filament\Actions\Action;
use Filament\Models\Contracts\HasAvatar;
use Filament\Models\Contracts\HasName;
use Filament\Page;
use Filament\Panel;
use Filament\UserMenuPosition;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Schema::create('menu_members', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('avatar_url')->nullable();
        $table->string('password')->nullable();
    });
    config(['auth.providers.users.model' => MenuMember::class]);
    $this->member = MenuMember::forceCreate(['name' => 'Asha', 'email' => 'asha@example.com']);
    $this->actingAs($this->member);
    $this->menu = fn (string $path): ?array => $this->get($path, ['X-Inertia' => 'true'])->assertOk()->json('props.panel.userMenu');
});

it('groups, sorts and hides user menu items around the profile and sign-out links', function (): void {
    $cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/user-menu.json'), true, flags: JSON_THROW_ON_ERROR);
    Panel::make('staff')->login()->canAccessPanel(true)->profile()
        ->userMenuItems([
            [
                Action::make('terms')->url('/terms')->sort(2),
                Action::make('hidden')->url('/hidden')->hidden(static fn (): bool => true),
                Action::make('help')->url('/help'),
            ],
            [Action::make('settings')->url('/settings')->sort(static fn (): int => -2)],
        ])
        ->userMenuItems([Action::make('lock')->url('/lock')->postToUrl()])
        ->userMenuItems(['logout' => static fn (Action $action): Action => $action->label('Leave')])
        ->register();

    $menu = ($this->menu)('/staff/dashboard');
    expect($menu['name'])->toBe($cases['name'])
        ->and($menu)->not->toHaveKeys(['avatarUrl', 'position'])
        ->and(array_column($menu['before'], 'key'))->toBe($cases['before'])
        ->and(array_map(static fn (array $group): array => array_column($group, 'key'), $menu['groups']))->toBe($cases['groups'])
        ->and(end($menu['groups'])[1]['props'])->toMatchArray($cases['logout']);

    expect(array_column(($this->menu)('/staff/profile')['before'], 'key'))->toBe(['settings']);
});

it('lets the user choose their name and avatar, and falls back to initials without one', function (): void {
    Panel::make('staff')->canAccessPanel(true)->register();
    expect(($this->menu)('/staff/dashboard'))->toBe(['name' => 'Asha', 'before' => [], 'groups' => [], 'themeSwitcher' => ['defaultThemeMode' => 'system']]);

    $this->member->forceFill(['avatar_url' => '/avatars/asha.png'])->save();
    expect(($this->menu)('/staff/dashboard'))->toMatchArray(['name' => 'Asha', 'avatarUrl' => '/avatars/asha.png']);

    $this->actingAs(BrandedMenuMember::query()->sole());
    expect(($this->menu)('/staff/dashboard'))->toMatchArray(['name' => 'Asha Patel', 'avatarUrl' => '/avatars/custom.png']);
});

it('hides the user menu from guests and when disabled, and moves it to the sidebar', function (): void {
    $panel = Panel::make('staff')->login()->canAccessPanel(true)->userMenu(position: UserMenuPosition::Sidebar);
    $panel->register();
    expect(($this->menu)('/staff/dashboard')['position'])->toBe('sidebar');

    $panel->userMenu(static fn (): bool => false);
    expect(($this->menu)('/staff/dashboard'))->toBeNull();

    auth()->logout();
    $panel->userMenu();
    expect(($this->menu)('/staff/login'))->toBeNull();
});

it('only accepts URL actions in the user menu, including from item functions', function (): void {
    expect(static fn () => Panel::make('staff')->userMenuItems([Action::make('archive')->action(static fn () => null)])->register())
        ->toThrow(LogicException::class, 'User menu items must be URL actions without a modal.');
    expect(static fn (): Panel => Panel::make('staff')->userMenuItems([Action::make('help')->url('/help'), [Action::make('terms')->url('/terms')]]))
        ->toThrow(LogicException::class, 'Group all user menu items or none of them.');

    Panel::make('staff')->login()->canAccessPanel(true)
        ->userMenuItems(['logout' => static fn (Action $action): Action => $action->action(static fn () => null)])
        ->pages([Page::make('dashboard')])
        ->register();
    $this->withoutExceptionHandling();
    expect(fn () => $this->get('/staff/dashboard', ['X-Inertia' => 'true']))
        ->toThrow(LogicException::class, 'User menu items must be URL actions without a modal.');
});

class MenuMember extends User
{
    protected $table = 'menu_members';

    public $timestamps = false;
}

class BrandedMenuMember extends MenuMember implements HasAvatar, HasName
{
    public function getFilamentName(): string
    {
        return "{$this->name} Patel";
    }

    public function getFilamentAvatarUrl(): ?string
    {
        return '/avatars/custom.png';
    }
}
