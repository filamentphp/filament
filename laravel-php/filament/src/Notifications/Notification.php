<?php

namespace Filament\Notifications;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Color;
use Filament\Context;
use Filament\Html;
use Filament\Schemas\Components\Link;
use Filament\Size;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Support\Facades\Notification as LaravelNotification;
use Illuminate\Support\Str;
use LogicException;

class Notification
{
    protected string | Htmlable | null $title = null;

    protected string | Htmlable | null $body = null;

    protected ?string $status = null;

    protected string | BackedEnum | null $icon = null;

    protected string | BackedEnum | null $iconColor = null;

    protected string | BackedEnum | null $color = null;

    protected bool $isPersistent = false;

    /** @var array<Action> | Closure(): array<Action> */
    protected array | Closure $actions = [];

    public function __construct(
        protected ?string $id = null,
    ) {}

    public static function make(?string $id = null): static
    {
        return app(static::class, ['id' => $id]);
    }

    public function title(string | Htmlable $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function body(string | Htmlable | null $body): static
    {
        $this->body = $body;

        return $this;
    }

    public function status(?string $status): static
    {
        if (! in_array($status, [null, 'success', 'info', 'warning', 'danger'], true)) {
            throw new LogicException('Invalid notification status.');
        }

        $this->status = $status;

        return $this;
    }

    public function success(): static
    {
        return $this->status('success');
    }

    public function info(): static
    {
        return $this->status('info');
    }

    public function warning(): static
    {
        return $this->status('warning');
    }

    public function danger(): static
    {
        return $this->status('danger');
    }

    public function icon(string | BackedEnum | null $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    public function iconColor(string | BackedEnum | null $color): static
    {
        $this->iconColor = $color;

        return $this;
    }

    public function color(string | BackedEnum | null $color): static
    {
        $this->color = $color;

        return $this;
    }

    public function persistent(bool $condition = true): static
    {
        $this->isPersistent = $condition;

        return $this;
    }

    /** @param  array<Action> | Closure(): array<Action>  $actions */
    public function actions(array | Closure $actions): static
    {
        $this->actions = $actions;

        return $this;
    }

    /** @return list<Action> */
    public function getActions(): array
    {
        $actions = $this->actions instanceof Closure ? app()->call($this->actions) : $this->actions;

        if (! is_array($actions)) {
            throw new LogicException('Notification actions must be a list of actions.');
        }

        return array_values(array_map(static function (mixed $action): Action {
            if (! $action instanceof Action) {
                throw new LogicException('Notification actions must be a list of actions.');
            }

            return (clone $action)->defaultTrigger(Link::make()->size(Size::Small));
        }, $actions));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $icon = $this->icon instanceof BackedEnum ? $this->icon->value : $this->icon;

        if (is_int($icon)) {
            throw new LogicException('A notification icon must be a string or a string-backed enum.');
        }

        return array_filter([
            'title' => Html::content($this->title ?? throw new LogicException('A notification requires a title.')),
            'body' => $this->body === null ? null : Html::content($this->body),
            'status' => $this->status,
            'icon' => $icon,
            'iconColor' => $this->iconColor === null ? null : Color::resolveName($this->iconColor, 'notification icon'),
            'color' => $this->color === null ? null : Color::resolveName($this->color, 'notification'),
            'actions' => $this->getActionProps(),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @return list<array<string, mixed>> | null */
    protected function getActionProps(): ?array
    {
        $actions = $this->getActions();

        if ($actions === []) {
            return null;
        }

        $context = app(Context::class, ['request' => request()]);
        $props = [];

        foreach ($actions as $action) {
            // Visibility is checked once, when sending. Using a button checks access again.
            if ($action->isHidden($context)) {
                continue;
            }

            $name = $action->getKey();

            if (isset($props[$name])) {
                throw new LogicException("A notification has more than one button named [{$name}].");
            }

            $props[$name] = $action->getNotificationProps($context);
        }

        return $props === [] ? null : array_values($props);
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     */
    public function popup(): array
    {
        return [
            ...$this->toArray(),
            ...filled($this->id) ? ['id' => $this->id] : [],
            ...$this->isPersistent ? ['persistent' => true] : [],
        ];
    }

    /** @param Model | iterable<Model> $users */
    public function broadcast(Model | iterable $users, ?string $panel = null, ?Model $tenant = null): static
    {
        foreach (is_iterable($users) ? $users : [$users] as $user) {
            LaravelNotification::send($user, $this->toBroadcast($panel, $tenant));
        }

        return $this;
    }

    public function toBroadcast(?string $panel = null, ?Model $tenant = null): BroadcastNotification
    {
        return app(BroadcastNotification::class, ['data' => $this->getBroadcastMessage($panel, $tenant)->data]);
    }

    public function getBroadcastMessage(?string $panel = null, ?Model $tenant = null): BroadcastMessage
    {
        return new BroadcastMessage([
            'format' => 'filament',
            'scope' => DatabaseNotifications::scope($panel, $tenant),
            'content' => $this->popup(),
        ]);
    }

    /** @param Model | iterable<Model> $users */
    public function sendToDatabase(Model | iterable $users, bool $isEventDispatched = false, ?string $panel = null, ?Model $tenant = null): static
    {
        foreach (is_iterable($users) ? $users : [$users] as $user) {
            $notification = $this->toDatabase($panel, $tenant);

            if ($isEventDispatched) {
                $notification->dispatchEvent();
            }

            LaravelNotification::send($user, $notification);
        }

        return $this;
    }

    public function toDatabase(?string $panel = null, ?Model $tenant = null): DatabaseNotification
    {
        return new DatabaseNotification($this->getDatabaseMessage($panel, $tenant));
    }

    /** @return array{format: string, scope: string, content: array<string, mixed>} */
    public function getDatabaseMessage(?string $panel = null, ?Model $tenant = null): array
    {
        return [
            'format' => 'filament',
            'scope' => DatabaseNotifications::scope($panel, $tenant),
            'content' => $this->toArray(),
        ];
    }

    public function send(?Model $user = null, ?string $panel = null, ?Model $tenant = null): static
    {
        if ($user !== null) {
            LaravelNotification::send($user, new DatabaseNotification([
                'format' => 'filament-popup',
                'scope' => DatabaseNotifications::scope($panel, $tenant),
                'content' => $this->popup(),
            ]));

            return $this;
        }

        session()->push('filament.notifications', $this->popup() + ['id' => (string) Str::uuid()]);

        return $this;
    }

    /**
     * @internal
     *
     * @return list<array<string, mixed>>
     */
    public static function pull(Request $request): array
    {
        /** @var list<array<string, mixed>> $notifications */
        $notifications = $request->hasSession() ? $request->session()->pull('filament.notifications', []) : [];

        return $notifications;
    }
}
