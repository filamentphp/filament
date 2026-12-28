<?php

namespace AcceptedActions;

use Filament\Actions\Action;
use Filament\Actions\ActionReceipt;
use Filament\Actions\ActionReceipts;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use LogicException;
use RuntimeException;
use Throwable;

class Project extends Model {}

class StartSync
{
    public function __invoke(Action $action, Project $record, GenericUser $user): ActionReceipt
    {
        abort_unless($user->allowed, 403);
        $receipt = $action->accept();
        SyncProject::dispatch($receipt->id, $record->getKey())->afterCommit();

        return $receipt;
    }
}

class ForgetReceipt
{
    public function __invoke(Action $action): void
    {
        $action->accept();
    }
}

class SyncProject implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $receiptId,
        public int $key,
    ) {}

    public function handle(ActionReceipts $receipts): void
    {
        $identity = $receipts->acceptedIdentity($this->receiptId);

        if ($identity === null) {
            return;
        }

        $requester = DB::table('requesters')->find($identity->requesterId);

        if (! $requester?->allowed || $identity->target !== (string) $this->key) {
            $receipts->fail($this->receiptId, ['processed' => 0]);

            return;
        }

        $receipts->complete($this->receiptId, ['processed' => 2]);
    }

    public function failed(?Throwable $exception): void
    {
        app(ActionReceipts::class)->unknown($this->receiptId);
    }
}

beforeEach(function (): void {
    $this->cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/accepted-actions.json'), true, flags: JSON_THROW_ON_ERROR);
    $this->actingAs($this->user = new GenericUser(['id' => 7, 'allowed' => true]));
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    DB::statement('create table projects (id integer primary key)');
    DB::statement('insert into projects values (42)');
    DB::statement('create table requesters (id integer primary key, allowed integer)');
    DB::statement('insert into requesters values (7, 1)');
    DB::statement('create table jobs (id integer primary key, queue text, payload text, attempts integer, reserved_at integer, available_at integer, created_at integer)');
    config(['queue.default' => 'database']);
    $this->projects = Resource::make(Project::class)->api()
        ->authorizeRecordUsing(static fn (): bool => true)
        ->attributes([Attribute::make('processed'), Attribute::make('records')])
        ->actions([Action::make('sync')->api()->authorizeResultUsing(static fn (GenericUser $user, ?Project $record): bool => $user->allowed && $record !== null)->action(StartSync::class)]);
    $this->sync = $this->projects->getAction('sync');
});

it('runs the native queued job only after the API responds', function (bool $revoke): void {
    Panel::make('staff')->resources([$this->projects])->register();
    $response = $this->postJson('/api/staff/projects/42/actions/sync', ['meta' => ['input' => (object) []]], ['Content-Type' => 'application/vnd.api+json', 'Accept' => 'application/vnd.api+json'])
        ->assertStatus($this->cases['accepted']['status'])->assertJsonPath('meta.outcome', $this->cases['accepted']['outcome']);
    $url = '/api/staff/projects/actions/sync/results/' . $response->json('meta.requestId');
    $this->get($url)->assertOk()->assertJsonPath('meta.outcome', 'accepted');

    if ($revoke) {
        DB::table('requesters')->update(['allowed' => false]);
    }
    $job = Queue::pop();
    $job->fire();
    $expected = $this->cases['cases'][$revoke ? 'failure' : 'success'];
    $this->get($url)->assertOk()->assertJsonPath('meta.outcome', $expected['outcome'])->assertJsonPath('meta.result', $expected['data']);
    $this->user->allowed = false;
    $this->get($url)->assertStatus($this->cases['revoked']);
    expect(Queue::size())->toBe(0);
})->with([true, false]);

it('does not dispatch background work from a synchronous bulk record handler', function (): void {
    Exceptions::fake();
    $results = $this->sync->runBulk($this->projects->selectRecords([42]));

    expect($results)->toBe([['key' => '42', 'status' => 'unknown']])
        ->and(Queue::size())->toBe(0);
    Exceptions::assertReported(static fn (LogicException $exception): bool => $exception->getMessage() === 'Bulk actions can\'t accept background work.');
});

it('keeps the receipt ID when middleware owns the transaction', function (): void {
    Panel::make('staff')->pages([Page::make('projects')->content([$this->sync->subject(Project::findOrFail(42))])])->register();
    DB::beginTransaction();
    $this->postJson('/staff/projects', ['component' => 'sync', 'method' => 'action'])
        ->assertOk()->assertJsonPath('outcome', 'unknown')->assertJsonStructure(['requestId']);
    DB::rollBack();
});

it('checks the page receipt without resubmitting', function (): void {
    Panel::make('staff')->pages([Page::make('projects')->content([$this->sync->subject(Project::findOrFail(42))])])->register();
    $response = $this->postJson('/staff/projects', ['component' => 'sync', 'method' => 'action'])->assertOk()->assertJsonPath('outcome', 'accepted');
    $id = $response->json('requestId');
    $read = fn () => $this->postJson('/staff/projects', ['component' => 'sync', 'method' => 'actionResult', 'arguments' => ['requestId' => $id]]);
    $read()->assertOk()->assertJsonPath('result.outcome', 'accepted');
    $partial = $this->cases['cases']['partialSuccess'];
    $receipts = app(ActionReceipts::class);
    expect($receipts->partialSuccess($id, $partial['data']))->toBeTrue()->and($receipts->complete($id))->toBeFalse();
    $read()->assertOk()->assertJsonPath('result.outcome', $partial['outcome'])->assertJsonPath('result.data.records', $partial['data']['records']);
    $this->user->allowed = false;
    $read()->assertForbidden();
    expect(Queue::size())->toBe(1);
});

it('accepts work from a modal under the request ID the caller chose', function (): void {
    $this->projects->actions([$this->projects->getActions()[0]->retryable()]);
    $action = $this->projects->getAction('sync')->subject(Project::findOrFail(42))->schema([TextInput::make('reason')->required()]);
    Panel::make('staff')->pages([Page::make('projects')->content([$action])])->register();
    $submit = fn () => $this->postJson('/staff/projects', [
        'component' => 'sync', 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => ['requestId' => 'modal-1'], 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['reason' => 'Nightly'], 'arguments' => (object) [],
        ]],
    ]);
    $submit()->assertOk()->assertJsonPath('result.outcome', 'accepted')->assertJsonPath('result.requestId', 'modal-1');
    $submit()->assertOk()->assertJsonPath('result.outcome', 'accepted');
    $this->postJson('/staff/projects', ['component' => 'sync', 'method' => 'actionResult', 'arguments' => ['requestId' => 'modal-1']])
        ->assertOk()->assertJsonPath('result.outcome', 'accepted');
    expect(Queue::size())->toBe(1);
});

it('marks accepted work unknown when the handler does not return its receipt', function (): void {
    $this->projects->actions([Action::make('forget')->authorizeResultUsing(static fn (): bool => true)->action(ForgetReceipt::class)]);
    expect(fn () => $this->projects->getAction('forget')->run())->toThrow(LogicException::class, 'Return the receipt')
        ->and(DB::table('filament_action_receipts')->sole()->outcome)->toBe('unknown')
        ->and(Queue::size())->toBe(0);
});

it('leaves the outcome unknown when the queue fails after commit', function (): void {
    Panel::make('staff')->resources([$this->projects])->register();
    DB::statement('drop table jobs');
    $this->postJson('/api/staff/projects/42/actions/sync', ['meta' => ['input' => (object) []]], ['Content-Type' => 'application/vnd.api+json', 'Accept' => 'application/vnd.api+json'])
        ->assertStatus(500)->assertJsonPath('meta.outcome', 'unknown');

    expect(DB::table('filament_action_receipts')->sole()->outcome)->toBe('unknown');
});

it('rolls back acceptance and dispatch together', function (): void {
    DB::beginTransaction();
    $receipt = $this->sync->run(42);
    expect($receipt->outcome)->toBe('accepted')->and(Queue::size())->toBe(0);
    DB::rollBack();

    expect(Queue::size())->toBe(0)->and(DB::table('filament_action_receipts')->count())->toBe(0);
});

it('reuses a retry claim without dispatching twice', function (): void {
    $this->projects->actions([$this->projects->getActions()[0]->retryable()]);
    $action = $this->projects->getAction('sync');
    expect(fn () => $action->run(42))->toThrow(LogicException::class, 'Use `attempt()`');
    $first = $action->attempt(42, [], 'request-1');
    expect($first->outcome)->toBe('accepted')->and($action->attempt(42, [], 'request-1'))->toEqual($first)->and(Queue::size())->toBe(1);
    $id = DB::table('filament_action_receipts')->value('id');
    Queue::pop()->fail(new RuntimeException('Lost connection after syncing.'));
    expect(app(ActionReceipts::class)->fail($id))->toBeFalse()
        ->and($action->result('request-1')->outcome)->toBe($this->cases['cases']['unknown']['outcome']);
    $this->user->allowed = false;
    expect(fn () => $action->result('request-1'))->toThrow(AuthorizationException::class);
});
