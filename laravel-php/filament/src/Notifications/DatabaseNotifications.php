<?php

namespace Filament\Notifications;

use Filament\Context;
use Filament\Panel;
use Filament\Schemas\ComponentOrigin;
use Filament\Schemas\Components\Component;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Notifications\DatabaseNotification as StoredNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification as LaravelNotification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** @internal */
class DatabaseNotifications
{
    private readonly string $recipient;

    private readonly string $scope;

    public function __construct(
        private readonly Context $context,
        private readonly Model & Authenticatable $user,
    ) {
        $this->recipient = self::identity($user);
        $tenant = $context->request->attributes->get('filament.tenant');
        $this->scope = self::scope(Panel::fromRequest($context->request)->getId(), $tenant instanceof Model ? $tenant : null);
    }

    private static function identity(Model & Authenticatable $user): string
    {
        $id = $user->getAuthIdentifier();

        if (! is_int($id) && ! is_string($id)) {
            throw new LogicException('A notification recipient needs an authentication identifier.');
        }

        return json_encode([Auth::getDefaultDriver(), self::modelType($user), (string) $id], JSON_THROW_ON_ERROR);
    }

    private static function modelType(Model $model): string | int
    {
        try {
            return $model->getMorphClass();
        } catch (ClassMorphViolationException) {
            // Keep custom stored aliases, but don't require a morph map for pop-ups.
            return Relation::getMorphAlias($model::class);
        }
    }

    public static function scope(?string $panel, ?Model $tenant): string
    {
        $request = app()->bound('request') ? request() : null;
        $panel ??= $request?->route('filamentPanel');

        if (! is_string($panel)) {
            throw new LogicException('Specify the panel when sending outside a panel request.');
        }

        if ($panel === $request?->route('filamentPanel') && ($current = $request->attributes->get('filament.tenant')) instanceof Model) {
            $tenant ??= $current;
        }

        /** @var Panel $configuration */
        $configuration = app('filament.panels.' . $panel);
        $model = $configuration->getTenantModel();

        if ($model === null ? $tenant !== null : (! $tenant instanceof $model || $tenant->getKey() === null)) {
            throw new LogicException('The notification tenant must match the panel.');
        }

        return hash('sha256', json_encode([Auth::getDefaultDriver(), $panel, $tenant ? self::modelType($tenant) : null, $tenant?->getKey()], JSON_THROW_ON_ERROR));
    }

    public static function referenceComponentKey(Context $context): ?string
    {
        return Panel::fromRequest($context->request)->canStoreDatabaseNotificationReferences() ? ComponentOrigin::key($context) : null;
    }

    /** @param array<string, mixed> $reference */
    public static function storeReference(Context $context, Model & Authenticatable $user, string $componentKey, string $sourceKey, array $reference): void
    {
        $request = $context->request;

        if (! Panel::fromRequest($request)->canStoreDatabaseNotificationReferences()) {
            return;
        }

        $notifications = new self($context, $user);
        LaravelNotification::sendNow($user, new DatabaseNotification([
            'format' => 'filament-reference',
            'scope' => $notifications->scope,
            'recipient' => $notifications->recipient,
            ...ComponentOrigin::capture($context, $componentKey, $sourceKey),
            'reference' => $reference,
        ]));
    }

    /** @return Builder<StoredNotification> */
    private function query(): Builder
    {
        // The native relation constrains both the recipient's morph type and key.
        $query = $this->user->morphMany(StoredNotification::class, 'notifiable')->getQuery();
        $query->useWritePdo();

        return $query->where('data->scope', $this->scope);
    }

    public function token(): string
    {
        return self::tokenFor($this->scope, $this->user);
    }

    public static function tokenFor(string $scope, Model & Authenticatable $user): string
    {
        return hash_hmac('sha256', $scope . self::identity($user), Crypt::getKey());
    }

    /** @return list<array<string, mixed>> */
    public function pullPopups(): array
    {
        $popups = [];
        $query = $this->query()->where('data->format', 'filament-popup');

        foreach ($query->oldest()->get() as $row) {
            if ((clone $query)->whereKey($row->getKey())->delete()) {
                /** @var array{content: array<string, mixed>} $data */
                $data = $row->getAttribute('data');
                $popups[] = $data['content'] + ['id' => $row->getKey()];
            }
        }

        return $popups;
    }

    /**
     * @param  non-empty-array<string, array{route: string, page: string, record: ?string, component: string, source: string, reference: array<string, mixed>}>  $messages
     * @return array<string, Notification>|null
     */
    private function resolve(array $messages): ?array
    {
        return ComponentOrigin::resolve($this->context, reset($messages), static function (Context $context, Component $component) use ($messages): array {
            $visible = [];

            if (! $component instanceof ResolvesDatabaseNotifications) {
                return $visible;
            }

            foreach ($messages as $id => $message) {
                try {
                    $notification = $component->resolveDatabaseNotification($context, $message['source'], $message['reference']);
                } catch (AuthorizationException | ModelNotFoundException | ValidationException) {
                    continue;
                } catch (HttpExceptionInterface $exception) {
                    ComponentOrigin::throwUnlessInaccessible($exception);

                    continue;
                }

                if ($notification) {
                    $visible[$id] = $notification;
                }
            }

            return $visible;
        });
    }

    /** @return array<string, Notification> */
    private function references(bool $unread = false): array
    {
        $query = $this->query()->where('data->format', 'filament-reference');

        if ($unread) {
            $query->whereNull('read_at');
        }

        $groups = [];

        foreach ($query->get() as $row) {
            /** @var array{recipient: string, route: string, page: string, record: ?string, component: string, source: string, reference: array<string, mixed>} $data */
            $data = $row->getAttribute('data');
            $id = $row->getKey();

            if (is_string($id) && $data['recipient'] === $this->recipient) {
                $key = json_encode([$data['route'], $data['page'], $data['record'], $data['component']], JSON_THROW_ON_ERROR);
                $groups[$key][$id] = $data;
            }
        }

        $visible = [];

        foreach ($groups as $messages) {
            $visible += $this->resolve($messages) ?? [];
        }

        return $visible;
    }

    /**
     * @param  array<string, Notification>  $references
     * @return Builder<StoredNotification>
     */
    private function visible(array $references): Builder
    {
        return $this->query()->where(static function (Builder $query) use ($references): void {
            $query->where('data->format', 'filament');

            if ($references !== []) {
                $query->orWhereIn('id', array_keys($references));
            }
        });
    }

    public function unreadCount(): int
    {
        return $this->query()->where('data->format', 'filament')->whereNull('read_at')->count() + count($this->references(unread: true));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function handle(string $method, array $arguments): array
    {
        abort_unless(is_string($arguments['scope'] ?? null) && hash_equals($this->token(), $arguments['scope']), 404);

        if ($method === 'getUnreadCount') {
            return ['unreadCount' => $this->unreadCount()];
        }

        $page = $arguments['page'] ?? 1;

        if (! is_int($page) || $page < 1 || $page > 1000000) {
            abort(422);
        }

        $individual = in_array($method, ['markNotificationAsRead', 'markNotificationAsUnread', 'removeNotification'], true);
        $id = $arguments['id'] ?? null;
        abort_if($individual && (! is_string($id) || ! Str::isUuid($id)), 422);
        $references = $this->references();
        $query = $this->visible($references);

        if ($individual) {
            $query->whereKey($id);
        }

        match ($method) {
            'getNotifications' => null,
            'markNotificationAsRead', 'markAllNotificationsAsRead' => $query->whereNull('read_at')->update(['read_at' => now()]),
            'markNotificationAsUnread' => $query->update(['read_at' => null]),
            'removeNotification', 'clearNotifications' => $query->delete(),
            default => abort(404),
        };

        $visible = $this->visible($references);
        $window = clone $visible;
        $window->latest()->orderByDesc('id')->offset(($page - 1) * 50)->limit(51);
        $rows = $window->get();
        $items = [];

        foreach ($rows->take(50) as $row) {
            /** @var string $id */
            $id = $row->getKey();
            /** @var array{content: array<string, mixed>} $data */
            $data = $row->getAttribute('data');
            /** @var Carbon $createdAt */
            $createdAt = $row->getAttribute('created_at');
            $items[] = [
                'id' => $id,
                'read' => $row->getAttribute('read_at') !== null,
                'createdAt' => $createdAt->toISOString(),
                'content' => isset($references[$id]) ? $references[$id]->toArray() : $data['content'],
            ];
        }

        return ['items' => $items, 'hasMore' => $rows->count() > 50, 'unreadCount' => $visible->whereNull('read_at')->count()];
    }
}
