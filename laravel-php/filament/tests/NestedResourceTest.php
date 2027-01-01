<?php

namespace NestedResources;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ReplicateAction;
use Filament\Agents\ResourceTools;
use Filament\Attribute;
use Filament\Contracts\HasAttribute;
use Filament\Forms\Components\TextInput;
use Filament\Http\JsonApi;
use Filament\Panel;
use Filament\Resources\Api;
use Filament\Resources\Attribute as ResourceAttribute;
use Filament\Resources\DataSource;
use Filament\Resources\Filters\TrashedFilter;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ManageRecords;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Resources\Pages\RecordPage;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Tools\Request as ToolRequest;
use LogicException;

use function Filament\Testing\page;

class Course extends Model
{
    public $timestamps = false;

    /** @return HasMany<Lesson, $this> */
    public function lessons(): HasMany
    {
        return $this->hasMany(Lesson::class);
    }

    /** @return BelongsToMany<Instructor, $this> */
    public function instructors(): BelongsToMany
    {
        return $this->belongsToMany(Instructor::class);
    }
}

class Lesson extends Model
{
    use SoftDeletes;

    public $timestamps = false;

    /** @return BelongsTo<Course, $this> */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /** @return HasMany<Exercise, $this> */
    public function exercises(): HasMany
    {
        return $this->hasMany(Exercise::class);
    }
}

class TextCourse extends Course
{
    protected $table = 'text_courses';

    protected $keyType = 'string';

    public $incrementing = false;

    /** @return HasMany<Lesson, $this> */
    public function lessons(): HasMany
    {
        return $this->hasMany(Lesson::class, 'course_id');
    }
}

class Exercise extends Model
{
    public $timestamps = false;

    /** @return BelongsTo<Lesson, $this> */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }
}

class Instructor extends Model
{
    public $timestamps = false;

    /** @return BelongsToMany<Course, $this> */
    public function courses(): BelongsToMany
    {
        return $this->belongsToMany(Course::class);
    }
}

enum LessonAttribute: string implements HasAttribute
{
    case Title = 'title';

    public function getAttribute(): Attribute
    {
        return Attribute::make($this)->rules(['required', 'string']);
    }
}

class LessonResource extends Resource
{
    protected ?string $model = Lesson::class;

    protected ?string $parentResource = CourseResource::class;

    protected ?string $recordTitleAttribute = 'title';

    public function configureForm(Schema $schema): Schema
    {
        return $schema->components([TextInput::make('title')->required()]);
    }
}

class CourseResource extends Resource
{
    protected ?string $model = Course::class;

    protected ?string $recordTitleAttribute = 'name';
}

beforeEach(function (): void {
    DB::statement('create table courses (id integer primary key, name text, locked integer default 0)');
    DB::statement('create table lessons (id integer primary key, course_id integer, title text, deleted_at datetime null)');
    DB::statement('create table exercises (id integer primary key, lesson_id integer, prompt text)');
    DB::statement('create table instructors (id integer primary key, name text)');
    DB::statement('create table course_instructor (course_id integer, instructor_id integer)');
    (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();

    $this->cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/nested-resources.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::table('courses')->insert(array_map(static fn (array $course): array => [...$course, 'locked' => (int) $course['locked']], $this->cases['courses']));
    DB::table('lessons')->insert($this->cases['lessons']);
    DB::table('exercises')->insert($this->cases['exercises']);

    foreach ($this->cases['manyToMany']['instructors'] as $instructor) {
        DB::table('instructors')->insert(['id' => $instructor['id'], 'name' => $instructor['name']]);
        DB::table('course_instructor')->insert(['course_id' => $instructor['course'], 'instructor_id' => $instructor['id']]);
    }

    $this->actingAs(new GenericUser(['id' => 7]));
    $this->courses = CourseResource::make()
        ->table(Table::make()->columns([TextColumn::make('name')]))
        ->authorizeRecordUsing(static fn (Course $record): Response => $record->locked ? Response::deny('This course is locked.') : Response::allow())
        ->pages([
            'index' => ListRecords::route('/'),
            'edit' => EditRecord::route('/{record}/edit'),
        ])
        ->actions([EditAction::make()]);
    $this->lessons = LessonResource::make()
        ->table(Table::make()->columns([TextColumn::make('title')]))
        ->attributes(LessonAttribute::class)
        ->api(static fn (Api $api): Api => $api->create()->update()->delete())
        ->dataSource()
        ->actions([CreateAction::make(), EditAction::make(), DeleteAction::make()])
        ->pages([
            'index' => ListRecords::route('/'),
            'create' => CreateRecord::route('/create'),
            'view' => ViewRecord::route('/{record}'),
            'edit' => EditRecord::route('/{record}/edit'),
            'outline' => RecordPage::route('/{record}/outline')->title('Outline'),
        ]);
    $this->exercises = Resource::make(Exercise::class)
        ->table(Table::make()->columns([TextColumn::make('prompt')]))
        ->parentResource($this->lessons)
        ->pages(['index' => ListRecords::route('/'), 'edit' => EditRecord::route('/{record}/edit')])
        ->actions([EditAction::make()]);
});

function registerPanel(Resource ...$resources): Panel
{
    $panel = Panel::make('admin')->openApi()->resources($resources);
    $panel->register();

    return $panel;
}

it('registers nested pages under the parent record and keeps them out of navigation', function (): void {
    // A link check from a page outside the course can't open a lesson, and doesn't refuse the page.
    $lessons = $this->lessons;
    $this->courses->pages([
        'index' => ListRecords::route('/')->headerActions([Action::make('lesson')->url('/admin/courses/1/lessons/11/edit')->visible(static fn (): bool => $lessons->canAccessRecordPage('edit', Lesson::find(11)))]),
        'edit' => EditRecord::route('/{record}/edit'),
    ]);
    registerPanel($this->courses, $this->lessons);

    expect($this->lessons->getUrl(parameters: ['course' => 1], isAbsolute: false))->toBe('/admin/courses/1/lessons')
        ->and($this->lessons->getUrl('edit', ['course' => Course::find(1), 'record' => Lesson::find(12)], isAbsolute: false))->toBe('/admin/courses/1/lessons/12/edit')
        ->and(fn () => $this->lessons->getUrl('create'))->toThrow(LogicException::class, 'Supply the [course] parent');

    $navigation = json_encode($this->get('/admin/courses', ['X-Inertia' => 'true'])->assertOk()->json('props.panel.navigation'));
    expect($navigation)->toContain('Courses')->not->toContain('Lessons');

    $this->get('/admin/courses', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.headerActions.0.hidden', true);
});

it('reads, links and titles only the parent course records', function (): void {
    registerPanel($this->courses, $this->lessons, $this->exercises);

    foreach (['page', 'exercisePage', 'recordPage'] as $case) {
        $page = $this->get($this->cases[$case]['path'], ['X-Inertia' => 'true'])->assertOk()->json('props.page');
        expect(array_intersect_key($page, $this->cases[$case]))->toBe(array_diff_key($this->cases[$case], ['path' => true]));
    }

    $parameters = $this->get('/api/admin/openapi.json')->assertOk()->json("paths.{$this->cases['openApi']['path']}.get.parameters");
    expect(collect($parameters)->where('in', 'path')->pluck('name')->all())->toBe($this->cases['openApi']['parameters']);
});

it('links a lesson’s record sub-navigation under its course', function (): void {
    registerPanel($this->courses, $this->lessons->recordSubNavigation(['view', 'edit', 'outline']));
    $case = $this->cases['subNavigation'];

    $items = $this->get($case['path'], ['X-Inertia' => 'true'])->assertOk()->json('props.page.subNavigation.0.items');
    expect(array_column($items, 'url'))->toBe($case['urls'])
        ->and(array_column($items, 'active'))->toBe([false, false, true]);
});

it('refuses a lesson under the wrong course, a missing course or a course the user can no longer view', function (): void {
    registerPanel($this->courses, $this->lessons, $this->exercises);

    foreach ($this->cases['visits'] as $visit) {
        $response = $this->getJson($visit['path'], str_starts_with($visit['path'], '/api/') ? ['Accept' => JsonApi::MEDIA_TYPE] : ['X-Inertia' => 'true']);
        expect($response->status())->toBe($visit['status'], $visit['name']);

        if (isset($visit['lessons'])) {
            $data = $response->json('data');
            expect(array_map(intval(...), array_column(array_is_list($data) ? $data : [$data], 'id')))->toBe($visit['lessons'], $visit['name']);
        }
    }

    foreach ($this->cases['data'] as $request) {
        $response = $this->postJson($request['path'], []);
        expect($response->status())->toBe($request['status'], $request['name']);

        if (isset($request['lessons'])) {
            expect(array_map(intval(...), array_column($response->json('records'), 'key')))->toBe($request['lessons'], $request['name']);
        }
    }
});

it('offers agent tools that read and create lessons only under the course they name, as the API does', function (): void {
    registerPanel($this->courses, $this->lessons, $this->exercises);
    $cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/agent-tools.json'), true, flags: JSON_THROW_ON_ERROR)['nested'];
    $tools = collect(ResourceTools::make($cases['resources'])->getTools($cases['panel']))->keyBy(static fn (Tool $tool): string => $tool->name());
    $call = static fn (string $tool, array $arguments): array => json_decode((string) $tools[$tool]->handle(new ToolRequest($arguments)), true, flags: JSON_THROW_ON_ERROR);

    foreach ($cases['arguments'] as $case) {
        expect(array_keys(new ObjectSchema($tools[$case['tool']]->schema(new JsonSchemaTypeFactory))->toSchema()['properties']))->toBe($case['properties']);
    }

    foreach ($cases['calls'] as $case) {
        $result = $call($case['tool'], $case['arguments']);

        expect(isset($case['path']) ? $result : $result['errors'][0]['status'])
            ->toBe(isset($case['path']) ? $this->getJson($case['path'], ['Accept' => JsonApi::MEDIA_TYPE])->json() : (string) $case['status']);
    }

    foreach ($cases['creates'] as $case) {
        $result = $call('lessons_create', $case['arguments']);

        expect(isset($case['status']) ? $result['errors'][0]['status'] : $result['meta']['outcome'])->toBe(isset($case['status']) ? (string) $case['status'] : 'success')
            ->and(Lesson::where('title', $case['arguments']['attributes']['title'])->value('course_id'))->toBe($case['course'] ?? null);
    }
});

it('refuses agent tool writes with a string parent key that is not a path segment', function (): void {
    DB::statement('create table text_courses (id text primary key, name text)');
    DB::table('text_courses')->insert([['id' => 'north', 'name' => 'North'], ['id' => 'north/branch', 'name' => 'Branch'], ['id' => '', 'name' => 'Empty']]);
    $courses = Resource::make(TextCourse::class)->slug('courses');
    $lessons = Resource::make(Lesson::class)->slug('lessons')
        ->parentResource($courses->asParent()->relationship('lessons')->inverseRelationship('course'))
        ->attributes([ResourceAttribute::make('title')])
        ->actions([CreateAction::make()])
        ->api(Api::make()->create());
    registerPanel($courses, $lessons);
    $tool = ResourceTools::make(['lessons' => ['create']])->getTools('admin')[0];
    $call = static fn (string $course): array => json_decode((string) $tool->handle(new ToolRequest(['course' => $course, 'attributes' => ['title' => 'Tools']])), true, flags: JSON_THROW_ON_ERROR);
    $count = Lesson::count();

    foreach (['north/branch', ''] as $course) {
        expect($call($course)['errors'][0]['status'])->toBe('404')
            ->and(Lesson::count())->toBe($count);
    }

    expect($call('north')['meta']['outcome'])->toBe('success')
        ->and(Lesson::where('title', 'Tools')->value('course_id'))->toBe('north');
});

it('requires both ancestors when agent tools read a nested exercise', function (): void {
    $this->exercises->attributes([ResourceAttribute::make('prompt')])->api(Api::make());
    registerPanel($this->courses, $this->lessons, $this->exercises);
    $tool = ResourceTools::make(['exercises' => ['read']])->getTools('admin')[0];
    $schema = new ObjectSchema($tool->schema(new JsonSchemaTypeFactory))->toSchema();
    expect(array_keys($schema['properties']))->toBe(['course', 'lesson', 'key', 'fields']);

    foreach ([[1, 11], [2, 11], [2, 21], [1, 21]] as [$course, $lesson]) {
        $arguments = ['course' => (string) $course, 'lesson' => (string) $lesson, 'key' => '111'];
        $result = json_decode((string) $tool->handle(new ToolRequest($arguments)), true, flags: JSON_THROW_ON_ERROR);
        expect($result)->toBe($this->getJson("/api/admin/courses/{$course}/lessons/{$lesson}/exercises/111", ['Accept' => JsonApi::MEDIA_TYPE])->json());
    }
});

it('rechecks the course on every request after the user loses access', function (): void {
    registerPanel($this->courses, $this->lessons);
    $case = $this->cases['revoked'];
    $page = page($this, $case['path']);

    Course::whereKey($case['lock'])->update(['locked' => 1]);

    expect($page->fillForm(['title' => $case['title']])->submitForm()->response->status())->toBe($case['status'])
        ->and(Lesson::find(12)->title)->toBe($case['kept']);
});

it('creates lessons in the course from the page and the API, whatever else the input says', function (): void {
    registerPanel($this->courses, $this->lessons);

    foreach ($this->cases['creates'] as $case) {
        if (! str_starts_with($case['path'], '/api/')) {
            page($this, $case['path'])->fillForm(['title' => $case['title']])->submitForm()->assertHasNoFormErrors()->response
                ->assertJsonPath('actionSuccess.redirectUrl', url($case['redirect']));
        } else {
            $this->call('POST', $case['path'], server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: json_encode([
                'data' => ['type' => 'lessons', 'attributes' => ['title' => $case['title'], ...($case['attributes'] ?? [])]],
            ]))->assertStatus($case['status'] ?? 201);
        }

        expect(Lesson::where('title', $case['title'])->value('course_id'))->toBe($case['course'] ?? null, $case['name']);
    }
});

it('refuses an edit or delete that targets another course and a save that moves the lesson away', function (): void {
    $this->lessons->actions([
        CreateAction::make(),
        EditAction::make()
            ->mutateDataUsing(static fn (array $data): array => [...$data, 'course_id' => 2])
            ->after(static fn (Lesson $record) => $record->title === 'Away' ? $record->forceFill(['course_id' => 2])->save() : null),
        DeleteAction::make(),
    ]);
    registerPanel($this->courses, $this->lessons);
    $patch = fn (string $title) => $this->call('PATCH', '/api/admin/courses/1/lessons/11', server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: json_encode([
        'data' => ['type' => 'lessons', 'id' => '11', 'attributes' => ['title' => $title]],
    ]));

    $this->call('DELETE', '/api/admin/courses/2/lessons/11', server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE])->assertNotFound();

    // The save keeps the course whatever the submitted data names, and a hook that moves the lesson rolls the save back.
    $patch('Renamed')->assertOk();
    expect(Lesson::find(11)->only(['course_id', 'title']))->toBe(['course_id' => 1, 'title' => 'Renamed']);
    $patch('Away')->assertNotFound();
    expect(Lesson::find(11)->only(['course_id', 'title']))->toBe(['course_id' => 1, 'title' => 'Renamed']);
});

it('registers create and view pages together and opens each lesson only under its course', function (): void {
    $this->lessons->pages([
        'index' => ListRecords::route('/'),
        'create' => CreateRecord::route('/create'),
        'view' => ViewRecord::route('/{record}'),
        'edit' => EditRecord::route('/{record}/edit'),
    ]);
    registerPanel($this->courses, $this->lessons);

    $this->get('/admin/courses/1/lessons/create', ['X-Inertia' => 'true'])->assertOk();
    $this->get('/admin/courses/1/lessons/12', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.title', 'View Types - PHP');
    $this->getJson('/admin/courses/2/lessons/12')->assertNotFound();
});

it('refuses a course page that shares URLs with the lesson list', function (string $path): void {
    $this->courses->pages(['index' => ListRecords::route('/'), 'edit' => EditRecord::route('/{record}/edit'), 'clash' => RecordPage::route($path)]);

    expect(fn (): Panel => registerPanel($this->courses, $this->lessons))->toThrow(LogicException::class, 'overlaps');
})->with(['/archived/{record}', '/{record}/lessons']);

it('hides a denied exercise, refuses it when an ancestor is denied and refuses lessons when the course list is denied', function (): void {
    $this->exercises->authorizeRecordUsing(static fn (Exercise $record): bool => $record->getKey() !== 111);
    registerPanel($this->courses, $this->lessons, $this->exercises);

    $this->getJson('/admin/courses/1/lessons/11/exercises/111/edit')->assertNotFound();
    Course::whereKey(1)->update(['locked' => 1]);
    DB::table('exercises')->insert(['id' => 112, 'lesson_id' => 11, 'prompt' => 'Print']);
    $this->getJson('/admin/courses/1/lessons/11/exercises/112/edit')->assertForbidden();

    $this->courses->authorizeResourceUsing(static fn (): Response => Response::deny());
    $this->getJson('/admin/courses/2/lessons')->assertForbidden();
});

it('keeps a lesson in its course when the client names another course', function (): void {
    $this->lessons->attributes([ResourceAttribute::make('title'), ResourceAttribute::make('course_id')]);
    registerPanel($this->courses, $this->lessons);

    $this->call('POST', '/api/admin/courses/1/lessons', server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: json_encode([
        'data' => ['type' => 'lessons', 'attributes' => ['title' => 'Generics', 'course_id' => 2]],
    ]))->assertCreated();

    expect(Lesson::where('title', 'Generics')->value('course_id'))->toBe(1);
});

it('lists trashed lessons of the course only', function (): void {
    $this->lessons->table(Table::make()->columns([TextColumn::make('title')])->filters([TrashedFilter::make()]));
    registerPanel($this->courses, $this->lessons);
    Lesson::whereKey([12, 21])->delete();

    page($this, '/admin/courses/1/lessons')
        ->assertCountTableRecords(1)
        ->filterTable('trashed', ['value' => '1'])->assertCountTableRecords(2);
});

it('scopes data and embedded table requests to the course and links rows under it', function (): void {
    $lessons = $this->lessons->dataSource();
    $lessons->table(Table::make()->columns([TextColumn::make('title')])->recordUrl(static fn (Record $record): string => $lessons->getUrl('edit', ['record' => $record])));
    registerPanel($this->courses, $lessons);

    expect(array_column($this->postJson('/admin/_data/courses/2/lessons', [])->assertOk()->json('records'), 'key'))->toBe(['21']);
    $this->postJson('/admin/_data/courses/3/lessons', [])->assertForbidden();

    $table = $this->getJson('/admin/_schemas/resources/courses/1/lessons')->assertOk()->json('schema.0');
    expect(array_column($table['props']['records'], 'key'))->toBe(['11', '12'])
        ->and($this->postJson('/admin/_schemas/resources/courses/1/lessons', ['component' => $table['key'], 'method' => 'openRecord', 'arguments' => ['key' => '11']])->assertOk()->json('result'))
        ->toBe(url('/admin/courses/1/lessons/11/edit'));
});

it('links the lesson breadcrumb to the course relation page without a lesson list', function (): void {
    $this->courses->pages([
        'index' => ListRecords::route('/'),
        'edit' => EditRecord::route('/{record}/edit'),
        'lessons' => ViewRecord::route('/{record}/lessons'),
    ]);
    $this->lessons->pages(['edit' => EditRecord::route('/{record}/edit')]);
    registerPanel($this->courses, $this->lessons);

    $this->get($this->cases['relationPage']['path'], ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.breadcrumbs.2', $this->cases['relationPage']['breadcrumb']);
});

it('links the lesson breadcrumb to the course page that `page()` names, before the lesson list', function (): void {
    $this->courses->pages([
        'index' => ListRecords::route('/'),
        'edit' => EditRecord::route('/{record}/edit'),
        'syllabus' => ViewRecord::route('/{record}/syllabus'),
    ]);
    $this->lessons->parentResource($this->courses->asParent()->page($this->cases['namedPage']['page']));
    registerPanel($this->courses, $this->lessons);

    $this->get($this->cases['namedPage']['path'], ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.breadcrumbs.2', $this->cases['namedPage']['breadcrumb']);
});

it('passes the verified course to a nested data source and refuses a source that ignores it', function (): void {
    $notes = ['n1' => ['course' => 1, 'body' => 'Bring a laptop'], 'n2' => ['course' => 2, 'body' => 'Read chapter 1']];
    $source = DataSource::make('notes')
        ->records(static fn (?array $keys, Course $parentRecord): array => array_map(
            static fn (array $note): array => ['body' => $note['body']],
            array_filter($notes, static fn (array $note, string $key): bool => ($note['course'] === $parentRecord->getKey()) && (($keys === null) || in_array($key, $keys, true)), ARRAY_FILTER_USE_BOTH),
        ))
        ->createUsing(static function (array $data, Course $parentRecord) use (&$notes): Record {
            $notes['n3'] = ['course' => $parentRecord->getKey(), ...$data];

            return app(Record::class, ['key' => 'n3', 'attributes' => $data]);
        });
    $resource = Resource::fromSource($source)
        ->parentResource($this->courses)
        ->attributes([ResourceAttribute::make('body')])
        ->table(Table::make()->columns([TextColumn::make('body')]))
        ->actions([CreateAction::make()])
        ->api(Api::make()->create());
    $resource->pages(['index' => ListRecords::route('/')->headerActions([$resource->getAction('create')]), 'create' => CreateRecord::route('/create')]);
    registerPanel($this->courses, $resource);

    $this->get('/admin/courses/2/notes', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.headerActions.0.props.url', url('/admin/courses/2/notes/create'));

    expect(array_column($this->get('/api/admin/courses/2/notes')->assertOk()->json('data'), 'id'))->toBe(['n2']);
    $this->get('/api/admin/courses/2/notes/n1')->assertNotFound();
    $this->get('/api/admin/courses/3/notes')->assertForbidden();
    $this->call('POST', '/api/admin/courses/1/notes', server: ['CONTENT_TYPE' => JsonApi::MEDIA_TYPE], content: '{"data":{"type":"notes","attributes":{"body":"Install PHP"}}}')->assertCreated();
    expect($notes['n3']['course'])->toBe(1);

    $tools = collect(ResourceTools::make(['notes' => ['list', 'create']])->getTools('admin'))->keyBy(static fn (Tool $tool): string => $tool->name());

    foreach (['1', '2', '1'] as $course) {
        $result = json_decode((string) $tools['notes_list']->handle(new ToolRequest(['course' => $course])), true, flags: JSON_THROW_ON_ERROR);
        expect($result)->toBe($this->getJson("/api/admin/courses/{$course}/notes", ['Accept' => JsonApi::MEDIA_TYPE])->assertOk()->json());
    }

    $result = json_decode((string) $tools['notes_create']->handle(new ToolRequest(['course' => '2', 'attributes' => ['body' => 'Tools']])), true, flags: JSON_THROW_ON_ERROR);
    expect($result['meta']['outcome'])->toBe('success')->and($notes['n3']['course'])->toBe(2);

    $courses = $this->courses;
    $unscoped = Resource::fromSource(DataSource::make('notes')->records(static fn (): array => $notes))->parentResource($courses);
    expect(static fn () => Panel::make('studio')->resources([$courses, $unscoped])->register())->toThrow(LogicException::class, 'Request `$parentRecord`');
});

it('scopes a many-to-many nested resource to the current pivot membership', function (): void {
    $instructors = Resource::make(Instructor::class)
        ->table(Table::make()->columns([TextColumn::make('name')]))
        ->parentResource($this->courses->asParent()->inverseRelationship('courses'))
        ->pages(['index' => ListRecords::route('/'), 'create' => CreateRecord::route('/create'), 'edit' => EditRecord::route('/{record}/edit')])
        ->actions([CreateAction::make()->schema([TextInput::make('name')]), EditAction::make()->schema([TextInput::make('name')])]);
    registerPanel($this->courses, $instructors);
    $case = $this->cases['manyToMany'];

    $this->get($case['member'], ['X-Inertia' => 'true'])->assertOk();
    $this->getJson($case['other'])->assertNotFound();

    page($this, $case['create']['path'])->fillForm(['name' => $case['create']['name']])->submitForm()->assertHasNoFormErrors();
    expect(Instructor::where('name', $case['create']['name'])->sole()->courses->modelKeys())->toBe($case['create']['courses']);

    // Removing the link takes the instructor out of the course.
    DB::table('course_instructor')->where('instructor_id', $case['instructors'][0]['id'])->delete();
    $this->getJson($case['member'])->assertNotFound();
});

it('uses a custom relationship and inverse name', function (): void {
    $case = $this->cases['customNames'];
    $this->lessons->parentResource($this->courses->asParent()->relationship($case['relationship'])->inverseRelationship($case['inverse']));
    registerPanel($this->courses, $this->lessons);

    expect($this->lessons->getUrl('edit', [$case['inverse'] => 1, 'record' => 11], isAbsolute: false))->toBe($case['url']);
    $this->getJson($case['otherCourse'])->assertNotFound();
});

it('rejects a relationship that does not lead to the nested model or a parent missing from the panel', function (): void {
    $this->lessons->parentResource($this->courses->asParent()->relationship('instructors'));
    expect(fn (): Panel => registerPanel($this->courses, $this->lessons))->toThrow(LogicException::class, 'has-many or many-to-many relationship');

    $other = LessonResource::make()->pages([]);
    expect(fn () => Panel::make('studio')->resources([$other])->register())->toThrow(LogicException::class);
});

it('searches nested records only under the current page parent and links to them there', function (): void {
    $this->courses->attributes([ResourceAttribute::make('name')->searchable()])->globallySearchable();
    $this->lessons->attributes([ResourceAttribute::make('title')->searchable()])->globallySearchable();
    registerPanel($this->courses, $this->lessons);
    $request = ['component' => 'filament:globalSearch', 'method' => 'getResults', 'arguments' => ['search' => $this->cases['search']['term']]];

    foreach ($this->cases['search']['pages'] as $case) {
        $groups = $this->postJson($case['path'], $request)->assertOk()->json('result');
        expect(array_column($groups, 'resource'))->toBe($case['groups']);

        if (isset($case['lessons'])) {
            expect(array_map(static fn (array $result): array => array_intersect_key($result, ['title' => true, 'url' => true]), $groups[1]['results']))->toBe($case['lessons']);
        }
    }

    // A custom result URL can't move a lesson under another course, whichever page it opens.
    foreach (['/edit', ''] as $page) {
        $this->lessons->globalSearchResultUrl(static fn (Record $record): string => "/admin/courses/2/lessons/{$record->key}{$page}");
        expect(array_column($this->postJson('/admin/courses/1/lessons', $request)->assertOk()->json('result'), 'resource'))->toBe(['courses'], $page);
    }
});

it('lists the nested records of the parent record page that embeds their table', function (): void {
    $this->courses->pages([
        'index' => ListRecords::route('/'),
        'edit' => EditRecord::route('/{record}/edit')->content([$this->lessons->getTable()]),
    ]);
    registerPanel($this->courses, $this->lessons);

    foreach ($this->cases['embeddedTable'] as $case) {
        $records = $this->get($case['path'], ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.records');
        expect(array_column($records, 'key'))->toBe($case['lessons']);
    }
});

it('scopes a relation page on a nested record to that record and its parent, and never widens its access', function (): void {
    $case = $this->cases['relatedPage'];
    DB::table('exercises')->insert($case['exercise']);
    $this->exercises->pages([])
        ->table(Table::make()->columns([TextColumn::make('prompt')])->recordActions([$this->exercises->getAction('edit')]))
        ->authorizeEditUsing(static fn (Exercise $record): bool => (string) $record->getKey() !== $case['denied']);
    $this->lessons->pages([
        'index' => ListRecords::route('/'),
        'exercises' => ManageRelatedRecords::route('/{record}/exercises')->relationship('exercises')->relatedResource($this->exercises),
    ]);
    registerPanel($this->courses, $this->lessons, $this->exercises);

    $page = $this->get($case['path'], ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    expect(array_column($page['schema'][0]['props']['records'], 'key'))->toBe($case['exercises'])
        ->and(array_column($page['breadcrumbs'], 'label'))->toBe($case['breadcrumbs']);

    $this->get($case['otherCourse'], ['X-Inertia' => 'true'])->assertNotFound();

    // The exercise resource's own edit denial still holds on the lesson's page.
    foreach ($page['schema'][0]['props']['records'] as $record) {
        $denied = $record['key'] === $case['denied'];
        expect($record['recordActions'][0]['hidden'] ?? false)->toBe($denied);
        $this->postJson($case['path'], ['component' => $record['recordActions'][0]['key'], 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal'], 'table' => ['component' => $page['schema'][0]['key'], 'key' => $record['key']]])
            ->assertStatus($denied ? 404 : 200);
    }
});

it('manages a nested simple resource on one page under its parent', function (): void {
    $this->lessons->form(Schema::make()->components([TextInput::make('title')]))
        ->table(Table::make()->columns([TextColumn::make('title')])->recordActions([$this->lessons->getAction('edit')]))
        ->pages(['index' => ManageRecords::route('/')->headerActions([$this->lessons->getAction('create')])])
        ->globallySearchable()->globallySearchableAttributes(['title']);
    registerPanel($this->courses, $this->lessons);
    $case = $this->cases['simpleResource'];

    $page = $this->get($case['path'], ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    expect(array_column($page['schema'][0]['props']['records'], 'key'))->toBe($case['lessons'])
        ->and($page['breadcrumbs'])->toBe($case['breadcrumbs']);

    $this->postJson($case['path'], ['component' => 'headerActions.create', 'method' => 'applySurface', 'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => [
        'component' => 'form', 'method' => 'submit', 'state' => ['title' => $case['create']['title']], 'arguments' => (object) [],
    ]]])->assertOk();
    expect(Lesson::where('title', $case['create']['title'])->sole()->course_id)->toBe($case['create']['course']);

    $results = $this->postJson($case['path'], ['component' => 'filament:globalSearch', 'method' => 'getResults', 'arguments' => ['search' => $case['search']['term']]])->assertOk()->json('result.0.results');
    expect(array_column($results, 'url'))->toBe($case['search']['urls']);

    $this->postJson($case['path'], ['component' => $page['schema'][0]['key'], 'method' => 'getRecord', 'arguments' => ['key' => $case['otherCourse'], 'linked' => true]])
        ->assertOk()->assertJsonPath('result.record', null);
});

it('keeps a replicated lesson in its course', function (): void {
    $this->lessons->table(Table::make()->columns([TextColumn::make('title')])->recordActions([ReplicateAction::make()]));
    registerPanel($this->courses, $this->lessons);
    $table = $this->get('/admin/courses/1/lessons', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0');
    $row = $table['props']['records'][0];
    $submit = fn (string $course) => $this->postJson("/admin/courses/{$course}/lessons", [
        'component' => $row['recordActions'][0]['key'], 'method' => 'applySurface', 'table' => ['component' => $table['key'], 'key' => $row['key']],
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'request' => ['component' => 'form', 'method' => 'submit', 'state' => (object) [], 'arguments' => (object) []]],
    ]);

    $submit('1')->assertOk()->assertJsonPath('notifications.0.title', 'Replicated');
    expect(Lesson::where('title', 'Syntax')->pluck('course_id')->all())->toBe([1, 1]);
    $submit('2')->assertNotFound();
    expect(Lesson::where('title', 'Syntax')->count())->toBe(2);
});
