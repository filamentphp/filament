<?php

namespace Bulk;

use Filament\Actions\Action;
use Filament\Actions\ActionFailed;
use Filament\Resources\Attribute;
use Filament\Resources\Filters\TextFilter;
use Filament\Resources\InvalidSelection;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LogicException;
use RuntimeException;

class Project extends Model
{
    public $timestamps = false;
}

class ArchiveProject
{
    public function __invoke(Project $project, array $data): void
    {
        if ($project->id === 4) {
            throw new AuthorizationException;
        }

        abort_if($project->id === 2, 403);

        $project->status = $data['status'];
        $project->saveOrFail();

        if ($project->id === 9) {
            DB::afterCommit(static fn () => throw new ActionFailed);
        }

        if ($project->id === 5) {
            throw new ActionFailed;
        }

        if ($project->id === 7) {
            throw new RuntimeException('Lost the response from the archive service.');
        }
    }
}

beforeEach(function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/bulk-actions.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table projects (id integer primary key, status varchar(20), version integer default 1)');

    foreach (['open', 'closed'] as $status) {
        foreach ($this->case[$status] as $key) {
            DB::table('projects')->insert(['id' => $key, 'status' => $status]);
        }
    }

    $this->projects = Resource::make(Project::class)
        ->attributes([Attribute::make('status')])
        ->list(RecordList::make()->filters([TextFilter::make('status')])->paginated([$this->case['pageSize']]))
        ->actions([Action::make('archive')->action(ArchiveProject::class)]);
    $this->filters = ['status' => 'open'];
    $this->data = ['status' => 'archived'];
});

it('does not run a replacement handler on a copy of a registered action', function (): void {
    $replacement = new class
    {
        public function __invoke(Project $record): void
        {
            $record->delete();
        }
    };
    $selection = $this->projects->selectRecords([1]);
    $action = $this->projects->getAction('archive')->action($replacement::class);

    expect(fn () => $action->runBulk($selection))->toThrow(LogicException::class, 'registered record handler')
        ->and(Project::find(1))->not->toBeNull();
});

it('selects specific records from different pages only once', function (): void {
    $selection = $this->projects->selectRecords([...range(100, 400), ...$this->case['include']], filters: $this->filters);
    $action = $this->projects->getAction('archive');

    expect($action->runBulk($selection, $this->data))->toBe($this->case['included'])
        ->and($action->runBulk($this->projects->selectRecords([])))->toBe([]);
});

it('keeps the original matches, rolls back unsuccessful writes and stops on uncertainty', function (): void {
    $selection = $this->projects->selectAllRecords(filters: $this->filters, except: $this->case['except']);
    Project::whereKey(3)->update(['status' => 'closed']);
    Project::whereKey(9)->update(['status' => 'open']);

    $results = $this->projects->getAction('archive')->runBulk($selection, $this->data, continueUsing: static fn (array $result): bool => $result['status'] !== 'unknown');

    expect($results)->toBe($this->case['mixed'])
        ->and(Project::where('status', 'archived')->orderBy('id')->pluck('id')->all())->toBe($this->case['committed']);
});

it('stops after a known failure by default', function (): void {
    $selection = $this->projects->selectRecords([4, 5, 6]);
    $results = $this->projects->getAction('archive')->runBulk($selection, $this->data);

    expect(array_column($results, 'status'))->toBe(['rejected', 'failed', 'unattempted']);
});

it('reports a lost confirmation after commit as unknown even for a known exception type', function (): void {
    $selection = $this->projects->selectRecords([9]);

    expect($this->projects->getAction('archive')->runBulk($selection, $this->data))
        ->toBe([['key' => '9', 'status' => 'unknown']])
        ->and(Project::findOrFail(9)->status)->toBe('archived');
});

it('respects a named list and a policy denial even when the resource callback allows access', function (): void {
    $this->projects->lists([
        'recent' => RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('id', '>', 2)),
    ])->authorizeRecordUsing(static fn (): bool => true);
    $selection = $this->projects->selectRecords([1, 3, 6], list: 'recent', filters: $this->filters);

    $policy = new class
    {
        public function view(GenericUser $user, Project $record): bool
        {
            return $record->id !== 3;
        }
    };
    Gate::policy(Project::class, $policy::class);

    expect($this->projects->getAction('archive')->runBulk($selection, $this->data))->toBe([
        ['key' => '3', 'status' => 'rejected'],
        ['key' => '6', 'status' => 'completed'],
    ]);
});

it('rechecks the original filter input and continues after an HTTP denial', function (): void {
    $filter = new class('status') extends TextFilter
    {
        public function resolveValue(mixed $value): ?string
        {
            return $value === 'active' ? 'open' : null;
        }
    };
    $this->projects->list(RecordList::make()->filters([$filter]));
    $selection = $this->projects->selectRecords([2, 3], filters: ['status' => 'active']);

    expect($this->projects->getAction('archive')->runBulk($selection, $this->data))->toBe([
        ['key' => '2', 'status' => 'rejected'],
        ['key' => '3', 'status' => 'completed'],
    ]);
});

it('rejects a filter remapped to a different column before or during a run', function (): void {
    $column = 'status';
    $this->projects->attributes([Attribute::make('status'), Attribute::make('version')])
        ->list(RecordList::make()->filters(static function () use (&$column): array {
            return [TextFilter::make('state')->attribute($column)];
        }));
    Project::whereKey([1, 2, 3])->update(['status' => '1']);
    $selection = $this->projects->selectAllRecords(filters: ['state' => '1']);
    $action = $this->projects->getAction('archive');
    $results = $action->runBulk($selection, $this->data, continueUsing: static function () use (&$column): bool {
        $column = 'version';

        return true;
    });

    expect(array_column($results, 'status'))->toBe(['completed', 'rejected', 'rejected'])
        ->and(fn () => $action->runBulk($selection, $this->data))->toThrow(InvalidSelection::class)
        ->and(Project::where('status', 'archived')->pluck('id')->all())->toBe([1]);
});

it('does not report uncommitted work as complete inside an outer transaction', function (): void {
    $selection = $this->projects->selectRecords([1]);

    expect(fn () => DB::transaction(fn () => $this->projects->getAction('archive')->runBulk($selection, $this->data)))
        ->toThrow(LogicException::class, 'Run bulk actions outside a transaction');
});

it('rejects a changed caller, resource or filter scope before writing', function (): void {
    $selection = $this->projects->selectAllRecords(filters: $this->filters);
    $action = $this->projects->getAction('archive');

    expect(fn () => $action->runBulk($selection, $this->data, filters: []))->toThrow(InvalidSelection::class)
        ->and(fn () => (clone $this->projects)->getAction('archive')->runBulk($selection, $this->data))->toThrow(InvalidSelection::class);

    $this->actingAs(new GenericUser(['id' => 2]));
    expect(fn () => $action->runBulk($selection, $this->data))->toThrow(InvalidSelection::class)
        ->and(Project::where('status', 'archived')->count())->toBe(0);
});

it('rechecks stale, deleted and denied records without adding newly permitted records', function (): void {
    $this->projects->readIdentifierUsing(static fn (Project $record): int => $record->version)
        ->authorizeRecordUsing(static fn (Project $record): bool => $record->id !== 8)
        ->actions([Action::make('archive')->requiresReadIdentifier()->action(ArchiveProject::class)]);
    $selection = $this->projects->selectRecords([1, 2, 3, 6, 8]);
    Project::whereKey(1)->update(['version' => 2]);
    Project::whereKey(2)->delete();
    $this->projects->authorizeRecordUsing(static fn (Project $record): bool => $record->id !== 3);

    $results = $this->projects->getAction('archive')->runBulk($selection, $this->data);

    expect(array_column($results, 'status'))->toBe(['rejected', 'rejected', 'rejected', 'completed'])
        ->and(Project::where('status', 'archived')->pluck('id')->all())->toBe([6]);
});
