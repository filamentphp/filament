<?php

namespace Filament\Tests\TaskActions;

use Filament\Actions\Action;
use Filament\Actions\ActionReceipt;
use Filament\Actions\ActionReceipts;
use Filament\Actions\Approval;
use Filament\Actions\ApprovalConflict;
use Filament\Agents\StaleTaskAction;
use Filament\Agents\TaskAction;
use Filament\Context;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Attribute;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Subject\SubjectScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class Project extends Model
{
    public $timestamps = false;
}

class SyncProject
{
    public array $calls = [];

    public function __invoke(Action $action, Project $record, GenericUser $user, array $data): ?ActionReceipt
    {
        $this->calls[] = [$record->getKey(), $user->getAuthIdentifier(), $data];

        if (config('testing.accept')) {
            return $action->accept();
        }

        if (config('testing.failed')) {
            $action->failure('Not synced.');
        }

        return null;
    }
}

class SyncAll
{
    public function __invoke(): void {}
}

beforeEach(function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    (require __DIR__ . '/../database/migrations/2026_12_22_000000_create_filament_approval_rounds_table.php')->up();
    DB::statement('create table projects (id integer primary key, name text)');
    DB::table('projects')->insert([['id' => 42, 'name' => 'Atlas'], ['id' => 43, 'name' => 'Atlas']]);
    $this->actingAs($this->user = new GenericUser(['id' => 7]));
    $this->app->singleton(SyncProject::class);
    $this->action = Action::make('sync')->retryable()->action(SyncProject::class)
        ->authorize(static fn (): bool => ! config('testing.denied'))
        ->authorizeResultUsing(static fn (): bool => ! config('testing.private'))
        ->schema([TextInput::make('name')->required()->maxLength(10)
            ->submitUsing(static fn (string $state): string => strtoupper($state) . config('testing.suffix'))]);
    $this->projects = Resource::make(Project::class)->attributes([Attribute::make('name')])->recordTitleAttribute('name')
        ->actions([$this->action]);
    $this->page = Page::route('/{record}')->registerOnResource($this->projects, 'show');
    $this->record = Project::findOrFail(42);
    $this->context = app(Context::class)->withSubjectScope(new SubjectScope(Project::class, $this->record));
    $this->prepare = fn (): array => TaskAction::prepare($this->context, $this->page, $this->record, 'sync', ['name' => 'new']);
    $this->check = static function (): void {};
    $this->confirm = fn (array $confirmation): ?string => TaskAction::confirm($this->context, $this->page, $this->record, $confirmation, SyncProject::class, $this->check);
    $this->run = fn (array $confirmation, ?string $approval = null): string => TaskAction::run($this->context, $this->page, $this->record, $confirmation, $approval, static fn (): string => 'task-request', $this->check);
});

it('only offers selected retryable record actions with accessible fields', function (): void {
    $this->projects->actions([
        $this->action,
        (clone $this->action)->key('other'),
        (clone $this->action)->key('ordinary')->retryable(false),
        (clone $this->action)->key('all')->action(SyncAll::class),
        (clone $this->action)->key('hidden')->hidden(),
        (clone $this->action)->key('disabled')->disabled(),
        (clone $this->action)->key('secret')->schema([TextInput::make('name')->password()]),
        (clone $this->action)->key('private')->schema([TextInput::make('name')->hidden()]),
        (clone $this->action)->key('review')->requiresApproval(Approval::make()->appliedByReviewer()->authorizeRequestUsing(static fn (): bool => true)),
        (clone $this->action)->key('unrequestable')->requiresApproval(Approval::make()->appliedByReviewer()),
    ]);
    $names = ['unknown', 'all', 'ordinary', 'sync', 'sync', 'review', 'unrequestable', 'hidden', 'disabled', 'secret', 'private'];
    expect(TaskAction::available($this->context, $this->page, $this->record, $names))->toBe(['sync', 'review'])
        ->and(TaskAction::available($this->context, $this->page, Project::findOrFail(43), $names))->toBe([]);
    config(['testing.denied' => true]);
    expect(TaskAction::available($this->context, $this->page, $this->record, $names))->toBe([]);
});

it('validates before confirmation and only delivers the exact mapped input once', function (): void {
    foreach ([[], ['name' => 'very long name'], ['name' => 'new', 'record' => 43]] as $input) {
        expect(fn (): array => TaskAction::prepare($this->context, $this->page, $this->record, 'sync', $input))->toThrow(ValidationException::class);
    }

    $confirmation = json_decode(json_encode(($this->prepare)(), JSON_THROW_ON_ERROR), true);
    expect($confirmation)->toMatchArray(['action' => 'sync', 'target' => 'Atlas #42', 'input' => ['name' => 'NEW']])
        ->and(($this->confirm)($confirmation))->toBeNull()
        ->and(app(SyncProject::class)->calls)->toBe([])
        ->and(($this->run)($confirmation))->toBe('success')
        ->and(($this->run)($confirmation))->toBe('success')
        ->and(app(SyncProject::class)->calls)->toBe([[42, 7, ['name' => 'NEW']]]);
});

it('rejects a substituted record, requester, input or fresh mapping', function (): void {
    $confirmation = ($this->prepare)();
    $other = Project::findOrFail(43);
    $context = $this->context->withSubjectScope(new SubjectScope(Project::class, $other));
    expect(fn (): ?string => TaskAction::confirm($context, $this->page, $other, $confirmation, SyncProject::class, $this->check))->toThrow(StaleTaskAction::class)
        ->and(fn () => ($this->confirm)([...$confirmation, 'input' => ['name' => 'OTHER']]))->toThrow(StaleTaskAction::class);
    $this->actingAs(new GenericUser(['id' => 8]));
    expect(fn () => ($this->run)($confirmation))->toThrow(StaleTaskAction::class);
    $this->actingAs($this->user);
    config(['testing.suffix' => '!']);
    expect(fn () => ($this->run)($confirmation))->toThrow(StaleTaskAction::class)
        ->and(app(SyncProject::class)->calls)->toBe([]);
});

it('checks record changes both before confirmation and under the write lock without a configured read identifier', function (): void {
    $confirmation = ($this->prepare)();
    DB::table('projects')->where('id', 42)->update(['name' => 'Orion']);
    expect(fn () => ($this->confirm)($confirmation))->toThrow(StaleTaskAction::class)
        ->and(fn () => ($this->run)($confirmation))->toThrow(StaleTaskAction::class)
        ->and(TaskAction::outcome($this->page, 'sync', 'task-request'))->toBe('failure')
        ->and(app(SyncProject::class)->calls)->toBe([]);
});

it('invalidates confirmation when only the resource read identifier changes', function (): void {
    $this->projects->readIdentifierUsing(static fn (): int => config('testing.version', 1));
    $confirmation = ($this->prepare)();
    expect(($this->confirm)($confirmation))->toBeNull();
    config(['testing.version' => 2]);
    expect(fn () => ($this->run)($confirmation))->toThrow(StaleTaskAction::class)
        ->and(app(SyncProject::class)->calls)->toBe([]);
});

it('rechecks access and field validation after claiming a receipt', function (bool $deny): void {
    $this->projects->actions([$this->action->authorizeResultUsing(static function (?array $data) use ($deny): bool {
        if ($data !== null) {
            config([$deny ? 'testing.denied' : 'testing.invalid' => true]);
        }

        return true;
    })->schema([TextInput::make('name')->maxLength(static fn (): int => config('testing.invalid') ? 1 : 10)])]);
    $confirmation = ($this->prepare)();
    expect(fn () => ($this->run)($confirmation))->toThrow($deny ? HttpException::class : StaleTaskAction::class)
        ->and(TaskAction::outcome($this->page, 'sync', 'task-request'))->toBe('failure')
        ->and(app(SyncProject::class)->calls)->toBe([]);
})->with([true, false]);

it('creates an approval only after confirmation and rechecks it on execution', function (): void {
    $this->projects->readIdentifierUsing(static fn (Project $record): string => $record->name)
        ->actions([$this->action->requiresReadIdentifier()->requiresApproval(Approval::make()
            ->authorizeDirectRunUsing(static fn (): bool => true)
            ->requiredWhen(static fn (array $data): bool => $data === ['name' => 'NEW'])
            ->authorizeRequestUsing(static fn (array $data): bool => $data === ['name' => 'NEW'])
            ->authorizeDecisionUsing(static fn (): bool => true))]);
    $confirmation = ($this->prepare)();
    expect(DB::table('filament_approval_rounds')->count())->toBe(0);
    $id = ($this->confirm)($confirmation);
    expect(TaskAction::review($this->page, 'sync', $id))->toBe('pending')
        ->and(fn () => ($this->run)($confirmation, $id))->toThrow(ApprovalConflict::class);
    $this->actingAs(new GenericUser(['id' => 8]));
    $this->projects->getAction('sync')->findApproval($id)->approve();
    $this->actingAs($this->user);
    expect(TaskAction::review($this->page, 'sync', $id))->toBe('approved')
        ->and(fn () => ($this->run)($confirmation))->toThrow(ApprovalConflict::class)
        ->and(($this->run)($confirmation, $id))->toBe('success')
        ->and(app(SyncProject::class)->calls)->toBe([[42, 7, ['name' => 'NEW']]]);
});

it('reports a decision without treating it as permission to run', function (string $decision, string $status): void {
    $this->projects->actions([$this->action->requiresApproval(Approval::make()
        ->authorizeRequestUsing(static fn (): bool => true)->authorizeDecisionUsing(static fn (): bool => true))]);
    $confirmation = ($this->prepare)();
    $id = ($this->confirm)($confirmation);
    $this->actingAs(new GenericUser(['id' => 8]));
    $this->projects->getAction('sync')->findApproval($id)->{$decision}();
    $this->actingAs($this->user);
    expect(TaskAction::review($this->page, 'sync', $id))->toBe($status)
        ->and(fn () => ($this->run)($confirmation, $id))->toThrow(ApprovalConflict::class)
        ->and(app(SyncProject::class)->calls)->toBe([]);
})->with([['reject', 'rejected'], ['requestChanges', 'changesRequested']]);

it('follows accepted work through the guarded receipt without starting another action', function (): void {
    config(['testing.accept' => true]);
    $this->projects->actions([$this->action->schema(null)]);
    $confirmation = TaskAction::prepare($this->context, $this->page, $this->record, 'sync', []);
    expect(fn (): string => TaskAction::outcome($this->page, 'sync', 'task-request'))->toThrow(NotFoundHttpException::class)
        ->and(($this->confirm)($confirmation))->toBeNull()
        ->and(($this->run)($confirmation))->toBe('accepted');
    app(ActionReceipts::class)->complete(DB::table('filament_action_receipts')->sole()->id);
    expect(TaskAction::outcome($this->page, 'sync', 'task-request'))->toBe('success');
    config(['testing.private' => true]);
    expect(fn (): string => TaskAction::outcome($this->page, 'sync', 'task-request'))->toThrow(AuthorizationException::class)
        ->and(app(SyncProject::class)->calls)->toBe([[42, 7, []]]);
});

it('keeps an explicit failure distinct from a successful return', function (): void {
    config(['testing.failed' => true]);
    expect(($this->run)(($this->prepare)()))->toBe('failure')
        ->and(TaskAction::outcome($this->page, 'sync', 'task-request'))->toBe('failure');
});
