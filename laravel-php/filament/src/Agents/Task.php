<?php

namespace Filament\Agents;

use Closure;
use Filament\Collaboration\Audience;
use Filament\Collaboration\MessageStore;
use Filament\Context;
use Filament\Http\QueuedPage;
use Filament\Page;
use Filament\Schemas\ComponentOrigin;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

/**
 * @internal
 *
 * @phpstan-import-type Stored from Conversations
 *
 * @phpstan-type Call array{id: string, tool: string, arguments: array<string, mixed>}
 * @phpstan-type Confirmation array{action: string, target: string, input: array<string, mixed>, ...}
 */
class Task
{
    /**
     * @param  array<string, mixed>  $identity
     * @param  array{route: string, page: string, record: ?string, query: array<array-key, mixed>}  $location
     * @param  list<string>  $readers
     * @param  list<string>  $choices
     * @param  list<string>  $actions
     * @param  list<array{question: string, answer?: string, answeredBy?: string}>  $questions
     * @param  list<array{action: string, requestId: string, hasResult?: bool}>  $operations
     * @param  list<Call>  $pending
     * @param  array<string, array{question: string, answer: string}>  $answers
     * @param  array<string, array{arguments: array<string, mixed>, outcome: string}>  $results
     * @param  Confirmation|null  $confirmation
     */
    public function __construct(
        public string $id,
        public string $directory,
        public string $origin,
        public array $location,
        public array $identity,
        public string $owner,
        public array $readers,
        public string $request,
        public array $choices,
        public array $actions,
        public int $revision = 1,
        public int $run = 1,
        public string $status = 'queued',
        public ?string $sdk = null,
        public array $questions = [],
        public array $operations = [],
        public array $pending = [],
        public array $answers = [],
        public array $results = [],
        public ?string $assignee = null,
        public ?array $confirmation = null,
        public ?string $approval = null,
        public ?string $decision = null,
        public ?string $snapshot = null,
        public ?string $result = null,
    ) {}

    /** @param array<string, mixed> $arguments */
    public static function delegate(Context $context, AgentSource $source, string $owner, array $arguments): self
    {
        /** @var array{question: string, choices?: list<string>, actions?: list<string>} $input */
        $input = Validator::make($arguments, [
            'question' => ['required', 'string', 'max:8000'],
            'choices' => ['array', 'list', 'max:50'],
            'choices.*' => ['string', 'distinct:strict'],
            'actions' => ['array', 'list', 'max:50'],
            'actions.*' => ['string', 'distinct:strict'],
            'id' => ['missing'], 'draft' => ['missing'], 'tables' => ['missing'],
        ])->validate();
        $choices = $input['choices'] ?? [];
        $actions = $input['actions'] ?? [];
        $readers = isset($arguments['audience']) ? array_keys($source->taskParticipants) : [];
        abort_if($readers && ($choices || $actions), 422);
        abort_if(array_diff($actions, $source->taskActions ?? []) !== [], 422);

        foreach ($choices as $key) {
            $choice = $source->choices[$key] ?? abort(422);
            // Tasks run without anyone to confirm a change, so tools that save records stay with conversations.
            abort_if(in_array($choice['kind'], ['draft', 'table'], true) || ($choice['changes'] ?? false), 422);
        }

        $task = new self(
            (string) Str::uuid7(),
            MessageStore::directory($context),
            $source->key,
            $source->location,
            QueuedPage::capture($context),
            $owner,
            $readers,
            $input['question'],
            $choices,
            $actions,
        );
        self::query($task->id, $task->directory, $owner)->insert($task->data() + [
            'id' => $task->id, 'directory' => $task->directory, 'owner' => $owner,
            'readers' => $readers !== [] ? json_encode($readers, JSON_THROW_ON_ERROR) : null,
        ]);

        return $task->dispatch();
    }

    /** @param Stored $row */
    public static function fromRow(object $row): self
    {
        /** @var array{task?: array<string, mixed>} $data */
        $data = json_decode($row->context, true, flags: JSON_THROW_ON_ERROR);

        $task = $data['task'] ?? abort(404);
        abort_unless(($task['id'] ?? null) === $row->id && ($task['revision'] ?? null) === $row->revision, 409);

        return app(self::class, $task);
    }

    private static function query(string $id, string $directory, string $owner): Builder
    {
        // @phpstan-ignore filament.directQuery (Task identity comes from the scoped conversation directory or the encrypted worker job.)
        return DB::table('filament_agent_conversations')->where(['id' => $id, 'directory' => $directory, 'owner' => $owner])->useWritePdo();
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        return ['context' => json_encode(['task' => $this], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 'revision' => $this->revision, 'updated_at' => now()];
    }

    public static function find(string $id, string $directory, string $owner): self
    {
        /** @var Stored $row */
        $row = self::query($id, $directory, $owner)->first() ?? abort(404);

        return self::fromRow($row);
    }

    public function save(string $status): bool
    {
        $previous = $this->revision++;
        $this->status = $status;

        if ($status === 'queued') {
            $this->run = $this->revision;
        }

        return self::query($this->id, $this->directory, $this->owner)->where('revision', $previous)->update($this->data()) === 1;
    }

    private function dispatch(): self
    {
        try {
            Bus::dispatch(new RunTask($this->id, $this->directory, $this->owner, $this->run)->afterCommit());
        } catch (Throwable $exception) {
            report($exception);
            $this->save('failed');
        }

        return self::find($this->id, $this->directory, $this->owner);
    }

    /**
     * @template T
     *
     * @param  Closure(AgentSource, array<int, string>): T  $run
     * @return T|null
     */
    public function onPage(Context $context, Authenticatable $user, Closure $run, bool $write = false): mixed
    {
        $viewer = hash('sha256', Audience::identity($user));

        if ($this->directory !== MessageStore::directory($context) || ($viewer !== $this->owner && ! in_array($viewer, $this->readers, true))) {
            return null;
        }

        return ComponentOrigin::resolvePage($context, $this->location, function (Context $context, Page $page) use ($run, $viewer, $user) {
            $source = AgentSource::resolve($context, $page, task: true);

            if (! $source || $source->key !== $this->origin || $source->taskActions === null || array_diff($this->choices, array_keys($source->choices))) {
                return null;
            }

            if ($this->readers && $this->readers !== array_keys($source->taskParticipants)) {
                return null;
            }

            $owner = $viewer === $this->owner ? $user : ($source->taskParticipants[$this->owner] ?? null);

            if (! $owner || ($this->sdk !== null && ! Conversations::owns($this->sdk, $owner))) {
                return null;
            }

            // A follow-up question or the SDK history can quote an earlier action result.
            $outcomes = [];

            foreach ($this->operations as $index => $operation) {
                if ($operation['hasResult'] ?? false) {
                    $outcome = rescue(static fn (): string => TaskAction::outcome($source->page, $operation['action'], $operation['requestId']), report: false);

                    if ($outcome === null) {
                        return null;
                    }
                    $outcomes[$index] = $outcome;
                }
            }

            return $run($source, $outcomes);
        }, write: $write);
    }

    /** @return array<string, mixed>|null */
    public function summary(Context $context, Authenticatable $user): ?array
    {
        return $this->onPage($context, $user, fn (AgentSource $source): array => [
            'title' => $source->title, 'shared' => (bool) $this->readers,
            'preview' => Str::limit($this->request, 100), 'taskStatus' => $this->status,
        ]);
    }

    /** @return array<string, mixed>|null */
    public function open(Context $context, Authenticatable $user): ?array
    {
        return $this->onPage($context, $user, function (AgentSource $source, array $outcomes) use ($user): array {
            $viewer = hash('sha256', Audience::identity($user));
            $participants = $this->readers ? $source->taskParticipants : [$this->owner => $user];
            $names = array_map(Audience::displayName(...), $participants);
            $operations = [];

            foreach ($this->operations as $index => $operation) {
                $operations[] = [
                    'action' => TaskAction::label($source->audience->context, $source->page, $operation['action']),
                    'outcome' => $outcomes[$index] ?? rescue(static fn (): string => TaskAction::outcome($source->page, $operation['action'], $operation['requestId']), 'unavailable', report: false),
                ];
            }

            $task = [
                'request' => $this->request, 'requester' => $names[$this->owner], 'status' => $this->status,
                'questions' => $this->questions, 'operations' => $operations,
            ];

            if ($this->status === 'waiting' && $this->assignee !== null) {
                $task['assignee'] = $names[$this->assignee];

                if ($this->assignee === $viewer) {
                    $task['canAnswer'] = true;
                }

                if ($this->readers && $viewer === $this->owner) {
                    foreach ($names as $key => $name) {
                        if ($key !== $this->assignee) {
                            $task['assignees'][] = ['key' => $key, 'name' => $name];
                        }
                    }
                }
            }

            if ($this->confirmation && in_array($this->status, ['confirming', 'review'], true)) {
                $task['confirmation'] = [
                    'action' => TaskAction::label($source->audience->context, $source->page, $this->confirmation['action']),
                    'target' => $this->confirmation['target'],
                    'input' => TaskAction::input($source->audience->context, $source->page, $this->confirmation),
                    'available' => in_array($this->confirmation['action'], $source->taskActions ?? [], true),
                    ...(($this->confirmation['proposal'] ?? false) === true ? ['proposal' => true] : []),
                ];
            }

            if ($this->result !== null) {
                $task['result'] = $this->result;
            }

            return [
                'id' => $this->id, 'revision' => $this->revision, 'origin' => $this->origin, 'title' => $source->title,
                'attached' => [], 'messages' => [], 'task' => $task,
                ...($this->readers ? ['audience' => array_values(array_diff_key($names, [$viewer => true])), 'readOnly' => $viewer !== $this->owner] : []),
            ];
        });
    }

    /** @param array<string, mixed> $arguments */
    public function respond(Context $context, Authenticatable $user, string $method, array $arguments): self
    {
        $viewer = hash('sha256', Audience::identity($user));
        $this->onPage($context, $user, static fn (): bool => true, write: true) ?? abort(404);
        abort_unless(($arguments['revision'] ?? null) === $this->revision, 409);
        abort_unless($viewer === $this->owner || ($method === 'answer' && $viewer === $this->assignee), 403);
        $status = 'queued';

        if ($method === 'cancel') {
            abort_unless(in_array($this->status, ['queued', 'running', 'waiting', 'confirming', 'review'], true), 409);
            $status = $this->status === 'running' ? 'cancelling' : 'stopped';
        } elseif ($method === 'assign') {
            $assignee = $arguments['assignee'] ?? null;

            if ($this->status !== 'waiting' || ! is_string($assignee) || ! in_array($assignee, $this->readers, true)) {
                abort(409);
            }
            $this->assignee = $assignee;
            $status = 'waiting';
        } elseif ($method === 'answer') {
            abort_unless($this->status === 'waiting' && $viewer === $this->assignee, 409);
            $answer = $arguments['answer'] ?? null;

            if (! is_string($answer) || blank($answer) || mb_strlen($answer) > 8000) {
                abort(422);
            }
            $index = count($this->questions) - 1;
            $this->questions[$index] += ['answer' => $answer, 'answeredBy' => Audience::displayName($user)];
            $this->answers[$this->pending[0]['id']] = ['question' => $this->questions[$index]['question'], 'answer' => $answer];
            array_shift($this->pending);
            $this->assignee = null;
        } elseif (in_array($method, ['confirm', 'decline', 'resume'], true)) {
            abort_unless($this->status === ($method === 'resume' ? 'review' : 'confirming'), 409);
            $this->decision = $method;
        } else {
            abort(404);
        }

        abort_unless($this->save($status), 409);

        return $status === 'queued' ? $this->dispatch() : $this;
    }
}
