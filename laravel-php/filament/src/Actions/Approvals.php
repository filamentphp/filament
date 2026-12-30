<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Localization;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\Resources\Resource;
use Filament\Schemas\Components\InboxItem;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Contracts\ProvidesSurfaces;
use Filament\Schemas\Contracts\TimelineSource;
use Filament\Schemas\Method;
use Filament\Schemas\TimelinePage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use stdClass;

/**
 * Shows a record's approval requests in a timeline, where reviewers decide them and requesters run them.
 *
 * @phpstan-import-type Round from ApprovalRounds
 * @phpstan-import-type Snapshot from ApprovalRounds
 */
class Approvals implements ProvidesSurfaces, TimelineSource
{
    protected const int PAGE_SIZE = 20;

    /** @param resource | class-string<resource> | string $resource */
    public function __construct(
        protected Resource | string $resource,
    ) {}

    /** @param resource | class-string<resource> | string $resource */
    public static function forRecord(Resource | string $resource): static
    {
        return app(static::class, ['resource' => $resource]);
    }

    /**
     * Lists the pending requests for the resource's actions that the current user may decide or view.
     *
     * @param  resource | class-string<resource> | string  $resource
     * @return Closure(Context): iterable<InboxItem>
     */
    public static function inbox(Resource | string $resource): Closure
    {
        return static fn (Context $context): iterable => app(static::class, ['resource' => $resource])->inboxItems($context);
    }

    /** @return list<InboxItem> */
    protected function inboxItems(Context $context): array
    {
        $resource = $this->resource instanceof Resource ? $this->resource : Panel::fromRequest($context->request)->getResource($this->resource);

        if (! Context::currentUser() || ! $resource->canViewAny()) {
            return [];
        }

        $rows = [];

        foreach ($this->actions($resource) as $action) {
            $approval = $action->getApproval();

            // A child resource's requests belong to a parent record, which only its own pages identify.
            if ($approval === null || $action->getParentRelationship() !== null) {
                continue;
            }

            foreach ($approval->rounds()->pending() as $row) {
                $review = $approval->review($row);

                if ($review !== null) {
                    $rows[] = [$action, $approval, $row, ...$review];
                }
            }
        }

        usort($rows, static fn (array $left, array $right): int => [$right[2]->requested_at, $right[2]->id] <=> [$left[2]->requested_at, $left[2]->id]);

        return array_map(fn (array $row): InboxItem => $this->inboxItem($context, $resource, ...$row), $rows);
    }

    /**
     * @param  Round&stdClass  $row
     * @param  list<array{?string, ?Model}>  $records
     */
    protected function inboxItem(Context $context, Resource $resource, Action $action, Approval $approval, stdClass $row, array $records, bool $canDecide): InboxItem
    {
        $rounds = $approval->rounds();
        $snapshot = $rounds->snapshot($row);
        $label = $action->getApprovalLabel($context);
        $record = $snapshot['targets'] === null ? $records[0][1] : null;
        $title = match (true) {
            $snapshot['targets'] !== null => Localization::get('filament-actions::approval.inbox.title_selection', ['action' => $label]),
            $record !== null => Localization::get('filament-actions::approval.inbox.title', ['action' => $label, 'target' => $resource->getRecordTitle($record)]),
            default => Localization::get('filament-actions::approval.inbox.title_without_record', ['action' => $label]),
        };
        // Name what's being decided, as the record's timeline does.
        $description = Localization::get(ApprovalRounds::isAgentRequest($row) ? 'filament-actions::approval.decision_description_agent' : 'filament-actions::approval.decision_description', [
            'action' => $label,
            'requester' => $rounds->participantName($row->requester) ?? Localization::get('filament-actions::approval.former_user'),
        ]);
        $entries = match (true) {
            $snapshot['targets'] !== null => [TextEntry::make('requestRecords')
                ->label($resource->getTitleCasePluralModelLabel())
                ->state(array_map(static fn (Model $selected): string => $resource->getRecordTitle($selected), array_filter(array_column($records, 1))))
                ->bulleted()],
            $record !== null => [TextEntry::make('requestRecords')->label($resource->getTitleCaseModelLabel())->state($resource->getRecordTitle($record))],
            default => [],
        };

        // Show values as the record's timeline does. Keep the exact JSON for numbers and structures so large integers aren't rounded in the browser.
        $format = static fn (mixed $value): string => match (true) {
            $value === null => Localization::get('filament-schemas::components.timeline.values.not_set'),
            $value === '' => Localization::get('filament-schemas::components.timeline.values.blank'),
            is_bool($value) => Localization::get('filament-infolists::components.entries.icon.' . ($value ? 'true' : 'false')),
            is_string($value) => $value,
            default => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
        };

        foreach ($approval->visibleInput($snapshot, $records) as $name => $value) {
            $entries[] = TextEntry::make((string) $name)
                ->label($action->getApprovalInputLabel($context, (string) $name) ?? Str::headline((string) $name))
                ->state(array_key_exists($name, $snapshot['original'] ?? [])
                    // Isolate each value so the arrow follows the page's direction, as the timeline's `<bdi>` does.
                    ? Localization::get('filament-actions::approval.inbox.change', ['original' => "\u{2068}{$format($snapshot['original'][$name])}\u{2069}", 'value' => "\u{2068}{$format($value)}\u{2069}"])
                    : $format($value));
        }

        $actions = [];

        if ($canDecide) {
            $decisions = ['approve' => ['approve', 'success'], 'requestChanges' => ['request_changes', 'gray'], 'reject' => ['reject', 'danger']];

            // A reviewer-applied edit needs the comparison form in the record's timeline to approve it.
            if ($approval->isAppliedByReviewer()) {
                unset($decisions['approve']);
            }

            foreach ($decisions as $decision => [$key, $color]) {
                $actions[] = Action::make($decision)
                    ->label(Localization::get("filament-actions::approval.actions.{$key}.label"))
                    ->color($color)
                    ->modal(Modal::make()
                        ->heading(Localization::get("filament-actions::approval.actions.{$key}.modal.heading"))
                        ->description($description)
                        ->submitActionLabel(Localization::get("filament-actions::approval.actions.{$key}.label")))
                    ->schema([
                        ...$entries,
                        Textarea::make('explanation')
                            ->label(Localization::get('filament-actions::approval.explanation.label'))
                            ->maxLength(2000),
                    ])
                    ->action(static function (array $data) use ($approval, $row, $decision): void {
                        $approval->find($row->id)->{$decision}(self::explanation($data));
                    })
                    ->successRedirectUrl(url()->current());
            }
        }

        foreach (['view', 'edit'] as $page) {
            if ($record !== null && $resource->hasPage($page) && $resource->canAccessRecordPage($page, $record)) {
                $actions[] = Action::make('open')
                    ->label(Localization::get('filament-actions::approval.inbox.open'))
                    ->color('gray')
                    ->url($resource->getUrl($page, ['record' => $record], isAbsolute: false));

                break;
            }
        }

        return InboxItem::make('approval-' . $row->id)
            ->title($title)
            ->assignedToGroup('reviewers', Localization::get('filament-actions::approval.inbox.reviewers'), mine: $canDecide)
            ->actions($actions);
    }

    public function getKey(): string
    {
        return 'approvals';
    }

    public function getType(): string
    {
        return 'approvals';
    }

    public function getMethods(): array
    {
        return [
            'decide' => Method::write(fn (Context $context, array $arguments): null => $this->decide($context, $arguments)),
            'run' => Method::write(fn (Context $context, array $arguments): ?string => $this->run($context, $arguments)),
        ];
    }

    public function getSurfaces(): array
    {
        return [
            'applyApproval' => Modal::make()
                ->heading(static fn (): string => Localization::get('filament-actions::approval.modal.heading'))
                ->submitActionLabel(static fn (): string => Localization::get('filament-actions::approval.modal.actions.apply.label'))
                ->lazy()
                ->applyUsing('approval', static fn (): null => null)
                ->schema(fn (Context $context, array $arguments): array => [$this->reviewForm($context, $arguments)]),
        ];
    }

    /** @param array<array-key, mixed> $arguments */
    private function reviewForm(Context $context, array $arguments): Form
    {
        [$action, $request, , $record] = $this->find($context, $arguments);
        $approval = $action->getApproval() ?? abort(404);
        abort_unless($approval->isAppliedByReviewer(), 404);
        $rounds = $approval->rounds();
        $row = $rounds->get($request->id);
        $snapshot = $this->snapshot($row);
        abort_if($rounds->isRequester($row) || ! $approval->canDecide($snapshot, $record) || ! $action->canRunFromTimeline($context), 403);
        abort_if($row->decision !== null || $row->superseded_at !== null, 409);
        $form = $approval->editForm($record, $request->id);
        $current = $approval->values($record);
        $changes = array_intersect_key($snapshot['input'], $current);
        abort_if(count($changes) !== count($snapshot['input']), 409);
        $explanation = static::explanation($arguments);

        // Compare changed fields against the requester's baseline. Preserve later edits to the others.
        return $form->openFrom(array_replace($current, array_intersect_key($snapshot['original'] ?? [], $changes)), array_replace($current, $changes))
            ->submitUsing(static function (Model $subject, array $data) use ($action, $request, $explanation): void {
                try {
                    $action->applyReviewedChanges($request->id, $subject, $data, $explanation);
                } catch (ActionFailed | ActionInterrupted $exception) {
                    self::notifyInterruption($exception);

                    return;
                }

                Notification::make()->title(Localization::get('filament-actions::approval.notifications.applied.title'))->success()->send();
            });
    }

    public function getPage(Context $context, ?string $cursor, ?string $focus): ?TimelinePage
    {
        $subject = $this->subject($context);

        if ($subject === null) {
            return null;
        }

        [$resource, $record, $key, $target] = $subject;
        $before = $cursor === null ? null : $this->decodeCursor($cursor);
        $rows = [];

        foreach ($this->actions($resource) as $action) {
            $approval = $action->getApproval();

            if ($approval === null || ! $approval->targetsRecord($record)) {
                continue;
            }

            $rounds = $approval->rounds();
            $found = $focus === null
                ? $this->visibleRounds($approval, $target, $before, $record)
                : array_filter([rescue(static fn (): stdClass => $rounds->get($focus), report: false)], fn (?stdClass $row): bool => $row?->target === $target && $this->isVisible($approval, $row, $record));

            foreach ($found as $row) {
                $rows[] = [$action, $row];
            }
        }

        usort($rows, static fn (array $left, array $right): int => [$right[1]->requested_at, $right[1]->id] <=> [$left[1]->requested_at, $left[1]->id]);
        $more = $focus === null && count($rows) > static::PAGE_SIZE;
        $rows = array_slice($rows, 0, static::PAGE_SIZE);
        $entries = [];

        foreach ($rows as [$action, $row]) {
            $entry = $this->entry($context, $action, $row, $record);

            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        $last = $rows === [] ? null : end($rows)[1];

        return new TimelinePage(
            $entries,
            $more && $last !== null ? base64_encode(json_encode([$last->requested_at, $last->id], JSON_THROW_ON_ERROR)) : null,
            ['scope' => hash('sha256', json_encode([$context->getTenantIdentity(), $resource->getSlug(), $target, Context::currentUser()?->getAuthIdentifier()], JSON_THROW_ON_ERROR))],
        );
    }

    /**
     * Reads past rounds the viewer can't see, so the page and its cursor only contain visible ones.
     *
     * @param  array{string, string} | null  $before
     * @return list<Round&stdClass>
     */
    protected function visibleRounds(Approval $approval, string $target, ?array $before, Model $record): array
    {
        $visible = [];

        do {
            $batch = $approval->rounds()->forTarget($target, static::PAGE_SIZE + 1, $before);

            foreach ($batch as $row) {
                if ($this->isVisible($approval, $row, $record)) {
                    $visible[] = $row;
                }
            }

            $last = end($batch);
            $before = $last === false ? null : [$last->requested_at, $last->id];
        } while (count($batch) > static::PAGE_SIZE && count($visible) <= static::PAGE_SIZE);

        return array_slice($visible, 0, static::PAGE_SIZE + 1);
    }

    /** @param Round&stdClass $row */
    protected function isVisible(Approval $approval, stdClass $row, Model $record): bool
    {
        $snapshot = $this->snapshot($row);

        $rounds = $approval->rounds();

        return ($rounds->isOrigin($row) && $rounds->isRequester($row)) || $approval->canDecide($snapshot, $record) || $approval->canView($record, $snapshot['target'], $snapshot['input']);
    }

    /**
     * @param  Round&stdClass  $row
     * @return Snapshot
     */
    protected function snapshot(stdClass $row): array
    {
        /** @var Snapshot */
        return json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param  Round&stdClass  $row
     * @return array{id: string, occurredAt: string, data: array<string, mixed>} | null
     */
    protected function entry(Context $context, Action $action, stdClass $row, Model $record): ?array
    {
        $approval = $action->getApproval();

        if ($approval === null) {
            return null;
        }
        $rounds = $approval->rounds();
        $isRequester = $rounds->isRequester($row);
        $snapshot = $this->snapshot($row);

        $status = $row->decision ?? 'pending';
        $superseded = $row->superseded_at !== null;
        $canDecide = $status === 'pending' && ! $superseded && ! $isRequester && $approval->canDecide($snapshot, $record);
        $input = [];
        $fields = [];
        $edit = $approval->isAppliedByReviewer();
        $current = $edit ? $approval->values($record) : [];

        foreach ($approval->visibleInput($snapshot, [[$snapshot['target'], $record]]) as $name => $value) {
            $label = $action->getApprovalInputLabel($context, (string) $name) ?? Str::headline((string) $name);

            if ($edit) {
                $fields[] = [
                    'name' => $name,
                    'label' => $label,
                    'original' => $snapshot['original'][$name] ?? null,
                    'current' => $current[$name] ?? null,
                    'suggested' => $value,
                    ...(array_key_exists($name, $snapshot['reviewed'] ?? []) ? ['reviewed' => $snapshot['reviewed'][$name]] : []),
                ];

                continue;
            }
            $input[] = ['name' => (string) $name, 'label' => $label, 'value' => $value];
        }

        $canRun = ! $edit && $status === 'approved' && ! $superseded && $row->outcome === null && $isRequester && $rounds->isOrigin($row)
            && $action->canRunFromTimeline($context) && $this->canRun($approval, $record, $snapshot);
        $label = $action->getApprovalLabel($context);

        return [
            'id' => $row->id,
            'occurredAt' => $this->timestamp($row->requested_at),
            'data' => [
                'action' => $label,
                'requester' => $rounds->participantName($row->requester),
                ...(ApprovalRounds::isAgentRequest($row) ? ['agent' => true] : []),
                'status' => $status,
                'superseded' => $superseded,
                'input' => $input,
                'reviewer' => $rounds->participantName($row->reviewer),
                'decidedAt' => $row->decided_at === null ? null : $this->timestamp($row->decided_at),
                'explanation' => $row->explanation,
                'outcome' => $row->outcome,
                'canDecide' => $canDecide,
                ...($edit ? [
                    'fields' => $fields,
                    'hiddenFields' => count($snapshot['input']) - count($fields),
                    'canApply' => $canDecide && $approval->canReadFields($record) && count($snapshot['input']) === count($fields) && $action->canRunFromTimeline($context),
                ] : []),
                'canRun' => $canRun,
                ...($canRun ? ['confirmation' => $action->getApprovalConfirmation($context, $label)] : []),
            ],
        ];
    }

    /** @param Snapshot $snapshot */
    protected function canRun(Approval $approval, Model $record, array $snapshot): bool
    {
        return $approval->canRequest($record, $snapshot['target'], $snapshot['input']);
    }

    /**
     * @internal
     *
     * @param  array<array-key, mixed>  $arguments
     */
    public static function explanation(array $arguments): ?string
    {
        $explanation = $arguments['explanation'] ?? null;

        if ($explanation !== null && ! is_string($explanation)) {
            abort(422);
        }

        $explanation = trim($explanation ?? '');
        abort_if(mb_strlen($explanation) > 2000, 422);

        return $explanation === '' ? null : $explanation;
    }

    /** @param array<array-key, mixed> $arguments */
    protected function decide(Context $context, array $arguments): null
    {
        $decision = $arguments['decision'] ?? null;

        if (! in_array($decision, ['approve', 'reject', 'requestChanges'], true)) {
            abort(422);
        }

        [, $request] = $this->find($context, $arguments);
        $request->{$decision}(static::explanation($arguments));

        return null;
    }

    /** @param array<array-key, mixed> $arguments */
    protected function run(Context $context, array $arguments): ?string
    {
        [$action, $request, $key] = $this->find($context, $arguments);
        abort_unless($action->canRunFromTimeline($context), 403);
        $snapshot = $action->getApproval()?->rounds()->snapshot($request->id) ?? abort(404);

        try {
            $action->run($key, $snapshot['input'], $snapshot['readIdentifier'], approval: $request);
        } catch (ActionFailed | ActionInterrupted $exception) {
            self::notifyInterruption($exception);

            return null;
        }

        return $action->approvedRunFeedback($context);
    }

    private static function notifyInterruption(ActionFailed | ActionInterrupted $exception): void
    {
        $notification = Notification::make()->title($exception->getMessage() ?: Localization::get('filament-actions::action.errors.failure'));

        if ($exception instanceof ActionInterrupted && $exception->outcome !== 'failure') {
            $notification->warning()->send();
        } else {
            $notification->danger()->send();
        }
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array{Action, ApprovalRequest, string, Model}
     */
    protected function find(Context $context, array $arguments): array
    {
        $id = $arguments['id'] ?? null;

        if (! is_string($id) || ! Str::isUuid($id)) {
            abort(422);
        }

        [$resource, $record, $key, $target] = $this->subject($context) ?? abort(404);

        foreach ($this->actions($resource) as $action) {
            $approval = $action->getApproval();

            if ($approval === null || ! $approval->targetsRecord($record)) {
                continue;
            }

            $row = rescue(static fn (): stdClass => $approval->rounds()->get($id), report: false);

            if ($row?->target === $target) {
                return [$action, $approval->find($id), $key, $record];
            }
        }

        abort(404);
    }

    /** @return array{resource, Model, string, string} | null */
    protected function subject(Context $context): ?array
    {
        $resource = $this->resource instanceof Resource ? $this->resource : Panel::fromRequest($context->request)->getResource($this->resource);
        $record = $context->getSubject();
        $model = $resource->getModel();

        if (! $record instanceof $model || ! $record->exists || ! Context::currentUser() || ! $resource->canViewAny()) {
            return null;
        }

        $key = $record->getKey();

        if (! is_int($key) && ! is_string($key)) {
            return null;
        }

        $trashed = Resource::isRecordTrashed($record);

        if ($trashed && ! array_any($this->actions($resource), static fn (Action $action): bool => $action->getApproval()?->targetsRecord($record) ?? false)) {
            return null;
        }

        // The page may have loaded its subject outside the resource's query, so reload it through the scoped query once.
        $scoped = rescue(static fn (): Model => $resource->resolveActionRecord($key, $trashed ? $resource->scopedQuery(withTrashed: true) : null), report: false);

        if (! $scoped instanceof Model || ! $scoped->is($record) || $trashed !== Resource::isRecordTrashed($scoped) || ! $resource->canView($scoped)) {
            return null;
        }

        return [$resource, $scoped, (string) $key, ApprovalRounds::target($scoped, $resource)];
    }

    /** @return list<Action> */
    protected function actions(Resource $resource): array
    {
        $actions = [];

        foreach ($resource->getRegisteredActionNames() as $name) {
            $action = $resource->getAction($name);

            if ($action->getApproval() !== null) {
                $actions[] = $action;
            }
        }

        return $actions;
    }

    /** @return array{string, string} */
    protected function decodeCursor(string $cursor): array
    {
        $decoded = json_decode(base64_decode($cursor, true) ?: '', true);

        if (! is_array($decoded) || count($decoded) !== 2 || ! is_string($decoded[0] ?? null) || ! is_string($decoded[1] ?? null)) {
            abort(422);
        }

        return [$decoded[0], $decoded[1]];
    }

    protected function timestamp(string $value): string
    {
        return now()->parse($value)->utc()->format('Y-m-d\TH:i:s.u\Z');
    }
}
