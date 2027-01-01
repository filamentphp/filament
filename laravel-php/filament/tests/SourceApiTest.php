<?php

namespace Filament\Tests\SourceApi;

use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Agents\ResourceTools;
use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Filament\Forms\Components\TextInput;
use Filament\Http\JsonApi;
use Filament\Panel;
use Filament\Resources\Api;
use Filament\Resources\Attribute as ResourceAttribute;
use Filament\Resources\DataSource;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\Record;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request as ToolRequest;
use LogicException;

enum InvoiceAttribute: string implements HasAttribute
{
    case Number = 'number';
    case Status = 'status';
    case Total = 'total';
    case Notes = 'notes';

    public function getAttribute(): Attribute
    {
        return match ($this) {
            self::Number => Attribute::make($this)->sortable()->searchable()->description('Invoice number')
                ->rules(static fn (?array $record): array => ['required', 'string', 'max:' . ($record['limit'] ?? 10)]),
            self::Status => Attribute::make($this)->options(['open' => 'Open', 'paid' => 'Paid'])
                ->authorizeUpdate(static fn (?array $record): Response => ($record['status'] ?? null) === 'paid' ? Response::deny('Already paid.') : Response::allow()),
            self::Total => Attribute::make($this)->sortable()->authorizeView(static fn (GenericUser $user, ?array $record): Response => $user->id === 2 || ($record['private'] ?? false) ? Response::deny() : Response::allow()),
            self::Notes => Attribute::make($this)->sortable(),
        };
    }
}

it('describes only the caller’s source attributes and list choices without fetching records', function (): void {
    $source = DataSource::make('invoices')->attributes(InvoiceAttribute::class)
        ->list(RecordList::make()->filters([SelectFilter::fromAttribute(InvoiceAttribute::Status)])->groups(['status', 'total'])->paginated([5, 10]))
        ->records(static fn (): never => throw new LogicException('Discovery must not read invoices.'));
    $resource = Resource::fromSource($source)
        ->authorizeResourceUsing(static fn (GenericUser $user): bool => $user->id !== 3)
        ->lists(['numbers' => RecordList::make()->only(['number'])])
        ->api(Api::make()->lists(['numbers'])->only(['number', 'status', 'total'])->recordOnly(['number', 'total'])
            ->defaultList(static fn (RecordList $list): RecordList => $list->paginated([5])->filters([SelectFilter::fromAttribute(InvoiceAttribute::Status)->options(['open' => 'Open'])])));
    Panel::make('staff')->pages([])->resources([$resource])->openApi()->register();

    $this->getJson('/api/staff/openapi.json')->assertUnauthorized();
    $this->actingAs(new GenericUser(['id' => 3]))->getJson('/api/staff/openapi.json')->assertOk()->assertJsonPath('paths', []);
    $paths = $this->actingAs(new GenericUser(['id' => 2]))->getJson('/api/staff/openapi.json')->assertOk()->json('paths');
    $list = $paths['/api/staff/invoices']['get'];
    $parameters = array_column($list['parameters'], 'schema', 'name');
    $properties = $list['responses'][200]['content'][JsonApi::MEDIA_TYPE]['schema']['properties']['data']['items']['properties']['attributes']['properties'];
    expect(array_keys($properties))->toBe(['number', 'status'])
        ->and($properties['number']['description'])->toBe('Invoice number')
        ->and($properties['status']['enum'])->toBe(['open', 'paid', null])
        ->and($parameters['fields[invoices]']['items']['enum'])->toBe(['number', 'status'])
        ->and($parameters['filter[status]']['enum'])->toBe(['open'])
        ->and($parameters['groupBy']['enum'])->toBe(['', 'status', '-status'])
        ->and($parameters['sort']['enum'])->toBe(['number', '-number'])
        ->and($parameters['page[size]']['enum'])->toBe([5])
        ->and($parameters)->toHaveKey('searchTerm');

    foreach (['/api/staff/invoices/{key}', '/api/staff/invoices/lists/numbers'] as $path) {
        $parameters = array_column($paths[$path]['get']['parameters'], 'schema', 'name');
        expect($parameters['fields[invoices]']['items']['enum'])->toBe(['number'])
            ->and($parameters)->not->toHaveKey('filter[status]');
    }

    $paths = $this->actingAs(new GenericUser(['id' => 1]))->getJson('/api/staff/openapi.json')->assertOk()->json('paths');
    $parameters = array_column($paths['/api/staff/invoices/{key}']['get']['parameters'], 'schema', 'name');
    expect($parameters['fields[invoices]']['items']['enum'])->toBe(['number', 'total']);
});

it('lets resource attributes narrow but not expand source sorting and search', function (): void {
    $source = DataSource::make('invoices')->attributes(InvoiceAttribute::class)
        ->list(RecordList::make()->sorts(['number', 'notes']))
        ->records(static fn (): array => []);
    $resource = Resource::fromSource($source)->attributes([
        ResourceAttribute::make('number')->sortable(false)->searchable(static fn (GenericUser $user): bool => $user->id === 2),
        ResourceAttribute::fromAttribute(InvoiceAttribute::Status)->sortable()->searchable(static fn (): bool => true),
        ResourceAttribute::make('notes'),
    ])->api();
    Panel::make('staff')->pages([])->resources([$resource])->openApi()->register();

    $this->actingAs(new GenericUser(['id' => 1]));
    $parameters = array_column($this->getJson('/api/staff/openapi.json')->assertOk()->json('paths')['/api/staff/invoices']['get']['parameters'], 'schema', 'name');
    expect($parameters['sort']['enum'])->toBe(['notes', '-notes'])->and($parameters)->not->toHaveKey('searchTerm');
    $this->get('/api/staff/invoices')->assertOk();
    $this->get('/api/staff/invoices?sort=number')->assertBadRequest();
    $this->get('/api/staff/invoices?sort=status')->assertBadRequest();
    $this->get('/api/staff/invoices?searchTerm=ABC')->assertBadRequest();
    $this->actingAs(new GenericUser(['id' => 2]))->get('/api/staff/invoices?searchTerm=ABC')->assertOk();

    $source->defaultList(static fn (RecordList $list): RecordList => $list->searchable(['number']));
    $this->actingAs(new GenericUser(['id' => 1]))->get('/api/staff/invoices')->assertOk();
    $this->get('/api/staff/invoices?searchTerm=ABC')->assertBadRequest();

    $source->defaultList();
    $source->list(RecordList::make()->searchable(['number', 'notes']));
    $this->get('/api/staff/invoices?sort=status')->assertBadRequest();
    expect($resource->resolveList()->resolveSearch($resource->declaredAttributes())->global)->toBe(['notes']);

    $source->defaultList(static fn (RecordList $list): RecordList => $list->sorts(['number', 'notes']));
    $this->get('/api/staff/invoices')->assertOk();
    $resource->attributes([ResourceAttribute::make('number')]);
    $parameters = array_column($this->getJson('/api/staff/openapi.json')->assertOk()->json('paths')['/api/staff/invoices']['get']['parameters'], 'schema', 'name');
    expect($parameters['sort']['enum'])->toBe(['number', '-number']);
    $this->get('/api/staff/invoices?sort=notes')->assertBadRequest();
});

it('keeps opaque keys and limits source API reads before applying sparse fields', function (): void {
    $source = DataSource::make('invoices')->attributes(InvoiceAttribute::class)
        ->only(['number', 'status', 'total'])->recordOnly(['number', 'total'])
        ->list(RecordList::make()->paginated([5, 10]))
        ->defaultList(static fn (RecordList $list): RecordList => $list->only(['status', 'total', 'notes'])->paginated([5]))
        ->records(static fn (): array => [
            '007' => ['number' => 'A', 'status' => 'paid', 'total' => 42, 'private' => true, 'notes' => 'Internal'],
            'B-2' => ['number' => 'B', 'status' => 'open', 'total' => 80, 'private' => false],
        ]);
    $resource = Resource::fromSource($source)
        ->attributes([ResourceAttribute::make('number'), ResourceAttribute::make('status'), ResourceAttribute::make('total'), ResourceAttribute::make('notes')])
        ->authorizeResourceUsing(static fn (GenericUser $user): bool => $user->id !== 3)
        ->authorizeRecordUsing(static fn (Record $record, GenericUser $user): bool => $user->id === 1 || $record->key !== 'B-2')
        ->api();
    Panel::make('staff')->pages([])->resources([$resource])->register();

    $this->get('/api/staff/invoices')->assertUnauthorized();
    $this->actingAs(new GenericUser(['id' => 1]));
    $this->get('/api/staff/invoices/007')->assertOk()->assertJsonPath('data.id', '007')->assertJsonPath('data.attributes', ['number' => 'A']);
    $this->get('/api/staff/invoices/7')->assertNotFound();
    $this->get('/api/staff/invoices/B-2?fields[invoices]=total,status')->assertOk()->assertJsonPath('data.attributes', ['total' => 80]);
    $this->get('/api/staff/invoices?fields[invoices]=number,total,status,notes,private')->assertOk()
        ->assertJsonPath('data.0.attributes', ['status' => 'paid'])->assertJsonPath('data.1.attributes', ['status' => 'open', 'total' => 80]);
    $this->get('/api/staff/invoices?page[size]=10')->assertBadRequest();
    $this->actingAs(new GenericUser(['id' => 2]));
    $this->get('/api/staff/invoices/B-2')->assertNotFound();
    $this->get('/api/staff/invoices')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', '007');
    $this->get('/api/staff/invoices?sort=total')->assertBadRequest()->assertJsonPath('errors.0.source.parameter', 'sort');
    $this->actingAs(new GenericUser(['id' => 3]));
    $this->get('/api/staff/invoices')->assertForbidden();
    $this->get('/api/staff/invoices/007')->assertNotFound();
});

it('validates source write permissions, rules and options against the original row', function (): void {
    $source = DataSource::make('invoices')->attributes(InvoiceAttribute::class)
        ->records(static fn (): array => ['007' => ['number' => 'A', 'limit' => 2, 'status' => 'paid']])
        ->createUsing(static fn (): never => throw new LogicException('Invalid create.'))
        ->updateUsing(static fn (Record $record, array $data): Record => app(Record::class, ['key' => $record->key, 'attributes' => $data + $record->attributes]));
    $resource = Resource::fromSource($source)
        ->attributes([ResourceAttribute::make('number'), ResourceAttribute::make('status')])
        ->actions([CreateAction::make(), EditAction::make()->schema([TextInput::make('status')])])
        ->api(Api::make()->create()->createOnly(['number', 'status'])->update()->updateOnly(['number', 'status'])->recordOnly(['number']));
    Panel::make('staff')->pages([])->resources([$resource])->register();
    $this->actingAs(new GenericUser(['id' => 1]));
    expect(static fn () => $resource->getAction('edit')->run('007', ['status' => 'open']))->toThrow(AuthorizationException::class, 'Already paid.');
    $headers = ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE];
    $this->call('POST', '/api/staff/invoices', server: $headers, content: '{"data":{"type":"invoices","attributes":{"number":"AB","status":"unknown"}}}')
        ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/data/attributes/status');
    $this->call('PATCH', '/api/staff/invoices/007', server: $headers, content: '{"data":{"type":"invoices","id":"007","attributes":{"status":"open"}}}')
        ->assertUnprocessable()->assertJsonPath('errors.0.detail', 'Already paid.');
    $this->call('PATCH', '/api/staff/invoices/007', server: $headers, content: '{"data":{"type":"invoices","id":"007","attributes":{"number":"ABC"}}}')
        ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/data/attributes/number');
    $this->call('PATCH', '/api/staff/invoices/007', server: $headers, content: '{"data":{"type":"invoices","id":"007","attributes":{"notes":"Internal"}}}')
        ->assertUnprocessable()->assertJsonPath('errors.0.source.pointer', '/data/attributes/notes');
    $this->call('PATCH', '/api/staff/invoices/007', server: $headers, content: '{"data":{"type":"invoices","id":"007","attributes":{"number":"AB"}}}')
        ->assertOk()->assertJsonPath('data.attributes', ['number' => 'AB']);
});

it('rejects an unsupported source write before publishing the API', function (string $operation): void {
    $source = DataSource::make('invoices')->attributes(InvoiceAttribute::class)->records(static fn (): array => []);
    $resource = Resource::fromSource($source)->actions([CreateAction::make(), EditAction::make(), DeleteAction::make()])->api(Api::make()->{$operation}());
    $panel = Panel::make('staff')->pages([])->openApi();

    expect(static fn (): Panel => $panel->resources([$resource]))->toThrow(LogicException::class, "`{$operation}Using()`")
        ->and($panel->getOpenApiResourceSlugs())->toBe([]);
})->with(['create', 'update', 'delete']);

it('publishes only creation when the source has no reader', function (): void {
    $source = DataSource::make('invoices')->attributes(InvoiceAttribute::class)
        ->createUsing(static fn (array $data): Record => new Record('007', $data));
    $resource = Resource::fromSource($source)->actions([CreateAction::make()])->api(Api::make()->create());
    Panel::make('staff')->pages([])->openApi()->resources([$resource])->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    $this->getJson('/api/staff/openapi.json')->assertOk()->assertJsonPath('paths', []);
    $this->call('POST', '/api/staff/invoices', server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: '{"data":{"type":"invoices","attributes":{"number":"AB"}}}')
        ->assertCreated()->assertJsonPath('data.id', '007');
});

it('does not publish a lookup or edit action for a list-only source', function (): void {
    $source = DataSource::make('invoices')->attributes(InvoiceAttribute::class)->record(false)->records(static fn (): array => []);
    Panel::make('staff')->pages([])->openApi()->resources([Resource::fromSource($source)->api()])->register();
    $this->actingAs(new GenericUser(['id' => 1]));
    $paths = $this->getJson('/api/staff/openapi.json')->assertOk()->json('paths');
    expect(array_keys($paths))->toBe(['/api/staff/invoices']);
    $this->get('/api/staff/invoices/007')->assertNotFound();

    $source->updateUsing(static fn (Record $record): Record => $record);
    $resource = Resource::fromSource($source)->actions([EditAction::make()->api()])->api();
    expect(static fn (): Panel => Panel::make('billing')->resources([$resource]))->toThrow(LogicException::class, 'requires record lookups');
});

it('offers agent tools only for the reads and writes the source supports', function (): void {
    $rows = ['007' => ['number' => 'A', 'status' => 'paid', 'total' => 42], 'B-2' => ['number' => 'B', 'status' => 'open', 'total' => 80]];
    $source = DataSource::make('invoices')->attributes(InvoiceAttribute::class)
        ->list(RecordList::make()->filters([SelectFilter::fromAttribute(InvoiceAttribute::Status)])->paginated([5]))
        ->records(static fn (): array => $rows)
        ->updateUsing(static fn (Record $record, array $data): Record => app(Record::class, ['key' => $record->key, 'attributes' => $data + $record->attributes]));
    $resource = Resource::fromSource($source)->actions([EditAction::make()])->api();
    Panel::make('staff')->pages([])->resources([$resource])->register();
    $this->actingAs(new GenericUser(['id' => 1]));
    $tools = collect(ResourceTools::make(['invoices' => ['read', 'list', 'update']])->getTools('staff'))->keyBy(static fn (Tool $tool): string => $tool->name());
    $call = static fn (string $name, array $arguments = []): array => json_decode($tools[$name]->handle(new ToolRequest($arguments)), true, flags: JSON_THROW_ON_ERROR);

    expect($tools->keys()->all())->toBe(['invoices_read', 'invoices_list', 'invoices_update'])
        ->and($call('invoices_list', ['filter' => ['status' => 'open']]))->toBe($this->get('/api/staff/invoices?filter[status]=open')->assertOk()->json())
        ->and($call('invoices_list', ['filter' => ['notes' => 'x']])['errors'][0]['source']['parameter'])->toBe('filter[notes]')
        ->and($call('invoices_list', ['page' => ['size' => 10]])['errors'][0]['source']['parameter'])->toBe('page[size]')
        ->and($call('invoices_list', ['sort' => 'status'])['errors'][0]['source']['parameter'])->toBe('sort')
        ->and($call('invoices_read', ['key' => '007'])['data']['attributes']['number'])->toBe('A')
        ->and($call('invoices_update', ['key' => '007', 'attributes' => ['number' => 'AB']])['data']['attributes']['number'])->toBe('AB')
        ->and(static fn (): array => ResourceTools::make(['invoices' => ['create']])->getTools('staff'))->toThrow(LogicException::class, '`createUsing()`');

    $source->record(false);
    expect(static fn (): array => ResourceTools::make(['invoices' => ['read']])->getTools('staff'))->toThrow(LogicException::class, 'requires record lookups');
});
