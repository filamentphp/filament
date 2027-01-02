<?php

namespace Filament\Tests\RelationshipSelect;

use Filament\Actions\Action;
use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\ModalTableSelect;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Page;
use Filament\Panel;
use Filament\Persistence\Association;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\SaveRejectedException;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Record;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Table;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\MultipleRecordsFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use LogicException;

enum PostAttribute: string implements HasAttribute
{
    case Tags = 'tags';

    public function getAttribute(): Attribute
    {
        return Attribute::make($this);
    }
}

class Post extends Model
{
    public $timestamps = false;

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function archivedAuthor(): BelongsTo
    {
        return $this->belongsTo(ArchivedUser::class, 'author_id')->withTrashed();
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }

    public function editors(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->using(PostTag::class)->where('active', true)
            ->wherePivot(static fn (Builder $query) => $query->where('role', 'editor')->orWhere('role', 'manager'));
    }

    public function reviewers(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->where('post_tag.role', 'reviewer')
            ->withGlobalScope('active', static fn (Builder $query): Builder => $query->where('active', true));
    }

    public function contributors(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->wherePivot('role', 'editor')->orWherePivot('role', 'reviewer');
    }

    public function codes(): BelongsToMany
    {
        return $this->belongsToMany(Code::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class);
    }

    public function replies(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}

class User extends Model
{
    public $timestamps = false;
}

class UserPolicy
{
    public function update(?object $user, User $record): bool
    {
        return $record->getKey() !== 1;
    }
}

class ArchivedUser extends User
{
    use SoftDeletes;

    protected $table = 'users';
}

class Tag extends Model {}

class Code extends Model
{
    protected $keyType = 'string';
}

class PostTag extends Pivot {}

class AuthorInput extends TextInput
{
    public Select $source;

    public function getAssociation(): Association
    {
        return $this->source;
    }
}

beforeEach(function (): void {
    $this->case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/relationship-select.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::statement('create table posts (id integer primary key, title text, author_id integer, parent_id integer)');
    DB::statement('create table users (id integer primary key, name text, email text, allowed boolean)');
    DB::statement('create table tags (id integer primary key, name text, allowed boolean, active boolean)');
    DB::statement('create table post_tag (post_id integer, tag_id integer, role text, primary key (post_id, tag_id))');
    DB::table('users')->insert($this->case['users']);
    DB::table('tags')->insert($this->case['tags']);

    $this->author = Select::make('author_id')->relationship('author', 'name')
        ->authorizeOptionUsing(static fn (User $record): bool => (bool) $record->allowed)
        ->searchable(['name', 'email'])
        ->getOptionLabelFromRecordUsing(static fn (User $record): string => "{$record->name} ({$record->email})");
    $this->tags = Select::make('tags')->multiple()
        ->relationship(titleAttribute: 'name', modifyQueryUsing: static fn (Builder $query): Builder => $query->where('active', true)->orderByDesc('name'))
        ->authorizeOptionUsing(static fn (Tag $record): bool => (bool) $record->allowed)
        ->pivotData($this->case['pivotData'])
        ->searchable()->preload()->optionsLimit($this->case['limit']);
});

/**
 * @param  list<Component>  $fields
 * @param  list<resource>  $resources
 */
function registerPostForm(array $fields, ?ModelPersistence $persistence = null, array $resources = []): void
{
    Panel::make('admin')->resources($resources)->pages([Page::make('post')->content([
        Form::make('form')->subject(static fn (): Post | string => Post::first() ?? Post::class)
            ->persistence($persistence ?? ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->schema($fields),
    ])])->register();
}

class TagsTable
{
    public static function configure(Table $table): Table
    {
        return $table->columns([TextColumn::make('name')->searchable(isIndividual: true)->sortable()])
            ->filters([Filter::make('blue')->query(static fn (Builder $query) => $query->where('name', 'Blue'))])
            ->defaultSort('name')->paginated([$table->getArguments()['limit']]);
    }
}

it('reviews and confirms `ModalTableSelect` choices across pages and searches, then checks every link again on save', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    // Choosing an authorized option does not require access to a separate resource page.
    Gate::before(static fn (GenericUser $user, string $ability): ?bool => in_array($ability, ['viewAny', 'view'], true) ? false : null);
    $picker = $this->case['picker'];
    registerPostForm([
        ModalTableSelect::make('tags')->relationship(titleAttribute: 'name', modifyQueryUsing: static fn (Builder $query) => $query->where('active', true))
            ->authorizeOptionUsing(static fn (Tag $record): bool => (bool) $record->allowed)
            ->tableConfiguration(static fn (): string => TagsTable::class)
            ->tableArguments(['limit' => $this->case['limit']])
            ->selectAction(static fn (Action $action): Action => $action->label('Choose tags')),
    ]);
    $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonMissingPath('props.page.schema.0.schema.0.props.selectAction.trigger')
        ->assertJsonPath('props.page.schema.0.schema.0.props.selectAction.label', 'Choose tags');
    $read = fn (array $arguments) => $this->postJson('/admin/post', [
        'component' => 'form.tags', 'method' => 'getRecords', 'form' => 'form', 'state' => ['tags' => $picker['initial']], 'arguments' => $arguments,
    ]);
    $initial = $read(['initialize' => true])->assertOk()->assertJsonPath('result.total', 3)->assertJsonPath('result.records.0.selected', true)->json('result.recordSelection.token');
    $read(['search' => 'Denied'])->assertOk()->assertJsonPath('result.total', 0)->assertJsonPath('result.records', []);
    $read(['sort' => 'name', 'direction' => 'desc'])->assertOk()->assertJsonPath('result.records.*.key', ['3', '2']);
    $token = $read(['page' => $picker['page'], 'selection' => $initial, 'select' => $picker['choose']])->assertOk()
        ->assertJsonPath('result.selectedOptions', $picker['review'])->json('result.recordSelection.token');
    $filtered = $read(['selection' => $token, 'search' => $picker['search'], 'columnSearches' => $picker['columnSearches']])->assertOk()
        ->assertJsonPath('result.records.*.key', ['2'])->assertJsonPath('result.selectedOptions', $picker['review'])->json('result.recordSelection.token');
    $remaining = $read(['selection' => $filtered, 'filters' => ['blue' => true], 'deselect' => $picker['initial']])->assertOk()
        ->assertJsonPath('result.records.*.key', ['2'])->json('result.recordSelection.token');
    $read(['selection' => $remaining, 'confirm' => true])->assertOk()->assertJsonPath('result.selectedOptions', $picker['confirmed']);
    $read(['page' => 2, 'select' => ['4']])->assertUnprocessable();
    submitPost(['tags' => $picker['choose']])->assertOk()->assertJsonMissingPath('errors');
    DB::table('tags')->where('id', 3)->update(['allowed' => false]);
    $read(['selection' => $remaining, 'confirm' => true])->assertUnprocessable();
    submitPost(['tags' => ['2', '3']])->assertJsonValidationErrors('tags');
    expect(array_keys(links()))->toBe([3]);
});

it('reuses a resource table read-only and replaces the single `ModalTableSelect` choice', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    $users = Resource::make(User::class)->authorizeRecordUsing(static fn (): bool => true)
        ->table(Table::make()->columns([TextColumn::make('name')->sortable(), TextColumn::make('allowed')->toggleable(isToggledHiddenByDefault: true)])
            ->checkIfRecordIsSelectableUsing(static fn (Record $record): bool => (bool) ($record->attributes['allowed'] ?? false))
            ->recordUrl(static fn (): string => '/edit')->recordActions([Action::make('edit')]));
    registerPostForm([
        ModalTableSelect::make('author_id')->relationship('author', 'name')
            ->getOptionLabelFromRecordUsing(static fn (User $record): string => $record->email)
            ->authorizeOptionUsing(static fn (User $record): bool => (bool) $record->allowed)
            ->tableConfiguration($users->getTable()),
    ], resources: [$users]);
    $read = fn (array $arguments) => $this->postJson('/admin/post', [
        'component' => 'form.author_id', 'method' => 'getRecords', 'form' => 'form', 'state' => ['author_id' => '1'], 'arguments' => $arguments,
    ]);
    $initial = $read(['initialize' => true, 'sort' => 'name', 'direction' => 'desc'])->assertOk()
        ->assertJsonPath('result.records.*.key', ['2', '1'])->assertJsonMissingPath('result.records.0.recordActions')
        ->assertJsonPath('result.hasRecordUrl', false)->json('result.recordSelection.token');
    $token = $read(['selection' => $initial, 'select' => ['2']])->assertOk()
        ->assertJsonPath('result.selectedOptions', [['value' => '2', 'label' => 'navy@example.test']])->json('result.recordSelection.token');
    $read(['select' => ['1', '2']])->assertUnprocessable();
    $read(['selectAll' => true])->assertUnprocessable();
    $read(['select' => ['3']])->assertUnprocessable();
    submitPost(['author_id' => '2'])->assertOk()->assertJsonMissingPath('errors');
    submitPost(['author_id' => '3'])->assertJsonValidationErrors('author_id');
    expect(Post::sole()->author_id)->toBe(2);
    $this->actingAs(new GenericUser(['id' => 2]));
    $read(['confirm' => true, 'selection' => $token])->assertUnprocessable();
});

it('does not let custom labels widen the choices allowed by a relationship', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    registerPostForm([
        ModalTableSelect::make('author_id')->relationship('author', 'name')
            ->authorizeOptionUsing(static fn (User $record): bool => (bool) $record->allowed)
            ->getOptionLabelsUsing(static fn (): array => [2 => 'Custom label', 3 => 'Denied'])
            ->tableConfiguration(Table::make()->columns([TextColumn::make('name')])),
    ]);
    $this->postJson('/admin/post', [
        'component' => 'form.author_id', 'method' => 'getRecords', 'form' => 'form', 'arguments' => ['select' => ['2']],
    ])->assertOk()->assertJsonPath('result.records.*.key', ['2'])->assertJsonPath('result.selectedOptions.0.label', 'Custom label');
});

it('pages only through eligible records with cursors and custom paginators', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    $records = ['a' => ['name' => 'Amber'], 'b' => ['name' => 'Blue'], 'c' => ['name' => 'Coral']];
    $blocked = 'a';
    registerPostForm([
        ModalTableSelect::make('author_id')->relationship('author', 'name')
            ->authorizeOptionUsing(static fn (User $record): bool => (bool) $record->allowed)
            ->tableConfiguration(Table::make()->columns([TextColumn::make('name')])->paginated([1])->paginationMode(PaginationMode::Cursor)),
        ModalTableSelect::make('color')->options(['a' => 'Amber', 'b' => 'Blue', 'c' => 'Coral'])
            ->tableConfiguration(Table::make()->columns([TextColumn::make('name')])->paginated([2])
                ->checkIfRecordIsSelectableUsing(static function (Record $record) use (&$blocked): bool {
                    return $record->key !== $blocked;
                })
                ->records(static fn (int $page): LengthAwarePaginator => app(LengthAwarePaginator::class, [
                    'items' => array_slice($records, ($page - 1) * 2, 2, true), 'total' => 3, 'perPage' => 2, 'currentPage' => $page,
                ]))),
    ]);
    $read = fn (string $field, array $arguments) => $this->postJson('/admin/post', [
        'component' => "form.{$field}", 'method' => 'getRecords', 'form' => 'form', 'arguments' => $arguments,
    ])->assertOk();
    $next = $read('author_id', ['initialize' => true])->assertJsonPath('result.records.*.key', ['1'])->json('result.nextCursor');
    $previous = $read('author_id', ['cursor' => $next])->assertJsonPath('result.records.*.key', ['2'])->assertJsonPath('result.nextCursor', null)->json('result.previousCursor');
    $read('author_id', ['cursor' => $previous])->assertJsonPath('result.records.*.key', ['1']);
    $token = $read('color', ['select' => ['c']])->assertJsonPath('result.total', 2)->assertJsonPath('result.records.*.key', ['b', 'c'])->json('result.recordSelection.token');
    $read('color', ['confirm' => true, 'selection' => $token])->assertJsonPath('result.selectedOptions.0.value', 'c');
    $blocked = 'c';

    foreach ([['initialize' => true], ['confirm' => true, 'selection' => $token]] as $arguments) {
        $this->postJson('/admin/post', [
            'component' => 'form.color', 'method' => 'getRecords', 'form' => 'form', 'state' => ['color' => 'c'], 'arguments' => $arguments,
        ])->assertJsonValidationErrors('arguments.selection');
    }
});

it('restricts a shared standalone table to each enabled field and its own selectable options', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    app()->setLocale('ar');
    $table = Table::make()->columns([TextColumn::make('name')])->records(static fn (): array => [
        'a' => ['name' => 'Amber'], 'b' => ['name' => 'Blue'], 'c' => ['name' => 'Coral'],
    ]);
    $field = static fn (string $name): ModalTableSelect => ModalTableSelect::make($name)->tableConfiguration($table)
        ->options(['a' => 'Available', 'b' => 'Blocked'])->disableOptionWhen(static fn (string $value): bool => $value === 'b');
    registerPostForm([
        $field('first')->tableArguments(static fn () => null),
        $field('second')->multiple(Expression::state('first')->is('a'))->badge(static fn () => null),
        $field('disabled')->disabled(),
        $field('blocked')->selectAction(static fn (Action $action): Action => $action->disabled()),
        Section::make('Container')->key('container')->disabled()->schema([$field('nested')]),
    ]);
    $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.selectAction.label', 'تحديد')
        ->assertJsonStructure(['props' => ['page' => ['schema' => [['schema' => [1 => ['expressions' => ['multiple', 'badge']]]]]]]])
        ->assertJsonMissingPath('props.page.schema.0.schema.2.props.selectAction');
    $read = fn (string $field, array $arguments = ['initialize' => true]) => $this->postJson('/admin/post', [
        'component' => "form.{$field}", 'method' => 'getRecords', 'form' => 'form', 'arguments' => $arguments,
    ]);
    $token = $read('first', ['select' => ['a']])->assertOk()->assertJsonPath('result.total', 1)->assertJsonPath('result.records.*.key', ['a'])
        ->assertJsonPath('result.selectedOptions.0.label', 'Available')->json('result.recordSelection.token');
    $read('first', ['selection' => $token, 'confirm' => true])->assertOk()->assertJsonPath('result.selectedOptions.0.value', 'a');
    $read('second', ['selection' => $token, 'confirm' => true])->assertUnprocessable();
    $read('disabled')->assertForbidden();
    $read('blocked')->assertForbidden();
    $read('container.nested')->assertForbidden();
});

it('rechecks a standalone table query on confirmation even when the relationship still accepts the record', function (): void {
    $this->actingAs(new GenericUser(['id' => 1]));
    $table = Table::make()->columns([TextColumn::make('name')])
        ->list(RecordList::make()->modifyQueryUsing(static fn (Builder $query) => $query->where('active', true)));
    registerPostForm([
        ModalTableSelect::make('tags')->relationship(titleAttribute: 'name')->authorizeOptionUsing(static fn (): bool => true)->tableConfiguration($table),
    ]);
    $read = fn (array $arguments) => $this->postJson('/admin/post', [
        'component' => 'form.tags', 'method' => 'getRecords', 'form' => 'form', 'arguments' => $arguments,
    ]);
    $token = $read(['select' => ['2']])->assertOk()->json('result.recordSelection.token');
    DB::table('tags')->where('id', 2)->update(['active' => false]);
    $read(['confirm' => true, 'selection' => $token])->assertUnprocessable();
});

function optionsPage(string $component, ?string $search = null, int $page = 1): TestResponse
{
    return test()->postJson('/admin/post', ['component' => $component, 'method' => 'optionsPage', 'arguments' => ['search' => $search, 'page' => $page]]);
}

/** @param array<string, mixed> $state */
function submitPost(array $state): TestResponse
{
    return test()->postJson('/admin/post', ['component' => 'form', 'method' => 'submit', 'state' => $state]);
}

/** @param array<string, mixed> $state */
function optionForm(?string $value, ?string $name, array $state = []): TestResponse
{
    $arguments = ['surface' => 'modal', 'key' => $value === null ? 'modal' : "editOption:{$value}"];

    if ($name !== null) {
        $arguments['request'] = ['component' => 'form', 'method' => 'submit', 'arguments' => (object) [], 'state' => ['name' => $name, 'email' => 'forged', ...$state]];
    }

    return test()->postJson('/admin/post', [
        'component' => 'form.author_id.@suffixActions.' . ($value === null ? 'createOption' : 'editOption'),
        'method' => $name === null ? 'prepareSurface' : 'applySurface',
        'state' => ['author_id' => $value],
        'arguments' => $arguments,
    ]);
}

it('creates, fills and updates an option without submitting its parent and respects missing and denied policy methods', function (): void {
    Gate::policy(User::class, UserPolicy::class);
    registerPostForm([$this->author->authorizeOptionUsing(static fn (User $record): bool => $record->getKey() !== 3)->manageOptionForm([TextInput::make('name')->required()])]);
    $names = $this->case['optionForm'];
    optionForm(value: null, name: $names['create'])->assertOk()->assertJsonPath('state.author_id', '4');
    optionForm('4', name: null)->assertOk()->assertJsonPath('result.schema.0.props.state.name', $names['create']);
    optionForm('4', $names['edit'])->assertOk();
    optionForm('1', 'Denied')->assertNotFound();
    optionForm('3', 'Denied')->assertNotFound();
    expect(User::findOrFail(4)->name)->toBe($names['edit'])
        ->and(User::findOrFail(4)->email)->toBeNull()
        ->and(User::findOrFail(1)->name)->toBe('Ada')
        ->and(Post::count())->toBe(0);
});

it('saves the validated attribute even when the modal drops its helper field', function (): void {
    registerPostForm([$this->author->authorizeOptionUsing(static fn (): bool => true)->createOptionForm([
        TextInput::make('mode')->submitted(false),
        Section::make('Details')->schema(static fn (Get $get): array => [
            TextInput::make('name')->attribute($get('mode') === 'display' ? 'name' : 'email'),
        ]),
    ])]);

    optionForm(value: null, name: 'Lin', state: ['mode' => 'display'])->assertOk()->assertJsonPath('state.author_id', '4');
    expect(User::findOrFail(4)->name)->toBe('Lin')->and(User::findOrFail(4)->email)->toBeNull();
});

it('uses the customized modal schema and keeps computed ordering columns during edit', function (): void {
    registerPostForm([$this->author->relationship('author', 'name', static fn (Builder $query) => $query
        ->select('users.*')->selectRaw('lower(name) as sort_name')->orderBy('sort_name')->limit(3))
        ->manageOptionForm([TextInput::make('email')])
        ->manageOptionActions(static fn (Action $action): Action => $action->schema([TextInput::make('name')]))]);

    optionForm('2', name: null)->assertOk()->assertJsonPath('result.schema.0.props.state.name', 'Grace');
    optionForm('2', 'Grace Hopper')->assertOk();
    expect(User::findOrFail(2)->name)->toBe('Grace Hopper')->and(User::findOrFail(2)->email)->toBe('navy@example.test');
});

it('passes the final action schema to both option write overrides', function (): void {
    $fields = [];
    registerPostForm([$this->author->manageOptionForm([TextInput::make('email')])
        ->manageOptionActions(static fn (Action $action): Action => $action->schema([TextInput::make('name')]))
        ->createOptionUsing(static function (Schema $schema) use (&$fields): int {
            $fields[] = $schema->getComponents()[0]->getName();

            return 2;
        })
        ->updateOptionUsing(static function (Schema $form) use (&$fields): void {
            $fields[] = $form->getComponents()[0]->getName();
        })]);

    optionForm(value: null, name: 'Lin')->assertOk()->assertJsonPath('state.author_id', '2');
    optionForm('2', 'Lina')->assertOk();
    expect($fields)->toBe(['name', 'name']);
});

it('does not insert on the default connection when the relationship inherits another one', function (): void {
    config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    DB::connection('other')->statement('create table users (id integer primary key, name text)');
    Panel::make('admin')->pages([Page::make('post')->content([
        Form::make('form')->subject(static fn () => (new Post)->setConnection('other'))
            ->schema([$this->author->createOptionForm([TextInput::make('name')])]),
    ])])->register();

    $this->withoutExceptionHandling();
    expect(fn (): TestResponse => optionForm(value: null, name: 'Lin'))->toThrow(LogicException::class, 'Automatic option writes require')
        ->and(User::count())->toBe(3)
        ->and(DB::connection('other')->table('users')->count())->toBe(0);
});

it('rolls back automatic writes that leave the option outside the allowed query', function (): void {
    registerPostForm([$this->author->relationship('author', 'name', static fn (Builder $query) => $query->where('name', '!=', 'Excluded'))
        ->authorizeOptionUsing(static fn (): bool => true)
        ->manageOptionForm([TextInput::make('name')])]);

    optionForm(value: null, name: 'Excluded')->assertOk()->assertJsonStructure(['result' => ['errors' => ['author_id']]]);
    optionForm('2', 'Excluded')->assertOk()->assertJsonStructure(['result' => ['errors' => ['author_id']]]);
    expect(User::count())->toBe(3)->and(User::findOrFail(2)->name)->toBe('Grace');
});

it('honors a gate denial even with a custom option creator', function (): void {
    Gate::before(static fn (?object $user, string $ability): ?bool => $ability === 'create' ? false : null);
    registerPostForm([$this->author->createOptionForm([TextInput::make('name')])
        ->createOptionUsing(static fn (): never => throw new LogicException('Denied creator ran.'))]);

    optionForm(value: null, name: 'Denied')->assertNotFound();
});

/** @return array<int, ?string> */
function links(): array
{
    return DB::table('post_tag')->where('post_id', 1)->orderBy('tag_id')->pluck('role', 'tag_id')->all();
}

function linkTags(Post $post, int $count): void
{
    $ids = range(6, 5 + $count);
    DB::table('tags')->insert(array_map(static fn (int $id): array => ['id' => $id, 'name' => "Additional tag {$id}", 'active' => true, 'allowed' => true], $ids));
    $post->tags()->attach($ids, ['role' => 'reader']);
}

it('creates, fills, replaces and clears authorized links without deleting records or changing inaccessible pivots', function (): void {
    registerPostForm([$this->author, $this->tags]);
    submitPost($this->case['create'])->assertOk()->assertJsonMissingPath('errors');
    $post = Post::sole();
    expect($post->author_id)->toBe(1)->and(links())->toBe([1 => 'editor', 2 => 'editor']);

    $post->tags()->attach($this->case['protectedTags'], ['role' => 'reader']);
    $form = $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0');
    expect($form['props']['state']['author_id'])->toBe('1')
        ->and($form['props']['state']['tags'])->toEqualCanonicalizing(['1', '2'])
        ->and($form['schema'][0]['props']['optionLabels'][1])->toBe('Ada (ada@example.test)')
        ->and($form['schema'][1]['props']['optionLabels'])->toEqual([1 => 'Amber', 2 => 'Blue']);

    submitPost($this->case['edit'])->assertOk()->assertJsonMissingPath('errors');
    expect($post->refresh()->author_id)->toBe(2)->and(links())->toBe([2 => 'editor', 3 => 'editor', 4 => 'reader', 5 => 'reader']);

    submitPost($this->case['clear'])->assertOk()->assertJsonMissingPath('errors');
    expect($post->refresh()->author_id)->toBeNull()->and(links())->toBe([4 => 'reader', 5 => 'reader'])
        ->and(User::count())->toBe(3)->and(Tag::count())->toBe(5);
});

it('keeps selections scoped to their owned repeater item', function (): void {
    DB::table('posts')->insert([['parent_id' => null, 'author_id' => 1], ['parent_id' => 1, 'author_id' => 2]]);
    registerPostForm([Repeater::make('replies')->relationship()->schema([$this->author, $this->tags])]);

    $state = $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.state');
    $item = $state['replies'][0];
    expect($state["replies.{$item}.author_id"])->toBe('2');
    $state["replies.{$item}.author_id"] = '1';
    $state["replies.{$item}.tags"] = ['1', '2'];
    submitPost($state)->assertOk()->assertJsonStructure(['submitted']);
    expect(Post::findOrFail(2)->author_id)->toBe(1)
        ->and(Post::findOrFail(2)->tags()->pluck('tags.id')->all())->toEqualCanonicalizing([1, 2])
        ->and(links())->toBe([]);
});

it('detects concurrent changes to pivot links even when the parent attributes are unchanged', function (): void {
    DB::table('posts')->insert(['author_id' => 1]);
    Post::sole()->tags()->attach(1);
    Panel::make('admin')->pages([Page::make('post')->content([
        Form::make('form')->subject(static fn (): Post => Post::sole())
            ->persistence(ModelPersistence::make()->authorizeUsing(static fn (): bool => true))
            ->protectAgainstConflicts()->schema([$this->tags]),
    ])])->register();

    $baseline = $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.editBaseline');
    Post::sole()->tags()->attach(2);
    $this->postJson('/admin/post', [
        'component' => 'form', 'method' => 'submit', 'editBaseline' => $baseline, 'state' => ['tags' => ['3']],
    ])->assertOk()->assertJsonPath('conflict.fields.0.path', 'tags');
    expect(array_keys(links()))->toBe([1, 2]);
});

it('passes typed keys to a custom saver and respects its foreign key on creation', function (): void {
    registerPostForm([$this->author, $this->tags], ModelPersistence::make()->authorizeUsing(static fn (): bool => true)
        ->saveUsing(static function (array $data): Post {
            expect($data)->toBe(['author_id' => 1, 'tags' => [1, 2]]);
            $post = new Post;
            $post->author_id = 2;
            $post->save();

            return $post;
        }));

    submitPost($this->case['create'])->assertOk()->assertJsonStructure(['submitted']);
    expect(Post::sole()->author_id)->toBe(2)->and(links())->toBe([1 => 'editor', 2 => 'editor']);
});

it('rejects pivot data that could redirect the association', function (): void {
    registerPostForm([$this->tags->pivotData(['tag_id' => 4])]);
    $this->withoutExceptionHandling();

    expect(fn (): TestResponse => submitPost(['tags' => ['1']]))->toThrow(LogicException::class, 'pivotData');
    expect(Post::count())->toBe(0)->and(links())->toBe([]);
});

it('resolves search and starting options together when the dependency changes', function (): void {
    DB::table('posts')->insert(['title' => 'list']);
    registerPostForm([TextInput::make('title')->live(), $this->author->searchable(Expression::state('title')->is('search'))]);

    foreach (['list', 'search', 'list'] as $mode) {
        DB::table('posts')->update(['title' => $mode]);
        $field = $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.1');
        expect($field['props']['searchable'])->toBe($mode === 'search')
            ->and($field['props']['searchesPages'])->toBeTrue()
            ->and($field['props']['options'])->toBe([])
            ->and($field['expressions'] ?? [])->not->toHaveKey('searchable');
        optionsPage('form.author_id')->assertOk()->assertJsonCount($mode === 'search' ? 0 : 2, 'result.options');
        optionsPage('form.author_id', 'navy')->assertStatus($mode === 'search' ? 200 : 422);
    }
});

it('limits preloaded choices after authorization and searches across the configured columns', function (): void {
    registerPostForm([$this->author, $this->tags]);
    $fields = $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema');
    expect($fields[0]['props']['options'])->toBe([])->and($fields[0]['props']['searchesPages'])->toBeTrue()
        ->and($fields[1]['props']['options'])->toBe([])->and($fields[1]['props']['searchesPages'])->toBeTrue();

    optionsPage('form.author_id')->assertOk()->assertExactJson(['result' => ['options' => [], 'hasMore' => false]]);
    optionsPage('form.author_id', $this->case['search'])->assertOk()->assertExactJson(['result' => ['options' => $this->case['results'], 'hasMore' => false]]);
    $first = optionsPage('form.tags')->assertOk()->assertJsonPath('result.hasMore', true);
    $next = optionsPage('form.tags', page: 2)->assertOk()->assertJsonPath('result.hasMore', false);
    expect(array_column($first->json('result.options'), 'value'))->toBe($this->case['preload'])
        ->and(array_column($next->json('result.options'), 'value'))->toBe($this->case['preloadNextPage']);
    optionsPage('form.tags', 'Amb')->assertOk()->assertExactJson(['result' => ['options' => [['value' => '1', 'label' => 'Amber']], 'hasMore' => false]]);
});

it('replaces relationship settings and lets an explicit starting list override preload', function (): void {
    registerPostForm([
        $this->author->relationship(static fn (): string => 'author', static fn (): string => 'email')
            ->getOptionLabelFromRecordUsing(null)->searchable(false),
        $this->tags->preload(static fn (): bool => true)->options([1 => 'Featured']),
    ]);

    $fields = $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema');
    expect($fields[0]['props']['searchable'])->toBeFalse()
        ->and($fields[1]['props']['searchesServer'])->toBeFalse()
        ->and($fields[1]['props']['options'])->toBe([['value' => '1', 'label' => 'Featured']]);
    expect(array_column(optionsPage('form.author_id')->assertOk()->json('result.options'), 'label'))->toBe(['ada@example.test', 'navy@example.test']);
});

it('loads all selected labels in one query without exposing denied names', function (): void {
    Panel::make('admin')->pages([Page::make('post')->content([
        Form::make('form')->subject(Post::class)->schema([$this->tags->preload(false)->default(['1', '2', '3', '4', '5'])]),
    ])])->register();

    DB::enableQueryLog();
    $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.optionLabels', [1 => 'Amber', 2 => 'Blue', 3 => 'Coral', 4 => '4', 5 => '5']);
    expect(collect(DB::getQueryLog())->filter(static fn (array $entry): bool => str_contains($entry['query'], 'tags')))->toHaveCount(1);
});

it('rejects relationship settings without a relationship before resolving callbacks', function (): void {
    $field = Select::make('author_id')->preload(static fn (): never => throw new LogicException('Unexpected callback'));
    expect(fn () => $field->validate())->toThrow(LogicException::class, 'require relationship()');
    $field->preload(false)->forceSearchCaseInsensitive(false)->validate();
    $field->relationship('author')->authorizeOptionUsing(static fn (): bool => true);
    expect(fn () => $field->validate())->toThrow(LogicException::class, 'title attribute');
    $field->getOptionLabelFromRecordUsing(static fn (User $record): string => $record->name)->validate();
});

it('infers `multiple()` from a `BelongsToMany` relationship ', function (): void {
    DB::table('posts')->insert(['id' => 1]);
    registerPostForm([Select::make('tags')->relationship(titleAttribute: 'name')->authorizeOptionUsing(static fn (Tag $record): bool => (bool) $record->allowed)]);
    $field = $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0');
    expect($field['props']['multiple'])->toBeTrue()
        ->and($field['props']['searchable'])->toBeTrue();
    submitPost(['tags' => ['1', '4']])->assertOk()->assertJsonStructure(['errors' => ['tags']]);
    submitPost(['tags' => ['1', '2']])->assertOk()->assertJsonStructure(['submitted']);
    expect(links())->toBe([1 => null, 2 => null]);
});

it('rejects a `multiple()` setting that contradicts the relationship', function (Select $select): void {
    registerPostForm([$select->preload()->authorizeOptionUsing(static fn (): bool => true)]);
    $this->withoutExceptionHandling();
    expect(fn (): TestResponse => optionsPage('form.' . $select->getName()))->toThrow(LogicException::class, 'must declare');
})->with([
    'single `BelongsToMany`' => fn (): Select => Select::make('tags')->multiple(false)->relationship(titleAttribute: 'name'),
    'multiple `BelongsTo`' => fn (): Select => Select::make('author_id')->multiple()->relationship('author', 'name'),
]);

it('requires explicit authorization even when the options query is restricted', function (): void {
    expect(static fn () => registerPostForm([
        Select::make('author_id')->relationship('author', 'name', modifyQueryUsing: static fn (Builder $query): Builder => $query->where('allowed', true)),
    ]))->toThrow(LogicException::class, 'authorizeOptionUsing');
});

it('does not accept forged, denied or disabled options or partially save a valid sibling', function (): void {
    registerPostForm([
        TextInput::make('title'),
        $this->author->disableOptionWhen(static fn (string $value): bool => $value === '1'),
        $this->tags->disableOptionWhen(static fn (string $value): bool => $value === '3'),
    ]);
    DB::table('posts')->insert(['title' => 'Original', 'author_id' => 2]);
    Post::sole()->tags()->attach(1, ['role' => 'reader']);

    foreach ([...$this->case['invalid'], $this->case['create'], $this->case['edit']] as $state) {
        $field = $state['author_id'] === '2' ? 'tags' : 'author_id';
        submitPost(['title' => 'Changed', ...$state])->assertOk()->assertJsonStructure(['errors' => [$field]]);
        expect(Post::sole()->title)->toBe('Original')->and(Post::sole()->author_id)->toBe(2)->and(links())->toBe([1 => 'reader']);
    }
});

it('fills and saves a custom `Association` field without treating its name as a column', function (): void {
    DB::table('posts')->insert(['author_id' => 1]);
    $field = AuthorInput::make('writer');
    $field->source = $this->author;
    registerPostForm([$field]);

    $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.state.writer', '1');
    submitPost(['writer' => '3'])->assertOk()->assertJsonStructure(['errors' => ['writer']]);
    submitPost(['writer' => '2'])->assertOk()->assertJsonMissingPath('errors');
    expect(Post::sole()->author_id)->toBe(2);
});

it('does not expose or clear an inaccessible author when saving the post', function (): void {
    DB::table('posts')->insert(['author_id' => 3]);
    registerPostForm([TextInput::make('title'), $this->author]);

    $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state.author_id', null)->assertDontSee('Eve');
    submitPost(['title' => 'Changed', 'author_id' => null])->assertOk()->assertJsonMissingPath('errors');
    expect(Post::sole()->title)->toBe('Changed')->and(Post::sole()->author_id)->toBe(3);
});

it('leaves excluded and disabled associations untouched when a sibling changes', function (): void {
    DB::table('posts')->insert(['author_id' => 1]);
    Post::sole()->tags()->attach(1, ['role' => 'reader']);
    registerPostForm([TextInput::make('title'), $this->author->submitted(false), $this->tags->disabled()]);

    submitPost(['title' => 'Changed', ...$this->case['edit']])->assertOk()->assertJsonMissingPath('errors');
    expect(Post::sole()->title)->toBe('Changed')->and(Post::sole()->author_id)->toBe(1)->and(links())->toBe([1 => 'reader']);
});

it('withholds oversized selections from the browser and the saver even with `submittedWhenDisabled()`', function (bool $picker): void {
    $case = $this->case['oversized'];
    DB::table('posts')->insert(['title' => 'Original']);
    linkTags(Post::sole(), $case['count']);
    $original = links();
    $locked = Expression::state('title')->is('Locked');
    $tags = $picker ? ModalTableSelect::make('tags')->tableConfiguration(TagsTable::class) : Select::make('tags');
    registerPostForm([
        TextInput::make('title'),
        $tags->relationship(titleAttribute: 'name')->authorizeOptionUsing(static fn (): bool => true)
            ->searchable(false)->required()->disabled($locked)->submittedWhenDisabled()
            ->fillUsing(static fn (array $state): array => $state ?: ['1'])
            ->helperText(Expression::when($locked, 'Locked', 'Choose tags'))
            ->pivotData(static fn (): never => throw new LogicException('Unexpected pivot write')),
    ], ModelPersistence::make()->authorizeUsing(static fn (): bool => true)
        ->saveUsing(static function (Post $record, array $data): Post {
            expect($data)->toBe(['title' => 'Changed']);
            $record->title = $data['title'];
            $record->save();

            return $record;
        }));

    $form = $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()->assertDontSee('Additional tag')->json('props.page.schema.0');
    $field = $form['schema'][1];
    expect($form['props']['state']['tags'])->toBe($case['state'])
        ->and($field['props']['optionLabels'])->toBe([])
        ->and($field['props']['disabled'])->toBeTrue()
        ->and($field['props']['multiple'])->toBeTrue()
        ->and($field['props']['helperText'])->toBe($case['helperText'])
        ->and($field['expressions'] ?? [])->not->toHaveKey('disabled')->not->toHaveKey('helperText');

    submitPost($case['forged'])->assertOk()->assertJsonPath('submitted.state.tags', $case['state']);
    expect(Post::sole()->title)->toBe('Changed')->and(links())->toBe($original);
})->with([false, true]);

it('saves other attributes when a relationship built with `fromAttribute()` exceeds the limit after loading', function (): void {
    DB::table('posts')->insert(['title' => 'Original']);
    linkTags(Post::sole(), 100);
    registerPostForm([
        TextInput::make('title'),
        Select::fromAttribute(PostAttribute::Tags)->multiple()->relationship(titleAttribute: 'name')->authorizeOptionUsing(static fn (): bool => true),
    ]);
    $draft = $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.state');
    expect($draft['tags'])->toHaveCount(100);

    Post::sole()->tags()->attach(1, ['role' => 'reader']);
    $original = links();
    $draft['title'] = 'Changed';
    submitPost($draft)->assertOk()->assertJsonStructure(['submitted']);
    expect(Post::sole()->title)->toBe('Changed')->and(links())->toBe($original);
});

it('stops after 101 authorized keys even when it must read past the first batch', function (): void {
    DB::table('posts')->insert(['id' => 1]);
    linkTags(Post::sole(), 200);
    $checks = 0;
    registerPostForm([Select::make('tags')->relationship(titleAttribute: 'name')
        ->authorizeOptionUsing(static function (Tag $record) use (&$checks): bool {
            $checks++;

            return $record->getKey() >= 26;
        })]);

    app()->setLocale('ar');
    $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state.tags', null)
        ->assertJsonPath('props.page.schema.0.schema.0.props.helperText', 'لا يمكنك تعديل أكثر من 100 رابط هنا. ستبقى هذه الروابط كما هي عند حفظ التغييرات الأخرى.');
    expect($checks)->toBe(121);
});

it('counts distinct authorized links within the options query and still rejects 101 submitted values', function (): void {
    DB::table('posts')->insert(['title' => 'Original']);
    linkTags(Post::sole(), 100);
    Post::sole()->tags()->attach([4, 5], ['role' => 'reader']);
    $original = links();
    registerPostForm([TextInput::make('title'), $this->tags->relationship('tags', 'name', static fn (Builder $query) => $query
        ->where('active', true)->unionAll(Tag::query()->where('active', true))->orderBy('id'))]);

    $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonCount(100, 'props.page.schema.0.props.state.tags')
        ->assertJsonPath('props.page.schema.0.schema.1.props.disabled', false);
    submitPost(['title' => 'Changed', 'tags' => array_map(strval(...), [1, ...range(6, 105)])])->assertOk()->assertJsonStructure(['errors' => ['tags']]);
    expect(Post::sole()->title)->toBe('Original')->and(links())->toBe($original);
    submitPost(['title' => 'Changed', 'tags' => ['6']])->assertOk()->assertJsonStructure(['submitted']);
    expect(links())->toBe([4 => 'reader', 5 => 'reader', 6 => 'editor']);
});

it('preserves links when a live update makes an editable selection read-only before it shrinks', function (bool $partial): void {
    DB::table('posts')->insert(['title' => 'Original']);
    Post::sole()->tags()->attach([1, 2], ['role' => 'reader']);
    registerPostForm([TextInput::make('title')->live()->partiallyRenderAfterStateUpdated($partial), $this->tags]);
    $draft = $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.state');
    expect($draft['tags'])->toHaveCount(2);

    linkTags(Post::sole(), 99);
    $draft['title'] = 'Changed';
    $update = $this->postJson('/admin/post', [
        'component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['title'], 'state' => $draft,
    ])->assertOk()->assertJsonPath('schema.1.props.disabled', true)->assertJsonPath('state.tags', null);

    Post::sole()->tags()->detach(104);
    $remaining = links();
    $draft = [...$draft, ...$update->json('state')];
    $this->postJson('/admin/post', [
        'component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['title'], 'state' => $draft,
    ])->assertOk()->assertJsonPath('schema.1.props.disabled', false)->assertJsonCount(100, 'state.tags');

    submitPost($draft)->assertOk()->assertJsonStructure(['submitted']);
    expect(Post::sole()->title)->toBe('Changed')->and(links())->toBe($remaining);
})->with([true, false]);

it('refreshes a selection that becomes read-only on an invalid submit without pending edits', function (): void {
    DB::table('posts')->insert(['title' => 'Original']);
    Post::sole()->tags()->attach([1, 2], ['role' => 'reader']);
    registerPostForm([TextInput::make('title')->required(), $this->tags]);
    $draft = $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.state');

    linkTags(Post::sole(), 99);
    $draft['title'] = '';
    submitPost($draft)->assertOk()->assertJsonStructure(['errors' => ['title'], 'state' => ['tags']])
        ->assertJsonPath('state.tags', null)->assertJsonPath('schema.1.props.disabled', true);
});

it('does not treat a stale read-only draft as an explicit clear when the selection becomes editable', function (): void {
    $case = $this->case['oversized'];
    DB::table('posts')->insert(['title' => 'Original']);
    linkTags(Post::sole(), $case['count']);
    registerPostForm([TextInput::make('title'), $this->tags]);

    $draft = $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.state');
    optionsPage('form.tags', 'Additional')->assertOk()->assertExactJson(['result' => ['options' => [], 'hasMore' => false]]);
    Post::sole()->tags()->detach(106);
    $remaining = links();
    $draft['title'] = 'Changed';
    submitPost($draft)->assertOk()->assertJsonCount($case['remaining'], 'submitted.state.tags');
    expect(Post::sole()->title)->toBe('Changed')->and(links())->toBe($remaining);

    submitPost(['title' => 'Changed', 'tags' => []])->assertOk()->assertJsonStructure(['submitted']);
    expect(links())->toBe([]);
});

it('does not let a forged `null` bypass a required selection', function (): void {
    DB::table('posts')->insert(['title' => 'Original']);
    registerPostForm([TextInput::make('title'), $this->tags->required()]);

    submitPost(['title' => 'Changed', 'tags' => null])->assertOk()->assertJsonStructure(['errors' => ['tags']]);
    expect(Post::sole()->title)->toBe('Original');
});

it('rechecks the link limit inside the transaction after the parent is saved', function (): void {
    DB::table('posts')->insert(['title' => 'Original']);
    linkTags(Post::sole(), 100);
    $original = links();
    Post::updated(static function (Post $post): void {
        expect(DB::transactionLevel())->toBeGreaterThan(0);
        $post->tags()->attach(1, ['role' => 'manager']);
    });
    registerPostForm([TextInput::make('title'), $this->tags]);

    submitPost(['title' => 'Changed', 'tags' => ['2', '6']])->assertOk()->assertJsonPath('submitted.state.tags', null);
    expect(Post::sole()->title)->toBe('Changed')->and(links())->toBe([1 => 'manager'] + $original);
});

it('rechecks authorization after validation inside the save transaction', function (): void {
    $revoked = false;
    registerPostForm([$this->author, $this->tags], ModelPersistence::make()->authorizeUsing(static fn (): bool => true)
        ->mutateDataBeforeCreateUsing(static function (array $data) use (&$revoked): array {
            $revoked = true;
            DB::table('tags')->where('id', 2)->update(['allowed' => false]);

            return $data;
        }));

    submitPost($this->case['create'])->assertOk()->assertJsonStructure(['errors' => ['tags']]);
    expect($revoked)->toBeTrue()->and(Post::count())->toBe(0)->and(links())->toBe([])->and(Tag::findOrFail(2)->allowed)->toBe(1);
});

it('respects `withTrashed()` in bounded choices and label lookups', function (): void {
    DB::statement('alter table users add column deleted_at text');
    DB::table('users')->where('id', 1)->update(['deleted_at' => '2025-01-01']);
    registerPostForm([$this->author->relationship('archivedAuthor', 'name', static fn (Builder $query) => $query->limit(1))->preload()]);
    submitPost(['author_id' => '1'])->assertJsonStructure(['submitted']);
    $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.optionLabels.1', 'Ada (ada@example.test)');
});

it('looks up labels and links inside the ordered query window', function (): void {
    registerPostForm([$this->tags->relationship('tags', 'name', static fn (Builder $query) => $query
        ->select('tags.*')->selectRaw('lower(name) as sort_name')->orderBy('sort_name')->offset(1)->limit(1))]);
    optionsPage('form.tags', 'l')->assertOk()->assertExactJson(['result' => ['options' => [['value' => '2', 'label' => 'Blue']], 'hasMore' => false]]);
    optionsPage('form.tags')->assertOk()->assertExactJson(['result' => ['options' => [['value' => '2', 'label' => 'Blue']], 'hasMore' => false]]);
    submitPost(['tags' => ['1']])->assertJsonStructure(['errors' => ['tags']]);
    submitPost(['tags' => ['2']])->assertJsonStructure(['submitted']);
    $form = $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0');
    expect($form['props']['state']['tags'])->toBe(['2'])
        ->and($form['schema'][0]['props']['optionLabels'])->toBe([2 => 'Blue']);
    submitPost(['tags' => []])->assertJsonStructure(['submitted']);
    expect(links())->toBe([]);
});

it('pages a union modifier once per record in its own order', function (): void {
    registerPostForm([Select::make('tags')->multiple()->searchable(false)->optionsLimit(2)
        ->relationship(titleAttribute: 'name', modifyQueryUsing: static fn (Builder $query) => $query->unionAll(Tag::query())->orderByDesc('id'))
        ->authorizeOptionUsing(static fn (Tag $record): bool => (bool) $record->allowed)]);

    $first = optionsPage('form.tags')->assertOk()->assertJsonPath('result.hasMore', true);
    $next = optionsPage('form.tags', page: 2)->assertOk()->assertJsonPath('result.hasMore', false);
    expect(array_column($first->json('result.options'), 'value'))->toBe(['5', '3'])
        ->and(array_column($next->json('result.options'), 'value'))->toBe(['2', '1']);
    submitPost(['tags' => ['1', '5']])->assertJsonStructure(['submitted']);
    $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.optionLabels', [5 => 'Expired', 1 => 'Amber']);
});

it('refuses ambiguous pivot updates when only one role is manageable', function (): void {
    DB::statement('drop table post_tag');
    DB::statement('create table post_tag (post_id integer, tag_id integer, role text)');
    DB::table('posts')->insert(['id' => 1]);
    Post::first()->tags()->attach(1, ['role' => 'reviewer']);
    Post::first()->tags()->attach(1, ['role' => 'reader']);
    registerPostForm([$this->tags->relationship('reviewers', 'name')]);
    $this->withoutExceptionHandling();
    expect(fn (): TestResponse => submitPost(['tags' => ['1']]))->toThrow(MultipleRecordsFoundException::class);
    expect(DB::table('post_tag')->orderBy('role')->pluck('role')->all())->toBe(['reader', 'reviewer']);
});

it('keeps relationship scopes and qualified pivot restrictions when selecting and clearing', function (): void {
    DB::table('posts')->insert([['id' => 1], ['id' => 2]]);
    Post::first()->tags()->attach([1, 5], ['role' => 'reviewer']);
    Post::first()->tags()->attach(2, ['role' => 'reader']);
    Post::find(2)->tags()->attach(1, ['role' => 'reviewer']);
    registerPostForm([$this->tags->relationship('reviewers', 'name')->searchable(false)]);
    $form = $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0');
    expect($form['props']['state']['tags'])->toBe(['1'])
        ->and(array_column($form['schema'][0]['props']['options'], 'value'))->not->toContain('5');
    submitPost(['tags' => ['5']])->assertJsonStructure(['errors' => ['tags']]);
    submitPost(['tags' => []])->assertJsonStructure(['submitted']);
    expect(links())->toBe([2 => 'reader', 5 => 'reviewer'])
        ->and(DB::table('post_tag')->where('post_id', 2)->pluck('tag_id')->all())->toBe([1]);
});

it('rejects ungrouped pivot alternatives before they can change another parent', function (): void {
    DB::table('posts')->insert([['id' => 1], ['id' => 2]]);
    Post::first()->tags()->attach(1, ['role' => 'reviewer']);
    Post::find(2)->tags()->attach(2, ['role' => 'editor']);
    registerPostForm([$this->tags->relationship('contributors', 'name')]);
    $this->withoutExceptionHandling();
    expect(fn (): TestResponse => submitPost(['tags' => []]))->toThrow(LogicException::class, 'orWherePivot');
    expect(DB::table('post_tag')->count())->toBe(2);
});

it('preserves distinct string keys when adding to an existing selection', function (): void {
    DB::statement('create table codes (id text primary key, name text)');
    DB::statement('create table code_post (post_id integer, code_id text)');
    DB::table('codes')->insert([['id' => '1', 'name' => 'One'], ['id' => '01', 'name' => 'Zero one']]);
    DB::table('posts')->insert(['id' => 1]);
    Post::sole()->codes()->attach('1');
    registerPostForm([Select::make('codes')->multiple()->relationship(titleAttribute: 'name')->authorizeOptionUsing(static fn (): bool => true)]);
    submitPost(['codes' => ['1', '01']])->assertOk()->assertJsonStructure(['submitted']);
    expect(DB::table('code_post')->orderBy('code_id')->pluck('code_id')->all())->toBe(['01', '1']);
});

it('rolls back a cancelled custom pivot save and preserves links outside the pivot scope', function (): void {
    DB::table('posts')->insert(['author_id' => 1]);
    Post::sole()->tags()->attach(1, ['role' => 'editor']);
    Post::sole()->tags()->attach(2, ['role' => 'reader']);
    registerPostForm([$this->author, $this->tags->relationship('editors', 'name')]);
    $this->get('/admin/post', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.state.tags', ['1']);
    PostTag::saving(static fn (PostTag $link): bool => $link->tag_id !== 3);
    $this->withoutExceptionHandling();
    expect(fn (): TestResponse => submitPost(['author_id' => '2', 'tags' => ['3']]))->toThrow(SaveRejectedException::class);
    expect(Post::sole()->author_id)->toBe(1)->and(links())->toBe([1 => 'editor', 2 => 'reader']);
    submitPost(['author_id' => '2', 'tags' => []])->assertOk()->assertJsonStructure(['submitted']);
    expect(links())->toBe([2 => 'reader']);
});

it('rolls back the parent and earlier pivot writes if a later attachment fails', function (): void {
    DB::statement("create trigger reject_tag before insert on post_tag when new.tag_id = 3 begin select raise(abort, 'Attachment failed'); end");
    DB::table('posts')->insert(['author_id' => 1]);
    Post::sole()->tags()->attach(1, ['role' => 'reader']);
    registerPostForm([$this->author, $this->tags]);
    $this->withoutExceptionHandling();

    expect(fn (): TestResponse => submitPost($this->case['edit']))->toThrow(QueryException::class, 'Attachment failed');
    expect(Post::sole()->author_id)->toBe(1)->and(links())->toBe([1 => 'reader']);
});

it('excludes the current record from both choices and submitted values with `ignoreRecord`', function (): void {
    DB::table('posts')->insert([['title' => 'Child'], ['title' => 'Parent']]);
    registerPostForm([
        Select::make('parent_id')->relationship('parent', 'title', ignoreRecord: true)->authorizeOptionUsing(static fn (): bool => true),
    ]);

    optionsPage('form.parent_id')->assertOk()->assertJsonPath('result.options', [['value' => '2', 'label' => 'Parent']]);
    submitPost(['parent_id' => '1'])->assertOk()->assertJsonStructure(['errors' => ['parent_id']]);
    submitPost(['parent_id' => '2'])->assertOk()->assertJsonMissingPath('errors');
    expect(Post::findOrFail(1)->parent_id)->toBe(2);
});
