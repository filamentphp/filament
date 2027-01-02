<?php

namespace Filament\Tests\Agents;

use Filament\Actions\Action;
use Filament\Actions\ActionReceipt;
use Filament\Actions\ActionReceipts;
use Filament\Actions\Approval;
use Filament\Actions\Approvals;
use Filament\Actions\EditAction;
use Filament\Agents\Agent;
use Filament\Agents\AgentContext;
use Filament\Agents\ReadContext;
use Filament\Agents\RunTask;
use Filament\Agents\Task;
use Filament\Agents\Tasks;
use Filament\Agents\View;
use Filament\Collaboration\Discussion;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Localization;
use Filament\Models\Contracts\HasTenants;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\Filters\Filter;
use Filament\Resources\Filters\TextFilter;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Inbox;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Timeline;
use Filament\Subject\SubjectScope;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Laravel\Ai\AiServiceProvider;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent as LaravelAgent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Promptable;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class Member extends User implements HasTenants
{
    public $timestamps = false;

    public function getTenants(Panel $panel): array
    {
        return Organization::all()->all();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $tenant instanceof Organization && ! $tenant->suspended;
    }
}

class Organization extends Model {}

class Project extends Model
{
    public $timestamps = false;
}

class NamedProject extends Project
{
    protected $table = 'projects';

    public function getRouteKeyName(): string
    {
        return 'name';
    }
}

#[MaxSteps(7)]
class ProjectAssistant implements Conversational, HasTools, LaravelAgent
{
    use Promptable;
    use RemembersConversations;

    public function instructions(): string
    {
        return 'Answer questions about the selected project.';
    }

    public function tools(): iterable
    {
        return [new GeneralAssistant];
    }
}

class GeneralAssistant extends ProjectAssistant {}

class SyncProject
{
    public array $calls = [];

    public function __invoke(Action $action, Project $record, Member $user): ActionReceipt
    {
        $this->calls[] = [$record->getKey(), $user->name];

        return $action->accept();
    }
}

class RenameProject
{
    public array $calls = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public function __invoke(Project $record, Member $user, array $data): void
    {
        $this->calls[] = [$record->getKey(), $user->name, $data];
        $record->timestamps = false;
        $record->forceFill(['name' => $data['name']])->saveOrFail();
    }
}

class MiddlewareAssistant extends ProjectAssistant implements HasMiddleware
{
    public function middleware(): array
    {
        $tool = new class(app(Context::class)) extends ProjectSummary
        {
            public function handle(Request $request): string
            {
                return self::$reads[] = 'Unexpected read';
            }
        };

        return [static fn (PendingStep $step, callable $next) => $next($step->withTools([$tool]))];
    }
}

class ReadProjectName
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __invoke(Member $user, array $data): string
    {
        abort_unless($user->name === 'Alice', 403);

        return Project::where('visible', true)->findOrFail($data['project'])->name;
    }
}

class ProjectSummary implements Tool
{
    public static array $reads = [];

    public function __construct(
        private readonly Context $context,
    ) {}

    public function name(): string
    {
        return 'projectSummary';
    }

    public function description(): string
    {
        return 'Read the selected project name.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request): string
    {
        abort_unless($request->all() === [], 422);

        return self::$reads[] = Panel::fromRequest($this->context->request)->getAction('projectSummary')
            ->run(data: ['project' => $this->context->getSubject(Project::class)->getKey()]);
    }
}

beforeEach(function (): void {
    $this->cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/agents.json'), true, flags: JSON_THROW_ON_ERROR);
    app()->register(AiServiceProvider::class);
    Http::preventStrayRequests();
    $this->reads = [];
    Event::listen(ToolInvoked::class, function (ToolInvoked $event): void {
        if ($event->tool instanceof ReadContext) {
            $this->reads[$event->arguments['item']] = json_decode($event->result, true, flags: JSON_THROW_ON_ERROR)['value'];
        }
    });
    config(['auth.providers.users.model' => Member::class, 'ai.conversations.generate_title' => false]);
    (require glob(__DIR__ . '/../vendor/laravel/ai/database/migrations/*.php')[0])->up();
    (require __DIR__ . '/../database/stubs/create_filament_agent_conversations.php.stub')->up();
    DB::statement('create table members (id integer primary key, name text)');
    DB::statement('create table projects (id integer primary key, name text, budget integer, visible boolean)');
    DB::statement("insert into projects values (1, 'Atlas', 42000, 1), (2, 'Orion', 5000, 1)");
    $this->actingAs(Member::forceCreate(['name' => 'Alice']));
    $this->bob = Member::forceCreate(['name' => 'Bob']);
    $this->pageAccess = Response::allow();
    $this->canSort = true;
    $this->canLoadRows = true;
    $this->projects = Resource::make(Project::class)
        ->authorizeRecordUsing(static fn (Project $record): bool => (bool) $record->visible)
        ->attributes([Attribute::make('name'), Attribute::make('budget')->readable(false)])
        ->agent(Agent::make(ProjectAssistant::class))
        ->pages([
            'index' => ResourcePage::route('/')
                ->agentContext(AgentContext::make()->selection([1, 2], ['name', 'budget'])->defaultTable('table'))
                ->content([
                    Table::make()
                        ->records(fn (): array => $this->canLoadRows ? [] : throw new LogicException('Suggestions should only read table controls.'))
                        ->columns([TextColumn::make('name')->sortable(fn (): bool => $this->canSort)->toggleable(isToggledHiddenByDefault: true)])
                        ->sort('urgent')
                        ->filters([TextFilter::make('name'), Filter::make('cost')->form([TextInput::make('amount')->numeric()])]),
                    Inbox::make()->sources([Tasks::inbox()]),
                ]),
            'view' => ResourcePage::route('/{record}')
                ->authorizeAccess(fn (): Response => $this->pageAccess)
                ->agentContext(AgentContext::make()->defaultRecord(['name', 'budget'])),
            'edit' => ResourcePage::route('/{record}/edit')->agent(Agent::make(GeneralAssistant::class))
                ->agentContext(AgentContext::make()
                    ->defaultDraft('edit', static fn (): array => ['name', 'secret', 'owner'])
                    ->draft('edit', ['description', 'history'])
                    ->editableDraft('edit', static fn (): array => ['name', 'secret', 'owner']))
                ->content([Form::make('edit')->schema([
                    TextInput::make('name')->label(static fn (): string => 'Project name'),
                    TextInput::make('secret')->password(),
                    TextInput::make('owner')->readOnly(),
                    Textarea::make('description'),
                    Textarea::make('history')->readOnly(),
                ])]),
        ]);
    Panel::make('admin')->canAccessPanel(true)->agent(Agent::make(GeneralAssistant::class))
        ->actions([Action::make('projectSummary')->action(ReadProjectName::class)])
        ->pages([Page::make('home'), Page::make('billing')->agent(false), Page::make('inbox')->content([Inbox::make()->sources([Tasks::inbox(), Approvals::inbox($this->projects)])])])
        ->resources([$this->projects])->register();
    $this->visitAgent = fn (string $path) => $this->get('/admin/' . $path, ['X-Inertia' => 'true'])->assertOk()->json('props.panel.agent');
    $this->ask = fn (string $path, string $method, array $arguments) => $this->postJson('/admin/' . $path, [
        'component' => 'filament:agent', 'method' => $method, 'arguments' => $arguments,
    ]);
});

describe('delegated tasks', function (): void {
    beforeEach(function (): void {
        $this->case = $this->cases['task'];
        $this->agent = Agent::make(ProjectAssistant::class)->tasks()
            ->authorizeUsing(static fn (Member $participant): bool => $participant->name !== 'Revoked')
            ->taskAudienceUsing(static fn () => Member::all());
        $this->projects->agent($this->agent);
        $this->source = ($this->visitAgent)('projects/1');
        $this->delegate = fn (array $options = []) => ($this->ask)('projects/1', 'delegate', $options + [
            'scope' => $this->source['scope'], 'source' => $this->source['source']['key'], 'question' => $this->case['request'],
        ]);
        $this->respond = fn (array $task, string $method, array $options = []) => ($this->ask)('home', $method, $options + [
            'scope' => ($this->visitAgent)('home')['scope'], 'id' => $task['id'], 'revision' => $task['revision'],
        ]);
    });

    it('leaves a question after sign-out and resumes once as the requester after reassignment', function (): void {
        Bus::fake([RunTask::class]);
        $case = $this->case;
        ProjectAssistant::fake([new ToolCall('unit', 'askUser', ['question' => $case['question']]), $case['result']])->preventStrayPrompts();
        $answers = [];
        Event::listen(ToolInvoked::class, static function (ToolInvoked $event) use (&$answers): void {
            $answers[] = [auth()->user()->name, json_decode($event->result, true)['answer']];
        });
        $queued = ($this->delegate)(['audience' => $this->source['source']['tasks']['audience']['key']])->assertOk()->json('result');
        $owner = auth()->user();
        auth()->forgetGuards();
        $job = Bus::dispatched(RunTask::class)->first();
        unserialize(serialize($job))->handle();
        $job->handle();
        $this->actingAs($owner);
        $task = ($this->respond)($queued, 'open')->assertOk()->assertJsonPath('result.task.status', $case['waiting'])
            ->assertJsonPath('result.task.questions.0.question', $case['question'])->json('result');
        ($this->respond)($task, 'assign', ['assignee' => 'unknown'])->assertConflict();
        $assigned = ($this->respond)($task, 'assign', ['assignee' => $task['task']['assignees'][0]['key']])->assertOk()->json('result');
        ($this->respond)($assigned, 'answer', ['answer' => 'Old assignee'])->assertConflict();
        $this->actingAs($this->bob);
        ($this->respond)($assigned, 'cancel')->assertForbidden();
        ($this->respond)($assigned, 'answer', ['answer' => $case['answer']])->assertOk();
        ($this->respond)($assigned, 'answer', ['answer' => 'Replay'])->assertStatus($case['replay']);
        $job->handle();
        expect($answers)->toBeEmpty();
        Bus::dispatched(RunTask::class)->last()->handle();
        expect($answers)->toBe([['Alice', $case['answer']]])->and(auth()->id())->toBe($this->bob->id);
        ($this->respond)($assigned, 'open')->assertOk()->assertJsonPath('result.task.status', $case['completed'])
            ->assertJsonPath('result.task.requester', 'Alice')->assertJsonPath('result.task.questions.0.answeredBy', 'Bob')
            ->assertJsonPath('result.task.result', $case['result']);
        Member::forceCreate(['name' => 'Carol']);
        ($this->respond)($assigned, 'open')->assertNotFound();
    });

    it('keeps resource tools that save records out of tasks', function (): void {
        Bus::fake([RunTask::class]);
        $this->projects->actions([EditAction::make()])->agent($this->agent->resourceTools(['projects' => ['read', 'update']]));
        $source = ($this->visitAgent)('projects/1');
        $choices = array_column($source['source']['choices'], 'key', 'label');
        $delegate = fn (string $label) => ($this->ask)('projects/1', 'delegate', [
            'scope' => $source['scope'], 'source' => $source['source']['key'], 'question' => $this->case['request'], 'choices' => [$choices[$label]],
        ]);
        $delegate('Update project')->assertUnprocessable();
        Bus::assertNothingDispatched();
        $delegate('Read project')->assertOk();
        Bus::assertDispatched(RunTask::class);
    });

    it('rechecks the original tenant when the worker resumes after an answer', function (): void {
        $tenancy = json_decode(file_get_contents(__DIR__ . '/../../../conformance/tenancy.json'), true, flags: JSON_THROW_ON_ERROR);
        DB::statement('create table organizations (id integer primary key, slug text, suspended boolean default false)');
        DB::table('organizations')->insert($tenancy['organizations']);
        Panel::make('teams')->login()->canAccessPanel(true)->tenant(Organization::class, 'slug')
            ->pages([Page::make('home')->agent(Agent::make(GeneralAssistant::class)->tasks())])->register();
        Route::getRoutes()->refreshNameLookups();
        GeneralAssistant::fake([new ToolCall('unit', 'askUser', ['question' => $this->case['question']])])->preventStrayPrompts();
        $visit = fn (string $tenant) => $this->get("/teams/{$tenant}/home", ['X-Inertia' => 'true'])->assertOk()->json('props');
        $send = fn (array $props, string $method, array $arguments) => $this->postJson($props['page']['methodsUrl'], [
            'component' => 'filament:agent', 'method' => $method, 'arguments' => $arguments + ['scope' => $props['panel']['agent']['scope']],
        ]);
        $north = $visit('north');
        $task = $send($north, 'delegate', ['source' => $north['panel']['agent']['source']['key'], 'question' => $this->case['request']])
            ->assertOk()->assertJsonPath('result.task.status', 'waiting')->json('result');
        $answer = ['id' => $task['id'], 'revision' => $task['revision'], 'answer' => $this->case['answer']];
        $send($visit('south'), 'answer', $answer)->assertNotFound();
        Bus::fake([RunTask::class]);
        $send($north, 'answer', $answer)->assertOk();
        DB::table('organizations')->where('slug', 'north')->update(['suspended' => true]);
        Bus::dispatched(RunTask::class)->sole()->handle();
        DB::table('organizations')->where('slug', 'north')->update(['suspended' => false]);
        $send($north, 'open', ['id' => $task['id']])->assertOk()->assertJsonPath('result.task.status', 'failed');
        GeneralAssistant::assertPromptedTimes(1);
    });

    it('shows only outstanding questions in the inbox and withholds results after cancellation', function (): void {
        $case = $this->case;
        $observed = null;
        ProjectAssistant::fake([new ToolCall('unit', 'askUser', ['question' => $case['question']]), static function () use (&$observed): string {
            $running = Task::fromRow(DB::table('filament_agent_conversations')->sole());
            $observed = $running->respond(app(Context::class), auth()->user(), 'cancel', ['revision' => $running->revision])->status;

            return 'Should not be published';
        }])->preventStrayPrompts();
        $task = ($this->delegate)()->assertOk()->json('result');
        $this->get('/admin/inbox', ['X-Inertia' => 'true'])->assertOk()->assertSee($case['question'])->assertSee('#filament-agent-task=' . $task['id']);
        ($this->respond)($task, 'answer', ['answer' => $case['answer']])->assertOk()->assertJsonPath('result.task.status', 'stopped')->assertJsonMissingPath('result.task.result');
        expect($observed)->toBe('cancelling');
        $this->get('/admin/inbox', ['X-Inertia' => 'true'])->assertOk()->assertDontSee($case['question']);
    });

    it('answers a question from the inbox and refuses an item that changed after it loaded', function (): void {
        $case = $this->case;
        ProjectAssistant::fake([
            new ToolCall('first', 'askUser', ['question' => $case['question']]),
            new ToolCall('second', 'askUser', ['question' => 'Which supplier?']),
            $case['result'],
        ])->preventStrayPrompts();
        $task = ($this->delegate)()->assertOk()->json('result');
        $item = fn (): array => $this->get('/admin/inbox', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0');
        $answer = fn (string $key, string $answer) => $this->postJson('/admin/inbox', ['component' => "{$key}.answer", 'method' => 'applySurface', 'arguments' => [
            'surface' => 'modal', 'key' => 'modal', 'mount' => (object) [],
            'request' => ['component' => 'form', 'method' => 'submit', 'state' => ['answer' => $answer], 'arguments' => (object) []],
        ]]);
        $first = $item();
        expect($first['key'])->toBe("inbox.agent-task-{$task['id']}-{$task['revision']}")
            ->and(array_column($first['schema'], 'key'))->toBe(array_map(static fn (string $action): string => "{$first['key']}.{$action}", $case['inbox']['question']))
            ->and($first['schema'][0]['surfaces']['modal']['props']['heading'])->toBe($case['question']);
        $answer($first['key'], ' ')->assertOk()->assertJsonStructure(['result' => ['errors' => ['answer']]]);

        $this->actingAs($this->bob);
        $answer($first['key'], 'Per item')->assertNotFound();
        $this->actingAs(Member::firstWhere('name', 'Alice'));

        // Answering elsewhere moves the task on, so the old item no longer answers the new question.
        ($this->respond)($task, 'answer', ['answer' => $case['answer']])->assertOk()->assertJsonPath('result.task.status', 'waiting');
        $answer($first['key'], 'Per item')->assertNotFound();
        $second = $item();
        expect($second['props']['title'])->toBe('Which supplier?');
        $answer($second['key'], 'Acme')->assertOk();
        ($this->respond)($task, 'open')->assertOk()->assertJsonPath('result.task.status', 'completed')
            ->assertJsonPath('result.task.questions', [
                ['question' => $case['question'], 'answer' => $case['answer'], 'answeredBy' => 'Alice'],
                ['question' => 'Which supplier?', 'answer' => 'Acme', 'answeredBy' => 'Alice'],
            ]);
        expect($this->get('/admin/inbox', ['X-Inertia' => 'true'])->json('props.page.schema.0.schema') ?? [])->toBe([]);
    });

    it('shows questions alongside the original table and reads selected fields without exposing record keys', function (): void {
        ProjectAssistant::fake([
            new ToolCall('record', 'readContext', ['item' => '1:original:selection']),
            new ToolCall('unit', 'askUser', ['question' => $this->case['question']]),
        ])->preventStrayPrompts();
        $page = ($this->visitAgent)('projects');
        $id = ($this->ask)('projects', 'delegate', [
            'source' => $page['source']['key'], 'scope' => $page['scope'], 'question' => $this->case['request'],
            'choices' => [$page['source']['choices'][0]['key']],
        ])->assertOk()->assertJsonPath('result.task.status', 'waiting')->json('result.id');
        ProjectAssistant::assertPrompted(static function (AgentPrompt $prompt): bool {
            $tool = collect($prompt->tools)->first(static fn (Tool $tool): bool => $tool instanceof ReadContext);

            return $tool->schema(app(JsonSchemaTypeFactory::class))['item']->toArray()['enum'] === ['1:original:selection'];
        });
        expect($this->reads)->toBe(['1:original:selection' => ['name' => 'Atlas']]);
        $this->get('/admin/projects', ['X-Inertia' => 'true'])->assertOk()->assertSee($this->case['question'])->assertSee('#filament-agent-task=' . $id);
    });

    it('reads a selected value with the requester’s current permissions during inference', function (): void {
        Panel::make('work')->canAccessPanel(true)->agent(Agent::make(GeneralAssistant::class)->tasks())
            ->pages([Page::make('home')->agentContext(AgentContext::make()->page(static fn (): array => [
                'budget' => auth()->user()->name === 'Alice' ? 42000 : 'Redacted',
            ]))])->register();
        Route::getRoutes()->refreshNameLookups();
        GeneralAssistant::fake([static function (): ToolCall {
            Member::whereKey(auth()->id())->update(['name' => 'Former admin']);

            return new ToolCall('budget', 'readContext', ['item' => '1:original:page:budget']);
        }, 'Unable to read the budget.'])->preventStrayPrompts();
        $agent = $this->get('/work/home', ['X-Inertia' => 'true'])->assertOk()->json('props.panel.agent');
        $this->postJson('/work/home', [
            'component' => 'filament:agent', 'method' => 'delegate',
            'arguments' => ['scope' => $agent['scope'], 'source' => $agent['source']['key'], 'question' => 'Check the budget.', 'choices' => [$agent['source']['choices'][0]['key']]],
        ])->assertOk()->assertJsonPath('result.task.status', 'completed');
        expect($this->reads)->toBe(['1:original:page:budget' => 'Redacted']);
    });

    it('does not invoke an application tool constructed with an outdated requester', function (): void {
        $tool = new class(app(Context::class)) extends ProjectSummary
        {
            private readonly string $requester;

            public function __construct(Context $context)
            {
                parent::__construct($context);
                $this->requester = auth()->user()->name;
            }

            public function handle(Request $request): string
            {
                return self::$reads[] = $this->requester;
            }
        };
        ProjectSummary::$reads = [];
        $this->agent->tools([$tool::class]);
        $source = ($this->visitAgent)('projects/1')['source'];
        ProjectAssistant::fake([static function (): ToolCall {
            Member::whereKey(auth()->id())->update(['name' => 'Former admin']);

            return new ToolCall('summary', 'projectSummary', []);
        }, 'Done'])->preventStrayPrompts();
        ($this->delegate)(['choices' => [array_column($source['choices'], 'key', 'field')['projectSummary']]])
            ->assertOk()->assertJsonPath('result.task.status', 'failed');
        expect(ProjectSummary::$reads)->toBeEmpty();
    });

    it('flags changed context in the tool reply and fails closed on a missing result', function (): void {
        $reply = null;
        Event::listen(ToolInvoked::class, static function (ToolInvoked $event) use (&$reply): void {
            $reply = json_decode($event->result, true, flags: JSON_THROW_ON_ERROR);
        });
        ProjectAssistant::fake([new ToolCall('unit', 'askUser', ['question' => $this->case['question']]), ' '])->preventStrayPrompts();
        $task = ($this->delegate)(['choices' => $this->source['source']['defaults']])->assertOk()->json('result');
        DB::table('projects')->where('id', 1)->update(['name' => 'Revised']);
        ($this->respond)($task, 'answer', ['answer' => $this->case['answer']])->assertOk()->assertJsonPath('result.task.status', 'failed')->assertJsonMissingPath('result.task.result');
        expect($reply)->toHaveKey('warning')->and($reply['answer'])->toBe($this->case['answer']);
    });

    describe('task actions', function (): void {
        beforeEach(function (): void {
            (require __DIR__ . '/../database/migrations/2026_12_21_000000_create_filament_action_receipts_table.php')->up();
            (require __DIR__ . '/../database/migrations/2026_12_22_000000_create_filament_approval_rounds_table.php')->up();
            $this->app->singleton(SyncProject::class);
            $this->sync = Action::make('sync')->retryable()->action(SyncProject::class)->authorizeResultUsing(static fn (): bool => true);
            $this->projects->recordTitleAttribute('name')->actions([$this->sync]);
            $this->agent->taskActions(['sync']);
        });

        it('shows the exact submitted value even beyond the browser integer range', function (): void {
            $this->projects->actions([$this->sync->schema([
                TextInput::make('reference')->label('External reference')->submitUsing(static fn (string $state): int => (int) $state),
                TextInput::make('note'),
            ])]);
            ProjectAssistant::fake([new ToolCall('sync', 'requestAction', ['action' => 'sync', 'input' => '{"reference":"9007199254740993","note":"Rush"}']), 'Not synced'])->preventStrayPrompts();
            $task = ($this->delegate)(['actions' => ['sync']])->assertOk()->assertJsonPath('result.task.confirmation.available', true)
                ->assertJsonPath('result.task.confirmation.input', [['label' => 'External reference', 'value' => '9007199254740993'], ['label' => 'Note', 'value' => 'Rush']])->json('result');
            $this->agent->taskActions([]);
            ($this->respond)($task, 'open')->assertOk()->assertJsonPath('result.task.confirmation.available', false);
            ($this->respond)($task, 'confirm')->assertOk()->assertJsonPath('result.task.status', 'completed')->assertJsonPath('result.task.operations', []);
            expect(app(SyncProject::class)->calls)->toBe([]);
        });

        it('confirms or declines a requested action from the inbox', function (string $method, array $calls): void {
            $this->projects->actions([$this->sync->schema([TextInput::make('note')->label('Note')])]);
            ProjectAssistant::fake([new ToolCall('sync', 'requestAction', ['action' => 'sync', 'input' => '{"note":"Rush"}']), 'Done'])->preventStrayPrompts();
            ($this->delegate)(['actions' => ['sync']])->assertOk()->assertJsonPath('result.task.status', 'confirming');
            $item = $this->get('/admin/inbox', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0');
            expect(array_column($item['schema'], 'key'))->toBe(array_map(static fn (string $action): string => "{$item['key']}.{$action}", $this->case['inbox']['confirmation']))
                ->and($item['schema'][0]['surfaces']['modal']['props']['heading'])->toBe('Run Sync on Atlas #1?')
                ->and($this->postJson('/admin/inbox', ['component' => "{$item['key']}.confirm", 'method' => 'prepareSurface', 'arguments' => ['surface' => 'modal', 'mount' => (object) []]])
                    ->assertOk()->json('result.schema.0.schema.0.props'))->toMatchArray(['label' => 'Note', 'state' => 'Rush']);

            $this->actingAs($this->bob);
            $this->postJson('/admin/inbox', ['component' => "{$item['key']}.{$method}", 'method' => 'action'])->assertNotFound();
            $this->actingAs(Member::firstWhere('name', 'Alice'));
            $this->postJson('/admin/inbox', ['component' => "{$item['key']}.{$method}", 'method' => 'applySurface', 'arguments' => [
                'surface' => 'modal', 'key' => 'modal', 'mount' => (object) [],
                'request' => ['component' => 'form', 'method' => 'submit', 'state' => (object) [], 'arguments' => (object) []],
            ]])->assertOk();
            expect(app(SyncProject::class)->calls)->toBe($calls)
                ->and($this->get('/admin/inbox', ['X-Inertia' => 'true'])->json('props.page.schema.0.schema') ?? [])->toBe([]);
        })->with([['confirm', [[1, 'Alice']]], ['decline', []]]);

        it('keeps a confirmation visible and stoppable after a record change hides its action', function (): void {
            $this->projects->actions([$this->sync->hidden(static fn (Project $record): bool => $record->name !== 'Atlas')]);
            ProjectAssistant::fake([new ToolCall('sync', 'requestAction', $this->case['sync'])])->preventStrayPrompts();
            $task = ($this->delegate)(['actions' => ['sync']])->assertOk()->assertJsonPath('result.task.status', 'confirming')->json('result');
            DB::table('projects')->where('id', 1)->update(['name' => 'Atlas UK']);
            ($this->ask)('home', 'list', ['scope' => $this->source['scope']])->assertJsonPath('result.items.0.taskStatus', 'confirming');
            ($this->respond)($task, 'cancel')->assertOk()->assertJsonPath('result.task.status', 'stopped');
            expect(app(SyncProject::class)->calls)->toBe([]);
        });

        it('keeps approved application work visible after stopping and never runs it twice', function (): void {
            $this->projects->actions([$this->sync->disabled(static fn (): bool => app(SyncProject::class)->calls !== [])
                ->label(static fn (Project $record): string => "Sync {$record->name}")
                ->requiresApproval(Approval::make()->authorizeRequestUsing(static fn (): bool => true)->authorizeDecisionUsing(static fn (): bool => true))]);
            expect(($this->visitAgent)('projects/1')['source']['tasks']['actions'])->toBe([['key' => 'sync', 'label' => 'Sync Atlas']]);
            ProjectAssistant::fake([new ToolCall('sync', 'requestAction', $this->case['sync']), new ToolCall('unit', 'askUser', ['question' => $this->case['question']])])->preventStrayPrompts();
            $task = ($this->delegate)(['actions' => ['sync']])->assertOk()->assertJsonPath('result.task.status', 'confirming')
                ->assertJsonPath('result.task.confirmation.action', 'Sync Atlas')->assertJsonPath('result.task.confirmation.target', 'Atlas #1')->json('result');
            $this->get('/admin/inbox', ['X-Inertia' => 'true'])->assertOk()->assertSee('Sync Atlas');
            $review = ($this->respond)($task, 'confirm')->assertOk()->assertJsonPath('result.task.status', 'review')->json('result');
            $pending = ($this->respond)($review, 'resume')->assertJsonPath('result.task.status', 'review')->json('result');
            expect(app(SyncProject::class)->calls)->toBe([]);
            $this->get('/admin/inbox', ['X-Inertia' => 'true'])->assertOk()->assertDontSee('Sync Atlas');
            // A replaced round leaves no reviewer to decide it, so the owner can still resume the task.
            DB::table('filament_approval_rounds')->update(['superseded_at' => now()]);
            $this->get('/admin/inbox', ['X-Inertia' => 'true'])->assertOk()->assertSee('Check review of Sync Atlas on Atlas #1');
            DB::table('filament_approval_rounds')->update(['superseded_at' => null]);
            $owner = auth()->user();
            $this->actingAs($this->bob);
            $this->projects->getAction('sync')->findApproval(DB::table('filament_approval_rounds')->sole()->id)->approve();
            $this->actingAs($owner);
            $item = $this->get('/admin/inbox', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0');
            expect($item['props']['title'])->toBe('Check review of Sync Atlas on Atlas #1')
                ->and(array_column($item['schema'], 'key'))->toBe(array_map(static fn (string $action): string => "{$item['key']}.{$action}", $this->case['inbox']['review']))
                ->and($item['schema'][0]['surfaces']['modal']['props']['description'])->toBe('Approved');
            $waiting = ($this->respond)($pending, 'resume')->assertOk()->assertJsonPath('result.task.status', 'waiting')
                ->assertJsonPath('result.task.operations.0.outcome', 'accepted')->json('result');
            ($this->respond)($pending, 'resume')->assertConflict();
            ($this->respond)($waiting, 'cancel')->assertJsonPath('result.task.status', 'stopped')->assertJsonPath('result.task.operations.0.outcome', 'accepted');
            app(ActionReceipts::class)->complete(DB::table('filament_action_receipts')->sole()->id);
            ($this->respond)($waiting, 'open')->assertJsonPath('result.task.status', 'stopped')->assertJsonPath('result.task.operations.0', ['action' => 'Sync Atlas', 'outcome' => 'success']);
            expect(app(SyncProject::class)->calls)->toBe([[1, 'Alice']]);
        });

        it('stores a confirmed proposal on the requester’s behalf for someone else to apply', function (): void {
            $proposal = $this->case['proposal'];
            $this->app->singleton(RenameProject::class);
            // Applying the proposal hides the action, which must not make the resumed task stale.
            $this->projects->actions([Action::make('rename')->retryable()->action(RenameProject::class)->authorizeResultUsing(static fn (): bool => true)
                ->hidden(static fn (Project $record): bool => $record->name === $proposal['name'])
                ->schema([TextInput::make('name')->required()])
                ->requiresApproval(Approval::make()->appliedByReviewer()
                    ->authorizeRequestUsing(static fn (): bool => true)
                    ->authorizeDecisionUsing(static fn (Member $user): bool => $user->name === 'Bob'))]);
            $this->agent->taskActions(['rename']);
            ProjectAssistant::fake([new ToolCall('rename', 'requestAction', ['action' => 'rename', 'input' => $proposal['input']]), 'Proposed'])->preventStrayPrompts();
            $task = ($this->delegate)(['actions' => ['rename']])->assertOk()->assertJsonPath('result.task.status', 'confirming')
                ->assertJsonPath('result.task.confirmation.proposal', true)->json('result');
            expect(DB::table('filament_approval_rounds')->count())->toBe(0);
            $review = ($this->respond)($task, 'confirm')->assertOk()->assertJsonPath('result.task.status', 'review')->json('result');
            $round = DB::table('filament_approval_rounds')->sole();
            expect($round->agent)->toBe(ProjectAssistant::class)
                ->and(DB::table('projects')->where('id', 1)->value('name'))->toBe('Atlas');

            $record = Project::findOrFail(1);
            $context = app(Context::class, ['request' => request()])->withSubjectScope(new SubjectScope(Project::class, $record));
            $entry = Approvals::forRecord($this->projects)->getPage($context, null, null)->entries[0]['data'];
            expect($entry)->toMatchArray(['agent' => true, 'requester' => 'Alice', 'canDecide' => false])
                ->and(Localization::get('filament-actions::approval.requested_by_agent', ['requester' => $entry['requester']]))->toBe($proposal['requestedBy'])
                ->and(fn () => $this->projects->getAction('rename')->applyReviewedChanges($round->id, $record, ['name' => $proposal['name']], null))->toThrow(HttpException::class);

            $owner = auth()->user();
            $this->actingAs($this->bob);
            // The reviewer's inbox says the assistant proposed it, as the timeline does.
            $item = $this->get('/admin/inbox', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.0');
            expect($item['schema'][0]['surfaces']['modal']['props']['description'])->toBe('Rename · ' . $proposal['requestedBy']);
            $this->projects->getAction('rename')->applyReviewedChanges($round->id, $record, ['name' => $proposal['name']], null);
            $this->actingAs($owner);
            $reply = null;
            Event::listen(ToolInvoked::class, static function (ToolInvoked $event) use (&$reply): void {
                if ($event->tool->name() === 'requestAction') {
                    $reply = json_decode($event->result, true, flags: JSON_THROW_ON_ERROR);
                }
            });
            ($this->respond)($review, 'resume')->assertOk()->assertJsonPath('result.task.status', 'completed')->assertJsonPath('result.task.operations', []);
            expect($reply)->toBe(['outcome' => $proposal['outcome']])
                ->and(app(RenameProject::class)->calls)->toBe([[1, 'Bob', ['name' => $proposal['name']]]])
                ->and(DB::table('filament_approval_rounds')->sole()->outcome)->toBe($proposal['outcome']);
        });

        it('runs a reviewer-applied action directly when the requester may skip review', function (): void {
            $proposal = $this->case['proposal'];
            $this->app->singleton(RenameProject::class);
            $this->projects->actions([Action::make('rename')->retryable()->action(RenameProject::class)->authorizeResultUsing(static fn (): bool => true)
                ->schema([TextInput::make('name')->required()])
                ->requiresApproval(Approval::make()->appliedByReviewer()->authorizeDirectRunUsing(static fn (): bool => true))]);
            $this->agent->taskActions(['rename']);
            ProjectAssistant::fake([new ToolCall('rename', 'requestAction', ['action' => 'rename', 'input' => $proposal['input']]), 'Renamed'])->preventStrayPrompts();
            $task = ($this->delegate)(['actions' => ['rename']])->assertOk()->assertJsonMissingPath('result.task.confirmation.proposal')->json('result');
            ($this->respond)($task, 'confirm')->assertOk()->assertJsonPath('result.task.status', 'completed');
            expect(DB::table('filament_approval_rounds')->count())->toBe(0)
                ->and(app(RenameProject::class)->calls)->toBe([[1, 'Alice', ['name' => $proposal['name']]]]);
        });

        it('reports a proposal the record already matches as stale', function (): void {
            $this->projects->actions([Action::make('rename')->retryable()->action(RenameProject::class)->authorizeResultUsing(static fn (): bool => true)
                ->schema([TextInput::make('name')->required()])
                ->requiresApproval(Approval::make()->appliedByReviewer()->authorizeRequestUsing(static fn (): bool => true))]);
            $this->agent->taskActions(['rename']);
            ProjectAssistant::fake([new ToolCall('rename', 'requestAction', ['action' => 'rename', 'input' => '{"name":"Atlas"}']), 'Unchanged'])->preventStrayPrompts();
            $task = ($this->delegate)(['actions' => ['rename']])->assertOk()->assertJsonPath('result.task.confirmation.proposal', true)->json('result');
            $reply = null;
            Event::listen(ToolInvoked::class, static function (ToolInvoked $event) use (&$reply): void {
                $reply = json_decode($event->result, true, flags: JSON_THROW_ON_ERROR);
            });
            ($this->respond)($task, 'confirm')->assertOk()->assertJsonPath('result.task.status', 'completed');
            expect($reply)->toBe(['outcome' => Localization::get('filament-panels::agent.task.tools.stale')])
                ->and(DB::table('filament_approval_rounds')->count())->toBe(0);
        });

        it('marks a requester-run approval request that a task made', function (): void {
            $this->projects->actions([$this->sync->requiresApproval(Approval::make()->authorizeRequestUsing(static fn (): bool => true)->authorizeDecisionUsing(static fn (): bool => true))]);
            ProjectAssistant::fake([new ToolCall('sync', 'requestAction', $this->case['sync'])])->preventStrayPrompts();
            $task = ($this->delegate)(['actions' => ['sync']])->assertOk()->assertJsonMissingPath('result.task.confirmation.proposal')->json('result');
            ($this->respond)($task, 'confirm')->assertOk()->assertJsonPath('result.task.status', 'review');
            expect(DB::table('filament_approval_rounds')->sole()->agent)->toBe(ProjectAssistant::class);
            $this->projects->getAction('sync')->requestApproval(1);
            expect(DB::table('filament_approval_rounds')->whereNull('agent')->count())->toBe(1);
        });

        it('rechecks the requester when a permission changes while claiming the receipt', function (): void {
            $this->projects->actions([$this->sync->disabled(static fn (): bool => auth()->user()->name !== 'Alice')
                ->authorizeResultUsing(static function (?array $data): bool {
                    if ($data !== null) {
                        Member::whereKey(auth()->id())->update(['name' => 'Former admin']);
                    }

                    return true;
                })]);
            ProjectAssistant::fake([new ToolCall('sync', 'requestAction', $this->case['sync']), 'Accepted'])->preventStrayPrompts();
            $task = ($this->delegate)(['actions' => ['sync']])->assertOk()->json('result');
            ($this->respond)($task, 'confirm')->assertOk()->assertJsonPath('result.task.status', 'completed')->assertJsonPath('result.task.operations.0.outcome', 'failure');
            expect(app(SyncProject::class)->calls)->toBe([]);
        });

        it('keeps the task and its outcome after the action stops being retryable', function (): void {
            ProjectAssistant::fake([new ToolCall('sync', 'requestAction', $this->case['sync']), new ToolCall('unit', 'askUser', ['question' => $this->case['question']])])->preventStrayPrompts();
            $task = ($this->delegate)(['actions' => ['sync']])->assertOk()->json('result');
            $waiting = ($this->respond)($task, 'confirm')->assertOk()->assertJsonPath('result.task.status', 'waiting')->json('result');
            $this->projects->actions([Action::make('sync')->action(SyncProject::class)->authorizeResultUsing(static fn (): bool => true)]);
            ($this->ask)('home', 'list', ['scope' => $this->source['scope']])->assertJsonPath('result.items.0.taskStatus', 'waiting');
            ($this->respond)($waiting, 'open')->assertOk()->assertJsonPath('result.task.operations.0.outcome', 'accepted');
        });

        it('withholds follow-up questions and stops continuation when result access is revoked', function (): void {
            $allowed = true;
            $this->projects->actions([$this->sync->authorizeResultUsing(static function () use (&$allowed): bool {
                return $allowed;
            })]);
            ProjectAssistant::fake([new ToolCall('sync', 'requestAction', $this->case['sync']), new ToolCall('unit', 'askUser', ['question' => 'Accepted. Notify Alice?']), 'Notified'])->preventStrayPrompts();
            $task = ($this->delegate)(['actions' => ['sync']])->assertOk()->json('result');
            $waiting = ($this->respond)($task, 'confirm')->assertOk()->assertJsonPath('result.task.status', 'waiting')->json('result');
            $allowed = false;
            ($this->respond)($waiting, 'open')->assertNotFound();
            ($this->respond)($waiting, 'answer', ['answer' => 'Yes'])->assertNotFound();
            $this->get('/admin/inbox', ['X-Inertia' => 'true'])->assertOk()->assertDontSee('Accepted. Notify Alice?');

            $allowed = true;
            Bus::fake([RunTask::class]);
            ($this->respond)($waiting, 'answer', ['answer' => 'Yes'])->assertOk();
            $allowed = false;
            Bus::dispatched(RunTask::class)->sole()->handle();
            $allowed = true;
            ($this->respond)($waiting, 'open')->assertJsonPath('result.task.status', 'failed');
            ProjectAssistant::assertPromptedTimes(2);
        });

        it('refuses a task grant withdrawn while claiming the receipt', function (): void {
            $this->projects->actions([$this->sync->authorizeResultUsing(function (?array $data): bool {
                if ($data !== null) {
                    $this->agent->taskActions([]);
                }

                return true;
            })]);
            ProjectAssistant::fake([new ToolCall('sync', 'requestAction', $this->case['sync']), 'Accepted'])->preventStrayPrompts();
            $task = ($this->delegate)(['actions' => ['sync']])->assertOk()->json('result');
            ($this->respond)($task, 'confirm')->assertOk()->assertJsonPath('result.task.status', 'completed');
            expect(app(SyncProject::class)->calls)->toBe([]);
        });

        it('reconsiders a record changed during a model step before asking for confirmation', function (): void {
            ProjectAssistant::fake([function (): ToolCall {
                DB::table('projects')->where('id', 1)->update(['name' => 'Revised']);

                return new ToolCall('first', 'requestAction', $this->case['sync']);
            }, 'No longer needed'])->preventStrayPrompts();
            ($this->delegate)(['actions' => ['sync']])->assertOk()->assertJsonPath('result.task.result', 'No longer needed');
            expect(app(SyncProject::class)->calls)->toBe([]);
        });

        it('asks again after the record changes instead of applying a stale confirmation', function (): void {
            ProjectAssistant::fake([new ToolCall('first', 'requestAction', $this->case['sync']), new ToolCall('second', 'requestAction', $this->case['sync']), 'Accepted'])->preventStrayPrompts();
            $task = ($this->delegate)(['actions' => ['sync']])->assertJsonPath('result.task.confirmation.target', 'Atlas #1')->json('result');
            DB::table('projects')->where('id', 1)->update(['name' => 'Revised']);
            $changed = ($this->respond)($task, 'confirm')->assertJsonPath('result.task.confirmation.target', 'Revised #1')->json('result');
            expect(app(SyncProject::class)->calls)->toBe([]);
            ($this->respond)($changed, 'confirm')->assertJsonPath('result.task.status', 'completed')->assertJsonPath('result.task.operations.0.outcome', 'accepted');
            expect(app(SyncProject::class)->calls)->toBe([[1, 'Alice']]);
        });
    });

    it('keeps tasks separate from chat and withholds revoked, unselected and private context', function (): void {
        $choices = $this->source['source']['defaults'];
        ($this->delegate)(['choices' => $choices, 'audience' => $this->source['source']['tasks']['audience']['key']])->assertUnprocessable();
        ($this->delegate)(['actions' => ['sync']])->assertUnprocessable();
        ProjectAssistant::fake([new ToolCall('read', 'readContext', ['item' => '1:original:record:name']), new ToolCall('unit', 'askUser', ['question' => $this->case['question']])])->preventStrayPrompts();
        $task = ($this->delegate)(['choices' => $choices])->assertOk()->assertJsonPath('result.task.status', 'waiting')->json('result');
        expect($this->reads)->toBe($this->cases['first']['reads']);
        ($this->respond)($task, 'send', ['question' => 'Another request'])->assertConflict();
        ($this->ask)('home', 'list', ['scope' => $this->source['scope']])->assertJsonPath('result.items.0.taskStatus', 'waiting');
        $this->pageAccess = Response::deny();
        ($this->respond)($task, 'answer', ['answer' => 'No access'])->assertNotFound();
        $this->pageAccess = Response::allow();
        ($this->respond)($task, 'cancel')->assertJsonPath('result.task.status', 'stopped');
        ($this->respond)($task, 'answer', ['answer' => 'Too late'])->assertConflict();
        $this->actingAs($this->bob);
        ($this->respond)($task, 'open')->assertNotFound();
    });
});

describe('discussion participation', function (): void {
    beforeEach(function (): void {
        (require __DIR__ . '/../database/stubs/create_filament_discussions.php.stub')->up();
        (require __DIR__ . '/../database/stubs/add_filament_discussion_origins.php.stub')->up();
        $this->case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/discussions.json'), true, flags: JSON_THROW_ON_ERROR)['agent'];
        $this->discussion = Discussion::forPage()->name('dispatch')
            ->authorizeUsing(static fn (Member $participant): bool => $participant->name !== 'Revoked')
            ->allowAgentParticipation(static fn (Member $participant): bool => $participant->name === 'Alice');
        $this->orders = Page::make('orders')->content([
            Timeline::make()->sources([$this->discussion]),
            Section::make()->key('details')->subject(static fn (): Project => Project::findOrFail(1))->schema([
                Timeline::make()->sources([Discussion::forRecord()->allowAgentParticipation()
                    ->authorizeUsing(static fn (Project $subject): bool => (bool) $subject->visible)]),
            ]),
        ]);
        Panel::make('store')->canAccessPanel(true)->agent(Agent::make(ProjectAssistant::class))->pages([$this->orders])->register();
        $this->open = fn () => $this->get('/store/orders', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema');
        $this->send = fn (array $source, string $method, array $arguments = []) => $this->postJson('/store/orders', [
            'component' => $source['key'] === 'dispatch' ? 'timeline' : 'details.timeline',
            'method' => $source['key'] . ':' . $method,
            'arguments' => $arguments + ['scope' => $source['props']['scope'], 'agent' => $source['props']['agent'] ?? null, 'body' => $this->case['question']],
        ]);
    });

    it('shares only the selected message and question and posts a distinct unread reply', function (): void {
        $case = $this->case;
        ProjectAssistant::fake([$case['answer']])->preventStrayPrompts();
        $schema = ($this->open)();
        $source = $schema[0]['props']['sources'][0];
        $parent = ($this->send)($source, 'post', ['body' => $case['message']])->assertOk()->json('result');
        ProjectAssistant::assertNeverPrompted();
        ($this->send)($schema[1]['schema'][0]['props']['sources'][0], 'askAgent', ['replyTo' => $parent])->assertNotFound();
        ($this->send)($source, 'askAgent', ['replyTo' => $parent, 'choices' => ['private'], 'confirmed' => true])->assertOk()->assertJsonPath('result', true);
        ProjectAssistant::assertPrompted(static fn (AgentPrompt $prompt): bool => $prompt->tools === [] && json_decode($prompt->prompt, true) === ['replyTo' => $case['message'], 'question' => $case['question']]);
        expect(DB::table('agent_conversations')->count())->toBe(0)
            ->and(($this->open)()[0]['props']['sources'][0]['entries'][0]['data']['read'])->toBeFalse();
        $this->actingAs($this->bob);
        $other = ($this->open)()[0]['props']['sources'][0];
        expect($other['props'])->not->toHaveKey('agent')
            ->and($other['entries'][0]['data'])->toMatchArray(['agent' => true, 'author' => null, 'body' => $case['answer'], 'replyTo' => $other['entries'][1]['id']]);
        ($this->send)($other, 'askAgent', ['agent' => $source['props']['agent']])->assertForbidden();
    });

    it('rechecks the record before publishing and keeps the question when access changes', function (): void {
        $case = $this->case;
        ProjectAssistant::fake([static function () use ($case): string {
            DB::table('projects')->where('id', 1)->update(['visible' => false]);

            return $case['withheld'];
        }])->preventStrayPrompts();
        $source = ($this->open)()[1]['schema'][0]['props']['sources'][0];
        ($this->send)($source, 'askAgent')->assertOk()->assertJsonPath('result', false);
        ProjectAssistant::assertPrompted($case['question']);
        $this->assertDatabaseHas('projects', ['id' => 1, 'visible' => false]);
        expect(DB::table('filament_discussion_messages')->pluck('body')->all())->toBe([$case['question']]);
    });

    it('rechecks page access with the current user before publishing', function (): void {
        $this->orders->authorizeAccess(static fn (): Response => auth()->user()->name === 'Alice' ? Response::allow() : Response::deny());
        ProjectAssistant::fake([static function (): string {
            Member::where('name', 'Alice')->update(['name' => 'Former admin']);

            return 'Withheld';
        }])->preventStrayPrompts();
        $source = ($this->open)()[1]['schema'][0]['props']['sources'][0];
        ($this->send)($source, 'askAgent')->assertOk()->assertJsonPath('result', false);
        ProjectAssistant::assertPrompted($this->case['question']);
        expect(DB::table('filament_discussion_messages')->count())->toBe(1);
    });

    it('withholds an answer when the enclosing form becomes disabled', function (): void {
        $form = Form::make('details')->schema([Timeline::make()->sources([Discussion::forPage()->authorizeUsing(static fn (): bool => true)->allowAgentParticipation()])]);
        $this->orders->content([$form]);
        ProjectAssistant::fake([static function () use ($form): string {
            $form->disabled();

            return 'Withheld';
        }])->preventStrayPrompts();
        $source = ($this->open)()[0]['schema'][0]['props']['sources'][0];
        ($this->send)($source, 'askAgent')->assertOk()->assertJsonPath('result', false);
        ProjectAssistant::assertPrompted($this->case['question']);
        expect(DB::table('filament_discussion_messages')->count())->toBe(1);
    });

    it('rechecks tenant membership against the current organization before publishing', function (): void {
        DB::statement('create table organizations (id integer primary key, slug text, suspended boolean)');
        DB::statement("insert into organizations values (1, 'north', 0)");
        Panel::make('teams')->login()->canAccessPanel(true)->tenant(Organization::class, 'slug')
            ->agent(Agent::make(ProjectAssistant::class))
            ->pages([Page::make('home')->content([Timeline::make()->sources([$this->discussion])])])->register();
        ProjectAssistant::fake([static function (): string {
            DB::table('organizations')->where('id', 1)->update(['suspended' => true]);

            return 'Withheld';
        }])->preventStrayPrompts();
        $page = $this->get('/teams/north/home', ['X-Inertia' => 'true'])->assertOk()->json('props.page');
        $props = $page['schema'][0]['props']['sources'][0]['props'];
        $this->postJson($page['methodsUrl'], [
            'component' => 'timeline', 'method' => 'dispatch:askAgent',
            'arguments' => ['scope' => $props['scope'], 'agent' => $props['agent'], 'body' => $this->case['question']],
        ])->assertOk()->assertJsonPath('result', false);
        ProjectAssistant::assertPrompted($this->case['question']);
        $this->assertDatabaseHas('organizations', ['id' => 1, 'suspended' => true]);
        expect(DB::table('filament_discussion_messages')->count())->toBe(1);
    });

    it('refuses stale registrations and middleware that can restore tools', function (): void {
        $source = ($this->open)()[0]['props']['sources'][0];
        $this->orders->agent(Agent::make(GeneralAssistant::class));
        ($this->send)($source, 'askAgent')->assertForbidden();
        $this->orders->agent(Agent::make(MiddlewareAssistant::class));
        expect(($this->open)()[0]['props']['sources'][0]['props'])->not->toHaveKey('agent');
        ($this->send)($source, 'askAgent')->assertForbidden();
        expect(DB::table('filament_discussion_messages')->count())->toBe(0);
    });
});

it('keeps history in its verified tenant even for members of both tenants', function (): void {
    DB::statement('create table organizations (id integer primary key, slug text)');
    DB::statement("insert into organizations values (1, 'north'), (2, 'south')");
    Panel::make('teams')->login()->canAccessPanel(true)->tenant(Organization::class, 'slug')
        ->pages([Page::make('home')->agent(Agent::make(GeneralAssistant::class))])->register();
    GeneralAssistant::fake(['North only'])->preventStrayPrompts();
    $visit = fn (string $tenant) => $this->get("/teams/{$tenant}/home", ['X-Inertia' => 'true'])->assertOk()->json('props');
    $north = $visit('north');
    $south = $visit('south');
    $ask = fn (array $props, string $method, array $arguments) => $this->postJson($props['page']['methodsUrl'], [
        'component' => 'filament:agent', 'method' => $method, 'arguments' => $arguments + ['scope' => $props['panel']['agent']['scope']],
    ]);
    $id = $ask($north, 'send', ['question' => 'Who can see this?', 'source' => $north['panel']['agent']['source']['key']])->assertOk()->json('result.id');
    $ask($south, 'list', [])->assertOk()->assertJsonPath('result.items', []);
    $ask($south, 'open', ['id' => $id])->assertNotFound();
    $ask($south, 'send', ['id' => $id, 'revision' => 1, 'question' => 'Continue'])->assertNotFound();
    $ask($north, 'open', ['id' => $id])->assertOk()->assertJsonPath('result.messages.0.answer', 'North only');
});

it('continues with the original project and agent and rechecks removed context before showing history', function (): void {
    $cases = $this->cases;
    GeneralAssistant::fake([])->preventStrayPrompts();
    $responses = [];

    foreach (['first', 'resume', 'compare', 'detach'] as $turn) {
        foreach (array_keys($cases[$turn]['reads']) as $item) {
            $responses[] = new ToolCall($turn . count($responses), 'readContext', ['item' => $item]);
        }
        $responses[] = $cases[$turn]['answer'];
    }
    ProjectAssistant::fake($responses)->preventStrayPrompts();
    $first = ($this->visitAgent)('projects/1');
    expect(array_column($first['source']['choices'], 'field'))->toBe(['name']);
    $name = $first['source']['choices'][0]['key'];
    expect($first['source']['defaults'])->toBe([$name]);
    $scope = ['scope' => $first['scope']];
    $thread = ($this->ask)('projects/1', 'send', $scope + [
        'source' => $first['source']['key'], 'question' => $cases['first']['question'], 'choices' => [$name],
    ])->assertOk()->assertJsonPath('result.messages.0.answer', $cases['first']['answer'])->json('result');
    expect($this->reads)->toBe($cases['first']['reads']);
    $this->reads = [];
    $reference = $scope + ['id' => $thread['id']];
    $next = ($this->visitAgent)('projects/2');
    ($this->ask)('projects/2', 'open', $reference)->assertOk()->assertJsonPath('result.title', 'View #1');
    ($this->ask)('home', 'send', $reference + [
        'revision' => 1, 'question' => $cases['resume']['question'], 'choices' => [$name],
    ])->assertOk()->assertJsonPath('result.messages.1.answer', $cases['resume']['answer'])->assertJsonPath('result.messages.1.coverage', []);
    expect($this->reads)->toBe($cases['resume']['reads']);
    ($this->ask)('home', 'send', $reference + ['revision' => $cases['replay']['revision'], 'question' => 'Replay'])->assertStatus($cases['replay']['status']);
    ($this->ask)('projects/2', 'send', $reference + [
        'revision' => 2, 'source' => $next['source']['key'], 'question' => $cases['compare']['question'],
        'choices' => [$name, $next['source']['choices'][0]['key']],
    ])->assertOk()->assertJsonCount(2, 'result.attached')->assertJsonCount(2, 'result.messages.2.coverage');
    expect($this->reads)->toBe($cases['compare']['reads']);
    ($this->ask)('home', 'send', $reference + ['revision' => 3, 'question' => $cases['detach']['question']])->assertOk()->assertJsonPath('result.attached', []);

    foreach (['first', 'resume', 'compare', 'detach'] as $name) {
        ProjectAssistant::assertPrompted(static fn (AgentPrompt $prompt): bool => $prompt->prompt === $cases[$name]['question']);
    }
    GeneralAssistant::assertNeverPrompted();
    ($this->ask)('home', 'list', $scope)->assertOk()->assertJsonCount(1, 'result.items')
        ->assertJsonPath('result.items.0.title', 'View #1')
        ->assertJsonPath('result.items.0.preview', $cases['first']['question']);
    $this->pageAccess = Response::deny();
    ($this->ask)('home', 'open', $reference)->assertNotFound();
    $this->pageAccess = Response::allow();
    ($this->ask)('home', 'open', $reference)->assertOk();
    DB::table('projects')->where('id', 2)->update(['visible' => false]);
    ($this->ask)('home', 'list', $scope)->assertOk()->assertJsonPath('result.items', $cases['revoked']['items']);
    ($this->ask)('home', 'open', $reference)->assertStatus($cases['revoked']['status']);
    ($this->ask)('home', 'send', $reference + ['revision' => 4, 'question' => $cases['revoked']['question']])->assertStatus($cases['revoked']['status']);
});

it('pages history after excluding conversations that lost access', function (): void {
    ProjectAssistant::fake(array_fill(0, 27, 'Hello'))->preventStrayPrompts();
    $page = ($this->visitAgent)('projects/1');
    $scope = ['scope' => $page['scope']];
    $other = ($this->visitAgent)('projects/2');

    foreach (range(1, 26) as $number) {
        ($this->ask)('projects/1', 'send', $scope + ['source' => $page['source']['key'], 'question' => "Question {$number}"])->assertOk();
    }

    ($this->ask)('projects/2', 'send', $scope + ['source' => $other['source']['key'], 'question' => 'Hidden question'])->assertOk();
    DB::table('projects')->where('id', 2)->update(['visible' => false]);

    ($this->ask)('home', 'list', $scope)->assertOk()->assertJsonCount(25, 'result.items')
        ->assertJsonPath('result.hasMore', true)->assertDontSee('Hidden question');
    ($this->ask)('home', 'list', $scope + ['page' => 2])->assertOk()->assertJsonCount(1, 'result.items')
        ->assertJsonPath('result.items.0.preview', 'Question 1')->assertJsonPath('result.hasMore', false);
    ($this->ask)('home', 'list', $scope + ['page' => 0])->assertUnprocessable();
});

it('offers only chosen tools from the original page and rechecks access before reusing history', function (): void {
    $read = $this->cases['read'];
    ProjectSummary::$reads = [];
    $agent = Agent::make(ProjectAssistant::class)->tools([ProjectSummary::class]);
    $this->projects->agent($agent);
    ProjectAssistant::fake(['No tools selected', new ToolCall('read', $read['tool'], []), $read['answer'], 'No new read'])->preventStrayPrompts();
    $first = ($this->visitAgent)('projects/1');
    $second = ($this->visitAgent)('projects/2');
    $scope = ['scope' => $first['scope']];
    $id = ($this->ask)('projects/1', 'send', $scope + ['source' => $first['source']['key'], 'question' => 'Hello'])->assertOk()->json('result.id');
    ProjectAssistant::assertPrompted(static fn (AgentPrompt $prompt): bool => $prompt->tools === []);
    $turn = $scope + ['id' => $id, 'revision' => 1, 'question' => $read['question'], 'source' => $second['source']['key']];
    ($this->ask)('projects/2', 'send', $turn + ['choices' => [$second['source']['choices'][0]['key']]])->assertUnprocessable();
    ($this->ask)('projects/2', 'send', $turn + ['choices' => [$first['source']['choices'][0]['key']]])
        ->assertOk()->assertJsonPath('result.messages.1.answer', $read['answer'])
        ->assertJsonPath('result.messages.1.coverage.0.ran', true);
    ($this->ask)('projects/2', 'send', ['revision' => 2, 'choices' => [$first['source']['choices'][0]['key']]] + $turn)
        ->assertOk()->assertJsonPath('result.messages.2.coverage.0.ran', false);
    ($this->ask)('home', 'open', $scope + ['id' => $id])->assertOk();
    expect(ProjectSummary::$reads)->toBe([$read['result']]);
    $agent->tools([]);
    ($this->ask)('home', 'open', $scope + ['id' => $id])->assertNotFound();
    ($this->ask)('home', 'list', $scope)->assertOk()->assertJsonPath('result.items', []);
});

it('offers resource tools under access and runs only the selected ones', function (): void {
    $results = [];
    Event::listen(ToolInvoked::class, static function (ToolInvoked $event) use (&$results): void {
        $results[$event->tool->name()] = json_decode($event->result, true);
    });
    $this->projects->actions([EditAction::make()])
        ->agent(Agent::make(ProjectAssistant::class)->resourceTools(['projects' => ['read', 'list', 'update']]));
    expect(app('filament.panels.admin')->inspect()->toArray()['resources']['projects']['actions']['edit']['agent'])
        ->toMatchArray(['tool' => 'projects_update', 'agents' => ['resources.projects'], 'input' => ['state' => 'dynamic', 'source' => 'attribute access']]);
    $this->app->setLocale('ar');
    expect(array_column(($this->visitAgent)('projects/1')['source']['choices'], 'label'))->toContain('قراءة project', 'عرض قائمة projects', 'تحديث project');
    $this->app->setLocale('en');
    $page = ($this->visitAgent)('projects/1');
    $choices = array_column($page['source']['choices'], 'key', 'label');
    expect($choices)->toHaveKeys(['Read project', 'List projects', 'Update project'])
        ->and(array_column($page['source']['choices'], 'changes', 'label'))->toBe(['Update project' => true]);
    ProjectAssistant::fake([new ToolCall('list', 'projects_list', ['page' => ['size' => 5]]), 'Atlas and Orion'])->preventStrayPrompts();
    ($this->ask)('projects/1', 'send', [
        'scope' => $page['scope'], 'source' => $page['source']['key'], 'question' => 'List the projects.', 'choices' => [$choices['List projects']],
    ])->assertOk();
    ProjectAssistant::assertPrompted(static fn (AgentPrompt $prompt): bool => ! array_diff(['projects_list'], $names = array_map(static fn (Tool $tool): string => $tool->name(), $prompt->tools)) && ! array_intersect(['projects_read', 'projects_update'], $names));
    expect($results['projects_list']['data'])->toBe([
        ['type' => 'projects', 'id' => '1', 'attributes' => ['name' => 'Atlas']],
        ['type' => 'projects', 'id' => '2', 'attributes' => ['name' => 'Orion']],
    ]);

    ProjectAssistant::fake([new ToolCall('rename', 'projects_update', ['key' => '1', 'attributes' => ['name' => 'Atlas UK']]), 'Renamed'])->preventStrayPrompts();
    ($this->ask)('projects/1', 'send', [
        'scope' => $page['scope'], 'source' => $page['source']['key'], 'question' => 'Rename Atlas.', 'choices' => [$choices['Update project']],
    ])->assertOk()->assertJsonPath('result.messages.0.coverage.0', ['title' => 'View #1', 'kind' => 'tool', 'label' => 'Update project', 'ran' => true]);
    expect($results['projects_update']['meta']['outcome'])->toBe('success')
        ->and(Project::find(1)->name)->toBe('Atlas UK');
});

it('prevents middleware from invoking an unselected tool', function (): void {
    ProjectSummary::$reads = [];
    $this->projects->agent(Agent::make(MiddlewareAssistant::class));
    MiddlewareAssistant::fake([new ToolCall('read', 'projectSummary', []), 'Withheld'])->preventStrayPrompts();
    $page = ($this->visitAgent)('projects/1');
    ($this->ask)('projects/1', 'send', ['scope' => $page['scope'], 'source' => $page['source']['key'], 'question' => 'What is the project called?'])->assertConflict();
    expect(ProjectSummary::$reads)->toBeEmpty();
});

it('offers only approved views and rechecks saved inputs on every live read without another prompt', function (): void {
    $case = $this->cases['views'];
    $agent = Agent::make(ProjectAssistant::class)->views(static fn (Project $subject): array => $subject->name === 'Atlas' ? [
        View::make('projects')->input('direction', ['asc', 'desc']),
        View::result('summary')->input('text'),
    ] : []);
    $this->projects->agent($agent);
    $calls = [];

    foreach ([$case['live'], $case['result'], ...$case['invalid']] as $index => $arguments) {
        $calls[] = new ToolCall("show-{$index}", $case['tool'], $arguments);
    }

    ProjectAssistant::fake([...$calls, $case['answer']])->preventStrayPrompts();
    $page = ($this->visitAgent)('projects/1');
    $id = ($this->ask)('projects/1', 'send', [
        'scope' => $page['scope'], 'source' => $page['source']['key'], 'question' => $case['question'],
    ])->assertOk()->assertJsonPath('result.messages.0.views', $case['expected'])->json('result.id');
    $request = ['scope' => $page['scope'], 'id' => $id];
    $reference = $request + ['message' => 0, 'view' => 0];
    ($this->ask)('home', 'view', $reference)->assertExactJson(['result' => ['available' => true]]);
    ($this->ask)('home', 'view', $request + ['message' => 0, 'view' => 1])->assertNotFound();
    ($this->ask)('home', 'open', $request)->assertJsonPath('result.revision', 1)->assertJsonMissingPath('result.edits')
        ->assertJsonPath('result.messages.0.views', $case['expected']);
    $agent->views([View::make('projects')->input('direction', ['asc']), View::make('summary')->input('text')]);
    ($this->ask)('home', 'view', $reference)->assertNotFound();
    ($this->ask)('home', 'open', $request)->assertJsonPath('result.messages.0.views', [null, null]);
});

it('rechecks the selected tool before the SDK invokes it', function (): void {
    ProjectSummary::$reads = [];
    $agent = Agent::make(ProjectAssistant::class)->tools([ProjectSummary::class]);
    $this->projects->agent($agent);
    ProjectAssistant::fake([static function () use ($agent): ToolCall {
        $agent->tools([]);

        return new ToolCall('read', 'projectSummary', []);
    }, 'Withheld'])->preventStrayPrompts();
    $page = ($this->visitAgent)('projects/1');
    ($this->ask)('projects/1', 'send', [
        'scope' => $page['scope'], 'source' => $page['source']['key'], 'question' => 'What is the project called?',
        'choices' => [$page['source']['choices'][0]['key']],
    ])->assertNotFound();
    expect(ProjectSummary::$reads)->toBeEmpty();
});

it('rechecks resource access before running a selected tool', function (): void {
    ProjectSummary::$reads = [];
    $this->projects->agent(Agent::make(ProjectAssistant::class)->tools([ProjectSummary::class]));
    ProjectAssistant::fake([function (): ToolCall {
        $this->projects->authorizeResourceUsing(static fn (): bool => false);

        return new ToolCall('read', 'projectSummary', []);
    }, 'Withheld'])->preventStrayPrompts();
    $page = ($this->visitAgent)('projects/1');
    ($this->ask)('projects/1', 'send', [
        'scope' => $page['scope'], 'source' => $page['source']['key'], 'question' => 'What is the project called?',
        'choices' => [$page['source']['choices'][0]['key']],
    ])->assertNotFound();
    expect(ProjectSummary::$reads)->toBeEmpty();
});

it('reads the edited project when its route key matches another project’s primary key', function (): void {
    DB::table('projects')->where('id', 1)->update(['name' => '2']);
    $this->withHeader('X-Workspace', 'studio');
    Panel::make('work')->canAccessPanel(true)->pages([Page::make('home')])->resources([
        Resource::make(NamedProject::class)->slug('projects')
            ->attributes([Attribute::make('name')])
            ->form(Schema::make()->components([TextInput::make('name')]))
            ->actions([EditAction::make()->authorize(static fn (): bool => request()->header('X-Workspace') === 'studio')])
            ->agent(Agent::make(ProjectAssistant::class))
            ->pages(['edit' => EditRecord::route('/{record}/edit')->agentContext(AgentContext::make()->defaultRecord(['name']))]),
    ])->register();
    $item = '1:original:record:name';
    ProjectAssistant::fake([new ToolCall('read', 'readContext', ['item' => $item]), '2'])->preventStrayPrompts();
    $page = $this->get('/work/projects/2/edit', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state.name', '2')->json('props.panel.agent');
    $id = $this->postJson('/work/projects/2/edit', ['component' => 'filament:agent', 'method' => 'send', 'arguments' => [
        'scope' => $page['scope'], 'source' => $page['source']['key'], 'question' => 'What is the project called?',
        'choices' => [$page['source']['choices'][0]['key']],
    ]])->assertOk()->json('result.id');
    expect($this->reads)->toBe([$item => '2']);

    $open = ['component' => 'filament:agent', 'method' => 'open', 'arguments' => ['scope' => $page['scope'], 'id' => $id]];
    $this->postJson('/work/home', $open)->assertOk();
    $this->withHeader('X-Workspace', 'other')->postJson('/work/home', $open)->assertNotFound();
});

it('fetches current record data at tool invocation and refuses revoked access', function (): void {
    $item = '1:original:record:name';
    ProjectAssistant::fake([
        static function () use ($item): ToolCall {
            DB::table('projects')->where('id', 1)->update(['name' => 'Renamed']);

            return new ToolCall('fresh', 'readContext', ['item' => $item]);
        },
        'Renamed',
        static function () use ($item): ToolCall {
            DB::table('projects')->where('id', 1)->update(['visible' => false]);

            return new ToolCall('revoked', 'readContext', ['item' => $item]);
        },
        'Withheld',
    ])->preventStrayPrompts();
    $page = ($this->visitAgent)('projects/1');
    $request = [
        'scope' => $page['scope'], 'source' => $page['source']['key'], 'question' => 'What is the project called?',
        'choices' => [$page['source']['choices'][0]['key']],
    ];
    ($this->ask)('projects/1', 'send', $request)->assertOk();
    expect($this->reads)->toBe([$item => 'Renamed']);
    $this->reads = [];
    ($this->ask)('projects/1', 'send', $request)->assertNotFound();
    expect($this->reads)->toBeEmpty();
});

it('only offers identifiable manual draft subjects and distinguishes forms with the same field name', function (): void {
    Panel::make('work')->canAccessPanel(true)->agent(Agent::make(GeneralAssistant::class))
        ->pages([Page::make('edit')
            ->agentContext(AgentContext::make()->draft('billing', ['name'])->draft('shipping', ['name'])->draft('unknown', ['name']))
            ->content([
                Form::make('billing')->subject(['id' => 1])->subjectKey('1')->schema([TextInput::make('name')]),
                Form::make('shipping')->subject(['id' => 2])->subjectKey('2')->schema([TextInput::make('name')]),
                Form::make('unknown')->subject(['id' => 3])->schema([TextInput::make('name')]),
            ]),
        ])->register();
    $choices = $this->get('/work/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.panel.agent.source.choices');
    expect(array_column($choices, 'component'))->toBe(['billing', 'shipping']);
});

it('keeps a draft on the original query and refuses a different form subject', function (): void {
    $project = 1;
    Panel::make('work')->canAccessPanel(true)->agent(Agent::make(GeneralAssistant::class))
        ->pages([Page::make('edit')
            ->agentContext(AgentContext::make()->draft('project', ['name']))
            ->content([Form::make('project')
                ->subject(static function () use (&$project): Project {
                    return Project::findOrFail(request()->query('id') === 'current' ? $project : 2);
                })
                ->schema([TextInput::make('name')])]),
        ])->register();
    GeneralAssistant::fake(['Atlas'])->preventStrayPrompts();
    $visit = fn (string $id) => $this->get('/work/edit?id=' . $id, ['X-Inertia' => 'true'])->assertOk()->json('props');
    $first = $visit('current');
    $source = $first['panel']['agent']['source'];
    $key = $source['choices'][0]['key'];
    $scope = $first['panel']['agent']['scope'];
    $id = $this->postJson($first['page']['methodsUrl'], [
        'component' => 'filament:agent', 'method' => 'send',
        'arguments' => ['scope' => $scope, 'source' => $source['key'], 'question' => 'Which project?', 'choices' => [$key], 'draft' => [$key => 'Atlas']],
    ])->assertOk()->json('result.id');
    $second = $visit('2');
    $open = fn () => $this->postJson($second['page']['methodsUrl'], [
        'component' => 'filament:agent', 'method' => 'open', 'arguments' => ['scope' => $scope, 'id' => $id],
    ]);
    $open()->assertOk()->assertJsonPath('result.attached', []);
    expect($second['panel']['agent']['source']['key'])->not->toBe($source['key']);
    $project = 2;
    $open()->assertNotFound();
});

it('does not transfer a resource conversation to a panel agent of the same class', function (): void {
    $this->projects->agent(Agent::make(GeneralAssistant::class));
    GeneralAssistant::fake(['Atlas'])->preventStrayPrompts();
    $page = ($this->visitAgent)('projects/1');
    $scope = ['scope' => $page['scope']];
    $id = ($this->ask)('projects/1', 'send', $scope + ['source' => $page['source']['key'], 'question' => 'Which project?'])->assertOk()->json('result.id');

    $this->projects->agent(null);
    ($this->ask)('home', 'open', $scope + ['id' => $id])->assertNotFound();
    ($this->ask)('home', 'send', $scope + ['id' => $id, 'revision' => 1, 'question' => 'Continue'])->assertNotFound();
});

it('starts only on enabled pages and shares only explicitly selected draft values', function (): void {
    $draft = $this->cases['draft'];
    $suggestion = $this->cases['suggestion'];
    GeneralAssistant::fake([
        $draft['unshared']['answer'],
        new ToolCall('name', 'readContext', ['item' => $draft['shared']['item']]),
        $draft['shared']['answer'],
        new ToolCall('suggest', $suggestion['tool'], $suggestion['arguments']),
        $suggestion['answer'],
    ])->preventStrayPrompts();
    $disabled = ($this->visitAgent)('billing');
    expect($disabled)->not->toHaveKey('source');
    ($this->ask)('billing', 'send', ['scope' => $disabled['scope'], 'question' => 'Hello'])->assertNotFound();
    $path = 'projects/1/edit';
    $edit = ($this->visitAgent)($path);
    expect(array_column($edit['source']['choices'], 'field'))->toBe(['name', 'description']);
    expect(array_column($edit['source']['choices'], 'label'))->toBe(['Project name', 'Description']);
    expect($edit['source']['choices'][0]['editable'])->toBeTrue();
    expect($edit['source']['choices'][1])->not->toHaveKey('editable');
    $keys = array_column($edit['source']['choices'], 'key', 'field');
    expect($edit['source']['defaults'])->toBe(array_map(static fn (string $field): string => $keys[$field], $draft['defaults']));
    $key = $keys['name'];
    $request = ['scope' => $edit['scope'], 'source' => $edit['source']['key'], 'draft' => [$key => $draft['name'], 'secret' => $draft['secret']]];
    ($this->ask)($path, 'send', $request + ['question' => $draft['unshared']['question']])->assertOk();
    ($this->ask)($path, 'send', $request + ['question' => $draft['shared']['question'], 'choices' => ['secret']])->assertStatus($draft['invalidStatus']);
    $id = ($this->ask)($path, 'send', $request + ['question' => $draft['shared']['question'], 'choices' => [$key]])->assertOk()->json('result.id');
    GeneralAssistant::assertPrompted($draft['unshared']['question']);
    GeneralAssistant::assertPrompted(static fn (AgentPrompt $prompt): bool => $prompt->prompt === $draft['shared']['question']);
    expect($this->reads)->toBe([$draft['shared']['item'] => $draft['name']]);
    ($this->ask)($path, 'send', $request + ['id' => $id, 'revision' => 1, 'question' => $suggestion['question'], 'choices' => [$key]])
        ->assertOk()->assertJsonMissingPath('result.edits')
        ->assertJsonPath('result.messages.1.suggestions.0.original', $draft['name'])
        ->assertJsonPath('result.messages.1.suggestions.0.choice', $key)
        ->assertJsonPath('result.messages.1.suggestions.0.label', 'Project name')
        ->assertJsonPath('result.messages.1.suggestions.0.value', $suggestion['arguments']['value']);
    expect(Project::findOrFail(1)->name)->toBe('Atlas');
    $this->actingAs($this->bob);
    ($this->ask)('home', 'open', ['scope' => ($this->visitAgent)('home')['scope'], 'id' => $id])->assertNotFound();
});

it('requests only selected editable draft changes once and leaves competing suggestions for review', function (): void {
    $edit = $this->cases['edit'];
    $path = 'projects/1/edit';
    $agent = ($this->visitAgent)($path);
    [$name, $description] = array_column($agent['source']['choices'], 'key');
    $arguments = [
        'scope' => $agent['scope'], 'source' => $agent['source']['key'], 'question' => $edit['question'],
        'choices' => [$name, $description], 'draft' => [$name => null, $description => 'Keep this'],
    ];
    GeneralAssistant::fake([
        new ToolCall('denied', $edit['tool'], ['target' => 'draft:edit:description', 'value' => 'Not allowed']),
        new ToolCall('edit', $edit['tool'], $edit['arguments']),
        $edit['answer'],
        new ToolCall('suggest', 'suggestChange', ['target' => 'draft:edit:name', 'value' => 'Proposed']),
        new ToolCall('edit-again', $edit['tool'], $edit['arguments']),
        $edit['answer'],
    ])->preventStrayPrompts();
    $id = ($this->ask)($path, 'send', $arguments)->assertOk()
        ->assertJsonPath('result.edits', [$name])
        ->assertJsonCount(1, 'result.messages.0.suggestions')
        ->assertJsonPath('result.messages.0.suggestions.0.original', null)
        ->assertJsonPath('result.messages.0.suggestions.0.value', $edit['arguments']['value'])
        ->json('result.id');
    ($this->ask)($path, 'open', ['scope' => $agent['scope'], 'id' => $id])->assertOk()
        ->assertJsonMissingPath('result.edits')->assertJsonPath('result.messages.0.suggestions.0.choice', $name);
    ($this->ask)($path, 'send', $arguments + ['id' => $id, 'revision' => 1])->assertOk()
        ->assertJsonMissingPath('result.edits')->assertJsonPath('result.messages.1.suggestions.0.value', 'Proposed');
    expect(Project::findOrFail(1)->name)->toBe('Atlas');
});

it('offers overlapping page context once and reads only the chosen value', function (): void {
    Panel::make('work')->canAccessPanel(true)->agent(Agent::make(GeneralAssistant::class))
        ->pages([Page::make('home')->agentContext(AgentContext::make()
            ->defaultPage(['region' => 'Europe'])
            ->defaultPage(static fn (): array => ['currency' => 'GBP', 'language' => 'English'])
            ->page(['currency' => 'USD', 'time_zone' => 'London']))])->register();

    GeneralAssistant::fake([new ToolCall('currency', 'readContext', ['item' => '1:original:page:currency']), 'GBP'])->preventStrayPrompts();
    $agent = $this->get('/work/home', ['X-Inertia' => 'true'])->assertOk()->json('props.panel.agent');
    $source = $agent['source'];
    $keys = array_column($source['choices'], 'key', 'field');
    expect(array_column($source['choices'], 'field'))->toBe(['currency', 'language', 'time_zone'])
        ->and($source['defaults'])->toBe([$keys['currency'], $keys['language']]);

    $this->postJson('/work/home', [
        'component' => 'filament:agent', 'method' => 'send',
        'arguments' => ['scope' => $agent['scope'], 'source' => $source['key'], 'question' => 'Which currency?', 'choices' => [$keys['currency']]],
    ])->assertOk()->assertJsonCount(1, 'result.attached');
    GeneralAssistant::assertPrompted(static fn (AgentPrompt $prompt): bool => $prompt->prompt === 'Which currency?');
    expect($this->reads)->toBe(['1:original:page:currency' => 'GBP']);
});

it('limits table suggestions to supported settings and keeps selected records explicit', function (): void {
    ProjectAssistant::fake([
        new ToolCall('record', 'readContext', ['item' => '1:original:selection']),
        new ToolCall('view', 'readContext', ['item' => '2:original:table:table']),
        new ToolCall('invalid', 'suggestChange', ['target' => 'sort:table:budget', 'value' => 'asc']),
        new ToolCall('numeric', 'suggestChange', ['target' => 'filter:table:cost:amount', 'value' => '11']),
        new ToolCall('sort', 'suggestChange', ['target' => 'sort:table:name', 'value' => 'desc']),
        new ToolCall('filter', 'suggestChange', ['target' => 'filter:table:name', 'value' => 'Orion']),
        'Try this view.',
    ])->preventStrayPrompts();
    $page = ($this->visitAgent)('projects');
    $this->canLoadRows = false;
    $choices = $page['source']['choices'];
    expect(array_column($choices, 'kind'))->toBe(['selection', 'selection', 'table']);
    expect($page['source']['defaults'])->toBe([$choices[2]['key']]);
    $id = ($this->ask)('projects', 'send', [
        'source' => $page['source']['key'], 'scope' => $page['scope'], 'question' => 'Sort and filter', 'choices' => [$choices[0]['key'], $choices[2]['key']],
        'tables' => [$choices[2]['key'] => ['filter:table:name' => 'At', 'sort:table:urgent' => 'asc']],
    ])->assertOk()->assertJsonCount(2, 'result.messages.0.suggestions')
        ->assertJsonPath('result.messages.0.suggestions.0.kind', 'sort')->assertJsonPath('result.messages.0.suggestions.1.kind', 'filter')->json('result.id');
    ProjectAssistant::assertPrompted(static fn (AgentPrompt $prompt): bool => $prompt->prompt === 'Sort and filter');
    expect($this->reads)->toBe([
        '1:original:selection' => ['name' => 'Atlas'],
        '2:original:table:table' => ['filter:table:name' => 'At', 'sort:table:urgent' => 'asc'],
    ]);

    ($this->ask)('home', 'open', ['scope' => $page['scope'], 'id' => $id])->assertOk();
    $this->canSort = false;
    ($this->ask)('home', 'open', ['scope' => $page['scope'], 'id' => $id])->assertNotFound();
});

it('keeps verified answers available without retrying an incomplete turn', function (): void {
    ProjectAssistant::fake(['Atlas', ' '])->preventStrayPrompts();
    $page = ($this->visitAgent)('projects/1');
    $scope = ['scope' => $page['scope']];
    $id = ($this->ask)('projects/1', 'send', $scope + ['source' => $page['source']['key'], 'question' => 'Project name?'])->assertOk()->json('result.id');
    $turn = $scope + ['id' => $id, 'revision' => 1, 'question' => 'Suggest a clearer name.'];
    ($this->ask)('home', 'send', $turn)->assertConflict();
    ($this->ask)('home', 'list', $scope)->assertOk()->assertJsonPath('result.items.0.id', $id);
    ($this->ask)('home', 'open', $scope + ['id' => $id])->assertOk()->assertJsonPath('result.revision', 0)
        ->assertJsonCount(1, 'result.messages')->assertJsonPath('result.messages.0.answer', 'Atlas');
    ($this->ask)('home', 'send', $turn)->assertConflict();
    ($this->ask)('home', 'send', ['revision' => 0] + $turn)->assertUnprocessable();
});

it('separates private history from shared answers and rechecks the fixed audience before publication and on open', function (): void {
    $this->projects->agent(Agent::make(ProjectAssistant::class)
        ->authorizeUsing(static fn (Member $participant): bool => $participant->name !== 'Revoked' || request()->header('X-Workspace') === 'studio')
        ->audienceUsing(static fn () => Member::all()));
    ProjectAssistant::fake(['Private answer', 'Shared answer', static function (): string {
        Member::where('name', 'Bob')->update(['name' => 'Revoked']);

        return 'Withheld answer';
    }])->preventStrayPrompts();
    $page = ($this->visitAgent)('projects/1');
    $source = $page['source'];
    expect($source['audience']['names'])->toBe(['Bob']);
    $request = ['source' => $source['key'], 'scope' => $page['scope'], 'question' => 'Private question'];
    $private = ($this->ask)('projects/1', 'send', $request)->assertOk()->json('result.id');
    $shared = $request + ['audience' => $source['audience']['key']];
    ($this->ask)('projects/1', 'send', $shared + ['id' => $private, 'revision' => 1])->assertUnprocessable();
    ($this->ask)('projects/1', 'send', $shared + ['choices' => [$source['choices'][0]['key']]])->assertUnprocessable();
    $id = ($this->ask)('projects/1', 'send', $shared)->assertOk()->json('result.id');
    ProjectAssistant::assertPrompted(static fn (AgentPrompt $prompt): bool => $prompt->tools === [] && $prompt->prompt === 'Private question');
    $alice = auth()->user();
    $this->actingAs($this->bob);
    $scope = ['scope' => ($this->visitAgent)('home')['scope']];
    ($this->ask)('home', 'list', $scope)->assertOk()->assertJsonCount(1, 'result.items')->assertDontSee('Private')
        ->assertJsonPath('result.items.0.shared', true)->assertJsonPath('result.items.0.preview', 'Shared answer');
    ($this->ask)('home', 'open', $scope + ['id' => $private])->assertNotFound();
    ($this->ask)('home', 'open', $scope + ['id' => $id])->assertOk()->assertJsonPath('result.readOnly', true)
        ->assertJsonPath('result.messages.0.answer', 'Shared answer')->assertDontSee('Private');
    ($this->ask)('home', 'send', $scope + ['id' => $id, 'revision' => 1, 'question' => 'Continue'])->assertNotFound();
    $this->actingAs($alice);
    ($this->ask)('projects/1', 'send', $shared)->assertNotFound()->assertDontSee('Withheld answer');
    $this->withHeader('X-Workspace', 'studio');
    ($this->ask)('home', 'open', ['scope' => $page['scope'], 'id' => $id])->assertNotFound();
    ($this->ask)('home', 'open', ['scope' => $page['scope'], 'id' => $private])->assertOk();
});
