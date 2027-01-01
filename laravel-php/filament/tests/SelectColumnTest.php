<?php

namespace SelectColumns;

use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Filament\Page;
use Filament\Panel;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

class Agent extends Model
{
    public $timestamps = false;
}

enum Team: string
{
    case Billing = 'billing';
    case Support = 'support';
}

class Ticket extends Model
{
    public $timestamps = false;

    protected $casts = ['team' => Team::class];

    /** @return BelongsTo<Agent, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }
}

class PrivateTeamTicket extends Ticket
{
    protected $table = 'tickets';

    protected $hidden = ['team'];
}

enum TicketAttribute: string implements HasAttribute
{
    case Status = 'status';
    case Team = 'team';
    case Agent = 'agent';

    public function getAttribute(): Attribute
    {
        return match ($this) {
            self::Status => Attribute::make($this)
                ->label('Ticket status')
                ->options(['open' => 'Open', 'pending' => 'Pending', 'closed' => 'Closed'])
                ->authorizeUpdate(static fn (Ticket $record): Response => $record->locked ? Response::deny('Locked.') : Response::allow()),
            self::Team => Attribute::make($this),
            self::Agent => Attribute::make($this)
                ->dependsOn(self::Team)
                ->options(static fn (callable $get): array => Agent::query()->where('team', $get('team'))->pluck('name', 'id')->all()),
        };
    }
}

beforeEach(function (): void {
    DB::statement('create table agents (id integer primary key, name text, team text, active boolean default true)');
    DB::statement('create table tickets (id integer primary key, subject text, status text, team text, agent text, assignee_id integer, locked boolean default false)');
    DB::table('agents')->insert([
        ['id' => 1, 'name' => 'Ada', 'team' => 'billing', 'active' => true],
        ['id' => 2, 'name' => 'Grace', 'team' => 'billing', 'active' => false],
        ['id' => 3, 'name' => 'Linus', 'team' => 'support', 'active' => true],
    ]);
    DB::table('tickets')->insert([
        ['id' => 7, 'subject' => 'Refund', 'status' => 'open', 'team' => 'billing', 'agent' => '1', 'assignee_id' => 1],
        ['id' => 8, 'subject' => 'Login', 'status' => 'pending', 'team' => 'support', 'agent' => '3', 'assignee_id' => null],
    ]);
    $this->read = ['component' => 'tickets', 'method' => 'getRecords'];
    $this->edit = static fn (string $column, mixed $input, string $key = '7'): array => ['component' => 'tickets', 'method' => 'updateTableColumnState', 'arguments' => ['key' => $key, 'column' => $column, 'input' => $input]];
    $this->search = static fn (string $column, array $arguments, string $key = '7'): array => ['component' => 'tickets', 'method' => 'searchTableColumnOptions', 'arguments' => ['key' => $key, 'column' => $column, 'arguments' => $arguments]];
});

/** @param class-string<Ticket> $model */
function register(array $columns, string $model = Ticket::class): void
{
    $table = Table::make()->key('tickets')->query($model::query())->columns([TextColumn::make('subject'), ...$columns]);
    Panel::make('admin')->pages([Page::make('overview')->content([$table])])->register();
}

it('saves a permitted option and rejects other values', function (): void {
    register([
        SelectColumn::make('status')
            ->options(['open' => 'Open', 'pending' => 'Pending', 'closed' => 'Closed'])
            ->disableOptionWhen(static fn (string $value): bool => $value === 'closed'),
    ]);

    $this->postJson('/admin/overview', $this->read)->assertOk()
        ->assertJsonPath('result.records.0.cells.1.type', 'select-column')
        ->assertJsonPath('result.records.0.cells.1.props.state', 'open')
        ->assertJsonPath('result.records.0.cells.1.props.options.2', ['value' => 'closed', 'label' => 'Closed', 'disabled' => true])
        ->assertJsonPath('result.records.0.cells.1.props.placeholder', 'Select an option');

    $this->postJson('/admin/overview', ($this->edit)('status', 'archived'))->assertUnprocessable();
    $this->postJson('/admin/overview', ($this->edit)('status', 'closed'))->assertUnprocessable();
    expect(Ticket::find(7)->status)->toBe('open');

    $this->postJson('/admin/overview', ($this->edit)('status', 'pending'))->assertOk()
        ->assertJsonPath('result.record.cells.1.props.state', 'pending');
    expect(Ticket::find(7)->status)->toBe('pending');
});

it('loads options once for the column', function (): void {
    $calls = 0;
    $searches = [];
    $labels = [];
    register([
        SelectColumn::make('status')->options(static function () use (&$calls): array {
            $calls++;

            return ['open' => 'Open', 'pending' => 'Pending'];
        }),
        SelectColumn::make('agent')
            ->searchableOptions()
            ->options(static function (?string $search) use (&$searches): array {
                $searches[] = $search;

                return Agent::query()->when($search, static fn ($query) => $query->where('name', 'like', "{$search}%"))->pluck('name', 'id')->all();
            })
            ->getOptionLabelsUsing(static function (array $values) use (&$labels): array {
                $labels[] = $values;

                return Agent::query()->whereKey($values)->pluck('name', 'id')->all();
            }),
    ]);

    $this->postJson('/admin/overview', $this->read)->assertOk()
        ->assertJsonPath('result.records.1.cells.1.props.options.1.value', 'pending')
        ->assertJsonPath('result.records.1.cells.2.props.options.*.label', ['Ada', 'Grace', 'Linus'])
        ->assertJsonPath('result.records.0.cells.2.props.optionLabels', ['1' => 'Ada'])
        ->assertJsonPath('result.records.1.cells.2.props.optionLabels', ['3' => 'Linus']);
    // Every row's chosen label comes from one lookup.
    expect($calls)->toBe(1)->and($searches)->toBe([null])->and($labels)->toBe([['1', '3']]);

    $this->postJson('/admin/overview', ($this->search)('agent', ['search' => 'Li']))->assertOk()
        ->assertJsonPath('result.0.label', 'Linus');
    expect($searches)->toBe([null, 'Li']);
});

it('loads options for each row when they depend on the record', function (): void {
    $calls = 0;
    register([
        SelectColumn::make('status')->options(static fn (Ticket $record): array => [$record->status => "Keep {$record->status}", 'closed' => 'Closed']),
        SelectColumn::make('agent')->options(static fn (?string $state): array => [(string) $state => "Keep agent {$state}"]),
        SelectColumn::make('team')->rememberOptions(false)->options(static function () use (&$calls): array {
            $calls++;

            return ['billing' => 'Billing', 'support' => 'Support'];
        }),
    ]);

    $this->postJson('/admin/overview', $this->read)->assertOk()
        ->assertJsonPath('result.records.0.cells.1.props.options.0.label', 'Keep open')
        ->assertJsonPath('result.records.1.cells.1.props.options.0.label', 'Keep pending')
        ->assertJsonPath('result.records.0.cells.2.props.options.0.label', 'Keep agent 1')
        ->assertJsonPath('result.records.1.cells.2.props.options.0.label', 'Keep agent 3');
    expect($calls)->toBe(2);
});

it('searches and saves relationship options from a cell', function (): void {
    register([
        SelectColumn::make('assignee_id')
            ->optionsRelationship('assignee', 'name')
            ->authorizeOptionUsing(static fn (Agent $record): bool => (bool) $record->active)
            ->searchableOptions(),
    ]);
    Ticket::query()->whereKey(8)->update(['assignee_id' => 3]);
    $queries = 0;
    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        $queries += str_contains($query->sql, '"agents"') ? 1 : 0;
    });

    $this->postJson('/admin/overview', $this->read)->assertOk()
        ->assertJsonPath('result.records.0.cells.1.props.optionLabels', ['1' => 'Ada'])
        ->assertJsonPath('result.records.1.cells.1.props.optionLabels', ['3' => 'Linus'])
        ->assertJsonPath('result.records.0.cells.1.props.searchesServer', true);
    // Both rows' related labels come from one query.
    expect($queries)->toBe(1);

    $this->postJson('/admin/overview', ($this->search)('assignee_id', ['search' => 'a', 'page' => 1]))->assertOk()
        ->assertJsonPath('result.options.*.label', ['Ada']);

    $this->postJson('/admin/overview', ($this->edit)('assignee_id', '2'))->assertUnprocessable();
    $this->postJson('/admin/overview', ($this->edit)('assignee_id', '3'))->assertOk();
    expect(Ticket::find(7)->assignee_id)->toBe(3);
});

it('labels relationship options for each row when authorization reads the row', function (): void {
    register([
        SelectColumn::make('assignee_id')
            ->optionsRelationship('assignee', 'name')
            ->authorizeOptionUsing(static fn (Agent $record, Ticket $ownerRecord): bool => $record->team === $ownerRecord->team->value)
            ->searchableOptions(),
    ]);
    Ticket::query()->whereKey(8)->update(['assignee_id' => 3]);

    $this->postJson('/admin/overview', $this->read)->assertOk()
        ->assertJsonPath('result.records.0.cells.1.props.optionLabels', ['1' => 'Ada'])
        ->assertJsonPath('result.records.1.cells.1.props.optionLabels', ['3' => 'Linus']);
});

it('takes options, dependencies and update access from an attribute', function (): void {
    register([
        SelectColumn::fromAttribute(TicketAttribute::Status),
        SelectColumn::fromAttribute(TicketAttribute::Agent),
    ]);

    $this->postJson('/admin/overview', $this->read)->assertOk()
        ->assertJsonPath('result.columns.1.label', 'Ticket status')
        ->assertJsonPath('result.records.0.cells.2.props.options.*.label', ['Ada', 'Grace'])
        ->assertJsonPath('result.records.1.cells.2.props.options.*.label', ['Linus']);

    $this->postJson('/admin/overview', ($this->edit)('agent', '3'))->assertUnprocessable();
    $this->postJson('/admin/overview', ($this->edit)('agent', '2'))->assertOk();

    Ticket::query()->update(['locked' => true]);
    $this->postJson('/admin/overview', $this->read)->assertOk()->assertJsonPath('result.records.0.cells.1.props.disabled', true);
    $this->postJson('/admin/overview', ($this->edit)('status', 'closed'))->assertForbidden();
});

it('fills a cast or hidden dependency with its form value', function (): void {
    $teams = [];
    register([
        SelectColumn::fromAttribute(TicketAttribute::Agent)->options(static function (callable $get) use (&$teams): array {
            $teams[] = $get('team');

            return [];
        }),
    ], PrivateTeamTicket::class);

    $this->postJson('/admin/overview', $this->read)->assertOk();
    expect($teams)->toBe(['billing', 'support']);
});
