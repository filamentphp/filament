<?php

namespace Filament\History;

use Closure;
use Filament\Actor;
use Filament\Context;
use Filament\History;
use Filament\Panel;
use Filament\Realtime;
use Filament\Resources\Concerns\EvaluatesResourceCallbacks;
use Filament\Schemas\Contracts\TimelineSource;
use Filament\Schemas\Method;
use Filament\Schemas\TimelinePage;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;

class RecordHistory implements TimelineSource
{
    use EvaluatesResourceCallbacks;

    protected ?Closure $authorizeUsing = null;

    protected ?string $recoveryAction = null;

    protected bool | Closure $isRealtime = false;

    public function __construct(
        protected string $resource,
    ) {}

    public function getKey(): string
    {
        return 'history';
    }

    public function getType(): string
    {
        return 'history';
    }

    public function getMethods(): array
    {
        return [
            ...$this->isRealtime === false ? [] : ['authorizeRealtime' => Method::make(function (Context $context, array $arguments): mixed {
                $target = $this->target($context->inside('')) ?? abort(404);
                $subscription = $this->subscription($context->inside(''), $target[0], $target[1]) ?? abort(404);
                abort_unless(($arguments['scope'] ?? null) === $subscription['scope'], 404);

                return app(Realtime::class)->authorize($subscription['channel'], $arguments['socketId'] ?? null);
            })],
            ...$this->recoveryMethods(),
        ];
    }

    /** @return array<string, Method> */
    private function recoveryMethods(): array
    {
        return $this->recoveryAction === null ? [] : [
            'previewRecovery' => Method::make(fn (Context $context, array $arguments): array => $this->recovery($context, $arguments)->preview()),
            'recover' => Method::write(function (Context $context, array $arguments): ?array {
                $resource = Panel::fromRequest($context->request)->getResource($this->resource);

                $result = $resource->scopedQuery()->getConnection()->transaction(fn () => $this->recovery($context, $arguments, lock: true)->apply($arguments));

                return $result instanceof Throwable ? throw $result : $result;
            }),
            'decide' => Method::write(function (Context $context, array $arguments): null {
                $resource = Panel::fromRequest($context->request)->getResource($this->resource);

                return $resource->scopedQuery()->getConnection()->transaction(function () use ($context, $arguments): null {
                    [$record, $scope, $readable, $redacted, $recovery] = $this->target($context, true) ?? abort(404);
                    abort_unless(($arguments['scope'] ?? null) === $scope, 404);
                    $approvals = $recovery?->approvals(array_diff($readable, $redacted)) ?? abort(404);

                    return $approvals->decideRecovery($context, $record, $arguments);
                });
            }),
        ];
    }

    public function realtime(bool | Closure $condition = true): static
    {
        $this->isRealtime = $condition;

        return $this;
    }

    public function isRealtime(Model $record): bool
    {
        return $this->isRealtime instanceof Closure ? (bool) $this->evaluate($this->isRealtime, ['record' => $record]) : $this->isRealtime;
    }

    /** @return array{channel: string, scope: string} | null */
    private function subscription(Context $context, Model $record, string $scope): ?array
    {
        if (! $this->isRealtime($record)) {
            return null;
        }

        return app(Realtime::class)->bind($context, app(Realtime::class)->recordChannel($record), ['history', $this->resource, $scope]);
    }

    public function recoveryAction(?string $action): static
    {
        $this->recoveryAction = $action;

        return $this;
    }

    /** @param array<array-key, mixed> $arguments */
    private function recovery(Context $context, array $arguments, bool $lock = false): Recovery
    {
        $id = $arguments['id'] ?? null;

        if (! is_string($id) || ! Str::isUlid($id)) {
            abort(422);
        }

        [$record, $scope, $readable, $redacted, $recovery] = $this->target($context, $lock) ?? abort(404);

        if (! $recovery || ($arguments['scope'] ?? null) !== $scope) {
            abort(404);
        }

        $payload = History::entries($record)->useWritePdo()->where('id', $id)->value('payload');

        if (! is_string($payload) || ! ($fields = $this->entry($payload, $readable, $redacted)['fields'])) {
            abort(404);
        }

        $recovery->forEntry($scope, $id, $fields);

        if (array_key_exists('approvalId', $arguments)) {
            if (! is_string($arguments['approvalId'])) {
                abort(422);
            }
            $approvals = $recovery->approvals(array_diff($readable, $redacted)) ?? abort(404);

            return $recovery->forApproval($approvals, $arguments['approvalId'], $lock);
        }

        return $recovery;
    }

    public function authorizeUsing(?Closure $callback): static
    {
        $this->authorizeUsing = $callback;

        return $this;
    }

    public function getAuthorizationResponse(Model $record): Response
    {
        if ($this->authorizeUsing === null) {
            return Response::allow();
        }

        try {
            $decision = $this->evaluate($this->authorizeUsing, ['record' => $record]);
        } catch (AuthorizationException $exception) {
            return $exception->toResponse();
        }

        return $decision instanceof Response ? $decision : ($decision === true ? Response::allow() : Response::deny());
    }

    public function getPage(Context $context, ?string $cursor, ?string $focus): ?TimelinePage
    {
        $target = $this->target($context);

        if (! $target) {
            return null;
        }

        $page = $this->read($target, $cursor, $focus);

        if ($subscription = $this->subscription($context, $target[0], $target[1])) {
            $page->props['realtime'] = $subscription;
        }

        return $page;
    }

    /** @param array{Model, string, array<int, string>, list<string>, ?Recovery} $target */
    private function read(array $target, ?string $cursor, ?string $focus): TimelinePage
    {
        [$record, $scope, $readable, $redacted, $recovery] = $target;

        $approvals = $recovery?->approvals(array_diff($readable, $redacted));

        if (! $recovery || ! $approvals) {
            return $this->entries($record, $scope, $readable, $redacted, $cursor, $focus, $recovery);
        }

        // Page both streams independently, just like two sources on the same timeline.
        [$historyCursor, $approvalCursor] = $cursor === null || $focus !== null ? [null, null] : array_pad(explode('~', $cursor, 2), 2, '');
        $page = $historyCursor === '' ? new TimelinePage([], props: ['scope' => $scope]) : $this->entries($record, $scope, $readable, $redacted, $historyCursor, $focus, $recovery);
        $requests = $approvalCursor === '' ? null : $approvals->getPage($recovery->context, $approvalCursor, $focus);

        if ($requests) {
            $page->entries = [...$requests->entries, ...$page->entries];
            usort($page->entries, static fn (array $left, array $right): int => $right['occurredAt'] <=> $left['occurredAt']);
        }

        if ($page->nextCursor !== null || $requests?->nextCursor !== null) {
            $page->nextCursor .= '~' . $requests?->nextCursor;
        }

        return $page;
    }

    /** @return array{Model, string, array<int, string>, list<string>, ?Recovery} | null */
    private function target(Context $context, bool $lock = false): ?array
    {
        $panel = Panel::fromRequest($context->request);
        $resource = $panel->getResource($this->resource);
        $subject = $context->getSubject();

        if (! $subject instanceof Model || $subject::class !== $resource->getModel() || ! $subject->exists) {
            return null;
        }

        $key = $subject->getKey();

        if ((! is_int($key) && ! is_string($key)) || ! $resource->canViewAny()) {
            return null;
        }

        $query = $resource->scopedQuery();
        $query->useWritePdo();
        $record = $lock ? $resource->resolveActionRecord($key, $query, lock: true) : $query->whereKey($key)->first([$query->qualifyColumn('*')]);

        if (! $record || ! $record->is($subject) || ! $resource->canView($record) || $this->getAuthorizationResponse($record)->denied()) {
            return null;
        }

        $tracking = app(History::class)->getTracking($record::class);

        if (! $tracking) {
            return null;
        }

        $attributes = $resource->getHistoryAttributes($record);
        $readable = array_intersect($tracking->getFields(), array_keys($attributes));
        $redacted = $tracking->getFieldsWithoutValues();
        $user = Context::currentUser();
        $scope = hash_hmac('sha256', serialize([
            $panel->getId(), $resource->getSlug(), $this->recoveryAction,
            History::identity($record), $context->getTenantIdentity(), $user ? Actor::user($user) : null, $readable, $redacted,
        ]), Crypt::getKey());

        $recovery = $user && $this->recoveryAction !== null && $tracking->shouldTrack($record)
            ? Recovery::forRecord($context, $resource, $record, $attributes, $this->recoveryAction)
            : null;

        return [$record, $scope, $readable, $redacted, $recovery];
    }

    /**
     * @param  array<int, string>  $readable
     * @param  list<string>  $redacted
     */
    private function entries(Model $record, string $scope, array $readable, array $redacted, ?string $cursor, ?string $focus, ?Recovery $recovery): TimelinePage
    {
        if ($readable === []) {
            return new TimelinePage([], props: ['scope' => $scope]);
        }

        $query = History::entries($record)->useWritePdo()->orderByDesc('occurred_at')->orderBy('id');

        if ($focus !== null) {
            if (! Str::isUlid($focus)) {
                return new TimelinePage([], props: ['scope' => $scope]);
            }

            $query->where('id', $focus);
        } elseif ($cursor !== null) {
            $time = Str::before($cursor, '|');
            $id = Str::after($cursor, '|');

            if (! preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z$/D', $time) || ! Str::isUlid($id)) {
                return new TimelinePage([], props: ['scope' => $scope]);
            }

            $query->where(static fn (Builder $older) => $older->where('occurred_at', '<', $time)
                ->orWhere(static fn (Builder $tied) => $tied->where('occurred_at', $time)->where('id', '>', $id)));
        }

        $entries = [];
        $nextCursor = null;

        foreach ($query->cursor() as $row) {
            /** @var object{id: string, payload: string, occurred_at: string} $row */
            $data = $this->entry($row->payload, $readable, $redacted);

            if (! $data['fields']) {
                continue;
            }

            if (count($entries) === 50) {
                $nextCursor = $entries[49]['occurredAt'] . '|' . $entries[49]['id'];

                break;
            }

            if ($recovery?->canRecover($data['fields'])) {
                $data['canRecover'] = true;
            }

            $entries[] = ['id' => $row->id, 'occurredAt' => $row->occurred_at, 'data' => $data];
        }

        return new TimelinePage($entries, $nextCursor, ['scope' => $scope]);
    }

    /**
     * @param  array<int, string>  $readable
     * @param  list<string>  $redacted
     * @return array{fields: list<array{name: string, before?: mixed, after?: mixed}>}
     */
    private function entry(string $payload, array $readable, array $redacted): array
    {
        /** @var array{fields: list<array{name: string, before?: mixed, after?: mixed}>} $data */
        $data = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        $fields = [];

        foreach ($data['fields'] as $field) {
            if (in_array($field['name'], $readable, true)) {
                $fields[] = in_array($field['name'], $redacted, true) ? ['name' => $field['name']] : $field;
            }
        }

        $data['fields'] = $fields;

        return $data;
    }
}
