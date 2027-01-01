<?php

namespace Approvals;

use Filament\Actions\Action;
use Filament\Actions\ActionApi;
use Filament\Actions\ActionFailed;
use Filament\Actions\ActionInterrupted;
use Filament\Actions\ActionReceipt;
use Filament\Actions\Approval;
use Filament\Actions\ApprovalConflict;
use Filament\Actions\Approvals;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\StaleRecord;
use Filament\Agents\ResourceTools;
use Filament\Facades\FilamentHistory;
use Filament\Forms\Components\TextInput;
use Filament\History\Tracking;
use Filament\Http\JsonApi;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\Filters\TrashedFilter;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Inbox;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Timeline;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Tools\Request as ToolRequest;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class Member extends Authenticatable
{
    protected $table = 'approval_members';

    protected $guarded = [];

    public $timestamps = false;
}

class Order extends Model
{
    public $timestamps = false;
}

class ArchivedOrder extends Order {}

class Shop extends Model
{
    public $timestamps = false;

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'shop_id');
    }
}

class RestorableOrder extends Order
{
    use SoftDeletes;

    protected $table = 'orders';

    public $timestamps = true;
}

class Refund
{
    public bool $declined = false;

    public bool $reportFailure = false;

    /** @param array<string, mixed> $data */
    public function __invoke(Order $record, array $data, Action $action): void
    {
        if ($this->reportFailure) {
            $action->failure('Payment declined.');

            return;
        }

        $record->increment('refunded', $data['amount']);

        abort_if(config('testing.refundConflict'), 409, 'The payment has already been refunded.');

        if ($this->declined) {
            throw new ActionFailed('Payment declined.');
        }
    }
}

class SettleOrders
{
    public int $calls = 0;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __invoke(Collection $records, array $data): void
    {
        $this->calls++;

        foreach ($records as $record) {
            $record->increment('refunded', $data['amount']);
        }

        match ($data['outcome']) {
            'failure' => throw new ActionFailed,
            'unknown' => throw new RuntimeException('Lost response.'),
            default => null,
        };
    }
}

class HaltExport
{
    public function __invoke(Action $action): never
    {
        $action->halt(false);
    }
}

class RefuseExport
{
    public function __invoke(): never
    {
        abort(403);
    }
}

class PagedApprovals extends Approvals
{
    protected const int PAGE_SIZE = 2;
}

class SyncOrder
{
    public function __invoke(Action $action, Order $record): ActionReceipt
    {
        return $action->accept();
    }
}

beforeEach(function (): void {
    $this->case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/approval-rounds.json'), true, flags: JSON_THROW_ON_ERROR);
    (require __DIR__ . '/../database/migrations/2026_12_22_000000_create_filament_approval_rounds_table.php')->up();
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    DB::statement('create table orders (id integer primary key, refunded integer default 0)');
    DB::table('orders')->insert([['id' => $this->case['target']], ['id' => $this->case['otherTarget']]]);
    config(['auth.providers.users.model' => Member::class]);
    DB::statement('create table approval_members (id integer primary key, name text, support integer default 0, manager integer default 0, hidesAmounts integer default 0)');
    $this->requester = Member::create(['id' => 7, 'name' => $this->case['names']['requester'], 'support' => true]);
    $this->reviewer = Member::create(['id' => 8, 'name' => $this->case['names']['reviewer'], 'manager' => true]);
    $this->stranger = Member::create(['id' => 9, 'name' => 'Lee Park']);
    $this->actingAs($this->requester);
    $this->app->singleton(Refund::class);
    $this->review = Approval::make()
        ->authorizeRequestUsing(static fn (Member $user): bool => (bool) $user->support)
        ->authorizeDecisionUsing(static fn (Member $user): bool => (bool) $user->manager);
    $this->standalone = Approval::make('refund')
        ->authorizeRequestUsing(static fn (Member $user): bool => (bool) $user->support)
        ->authorizeDecisionUsing(static fn (Member $user): bool => (bool) $user->manager);
    $this->orders = Resource::make(Order::class)->actions([
        Action::make('refund')->requiresApproval($this->review)->retryable()
            ->authorizeResultUsing(static fn (): bool => true)->action(Refund::class),
        Action::make('bulkRefund')->requiresApproval($this->review)->action(Refund::class),
    ]);
    $this->refund = $this->orders->getAction('refund');
});

it('adds review to a direct run without granting permission or passing input to a result check', function (): void {
    $case = $this->case['directRun'];
    $review = $this->review
        ->authorizeDirectRunUsing(static fn (Member $user, array $data): bool => $data === [] && $user->support)
        ->requiredWhen(static fn (array $data): bool => $data['amount'] >= config('testing.limit', $case['reviewFrom']));
    $this->orders->actions([
        Action::make('refund')->action(Refund::class)->requiresApproval($review)->retryable()->authorizeResultUsing(static fn (): bool => true),
        Action::make('other')->action(Refund::class)->requiresApproval($review->requiredWhen(null)),
        Action::make('restricted')->action(Refund::class)->requiresApproval(Approval::make()->requiredWhen(static fn (): bool => false)),
    ]);
    $action = $this->orders->getAction('refund');
    $attempt = static fn () => $action->attempt(42, ['amount' => $case['allowedAmount']], 'refund-1');

    expect(fn () => $action->run(42, ['amount' => $case['reviewAmount']]))->toThrow(ApprovalConflict::class)
        ->and(fn () => $this->orders->getAction('restricted')->run(42, ['amount' => 1]))->toThrow(ApprovalConflict::class)
        ->and($attempt()->outcome)->toBe('success');
    config(['testing.limit' => 9000]);
    expect($attempt)->toThrow(ApprovalConflict::class)
        ->and($action->result('refund-1')->outcome)->toBe('success');
    $this->orders->getAction('other')->run(42, ['amount' => 10000]);

    $this->requester->support = false;
    expect(fn () => $action->run(42, ['amount' => 1]))->toThrow(ApprovalConflict::class)
        ->and(fn () => $action->result('refund-1'))->toThrow(HttpException::class)
        ->and(Order::sum('refunded'))->toBe(19999);
});

it('requests review only after validating and normalizing the submitted modal input', function (): void {
    $seen = [];
    $this->orders->api()->attributes([Attribute::make('refunded')])->actions([
        Action::make('refund')->action(Refund::class)->schema([TextInput::make('amount')->integer()->stripCharacters(',')->required()])
            ->api(static fn (ActionApi $api): ActionApi => $api->input(['refund_amount' => 'amount']))
            ->retryable()->authorizeResultUsing(static fn (): bool => true)
            ->requiresApproval($this->review->authorizeDirectRunUsing(static fn (): bool => true)
                ->requiredWhen(static function (array $data) use (&$seen): bool {
                    $seen[] = $data;

                    return $data['amount'] >= 10000 || ($data['amount'] === 42 && DB::transactionLevel() > 0);
                })),
    ]);
    $action = $this->orders->getAction('refund')->subject(Order::findOrFail(42));
    Panel::make('staff')->resources([$this->orders])->pages([Page::make('support')->content([$action])])->register();
    $this->get('/staff/support', ['X-Inertia' => 'true'])->assertOk();
    $submit = fn (string $amount) => $this->postJson('/staff/support', [
        'component' => 'refund', 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => ['amount' => 1, 'requestId' => 'refund-' . str_replace(',', '', $amount)], 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['amount' => $amount], 'arguments' => (object) [],
        ]],
    ]);

    $submit('')->assertOk()->assertJsonStructure(['result' => ['errors' => ['amount']]]);
    expect($seen)->toBe([]);
    $submit('10,000')->assertOk()->assertJsonPath('result.outcome', 'cancel')->assertJsonPath('notifications.0.title', 'Approval requested');
    expect($seen)->toBe([['amount' => 10000]])
        ->and(Order::sum('refunded'))->toBe(0)
        ->and(DB::table('filament_action_receipts')->count())->toBe(0);

    $id = DB::table('filament_approval_rounds')->sole()->id;
    $this->actingAs($this->reviewer);
    $action->findApproval($id)->approve();
    $this->actingAs($this->requester);
    $post = fn (int $amount) => $this->postJson('/api/staff/orders/42/actions/refund', ['meta' => [
        'input' => ['refund_amount' => $amount], 'approvalId' => $id, 'requestId' => 'approved-refund',
    ]], ['Content-Type' => JsonApi::MEDIA_TYPE, 'Accept' => JsonApi::MEDIA_TYPE]);
    $post(9999)->assertConflict();
    $post(10000)->assertOk()->assertJsonPath('meta.outcome', 'success');
    $post(10000)->assertOk()->assertJsonPath('meta.outcome', 'success');
    $submit('42')->assertOk()->assertJsonPath('result.outcome', 'failure');
    $submit('9,999')->assertOk();
    expect(Order::sum('refunded'))->toBe(19999);
});

it('checks mapped API input under lock and on replay without consulting it for receipt reads', function (): void {
    $review = $this->review->authorizeDirectRunUsing(static fn (array $data): bool => $data === [])
        ->requiredWhen(static fn (array $data): bool => $data['amount'] >= 10000);
    $orders = Resource::make(Order::class)->api()->attributes([Attribute::make('refunded')])->actions([
        Action::make('refund')->requiresApproval($review)->retryable()->authorizeResultUsing(static fn (): bool => true)
            ->api(static fn (ActionApi $api): ActionApi => $api->inputUsing(static function (array $data): array {
                $input = validator($data, ['units' => 'required|integer'])->validate();

                return ['amount' => $input['units'] * config('testing.rate', 100) + (DB::transactionLevel() ? config('testing.extra', 0) : 0)];
            }))->action(Refund::class),
    ]);
    Panel::make('staff')->resources([$orders])->register();
    $post = fn (int | string $units, string $requestId = 'refund-1') => $this->postJson('/api/staff/orders/42/actions/refund', ['meta' => [
        'input' => ['units' => $units], 'requestId' => $requestId,
    ]], ['Content-Type' => JsonApi::MEDIA_TYPE, 'Accept' => JsonApi::MEDIA_TYPE]);
    $post('invalid')->assertUnprocessable();
    $post(100)->assertConflict()->assertJsonPath('meta.outcome', 'rejected');
    expect(DB::table('filament_action_receipts')->count())->toBe(0);
    $post(50)->assertOk()->assertJsonPath('meta.outcome', 'success');
    $post(50)->assertOk()->assertJsonPath('meta.outcome', 'success');
    $post('50')->assertConflict();
    config(['testing.rate' => 101]);
    $post(50)->assertConflict();
    config(['testing.rate' => 200]);
    $post(50)->assertConflict()->assertJsonPath('meta.outcome', 'rejected');
    $this->get('/api/staff/orders/actions/refund/results/refund-1')->assertOk()->assertJsonPath('meta.outcome', 'success');
    config(['testing.rate' => 100, 'testing.extra' => 1]);
    $post(50, 'changed-under-lock')->assertConflict()->assertJsonPath('meta.outcome', 'rejected');
    expect(Order::sum('refunded'))->toBe(5000);
});

it('matches a modal request to mapped HTTP input and checks approval on replay', function (): void {
    $orders = Resource::make(Order::class)->api()->attributes([Attribute::make('refunded')])
        ->authorizeRecordUsing(static fn (): bool => ! config('testing.hideOrder'))->actions([
            Action::make('refund')->requiresApproval($this->review)
                ->schema([TextInput::make('amount')->required()])
                ->api(static fn (ActionApi $api): ActionApi => $api->input(['refund_amount' => 'amount']))
                ->retryable()->authorizeResultUsing(static fn (): bool => true)->action(Refund::class),
        ]);
    $refund = $orders->getAction('refund')->subject(Order::findOrFail(42));
    Panel::make('staff')->resources([$orders])->pages([Page::make('support')->content([$refund])])->openApi()->register();
    $meta = json_decode(json_encode($this->getJson('/api/staff/openapi.json')->assertOk()->getData()->paths->{'/api/staff/orders/{key}/actions/refund'}->post->requestBody->content->{JsonApi::MEDIA_TYPE}->schema->properties->meta), true);
    expect($meta['required'])->toBe(['input', 'requestId', 'approvalId'])
        ->and($meta['properties']['approvalId'])->toBe(['type' => 'string', 'format' => 'uuid']);
    $this->postJson('/staff/support', [
        'component' => 'refund', 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['amount' => '50'], 'arguments' => (object) [],
        ]],
    ])->assertOk()->assertJsonPath('result.outcome', 'cancel')->assertJsonPath('notifications.0.title', 'Approval requested');
    $id = DB::table('filament_approval_rounds')->sole()->id;
    $post = fn (string $amount, string $requestId = 'same-refund', int $order = 42) => $this->postJson("/api/staff/orders/{$order}/actions/refund", ['meta' => [
        'input' => ['refund_amount' => $amount], 'approvalId' => $id, 'requestId' => $requestId,
    ]], ['Content-Type' => JsonApi::MEDIA_TYPE, 'Accept' => JsonApi::MEDIA_TYPE]);
    $post('50')->assertConflict()->assertExactJson($this->case['awaitingApproval']);
    $this->actingAs($this->reviewer);
    $refund->findApproval($id)->approve();
    $this->actingAs($this->requester);
    $post('50', order: 43)->assertConflict()->assertJsonPath('meta.outcome', 'rejected');
    $post('500', 'changed-refund')->assertConflict()->assertJsonPath('meta.outcome', 'rejected');
    expect(DB::table('filament_action_receipts')->sole()->outcome)->toBe('failure');
    $post('50', 'changed-refund')->assertConflict()->assertJsonMissingPath('meta.outcome');
    $post('50')->assertOk()->assertJsonPath('meta.outcome', 'success');
    $post('50')->assertOk()->assertJsonPath('meta.outcome', 'success');
    config(['testing.hideOrder' => true]);
    $post('50')->assertForbidden();
    config(['testing.hideOrder' => false]);
    $this->requester->support = false;
    $post('50')->assertForbidden();
    expect(DB::table('orders')->sum('refunded'))->toBe(50);
});

it('shows the API outcome alongside the decision', function (bool $retryable): void {
    $orders = Resource::make(Order::class)->api()->attributes([Attribute::make('refunded')])->actions([
        Action::make('refund')->requiresApproval($this->review)
            ->schema([TextInput::make('amount')->required()])
            ->api(static fn (ActionApi $api): ActionApi => $api->resultUsing(static function (Action $action): void {
                $action->partialSuccess('Refunded without a receipt email.');
            }))
            ->retryable($retryable)->authorizeResultUsing(static fn (): bool => true)->action(Refund::class),
    ]);
    $refund = $orders->getAction('refund')->subject(Order::findOrFail(42));
    Panel::make('staff')->resources([$orders])->pages([Page::make('support')->content([$refund])])->register();
    $this->postJson('/staff/support', [
        'component' => 'refund', 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['amount' => '50'], 'arguments' => (object) [],
        ]],
    ])->assertOk();
    $id = DB::table('filament_approval_rounds')->sole()->id;
    $this->actingAs($this->reviewer);
    $refund->findApproval($id)->approve();
    $this->actingAs($this->requester);
    $this->postJson('/api/staff/orders/42/actions/refund', ['meta' => [
        'input' => ['amount' => '50'], 'approvalId' => $id, ...($retryable ? ['requestId' => 'refund'] : []),
    ]], ['Content-Type' => JsonApi::MEDIA_TYPE, 'Accept' => JsonApi::MEDIA_TYPE])->assertOk()->assertJsonPath('meta.outcome', 'partialSuccess');
    expect(DB::table('filament_approval_rounds')->sole())->toMatchArray(['decision' => 'approved', 'outcome' => 'partialSuccess']);
})->with([false, true]);

it('does not report a conflict from the handler as a refusal to start', function (): void {
    $orders = Resource::make(Order::class)->api()->attributes([Attribute::make('refunded')])->actions([
        Action::make('refund')->requiresApproval($this->review)->schema([TextInput::make('amount')])->api()->action(Refund::class),
    ]);
    Panel::make('staff')->resources([$orders])->pages([Page::make('support')])->register();
    $this->get('/staff/support', ['X-Inertia' => 'true'])->assertOk();
    $request = $orders->getAction('refund')->requestApproval(42, ['amount' => '50']);
    $this->actingAs($this->reviewer);
    $request->approve();

    config(['testing.refundConflict' => true]);
    $this->actingAs($this->requester)->postJson('/api/staff/orders/42/actions/refund', ['meta' => [
        'input' => ['amount' => '50'], 'approvalId' => $request->id,
    ]], ['Content-Type' => JsonApi::MEDIA_TYPE, 'Accept' => JsonApi::MEDIA_TYPE])->assertConflict()->assertJsonMissingPath('meta.outcome');
    expect(DB::table('filament_approval_rounds')->sole())->toMatchArray(['decision' => 'approved', 'outcome' => 'failure']);
});

it('rejects a closure handler when binding an action that requires approval', function (): void {
    $this->orders->actions([Action::make('refund')->requiresApproval($this->review)->action(static fn () => null)])->getAction('refund');
})->throws(LogicException::class, 'Action [refund] needs a handler class to require approval.');

it('keeps standalone decisions separate from execution and preserves earlier rounds', function (): void {
    expect(fn (): Action => Action::make('budget')->requiresApproval(Approval::make('budget')))->toThrow(LogicException::class);
    $first = $this->standalone->request(42, $this->case['input']);
    expect($first->getRequesterId())->toBe('7')->and($first->getReviewerId())->toBeNull();
    $this->requester->manager = true;
    expect(fn () => $first->approve())->toThrow(AuthorizationException::class, 'Someone else needs to review your request.');
    $this->requester->manager = false;
    $this->actingAs($this->reviewer);
    expect(fn () => $this->standalone->request(42))->toThrow(AuthorizationException::class);
    $first->requestChanges('Check the amount.');
    expect(fn () => $first->approve())->toThrow(HttpException::class);
    $this->actingAs($this->requester);
    expect($first->getReviewerId())->toBe('8');
    $second = $this->standalone->request(42, $this->case['revision'], previous: $first);
    $this->actingAs($this->reviewer);
    $this->standalone->find($second->id)->reject();
    $original = DB::table('filament_approval_rounds')->find($first->id);
    expect($original->decision)->toBe('changesRequested')
        ->and($original->explanation)->toBe('Check the amount.')
        ->and($original->superseded_at)->not->toBeNull()
        ->and(DB::table('filament_approval_rounds')->find($second->id)->decision)->toBe('rejected');
});

it('reports the decision and runs against the record version the requester saw', function (): void {
    $orders = Resource::make(Order::class)->readIdentifierUsing(static fn (Order $record): int => $record->refunded)->actions([
        Action::make('refund')->requiresApproval($this->review)->requiresReadIdentifier()->action(Refund::class),
        Action::make('retryableRefund')->requiresApproval($this->review)->requiresReadIdentifier()->retryable()
            ->authorizeResultUsing(static fn (): bool => true)->action(Refund::class),
    ]);
    $refund = $orders->getAction('refund');
    $request = $refund->requestApproval(42, $this->case['input'], readIdentifier: $orders->getReadIdentifier(Order::findOrFail(42)));
    $retry = $orders->getAction('retryableRefund');
    $retryRequest = $retry->requestApproval(42, $this->case['input'], readIdentifier: $orders->getReadIdentifier(Order::findOrFail(42)));
    expect($request->getStatus())->toBe('pending')->and($request->getDecidedAt())->toBeNull();
    $this->actingAs($this->reviewer);
    $refund->findApproval($request->id)->approve('Within policy.');
    $retry->findApproval($retryRequest->id)->approve();
    $this->actingAs($this->stranger);
    expect(fn (): string => $request->getStatus())->toThrow(AuthorizationException::class)
        ->and(fn (): ?string => $request->getReviewerId())->toThrow(AuthorizationException::class);
    $this->actingAs($this->requester);
    expect($request->getStatus())->toBe('approved')
        ->and($request->getExplanation())->toBe('Within policy.')
        ->and($request->getDecidedAt())->not->toBeNull()
        ->and($request->isSuperseded())->toBeFalse();
    $retry->attempt(42, $this->case['input'], $this->case['requestId'], approval: $retryRequest);
    // The first refund changed the record version, but the second approval kept its own.
    expect(fn () => $refund->run(42, $this->case['input'], approval: $request))->toThrow(StaleRecord::class)
        ->and(DB::table('orders')->sum('refunded'))->toBe(50);
});

it('requires the current approved round for one exact execution', function (): void {
    ['target' => $key, 'input' => $data, 'revision' => $revision] = $this->case;
    $action = $this->refund;
    (require __DIR__ . '/../database/migrations/2026_01_01_000000_create_filament_history_table.php')->up();
    FilamentHistory::observe(Order::class, Tracking::make()->fields(['refunded']));
    $first = $action->requestApproval($key, $data);
    expect(fn () => $action->run($key, $data))->toThrow(HttpException::class)
        ->and(fn () => $action->run($key, $data, approval: $first))->toThrow(HttpException::class);
    $this->actingAs($this->reviewer);
    $first->approve($this->case['explanation']);
    expect(fn () => $action->run($key, $data, approval: $first))->toThrow(HttpException::class);
    $this->actingAs($this->requester);
    expect(fn () => $action->run($key, $revision, approval: $first))->toThrow(HttpException::class)
        ->and(fn () => $action->run($this->case['otherTarget'], $data, approval: $first))->toThrow(HttpException::class);
    expect(fn () => $action->requestApproval($this->case['otherTarget'], $revision, previous: $first))->toThrow(HttpException::class);
    $second = $action->requestApproval($key, $revision, previous: $first);
    expect(fn () => $action->run($key, $data, approval: $first))->toThrow(HttpException::class);
    $this->actingAs($this->reviewer);
    $second->approve();
    $this->actingAs($this->requester);
    $action->run($key, array_reverse($revision, true), approval: $second);
    expect(fn () => $action->run($key, $revision, approval: $second))->toThrow(HttpException::class)
        ->and(DB::table('orders')->sum('refunded'))->toBe(500);
    $change = json_decode(DB::table('filament_history')->sole()->payload, true);
    expect($change)->toMatchArray(['source' => 'approval', 'group' => $second->id])
        ->and($change['performedBy'])->toMatchArray(['kind' => 'user', 'name' => '7']);
});

it('rechecks approval and access for duplicate attempts and result reads', function (): void {
    ['target' => $key, 'input' => $data, 'requestId' => $requestId] = $this->case;
    $action = $this->refund;
    $approval = $action->requestApproval($key, $data);
    $attempt = static fn () => $action->attempt($key, $data, $requestId, approval: $approval);
    expect($attempt)->toThrow(HttpException::class)->and(DB::table('filament_action_receipts')->count())->toBe(0);
    $this->actingAs($this->reviewer);
    $approval->approve();
    $this->actingAs($this->requester);
    expect($attempt()->outcome)->toBe('success')->and($attempt()->outcome)->toBe('success');
    expect(fn () => $action->attempt($key, $data, 'another-refund', approval: $approval))->toThrow(HttpException::class, 'This approval is no longer available.')
        ->and(DB::table('filament_action_receipts')->count())->toBe(1);
    $this->requester->support = false;
    expect($attempt)->toThrow(AuthorizationException::class)
        ->and(fn () => $action->result($requestId))->toThrow(AuthorizationException::class)
        ->and(DB::table('orders')->sum('refunded'))->toBe(50);
});

it('returns a reported failure on the receipt and the approval without retrying the handler', function (): void {
    $approval = $this->refund->requestApproval(42, $this->case['input']);
    $this->actingAs($this->reviewer);
    $approval->approve();
    $this->actingAs($this->requester);
    app(Refund::class)->reportFailure = true;
    $attempt = fn () => $this->refund->attempt(42, $this->case['input'], 'declined', approval: $approval);
    expect($attempt()->outcome)->toBe('failure');
    app(Refund::class)->reportFailure = false;
    expect($attempt()->outcome)->toBe('failure')
        ->and(DB::table('filament_approval_rounds')->sole()->outcome)->toBe('failure')
        ->and(DB::table('orders')->sum('refunded'))->toBe(0);
});

it('keeps an approved decision after the payment fails', function (): void {
    $approval = $this->refund->requestApproval(42, $this->case['input']);
    $this->actingAs($this->reviewer);
    $approval->approve();
    $this->actingAs($this->requester);
    app(Refund::class)->declined = true;
    expect(fn () => $this->refund->run(42, $this->case['input'], approval: $approval))->toThrow(ActionFailed::class);
    $row = DB::table('filament_approval_rounds')->find($approval->id);
    expect($row->decision)->toBe('approved')->and($row->outcome)->toBe('failure')
        ->and(DB::table('orders')->sum('refunded'))->toBe(0);
});

it('shows reviewers readable fields and only the listed action inputs', function (): void {
    $orders = Resource::make(Order::class)
        ->attributes([Attribute::make('amount')->readable(static fn (): bool => auth()->user()->manager && ! auth()->user()->hidesAmounts)])
        ->actions([Action::make('refund')->requiresApproval($this->review->reviewableInputs(['amount', 'reason']))->action(Refund::class)]);
    $request = $orders->getAction('refund')->requestApproval(42, [...$this->case['input'], 'card' => '4242']);
    expect($request->getInput())->toBe(['reason' => $this->case['input']['reason']]);
    $this->actingAs($this->stranger);
    expect(fn (): array => $request->getInput())->toThrow(AuthorizationException::class);
    $this->actingAs($this->reviewer);
    expect($request->getInput())->toBe($this->case['input']);
    $this->reviewer->hidesAmounts = true;
    expect($request->getInput())->toBe(['reason' => $this->case['input']['reason']]);
});

it('does not transfer approved runs to another model with the same slug and keys', function (): void {
    DB::statement('create table archived_orders as select * from orders');
    $archive = Resource::make(ArchivedOrder::class)->slug('orders')->actions([
        Action::make('refund')->requiresApproval($this->review)->action(Refund::class),
    ]);
    $refund = $archive->getAction('refund');
    $input = $this->case['input'];
    $single = $this->refund->requestApproval(42, $input);
    $bulk = $this->refund->requestApproval($this->orders->selectRecords([42, 43]), $input);
    $this->actingAs($this->reviewer);
    $single->approve();
    $bulk->approve();

    $this->actingAs($this->requester);
    expect(fn () => $refund->run(42, $input, approval: $single))->toThrow(HttpException::class)
        ->and(fn (): array => $refund->runBulk($archive->selectRecords([42, 43]), $input, approval: $bulk))->toThrow(HttpException::class)
        ->and(DB::table('archived_orders')->sum('refunded'))->toBe(0);
});

describe('approvals for soft-deleted orders', function (): void {
    beforeEach(function (): void {
        $this->freezeTime();
        DB::statement('alter table orders add deleted_at datetime');
        DB::statement('alter table orders add updated_at datetime');
        DB::statement('alter table orders add generation integer default 0');
        DB::table('orders')->update(['updated_at' => now()]);
        RestorableOrder::restoring(static function (RestorableOrder $order): void {
            $order->generation++;
        });
        $this->order = RestorableOrder::findOrFail(43);
        $this->orders = Resource::make(RestorableOrder::class)
            ->generationUsing(static fn (RestorableOrder $record): int => $record->generation)
            ->actions([
                Action::make('refund')->requiresApproval($this->review)->action(Refund::class),
                RestoreAction::make()->requiresApproval($this->review),
                ForceDeleteAction::make()->requiresApproval($this->review),
            ]);
        $this->refund = $this->orders->getAction('refund');
    });

    it('separates open requests, decisions and approved runs across a same-timestamp restoration', function (): void {
        $input = $this->case['input'];
        $approved = $this->refund->requestApproval(43, $input);
        $pending = $this->refund->requestApproval(43, $input);
        $this->actingAs($this->reviewer);
        $approved->approve();
        $before = $this->order->getRawOriginal();
        $this->order->delete();
        expect(fn () => $pending->approve())->toThrow(ModelNotFoundException::class);
        $this->order->restore();

        expect($this->order->refresh()->getRawOriginal())->toBe([...$before, 'generation' => 1])
            ->and(fn () => $pending->approve())->toThrow(NotFoundHttpException::class)
            ->and(fn () => $approved->getInput())->toThrow(NotFoundHttpException::class);
        $this->actingAs($this->requester);
        expect($this->refund->getApproval()->findOpenRequest(43))->toBeNull()
            ->and(fn () => $this->refund->requestApproval(43, $input, $pending))->toThrow(HttpException::class)
            ->and(fn () => $this->refund->run(43, $input, approval: $approved))->toThrow(NotFoundHttpException::class)
            ->and(DB::table('filament_approval_rounds')->whereNotNull('outcome')->count())->toBe(0)
            ->and($this->order->fresh()->refunded)->toBe(0);
        $fresh = $this->refund->requestApproval(43, $input);
        $this->actingAs($this->reviewer);
        $fresh->approve();
        $this->actingAs($this->requester);
        $this->refund->run(43, $input, approval: $fresh);
        expect($this->order->fresh()->refunded)->toBe($input['amount']);
    });

    it('refuses an approved refund while the order is deleted even on a resource using `withTrashed()`', function (): void {
        $orders = new class(RestorableOrder::class) extends Resource
        {
            public function getEloquentQuery(): Builder
            {
                return parent::getEloquentQuery()->withTrashed();
            }
        };
        $refund = $orders->actions([Action::make('refund')->requiresApproval($this->review)->action(Refund::class)])->getAction('refund');
        $input = $this->case['input'];
        $approved = $refund->requestApproval(43, $input);
        $this->actingAs($this->reviewer);
        $approved->approve();
        $this->order->delete();

        $this->actingAs($this->requester);
        expect(fn () => $refund->run(43, $input, approval: $approved))->toThrow(NotFoundHttpException::class)
            ->and($this->order->fresh()->refunded)->toBe(0)
            ->and(DB::table('filament_approval_rounds')->whereNotNull('outcome')->count())->toBe(0);
    });

    it('checks every selected generation at request, decision and locked execution', function (): void {
        $input = $this->case['input'];
        $this->orders->readIdentifierUsing(static fn (RestorableOrder $record): int => $record->refunded);
        $selection = $this->orders->selectRecords([42, 43]);
        RestorableOrder::findOrFail(42)->increment('refunded');
        $approved = $this->refund->requestApproval($selection, $input);
        $pending = $this->refund->requestApproval($selection, $input);
        $this->actingAs($this->reviewer);
        $approved->approve();
        $this->order->delete();
        $this->order->restore();
        expect(fn () => $pending->approve())->toThrow(NotFoundHttpException::class);
        $this->actingAs($this->requester);
        $fresh = $this->orders->selectRecords([42, 43]);

        expect(fn () => $this->refund->requestApproval($selection, $input))->toThrow(HttpException::class)
            ->and(fn () => $this->refund->requestApproval($fresh, $input, $pending))->toThrow(HttpException::class)
            ->and(fn () => $this->refund->runBulk($fresh, $input, approval: $approved))->toThrow(HttpException::class)
            ->and($this->refund->runBulk($selection, $input, approval: $approved))->toBe([
                ['key' => '42', 'status' => 'completed'],
                ['key' => '43', 'status' => 'rejected'],
            ])->and($this->order->fresh()->refunded)->toBe(0);
    });

    it('skips an order restored while a bulk delete is running without approval', function (): void {
        $delete = $this->orders->readIdentifierUsing(static fn (RestorableOrder $record): int => $record->refunded)
            ->actions([DeleteAction::make()])->getAction('delete');
        $selection = $this->orders->selectRecords([42, 43]);
        RestorableOrder::findOrFail(42)->increment('refunded');
        $results = $delete->runBulk($selection, continueUsing: function (array $result): bool {
            if ($result['key'] === '42') {
                $this->order->delete();
                $this->order->restore();
            }

            return true;
        });
        expect($results)->toBe([['key' => '42', 'status' => 'completed'], ['key' => '43', 'status' => 'rejected']])
            ->and(RestorableOrder::sole()->id)->toBe(43);
    });

    it('rejects a deleted order even when the approved selection includes deleted records', function (): void {
        $this->orders->list(RecordList::make()->filters([TrashedFilter::make()]));
        $selection = $this->orders->selectRecords([43], filters: ['trashed' => ['value' => '1']]);
        $input = $this->case['input'];
        $approval = $this->refund->requestApproval($selection, $input);
        $this->actingAs($this->reviewer);
        $approval->approve();
        $this->order->delete();
        $this->actingAs($this->requester);

        expect($this->refund->runBulk($selection, $input, approval: $approval))->toBe([['key' => '43', 'status' => 'rejected']])
            ->and($this->order->fresh()->refunded)->toBe(0);
    });

    it('recovers only the outcome of an approved restore after its generation changes', function (): void {
        $this->order->delete();
        $restore = $this->orders->attributes([Attribute::make('refunded')])->actions([
            RestoreAction::make()->requiresApproval($this->review)->retryable()
                ->authorizeResultUsing(static fn (): bool => true)
                ->resultDataUsing(static fn (): array => ['refunded' => 10]),
        ])->getAction('restore');
        $approval = $restore->requestApproval(43);
        $this->actingAs($this->reviewer);
        $approval->approve();
        $this->actingAs($this->requester);
        $requestId = fake()->uuid();
        expect($restore->attempt(43, [], $requestId, approval: $approval)->outcome)->toBe('success')
            ->and($restore->attempt(43, [], $requestId, approval: $approval)->data)->toBe([])
            ->and($this->order->fresh()->generation)->toBe(1);
        $this->requester->support = false;
        expect(fn () => $restore->result($requestId))->toThrow(AuthorizationException::class);
    });

    it('only offers restore and force delete approvals for a trashed record', function (string $actionName): void {
        $action = $this->orders->getAction($actionName);
        Panel::make('staff')->resources([$this->orders])->pages([Page::make('review')->content([
            Timeline::make()->subject(static fn (): RestorableOrder => RestorableOrder::withTrashed()->findOrFail(43))->sources([Approvals::forRecord($this->orders)]),
        ])])->register();
        $entries = fn () => $this->get('/staff/review', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.sources.0.entries');
        $entries();
        expect(fn () => $action->requestApproval(43))->toThrow(NotFoundHttpException::class);
        $selection = $this->orders->selectRecords([43]);
        $this->refund->requestApproval(43, $this->case['input']);
        $this->order->delete();
        $request = $action->requestApproval(43);
        expect($action->getApproval()->findOpenRequest(43)->id)->toBe($request->id)
            ->and(fn () => $action->requestApproval($selection))->toThrow(HttpException::class)
            ->and(fn () => $this->refund->requestApproval(43, $this->case['input']))->toThrow(ModelNotFoundException::class);
        $this->actingAs($this->reviewer);
        expect(array_column($entries(), 'id'))->toBe([$request->id]);
        $this->postJson('/staff/review', ['component' => 'timeline', 'method' => 'approvals:decide', 'arguments' => ['id' => $request->id, 'decision' => 'approve']])->assertOk();
        $this->actingAs($this->requester);
        $this->postJson('/staff/review', ['component' => 'timeline', 'method' => 'approvals:run', 'arguments' => ['id' => $request->id]])->assertOk();
        expect(RestorableOrder::withTrashed()->find(43)?->generation)->toBe($actionName === 'restore' ? 1 : null);
    })->with(['restore', 'forceDelete']);
});

it('binds a bulk approval to the exact selection and reports each record', function (): void {
    $action = $this->orders->getAction('bulkRefund');
    $both = $this->orders->selectRecords([$this->case['target'], $this->case['otherTarget']]);
    expect(fn () => $action->requestApproval($this->orders->selectRecords([999]), $this->case['input']))->toThrow(HttpException::class, 'Select at least one record.');
    $approval = $action->requestApproval($both, $this->case['input']);
    expect(fn () => $action->requestApproval($this->orders->selectRecords([$this->case['target']]), $this->case['revision'], previous: $approval))->toThrow(HttpException::class);
    expect(fn () => $action->runBulk($both, $this->case['input'], approval: $approval))->toThrow(HttpException::class);
    $this->actingAs($this->reviewer);
    $approval->approve();
    $this->actingAs($this->requester);
    expect(fn () => $action->runBulk($this->orders->selectRecords([$this->case['target']]), $this->case['input'], approval: $approval))->toThrow(HttpException::class)
        ->and(fn () => $action->runBulk($both, $this->case['revision'], approval: $approval))->toThrow(HttpException::class)
        ->and(fn () => $action->runBulk($both, $this->case['input']))->toThrow(HttpException::class);
    DB::table('orders')->where('id', $this->case['otherTarget'])->delete();
    expect($action->runBulk($both, $this->case['input'], approval: $approval))->toBe([
        ['key' => (string) $this->case['target'], 'status' => 'completed'],
        ['key' => (string) $this->case['otherTarget'], 'status' => 'rejected'],
    ])->and(fn () => $action->runBulk($both, $this->case['input'], approval: $approval))->toThrow(HttpException::class);
    $row = DB::table('filament_approval_rounds')->find($approval->id);
    expect($row->decision)->toBe('approved')->and($row->outcome)->toBe('partialSuccess')
        ->and(DB::table('orders')->sum('refunded'))->toBe($this->case['input']['amount']);
});

it('releases an unused whole-selection approval and consumes it exactly once on execution', function (string $outcome, string $status): void {
    $this->app->singleton(SettleOrders::class);
    $review = $this->review->authorizeDirectRunUsing(static fn (): bool => true)
        ->authorizeRequestUsing(static fn (Order $record): bool => ! config('testing.deny') || $record->id !== 43)
        ->requiredWhen(static fn (Order $record, array $data): bool => $record->id === 43 && $data['amount'] >= 10000);
    $this->orders->actions([
        Action::make('settle')->bulkHandler(SettleOrders::class)->requiresApproval($review),
        Action::make('refund')->action(Refund::class)->requiresApproval($review),
    ]);
    $action = $this->orders->getAction('settle');
    $selection = $this->orders->selectRecords([42, 43]);
    $data = ['amount' => 10000, 'outcome' => $outcome];
    expect(array_column($action->runBulk($selection, $data), 'status'))->toBe(['rejected', 'rejected']);
    $request = $action->requestApproval($selection, $data);
    $this->actingAs($this->reviewer);
    $request->approve();
    $this->actingAs($this->requester);
    $run = static fn () => $action->runBulk($selection, $data, approval: $request);
    config(['testing.deny' => true]);
    expect(fn () => $action->runBulk($selection, ['amount' => 1], approval: $request))->toThrow(ApprovalConflict::class)
        ->and(array_column($run(), 'status'))->toBe(['rejected', 'rejected'])
        ->and(DB::table('filament_approval_rounds')->sole()->outcome)->toBeNull()
        ->and(app(SettleOrders::class)->calls)->toBe(0);
    config(['testing.deny' => false]);
    expect(array_column($run(), 'status'))->toBe([$status, $status])
        ->and(DB::table('filament_approval_rounds')->sole()->outcome)->toBe($outcome)
        ->and($run)->toThrow(ApprovalConflict::class)
        ->and(app(SettleOrders::class)->calls)->toBe(1)
        ->and(Order::sum('refunded'))->toBe($outcome === 'success' ? 20000 : 0);

    expect(array_column($this->orders->getAction('refund')->runBulk($selection, $data), 'status'))->toBe(['completed', 'rejected']);
})->with([['success', 'completed'], ['failure', 'failed'], ['unknown', 'unknown']]);

it('checks `authorizeDirectRunUsing()` for each selected record', function (): void {
    $allowed = $this->case['otherTarget'];
    $orders = Resource::make(Order::class)->actions([
        Action::make('refund')->requiresApproval($this->review->authorizeDirectRunUsing(static fn (Order $record): bool => $record->getKey() === $allowed))->action(Refund::class),
    ]);

    expect($orders->getAction('refund')->runBulk($orders->selectRecords([$this->case['target'], $allowed]), $this->case['input']))->toBe([
        ['key' => (string) $this->case['target'], 'status' => 'rejected'],
        ['key' => (string) $allowed, 'status' => 'completed'],
    ])->and(DB::table('orders')->where('id', $allowed)->value('refunded'))->toBe($this->case['input']['amount']);
});

it('keeps a bulk approval unused when the policy refuses every record before it starts', function (): void {
    $allowed = false;
    $orders = Resource::make(Order::class)->authorizeResourceUsing(static fn (): bool => true)->authorizeRecordUsing(static fn (): bool => true)
        ->authorizeDeleteUsing(static function () use (&$allowed): bool {
            return $allowed;
        })
        ->actions([DeleteAction::make()->requiresApproval($this->review)]);
    $delete = $orders->getAction('delete');
    $approval = $delete->requestApproval($orders->selectRecords([$this->case['target']]));
    $this->actingAs($this->reviewer);
    $approval->approve();
    $this->actingAs($this->requester);
    expect($delete->runBulk($orders->selectRecords([$this->case['target']]), [], approval: $approval))->toBe([['key' => (string) $this->case['target'], 'status' => 'rejected']])
        ->and(DB::table('filament_approval_rounds')->find($approval->id)->outcome)->toBeNull();
    $allowed = true;
    expect($delete->runBulk($orders->selectRecords([$this->case['target']]), [], approval: $approval))->toBe([['key' => (string) $this->case['target'], 'status' => 'completed']]);
});

it('guards built-in resource actions with the same approval', function (): void {
    $allowed = false;
    $delete = Resource::make(Order::class)->authorizeResourceUsing(static fn (): bool => true)->authorizeRecordUsing(static fn (): bool => true)
        ->authorizeDeleteUsing(static function () use (&$allowed): bool {
            return $allowed;
        })
        ->actions([DeleteAction::make()->requiresApproval($this->review)])->getAction('delete');
    $approval = $delete->requestApproval($this->case['target']);
    expect(DB::table('orders')->count())->toBe(2);
    $this->actingAs($this->reviewer);
    $approval->approve();
    $this->actingAs($this->requester);
    expect(fn () => $delete->run($this->case['target']))->toThrow(HttpException::class)
        ->and(fn () => $delete->run($this->case['otherTarget'], approval: $approval))->toThrow(HttpException::class)
        ->and(fn () => $delete->run($this->case['target'], approval: $approval))->toThrow(AuthorizationException::class);
    // The policy refused the run before it started, so the approval is still unused.
    $allowed = true;
    $delete->run($this->case['target'], approval: $approval);
    expect(DB::table('orders')->pluck('id')->all())->toBe([$this->case['otherTarget']]);
});

it('runs agent create tools only with an approved request, without requesting approval itself', function (): void {
    $this->orders->attributes([Attribute::make('refunded')])->form(Schema::start([TextInput::make('refunded')->integer()]))
        ->actions([CreateAction::make()->requiresApproval($this->review)]);
    Panel::make('staff')->resources([$this->orders])->pages([Page::make('support')])->register();
    $tool = ResourceTools::make(['orders' => ['create']])->getTools('staff')[0];
    $create = static fn (array $meta): array => json_decode($tool->handle(new ToolRequest(['attributes' => ['refunded' => 5], 'meta' => $meta])), true, flags: JSON_THROW_ON_ERROR);

    expect($create([])['errors'][0]['status'])->toBe('409')
        ->and(DB::table('filament_approval_rounds')->count())->toBe(0)
        ->and(Order::count())->toBe(2);
    // Requests belong to the panel that makes them, through the action's own interfaces.
    $this->get('/staff/support', ['X-Inertia' => 'true'])->assertOk();
    $approval = $this->orders->getAction('create')->requestApproval(data: ['refunded' => 5]);
    $this->actingAs($this->reviewer);
    $approval->approve();
    $this->actingAs($this->requester);
    expect($create(['approvalId' => $approval->id])['meta']['outcome'])->toBe('success')
        ->and(Order::where('refunded', 5)->count())->toBe(1);
});

it('requires the reviewing panel’s own action even for requests without a record', function (bool $shared): void {
    $review = $this->review->sharedAcrossPanels($shared ? $this->case['sharedPanels'] : null);
    $app = Panel::make('app')->pages([Page::make('exports')])->actions([
        Action::make('export')->requiresApproval($review)->action(HaltExport::class),
    ]);
    $staff = Panel::make('staff')->pages([Page::make('exports')])->actions([
        Action::make('export')->requiresApproval($review->authorizeDecisionUsing(static fn (): bool => false))->action(HaltExport::class),
    ]);
    $app->register();
    $staff->register();

    $this->get('/app/exports', ['X-Inertia' => 'true'])->assertOk();
    $request = $app->getAction('export')->requestApproval();
    $this->get('/staff/exports', ['X-Inertia' => 'true'])->assertOk();
    expect(fn () => $app->getAction('export')->requestApproval())->toThrow(HttpException::class);

    $this->actingAs($this->reviewer)->get('/staff/exports', ['X-Inertia' => 'true'])->assertOk();
    expect(fn () => $staff->getAction('export')->findApproval($request->id)->approve())->toThrow($shared ? AuthorizationException::class : HttpException::class)
        ->and(fn () => $request->approve())->toThrow(HttpException::class);
})->with([true, false]);

it('shares decisions only between opted-in panels and keeps execution with the original panel', function (): void {
    $order = static fn (): Order => Order::findOrFail(42);
    $panels = $this->case['sharedPanels'];

    foreach (['app' => $panels, 'staff' => array_reverse($panels), 'other' => $panels, 'local' => null] as $panel => $shared) {
        $approval = (clone $this->review)->sharedAcrossPanels($shared)->reviewableInputs(['amount']);
        $orders = Resource::make(Order::class)->actions([
            Action::make('refund')->requiresApproval($approval)->schema([TextInput::make('amount')->required()])->action(Refund::class),
        ]);
        Panel::make($panel)->resources([$orders])->pages([Page::make('order')->content([
            ...($panel === 'app' ? [$orders->getAction('refund')->subject($order)] : []),
            Timeline::make()->subject($order)->sources([Approvals::forRecord($orders)]),
        ])])->register();
    }

    $this->postJson('/app/order', ['component' => 'refund', 'method' => 'applySurface', 'arguments' => [
        'surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['amount' => '50'], 'arguments' => (object) [],
        ],
    ]])->assertOk();
    $id = DB::table('filament_approval_rounds')->sole()->id;
    $timeline = fn (string $panel) => $this->postJson("/{$panel}/order", ['component' => 'timeline', 'method' => 'getTimeline', 'arguments' => (object) []])->assertOk()->json('result.sources.0.entries');
    $call = fn (string $panel, string $method) => $this->postJson("/{$panel}/order", ['component' => 'timeline', 'method' => "approvals:{$method}", 'arguments' => ['id' => $id, 'decision' => 'approve']]);

    expect($timeline('staff'))->toBe([]);
    $this->requester->manager = true;
    $call('staff', 'decide')->assertForbidden();
    $this->actingAs($this->reviewer);

    foreach (['other', 'local'] as $panel) {
        expect($timeline($panel))->toBe([]);
        $call($panel, 'decide')->assertNotFound();
    }
    expect($timeline('staff')[0]['data']['canDecide'])->toBeTrue();
    $call('staff', 'decide')->assertOk();
    $this->actingAs($this->requester);
    expect($timeline('staff')[0]['data']['canRun'])->toBeFalse();
    $call('staff', 'run')->assertForbidden();
    expect($timeline('app')[0]['data']['canRun'])->toBeTrue();
    $call('app', 'run')->assertOk();
    $call('app', 'run')->assertConflict();
    expect(DB::table('orders')->sum('refunded'))->toBe(50);
    $this->actingAs($this->reviewer);
    expect($timeline('staff')[0]['data']['outcome'])->toBe('success');
});

it('lets reviewers decide and requesters run approvals from the record timeline', function (): void {
    $order = static fn (): Order => Order::findOrFail(request()->route('record'));
    $orders = Resource::make(Order::class)->actions([
        Action::make('refund')->label('Refund')->requiresApproval($this->review->reviewableInputs(['amount', 'reason']))
            ->color('danger')->modal(Modal::make()->heading('Refund this order?')->description('This returns the money.')->submitActionLabel('Issue refund')->cancelActionLabel('Go back'))
            ->disabled(static fn (): bool => (bool) config('testing.disableRefunds'))
            ->schema([Section::make('Refund')->schema([TextInput::make('amount')->label('Refund amount')->required()]), TextInput::make('reason')])
            ->successNotificationTitle(static fn (): string => 'Refunded')->successRedirectUrl('/orders')->action(Refund::class),
    ]);
    $orders->pages(['view' => ResourcePage::route('/{record}')->headerActions([$orders->getAction('refund')->subject($order)])->content([
        Timeline::make()->subject($order)->sources([Approvals::forRecord($orders)]),
    ])]);
    Panel::make('staff')->resources([$orders])->register();
    $url = $this->get('/staff/orders/42', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $timeline = fn () => $this->postJson($url, ['component' => 'timeline', 'method' => 'getTimeline', 'arguments' => (object) []])->assertOk()->json('result.sources');
    $call = fn (string $method, array $arguments) => $this->postJson($url, ['component' => 'timeline', 'method' => "approvals:{$method}", 'arguments' => $arguments]);
    $this->postJson($url, ['component' => 'headerActions.refund', 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => ['amount' => '50', 'reason' => 'Late delivery'], 'arguments' => (object) [],
    ]]])->assertOk()->assertJsonPath('result.outcome', 'cancel');
    $id = DB::table('filament_approval_rounds')->sole()->id;
    ['requested' => $requested, 'approved' => $approved, 'ran' => $ran] = $this->case['timeline'];
    expect($timeline()[0]['entries'][0]['data'])->toMatchArray($requested['requester']);

    $this->actingAs($this->stranger);
    expect($timeline()[0]['entries'])->toBe([]);
    $call('decide', ['id' => $id, 'decision' => 'approve'])->assertForbidden();

    $this->actingAs($this->reviewer);
    expect($timeline()[0]['entries'][0]['data'])->toMatchArray($requested['reviewer']);
    $call('decide', ['id' => $id, 'decision' => 'approve', 'explanation' => ' Within the refund policy. '])->assertOk();
    expect($timeline()[0]['entries'][0]['data'])->toMatchArray($approved['reviewer']);
    $call('run', ['id' => $id])->assertForbidden();
    expect(DB::table('orders')->sum('refunded'))->toBe(0);

    $this->actingAs($this->requester);
    config(['testing.disableRefunds' => true]);
    expect($timeline()[0]['entries'][0]['data']['canRun'])->toBeFalse();
    $call('run', ['id' => $id])->assertForbidden();
    config(['testing.disableRefunds' => false]);
    expect($timeline()[0]['entries'][0]['data'])->toMatchArray($approved['requester'] + ['confirmation' => [
        'heading' => 'Refund this order?', 'description' => 'This returns the money.',
        'submitActionLabel' => 'Issue refund', 'cancelActionLabel' => 'Go back', 'color' => 'danger',
    ]]);
    $call('run', ['id' => $id])->assertOk()->assertJsonPath('notifications.0.title', 'Refunded')->assertJsonPath('result', '/orders');
    $call('run', ['id' => $id])->assertConflict();
    expect(DB::table('orders')->sum('refunded'))->toBe(50)
        ->and($timeline()[0]['entries'][0]['data'])->toMatchArray($ran['requester']);

    // Submitting the modal again replaces the requester's open request, but not a used one.
    $nextSecond = now()->addSecond()->startOfSecond();

    foreach (['60', '70'] as $index => $amount) {
        $this->travelTo($nextSecond->copy()->addMilliseconds($index));
        $this->postJson($url, ['component' => 'headerActions.refund', 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['amount' => $amount, 'reason' => 'Late delivery'], 'arguments' => (object) [],
        ]]])->assertOk();
    }
    $entries = $timeline()[0]['entries'];
    expect($entries[0]['occurredAt'])->toBeGreaterThan($entries[1]['occurredAt'])
        ->and($entries[0]['data']['superseded'])->toBeFalse();
    $rounds = DB::table('filament_approval_rounds')->orderBy('requested_at')->orderBy('id')->get();
    $sixty = $rounds->first(static fn (object $row): bool => str_contains($row->snapshot, '"60"'));
    $seventy = $rounds->first(static fn (object $row): bool => str_contains($row->snapshot, '"70"'));
    expect(DB::table('filament_approval_rounds')->find($id)->superseded_at)->toBeNull()
        ->and($sixty->superseded_at)->not->toBeNull()
        ->and($seventy->previous_id)->toBe($sixty->id);

    $this->actingAs($this->reviewer);
    $call('decide', ['id' => $seventy->id, 'decision' => 'approve'])->assertOk();
    $this->actingAs($this->requester);
    app(Refund::class)->reportFailure = true;
    $call('run', ['id' => $seventy->id])->assertOk()->assertJsonPath('result', null)->assertJsonPath('notifications.0.title', 'Payment declined.');
    expect(collect($timeline()[0]['entries'])->firstWhere('id', $seventy->id)['data'])->toMatchArray(['status' => 'approved', 'outcome' => 'failure', 'canRun' => false]);
});

it('records accepted background work as the outcome without settling it', function (): void {
    $sync = Resource::make(Order::class)->actions([
        Action::make('sync')->requiresApproval($this->review)->authorizeResultUsing(static fn (): bool => true)
            ->action(SyncOrder::class),
    ])->getAction('sync');
    $approval = $sync->requestApproval($this->case['target']);
    $this->actingAs($this->reviewer);
    $approval->approve();
    $this->actingAs($this->requester);
    $receipt = $sync->run($this->case['target'], approval: $approval);
    expect($sync->result($receipt->id)->outcome)->toBe('accepted')
        ->and(DB::table('filament_approval_rounds')->find($approval->id)->outcome)->toBe('accepted')
        ->and(fn () => $sync->run($this->case['target'], approval: $approval))->toThrow(HttpException::class);
    $this->requester->support = false;
    expect(fn (): ActionReceipt => $sync->result($receipt->id))->toThrow(AuthorizationException::class);
});

it('pages the record timeline past requests the viewer cannot see', function (): void {
    $order = static fn (): Order => Order::findOrFail(request()->route('record'));
    $orders = Resource::make(Order::class)->actions([
        Action::make('refund')->requiresApproval($this->review)->schema([TextInput::make('amount')])->action(Refund::class),
    ]);
    $orders->pages(['view' => ResourcePage::route('/{record}')->headerActions([$orders->getAction('refund')->subject($order)])->content([
        Timeline::make()->subject($order)->sources([PagedApprovals::forRecord($orders)]),
    ])]);
    Panel::make('staff')->resources([$orders])->register();
    $url = $this->get('/staff/orders/42', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $other = Member::create(['id' => 11, 'name' => 'Kim Yu', 'support' => true]);

    // Oldest first: the requester's, another requester's, then the requester's again.
    foreach ([$this->requester, $other, $this->requester] as $index => $user) {
        $this->actingAs($user)->postJson($url, ['component' => 'headerActions.refund', 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['amount' => (string) $index], 'arguments' => (object) [],
        ]]])->assertOk();
        DB::table('filament_approval_rounds')->where('requested_at', '>', now()->subHour())->update(['requested_at' => now()->subDays(3 - $index)]);
    }

    $source = $this->actingAs($this->requester)->postJson($url, ['component' => 'timeline', 'method' => 'getTimeline', 'arguments' => (object) []])
        ->assertOk()->json('result.sources.0');
    expect($source['entries'])->toHaveCount(2)->and($source['nextCursor'])->toBeNull();
});

it('records a halted approved run as its outcome', function (): void {
    $export = Resource::make(Order::class)->actions([Action::make('export')->requiresApproval($this->review)->action(HaltExport::class)])->getAction('export');
    $approval = $export->requestApproval();
    $this->actingAs($this->reviewer);
    $approval->approve();
    $this->actingAs($this->requester);
    expect(fn () => $export->run(approval: $approval))->toThrow(ActionInterrupted::class)
        ->and(DB::table('filament_approval_rounds')->find($approval->id)->outcome)->toBe('halt');

    $refuse = Resource::make(Order::class)->actions([Action::make('refuse')->requiresApproval($this->review)->action(RefuseExport::class)])->getAction('refuse');
    $approval = $refuse->requestApproval();
    $this->actingAs($this->reviewer);
    $approval->approve();
    $this->actingAs($this->requester);
    expect(fn () => $refuse->run(approval: $approval))->toThrow(HttpException::class)
        ->and(DB::table('filament_approval_rounds')->find($approval->id)->outcome)->toBe('failure');
});

it('hides requests for a page subject outside the resource query', function (): void {
    $order = static fn (): Order => Order::findOrFail(request()->route('record'));
    $orders = Resource::make(Order::class)->modifyQueryUsing(static fn ($query) => $query->where('refunded', '<', 100))->actions([
        Action::make('refund')->requiresApproval($this->review)->schema([TextInput::make('amount')])->action(Refund::class),
    ]);
    $orders->pages(['view' => ResourcePage::route('/{record}')->headerActions([$orders->getAction('refund')->subject($order)])->content([
        Timeline::make()->subject($order)->sources([Approvals::forRecord($orders)]),
    ])]);
    Panel::make('staff')->resources([$orders])->register();
    $url = $this->get('/staff/orders/42', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($url, ['component' => 'headerActions.refund', 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => ['amount' => '50'], 'arguments' => (object) [],
    ]]])->assertOk();
    $this->actingAs($this->reviewer);
    $timeline = fn (): array => $this->postJson($url, ['component' => 'timeline', 'method' => 'getTimeline', 'arguments' => (object) []])->assertOk()->json('result.sources');
    expect($timeline()[0]['entries'])->toHaveCount(1);
    DB::table('orders')->where('id', 42)->update(['refunded' => 500]);
    expect($timeline())->toBe([]);
});

it('lists pending requests in the inbox and decides them with the same checks', function (): void {
    $order = static fn (): Order => Order::findOrFail(request()->route('record'));
    $review = $this->review->reviewableInputs(['amount', 'format'])
        ->authorizeViewUsing(static fn (Member $user): bool => $user->is(Member::find(9)));
    $orders = Resource::make(Order::class)->recordTitleAttribute('id')->actions([
        Action::make('refund')->label('Refund')->requiresApproval($review)->schema([TextInput::make('amount')->label('Refund amount')])->action(Refund::class),
        Action::make('export')->label('Export orders')->requiresApproval($review)->schema([TextInput::make('format')])->action(HaltExport::class),
    ]);
    $orders->pages(['view' => ResourcePage::route('/{record}')->headerActions([$orders->getAction('refund')->subject($order)])]);
    Panel::make('staff')->resources([$orders])->pages([
        Page::make('support')->content([$orders->getAction('export')]),
        Page::make('inbox')->content([Inbox::make()->sources([Approvals::inbox($orders)])]),
    ])->register();
    $submit = fn (string $url, string $component, array $state) => $this->postJson($url, ['component' => $component, 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => $state, 'arguments' => (object) [],
    ]]])->assertOk();
    $submit('/staff/orders/42', 'headerActions.refund', ['amount' => '50']);
    $this->travel(1)->second();
    $submit('/staff/support', 'export', ['format' => 'csv']);
    $refund = DB::table('filament_approval_rounds')->where('snapshot', 'like', '%"50"%')->sole()->id;
    $items = fn (): array => $this->get('/staff/inbox', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema') ?? [];
    $decide = fn (string $item, string $decision, ?string $explanation = null) => $this->postJson('/staff/inbox', ['component' => "inbox.{$item}.{$decision}", 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => ['explanation' => $explanation], 'arguments' => (object) [],
    ]]]);

    // Requesters wait for someone else, so their own requests aren't work for them.
    expect($items())->toBe([]);

    $this->actingAs($this->reviewer);
    $inbox = $this->case['inbox'];
    $actions = static fn (array $item): array => array_map(static fn (string $key): string => substr($key, strlen($item['key']) + 1), array_column($item['schema'] ?? [], 'key'));
    $listed = $items();
    expect(array_column(array_column($listed, 'props'), 'title'))->toBe($inbox['titles'])
        ->and($listed[1]['key'])->toBe("inbox.approval-{$refund}")
        ->and($listed[1]['props']['assignee'])->toBe($inbox['assignee'])
        ->and($actions($listed[1]))->toBe($inbox['reviewerActions'])
        ->and($listed[1]['schema'][3]['props']['url'])->toBe('/staff/orders/42')
        ->and($listed[1]['schema'][2]['props']['successRedirectUrl'])->toBe(url('/staff/inbox'))
        ->and($actions($listed[0]))->toBe(array_values(array_diff($inbox['reviewerActions'], ['open'])));

    $modal = $this->postJson('/staff/inbox', ['component' => "inbox.approval-{$refund}.approve", 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal', 'mount' => (object) []]])->assertOk()->json('result');
    expect($listed[1]['schema'][0]['surfaces']['modal']['props']['description'])->toBe('Refund · Requested by ' . $this->case['names']['requester'])
        ->and(array_column(array_column($modal['schema'][0]['schema'], 'props'), 'label'))->toBe(['Order', 'Refund amount', 'Explanation (optional)'])
        ->and($modal['schema'][0]['schema'][1]['props']['state'])->toBe('50');

    $this->actingAs($this->stranger);
    $listed = $items();
    expect($listed)->toHaveCount(2)
        ->and($listed[1]['props']['assignee']['mine'])->toBeFalse()
        ->and($actions($listed[1]))->toBe($inbox['viewerActions']);
    $decide("approval-{$refund}", 'approve')->assertNotFound();

    // Losing permission between loading the inbox and deciding refuses the decision.
    $this->actingAs($this->reviewer);
    $this->reviewer->manager = false;
    $decide("approval-{$refund}", 'approve')->assertNotFound();
    $this->reviewer->manager = true;
    $decide("approval-{$refund}", 'requestChanges', str_repeat('a', 2001))->assertOk()->assertJsonStructure(['result' => ['errors' => ['explanation']]]);
    $decide("approval-{$refund}", 'requestChanges', $inbox['explanation']['submitted'])->assertOk();
    expect(DB::table('filament_approval_rounds')->find($refund))->toMatchObject(['decision' => 'changesRequested', 'explanation' => $inbox['explanation']['stored'], 'reviewer' => json_encode(['web', Member::class, '8'])])
        ->and(array_column(array_column($items(), 'props'), 'title'))->toBe([$inbox['titles'][0]]);
    $decide("approval-{$refund}", 'approve')->assertNotFound();

    // A request on selected records lists them, so the reviewer knows what they're deciding.
    $this->actingAs($this->requester);
    $this->travel(1)->second();
    $orders->getAction('refund')->requestApproval($orders->selectRecords([42, 43]), ['amount' => '5']);
    $this->actingAs($this->reviewer);
    $selection = DB::table('filament_approval_rounds')->whereNull('decision')->where('snapshot', 'like', '%"5"%')->sole()->id;
    expect($items()[0]['props']['title'])->toBe($inbox['selection']['title']);
    $modal = $this->postJson('/staff/inbox', ['component' => "inbox.approval-{$selection}.reject", 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal', 'mount' => (object) []]])->assertOk()->json('result');
    expect($modal['schema'][0]['schema'][0]['props']['label'])->toBe($inbox['selection']['label'])
        ->and(array_column($modal['schema'][0]['schema'][0]['props']['items'], 'text'))->toBe($inbox['selection']['records']);
});

it("lists a nested resource's requests only under their parent record", function (): void {
    DB::statement('create table shops (id integer primary key)');
    DB::statement('alter table orders add column shop_id integer');
    DB::table('shops')->insert([['id' => 1], ['id' => 2]]);
    DB::table('orders')->update(['shop_id' => 1]);
    $order = static fn (): Order => Order::findOrFail(request()->route('record'));
    $shops = Resource::make(Shop::class);
    $orders = Resource::make(Order::class)->recordTitleAttribute('id')
        ->parentResource($shops->asParent()->inverseRelationship('shop'))
        ->actions([Action::make('refund')->label('Refund')->requiresApproval($this->review)->schema([TextInput::make('amount')])->action(Refund::class)]);
    $orders->pages(['view' => ResourcePage::route('/{record}')->headerActions([$orders->getAction('refund')->subject($order)])]);
    $inbox = Inbox::make()->sources([Approvals::inbox($orders)]);
    $shops->pages(['view' => ResourcePage::route('/{record}')->content([$inbox])]);
    Panel::make('staff')->resources([$shops, $orders])->pages([Page::make('inbox')->content([$inbox])])->register();
    $this->postJson('/staff/shops/1/orders/42', ['component' => 'headerActions.refund', 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => (object) [], 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => ['amount' => '50'], 'arguments' => (object) [],
    ]]])->assertOk();
    $this->actingAs($this->reviewer);
    $items = fn (string $url): array => $this->get($url, ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema') ?? [];

    $listed = $items('/staff/shops/1');
    expect(array_column(array_column($listed, 'props'), 'title'))->toBe(['Review Refund on 42'])
        ->and(collect($listed[0]['schema'])->last()['props']['url'])->toBe('/staff/shops/1/orders/42')
        ->and($items('/staff/shops/2'))->toBe([])
        ->and($items('/staff/inbox'))->toBe([]);
});
