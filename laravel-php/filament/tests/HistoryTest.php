<?php

use Filament\Actor;
use Filament\Facades\FilamentHistory;
use Filament\Facades\FilamentRealtime;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\History;
use Filament\History\Change;
use Filament\History\Tracking;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\Resources\Attribute;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Timeline;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Broadcasting\Broadcasters\NullBroadcaster;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class HistoryBrief extends Model
{
    protected $guarded = [];

    public $timestamps = false;
}

class HistoryBriefResource extends Resource
{
    protected ?string $model = HistoryBrief::class;
}

class RestorableBrief extends HistoryBrief
{
    use SoftDeletes;

    protected $table = 'history_briefs';
}

beforeEach(function (): void {
    config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    (require __DIR__ . '/../database/migrations/2026_01_01_000000_create_filament_history_table.php')->up();
    Schema::create('history_briefs', static function (Blueprint $table): void {
        $table->id();
        $table->string('summary')->nullable();
        $table->string('budget')->nullable();
        $table->boolean('published')->default(true);
        $table->integer('views')->default(0);
        $table->softDeletes();
    });
    $this->brief = HistoryBrief::create(['summary' => '', 'budget' => 'secret', 'published' => true]);
    $this->tracking = Tracking::make()->fields(['summary', 'budget'])->withoutValues(['budget'])
        ->when(static fn (HistoryBrief $brief): bool => (bool) $brief->published);
    FilamentHistory::observe(HistoryBrief::class, $this->tracking);
    $this->access = (object) ['budget' => true, 'history' => true];
    $access = $this->access;
    $brief = $this->brief;
    Panel::make('admin')->resources([
        HistoryBriefResource::make()->authorizeRecordUsing(static fn (HistoryBrief $record): bool => (bool) $record->published)->attributes([
            Attribute::make('summary'),
            Attribute::make('budget')->readable(static fn (): bool => $access->budget),
        ]),
    ])->pages([Page::make('brief')->content([
        Timeline::make()->subject(static fn (): HistoryBrief => $brief)->sources([
            History::record(HistoryBriefResource::class)->authorizeUsing(static fn (): Response => $access->history ? Response::allow() : Response::deny()),
        ]),
    ])])->register();
    $this->history = fn (array $arguments = []): array => $this->postJson('/admin/brief', ['component' => 'timeline', 'method' => 'getTimeline', 'arguments' => (object) $arguments])->assertOk()->json('result.sources');
});

it('captures each write before its model changes again, only after the outer commit on the correct connection', function (): void {
    $buyer = new GenericUser(['id' => 28]);
    $this->actingAs($buyer);
    $brief = $this->brief;
    FilamentHistory::observe(HistoryBrief::class, $this->tracking);
    DB::beginTransaction();
    Change::make('import')->requestedBy($buyer, 'buyers')->performedBy(Actor::process('catalog'))->group('batch-7')->reason('New brief')
        ->run(static function () use ($brief): void {
            $brief->update(['summary' => null, 'budget' => 'classified']);
            DB::transaction(static fn () => $brief->update(['summary' => 'Final']));
        });
    DB::beginTransaction();
    $brief->update(['summary' => 'Rejected']);
    DB::rollBack();
    DB::connection('other')->beginTransaction();
    $brief->update(['summary' => 'Published']);
    DB::connection('other')->commit();
    expect(DB::table('filament_history')->count())->toBe(0);
    DB::commit();

    DB::beginTransaction();
    DB::transaction(static fn () => $brief->update(['summary' => 'Cancelled']));
    DB::rollBack();
    $stored = DB::table('filament_history')->pluck('payload');
    expect($stored)->toHaveCount(3)
        ->and($stored->implode(''))->not->toContain('secret', 'classified', 'Rejected', 'Cancelled');
    $entries = ($this->history)()[0]['entries'];
    expect($entries[0]['data']['performedBy'])->toBeNull()
        ->and($entries[0]['data']['requestedBy'])->toBeNull()
        ->and($entries[0]['data']['source'])->toBe('model')
        ->and($entries[1]['data']['group'])->toBe('batch-7')
        ->and($entries[1]['data']['fields'])->toBe([['name' => 'summary', 'before' => null, 'after' => 'Final']])
        ->and($entries[2]['data']['group'])->toBe('batch-7')
        ->and($entries[2]['data']['requestedBy'])->toMatchArray(['kind' => 'user', 'name' => '28', 'guard' => 'buyers'])
        ->and($entries[2]['data']['performedBy'])->toMatchArray(['kind' => 'process', 'name' => 'catalog'])
        ->and($entries[2]['data']['fields'])->toBe([['name' => 'summary', 'before' => '', 'after' => null], ['name' => 'budget']]);
});

it('does not report unrelated dirty attributes on increments or unchanged values on soft deletion', function (): void {
    $this->brief->summary = 'Not saved';
    $this->brief->increment('views');
    FilamentHistory::observe(RestorableBrief::class, Tracking::make()->fields(['summary', 'deleted_at']));
    $record = RestorableBrief::findOrFail($this->brief->id);
    $record->delete();
    $record->restore();

    $changes = DB::table('filament_history')->pluck('payload');
    expect($changes)->toHaveCount(2)
        ->and($changes->implode(''))->toContain('deleted_at')->not->toContain('summary', 'Not saved');
});

it('uses the persisted identity and values for a deletion with unsaved edits', function (): void {
    $other = HistoryBrief::withoutEvents(static fn () => HistoryBrief::create(['summary' => 'Private', 'published' => true]));
    $original = clone $other;
    $other->id = $this->brief->id;
    $other->summary = 'Unsaved';
    $other->delete();

    expect(($this->history)()[0]['entries'])->toBe([])
        ->and(History::entries($original)->value('payload'))->toContain('Private')->not->toContain('Unsaved');
});

it('drops hidden-only changes including attribution and rechecks the fresh record even for a linked entry', function (): void {
    $brief = $this->brief;
    $brief->update(['summary' => 'Public']);
    Change::make('private')->reason('Private reason')->run(static fn () => $brief->update(['budget' => 'secret-2']));
    HistoryBrief::create(['summary' => 'Another record', 'published' => true]);
    $all = ($this->history)()[0];
    expect($all['entries'])->toHaveCount(2);
    $focus = ['focus' => ['source' => 'history', 'id' => $all['entries'][0]['id']]];
    $this->access->budget = false;
    $limited = ($this->history)()[0];
    expect($limited['props']['scope'])->not->toBe($all['props']['scope'])
        ->and($limited['entries'])->toBe([$all['entries'][1]])
        ->and(($this->history)($focus)[0]['entries'])->toBe([]);
    $this->access->history = false;
    expect(($this->history)())->toBe([]);
    $this->access->history = true;
    HistoryBrief::whereKey($brief->id)->update(['published' => false]);
    expect(($this->history)())->toBe([]);
});

it('reports bypass writes explicitly without retaining excluded fields or attributing unrelated writes', function (): void {
    $brief = $this->brief;
    $brief->updateQuietly(['summary' => 'Quiet']);
    HistoryBrief::create(['summary' => 'Draft', 'published' => false]);
    expect(($this->history)()[0]['entries'])->toBe([]);
    Change::make('backfill')->performedBy(Actor::agent('assistant'))->run(static fn () => FilamentHistory::reportChange($brief, ['summary' => ''], ['summary' => 'Quiet']));
    FilamentHistory::reportChange($brief, ['summary' => 'Quiet'], ['summary' => 'Quiet']);
    $entries = ($this->history)()[0]['entries'];
    expect($entries)->toHaveCount(1)
        ->and($entries[0]['data']['performedBy']['kind'])->toBe('agent')
        ->and($entries[0]['data']['fields'][0]['after'])->toBe('Quiet');
    $this->tracking->withoutValues(['summary']);
    expect(($this->history)()[0]['entries'][0]['data']['fields'])->toBe([['name' => 'summary']]);
});

it('pages visible changes without exposing an older hidden entry or accepting a foreign focus', function (): void {
    HistoryBrief::create(['summary' => 'Foreign', 'published' => true]);
    $foreign = (string) DB::table('filament_history')->value('id');

    foreach (range(1, 51) as $number) {
        $this->brief->update(['summary' => (string) $number]);
    }
    DB::table('filament_history')->update(['occurred_at' => '2026-01-01T10:00:00.000000Z']);
    $page = ($this->history)()[0];
    expect($page['entries'])->toHaveCount(50)
        ->and($page['entries'][0]['data']['fields'][0]['after'])->toBe('1');
    $last = ($this->history)(['cursors' => ['history' => $page['nextCursor']]])[0];
    expect($last['entries'])->toHaveCount(1)
        ->and($last['entries'][0]['data']['fields'][0]['after'])->toBe('51')
        ->and($last['nextCursor'])->toBeNull()
        ->and(($this->history)(['focus' => ['source' => 'history', 'id' => $foreign]])[0]['entries'])->toBe([]);
});

it('attributes a panel form save to the signed-in user', function (): void {
    $brief = $this->brief;
    Panel::make('editor')->pages([Page::make('brief')->content([
        Form::make('brief')->subject(static fn (): HistoryBrief => $brief->fresh())
            ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true)
                ->afterSave(static fn () => $brief->fresh()->update(['budget' => 'after save'])))
            ->schema([TextInput::make('summary')]),
    ])])->register();

    $this->actingAs(new GenericUser(['id' => 5]))
        ->postJson('/editor/brief', ['component' => 'brief', 'method' => 'submit', 'state' => ['summary' => 'Edited']])->assertOk();
    $brief->update(['summary' => 'Outside the panel']);

    [$outside, $afterSave, $panel] = ($this->history)()[0]['entries'];
    expect($afterSave['data'])->toMatchArray(['source' => 'model', 'performedBy' => null, 'fields' => [['name' => 'budget']]])
        ->and($panel['data'])->toMatchArray(['source' => 'panel', 'performedBy' => ['kind' => 'user', 'name' => '5', 'guard' => 'web', 'type' => GenericUser::class]])
        ->and($panel['data']['fields'])->toBe([['name' => 'summary', 'before' => '', 'after' => 'Edited']])
        ->and($outside['data'])->toMatchArray(['source' => 'model', 'performedBy' => null]);
});

it('signals a live timeline only after its entry is stored and rechecks the viewer on every join', function (): void {
    $broadcaster = new class extends NullBroadcaster
    {
        public array $entries = [];

        public function broadcast(array $channels, $event, array $payload = []): void
        {
            $this->entries[] = [$channels[0], DB::table('filament_history')->count()];
        }

        public function validAuthenticationResponse($request, $result): array
        {
            return ['auth' => $request->socket_id . ':' . $request->channel_name];
        }
    };
    app()->instance(Broadcaster::class, $broadcaster);
    FilamentRealtime::observe(HistoryBrief::class);
    $brief = $this->brief;
    $access = $this->access;
    Panel::make('live')->resources([HistoryBriefResource::make()->attributes([Attribute::make('summary')])])
        ->pages([Page::make('brief')->content([
            Timeline::make()->subject(static fn (): HistoryBrief => $brief)->sources([
                History::record(HistoryBriefResource::class)->realtime()
                    ->authorizeUsing(static fn (): Response => $access->history ? Response::allow() : Response::deny()),
            ]),
        ])])->register();

    $this->actingAs(new GenericUser(['id' => 1]));
    $subscription = $this->get('/live/brief', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.sources.0.props.realtime');
    $join = ['component' => 'timeline', 'method' => 'history:authorizeRealtime', 'arguments' => ['scope' => $subscription['scope'], 'socketId' => '12.34']];
    $this->postJson('/live/brief', $join)->assertOk()->assertJsonPath('result.auth', '12.34:' . $subscription['channel']);

    DB::transaction(static fn () => $brief->update(['summary' => 'Final']));
    // The model's own signal may arrive first, but the last one follows the stored entry.
    expect(end($broadcaster->entries))->toBe([$subscription['channel'], 1]);
    // A manual report has no model event to signal it.
    $broadcaster->entries = [];
    FilamentHistory::reportChange($brief, ['summary' => 'Final'], ['summary' => 'Imported']);
    expect($broadcaster->entries)->toBe([[$subscription['channel'], 2]]);

    $this->actingAs(new GenericUser(['id' => 2]));
    $this->postJson('/live/brief', $join)->assertNotFound();
    $access->history = false;
    $this->get('/live/brief', ['X-Inertia' => 'true'])->assertOk()->assertJsonMissingPath('props.page.schema.0.props.sources.0');
    $this->postJson('/live/brief', [...$join, 'arguments' => ['scope' => 'any', 'socketId' => '12.34']])->assertNotFound();
});
