<?php

namespace ResourceWrites;

use Filament\Actions\ActionFailed;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Filament\Forms\Components\TextInput;
use Filament\Http\JsonApi;
use Filament\Panel;
use Filament\Resources\Api;
use Filament\Resources\Resource;
use Filament\Schema;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

class Project extends Model
{
    public $timestamps = false;
}

enum ProjectAttribute: string implements HasAttribute
{
    case Name = 'name';
    case Status = 'status';
    case Budget = 'budget';

    public function getAttribute(): Attribute
    {
        return match ($this) {
            self::Name => Attribute::make($this)->rules(['required', 'string']),
            self::Status => Attribute::make($this)->options(['open' => 'Open', 'closed' => 'Closed']),
            self::Budget => Attribute::make($this)->authorizeUpdate(Response::deny()),
        };
    }
}

beforeEach(function (): void {
    DB::statement('create table projects (id integer primary key, name text, status text, budget integer)');
    $this->projects = Resource::make(Project::class)->attributes(ProjectAttribute::class)
        ->form(Schema::make()->components([TextInput::make('budget')->required()]))
        ->readIdentifierUsing(static fn (Project $record): string => $record->name)
        ->authorizeEditUsing(static fn (GenericUser $user): bool => $user->canEdit)
        ->actions([
            CreateAction::make()->mutateDataUsing(static fn (array $data): array => [...$data, 'budget' => 13]),
            EditAction::make()->requiresReadIdentifier()
                ->mutateDataUsing(static fn (array $data): array => isset($data['name']) ? ['name' => trim($data['name'])] : $data)
                ->before(static function (array $data): void {
                    if (($data['name'] ?? null) === 'Reserved') {
                        throw new ActionFailed('Reserved name.');
                    }
                }),
            DeleteAction::make(),
        ]);
});

it('runs JSON:API writes through the registered actions using attribute access and rules', function (): void {
    $this->projects->api(static fn (Api $api) => $api->create()->update()->updateOnly([ProjectAttribute::Name, 'budget'])->delete()->recordOnly(['name']));
    $panel = Panel::make('staff')->resources([$this->projects])->pages([]);
    $panel->register();
    $actions = $panel->inspect()->toArray()['resources']['projects']['actions'];
    expect($actions['edit']['api']['route'])->toBe('PATCH /api/staff/projects/{key}')
        ->and($actions['edit']['api']['input']['state'])->toBe('dynamic');
    $this->post('/api/staff/projects')->assertUnauthorized();
    $saved = $original = $current = null;

    foreach (json_decode(file_get_contents(__DIR__ . '/../../../conformance/api-writes.json'), true, flags: JSON_THROW_ON_ERROR) as $case) {
        $this->actingAs(new GenericUser(['id' => 1, 'canEdit' => ! ($case['denied'] ?? false)]));
        $method = $case['method'];
        $document = [];

        if ($method !== 'DELETE') {
            $document['data'] = ['type' => 'projects', 'attributes' => (object) $case['attributes']];

            if ($method === 'PATCH') {
                $document['data']['id'] = '1';
            }
        }

        if (isset($case['identifier'])) {
            $document['meta']['readIdentifier'] = $case['identifier'] === 'original' ? $original : $current;
        }

        $response = $this->call($method, '/api/staff/projects' . ($method === 'POST' ? '' : '/1'), server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: $document === [] ? '' : json_encode($document));
        $response->assertStatus($case['status'])->assertJsonPath('meta.outcome', $case['status'] < 300 ? 'success' : 'rejected');

        if (isset($case['pointer'])) {
            $response->assertJsonPath('errors.0.source.pointer', $case['pointer']);
        }

        if (isset($case['general'])) {
            $response->assertJsonPath('errors.0.detail', 'Reserved name.')->assertJsonMissingPath('errors.0.source');
        }

        if (isset($case['saved'])) {
            $saved = $case['saved'];
            $response->assertJsonPath('data.id', '1')->assertJsonPath('data.attributes', ['name' => $saved]);
            $current = $response->json('data.meta.readIdentifier');
            $original ??= $current;
        } elseif ($method === 'DELETE') {
            $saved = null;
        }

        expect(Project::all()->map->getAttributes()->all())->toBe($saved === null ? [] : [['id' => 1, 'name' => $saved, 'status' => 'open', 'budget' => 13]]);
    }
});

it('only publishes the selected writes and restricts create independently of reads', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->projects->actions([CreateAction::make()->authorizeResultUsing(static fn (): bool => true)->retryable(false)]);
    $this->projects->api(static fn (Api $api) => $api->create()->createOnly(['name'])->delete()->delete(false));
    $panel = Panel::make('staff')->resources([$this->projects])->pages([]);
    $panel->register();
    expect($panel->inspect()->toArray()['resources']['projects']['actions']['create']['api']['results']['route'])
        ->toBe('GET /api/staff/projects/actions/create/results/{requestId}');
    $this->patch('/api/staff/projects/1')->assertMethodNotAllowed();
    $this->delete('/api/staff/projects/1')->assertMethodNotAllowed();
    $this->app->setLocale('ar');
    $this->call('POST', '/api/staff/projects', server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: '{"data":{"type":"projects","attributes":{"name":"Atlas","status":"open"}}}')
        ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/data/attributes/status')
        ->assertJsonPath('errors.0.detail', __('filament-actions::action.validation.unexpected_input'));
    expect(Project::count())->toBe(0);
});

it('keeps the form action and the attribute endpoint independent on the same edit action', function (): void {
    $this->actingAs(new GenericUser(['id' => 1, 'canEdit' => true]));
    Project::forceCreate(['name' => 'Atlas']);
    $this->projects->actions([EditAction::make()->schema([TextInput::make('name')->required()])->api()])
        ->api(static fn (Api $api) => $api->update()->updateOnly(['status']));
    Panel::make('staff')->resources([$this->projects])->pages([])->register();
    $headers = ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE];
    $this->call('POST', '/api/staff/projects/1/actions/edit', server: $headers, content: '{"meta":{"input":{"status":"open"}}}')->assertUnprocessable();
    $this->call('POST', '/api/staff/projects/1/actions/edit', server: $headers, content: '{"meta":{"input":{"name":"Spring"}}}')->assertOk();
    $this->call('PATCH', '/api/staff/projects/1', server: $headers, content: '{"data":{"type":"projects","id":"1","attributes":{"name":"Rejected"}}}')->assertUnprocessable();
    $this->call('PATCH', '/api/staff/projects/1', server: $headers, content: '{"data":{"type":"projects","id":"1","attributes":{"status":"open"}}}')
        ->assertOk()->assertJsonPath('data.attributes.name', 'Spring')->assertJsonPath('data.attributes.status', 'open');
});

it('applies the edit action\'s own `authorize()` to API updates', function (): void {
    $this->actingAs(new GenericUser(['id' => 1, 'canEdit' => true]));
    Project::forceCreate(['name' => 'Atlas']);
    $this->projects->actions([EditAction::make()->authorize(false)])->api(static fn (Api $api) => $api->update());
    Panel::make('staff')->resources([$this->projects])->pages([])->register();

    $this->call('PATCH', '/api/staff/projects/1', server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: '{"data":{"type":"projects","id":"1","attributes":{"name":"Spring"}}}')
        ->assertForbidden();
    expect(Project::sole()->name)->toBe('Atlas');
});

it('returns the saved attributes even when a read replica is behind', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->projects->api(static fn (Api $api) => $api->create());
    Panel::make('staff')->resources([$this->projects])->pages([])->register();
    $replica = new PDO('sqlite::memory:');
    $replica->exec('create table projects (id integer primary key, name text, status text, budget integer)');
    DB::connection()->setReadPdo($replica);

    $this->call('POST', '/api/staff/projects', server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: '{"data":{"type":"projects","attributes":{"name":"Atlas"}}}')
        ->assertCreated()->assertJsonPath('data.attributes.name', 'Atlas');
});

it('checks the receipt instead of repeating a create after an uncertain outcome', function (): void {
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
    $this->actingAs(new GenericUser(['id' => 1]));
    $attempts = 0;
    $this->projects->actions([
        CreateAction::make()->retryable()->authorizeResultUsing(static fn (): bool => true)
            ->before(static function (array $data): void {
                if ($data['name'] === 'Before') {
                    throw new RuntimeException('Provider unavailable');
                }
            })
            ->using(static function (array $data) use (&$attempts): Project {
                $attempts++;

                if ($data['name'] === 'Lost') {
                    throw new RuntimeException('Connection lost');
                }

                return Project::forceCreate($data);
            })
            ->after(static function (CreateAction $action, Project $record): void {
                if ($record->name === 'Partial') {
                    $action->partialSuccess('The provider already received the request.');
                }

                if ($record->name === 'Audit') {
                    DB::table('missing_audit_log')->insert(['project_id' => $record->getKey()]);
                }
            }),
    ])->api(static fn (Api $api) => $api->create());
    Panel::make('staff')->resources([$this->projects])->pages([])->register();
    $create = fn (string $id, string $name) => $this->call('POST', '/api/staff/projects', server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: json_encode([
        'data' => ['type' => 'projects', 'attributes' => ['name' => $name]], 'meta' => ['requestId' => $id],
    ]));

    $create('one', '')->assertUnprocessable()->assertJsonPath('meta.outcome', 'rejected');
    $this->get('/api/staff/projects/actions/create/results/one')->assertOk()->assertJsonPath('meta.outcome', 'failure');
    $create('two', 'Lost')->assertStatus(500)->assertJsonPath('meta.outcome', 'unknown');
    $create('two', 'Lost')->assertOk()->assertJsonPath('meta.outcome', 'unknown');
    $create('three', 'Atlas')->assertCreated()->assertJsonPath('data.attributes.name', 'Atlas');
    $create('three', 'Atlas')->assertOk()->assertJsonPath('meta.outcome', 'success');
    $create('three', 'Other')->assertConflict();
    $create('four', 'Partial')->assertStatus(500)->assertJsonPath('meta.outcome', 'unknown');
    $create('four', 'Partial')->assertOk()->assertJsonPath('meta.outcome', 'unknown');
    $create('five', 'Audit')->assertStatus(500)->assertJsonPath('meta.outcome', 'unknown');
    $create('five', 'Audit')->assertOk()->assertJsonPath('meta.outcome', 'unknown');
    $create('six', 'Before')->assertStatus(500)->assertJsonPath('meta.outcome', 'unknown');
    $create('six', 'Before')->assertOk()->assertJsonPath('meta.outcome', 'unknown');
    expect($attempts)->toBe(4)->and(Project::count())->toBe(1);
});

it('distinguishes a database refusal from a query failure in a replacement handler', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    DB::statement('pragma foreign_keys = on');
    DB::statement('create unique index project_name on projects (name)');
    DB::statement('create table tasks (project_id integer references projects(id))');
    Project::forceCreate(['name' => 'Atlas']);
    DB::table('tasks')->insert(['project_id' => 1]);
    $this->projects->actions([
        CreateAction::make(),
        DeleteAction::make()->using(static fn (): bool => DB::table('missing_audit_log')->insert(['project_id' => 1])),
    ])->api(static fn (Api $api) => $api->create()->delete());
    Panel::make('staff')->resources([$this->projects])->pages([])->register();
    Panel::make('admin')->resources([
        Resource::make(Project::class)->actions([DeleteAction::make()])->api(static fn (Api $api) => $api->delete()),
    ])->pages([])->register();

    $this->call('POST', '/api/staff/projects', server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: '{"data":{"type":"projects","attributes":{"name":"Atlas"}}}')
        ->assertUnprocessable()->assertJsonPath('meta.outcome', 'rejected');
    $this->delete('/api/admin/projects/1')->assertUnprocessable()->assertJsonPath('meta.outcome', 'rejected');
    $this->delete('/api/staff/projects/1')->assertStatus(500)->assertJsonPath('meta.outcome', 'unknown');

    // The callbacks hit the same constraint as the rejected create above.
    DB::listen(static function (QueryExecuted $query): void {
        if (in_array('Summer', $query->bindings, true)) {
            DB::table('projects')->insert(['name' => 'Atlas']);
        }
    });
    $this->call('POST', '/api/staff/projects', server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: '{"data":{"type":"projects","attributes":{"name":"Summer"}}}')
        ->assertStatus(500)->assertJsonPath('meta.outcome', 'unknown');
    Project::created(static function (Project $project): void {
        if ($project->name === 'Spring') {
            DB::table('projects')->insert(['name' => 'Atlas']);
        }
    });
    $this->call('POST', '/api/staff/projects', server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: '{"data":{"type":"projects","attributes":{"name":"Spring"}}}')
        ->assertStatus(500)->assertJsonPath('meta.outcome', 'unknown');

    // An observer can also issue the first write, before the model's own insert.
    Project::creating(static fn (): bool => DB::table('projects')->insert(['name' => 'Atlas']));
    $this->call('POST', '/api/staff/projects', server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: '{"data":{"type":"projects","attributes":{"name":"Winter"}}}')
        ->assertStatus(500)->assertJsonPath('meta.outcome', 'unknown');
    expect(Project::count())->toBe(1);
});
