<?php

namespace Filament\Tests\Recovery;

use Filament\Actions\Action;
use Filament\Actions\Approval;
use Filament\Actions\Approvals;
use Filament\Context;
use Filament\Facades\FilamentHistory;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\History;
use Filament\History\Tracking;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Timeline;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Symfony\Component\HttpKernel\Exception\HttpException;

class Customer extends Model
{
    use SoftDeletes;

    protected $guarded = [];
}

class UpdateCustomer
{
    /** @param array<string, mixed> $data */
    public function __invoke(Customer $record, array $data): void
    {
        abort_if(request()->hasHeader('X-Deny-Write'), 403);

        if (request()->hasHeader('X-Report')) {
            Customer::whereKey($record->getKey())->update($data);
            FilamentHistory::reportChange($record, $record->only(['address']), ['address' => $data['address']]);

            return;
        }

        if (request()->hasHeader('X-Quiet')) {
            $record->updateQuietly($data);

            return;
        }

        $record->update($data);

        if (request()->hasHeader('X-Other-Customer')) {
            try {
                Customer::findOrFail(2)->update(['address' => 'Unreviewed']);
            } catch (HttpException $exception) {
                expect($exception->getStatusCode())->toBe(422);
            }
        }
    }
}

beforeEach(function (): void {
    (require __DIR__ . '/../database/migrations/2026_01_01_000000_create_filament_history_table.php')->up();
    DB::statement('create table customers (id integer primary key, address text, phone text, code text, active integer default 0, created_at datetime, updated_at datetime, deleted_at datetime, generation integer default 0)');
    $this->case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/recovery.json'), true, flags: JSON_THROW_ON_ERROR);
    $case = $this->case;
    $this->customer = Customer::create($case['original']);
    $customer = $this->customer;
    $this->tracking = Tracking::make()->fields(['address', 'phone'])->withoutValues(['code']);
    FilamentHistory::observe(Customer::class, $this->tracking);
    $customer->update($case['change']);
    $this->resource = Resource::make(Customer::class)->attributes([
        Attribute::make('address')->readable(static fn (): bool => ! request()->hasHeader('X-Hide-Address')),
        Attribute::make('phone'),
        Attribute::make('code'),
        Attribute::make('active'),
        Attribute::make('updated_at'),
    ])->actions([
        Action::make('update')->disabled(static fn (Context $context): bool => request()->hasHeader('X-Disabled') || $context->get('address') === 'Restricted')->schema([
            TextInput::make('address')->maxLength(static fn (): int => request()->hasHeader('X-Short') ? 4 : 100),
            TextInput::make('phone'),
            Toggle::make('active'),
        ])->action(UpdateCustomer::class),
    ]);
    $resource = $this->resource;
    Panel::make('admin')->resources([$resource])->pages([Page::make('customer')->content([
        Timeline::make()->subject(static fn (): Customer => $customer)->sources([
            History::record('customers')->recoveryAction('update')->authorizeUsing(static fn (): bool => ! request()->hasHeader('X-Hide-History')),
            Approvals::forRecord('customers'),
        ]),
    ])])->register();
    $this->actingAs(new GenericUser(['id' => 17]));
    $this->timeline = fn () => $this->postJson('/admin/customer', ['component' => 'timeline', 'method' => 'getTimeline'])->assertOk()->json('result.sources.0');
    $source = ($this->timeline)();
    $this->target = ['scope' => $source['props']['scope'], 'id' => $source['entries'][0]['id']];
    $target = $this->target;
    $this->preview = fn (array $arguments = []) => $this->postJson('/admin/customer', ['component' => 'timeline', 'method' => 'history:previewRecovery', 'arguments' => $arguments + $target]);
    $this->recover = fn (array $arguments, array $headers = []) => $this->postJson('/admin/customer', ['component' => 'timeline', 'method' => 'history:recover', 'arguments' => $arguments + $target], $headers);
});

it('leaves history read-only by default and after removing the recovery action', function (): void {
    $history = History::record('customers');
    expect($history->getMethods())->toBeEmpty();
    $history->recoveryAction('update')->recoveryAction(null);
    expect($history->getMethods())->toBeEmpty();
});

it('rechecks permission to restore directly when the action requires approval', function (bool $appliedByReviewer): void {
    (require __DIR__ . '/../database/migrations/2026_12_22_000000_create_filament_approval_rounds_table.php')->up();
    $action = $this->resource->getActions()[0];
    $this->resource->actions([$action->requiresApproval(
        Approval::make()->appliedByReviewer($appliedByReviewer)
            ->authorizeDirectRunUsing(static fn (Customer $record): bool => $record->address === '14 New Street' && ! request()->hasHeader('X-Revoke')),
    )]);
    $token = ($this->preview)()->assertOk()->json('result.token');
    $arguments = ['token' => $token, 'restore' => ['address']];
    ($this->recover)($arguments, ['X-Revoke' => '1'])->assertNotFound();
    expect($this->customer->fresh()->address)->toBe('14 New Street');
    ($this->recover)($arguments)->assertOk()->assertJsonPath('result', null);
    expect($this->customer->fresh()->address)->toBe('8 River Lane');
    expect(($this->timeline)()['entries'][0]['data'])->not->toHaveKey('canRecover');
})->with([false, true]);

it('keeps recovery approvals inside history and only stores the requested change', function (bool $reviewerApplies): void {
    (require __DIR__ . '/../database/migrations/2026_12_22_000000_create_filament_approval_rounds_table.php')->up();
    $this->tracking->withoutValues(['code', 'phone']);
    $action = $this->resource->getActions()[0];
    $this->resource->actions([$action->requiresApproval(
        Approval::make()->appliedByReviewer($reviewerApplies)
            ->authorizeRequestUsing(static fn (GenericUser $user, array $data): bool => $user->id === 17 && ! request()->hasHeader('X-Revoke') && ($reviewerApplies || isset($data['phone'])))
            ->authorizeDecisionUsing(static fn (GenericUser $user): bool => $user->id === 18),
    )]);
    $id = $this->target['id'];
    $requester = ($this->timeline)()['props']['scope'];
    $preview = ($this->preview)(['scope' => $requester])->assertOk()->assertJsonPath('result.approval', 'request')->json('result');
    $request = ['scope' => $requester, 'token' => $preview['token'], 'restore' => ['address']];
    ($this->recover)($request)->assertOk()->assertJsonPath('result.requested', true);
    $row = DB::table('filament_approval_rounds')->sole();
    expect($row->snapshot)->not->toContain('phone', '01234', 'active', 'code')
        ->and($this->customer->fresh()->address)->toBe('14 New Street')
        ->and(DB::table('filament_history')->count())->toBe(1);
    $this->actingAs(new GenericUser(['id' => 19]));
    expect(($this->timeline)()['entries'])->toHaveCount(1);
    $this->actingAs(new GenericUser(['id' => 18]));
    $this->withHeader('X-Disabled', '1');
    $page = ($this->timeline)();
    $reviewer = $page['props']['scope'];
    $round = collect($page['entries'])->firstWhere('id', $row->id);
    expect($round['data'])->toMatchArray(['recoveryOf' => $id, 'canDecide' => true]);
    expect($round['data']['canApply'] ?? false)->toBeFalse();
    $decision = ['component' => 'timeline', 'method' => 'history:decide', 'arguments' => ['id' => $row->id, 'scope' => $reviewer, 'decision' => 'approve']];
    $this->postJson('/admin/customer', $decision, ['X-Hide-History' => '1'])->assertNotFound();
    $this->postJson('/admin/customer', ['method' => 'approvals:decide'] + $decision)->assertNotFound();
    $this->tracking->withoutValues(['code', 'phone', 'address']);
    expect(($this->timeline)()['entries'])->toHaveCount(1);
    $this->tracking->withoutValues(['code', 'phone']);

    if ($reviewerApplies) {
        $this->postJson('/admin/customer', $decision)->assertStatus(409);
        ($this->preview)(['scope' => $reviewer, 'approvalId' => $row->id])->assertNotFound();
        $this->flushHeaders();
        $this->customer->update($this->case['later']);
    } else {
        $this->postJson('/admin/customer', $decision)->assertOk();
        $this->flushHeaders();
        expect($this->customer->fresh()->address)->toBe('14 New Street');
        $this->actingAs(new GenericUser(['id' => 17]));
        expect(collect(($this->timeline)()['entries'])->firstWhere('id', $row->id)['data']['canRun'])->toBeTrue();
    }
    $target = ['scope' => $reviewerApplies ? $reviewer : $requester, 'approvalId' => $row->id];
    $preview = ($this->preview)($target)->assertOk()->assertJsonPath('result.approval', $reviewerApplies ? 'apply' : 'run')->json('result');
    $confirmation = $target + ['token' => $preview['token'], 'restore' => ['address']];
    ($this->recover)($confirmation, ['X-Hide-History' => '1'])->assertNotFound();
    ($this->recover)(['restore' => ['phone']] + $confirmation)->assertStatus(422);

    if ($reviewerApplies) {
        $this->customer->update($this->case['duringReview']);
        $confirmation['token'] = ($this->recover)($confirmation)->assertOk()->assertJsonPath('result.fields.0.conflict', true)->json('result.token');
        $confirmation['explanation'] = 'Address confirmed';
    } else {
        $this->withHeader('X-Revoke', '1');
        ($this->preview)($target)->assertForbidden();
        $this->flushHeaders();
        $this->customer->update($this->case['later']);
        ($this->preview)($target)->assertStatus(409);
        ($this->recover)($confirmation)->assertStatus(409);
        expect($this->customer->fresh()->address)->toBe('14 New Street');
        $this->customer->update(['phone' => $this->case['original']['phone']]);
    }
    ($this->recover)($confirmation + ['address' => 'Injected'])->assertOk()->assertJsonPath('result', null);
    ($this->recover)($confirmation)->assertStatus(409);
    $row = DB::table('filament_approval_rounds')->sole();
    $reversal = collect(($this->timeline)()['entries'])->firstWhere('data.source', 'recovery');
    expect($row->outcome)->toBe('success')
        ->and($row->snapshot)->not->toContain('phone', '05678', 'active', 'code')
        ->and($this->customer->fresh()->address)->toBe('8 River Lane')
        ->and($this->customer->fresh()->phone)->toBe($reviewerApplies ? '05678' : '01234')
        ->and($reversal['data']['group'])->toBe($id)
        ->and($reversal['data']['performedBy']['name'])->toBe($reviewerApplies ? '18' : '17')
        ->and($reversal['data']['requestedBy']['name'] ?? null)->toBe($reviewerApplies ? '17' : null);
})->with([false, true]);

it('refreshes a stale recovery preview and retires recovery rounds when the customer is restored', function (string $mode): void {
    $this->travelTo($this->customer->updated_at);
    Customer::restoring(static function (Customer $customer): void {
        $customer->generation++;
    });
    $this->resource->generationUsing(static fn (Customer $record): int => $record->generation);
    $restore = static function (): void {
        $customer = Customer::sole();
        $customer->delete();
        $customer->restore();
    };

    if ($mode !== 'direct') {
        (require __DIR__ . '/../database/migrations/2026_12_22_000000_create_filament_approval_rounds_table.php')->up();
        $this->resource->actions([$this->resource->getActions()[0]->requiresApproval(
            Approval::make()->appliedByReviewer($mode === 'reviewer')
                ->authorizeRequestUsing(static fn (GenericUser $user): bool => $user->id === 17)
                ->authorizeDecisionUsing(static fn (GenericUser $user): bool => $user->id === 18),
        )]);
    }

    $preview = ($this->preview)()->assertOk()->json('result');
    $restore();
    $fresh = ($this->recover)(['token' => $preview['token'], 'restore' => ['address']])->assertOk()
        ->assertJsonPath('result.fields', $preview['fields'])->json('result.token');
    expect($fresh)->not->toBe($preview['token'])->and(Customer::sole()->address)->toBe('14 New Street');
    $response = ($this->recover)(['token' => $fresh, 'restore' => ['address']])->assertOk();

    if ($mode === 'direct') {
        expect(Customer::sole()->address)->toBe('8 River Lane');

        return;
    }

    $response->assertJsonPath('result.requested', true);
    $id = DB::table('filament_approval_rounds')->sole()->id;
    $this->actingAs(new GenericUser(['id' => 18]));

    if ($mode === 'requester') {
        $this->postJson('/admin/customer', ['component' => 'timeline', 'method' => 'history:decide', 'arguments' => [
            'id' => $id, 'scope' => ($this->timeline)()['props']['scope'], 'decision' => 'approve',
        ]])->assertOk();
        $this->actingAs(new GenericUser(['id' => 17]));
    }

    $target = ['scope' => ($this->timeline)()['props']['scope'], 'approvalId' => $id];
    $token = ($this->preview)($target)->assertOk()->assertJsonPath('result.approval', $mode === 'reviewer' ? 'apply' : 'run')->json('result.token');
    $restore();
    ($this->preview)($target)->assertNotFound();
    ($this->recover)($target + ['token' => $token, 'restore' => ['address']])->assertNotFound();
    expect(array_column(($this->timeline)()['entries'], 'id'))->not->toContain($id)
        ->and(DB::table('filament_approval_rounds')->sole()->outcome)->toBeNull()
        ->and(Customer::sole()->address)->toBe('14 New Street');
})->with(['direct', 'requester', 'reviewer']);

it('requires a fresh confirmation for a conflict and records only the reversal', function (): void {
    $case = $this->case;
    expect(($this->timeline)()['entries'][0]['data']['canRecover'])->toBeTrue();
    $this->customer->update($case['later']);
    $token = ($this->preview)()->assertOk()->assertJsonPath('result.fields', $case['preview'])->json('result.token');
    $this->customer->update($case['duringReview']);
    $next = ($this->recover)(['token' => $token, 'restore' => $case['restore']])->assertOk()->assertJsonPath('result.fields', $case['conflict'])->json('result.token');
    expect($this->customer->fresh()->address)->toBe('25 Park Road');
    ($this->recover)(['token' => $next, 'restore' => $case['restore']])->assertOk()->assertJsonPath('result', null);
    expect($this->customer->fresh()->only(['address', 'phone', 'code']))->toBe($case['result']);
    $entries = ($this->timeline)()['entries'];
    expect($entries)->toHaveCount(4)
        ->and($entries[0]['data'])->toMatchArray(['source' => 'recovery', 'group' => $this->target['id'], 'fields' => $case['history']])
        ->and($entries[0]['data']['performedBy']['name'])->toBe('17')
        ->and($entries[0]['data']['requestedBy'])->toBeNull()
        ->and($entries[3]['id'])->toBe($this->target['id']);
});

it('merges unrelated edits made during review and refuses unretained or unrelated input', function (): void {
    $token = ($this->preview)()->assertOk()->json('result.token');
    ($this->recover)(['restore' => ['address']])->assertStatus(422);
    ($this->recover)(['token' => $token, 'restore' => ['code']])->assertStatus(422);
    ($this->recover)(['token' => $token, 'restore' => ['phone']])->assertStatus(422);
    $this->customer->update($this->case['later']);
    ($this->recover)(['token' => $token, 'restore' => ['address'], 'address' => 'Injected'])->assertOk();
    expect($this->customer->fresh()->only(['address', 'phone', 'code']))->toBe($this->case['result']);
});

it('rechecks current permissions and validation before running the handler', function (): void {
    $input = ['token' => ($this->preview)()->assertOk()->json('result.token'), 'restore' => ['address']];
    ($this->recover)($input, ['X-Hide-Address' => '1'])->assertNotFound();
    ($this->recover)($input, ['X-Hide-History' => '1'])->assertNotFound();
    ($this->recover)($input, ['X-Disabled' => '1'])->assertNotFound();
    ($this->recover)($input, ['X-Deny-Write' => '1'])->assertForbidden();
    ($this->recover)($input, ['X-Short' => '1'])->assertStatus(422);
    $this->tracking->withoutValues(['code', 'address']);
    ($this->recover)($input)->assertNotFound();
    expect($this->customer->fresh()->address)->toBe('14 New Street')
        ->and(DB::table('filament_history')->count())->toBe(1);
});

it('can restore multiple values after the order of tracked fields changes', function (): void {
    $this->customer->update(['address' => '25 Park Road', 'phone' => '05678']);
    $id = ($this->timeline)()['entries'][0]['id'];
    $this->tracking->fields(['phone', 'address']);
    $source = ($this->timeline)();
    $target = ['id' => $id, 'scope' => $source['props']['scope']];
    $token = ($this->preview)($target)->assertOk()->json('result.token');
    ($this->recover)($target + ['token' => $token, 'restore' => ['address', 'phone']])->assertOk();
    expect($this->customer->fresh()->only(['address', 'phone']))->toBe(['address' => '14 New Street', 'phone' => '01234']);
});

it('refuses a reversal that would disable the action', function (): void {
    FilamentHistory::reportChange($this->customer, ['address' => 'Restricted'], ['address' => '14 New Street']);
    $id = ($this->timeline)()['entries'][0]['id'];
    $token = ($this->preview)(['id' => $id])->assertOk()->json('result.token');
    ($this->recover)(['id' => $id, 'token' => $token, 'restore' => ['address']])->assertStatus(422);
    expect($this->customer->fresh()->address)->toBe('14 New Street');
});

it('restores a retained `null` but never infers one from a missing value', function (): void {
    FilamentHistory::reportChange($this->customer, ['address' => null], ['phone' => '01234']);
    $id = ($this->timeline)()['entries'][0]['id'];
    $token = ($this->preview)(['id' => $id])->assertOk()->assertJsonPath('result.fields', [[
        'name' => 'address', 'label' => 'Address', 'previous' => null, 'current' => '14 New Street', 'conflict' => true,
    ]])->json('result.token');

    ($this->recover)(['id' => $id, 'token' => $token, 'restore' => ['address']])->assertOk();
    expect($this->customer->fresh()->address)->toBeNull();
    ($this->preview)(['id' => $id])->assertOk()->assertJsonPath('result.fields', []);
});

it('checks approval policies against the submitted boolean rather than the stored integer', function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_22_000000_create_filament_approval_rounds_table.php')->up();
    $this->tracking->fields(['active']);
    $this->customer->update(['active' => true]);
    $action = $this->resource->getActions()[0];
    $this->resource->actions([$action->requiresApproval(
        Approval::make()
            ->authorizeRequestUsing(static fn (array $data): bool => $data['active'] === false)
            ->authorizeDecisionUsing(static fn (array $data): bool => $data['active'] === false),
    )]);
    $source = ($this->timeline)();
    $target = ['id' => $source['entries'][0]['id'], 'scope' => $source['props']['scope']];
    $token = ($this->preview)($target)->assertOk()->json('result.token');
    ($this->recover)($target + ['token' => $token, 'restore' => ['active']])->assertOk()->assertJsonPath('result.requested', true);
    $this->actingAs(new GenericUser(['id' => 18]));
    $request = ($this->timeline)()['entries'][0]['data'];
    expect($request['canDecide'])->toBeTrue()->and($request['input'][0]['value'])->toBeFalse();
});

it('restores a stored boolean while recording the automatic update timestamp', function (): void {
    $this->tracking->fields(['active'])->withoutValues(['updated_at']);
    $this->customer->update(['active' => true]);
    $source = ($this->timeline)();
    $target = ['id' => $source['entries'][0]['id'], 'scope' => $source['props']['scope']];
    $token = ($this->preview)($target)->assertOk()->json('result.token');
    $this->travel(1)->minute();
    ($this->recover)($target + ['token' => $token, 'restore' => ['active']])->assertOk();
    expect($this->customer->fresh()->active)->toBe(0)
        ->and(($this->timeline)()['entries'][0]['data']['fields'])->toBe([
            ['name' => 'active', 'before' => 1, 'after' => 0],
            ['name' => 'updated_at'],
        ]);
});

it('rolls back the reversal when the history insert fails', function (): void {
    $token = ($this->preview)()->assertOk()->json('result.token');
    DB::statement("create trigger reject_history before insert on filament_history begin select raise(abort, 'History unavailable'); end");
    ($this->recover)(['token' => $token, 'restore' => ['address']])->assertServerError();
    expect($this->customer->fresh()->address)->toBe('14 New Street');
});

it('rolls back both records even when the handler catches the second history error', function (): void {
    $other = Customer::createQuietly(['address' => 'Other']);
    $this->tracking->when(static fn (Customer $record): bool => $record->address !== 'Unreviewed');
    $token = ($this->preview)()->assertOk()->json('result.token');
    ($this->recover)(['token' => $token, 'restore' => ['address']], ['X-Other-Customer' => '1'])->assertStatus(422);
    expect($this->customer->fresh()->address)->toBe('14 New Street')
        ->and($other->fresh()->address)->toBe('Other')
        ->and(DB::table('filament_history')->count())->toBe(1);
});

it('uses the locale of the recovery request for validation after preview', function (): void {
    $input = ['token' => ($this->preview)()->assertOk()->json('result.token'), 'restore' => ['address']];
    Lang::addLines(['components.history.recovery.validation.unavailable' => 'Restauration impossible.'], 'fr', 'filament-schemas');
    app()->setLocale('fr');

    ($this->recover)($input, ['X-Quiet' => '1'])->assertStatus(422)->assertJsonPath('errors.recovery.0', 'Restauration impossible.');
});

it('rolls back a reversal that would stop tracking the record or normalize an unrelated value', function (): void {
    $input = ['token' => ($this->preview)()->assertOk()->json('result.token'), 'restore' => ['address']];
    ($this->recover)($input, ['X-Quiet' => '1'])->assertStatus(422)->assertJsonPath('errors.recovery.0', $this->case['unrestorable']);
    $this->tracking->when(static fn (Customer $record): bool => $record->address === '14 New Street');
    ($this->recover)($input)->assertStatus(422);
    ($this->recover)($input, ['X-Report' => '1'])->assertStatus(422);
    $this->tracking->when(null);
    $this->customer->update(['phone' => '']);
    ($this->recover)($input)->assertStatus(422);
    expect($this->customer->fresh()->only(['address', 'phone']))->toBe(['address' => '14 New Street', 'phone' => ''])
        ->and(DB::table('filament_history')->count())->toBe(2);
});
