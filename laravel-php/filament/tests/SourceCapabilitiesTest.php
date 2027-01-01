<?php

namespace Filament\Tests\SourceCapabilities;

use Closure;
use Filament\Resources\Api;
use Filament\Resources\Attribute;
use Filament\Resources\DataRequest;
use Filament\Resources\DataSource;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Filters\TextFilter;
use Filament\Resources\Filters\TrashedFilter;
use Filament\Resources\InvalidSelection;
use Filament\Resources\ListSelection;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Tables\Columns\Summarizers\Count;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Grouping\Group;
use Illuminate\Auth\GenericUser;
use LogicException;
use RuntimeException;

/** @return array<string, Attribute> */
function attributes(): array
{
    return [
        'number' => Attribute::make('number')->sortable()->searchable(),
        'status' => Attribute::make('status'),
        'amount' => Attribute::make('amount')->sortable(),
    ];
}

function invoices(RecordList $source): Resource
{
    return Resource::fromSource(DataSource::make('invoices')->list($source)
        ->records(static fn (): never => throw new RuntimeException('An invalid selection reached the source.')))
        ->attributes(array_values(attributes()));
}

function configurationError(LogicException $exception): void
{
    expect($exception)->not->toBeInstanceOf(InvalidSelection::class);
}

it('inherits source capabilities and narrows them without changing the source', function (): void {
    $source = RecordList::make()
        ->filters([SelectFilter::make('status')->options(['paid' => 'Paid', 'open' => 'Open']), Filter::make('late')])
        ->sort('priority')->sorts(['priority', 'amount', 'number'])
        ->searchable(['number', 'status'])->individuallySearchable(['status', 'number'])
        ->groups([Group::make('state')->column('status')->label('Payment'), 'number'])
        ->paginated([2, 5, 10])->paginationMode(PaginationMode::Simple);
    $resource = RecordList::make()->sorts(['priority', 'amount'])->groups(['state'])->paginated([2, 5])->forSource($source);
    $named = RecordList::make()->defaultGroup('state', 'desc')->searchable(['number'])->forSource($resource);
    $api = $named->narrowedBy(static fn (RecordList $list): RecordList => $list
        ->filters(static fn (array $filters): array => [$filters[0]->options(['paid' => 'Paid'])])
        ->sorts(['priority'])->defaultSort('priority', 'desc')
        ->individuallySearchable(['status'])->paginated([5]));

    $selection = $api->select(attributes(), ['status' => 'paid'], null, 'asc', 1, null, describe: true, search: 'A', columnSearches: ['status' => 'Paid']);

    expect($selection->sorts)->toBe(['priority'])
        ->and($selection->sort)->toBe('priority')->and($selection->direction)->toBe('desc')
        ->and($selection->values)->toBe(['status' => 'paid'])
        ->and($selection->search->global)->toBe(['number'])->and($selection->search->individual)->toBe(['status' => ['status']])
        ->and(array_keys($selection->groups))->toBe(['state'])
        ->and($selection->grouping->getColumn())->toBe('status')->and($selection->grouping->getLabel())->toBe('Payment')
        ->and($selection->groupingDirection)->toBe('desc')
        ->and($selection->paginationMode)->toBe(PaginationMode::Simple)->and($selection->pageOptions)->toBe([5])->and($selection->perPage)->toBe(5);

    $other = RecordList::make()->forSource($source)->select(attributes(), ['status' => 'open', 'late' => true], 'number', 'asc', 1, 10, grouping: 'number');
    expect($other->values)->toBe(['status' => 'open', 'late' => true])->and($other->sort)->toBe('number')->and($other->grouping->getId())->toBe('number');
});

it('preserves a fixed grouping and requires resetting an excluded default', function (): void {
    $source = RecordList::make()->defaultGroup(Group::make('state')->column('status'), 'desc')->defaultSort('number');
    $list = RecordList::make()->forSource($source);
    $selection = $list->select(attributes(), [], null, 'asc', 1, null);

    expect($selection->fixedGrouping)->toBeTrue()->and($selection->grouping->getColumn())->toBe('status')
        ->and($selection->groupingDirection)->toBe('desc')->and($selection->sort)->toBe('number');

    $list->groups([]);
    expect(static fn (): ListSelection => $list->select(attributes(), [], null, 'asc', 1, null))->toThrow(configurationError(...));
    $list->defaultGroup(null)->sorts([]);
    expect(static fn (): ListSelection => $list->select(attributes(), [], 'number', 'asc', 1, null))->toThrow(configurationError(...));
    $selection = $list->defaultSort(null)->select(attributes(), [], null, 'asc', 1, null);
    expect($selection->groups)->toBe([])->and($selection->sort)->toBeNull();
});

it('resolves inherited callbacks once per selection for the current caller', function (): void {
    $calls = ['groups' => 0, 'filters' => 0, 'options' => 0, 'sizes' => 0, 'mode' => 0];
    $source = RecordList::make()
        ->groups(static function (GenericUser $user) use (&$calls): array {
            $calls['groups']++;

            return [$user->group];
        })
        ->filters(static function () use (&$calls): array {
            $calls['filters']++;

            return [SelectFilter::make('status')->options(static function (GenericUser $user) use (&$calls): array {
                $calls['options']++;

                return [$user->status => 'Status'];
            })];
        })
        ->paginationMode(static function (GenericUser $user) use (&$calls): PaginationMode {
            $calls['mode']++;

            return $user->mode;
        })
        ->paginated(static function (GenericUser $user) use (&$calls): array {
            $calls['sizes']++;

            return [1, $user->size];
        });
    $list = RecordList::make()->forSource($source)->narrowedBy(static fn (RecordList $list): RecordList => $list
        ->filters(static fn (array $filters): array => $filters)
        ->groups(static fn (array $groups): array => $groups)
        ->paginationMode(static fn (): null => null)
        ->paginated(static fn (GenericUser $user): array => [$user->size]));

    expect(array_sum($calls))->toBe(0);

    foreach ([[1, 'number', 'paid', 5, PaginationMode::Simple], [2, 'status', 'open', 2, PaginationMode::Default]] as [$id, $group, $status, $size, $mode]) {
        $this->actingAs(new GenericUser(compact('id', 'group', 'status', 'size', 'mode')));
        $selection = $list->select(attributes(), ['status' => $status], null, 'asc', 1, null, describe: true, fromApi: true);

        expect($selection->values)->toBe(['status' => $status])->and($selection->pageOptions)->toBe([$size])
            ->and($selection->paginationMode)->toBe($mode)->and(array_keys($selection->groups))->toBe([$group])
            ->and($selection->search->global)->toBe(['number'])->and($selection->sorts)->toBe(['number', 'amount'])
            ->and($calls)->toBe(array_fill_keys(array_keys($calls), $id));
    }
});

it('rejects an unsupported list setting rather than silently removing it', function (Closure $configure): void {
    $source = RecordList::make()->filters([SelectFilter::make('status')->options(['paid' => 'Paid'])])
        ->sort('priority')->sorts(['priority', 'number'])->groups(['status'])->individuallySearchable(['number'])
        ->paginated([2, 5]);

    expect(static fn () => invoices($source)->list($configure(RecordList::make()))->paginate())->toThrow(configurationError(...));
})->with([
    'filter name' => [static fn (RecordList $list): RecordList => $list->filters([Filter::make('late')])],
    'filter target' => [static fn (RecordList $list): RecordList => $list->filters([SelectFilter::make('status')->attribute('number')])],
    'filter kind' => [static fn (RecordList $list): RecordList => $list->filters([TextFilter::make('status')])],
    'filter options' => [static fn (RecordList $list): RecordList => $list->filters([SelectFilter::make('status')->options(['open' => 'Open'])])],
    'excluded search target' => [static fn (RecordList $list): RecordList => $list->only(['status'])->searchable(['number'])],
    'sort' => [static fn (RecordList $list): RecordList => $list->sorts(['number', 'amount'])],
    'named sort' => [static fn (RecordList $list): RecordList => $list->sort('late')],
    'default sort' => [static fn (RecordList $list): RecordList => $list->defaultSort('amount')],
    'attribute search' => [static fn (RecordList $list): RecordList => $list->searchable(['status'])],
    'individual search' => [static fn (RecordList $list): RecordList => $list->individuallySearchable(['status'])],
    'group' => [static fn (RecordList $list): RecordList => $list->groups(['number'])],
    'group column' => [static fn (RecordList $list): RecordList => $list->groups([Group::make('status')->column('number')])],
    'default group' => [static fn (RecordList $list): RecordList => $list->defaultGroup('number')],
    'mode' => [static fn (RecordList $list): RecordList => $list->paginationMode(PaginationMode::Simple)],
    'size' => [static fn (RecordList $list): RecordList => $list->paginated([2, 10])],
    'size getter' => [static fn () => new class extends RecordList
    {
        public function getPaginationPageOptions(): array
        {
            return [2, 10];
        }
    }],
    'default size' => [static fn (RecordList $list): RecordList => $list->defaultPaginationPageOption(10)],
    'summary' => [static fn (RecordList $list): RecordList => $list->summarize('amount', Sum::make())],
]);

it('rejects incompatible source declarations without running Eloquent callbacks', function (Closure $configure): void {
    $query = static fn (): never => throw new RuntimeException('A model query ran.');
    $source = $configure(RecordList::make(), $query);

    expect(static fn () => invoices($source)->paginate())->toThrow(configurationError(...));
})->with([
    'query' => [static fn (RecordList $list, Closure $query): RecordList => $list->modifyQueryUsing($query)],
    'sort' => [static fn (RecordList $list, Closure $query): RecordList => $list->sort('priority', $query)],
    'unsupported attribute sort' => [static fn (RecordList $list): RecordList => $list->sorts(['status'])],
    'search' => [static fn (RecordList $list, Closure $query): RecordList => $list->searchUsing($query)],
    'filter' => [static fn (RecordList $list, Closure $query): RecordList => $list->filters([Filter::make('late')->query($query)])],
    'unknown attribute' => [static fn (RecordList $list): RecordList => $list->filters([TextFilter::make('missing')])],
    'trashed' => [static fn (RecordList $list): RecordList => $list->filters([TrashedFilter::make()])],
    'group order' => [static fn (RecordList $list, Closure $query): RecordList => $list->groups([Group::make('number')->orderQueryUsing($query)])],
    'cursor grouping' => [static fn (RecordList $list): RecordList => $list->groups(['number'])->paginationMode(PaginationMode::Cursor)],
    'cursor named sort' => [static fn (RecordList $list): RecordList => $list->sort('priority')->paginationMode(PaginationMode::Cursor)],
    'custom summary' => [static fn (RecordList $list, Closure $query): RecordList => $list->summarize('amount', Summarizer::make()->using($query))],
]);

it('rejects summaries on standalone sources and summary requests on source resources', function (): void {
    $standalone = DataSource::make()->list(RecordList::make()->summarize('amount', Count::make()))
        ->records(static fn (): never => throw new RuntimeException('A summarized source was read.'));
    $resource = invoices(RecordList::make());

    expect(static fn (): array => $standalone->read(new DataRequest))->toThrow(LogicException::class, 'A data source does not support summaries.')
        ->and(static fn () => $resource->summarize('amount_count'))->toThrow(LogicException::class, 'A data source does not support summaries.')
        ->and(static fn (): array => $resource->paginateForApi(Api::make(), summaries: ['page' => ['amount_count']]))->toThrow(InvalidSelection::class);
});

it('keeps configuration errors distinct from invalid browser and API inputs after narrowing', function (): void {
    $source = RecordList::make()->sort('priority')->groups(['status'])->filters([Filter::make('late')])->individuallySearchable(['number']);
    $resource = invoices($source)->list(RecordList::make()->only(['number', 'status'])->sorts(['number'])->searchable([])->individuallySearchable([])->filters([])->groups([])->paginated([5]))
        ->lists(['restricted' => RecordList::make()->sorts([])]);

    foreach ([
        static fn (RecordList $list): RecordList => $list->only(['amount']),
        static fn (RecordList $list): RecordList => $list->sorts(['number', 'priority']),
        static fn (RecordList $list): RecordList => $list->searchable(['number']),
        static fn (RecordList $list): RecordList => $list->individuallySearchable(['number']),
        static fn (RecordList $list): RecordList => $list->filters([Filter::make('late')]),
        static fn (RecordList $list): RecordList => $list->groups(['status']),
        static fn (RecordList $list): RecordList => $list->paginated([5, 10]),
    ] as $modify) {
        expect(static fn (): array => $resource->paginateForApi(Api::make()->defaultList($modify)))->toThrow(configurationError(...));
    }

    foreach ([['sort' => 'number'], ['search' => 'A'], ['columnSearches' => ['number' => 'A']], ['filters' => ['late' => true]], ['grouping' => 'status'], ['perPage' => 10]] as $input) {
        expect(static fn () => $resource->paginate('restricted', ...$input))->toThrow(InvalidSelection::class);
    }
});
