<?php

namespace Filament\Agents;

use Closure;
use Filament\Actions\Action;
use Filament\Actor;
use Filament\Collaboration\Audience;
use Filament\Context;
use Filament\Localization;
use Filament\Panel;
use Filament\Schemas\Components\InboxItem;
use Illuminate\Contracts\Auth\Authenticatable;

class Tasks
{
    /** @return Closure(Context): iterable<InboxItem> */
    public static function inbox(): Closure
    {
        return static function (Context $context): iterable {
            $request = $context->request;
            $user = $request->user();
            $page = $request->route('filamentPage');

            if (! $user instanceof Authenticatable || ! is_string($page)) {
                return;
            }

            $panel = Panel::fromRequest($request);
            $conversations = $panel->getAgentConversations($context, $panel->getRegisteredPage($page));
            $viewer = hash('sha256', Audience::identity($user));

            foreach ($conversations?->outstandingTasks() ?? [] as $task) {
                $assignee = $task->assignee ?? $task->owner;
                [$person, $action, $pending] = $task->onPage($context, $user, static fn (AgentSource $source): array => [
                    $task->readers ? ($source->taskParticipants[$assignee] ?? null) : $user,
                    $task->confirmation ? TaskAction::label($source->audience->context, $source->page, $task->confirmation['action']) : null,
                    // The reviewer sees the approval in their own inbox, so the requester only needs the item once it has a decision.
                    $task->status === 'review' && $task->confirmation && $task->approval !== null
                        && rescue(static fn (): bool => TaskAction::review($source->page, $task->confirmation['action'], $task->approval) === 'pending', false, report: false),
                ]) ?? [null, null, false];

                if (! $person || $pending) {
                    continue;
                }

                $title = $task->confirmation === null ? ($task->questions[array_key_last($task->questions)]['question'] ?? abort(409)) : Localization::get(
                    $task->status === 'review' ? 'filament-panels::agent.task.inbox.review' : 'filament-panels::agent.task.inbox.confirmation',
                    ['action' => $action, 'target' => $task->confirmation['target']],
                );

                yield InboxItem::make('agent-task-' . $task->id)
                    ->title($title)
                    ->assignedTo(Actor::user($person)->name, Audience::displayName($person), mine: $viewer === $assignee)
                    ->actions([Action::make('open')->label(Localization::get('filament-panels::agent.task.inbox.open'))->url('#filament-agent-task=' . $task->id)]);
            }
        };
    }
}
