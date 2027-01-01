<?php

namespace Filament\Agents;

use Filament\Collaboration\Audience;
use Filament\Context;
use Filament\Http\QueuedPage;
use Filament\Localization;
use Filament\Resources\Pages\Page as ResourcePage;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Step;
use Laravel\Ai\Responses\Data\ToolResult;
use Throwable;

/** @internal */
class RunTask implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    private Task $task;

    public function __construct(
        private readonly string $id,
        private readonly string $directory,
        private readonly string $owner,
        private readonly int $run,
    ) {}

    private function fresh(): Task
    {
        return Task::find($this->id, $this->directory, $this->owner);
    }

    public function handle(): void
    {
        $task = $this->fresh();
        $this->task = $task;

        // A delayed or redelivered job cannot claim a later question.
        if ($task->status !== 'queued' || $task->revision !== $this->run || ! $task->save('running')) {
            return;
        }

        try {
            QueuedPage::run($task->identity, function (Context $context, Authenticatable $user) use ($task): void {
                abort_unless(hash('sha256', Audience::identity($user)) === $task->owner, 404);
                $status = $task->onPage($context, $user, function () use ($context, $task): string {
                    $status = $this->pause($context);

                    // Allow one reconsideration if the record changed during inference.
                    for ($step = 0; $status === null && $step < 2; $step++) {
                        $this->prompt($context, $this->current($context));
                        $status = $task->result !== null ? 'completed' : $this->pause($context);
                    }

                    return $status ?? 'failed';
                }, write: true) ?? abort(404);

                $this->current($context);
                $task->save($status);
            });
        } catch (Throwable $exception) {
            $current = $this->fresh();

            if ($current->status === 'running' && $current->run === $task->run) {
                $current->save('failed');
                report($exception);
            }
        } finally {
            $current = $this->fresh();

            if ($current->status === 'cancelling' && $current->run === $task->run) {
                $current->save('stopped');
            }
        }
    }

    public function failed(?Throwable $exception): void
    {
        $current = $this->fresh();

        if (in_array($current->status, ['queued', 'running', 'cancelling'], true) && $current->run === $this->run) {
            $current->save('failed');
        }
    }

    private function current(Context $context): AgentSource
    {
        abort_unless($this->fresh()->revision === $this->task->revision, 409);
        $user = QueuedPage::refreshRequester($context->request, $this->task->identity);

        return $this->task->onPage($context, $user, static fn (AgentSource $source): AgentSource => $source, write: true) ?? abort(404);
    }

    private function snapshot(AgentSource $source): string
    {
        $record = $this->task->actions ? $source->record : null;

        return hash('sha256', serialize([
            $record?->getRawOriginal(),
            $record && $source->page instanceof ResourcePage ? $source->page->getResource()->getReadIdentifier($record) : null,
            array_intersect_key($source->values, array_flip($this->task->choices)),
        ]));
    }

    private function pause(Context $origin): ?string
    {
        $task = $this->task;

        while ($call = $task->pending[0] ?? null) {
            $source = $this->current($origin);
            $arguments = $call['arguments'];

            if ($call['tool'] === 'askUser') {
                $question = $arguments['question'] ?? null;

                if (! is_string($question) || blank($question) || mb_strlen($question) > 8000 || count($arguments) !== 1) {
                    abort(409);
                }
                $task->questions[] = ['question' => $question];
                $task->assignee = $task->owner;

                return 'waiting';
            }

            $name = $arguments['action'] ?? null;
            $input = $arguments['input'] ?? null;

            if ($call['tool'] !== 'requestAction' || ! is_string($name) || ! in_array($name, $task->actions, true) || ! is_string($input) || count($arguments) !== 2) {
                abort(409);
            }
            $record = $source->record ?? abort(404);
            $context = $source->audience->context;
            $outcome = 'declined';

            try {
                if ($task->decision !== 'decline') {
                    // Resuming a proposal only reports the review. Applying it changes the record, so skip the change check.
                    $proposal = $task->decision === 'resume' && ($task->confirmation['proposal'] ?? false) === true;

                    // A record change can hide or disable the action, so the agent reconsiders.
                    if (! $proposal && (! in_array($name, $source->taskActions ?? [], true) || $task->snapshot !== $this->snapshot($source))) {
                        throw new StaleTaskAction;
                    }

                    if ($task->confirmation === null) {
                        $data = json_decode($input, true, flags: JSON_THROW_ON_ERROR);

                        if (! is_array($data) || ! str_starts_with(ltrim($input), '{')) {
                            abort(409);
                        }
                        $task->confirmation = TaskAction::prepare($context, $source->page, $record, $name, $data);

                        return 'confirming';
                    }

                    $check = function () use ($origin, $name, $task): void {
                        $current = $this->current($origin);
                        throw_if(! in_array($name, $current->taskActions ?? [], true) || $task->snapshot !== $this->snapshot($current), StaleTaskAction::class);
                    };

                    if ($task->decision === 'confirm') {
                        $task->approval = TaskAction::confirm($context, $source->page, $record, $task->confirmation, $source->agent->getAgent(), $check);
                    } else {
                        abort_unless($task->decision === 'resume' && $task->approval !== null, 409);
                    }

                    $review = $task->approval === null ? 'approved' : TaskAction::review($source->page, $name, $task->approval);

                    if ($review === 'pending') {
                        return 'review';
                    }

                    $outcome = $review;

                    if ($review === 'approved') {
                        // Record the request ID only once the attempt can start, so the task never lists work that didn't run.
                        $outcome = TaskAction::run($context, $source->page, $record, $task->confirmation, $task->approval, function () use ($task, $name): string {
                            $requestId = (string) Str::uuid7();
                            $task->operations[] = ['action' => $name, 'requestId' => $requestId];
                            abort_unless($task->save('running'), 409);

                            return $requestId;
                        }, $check);
                        $task->operations[] = [...array_pop($task->operations) ?? abort(409), 'hasResult' => true];
                    }
                }
            } catch (StaleTaskAction) {
                $outcome = Localization::get('filament-panels::agent.task.tools.stale');
            }

            $task->results[$call['id']] = ['arguments' => $arguments, 'outcome' => $outcome];
            $task->confirmation = null;
            $task->decision = null;
            $task->approval = null;
            array_shift($task->pending);
        }

        return null;
    }

    private function prompt(Context $context, AgentSource $source): void
    {
        $task = $this->task;
        $agent = clone app($source->agent->getAgent());

        if (! $agent instanceof Conversational || ! method_exists($agent, 'continueOrStart') || ! method_exists($agent, 'withTools')) {
            abort(409);
        }
        $requester = Context::currentUser() ?? abort(404);
        $agent->continueOrStart($task->sdk, $requester);
        abort_if($task->sdk === null && iterator_count($agent->messages()) > 0, 409);
        $snapshot = $this->snapshot($source);
        $tools = [new AskUser($task->answers, stale: $task->snapshot !== null && $task->snapshot !== $snapshot)];
        $task->snapshot = $snapshot;
        $reads = [];

        foreach ($task->choices as $key) {
            if (isset($source->tools[$key])) {
                // The tool behind a choice can change after delegation, and a task never saves records.
                abort_if($source->choices[$key]['changes'] ?? false, 409);
                $tools[$key] = $source->tools[$key];

                continue;
            }

            $choice = $source->choices[$key];
            $item = (count($reads) + 1) . ':original:' . $choice['kind'];

            if ($choice['kind'] !== 'selection') {
                $item .= ':' . $choice['field'];
            }
            $reads[$item] = fn (): mixed => $this->current($context)->values[$key];
        }

        if ($reads) {
            $tools[] = new ReadContext($reads);
        }

        if ($task->actions && $source->page instanceof ResourcePage) {
            $inputs = [];

            foreach (array_intersect($task->actions, $source->taskActions ?? []) as $name) {
                $inputs[$name] = $source->page->getResource()->getAction($name)->getInputJsonSchema();
            }

            // The SDK needs the tool to collect a pending outcome even if the action disabled itself.
            if ($inputs || $task->results) {
                $tools[] = new RequestAction($inputs, $task->results);
            }
        }

        $agent->withTools(array_values($tools));
        $prompt = $task->sdk === null ? $task->request : Decisions::from(array_fill_keys(array_keys($task->answers + $task->results), true));
        $response = Conversations::prompt($agent, $prompt, function (Tool $tool) use ($tools, $context, $requester): void {
            $current = $this->current($context);
            $key = array_search($tool, $tools, true);
            abort_if($key === false, 409);

            if (is_string($key)) {
                abort_unless(isset($current->tools[$key]) && $tool::class === $current->tools[$key]::class, 409);

                // The SDK invokes the original tool, whose constructor may have captured the requester's role.
                $fresh = Context::currentUser() ?? abort(404);
                abort_unless($requester instanceof Model && $fresh instanceof Model
                    ? $requester->getRawOriginal() === $fresh->getRawOriginal()
                    : $requester == $fresh, 403);
            }
        });

        $id = $response->conversationId ?? abort(409);
        abort_if($task->sdk !== null && $task->sdk !== $id, 409);
        $task->sdk = $id;
        $task->answers = [];
        $task->results = [];
        abort_if($response->steps->contains(static fn (Step $step): bool => $step->providerToolCalls !== []) ||
            $response->toolResults->contains(static fn (ToolResult $result): bool => ! $result->successful()), 409);

        foreach ($response->pendingApprovals as $pending) {
            abort_unless(in_array($pending->tool, ['askUser', 'requestAction'], true), 409);
            abort_if(blank($pending->id) || $pending->id === '*' || in_array($pending->id, array_column($task->pending, 'id'), true), 409);
            $task->pending[] = ['id' => $pending->id, 'tool' => $pending->tool, 'arguments' => $pending->arguments];
        }

        if (! $task->pending) {
            abort_unless($response->steps->last()?->finishReason === FinishReason::Stop && filled($response->text), 409);
            $task->result = $response->text;
        }
    }
}
