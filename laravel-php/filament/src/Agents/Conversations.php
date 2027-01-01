<?php

namespace Filament\Agents;

use Closure;
use Filament\Collaboration\Audience;
use Filament\Collaboration\MessageStore;
use Filament\Context;
use Filament\Page;
use Filament\Schemas\ComponentOrigin;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\Agent as LaravelAgent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Contracts\VerifiesConversationOwnership;
use Laravel\Ai\Events\InvokingTool;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Step;
use Laravel\Ai\Responses\Data\ToolResult;
use LogicException;
use WeakMap;

/**
 * @internal
 *
 * @phpstan-type Location array{page: string, route: string, record: ?string, query: array<array-key, mixed>, used: list<string>}
 * @phpstan-type ViewRequest array{name: string, inputs: array<string, string>, result: bool}
 * @phpstan-type Thread array{id: string, origin: string, sdk: string, owner: string, readers: list<string>, locations: array<string, Location>, choices: list<string>, targets: list<string>, messages: list<array{question: string, answer: string, coverage: list<array{title: string, kind: string, label: string, component?: string, ran?: bool}>, suggestions?: list<array<string, string|null>>, views?: list<ViewRequest>}>}
 * @phpstan-type Stored object{id: string, context: string, revision: int, updated_at: string}
 */
class Conversations
{
    /** @var WeakMap<LaravelAgent, Closure(Tool): void>|null */
    private static ?WeakMap $toolChecks = null;

    public static function authorizeTool(InvokingTool $event): void
    {
        if (isset(self::$toolChecks[$event->agent])) {
            self::$toolChecks[$event->agent]($event->tool);
        }
    }

    /** @param Closure(Tool): void $authorize */
    public static function prompt(LaravelAgent $agent, string | Decisions $prompt, Closure $authorize): AgentResponse
    {
        // SDK middleware can change a step's tools after `withTools()`.
        self::$toolChecks ??= new WeakMap;
        self::$toolChecks[$agent] = $authorize;

        try {
            return $agent->prompt($prompt);
        } finally {
            unset(self::$toolChecks[$agent]);
        }
    }

    private readonly string $directory;

    private readonly string $owner;

    private ?AgentSource $current = null;

    public function __construct(
        private readonly Context $context,
        private readonly Page $page,
        private readonly Authenticatable $user,
    ) {
        $this->directory = MessageStore::directory($context);
        $this->owner = hash('sha256', Audience::identity($user));
    }

    /** @return array{scope: string, source?: array{key: string, title: string, choices: list<array<string, string|true>>, defaults?: list<string>, audience?: array{key: string, names: list<string>}, tasks?: array{actions: list<array{key: string, label: string}>, audience?: array{key: string, names: list<string>}}}} */
    public function props(): array
    {
        // An inbox can read the store while the page's agent context is still being built.
        $this->current ??= AgentSource::resolve($this->context, $this->page);
        $props = ['scope' => hash_hmac('sha256', $this->directory . $this->owner, Crypt::getKey())];

        if ($this->current) {
            $props['source'] = [
                'key' => $this->current->key,
                'title' => $this->current->title,
                'choices' => array_values($this->current->choices),
            ];

            if ($this->current->defaults) {
                $props['source']['defaults'] = $this->current->defaults;
            }

            if ($this->current->taskActions !== null) {
                $props['source']['tasks'] = ['actions' => array_map(fn (string $name): array => [
                    'key' => $name, 'label' => TaskAction::label($this->current->audience->context, $this->current->page, $name),
                ], $this->current->taskActions)];
                $participants = $this->current->taskParticipants;

                if (isset($participants[$this->owner]) && count($participants) > 1) {
                    $props['source']['tasks']['audience'] = [
                        'key' => hash_hmac('sha256', 'task:' . implode('', array_keys($participants)), Crypt::getKey()),
                        'names' => array_values(array_map(Audience::displayName(...), array_diff_key($participants, [$this->owner => true]))),
                    ];
                }
            }

            if (isset($this->current->participants[$this->owner]) && count($this->current->participants) > 1) {
                $props['source']['audience'] = [
                    'key' => hash_hmac('sha256', implode('', array_keys($this->current->participants)), Crypt::getKey()),
                    'names' => array_values(array_map(Audience::displayName(...), array_diff_key($this->current->participants, [$this->owner => true]))),
                ];
            }
        }

        return $props;
    }

    private function query(bool $includeShared = false): Builder
    {
        // @phpstan-ignore filament.directQuery (Bound to the authenticated reader, panel and verified tenant.)
        return DB::table('filament_agent_conversations')->where('directory', $this->directory)->where(function (Builder $query) use ($includeShared): void {
            $query->where('owner', $this->owner);

            if ($includeShared) {
                $query->orWhereJsonContains('readers', $this->owner);
            }
        });
    }

    /** @return iterable<Task> */
    public function outstandingTasks(): iterable
    {
        /** @var Stored $row */
        foreach ($this->query(includeShared: true)->orderByDesc('updated_at')->orderByDesc('id')->lazy() as $row) {
            $data = json_decode($row->context, true, flags: JSON_THROW_ON_ERROR);

            if (is_array($data) && is_array($data['task'] ?? null) && in_array($data['task']['status'] ?? null, ['waiting', 'confirming', 'review'], true)) {
                yield Task::fromRow($row);
            }
        }
    }

    public static function owns(string $id, Authenticatable $owner): bool
    {
        $store = app(ConversationStore::class);

        return $store instanceof VerifiesConversationOwnership && $store->conversationBelongsTo($id, Conversation::participantType($owner), Conversation::participantKey($owner));
    }

    /**
     * @param  Thread  $thread
     * @return array<string, AgentSource>|null
     */
    private function sources(array $thread): ?array
    {
        $sources = [];

        foreach ($thread['locations'] as $key => $location) {
            $source = ComponentOrigin::resolvePage($this->context, $location, static function (Context $context, Page $page) use ($thread, $key, $location): ?AgentSource {
                $source = AgentSource::resolve($context, $page);

                if (! $source || $source->key !== $key || array_diff($location['used'], array_keys($source->choices))) {
                    return null;
                }

                if ($key === $thread['origin'] && $thread['targets']) {
                    $available = [];

                    foreach ($location['used'] as $choice) {
                        $available += $source->targets($choice);
                    }

                    if (array_diff($thread['targets'], array_keys($available))) {
                        return null;
                    }
                }

                return $source;
            });

            if (! $source) {
                return null;
            }

            $sources[$key] = $source;
        }

        $origin = $sources[$thread['origin']];

        if ($thread['readers'] && array_keys($origin->participants) !== $thread['readers']) {
            return null;
        }

        $owner = $thread['owner'] === $this->owner ? $this->user : ($origin->participants[$thread['owner']] ?? null);

        return $owner && self::owns($thread['sdk'], $owner) ? $sources : null;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function handle(string $method, array $arguments): array
    {
        $props = $this->props();
        abort_unless(($arguments['scope'] ?? null) === $props['scope'], 404);

        if ($method === 'delegate') {
            $source = $this->current ?? abort(404);
            abort_unless($source->taskActions !== null && ($arguments['source'] ?? null) === $source->key, 409);

            if (isset($arguments['audience'])) {
                abort_unless($arguments['audience'] === ($props['source']['tasks']['audience']['key'] ?? null), 409);
            }

            $task = Task::delegate($this->context, $source, $this->owner, $arguments);

            return $task->open($this->context, $this->user) ?? abort(404);
        }

        if ($method === 'list') {
            $page = array_key_exists('page', $arguments) ? $arguments['page'] : 1;

            if (! is_int($page) || $page < 1 || $page > 1000000) {
                abort(422);
            }

            $skip = ($page - 1) * 25;
            $items = [];

            /** @var Stored $row */
            foreach ($this->query(includeShared: true)->orderByDesc('updated_at')->orderByDesc('id')->lazy(26) as $row) {
                $data = json_decode($row->context, true, flags: JSON_THROW_ON_ERROR);

                if (is_array($data) && isset($data['task'])) {
                    $summary = Task::fromRow($row)->summary($this->context, $this->user);
                } else {
                    /** @var Thread $data */
                    $sources = $this->sources($data);
                    $summary = $sources ? [
                        'title' => $sources[$data['origin']]->title,
                        'shared' => (bool) $data['readers'],
                        'preview' => Str::limit($data['messages'][0][$data['readers'] ? 'answer' : 'question'], 100),
                    ] : null;
                }

                if (! $summary) {
                    continue;
                }

                if ($skip > 0) {
                    $skip--;

                    continue;
                }

                if (count($items) === 25) {
                    return ['items' => $items, 'hasMore' => true];
                }

                $items[] = $summary + [
                    'id' => $row->id,
                    'updatedAt' => Carbon::parse($row->updated_at, 'UTC')->toISOString(),
                ];
            }

            return ['items' => $items, 'hasMore' => false];
        }

        if (! in_array($method, ['open', 'send', 'view'], true)) {
            $id = $arguments['id'] ?? null;
            abort_unless(is_string($id) && Str::isUuid($id), 404);
            /** @var Stored $row */
            $row = $this->query(includeShared: true)->where('id', $id)->first() ?? abort(404);
            $task = Task::fromRow($row);
            $task = $task->respond($this->context, $this->user, $method, $arguments);

            return $task->open($this->context, $this->user) ?? abort(404);
        }

        /** @var array{id?: string, revision?: int, question: string, source?: string, audience?: string, choices?: list<string>, draft?: array<string, mixed>, tables?: array<string, array<string, string>>} $input */
        $input = Validator::make($arguments, [
            'id' => [$method === 'send' ? 'sometimes' : 'required', 'uuid'],
            'revision' => ['integer:strict', 'min:1'],
            'question' => [$method === 'send' ? 'required' : 'sometimes', 'string', 'max:8000'],
            'source' => ['string'],
            'audience' => ['string', 'missing_with:id'],
            'choices' => ['array', 'list', 'max:50'],
            'choices.*' => ['string', 'distinct:strict'],
            'draft' => ['array'],
            'tables' => ['array'],
            'tables.*' => ['array'],
            'tables.*.*' => ['string', 'max:8000'],
        ])->validate();

        if (isset($input['id'])) {
            /** @var Stored $row */
            $row = $this->query(includeShared: $method === 'open')->where('id', $input['id'])->first() ?? abort(404);
            $thread = json_decode($row->context, true, flags: JSON_THROW_ON_ERROR);

            if (is_array($thread) && isset($thread['task'])) {
                abort_unless($method === 'open', 409);

                return Task::fromRow($row)->open($this->context, $this->user) ?? abort(404);
            }

            /** @var Thread $thread */
            $sources = $this->sources($thread) ?? abort(404);

            if ($method === 'open') {
                return $this->present($thread, $sources, $row->revision);
            }

            if ($method === 'view') {
                /** @var array{message: int, view: int} $reference */
                $reference = Validator::make($arguments, [
                    'message' => ['required', 'integer:strict', 'min:0'],
                    'view' => ['required', 'integer:strict', 'min:0'],
                ])->validate();
                $view = $thread['messages'][$reference['message']]['views'][$reference['view']] ?? abort(404);
                abort_if($thread['readers'] || $view['result'] || ! $this->available($sources[$thread['origin']], $view), 404);

                return ['available' => true];
            }

            abort_unless(($input['revision'] ?? null) === $row->revision, 409);
        } else {
            $current = $this->current ?? abort(404);
            abort_unless(($input['source'] ?? null) === $current->key, 409);

            if (isset($input['audience'])) {
                abort_unless($input['audience'] === ($this->props()['source']['audience']['key'] ?? null), 409);
            }
            $thread = [
                'id' => (string) Str::uuid7(), 'origin' => $current->key,
                'owner' => $this->owner, 'readers' => isset($input['audience']) ? array_keys($current->participants) : [],
                'locations' => [$current->key => $current->location + ['used' => []]], 'messages' => [], 'targets' => [],
            ];
            $sources = [$current->key => $current];
        }

        if ($this->current && ($input['source'] ?? null) === $this->current->key) {
            $sources[$this->current->key] = $this->current;
        }

        $reads = [];
        $coverage = [];
        $toolNames = [];
        $draft = $input['draft'] ?? [];
        $thread['choices'] = $input['choices'] ?? [];
        abort_if($thread['readers'] && $thread['choices'], 422);

        foreach ($thread['choices'] as $index => $key) {
            $source = array_find($sources, static fn (AgentSource $source): bool => isset($source->choices[$key])) ?? abort(422);
            $choice = $source->choices[$key];
            $snapshot = null;

            abort_if(in_array($choice['kind'], ['tool', 'table'], true) && $source->key !== $thread['origin'], 422);

            if ($choice['kind'] === 'draft') {
                abort_unless($source->key === $this->current?->key && array_key_exists($key, $draft), 422);
                $snapshot = $draft[$key];
                abort_unless(is_scalar($snapshot) || $snapshot === null, 422);
            } elseif ($choice['kind'] === 'table' && isset($input['tables'][$key])) {
                abort_unless($this->current?->key === $source->key, 422);
                $snapshot = $input['tables'][$key];
                abort_if(array_diff_key($snapshot, $source->targets($key)) !== [], 422);
                $thread['targets'] = array_values(array_unique([...$thread['targets'], ...array_keys($snapshot)]));
            }

            $thread['locations'][$source->key] ??= $source->location + ['used' => []];
            $used = &$thread['locations'][$source->key]['used'];

            if (! in_array($key, $used, true)) {
                $used[] = $key;
            }

            if ($choice['kind'] === 'table' && $snapshot === null) {
                continue;
            }

            $item = ($index + 1) . ':' . ($source->key === $thread['origin'] ? 'original' : 'additional') . ':' . $choice['kind'];

            if ($choice['kind'] !== 'selection') {
                $item .= ':' . ($choice['kind'] === 'draft' ? ($choice['component'] ?? abort(422)) . ':' : '') . $choice['field'];
            }

            if ($choice['kind'] === 'tool') {
                $toolNames[$item] = $choice['field'];
            } else {
                $reads[$item] = function () use ($source, $choice, $key, $snapshot): mixed {
                    $current = ComponentOrigin::resolvePage($this->context, $source->location, AgentSource::resolve(...)) ?? abort(404);
                    abort_unless($current->key === $source->key && isset($current->choices[$key]), 404);

                    if ($choice['kind'] === 'table') {
                        abort_if(! is_array($snapshot) || array_diff_key($snapshot, $current->targets($key)) !== [], 404);

                        return (object) $snapshot;
                    }

                    return $choice['kind'] === 'draft' ? $snapshot : $current->values[$key];
                };
            }

            $coverage[$item] = [
                'title' => $source->title, 'kind' => $choice['kind'], 'label' => $choice['label'],
                ...($choice['kind'] === 'draft' ? ['component' => $choice['component'] ?? abort(422)] : []),
            ];
        }

        $origin = $thread['origin'];
        $prompt = $input['question'];
        $read = $reads !== [] ? new ReadContext($reads) : null;

        if (isset($row)) {
            // The SDK can persist even a failed turn. Never resume an unverified extension of the history.
            abort_unless($this->query()->where('id', $row->id)->where('revision', $row->revision)->update(['revision' => 0]) === 1, 409);
        }

        $suggest = null;
        $edit = null;
        $show = null;
        $response = ComponentOrigin::resolvePage($this->context, $thread['locations'][$origin], function (Context $context, Page $page) use ($thread, $prompt, $origin, $draft, $read, &$suggest, &$edit, &$show): ?AgentResponse {
            $source = AgentSource::resolve($context, $page);

            if (! $source || $source->key !== $origin || array_diff($thread['locations'][$origin]['used'], array_keys($source->choices)) || ($thread['readers'] && array_keys($source->participants) !== $thread['readers'])) {
                return null;
            }

            $targets = [];
            $editable = [];

            foreach ($thread['choices'] as $key) {
                foreach ($source->targets($key) as $name => $target) {
                    if ($target['kind'] === 'draft') {
                        if (! is_string($draft[$key]) && $draft[$key] !== null) {
                            continue;
                        }

                        $target['original'] = $draft[$key];

                        if ($source->choices[$key]['editable'] ?? false) {
                            $editable[$name] = $target;
                        }
                    }

                    $targets[$name] = $target;
                }
            }

            $suggest = $targets !== [] ? new SuggestChange($targets) : null;
            $edit = $editable !== [] ? new SuggestChange($editable, edit: true) : null;
            $show = ! $thread['readers'] && $source->views ? new ShowView($source->views) : null;
            $agent = clone app($source->agent->getAgent());

            if (! $agent instanceof Conversational || ! method_exists($agent, 'continueOrStart') || ! method_exists($agent, 'withTools')) {
                throw new LogicException('Use a conversational Laravel agent with `Promptable` and `RemembersConversations`.');
            }

            $agent->continueOrStart($thread['sdk'] ?? null, $this->user);

            if (! isset($thread['sdk']) && iterator_count($agent->messages()) > 0) {
                throw new LogicException('Start panel conversations without additional message history.');
            }

            $tools = array_intersect_key($source->tools, array_flip($thread['choices']));

            $tools = [...$tools, ...array_filter([$read, $suggest, $edit, $show])];

            $agent->withTools(array_values($tools));

            return self::prompt($agent, $prompt, function (Tool $tool) use ($tools, $read, $suggest, $edit, $show, $thread, $origin): void {
                $key = array_search($tool, $tools, true);
                abort_if($key === false, 409);

                if ($tool === $suggest || $tool === $edit || $tool === $read || $tool === $show) {
                    return;
                }

                $location = $thread['locations'][$origin];
                $current = ComponentOrigin::resolvePage($this->context, $location, AgentSource::resolve(...));
                abort_unless($current?->key === $origin && ! array_diff($location['used'], array_keys($current->choices)) && isset($current->tools[$key]) && $tool::class === $current->tools[$key]::class, 404);
            });
        }) ?? abort(404);

        $id = $response->conversationId ?? abort(404);
        abort_if(isset($thread['sdk']) && $thread['sdk'] !== $id, 404);
        $thread['sdk'] = $id;
        $suggestions = $suggest->suggestions ?? [];
        $edits = array_diff_key($edit->suggestions ?? [], $suggestions);
        $suggestions += $edits;
        $thread['targets'] = array_values(array_unique([...$thread['targets'], ...array_keys($suggestions)]));
        $sources = $this->sources($thread) ?? abort(404);

        abort_if(
            $response->steps->last()?->finishReason !== FinishReason::Stop ||
            $response->steps->contains(static fn (Step $step): bool => $step->providerToolCalls !== []) ||
            $response->pendingApprovals->isNotEmpty() ||
            $response->toolResults->contains(static fn (ToolResult $result): bool => ! $result->successful()) ||
            blank($response->text),
            409,
        );

        $usedItems = [];

        foreach ($coverage as $item => $details) {
            if (isset($toolNames[$item])) {
                $details['ran'] = $response->toolResults->contains(static fn (ToolResult $result): bool => $result->name === $toolNames[$item]);
            } elseif (! isset($read->read[$item])) {
                continue;
            }

            $usedItems[] = $details;
        }

        $thread['messages'][] = [
            'question' => $input['question'], 'answer' => $response->text, 'coverage' => $usedItems,
            ...($suggestions ? ['suggestions' => array_values($suggestions)] : []),
            ...($show?->requests ? ['views' => array_values($show->requests)] : []),
        ];
        $revision = ($row->revision ?? 0) + 1;
        $data = ['context' => json_encode($thread, JSON_THROW_ON_ERROR), 'revision' => $revision, 'updated_at' => now()];

        if (isset($row)) {
            abort_unless($this->query()->where('id', $row->id)->where('revision', 0)->update($data) === 1, 409);
        } else {
            $this->query()->insert($data + [
                'id' => $thread['id'], 'directory' => $this->directory, 'owner' => $this->owner,
                'readers' => $thread['readers'] ? json_encode($thread['readers'], JSON_THROW_ON_ERROR) : null,
            ]);
        }

        // Reopening history must never repeat an edit.
        $result = $this->present($thread, $sources, $revision);
        $editable = [];

        foreach ($edits as $change) {
            $key = $change['choice'];

            if ($sources[$origin]->choices[$key]['editable'] ?? false) {
                $editable[] = $key;
            }
        }

        return $editable !== [] ? $result + ['edits' => $editable] : $result;
    }

    /** @param ViewRequest $request */
    private function available(AgentSource $source, array $request): bool
    {
        $view = $source->views[$request['name']] ?? null;

        return $view && $view->isResult() === $request['result'] && $view->accepts($request['inputs']);
    }

    /**
     * @param  Thread  $thread
     * @param  array<string, AgentSource>  $sources
     * @return array<string, mixed>
     */
    private function present(array $thread, array $sources, int $revision): array
    {
        $attached = [];

        foreach ($sources as $source) {
            foreach ($source->choices as $key => $choice) {
                if (in_array($key, $thread['choices'], true) && ($choice['kind'] !== 'draft' || $this->current?->key === $source->key)) {
                    $attached[] = $choice + ['title' => $source->title];
                }
            }
        }

        $readOnly = $thread['owner'] !== $this->owner;
        $participants = $sources[$thread['origin']]->participants;
        $messages = $thread['messages'];

        foreach ($messages as $index => $message) {
            if ($readOnly) {
                $messages[$index] = ['answer' => $message['answer'], 'coverage' => []];
            } elseif (isset($message['views'])) {
                $messages[$index]['views'] = array_map(fn (array $view): ?array => $this->available($sources[$thread['origin']], $view)
                    ? ['name' => $view['name'], 'inputs' => (object) $view['inputs'], 'result' => $view['result']]
                    : null, $message['views']);
            }
        }

        return [
            'id' => $thread['id'], 'revision' => $revision, 'origin' => $thread['origin'],
            'title' => $sources[$thread['origin']]->title, 'attached' => $attached,
            'messages' => $messages,
            ...($thread['readers'] ? ['audience' => array_values(array_map(Audience::displayName(...), array_diff_key($participants, [$this->owner => true]))), 'readOnly' => $readOnly] : []),
        ];
    }
}
