<?php

namespace Receipts;

use Fiber;
use Filament\Actions\Action;
use Filament\Actions\ActionReceipts;
use Filament\Actions\StaleRecord;
use Filament\Context;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class Order extends Model
{
    public $timestamps = false;
}

class SyncOrders
{
    public function __invoke(string $receiptId): void
    {
        DB::table('provider_calls')->insert(['reference' => $receiptId]);
    }
}

class Refund
{
    public ?RuntimeException $exception = null;

    /** @param array<string, mixed> $data */
    public function __invoke(Order $record, array $data, string $receiptId): Order
    {
        $record->increment('refunded', $data['amount']);
        DB::table('provider_calls')->insert(['reference' => $receiptId]);

        if ($this->exception !== null) {
            throw $this->exception;
        }

        return $record;
    }
}

class CheckOrder
{
    public function __invoke(Action $action, Order $record): void
    {
        if (config('testing.failed')) {
            $action->failure('Not checked.');
        }
    }
}

beforeEach(function (): void {
    $this->case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/action-receipts.json'), true, flags: JSON_THROW_ON_ERROR);
    $this->user = new GenericUser(['id' => 7, 'allowed' => true, 'approved' => true, 'finance' => true]);
    $this->actingAs($this->user);
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    DB::statement('create table orders (id integer primary key, refunded integer default 0)');
    DB::statement('create table provider_calls (reference text)');
    DB::table('orders')->insert([['id' => 42], ['id' => 43]]);
    $this->app->singleton(Refund::class);
    $this->orders = Resource::make(Order::class)
        ->attributes([Attribute::make('refunded')->readable(static fn (GenericUser $user): bool => $user->finance)])
        ->actions([
            Action::make('refund')
                ->retryable()
                ->authorizeResultUsing(static fn (GenericUser $user, ?string $key): bool => $user->allowed && $user->approved && $key !== null)
                ->resultDataUsing(static fn (Order $result): array => ['refunded' => $result->refunded])
                ->action(Refund::class),
            Action::make('ordinary')->action(Refund::class),
        ]);
    $this->refund = $this->orders->getAction('refund');
    $this->requestId = $this->case['requestId'];
    $this->input = $this->case['input'];
});

it('recovers a lost response without repeating the refund and filters the original result', function (): void {
    $this->refund->attempt($this->case['target'], $this->input, $this->requestId);
    DB::table('orders')->where('id', 42)->update(['refunded' => 125]);
    $retry = $this->refund->attempt('42', array_reverse($this->input, true), $this->requestId);
    expect($retry->outcome)->toBe('success')
        ->and($retry->data)->toBe($this->case['result'])
        ->and($this->refund->result($this->requestId))->toEqual($retry)
        ->and(DB::table('orders')->where('id', 42)->value('refunded'))->toBe(125)
        ->and(DB::table('provider_calls')->count())->toBe(1);

    $this->user->finance = false;
    expect($this->refund->result($this->requestId)->data)->toBe([]);
    $this->user->allowed = false;
    expect(fn () => $this->refund->result($this->requestId))->toThrow(AuthorizationException::class);
    $this->user->allowed = true;
    $this->user->approved = false;
    expect(fn () => $this->refund->attempt(42, $this->input, $this->requestId))->toThrow(AuthorizationException::class);
    $this->actingAs(new GenericUser(['id' => 8, 'allowed' => true, 'approved' => true]));
    expect(fn () => $this->refund->result($this->requestId))->toThrow(NotFoundHttpException::class);
});

it('requires a new request for changed inputs and targets', function (): void {
    $this->refund->attempt(42, $this->input, $this->requestId);

    foreach ([[43, $this->input], [42, $this->case['changedInput']]] as [$target, $input]) {
        expect(fn () => $this->refund->attempt($target, $input, $this->requestId))
            ->toThrow(fn (HttpException $exception) => expect($exception->getStatusCode())->toBe($this->case['mismatch']));
    }

    $this->refund->attempt(43, $this->case['changedInput'], 'second');
    expect(DB::table('orders')->orderBy('id')->pluck('refunded')->all())->toBe([50, 500]);
});

it('never executes again after an ambiguous provider response', function (): void {
    app(Refund::class)->exception = new RuntimeException('Lost connection.');
    expect(fn () => $this->refund->attempt(42, $this->input, $this->requestId))->toThrow(RuntimeException::class, 'Lost connection.');
    expect($this->refund->attempt(42, $this->input, $this->requestId)->outcome)->toBe('unknown')
        ->and(DB::table('provider_calls')->count())->toBe(1);

    $reference = DB::table('provider_calls')->value('reference');
    expect($reference)->not->toBe($this->requestId);
    $receipts = app(ActionReceipts::class);
    expect(fn () => $receipts->resolve($reference, 'success', ''))->toThrow(InvalidArgumentException::class)
        ->and($receipts->resolve($reference, 'success', 'provider-123', $this->case['result']))->toBeTrue()
        ->and($receipts->resolve($reference, 'failure', 'late'))->toBeFalse()
        ->and($this->refund->result($this->requestId)->data)->toBe($this->case['result'])
        ->and($this->refund->attempt(42, $this->input, $this->requestId)->outcome)->toBe('success')
        ->and(DB::table('provider_calls')->count())->toBe(1);
});

it('requires retry opt-in and a guard', function (): void {
    $action = $this->orders->getAction('ordinary');
    expect(fn () => $action->attempt(42, $this->input, $this->requestId))->toThrow(LogicException::class)
        ->and(fn () => $this->orders->actions([Action::make('unguarded')->retryable()->action(Refund::class)]))->toThrow(LogicException::class)
        ->and(DB::table('provider_calls')->count())->toBe(0);
});

it('replays a deliberate stop without running the handler', function (string $outcome, bool $transaction): void {
    $action = $this->refund->subject(Order::findOrFail(42))->databaseTransaction($transaction)
        ->before(static fn (Action $action) => $action->{$outcome}());
    Panel::make('staff')->pages([Page::make('orders')->content([$action])])->register();
    $submit = fn () => $this->postJson('/staff/orders', ['component' => 'refund', 'method' => 'action', 'arguments' => ['requestId' => $this->requestId]]);
    $submit()->assertOk()->assertJsonPath('outcome', $outcome);
    $submit()->assertOk()->assertJsonPath('outcome', $outcome);
    expect(DB::table('provider_calls')->count())->toBe(0);
})->with(['halt', 'cancel'])->with([true, false]);

it('keeps guarded results readable when retries are disabled', function (): void {
    $original = $this->refund->attempt(42, $this->input, $this->requestId);
    $this->orders->actions([$this->orders->getActions()[0]->retryable(false)]);
    $action = $this->orders->getAction('refund');

    expect($action->result($this->requestId))->toEqual($original)
        ->and(fn () => $action->attempt(42, $this->input, $this->requestId))->toThrow(LogicException::class);
    $this->user->approved = false;
    expect(fn () => $action->result($this->requestId))->toThrow(AuthorizationException::class);
    $this->user->approved = true;

    Panel::make('staff')->pages([Page::make('orders')->content([$action->subject(Order::findOrFail(42))])])->register();
    $this->postJson('/staff/orders', ['component' => 'refund', 'method' => 'action', 'arguments' => ['requestId' => $this->requestId]])
        ->assertConflict();
    expect(DB::table('provider_calls')->count())->toBe(1);
});

it('only returns status after the original target disappears', function (): void {
    $this->refund->attempt(42, $this->input, $this->requestId);
    DB::table('orders')->delete();
    expect($this->refund->attempt(42, $this->input, $this->requestId)->data)->toBe([])
        ->and(fn () => $this->refund->attempt(42, $this->input, 'different'))->toThrow(NotFoundHttpException::class);
});

it('claims the write before a concurrent request can run its handler', function (): void {
    $connection = DB::getDefaultConnection();
    $database = tempnam(sys_get_temp_dir(), 'receipt');
    DB::statement('VACUUM INTO ?', [$database]);

    try {
        foreach (['first', 'second'] as $name) {
            config()->set("database.connections.{$name}", ['driver' => 'sqlite', 'database' => $database]);
        }

        DB::setDefaultConnection('first');
        DB::connection()->listen(static function ($query): void {
            if ($query->connectionName === 'first' && str_contains($query->sql, 'insert into "provider_calls"')) {
                Fiber::suspend();
            }
        });
        $first = new Fiber(fn () => $this->refund->attempt(42, $this->input, $this->requestId));
        $first->start();
        DB::setDefaultConnection('second');
        expect($this->refund->attempt(42, $this->input, $this->requestId)->outcome)->toBe('unknown');
        DB::setDefaultConnection('first');
        $first->resume();
        expect($first->getReturn()->outcome)->toBe('success')
            ->and(DB::table('orders')->where('id', 42)->value('refunded'))->toBe(50)
            ->and(DB::table('provider_calls')->count())->toBe(1);
    } finally {
        DB::setDefaultConnection($connection);
        DB::purge('first');
        DB::purge('second');
        unlink($database);
    }
})->skip(fn (): bool => DB::getDriverName() !== 'sqlite');

it('checks read identifiers on new attempts but not after the refund changed the record', function (): void {
    $this->orders->readIdentifierUsing(static fn (Order $record): int => $record->refunded)
        ->actions([$this->orders->getActions()[0]->requiresReadIdentifier()]);
    $refund = $this->orders->getAction('refund');
    $identifier = $this->orders->getReadIdentifier(Order::findOrFail(42));
    expect(fn () => $refund->attempt(42, $this->input, 'missing'))->toThrow(StaleRecord::class);
    $first = $refund->attempt(42, $this->input, $this->requestId, $identifier);
    expect($refund->attempt(42, $this->input, $this->requestId, $identifier))->toEqual($first)
        ->and(fn () => $refund->attempt(42, $this->input, 'stale', $identifier))->toThrow(StaleRecord::class)
        ->and(DB::table('provider_calls')->count())->toBe(1);

    $current = $this->orders->getReadIdentifier(Order::findOrFail(42));
    app(Refund::class)->exception = new StaleRecord('A subsequent operation was stale.');
    expect(fn () => $refund->attempt(42, $this->input, 'late', $current))->toThrow(StaleRecord::class)
        ->and($refund->result('late')->outcome)->toBe('unknown');
});

it('checks the result of a lost modal submission without running the UI hooks again', function (bool $checkVersion): void {
    $calls = 0;
    $this->orders->readIdentifierUsing(static fn (Order $record): int => $record->refunded)
        ->actions([$this->orders->getActions()[0]->requiresReadIdentifier($checkVersion)]);
    $action = $this->orders->getAction('refund')->subject(Order::findOrFail(42))->schema([TextInput::make('amount')->required()])
        ->before(static function (Context $context) use (&$calls): void {
            $calls++;
            $context->replaceSubject(Order::findOrFail(43));
        });
    Panel::make('staff')->pages([Page::make('orders')->content([$action])])->register();
    $mount = $this->get('/staff/orders', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.arguments') ?? [];
    $submit = fn () => $this->postJson('/staff/orders', [
        'component' => 'refund', 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => [...$mount, 'requestId' => $this->requestId], 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['amount' => '50'], 'arguments' => (object) [],
        ]],
    ]);
    $submit()->assertOk();
    $submit()->assertOk();
    $this->postJson('/staff/orders', ['component' => 'refund', 'method' => 'actionResult', 'arguments' => ['requestId' => $this->requestId]])
        ->assertOk()->assertJsonPath('result.outcome', 'success')->assertJsonPath('result.data.refunded', 50);
    expect($calls)->toBe(1)->and(DB::table('provider_calls')->count())->toBe(1);
    expect(DB::table('orders')->orderBy('id')->pluck('refunded')->all())->toBe([50, 0]);
})->with([false, true]);

it('does not use a surrounding record as the target of a recordless action', function (): void {
    $this->orders->actions([Action::make('sync')->retryable()->action(SyncOrders::class)
        ->authorizeResultUsing(static fn (?string $key): bool => $key === null)]);
    $action = $this->orders->getAction('sync')->subject(Order::findOrFail(42));
    Panel::make('staff')->pages([Page::make('orders')->content([$action])])->register();

    foreach ($this->case['pageChecks'] as $check) {
        $this->postJson('/staff/orders', ['component' => 'sync', 'method' => $check['method'], 'arguments' => (object) $check['arguments']])
            ->assertStatus($check['status']);
    }
    $submit = fn () => $this->postJson('/staff/orders', ['component' => 'sync', 'method' => 'action', 'arguments' => ['requestId' => $this->requestId]]);
    $submit()->assertOk();
    $submit()->assertOk();
    expect(DB::table('provider_calls')->count())->toBe(1);
});

it('requires tenant context even without an action target', function (): void {
    $this->orders->actions([Action::make('sync')->retryable()->action(SyncOrders::class)
        ->authorizeResultUsing(static fn (): bool => true)]);
    Panel::make('staff')->tenant(Order::class)->resources([$this->orders])->register();
    $action = $this->orders->getAction('sync');
    expect(fn () => $action->attempt(null, [], $this->requestId))->toThrow(fn (HttpException $exception) => expect($exception->getStatusCode())->toBe(403));
    $this->orders->scopeToTenant(false);
    expect($action->attempt(null, [], $this->requestId)->outcome)->toBe('success');
    $this->orders->scopeToTenant();
    expect(fn () => $action->result($this->requestId))->toThrow(fn (HttpException $exception) => expect($exception->getStatusCode())->toBe(403));
});

it('reports an unknown outcome when interrupted after an effect', function (string $reason): void {
    $this->orders->actions([Action::make('sync')->retryable()->action(SyncOrders::class)
        ->authorizeResultUsing(static fn (): bool => true)
        ->after(static fn (Action $action) => $reason === 'validation'
            ? throw ValidationException::withMessages(['name' => 'Too late.'])
            : $action->{$reason}())]);
    Panel::make('staff')->pages([Page::make('orders')->content([$this->orders->getAction('sync')])])->register();
    $submit = fn () => $this->postJson('/staff/orders', ['component' => 'sync', 'method' => 'action', 'arguments' => ['requestId' => $this->requestId]]);
    $submit()->assertOk()->assertJsonPath('outcome', 'unknown');
    $submit()->assertOk()->assertJsonPath('outcome', 'unknown');
    expect(DB::table('provider_calls')->count())->toBe(1);
})->with(['validation', 'halt', 'cancel']);

it('never signals success when reconciliation already settled the receipt', function (): void {
    $this->orders->actions([Action::make('sync')->retryable()->action(SyncOrders::class)
        ->authorizeResultUsing(static fn (): bool => true)
        ->after(static fn () => app(ActionReceipts::class)->resolve(DB::table('provider_calls')->value('reference'), 'failure', 'provider-123'))]);
    Panel::make('staff')->pages([Page::make('orders')->content([$this->orders->getAction('sync')])])->register();
    $this->postJson('/staff/orders', ['component' => 'sync', 'method' => 'action', 'arguments' => ['requestId' => $this->requestId]])
        ->assertOk()->assertJsonPath('outcome', 'unknown');
    $this->postJson('/staff/orders', ['component' => 'sync', 'method' => 'actionResult', 'arguments' => ['requestId' => $this->requestId]])
        ->assertOk()->assertJsonPath('result.outcome', 'failure');
});

it('only allows one worker to settle accepted work', function (): void {
    $store = app(ActionReceipts::class);
    $identity = [
        'scope' => ['requester' => ['web', GenericUser::class, '7'], 'panel' => 'staff', 'tenant' => ['team', 23]],
        'resource' => 'orders', 'action' => 'sync', 'target' => null,
    ];
    [$receipt, $fresh] = $store->claim($identity, [], accepted: true);
    expect($fresh)->toBeTrue()
        ->and($store->acceptedIdentity($receipt->id))->toMatchArray([
            'guard' => 'web', 'requesterType' => GenericUser::class, 'requesterId' => '7',
            'panel' => 'staff', 'tenantType' => 'team', 'tenantId' => '23',
            'resource' => 'orders', 'action' => 'sync', 'target' => null,
        ])
        ->and($store->settle($receipt->id, 'partialSuccess', accepted: true))->toBeTrue()
        ->and($store->acceptedIdentity($receipt->id))->toBeNull()
        ->and($store->settle($receipt->id, 'success', accepted: true))->toBeFalse()
        ->and($store->find($identity['scope'], $receipt->id)[0]->outcome)->toBe('partialSuccess');
});

it('records the outcome a handler reports without carrying it into the next attempt', function (): void {
    $this->orders->actions([Action::make('check')->retryable()->authorizeResultUsing(static fn (): bool => true)
        ->action(CheckOrder::class)]);
    $check = $this->orders->getAction('check');
    config(['testing.failed' => true]);
    expect($check->attempt(42, [], 'first')->outcome)->toBe('failure');
    config(['testing.failed' => false]);
    expect($check->attempt(42, [], 'second')->outcome)->toBe('success');
});
