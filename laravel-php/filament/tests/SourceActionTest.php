<?php

namespace Filament\Tests\SourceActions;

use Filament\Actions\ActionFailed;
use Filament\Actions\Approval;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\StaleRecord;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Http\JsonApi;
use Filament\Infolists\Components\TextEntry;
use Filament\Models\Contracts\HasTenants;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\AfterSaveException;
use Filament\Resources\Api;
use Filament\Resources\Attribute;
use Filament\Resources\DataSource;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->actingAs(new GenericUser(['id' => 7]));
    $this->events = [];
    $this->rows = ['inv-1' => ['name' => 'Atlas', 'version' => 1, 'secret' => 'private']];
    $this->source = DataSource::make('invoices')
        ->records(fn (): array => $this->rows)
        ->createUsing(function (array $data): Record {
            $this->events[] = ['create', $data, DB::transactionLevel()];

            return new Record('inv-2', $this->rows['inv-2'] = [...$data, 'version' => 1]);
        })
        ->updateUsing(function (Record $record, array $data): Record {
            $this->events[] = ['update', $record->attributes['version'], $data, DB::transactionLevel()];

            if ($data['name'] === 'REFUSED') {
                throw new ActionFailed('Invoice is closed.');
            }

            return new Record($record->key, $this->rows[$record->key] = [...$record->attributes, ...$data, 'version' => $record->attributes['version'] + 1]);
        })
        ->deleteUsing(function (Record $record): void {
            $this->events[] = ['delete', $record->attributes['version'], DB::transactionLevel()];
            unset($this->rows[$record->key]);
        });

    $this->invoices = Resource::fromSource($this->source)
        ->attributes([Attribute::make('name')])
        ->recordTitleAttribute('name')
        ->form(Schema::make()->components([TextInput::make('title')->attribute('name')->required()]))
        ->readIdentifierUsing(static fn (Record $record): int => $record->attributes['version'])
        ->actions([
            CreateAction::make(),
            EditAction::make()->requiresReadIdentifier()
                ->schema([TextInput::make('title')->attribute('name')->required(), TextInput::make('secret')])
                ->mutateDataUsing(static fn (array $data): array => [...$data, 'name' => strtoupper($data['name'])])
                ->before(function (Record $record, array $data): void {
                    $this->events[] = ['before', $record->attributes['version'], $data];
                })
                ->after(function (Record $record): void {
                    $this->events[] = ['after', $record->attributes['version']];
                }),
            DeleteAction::make()->requiresReadIdentifier(),
        ]);
});

it('binds a source directly to each action without registering a resource or a panel', function (): void {
    $create = CreateAction::make()->source($this->source)->schema([TextInput::make('name')->required()]);
    $edit = EditAction::make()->source($this->source)->schema([TextInput::make('name')->required(), TextInput::make('secret')->submitted(false)])
        ->authorize(static fn (Record $record): bool => $record->attributes['version'] === 1);
    $delete = DeleteAction::make()->source($this->source);

    expect(static fn () => (clone $delete)->using(static fn (): bool => true)->run('inv-1'))
        ->toThrow(LogicException::class, 'Configure writes on the data source');
    expect(static fn () => $create->run())->toThrow(ValidationException::class);
    $created = $create->run(data: ['name' => 'New', 'version' => 999]);
    $saved = $edit->run($created->key, ['name' => 'Updated', 'secret' => 'forged']);

    expect($saved->attributes)->toBe(['name' => 'Updated', 'version' => 2])
        ->and(static fn () => $edit->run($created->key, ['name' => 'Denied']))->toThrow(HttpException::class)
        ->and($delete->run($saved->key))->toBeTrue()
        ->and($this->events)->toBe([
            ['create', ['name' => 'New'], 0],
            ['update', 1, ['name' => 'Updated'], 0],
            ['delete', 2, 0],
        ]);
});

it('uses the active panel tenant for both lookups and writes on a standalone source action', function (): void {
    $this->actingAs(new class(['id' => 7]) extends GenericUser implements HasTenants
    {
        public function getTenants(Panel $panel): array
        {
            return [];
        }

        public function canAccessTenant(Model $tenant): bool
        {
            return $tenant->getKey() === 1;
        }
    });
    $team = new class extends Model {};
    $team->exists = true;
    $team->setAttribute('id', 1);
    $source = DataSource::make('invoices')
        ->records(fn (Model $tenant): array => $tenant->is($team) ? $this->rows : [])
        ->deleteUsing(function (Record $record, Model $tenant): void {
            $this->events[] = [$record->key, $record->attributes['version'], $tenant->getKey()];
        });

    Panel::make('staff')->tenant($team::class)->resolveTenantUsing(static fn (): Model => $team)->pages([
        Page::make('billing')->content([DeleteAction::make()->source($source)->subject(new Record('inv-1', []))]),
    ])->register();
    $url = $this->get('/staff/1/billing', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($url, ['component' => 'delete', 'method' => 'action', 'arguments' => (object) []])->assertOk();
    expect($this->events)->toBe([['inv-1', 1, 1]]);
});

it('runs validated source actions without a page, a database transaction or a retry', function (): void {
    $create = $this->invoices->getAction('create');
    $edit = $this->invoices->getAction('edit');
    $delete = $this->invoices->getAction('delete');
    expect(static fn () => $create->run())->toThrow(ValidationException::class);
    $created = $create->run(data: ['title' => 'New', 'version' => 50]);
    $identifier = $this->invoices->getReadIdentifier($created);
    expect(static fn () => $edit->run('inv-2', ['title' => 'Updated']))->toThrow(StaleRecord::class)
        ->and(static fn () => $edit->run('inv-2', ['title' => ''], $identifier))->toThrow(ValidationException::class)
        ->and(static fn () => $edit->run('inv-2', ['title' => 'Refused'], $identifier))->toThrow(ActionFailed::class, 'Invoice is closed.');

    $saved = $edit->run('inv-2', ['title' => 'Updated', 'secret' => 'forged'], $identifier);
    expect($saved->attributes)->toBe(['name' => 'UPDATED', 'version' => 2])
        ->and(static fn () => $delete->run('inv-2', readIdentifier: $identifier))->toThrow(StaleRecord::class)
        ->and($delete->run('inv-2', readIdentifier: $this->invoices->getReadIdentifier($saved)))->toBeTrue()
        ->and($this->events)->toBe([
            ['create', ['name' => 'New'], 0],
            ['before', 1, ['name' => 'REFUSED']],
            ['update', 1, ['name' => 'REFUSED'], 0],
            ['before', 1, ['name' => 'UPDATED']],
            ['update', 1, ['name' => 'UPDATED'], 0],
            ['after', 2],
            ['delete', 2, 0],
        ]);
});

it('updates a write-only source attribute without filling its stored value', function (): void {
    $this->invoices->attributes([Attribute::make('name')->readable(false)]);
    $edit = $this->invoices->getAction('edit');
    Panel::make('staff')->resources([$this->invoices])->pages([
        Page::make('billing')->content([$edit->subject(new Record('inv-1', []))]),
    ])->register();

    $identifier = $this->get('/staff/billing', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.arguments.readIdentifier');
    $this->postJson('/staff/billing', ['component' => 'edit', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])
        ->assertOk()->assertDontSee('Atlas');
    $this->postJson('/staff/billing', submitInvoice('edit', 'Updated', $identifier))->assertOk();
    expect($this->rows['inv-1']['name'])->toBe('UPDATED');
});

it('distinguishes a refused source write from a failed hook after the provider saved it', function (): void {
    $create = CreateAction::make()->source($this->source)->schema([TextInput::make('name')]);
    $refused = (clone $create)->before(static function (CreateAction $action): void {
        $action->failure('Not open.');
    });
    $saved = (clone $create)->after(static fn (): never => throw new ActionFailed('Could not send receipt.'));

    expect(static fn () => $refused->run(data: ['name' => 'Denied']))->toThrow(ActionFailed::class, 'Not open.')
        ->and(static fn () => $saved->run(data: ['name' => 'New']))->toThrow(AfterSaveException::class)
        ->and($this->events)->toBe([['create', ['name' => 'New'], 0]]);
});

it('rejects model approvals and retry receipts when binding source actions', function (): void {
    $this->invoices->actions([
        DeleteAction::make()->requiresApproval(Approval::make()->authorizeDirectRunUsing(static fn (): bool => true)),
        CreateAction::make()->retryable()->authorizeResultUsing(static fn (): bool => true),
    ]);

    expect(fn () => $this->invoices->getAction('delete'))->toThrow(LogicException::class, 'model-backed resource')
        ->and(fn () => $this->invoices->getAction('create'))->toThrow(LogicException::class, 'model-backed resource');
});

it('rejects an unsupported write when binding standalone and registered actions', function (): void {
    $this->source->updateUsing(null);

    expect(fn (): EditAction => EditAction::make()->source($this->source))->toThrow(LogicException::class, '`updateUsing()`')
        ->and(fn () => $this->invoices->getAction('edit'))->toThrow(LogicException::class, '`updateUsing()`');
});

it('allows deletion independently of viewing a source record', function (): void {
    $this->invoices->authorizeRecordUsing(static fn (): bool => false)
        ->actions([EditAction::make(), DeleteAction::make()]);
    Panel::make('staff')->resources([$this->invoices])->pages([
        Page::make('billing')->content([$this->invoices->getAction('delete')->subject(new Record('inv-1', []))]),
    ])->register();

    expect(fn () => $this->invoices->getAction('edit')->run('inv-1', ['title' => 'Denied']))->toThrow(AuthorizationException::class);
    $this->postJson('/staff/billing', ['component' => 'delete', 'method' => 'action', 'arguments' => (object) []])->assertOk();
    expect($this->events)->toBe([['delete', 1, 0]]);
});

it('rechecks access before reporting stale source records or invoking hooks', function (): void {
    $this->invoices->authorizeEditUsing(static fn (Record $record): bool => $record->attributes['version'] === 1)
        ->authorizeDeleteUsing(static fn (): bool => false)
        ->authorizeCreateUsing(static fn (): bool => false);
    $this->rows['inv-1']['version'] = 2;
    expect(fn () => $this->invoices->getAction('edit')->run('inv-1', ['title' => 'Updated'], 'wrong'))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->invoices->getAction('delete')->run('inv-1'))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->invoices->getAction('create')->run(data: ['title' => 'New']))->toThrow(AuthorizationException::class)
        ->and($this->events)->toBe([]);
});

/** @return array<string, mixed> */
function submitInvoice(string $action, string $title, ?string $identifier = null): array
{
    return [
        'component' => $action, 'method' => 'applySurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => $identifier === null ? (object) [] : ['readIdentifier' => $identifier], 'request' => [
            'component' => 'form', 'method' => 'submit', 'state' => ['title' => $title, 'secret' => 'forged'], 'arguments' => (object) [],
        ]],
    ];
}

it('shows only readable source attributes on a page and in a view action', function (): void {
    $this->invoices->actions([ViewAction::make()])->infolist(Schema::make()->components([TextEntry::make('name'), TextEntry::make('secret')]));
    Panel::make('staff')->resources([$this->invoices])->pages([
        Page::make('billing')->content([
            TextEntry::make('name')->subject($this->invoices->getRecordSubject('inv-1')),
            $this->invoices->getAction('view')->subject(new Record('inv-1', [])),
        ]),
    ])->register();

    $this->get('/staff/billing', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.state', 'Atlas');
    $this->rows['inv-1']['name'] = 'Updated';
    $this->postJson('/staff/billing', ['component' => 'view', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']])
        ->assertOk()->assertJsonPath('result.schema.0.props.state', 'Updated')->assertDontSee('private');
});

it('fills a source edit modal from the current record and refuses stale or inaccessible submissions', function (): void {
    $subject = new Record('inv-1', ['name' => 'Old']);
    Panel::make('staff')->resources([$this->invoices])->pages([
        Page::make('billing')->content([
            $this->invoices->getAction('edit')->subject($subject),
            $this->invoices->getAction('delete')->subject($subject),
            $this->invoices->getAction('create'),
        ]),
    ])->register();
    $url = '/staff/billing';
    $read = fn () => $this->get($url, ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.arguments.readIdentifier');
    $identifier = $read();
    expect($identifier)->toBeString();
    $open = ['component' => 'edit', 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal']];
    $this->postJson($url, $open)->assertOk()->assertJsonPath('result.schema.0.props.state.title', 'Atlas')->assertDontSee('private');
    $this->postJson($url, submitInvoice('edit', '', $identifier))->assertOk()->assertJsonStructure(['result' => ['errors' => ['title']]]);
    $this->rows['inv-1']['version'] = 2;
    $this->postJson($url, submitInvoice('edit', 'Stale', $identifier))->assertOk()->assertJsonPath('result.outcome', 'failure');
    expect($this->events)->toBe([]);
    $this->postJson($url, submitInvoice('edit', 'Updated', $read()))->assertOk()->assertJsonPath('notifications.0.title', 'Saved');
    $this->postJson($url, submitInvoice('create', 'New'))->assertOk()->assertJsonPath('notifications.0.title', 'Created');
    $this->postJson($url, ['component' => 'delete', 'method' => 'action', 'arguments' => ['readIdentifier' => $read()]])->assertOk();
    $this->postJson($url, $open)->assertNotFound();
    expect($this->events)->toBe([
        ['before', 2, ['name' => 'UPDATED']], ['update', 2, ['name' => 'UPDATED'], 0], ['after', 3],
        ['create', ['name' => 'New'], 0], ['delete', 3, 0],
    ]);
});

it('inherits the source form and permissions on a table and record page without registering actions', function (): void {
    $this->invoices->actions([])
        ->table(Table::make()->columns([TextColumn::make('name')])->recordActions([EditAction::make()]))
        ->pages(['view' => ResourcePage::route('/{record}')->headerActions([DeleteAction::make()])]);
    Panel::make('staff')->resources([$this->invoices])->pages([
        Page::make('billing')->content([$this->invoices->getTable()]),
    ])->register();

    $table = ['component' => 'invoices', 'key' => 'inv-1'];
    $action = 'invoices.recordActions-' . bin2hex('inv-1') . '.edit';
    $this->postJson('/staff/billing', ['component' => $action, 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal'], 'table' => $table])
        ->assertOk()->assertJsonPath('result.schema.0.props.state.title', 'Atlas')->assertDontSee('private');
    $submit = submitInvoice($action, 'Updated') + ['table' => $table];
    $this->postJson('/staff/billing', $submit)->assertOk();
    $this->invoices->authorizeEditUsing(static fn (): bool => false);
    $this->postJson('/staff/billing', $submit)->assertNotFound();

    $this->postJson('/staff/invoices/inv-1', ['component' => 'headerActions.delete', 'method' => 'action', 'arguments' => (object) []])->assertOk();
    expect($this->events)->toBe([['update', 1, ['name' => 'Updated'], 0], ['delete', 2, 0]]);
});

it('submits the registered create page without model receipts or retries', function (): void {
    $this->invoices->pages(['create' => CreateRecord::route('/new')]);
    Panel::make('staff')->resources([$this->invoices])->pages([])->register();
    $this->postJson('/staff/invoices/new', [
        'component' => 'create', 'method' => 'submit', 'state' => ['title' => 'New'], 'arguments' => (object) [],
    ])->assertOk()->assertJsonPath('notifications.0.title', 'Created');
    expect($this->events)->toBe([['create', ['name' => 'New'], 0]]);
});

it('projects the saved source record and reports a provider refusal through JSON:API', function (): void {
    $this->invoices->api(Api::make()->create()->update()->delete());
    Panel::make('staff')->resources([$this->invoices])->pages([])->register();
    $headers = ['Accept' => JsonApi::MEDIA_TYPE, 'Content-Type' => JsonApi::MEDIA_TYPE];
    $this->postJson('/api/staff/invoices', [
        'data' => ['type' => 'invoices', 'attributes' => ['name' => 'New']],
    ], $headers)->assertCreated()->assertJsonPath('data.id', 'inv-2')->assertJsonPath('data.attributes', ['name' => 'New']);
    $url = '/api/staff/invoices/inv-1';
    $identifier = $this->get($url)->assertOk()->json('data.meta.readIdentifier');
    $update = fn (string $name) => $this->patchJson($url, [
        'data' => ['type' => 'invoices', 'id' => 'inv-1', 'attributes' => ['name' => $name]],
        'meta' => ['readIdentifier' => $identifier],
    ], $headers);
    $update('Refused')->assertUnprocessable()->assertJsonPath('errors.0.detail', 'Invoice is closed.');
    $saved = $update('Updated')->assertOk()->assertJsonPath('data.attributes', ['name' => 'UPDATED'])->json('data.meta.readIdentifier');
    expect($saved)->toBeString()->not->toBe($identifier);
    $update('Stale')->assertConflict()->assertJsonPath('errors.0.code', 'stale');
    $this->deleteJson($url, ['meta' => ['readIdentifier' => $saved]], $headers)->assertOk()->assertJsonMissingPath('data');
    expect($this->events)->toHaveCount(7)->and($this->rows)->not->toHaveKey('inv-1');
});
