<?php

namespace Filament;

use Closure;
use Filament\Forms\Components\Form;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Tables\Table;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;

#[Singleton]
class Realtime
{
    /** @var array<class-string<Model>, true> */
    protected array $models = [];

    /** @var array<class-string<Model>, list<array{Panel, resource}>> */
    protected array $resources = [];

    /** @var Closure(mixed ...): string | null */
    protected ?Closure $scopeUsing = null;

    /** @internal */
    public function registerResource(Panel $panel, Resource $resource): void
    {
        if ($resource->getSource() !== null) {
            return;
        }

        $this->resources[$resource->getModel()][] = [$panel, $resource];
    }

    /** @param class-string<Model> $model */
    public function observe(string $model): static
    {
        if (isset($this->models[$model])) {
            return $this;
        }

        $this->models[$model] = true;

        foreach (['created', 'updated', 'deleted'] as $event) {
            Event::listen("eloquent.{$event}: {$model}", function (Model $record) use ($event): void {
                rescue(fn () => $this->signalChange($record, $event));
            });
        }

        return $this;
    }

    /**
     * @param  class-string<Model>  $model
     *
     * @internal
     */
    public function isObserving(string $model): bool
    {
        return isset($this->models[$model]);
    }

    public function scopeUsing(?Closure $callback): static
    {
        $this->scopeUsing = $callback;

        return $this;
    }

    public function broadcastChange(Model | string $subject): void
    {
        $this->signalChange($subject);
    }

    private function signalChange(Model | string $subject, ?string $event = null): void
    {
        $channels = [$this->channel($subject)];

        if ($subject instanceof Model) {
            foreach ($this->resources[$subject::class] ?? [] as [$panel, $resource]) {
                $column = $resource->getListTenantColumn($panel);

                if ($column === false) {
                    continue;
                }

                if ($column === null) {
                    $channels[] = $this->listChannel($subject, column: null, owner: null);

                    continue;
                }

                $current = $subject->getAttributes()[$column] ?? null;
                $original = $subject->getRawOriginal($column);
                $owners = match ($event) {
                    'created' => [$current],
                    'updated' => [$original, $current],
                    'deleted' => [$original],
                    default => [$subject->isDirty($column) ? $original : $current],
                };

                foreach ($owners as $owner) {
                    if (is_int($owner) || is_string($owner)) {
                        $channels[] = $this->listChannel($subject, $column, (string) $owner);
                    }
                }
            }
        }

        $publish = static function () use ($channels): void {
            rescue(static fn () => app(Broadcaster::class)->broadcast(array_values(array_unique($channels)), 'filament.subject.changed'));
        };

        AfterCommit::run($subject, $publish);
    }

    protected function channel(Model | string $subject): string
    {
        if (is_string($subject)) {
            if (blank($subject)) {
                throw new LogicException('A subject key must be a nonempty string.');
            }

            $identity = ['key', $subject];
        } else {
            $key = $subject->getKey();

            if (! isset($this->models[$subject::class]) || (! is_string($key) && ! is_int($key)) || $key === '') {
                throw new LogicException('Real-time updates require an observed model with a primary key or an explicit subject key.');
            }

            $connection = $subject->getConnection();
            $identity = ['model', $subject::class, $connection->getName(), $connection->getDatabaseName(), $connection->getTablePrefix(), $subject->getTable(), (string) $key];
        }

        return 'private-filament.subject.' . hash_hmac('sha256', serialize($identity), Crypt::getKey());
    }

    private function listChannel(Model $model, ?string $column, ?string $owner): string
    {
        if (! isset($this->models[$model::class])) {
            throw new LogicException('Real-time lists require an observed model or an explicit subject key.');
        }

        $connection = $model->getConnection();
        $identity = ['list', $model::class, $connection->getName(), $connection->getDatabaseName(), $connection->getTablePrefix(), $model->getTable(), $column, $owner];

        return 'private-filament.subject.' . hash_hmac('sha256', serialize($identity), Crypt::getKey());
    }

    /**
     * @internal
     *
     * @return ($component is Form ? array{channel: string, scope: string} : array{channel: string, scope: string} | null)
     */
    public function subscription(Context $context, Component $component, string $componentKey): ?array
    {
        $subject = $context->getSubject();
        $key = $component->getSubjectKey($context);

        if (($list = $component->getRealtimeList()) !== null) {
            $component->validateRealtimeList();
            $panel = Panel::fromRequest($context->request);
            $resource = $panel->getResource($list);

            if ($resource->getSource() !== null) {
                throw new LogicException("Resource [{$list}] reads a data source, so `realtimeList()` can't follow it. Poll the component instead.");
            }

            // A list signal reveals when its model changes, so only viewers of the list may join.
            if (! $resource->canViewAny()) {
                return null;
            }

            try {
                $channel = $this->resourceListChannel($context, $panel, $resource);
            } catch (HttpException $exception) {
                if ($exception->getStatusCode() !== 403) {
                    throw $exception;
                }

                return null;
            }
        }

        if ($component instanceof Table && ($slug = $component->getResourceSlug()) !== null) {
            $panel = Panel::fromRequest($context->request);
            $resource = $panel->getResource($slug);
            $resource->authorizeViewAny();

            if ($key === null) {
                $channel = $this->resourceListChannel($context, $panel, $resource);
            }
        }

        if (! isset($channel)) {
            if ($key === null && (! $subject instanceof Model || ! $subject->exists)) {
                throw new LogicException('Real-time updates require an existing model or an explicit subject key.');
            }

            $channel = $this->channel($key ?? $subject);
        }

        return $this->bind($context, $channel, [$context->getComponentDefinitionPath(), $componentKey, $component->getType()], $component);
    }

    /**
     * Binds a private channel to the viewer, page and target, so the browser can only join it through the same read.
     *
     * @internal
     *
     * @param  array<mixed>  $target
     * @return array{channel: string, scope: string}
     */
    public function bind(Context $context, string $channel, array $target, ?Component $component = null): array
    {
        $request = $context->request;
        $user = $request->user();
        $identifier = $user instanceof Authenticatable ? $user->getAuthIdentifier() : null;
        $scope = $this->scopeUsing === null ? null : $context->inside('')->evaluate($this->scopeUsing, $component);
        abort_if(($this->scopeUsing !== null || $identifier === null) && (! is_string($scope) || trim($scope) === ''), 403);

        $binding = [Auth::getDefaultDriver(), $user instanceof Authenticatable ? $user::class : null, $identifier, $context->getTenantIdentity(), $scope,
            $request->route('filamentPanel'), $request->fullUrl(), ...$target, $channel];

        return ['channel' => $channel, 'scope' => hash_hmac('sha256', serialize($binding), Crypt::getKey())];
    }

    /** @internal */
    public function resourceListChannel(Context $context, Panel $panel, Resource $resource): string
    {
        $column = $resource->getListTenantColumn($panel);

        if ($column === false) {
            throw new LogicException('Automatic list updates require a direct tenant relationship to its primary key. Use an explicit subject key instead.');
        }

        $owner = null;

        if ($column !== null) {
            $tenant = $context->request->attributes->get('filament.tenant');
            $id = $tenant instanceof Model ? $tenant->getKey() : null;

            if (! is_int($id) && ! is_string($id)) {
                abort(403);
            }

            $owner = (string) $id;
        }

        return $this->listChannel(app($resource->getModel()), $column, $owner);
    }

    /** @internal */
    public function recordChannel(Model $record): string
    {
        return $this->channel($record);
    }

    /**
     * Signals only the record's own channel, such as after its history changes.
     *
     * @internal
     */
    public function signalRecord(Model $record): void
    {
        if (! isset($this->models[$record::class])) {
            return;
        }

        $channel = $this->channel($record);

        AfterCommit::run($record, static function () use ($channel): void {
            rescue(static fn () => app(Broadcaster::class)->broadcast([$channel], 'filament.subject.changed'));
        });
    }

    /** @internal */
    public function authorize(string $channel, mixed $socket): mixed
    {
        abort_unless(is_string($socket) && preg_match('/\A[0-9]+\.[0-9]+\z/', $socket) && strlen($socket) <= 128, 403);

        $request = Request::create('/', 'POST', ['channel_name' => $channel, 'socket_id' => $socket]);

        return app(Broadcaster::class)->validAuthenticationResponse($request, true);
    }
}
