<?php

namespace Filament;

use Closure;
use Filament\Schemas\Components\Component;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use LogicException;

#[Singleton]
class Realtime
{
    /** @var array<class-string<Model>, true> */
    protected array $models = [];

    /** @var Closure(mixed ...): string | null */
    protected ?Closure $scopeUsing = null;

    /** @param class-string<Model> $model */
    public function observe(string $model): static
    {
        if (isset($this->models[$model])) {
            return $this;
        }

        $this->models[$model] = true;

        foreach (['created', 'updated', 'deleted'] as $event) {
            Event::listen("eloquent.{$event}: {$model}", function (Model $record): void {
                rescue(fn () => $this->broadcastChange($record));
            });
        }

        return $this;
    }

    public function scopeUsing(?Closure $callback): static
    {
        $this->scopeUsing = $callback;

        return $this;
    }

    public function broadcastChange(Model | string $subject): void
    {
        $channel = $this->channel($subject);
        $publish = static function () use ($channel): void {
            rescue(static fn () => app(Broadcaster::class)->broadcast([$channel], 'filament.subject.changed'));
        };

        // `afterCommit()` alone attaches to the latest transaction, even on a different connection.
        /** @var DatabaseTransactionsManager $transactions */
        $transactions = app('db.transactions');
        $pending = $transactions->callbackApplicableTransactions();

        if ($subject instanceof Model) {
            $connection = $subject->getConnection()->getName();
            $transaction = $pending->last(static fn (DatabaseTransactionRecord $transaction): bool => $transaction->connection === $connection);
        } else {
            if ($pending->unique('connection')->count() > 1) {
                throw new LogicException('Multiple connections have open transactions. Broadcast the subject key after the transactions finish.');
            }

            $transaction = $pending->last();
        }

        if ($transaction) {
            $transaction->addCallback($publish);

            return;
        }

        $publish();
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

    /**
     * @internal
     *
     * @return array{channel: string, scope: string}
     */
    public function subscription(Context $context, Component $component, string $componentKey): array
    {
        $subject = $context->getSubject();

        if ($subject === null) {
            throw new LogicException('Real-time updates require a subject.');
        }

        $key = $component->getSubjectKey($context);

        if ($key === null && (! $subject instanceof Model || ! $subject->exists)) {
            throw new LogicException('Real-time updates require an existing model or an explicit subject key.');
        }

        $request = $context->request;
        $user = $request->user();
        $identifier = $user instanceof Authenticatable ? $user->getAuthIdentifier() : null;
        $scope = $this->scopeUsing === null ? null : $context->inside('')->evaluate($this->scopeUsing, $component);
        abort_if(($this->scopeUsing !== null || $identifier === null) && (! is_string($scope) || trim($scope) === ''), 403);

        $channel = $this->channel($key ?? $subject);
        $binding = [Auth::getDefaultDriver(), $user instanceof Authenticatable ? $user::class : null, $identifier, $context->getTenantIdentity(), $scope,
            $request->route('filamentPanel'), $request->fullUrl(), $context->getComponentDefinitionPath(), $componentKey, $component->getType(), $channel];

        return ['channel' => $channel, 'scope' => hash_hmac('sha256', serialize($binding), Crypt::getKey())];
    }

    /** @internal */
    public function authorize(string $channel, mixed $socket): mixed
    {
        abort_unless(is_string($socket) && preg_match('/\A[0-9]+\.[0-9]+\z/', $socket) && strlen($socket) <= 128, 403);

        $request = Request::create('/', 'POST', ['channel_name' => $channel, 'socket_id' => $socket]);

        return app(Broadcaster::class)->validAuthenticationResponse($request, true);
    }
}
