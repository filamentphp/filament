<?php

namespace Filament\Notifications;

use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Http\PageContinuation;
use Filament\Panel;
use Filament\Schemas\Tree;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification as StoredNotification;
use Illuminate\Routing\Router;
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
    private string $recipient;

    private string $scope;

    public function __construct(private Context $context, private Model&Authenticatable $user)
    {
        $this->recipient = self::identity($user);
        $tenant = $context->request->attributes->get('filament.tenant');
        $this->scope = self::scope(Panel::fromRequest($context->request)->getId(), $tenant instanceof Model ? $tenant : null);
    }

    private static function identity(Model&Authenticatable $user): string
    {
        $id = $user->getAuthIdentifier();

        if (! is_int($id) && ! is_string($id)) {
            throw new LogicException('A notification recipient needs an authentication identifier.');
        }

        return json_encode([Auth::getDefaultDriver(), $user->getMorphClass(), (string) $id], JSON_THROW_ON_ERROR);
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

        return hash('sha256', json_encode([Auth::getDefaultDriver(), $panel, $tenant?->getMorphClass(), $tenant?->getKey()], JSON_THROW_ON_ERROR));
    }

    public static function referenceComponentKey(Context $context): ?string
    {
        $path = $context->getComponentDefinitionPath();

        // Another request cannot reconstruct a mounted surface or browser item keys.
        if (count($path) !== 1 || str_contains($path[0], '*') || ! Panel::fromRequest($context->request)->canStoreDatabaseNotificationReferences()) {
            return null;
        }

        return $path[0];
    }

    /** @param array<string, mixed> $reference */
    public static function storeReference(Context $context, Model&Authenticatable $user, string $componentKey, string $sourceKey, array $reference): void
    {
        $request = $context->request;

        if (! Panel::fromRequest($request)->canStoreDatabaseNotificationReferences()) {
            return;
        }

        $notifications = new self($context, $user);
        $name = (string) $request->route()?->getName();
        LaravelNotification::sendNow($user, new DatabaseNotification([
            'format' => 'filament-reference',
            'scope' => $notifications->scope,
            'recipient' => $notifications->recipient,
            'page' => $request->route('filamentPage'),
            'route' => $request->isMethod('POST') ? Str::chopEnd($name, '.methods') : $name,
            'record' => $request->route()?->originalParameter('record'),
            'component' => $componentKey,
            'source' => $sourceKey,
            'reference' => $reference,
        ]));
    }

    /** @return Builder<StoredNotification> */
    private function query(): Builder
    {
        // The native relation constrains both the recipient's morph type and key.
        return $this->user->morphMany(StoredNotification::class, 'notifiable')->getQuery()
            ->where('data->scope', $this->scope);
    }

    public function token(): string
    {
        return hash_hmac('sha256', $this->scope . $this->recipient, Crypt::getKey());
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
     * @param non-empty-array<string, array{route: string, page: string, record: ?string, component: string, source: string, reference: array<string, mixed>}> $messages
     * @return array<string, Notification>|null
     */
    private function resolve(array $messages): ?array
    {
        $data = reset($messages);
        $request = $this->context->request;
        $panel = Panel::fromRequest($request);

        try {
            $registered = app(Router::class)->getRoutes()->getByName($data['route']);

            if (! $registered || ($registered->defaults['filamentPanel'] ?? null) !== $panel->getId() || ($registered->defaults['filamentPage'] ?? null) !== $data['page']) {
                return null;
            }

            $tenant = $request->attributes->get('filament.tenant');
            $parameters = $tenant instanceof Model ? ['tenant' => $tenant->getAttribute($panel->getTenantSlugAttribute() ?? $tenant->getRouteKeyName())] : [];

            if (str_contains($data['page'], '{record}')) {
                if (! is_string($data['record'])) {
                    return null;
                }

                $parameters['record'] = $data['record'];
            }

            $origin = Request::create(route($data['route'], $parameters));

            if (! $registered->matches($origin)) {
                return null;
            }

            $route = (clone $registered)->bind($origin);

            if ($route->parameter('record') !== $data['record']) {
                return null;
            }

            $origin->setRouteResolver(static fn () => $route);

            if ($request->hasSession()) {
                $origin->setLaravelSession($request->session());
            }

            // Laravel resolves `#[RouteParameter]` through the container's request.
            $previous = request();
            $previousResolver = $previous->getUserResolver();
            try {
                app()->instance('request', $origin);
                $origin->setUserResolver($request->getUserResolver());

                if ($tenant instanceof Model) {
                    $route->setParameter('tenant', $tenant);
                    $origin->attributes->set('filament.tenant', $tenant);
                    $origin->attributes->set('filament.pageUrl', PageContinuation::url($origin, $tenant));
                }

                $page = $panel->getPage($data['page']);
                $context = app(Context::class, ['request' => $origin]);
                $tree = new Tree($page->getPageSchema(), $context, $context->state);
                $owner = $tree->formFor($data['component']);

                if ($owner?->component instanceof Form) {
                    if ($owner->isHidden($context, $context->state)) {
                        return null;
                    }

                    $context = $owner->component->bindSubjectContext($context, $owner->key);
                    $tree = $owner->component->tree($context, $context->state, $owner->key);
                }

                $entry = $tree->find($data['component']);

                if (! $entry?->component instanceof ResolvesDatabaseNotifications || $entry->isHidden($context, $context->state)) {
                    return null;
                }

                $context = $entry->context($context, $context->state);
                $visible = [];

                foreach ($messages as $id => $message) {
                    try {
                        $notification = $entry->component->resolveDatabaseNotification($context, $message['source'], $message['reference']);
                    } catch (AuthorizationException | ModelNotFoundException | ValidationException) {
                        continue;
                    } catch (HttpExceptionInterface $exception) {
                        self::throwUnlessInaccessible($exception);

                        continue;
                    }

                    if ($notification) {
                        $visible[$id] = $notification;
                    }
                }

                return $visible;
            } finally {
                app()->instance('request', $previous);
                $previous->setUserResolver($previousResolver);
            }
        } catch (AuthorizationException | ModelNotFoundException | ValidationException) {
            return null;
        } catch (HttpExceptionInterface $exception) {
            self::throwUnlessInaccessible($exception);

            return null;
        }
    }

    private static function throwUnlessInaccessible(HttpExceptionInterface $exception): void
    {
        if (! in_array($exception->getStatusCode(), [400, 401, 403, 404, 422], true)) {
            throw $exception;
        }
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
     * @param array<string, Notification> $references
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
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function handle(string $method, array $arguments): array
    {
        abort_unless(is_string($arguments['scope'] ?? null) && hash_equals($this->token(), $arguments['scope']), 404);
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
            /** @var \Illuminate\Support\Carbon $createdAt */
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
