<?php

namespace Filament\Tests\DeleteAction;

use Filament\Actions\ActionFailed;
use Filament\Actions\ActionInterrupted;
use Filament\Actions\DeleteAction;
use Filament\Actions\StaleRecord;
use Filament\Panel;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use LogicException;

class Project extends Model
{
    public $timestamps = false;
}

class Draft extends Project
{
    use SoftDeletes;

    protected $table = 'projects';
}

beforeEach(function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    DB::statement('create table projects (id integer primary key, status text, deleted_at datetime)');
    DB::table('projects')->insert(['id' => 1, 'status' => 'open']);
    $this->projects = Resource::make(Project::class)->actions([DeleteAction::make()]);
});

it('checks a standalone page delete against the current record', function (): void {
    $delete = DeleteAction::make()
        ->record(Project::findOrFail(1))
        ->authorize(static fn (Project $record): bool => $record->status === 'open');
    Panel::make('app')->pages([\Filament\Page::make('overview')->content([$delete])])->register();
    $request = ['component' => 'delete', 'method' => 'action'];

    Project::query()->update(['status' => 'closed']);
    $this->postJson('/app/overview', $request)->assertNotFound();
    expect(Project::count())->toBe(1);

    Project::query()->update(['status' => 'open']);
    $this->postJson('/app/overview', $request)->assertOk();
    expect(Project::count())->toBe(0);
});

it('checks the registered delete policy again before deleting a table row', function (): void {
    $this->projects->authorizeDeleteUsing(static fn (Project $record): bool => $record->status === 'open')
        ->table(Table::make()->columns([TextColumn::make('status')])->recordActions([$this->projects->getAction('delete')]));
    Panel::make('app')->resources([$this->projects])->pages([\Filament\Page::make('overview')->content([$this->projects->getTable()])])->register();
    $read = $this->postJson('/app/overview', ['component' => 'projects', 'method' => 'getRecords'])->assertOk();
    $request = [
        'component' => $read->json('result.records.0.recordActions.0.key'), 'method' => 'action',
        'table' => ['component' => 'projects', 'key' => '1'],
    ];
    Project::query()->update(['status' => 'closed']);
    $this->postJson('/app/overview', $request)->assertNotFound();
    expect(Project::count())->toBe(1);
    Project::query()->update(['status' => 'open']);
    $this->postJson('/app/overview', $request)->assertOk();
    expect(Project::count())->toBe(0);
});

it('refuses a registered delete for the same key on another table connection', function (bool $retryable): void {
    config(['database.connections.archive' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    DB::connection('archive')->statement('create table projects (id integer primary key, status text)');
    Project::on('archive')->insert(['id' => 1, 'status' => 'archived']);

    if ($retryable) {
        (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
        $this->projects->actions([DeleteAction::make()->retryable()->authorizeResultUsing(static fn (): bool => true)]);
    }

    $table = Table::make()->columns([TextColumn::make('status')])
        ->recordActions([$this->projects->getAction('delete')]);
    $this->projects->table($table);
    Panel::make('app')->resources([$this->projects])->pages([\Filament\Page::make('overview')->content([
        $this->projects->getTable(),
        (clone $table)->query(Project::on('archive')),
    ])])->register();
    $request = [
        'component' => 'table.recordActions-31.delete', 'method' => 'action',
        'table' => ['component' => 'table', 'key' => '1'],
        'arguments' => $retryable ? ['requestId' => fake()->uuid()] : (object) [],
    ];
    $this->postJson('/app/overview', $request)->assertNotFound();
    expect(Project::count())->toBe(1)->and(Project::on('archive')->count())->toBe(1);

    if ($retryable) {
        $this->assertDatabaseCount('filament_action_receipts', 0);
        $primary = [
            ...$request, 'component' => 'projects.recordActions-31.delete',
            'table' => ['component' => 'projects', 'key' => '1'],
        ];
        $this->postJson('/app/overview', $primary)->assertOk();
        $this->postJson('/app/overview', [...$primary, 'method' => 'actionResult'])->assertOk();
        $this->postJson('/app/overview', [...$request, 'method' => 'actionResult'])->assertNotFound();
    }
})->with([false, true]);

it('recovers only the authorized receipt for a deleted table row', function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    $authorized = true;
    $this->projects->actions([DeleteAction::make()->retryable()->authorizeResultUsing(static function () use (&$authorized): bool {
        return $authorized;
    })])->table(Table::make()->columns([TextColumn::make('status')])->recordActions([$this->projects->getAction('delete')]));
    Panel::make('app')->resources([$this->projects])->pages([\Filament\Page::make('overview')->content([$this->projects->getTable()])])->register();
    $request = [
        'component' => 'projects.recordActions-31.delete', 'method' => 'actionResult', 'arguments' => ['requestId' => fake()->uuid()],
        'table' => ['component' => 'projects', 'key' => '1'],
    ];
    $this->postJson('/app/overview', [...$request, 'method' => 'action'])->assertOk();
    expect(Project::count())->toBe(0);
    $this->postJson('/app/overview', $request)->assertOk()->assertJsonPath('result.outcome', 'success')->assertJsonPath('result.data', []);
    $this->postJson('/app/overview', [...$request, 'component' => 'projects.recordActions-32.delete', 'table' => ['component' => 'projects', 'key' => '2']])->assertNotFound();
    $authorized = false;
    $this->postJson('/app/overview', $request)->assertForbidden();
});

it('recovers an explicitly authorized receipt without returning deleted data or deleting twice', function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    $requestId = fake()->uuid();
    $authorized = true;
    $calls = 0;
    $delete = $this->projects->actions([
        DeleteAction::make()
            ->retryable()
            ->authorizeResultUsing(static function (?Project $record) use (&$authorized): bool {
                return $record !== null || $authorized;
            })
            ->resultDataUsing(static fn (): array => ['status' => 'open'])
            ->before(static function () use (&$calls): void {
                $calls++;
            }),
    ])->getAction('delete');

    expect($delete->attempt(1, [], $requestId)->outcome)->toBe('success')
        ->and(Project::count())->toBe(0)
        ->and($delete->attempt(1, [], $requestId)->data)->toBe([])
        ->and($calls)->toBe(1);
    $authorized = false;
    expect(static fn () => $delete->result($requestId))->toThrow(AuthorizationException::class);
});

it('replays a deliberate stop before deletion without touching the record', function (string $outcome): void {
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    $this->projects->actions([
        DeleteAction::make()
            ->retryable()
            ->authorizeResultUsing(static fn (): bool => true)
            ->before(static fn (DeleteAction $action) => $action->{$outcome}()),
    ])->pages(['view' => Page::route('/{record}')->headerActions([$this->projects->getAction('delete')])]);
    Panel::make('app')->resources([$this->projects])->register();
    $url = $this->get('/app/projects/1', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $request = ['component' => 'headerActions.delete', 'method' => 'action', 'arguments' => ['requestId' => fake()->uuid()]];
    $this->postJson($url, $request)->assertOk()->assertJsonPath('outcome', $outcome);
    $this->postJson($url, $request)->assertOk()->assertJsonPath('outcome', $outcome);
    expect(Project::count())->toBe(1);
})->with(['halt', 'cancel']);

it('checks a lost page response with the receipt guard after the record is gone', function (string $outcome): void {
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    $authorized = true;
    $calls = [];
    $this->projects->actions([
        DeleteAction::make()
            ->retryable()
            ->authorizeResultUsing(static function (?Project $record) use (&$authorized): bool {
                return $record !== null || $authorized;
            })
            ->before(static function (array $arguments) use (&$calls): void {
                $calls[] = $arguments['source'];
            })
            ->after(static function (DeleteAction $action) use ($outcome): void {
                if ($outcome === 'partialSuccess') {
                    $action->partialSuccess('Deleted without a receipt email.');
                }
            })
            ->resultDataUsing(static fn (bool $result): array => ['deleted' => $result]),
    ])->pages(['view' => Page::route('/{record}')->headerActions([$this->projects->getAction('delete')])]);
    Panel::make('app')->resources([$this->projects])->register();
    $url = $this->get('/app/projects/1', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $request = ['component' => 'headerActions.delete', 'method' => 'actionResult', 'arguments' => ['requestId' => fake()->uuid()]];
    $this->postJson($url, [...$request, 'method' => 'action', 'arguments' => [...$request['arguments'], 'source' => 'header']])->assertOk();
    $this->postJson($url, $request)->assertOk()->assertJsonPath('result.outcome', $outcome)->assertJsonPath('result.data', []);
    $authorized = false;
    $this->postJson($url, $request)->assertForbidden();
    expect($calls)->toBe(['header'])->and(Project::count())->toBe(0);
})->with(['success', 'partialSuccess']);

it('uses the model’s soft delete and fires its events once', function (): void {
    $events = [];
    Draft::deleted(static function (Draft $record) use (&$events): void {
        $events[] = $record->id;
    });
    $delete = Resource::make(Draft::class)->actions([DeleteAction::make()])->getAction('delete');

    expect($delete->run(1))->toBeTrue()
        ->and(Draft::onlyTrashed()->findOrFail(1)->trashed())->toBeTrue()
        ->and(static fn () => $delete->run(1))->toThrow(ModelNotFoundException::class)
        ->and($events)->toBe([1]);
});

it('rejects a delete when access changes after rendering the page', function (): void {
    $this->projects->authorizeDeleteUsing(static fn (Project $record): bool => $record->status === 'open')
        ->pages(['view' => Page::route('/{record}')->headerActions([$this->projects->getAction('delete')])]);
    Panel::make('app')->resources([$this->projects])->register();
    $url = $this->get('/app/projects/1', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    Project::query()->update(['status' => 'closed']);

    $this->postJson($url, ['component' => 'headerActions.delete', 'method' => 'action'])->assertNotFound();
    expect(Project::count())->toBe(1);
});

it('checks the current version, permission and query before any hook', function (): void {
    $delete = $this->projects
        ->readIdentifierUsing(static fn (Project $record): string => $record->status)
        ->authorizeDeleteUsing(static fn (Project $record): bool => $record->status === 'open')
        ->modifyQueryUsing(static fn (Builder $query) => $query->where('status', '!=', 'private'))
        ->getAction('delete')->before(static fn (): never => throw new LogicException);

    Project::query()->update(['status' => 'closed']);
    expect(static fn () => $delete->run(1, readIdentifier: 'open'))->toThrow(StaleRecord::class)
        ->and(static fn () => $delete->run(1))->toThrow(AuthorizationException::class);
    Project::query()->update(['status' => 'private']);
    expect(static fn () => $delete->run(1))->toThrow(ModelNotFoundException::class);
});

it('runs hooks around the replacement and rolls back a false result', function (): void {
    $events = [];
    $delete = $this->projects->getAction('delete')
        ->before(static function (Project $record) use (&$events): void {
            $events[] = $record->status;
        })
        ->using(static function (Project $record, array $data) use (&$events): bool {
            $events[] = $data['reason'];
            $record->delete();

            return false;
        })
        ->after(static function (DeleteAction $action, bool $result) use (&$events): void {
            $events[] = $result;

            if (! $result) {
                $action->failure('Project in use.');
            }
        });

    expect(static fn () => $delete->run(1, ['reason' => 'Duplicate']))->toThrow(ActionFailed::class, 'Project in use.')
        ->and($events)->toBe(['open', 'Duplicate', false])
        ->and(Project::count())->toBe(1)
        ->and($delete->using(null)->run(1))->toBeTrue()
        ->and(Project::count())->toBe(0);
});

it('rolls back a refused page deletion even when the replacement reports its own failure', function (): void {
    $delete = $this->projects->getAction('delete')->using(static function (DeleteAction $action, Project $record): bool {
        $record->delete();
        $action->failure('Project in use.');

        return false;
    });
    $this->projects->pages(['view' => Page::route('/{record}')->headerActions([$delete])]);
    Panel::make('app')->resources([$this->projects])->register();
    $page = $this->get('/app/projects/1', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    $this->postJson($page['methodsUrl'], ['component' => 'headerActions.delete', 'method' => 'action', 'arguments' => (object) []])
        ->assertOk()->assertJsonPath('outcome', 'failure')->assertJsonPath('message', 'Project in use.');
    expect(Project::count())->toBe(1);
});

it('treats a model veto as failure', function (): void {
    Project::deleting(static fn (): bool => false);
    expect(fn () => $this->projects->getAction('delete')->run(1))->toThrow(ActionFailed::class)
        ->and(Project::count())->toBe(1);
});

it('does not claim a rollback when a listener fails after commit', function (): void {
    $delete = $this->projects->getAction('delete')->after(static fn () => DB::afterCommit(static fn (): never => throw new ActionFailed));
    expect(static fn () => $delete->run(1))->toThrow(function (ActionInterrupted $exception): void {
        expect($exception->outcome)->toBe('unknown');
    })->and(Project::count())->toBe(0);
});

it('keeps the page when deleting a different subject and passes the fresh record to hooks', function (): void {
    DB::table('projects')->insert(['id' => 2, 'status' => 'draft']);
    $events = [];
    $delete = $this->projects->getAction('delete')
        ->subject(Project::findOrFail(2))
        ->successNotificationTitle(static fn (Project $record): string => "Deleted project {$record->id}")
        ->before(static function (Project $record) use (&$events): void {
            $events[] = $record->status;
        })
        ->after(static function (Project $record) use (&$events): void {
            $events[] = $record->exists;
        });
    $this->projects->pages(['view' => Page::route('/{record}')->headerActions([$delete])]);
    Panel::make('app')->resources([$this->projects])->register();
    $page = $this->get('/app/projects/1', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    expect($page['headerActions'][0]['props'])->not->toHaveKey('successRedirectUrl')
        ->toHaveKey('successNotificationTitle', 'Deleted project 2');
    Project::whereKey(2)->update(['status' => 'published']);
    $this->postJson($page['methodsUrl'], ['component' => 'headerActions.delete', 'method' => 'action', 'arguments' => (object) []])->assertOk()->assertJsonMissingPath('outcome');
    expect($events)->toBe(['published', false])->and(Project::pluck('id')->all())->toBe([1]);
});

it('reports a blocked delete without leaking the database error', function (): void {
    $case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/delete-action.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('pragma foreign_keys = on');
    DB::statement('create table tasks (project_id integer references projects(id))');
    DB::table('tasks')->insert(['project_id' => 1]);
    $this->projects->pages(['view' => Page::route('/{record}')->headerActions([
        $this->projects->getAction('delete')->successNotificationTitle(null),
    ])]);
    Panel::make('app')->resources([$this->projects])->register();
    $page = $this->get('/app/projects/1', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    expect($page['headerActions'][0]['props'])->not->toHaveKey('successNotificationTitle')
        ->toHaveKey('successRedirectUrl', '/app');
    $this->postJson($page['methodsUrl'], ['component' => 'headerActions.delete', 'method' => 'action', 'arguments' => (object) []])
        ->assertOk()->assertJsonPath('outcome', 'failure')->assertJsonPath('message', $case['failure']);
    expect(Project::count())->toBe(1);
});
