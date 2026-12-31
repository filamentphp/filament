<?php

namespace Filament\Agents;

use Closure;
use Filament\Actions\Action;
use Filament\Actor;
use Filament\Collaboration\Audience;
use Filament\Context;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Localization;
use Filament\Panel;
use Filament\Schemas\Components\InboxItem;
use Filament\Schemas\Components\Modal;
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
                [$person, $action, $input, $available, $decision] = $task->onPage($context, $user, static fn (AgentSource $source): array => [
                    $task->readers ? ($source->taskParticipants[$assignee] ?? null) : $user,
                    $task->confirmation ? TaskAction::label($source->audience->context, $source->page, $task->confirmation['action']) : null,
                    $task->confirmation ? TaskAction::input($source->audience->context, $source->page, $task->confirmation) : [],
                    $task->confirmation && in_array($task->confirmation['action'], $source->taskActions ?? [], true),
                    $task->status === 'review' && $task->confirmation && $task->approval !== null
                        // A round the requester can no longer read, or one that was replaced, still lets them resume the task.
                        ? rescue(static fn (): string => TaskAction::review($source->page, $task->confirmation['action'], $task->approval), null, report: false)
                        : null,
                ]) ?? [null, null, [], false, null];

                // The reviewer sees the approval in their own inbox, so the requester only needs the item once it has a decision.
                if (! $person || $decision === 'pending') {
                    continue;
                }

                $title = $task->confirmation === null ? ($task->questions[array_key_last($task->questions)]['question'] ?? abort(409)) : Localization::get(
                    $task->status === 'review' ? 'filament-panels::agent.task.inbox.review' : 'filament-panels::agent.task.inbox.confirmation',
                    ['action' => $action, 'target' => $task->confirmation['target']],
                );
                $respond = static function (string $method, mixed $answer = null) use ($task, $context, $user): void {
                    $task->respond($context, $user, $method, ['revision' => $task->revision, 'answer' => $answer]);
                };
                $actions = [];

                if ($task->status === 'waiting' && $viewer === $assignee) {
                    $actions[] = Action::make('answer')
                        ->label(Localization::get('filament-panels::agent.task.inbox.answer'))
                        ->modal(Modal::make()
                            ->heading($title)
                            ->submitActionLabel(Localization::get('filament-panels::agent.task.send_answer')))
                        ->schema([
                            Textarea::make('answer')
                                ->label(Localization::get('filament-panels::agent.task.answer'))
                                ->required()
                                ->maxLength(8000),
                        ])
                        ->action(static fn (array $data) => $respond('answer', $data['answer']))
                        ->successRedirectUrl(url()->current());
                } elseif ($task->confirmation !== null && $viewer === $task->owner) {
                    $entries = array_map(static fn (int $index, array $field): TextEntry => TextEntry::make("input{$index}")->label($field['label'])->state($field['value']), array_keys($input), $input);
                    $heading = Localization::get(
                        $task->status === 'review' ? 'filament-panels::agent.task.review_action' : 'filament-panels::agent.task.confirm_action',
                        ['action' => $action, 'target' => $task->confirmation['target']],
                    );

                    $methods = match (true) {
                        $task->status === 'review' => ['resume' => ['resume', 'primary']],
                        $available => ['confirm' => ['confirm', 'primary'], 'decline' => ['decline', 'gray']],
                        default => ['decline' => ['decline', 'gray']],
                    };

                    foreach ($methods as $method => [$key, $color]) {
                        $actions[] = Action::make($method)
                            ->label(Localization::get("filament-panels::agent.task.{$key}"))
                            ->color($color)
                            ->modal(Modal::make()
                                ->heading($heading)
                                ->description(match (true) {
                                    $decision !== null => Localization::get('filament-actions::approval.status.' . ($decision === 'changesRequested' ? 'changes_requested' : $decision)),
                                    $available => null,
                                    default => Localization::get('filament-panels::agent.task.unavailable'),
                                })
                                ->submitActionLabel(Localization::get("filament-panels::agent.task.{$key}")))
                            ->schema($entries ?: null)
                            ->requiresConfirmation()
                            ->action(static fn () => $respond($method))
                            ->successRedirectUrl(url()->current());
                    }
                }

                // The revision identifies the question or confirmation the user saw, so an item that changed since is refused.
                yield InboxItem::make("agent-task-{$task->id}-{$task->revision}")
                    ->title($title)
                    ->assignedTo(Actor::user($person)->name, Audience::displayName($person), mine: $viewer === $assignee)
                    ->actions([
                        ...$actions,
                        Action::make('open')
                            ->label(Localization::get('filament-panels::agent.task.inbox.open'))
                            ->color('gray')
                            ->url('#filament-agent-task=' . $task->id),
                    ]);
            }
        };
    }
}
