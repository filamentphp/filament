<?php

namespace Filament\History;

use Closure;
use Filament\Actor;
use Filament\Context;
use Filament\History;
use Filament\Panel;
use Filament\Resources\Concerns\EvaluatesResourceCallbacks;
use Filament\Schemas\Contracts\TimelineSource;
use Filament\Schemas\TimelinePage;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

class RecordHistory implements TimelineSource
{
    use EvaluatesResourceCallbacks;

    protected ?Closure $authorizeUsing = null;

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
        return [];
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
        $resource = Panel::fromRequest($context->request)->getResource($this->resource);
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
        $record = $query->whereKey($key)->first([$query->qualifyColumn('*')]);

        if (! $record || ! $record->is($subject) || ! $resource->canView($record) || $this->getAuthorizationResponse($record)->denied()) {
            return null;
        }

        $tracking = app(History::class)->getTracking($record::class);

        if (! $tracking) {
            return null;
        }

        $readable = array_intersect($tracking->getFields(), $resource->getReadableAttributeNames($record));
        $redacted = $tracking->getFieldsWithoutValues();
        $user = Context::currentUser();
        $scope = hash_hmac('sha256', serialize([
            History::identity($record), $context->getTenantIdentity(), $user ? Actor::user($user) : null, $readable, $redacted,
        ]), Crypt::getKey());

        if (! $readable) {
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
            /** @var array{fields: list<array{name: string, before?: mixed, after?: mixed}>} $data */
            $data = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $fields = [];

            foreach ($data['fields'] as $field) {
                if (in_array($field['name'], $readable, true)) {
                    $fields[] = in_array($field['name'], $redacted, true) ? ['name' => $field['name']] : $field;
                }
            }

            if (! $fields) {
                continue;
            }

            if (count($entries) === 50) {
                $nextCursor = $entries[49]['occurredAt'] . '|' . $entries[49]['id'];

                break;
            }

            $data['fields'] = $fields;
            $entries[] = ['id' => $row->id, 'occurredAt' => $row->occurred_at, 'data' => $data];
        }

        return new TimelinePage($entries, $nextCursor, ['scope' => $scope]);
    }
}
