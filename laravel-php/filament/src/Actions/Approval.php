<?php

namespace Filament\Actions;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Localization;
use Filament\Resources\AttributeGroup;
use Filament\Resources\RecordSelection;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use LogicException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * @phpstan-import-type Round from ApprovalRounds
 * @phpstan-import-type Snapshot from ApprovalRounds
 */
class Approval
{
    protected ?Closure $authorizeRequestUsing = null;

    protected ?Closure $authorizeDecisionUsing = null;

    protected ?Closure $authorizeViewUsing = null;

    protected ?Closure $authorizeDirectRunUsing = null;

    protected ?Closure $requiredWhen = null;

    protected bool $isAppliedByReviewer = false;

    /** @var list<string> */
    protected array $sharedPanels = [];

    /** @var array<string, Field> */
    private array $fields = [];

    /** @var list<string> */
    protected array $reviewableInputs = [];

    private ?Resource $resource = null;

    private ?ParentRelationship $parentRelationship = null;

    private bool $requiresTrashedRecord = false;

    private ?string $action = null;

    private ?Closure $ensureRegistered = null;

    public function __construct(
        protected ?string $name = null,
    ) {}

    public static function make(?string $name = null): static
    {
        return app(static::class, ['name' => $name]);
    }

    /** @param list<string> | null $panels */
    public function sharedAcrossPanels(?array $panels): static
    {
        $panels = array_unique($panels ?? []);
        sort($panels, SORT_STRING);
        $this->sharedPanels = $panels;

        return $this;
    }

    /** @return list<string> */
    public function getSharedPanels(): array
    {
        return $this->sharedPanels;
    }

    public function authorizeRequestUsing(?Closure $callback): static
    {
        $this->authorizeRequestUsing = $callback;

        return $this;
    }

    public function authorizeDecisionUsing(?Closure $callback): static
    {
        $this->authorizeDecisionUsing = $callback;

        return $this;
    }

    public function authorizeViewUsing(?Closure $callback): static
    {
        $this->authorizeViewUsing = $callback;

        return $this;
    }

    public function authorizeDirectRunUsing(?Closure $callback): static
    {
        $this->authorizeDirectRunUsing = $callback;

        return $this;
    }

    public function requiredWhen(?Closure $condition): static
    {
        $this->requiredWhen = $condition;

        return $this;
    }

    /** @internal */
    public function hasInputCondition(): bool
    {
        return $this->requiredWhen !== null;
    }

    /** @internal Only a submitted action has input. Rendering and reading receipts check permission alone. */
    public function isRequiredFor(?Model $record, int | string | null $key, mixed $data): bool
    {
        if ($this->requiredWhen === null) {
            return false;
        }

        abort_unless(is_array($data), 422);

        return app()->call($this->requiredWhen, ['user' => Context::currentUser(), 'record' => $record, 'key' => $key, 'data' => $data]) !== false;
    }

    public function appliedByReviewer(bool $condition = true): static
    {
        $this->isAppliedByReviewer = $condition;

        return $this;
    }

    public function isAppliedByReviewer(): bool
    {
        return $this->isAppliedByReviewer;
    }

    /** @internal */
    public function hasDirectRunAuthorization(): bool
    {
        return $this->authorizeDirectRunUsing !== null;
    }

    /** @internal */
    public function canRunDirectly(?Model $record, int | string | null $key): bool
    {
        if ($this->authorizeDirectRunUsing === null || ($this->isAppliedByReviewer && ($record === null || ! $this->canReadFields($record)))) {
            return false;
        }

        try {
            $this->authorize($this->authorizeDirectRunUsing, $record, $key, []);
        } catch (AuthorizationException | AuthenticationException) {
            return false;
        }

        return true;
    }

    /** @param list<string> | null $inputs */
    public function reviewableInputs(?array $inputs): static
    {
        $this->reviewableInputs = $inputs ?? [];

        return $this;
    }

    /** @internal */
    public function isStandalone(): bool
    {
        return filled($this->name);
    }

    /**
     * @internal
     *
     * @param  array<string, Field>  $fields
     */
    public function forAction(string $action, ?Resource $resource, array $fields, ?Closure $ensureRegistered, bool $requiresTrashedRecord, ?ParentRelationship $parentRelationship): static
    {
        $approval = clone $this;
        $approval->action = $action;
        $approval->resource = $resource;
        $approval->parentRelationship = $parentRelationship;
        $approval->fields = $fields;
        $approval->ensureRegistered = $ensureRegistered;
        $approval->requiresTrashedRecord = $requiresTrashedRecord;

        return $approval;
    }

    /** @internal */
    public function targetsRecord(Model $record): bool
    {
        if ($this->parentRelationship !== null && $this->resource !== null) {
            try {
                $relationship = $this->parentRelationship->resolve($this->resource);
                ParentRelationship::requireMember(app(Context::class, ['request' => request()]), $relationship, $record, lock: false);
            } catch (AuthorizationException | ModelNotFoundException) {
                return false;
            }
        }

        return $this->requiresTrashedRecord === Resource::isRecordTrashed($record);
    }

    private function resolveRecord(int | string $key): Model
    {
        $resource = $this->resource ?? abort(404);
        $record = $resource->resolveActionRecord($key, $this->requiresTrashedRecord ? $resource->scopedQuery(withTrashed: true) : null);
        abort_unless($this->targetsRecord($record), 404);

        return $record;
    }

    /** @internal */
    public function rounds(): ApprovalRounds
    {
        if ($this->action === null && blank($this->name)) {
            throw new LogicException('A standalone approval needs a name.');
        }

        $this->ensureRegistered?->__invoke(null, true);

        $name = $this->action === null ? 'review:' . $this->name : ($this->isAppliedByReviewer ? 'edit:' : 'action:') . $this->action;

        if ($this->parentRelationship !== null && $this->resource !== null) {
            $name = json_encode([$name, $this->parentRelationship->identity($this->resource)], JSON_THROW_ON_ERROR);
        }

        return app(ApprovalRounds::class, [
            'name' => $name,
            'resource' => $this->resource,
            'sharedPanels' => $this->getSharedPanels(),
        ]);
    }

    /** @param array<array-key, mixed> $data */
    public function request(int | string $key, array $data = [], ?ApprovalRequest $previous = null): ApprovalRequest
    {
        return $this->createRequest($key, $data, $previous, null);
    }

    /**
     * @internal
     *
     * @param  array<array-key, mixed>  $data
     */
    public function createRequest(int | string | RecordSelection | null $key, array $data, ?ApprovalRequest $previous, ?string $readIdentifier): ApprovalRequest
    {
        $snapshot = $this->snapshot($key, $data, $readIdentifier);

        $records = $this->records($snapshot);

        if ($this->isAppliedByReviewer) {
            $record = $records[0][1] ?? abort(422);
            abort_if($key instanceof RecordSelection || $readIdentifier !== null || array_diff_key($data, $this->fields) !== [], 422);
            abort_unless($this->canReadFields($record), 403);
            $original = $this->values($record);
            $snapshot['original'] = $original;
            $snapshot['input'] = array_filter($data, function (mixed $value, string $name) use ($original): bool {
                $saved = $original[$name];

                if (($value === '' && $saved === null) || ($value === null && $saved === '')) {
                    return false;
                }

                // Decimal columns can return strings. Keep text such as product codes exact.
                if (is_numeric($value) && is_numeric($saved) && (
                    ! is_string($saved) || in_array($this->fields[$name]->getJsonSchema(false)['type'] ?? null, ['number', 'integer'], true)
                )) {
                    return $value != $saved;
                }

                return $value !== $saved;
            }, ARRAY_FILTER_USE_BOTH);

            if ($snapshot['input'] === []) {
                throw ValidationException::withMessages([array_key_first($original) => Localization::get('filament-actions::approval.validation.no_changes')]);
            }
        }

        foreach ($records as [$target, $record]) {
            $this->authorizeRequest($record, $target, $snapshot['input']);
        }

        $target = $records[0][1] === null ? $snapshot['target'] : ApprovalRounds::target($records[0][1], $this->resource, $snapshot);

        return $this->find($this->rounds()->request($snapshot, $target, $previous?->id));
    }

    /**
     * @internal
     *
     * @param  array<array-key, mixed>  $data
     * @return Snapshot
     */
    public function snapshot(int | string | RecordSelection | null $key, array $data, ?string $readIdentifier): array
    {
        if (! $key instanceof RecordSelection) {
            return ['target' => $key === null ? null : (string) $key, 'targets' => null, 'input' => $data, 'readIdentifier' => $readIdentifier];
        }

        abort_if($this->requiresTrashedRecord, 422);
        $resource = $this->resource ?? throw new LogicException('Bulk approvals require a resource action.');
        $targets = [];
        $generations = [];

        foreach ($key->targets($resource) as $target => [$identifier, $generation]) {
            $targets[] = [(string) $target, $identifier];

            if (($fingerprint = ApprovalRounds::generation($generation)) !== null) {
                $generations[$target] = $fingerprint;
            }
        }

        // Authorization checks each selected record, so an empty selection would skip them all.
        abort_if($targets === [], 422, Localization::get('filament-actions::approval.validation.no_records'));

        return ['target' => null, 'targets' => $targets, 'input' => $data, 'readIdentifier' => null, ...($generations === [] ? [] : ['generations' => $generations])];
    }

    /**
     * @internal
     *
     * The requester's open request for the record, which a new request from the page replaces.
     */
    public function findOpenRequest(int | string | null $key): ?ApprovalRequest
    {
        if ($this->resource === null || $key === null) {
            return null;
        }

        $id = $this->rounds()->openFor(ApprovalRounds::target($this->resolveRecord($key), $this->resource));

        return $id === null ? null : $this->find($id);
    }

    public function find(string $id): ApprovalRequest
    {
        return app(ApprovalRequest::class, ['id' => $id, 'approval' => $this]);
    }

    /**
     * @internal
     *
     * @param  array<array-key, mixed>  $data
     */
    public function authorizeRequest(?Model $record, int | string | null $key, array $data): void
    {
        $this->authorize($this->authorizeRequestUsing, $record, $key, $data);
    }

    /** @internal */
    public function decide(string $id, string $decision, ?string $explanation): void
    {
        abort_if($this->isAppliedByReviewer && $decision === 'approved', 409, Localization::get('filament-actions::approval.errors.review_and_apply'));
        $rounds = $this->rounds();

        // A request needs someone other than the requester to decide it, even when they could do both.
        $row = $rounds->get($id);

        if ($rounds->isRequester($row)) {
            throw new AuthorizationException(Localization::get('filament-actions::approval.errors.self_review'));
        }

        $snapshot = $rounds->snapshot($row);

        foreach ($this->records($snapshot, $row->target) as [$target, $record]) {
            $this->authorize($this->authorizeDecisionUsing, $record, $target, $snapshot['input']);
        }

        $rounds->decide($id, $decision, $explanation);
    }

    /**
     * The records a round targets and whether the current user may decide it, or `null` when they're the requester or may neither decide nor view it.
     *
     * @internal
     *
     * @param  Round&stdClass  $row
     * @return array{list<array{?string, ?Model}>, bool} | null
     */
    public function review(stdClass $row): ?array
    {
        $rounds = $this->rounds();

        if ($rounds->isRequester($row)) {
            return null;
        }

        $snapshot = $rounds->snapshot($row);

        try {
            $records = $this->records($snapshot, $row->target);
        } catch (AuthorizationException | AuthenticationException | ModelNotFoundException) {
            return null;
        } catch (HttpExceptionInterface $exception) {
            return $exception->getStatusCode() < 500 ? null : throw $exception;
        }

        // A callback that aborts hides only its own request, so one request can't break the whole inbox.
        $allows = fn (?Closure $callback): bool => $callback !== null && array_all($records, function (array $target) use ($callback, $snapshot): bool {
            try {
                $this->authorize($callback, $target[1], $target[0], $snapshot['input']);
            } catch (AuthorizationException | AuthenticationException | ModelNotFoundException) {
                return false;
            } catch (HttpExceptionInterface $exception) {
                return in_array($exception->getStatusCode(), [401, 403, 404], true) ? false : throw $exception;
            }

            return true;
        });

        if ($allows($this->authorizeDecisionUsing)) {
            return [$records, true];
        }

        return $allows($this->authorizeViewUsing) ? [$records, false] : null;
    }

    /**
     * @internal
     *
     * @return Round&stdClass
     */
    public function round(string $id): stdClass
    {
        return $this->readRound($id)[0];
    }

    /**
     * @internal
     *
     * @return array<array-key, mixed>
     */
    public function reviewableInput(string $id): array
    {
        [, $snapshot, $records] = $this->readRound($id);

        return $this->visibleInput($snapshot, $records);
    }

    /**
     * @internal
     *
     * @param  Snapshot  $snapshot
     * @param  list<array{?string, ?Model}>  $records  The authorized records the snapshot targets.
     * @return array<array-key, mixed>
     */
    public function visibleInput(array $snapshot, array $records): array
    {
        $input = $snapshot['input'];

        if ($this->resource === null || $records === []) {
            return array_intersect_key($input, array_flip($this->reviewableInputs));
        }

        $fields = [];

        foreach ($this->resource->getAttributes() as $definition) {
            foreach ($definition instanceof AttributeGroup ? $definition->getAttributes() : [$definition] as $attribute) {
                $fields[$attribute->getName()] = true;
            }
        }

        // Every reviewer-applied input is a resource field, even if this panel omits it.
        $visible = $this->isAppliedByReviewer ? [] : array_diff_key(array_intersect_key($input, array_flip($this->reviewableInputs)), $fields);
        $readable = array_intersect_key($input, $fields);

        foreach ($records as [, $record]) {
            $readable = $record === null ? [] : $this->resource->filterActionResult($record, $readable, api: null);

            if ($this->isAppliedByReviewer) {
                $readable = array_intersect_key($readable, array_filter($this->fields, static fn (Field $field): bool => $field->canViewAttribute($record)));
            }
        }

        return array_intersect_key($input, $visible + $readable);
    }

    /**
     * @internal
     *
     * @param  Snapshot  $snapshot
     * @param  Model  $record  The already authorized record a single-record snapshot targets.
     */
    public function canDecide(array $snapshot, Model $record): bool
    {
        try {
            $this->authorize($this->authorizeDecisionUsing, $record, $snapshot['target'], $snapshot['input']);
        } catch (AuthorizationException | AuthenticationException | ModelNotFoundException) {
            return false;
        }

        return true;
    }

    /**
     * @internal
     *
     * @param  array<array-key, mixed>  $data
     */
    public function canRequest(?Model $record, int | string | null $key, array $data): bool
    {
        try {
            $this->authorizeRequest($record, $key, $data);
        } catch (AuthorizationException | AuthenticationException) {
            return false;
        }

        return true;
    }

    /** @return array{Round&stdClass, Snapshot, list<array{?string, ?Model}>} */
    private function readRound(string $id): array
    {
        $rounds = $this->rounds();
        $row = $rounds->get($id);
        $snapshot = $rounds->snapshot($row);

        $records = $this->records($snapshot, $row->target);

        if (! $rounds->isRequester($row) || ! $rounds->isOrigin($row)) {
            foreach ($records as [$target, $record]) {
                if (! $this->canView($record, $target, $snapshot['input'])) {
                    $this->authorize($this->authorizeDecisionUsing, $record, $target, $snapshot['input']);
                }
            }
        }

        return [$row, $snapshot, $records];
    }

    /**
     * @internal
     *
     * @param  array<array-key, mixed>  $data
     */
    public function canView(?Model $record, int | string | null $key, array $data): bool
    {
        if ($this->authorizeViewUsing === null) {
            return false;
        }

        try {
            $this->authorize($this->authorizeViewUsing, $record, $key, $data);
        } catch (AuthorizationException | AuthenticationException) {
            return false;
        }

        return true;
    }

    /** @internal */
    public function canReadFields(Model $record): bool
    {
        return $this->fields !== [] && array_all($this->fields, static fn (Field $field): bool => $field->canViewAttribute($record))
            && count($this->resource?->filterActionResult($record, $this->fields, api: null) ?? []) === count($this->fields);
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     */
    public function values(Model $record): array
    {
        $values = [];

        foreach ($this->fields as $name => $field) {
            $value = $record->getAttribute($name);
            $values[$name] = match (true) {
                $value instanceof BackedEnum => $value->value,
                $value instanceof DateTimeInterface => $value->format(DateTimeInterface::ATOM),
                default => $value,
            };
        }

        return $values;
    }

    /** @internal */
    public function editForm(Model $record, ?string $id = null): Form
    {
        abort_unless($this->canReadFields($record), 403);
        $key = $record->getKey();

        if (! is_int($key) && ! is_string($key)) {
            abort(404);
        }

        return Form::make($id === null ? 'form' : 'approval')
            ->subject(fn (): Model => $this->resolveRecord($key))
            ->subjectKey(fn (Model $subject): string => 'approvals.' . ApprovalRounds::target($subject, $this->resource) . '.' . ($id ?? $this->action))
            ->fillUsing(fn (Model $subject): array => $this->values($subject))
            ->protectAgainstConflicts()
            ->schema(array_map(static fn (Field $field): Field => clone $field, array_values($this->fields)))
            ->submitAction(false);
    }

    /**
     * @param  Snapshot  $snapshot
     * @return list<array{?string, ?Model}>
     */
    private function records(array $snapshot, ?string $target = null): array
    {
        $this->resource?->authorizeViewAny();
        $records = [];

        foreach ($snapshot['targets'] ?? [[$snapshot['target'], null]] as [$key]) {
            if ($this->resource === null || $key === null) {
                $records[] = [$key, null];

                continue;
            }

            $record = $this->resolveRecord($key);
            $this->resource->authorizeView($record);

            if ($snapshot['targets'] !== null) {
                // Reviewers need a lifetime check independent of the requester's version and identity.
                abort_unless(($snapshot['generations'][$key] ?? null) === ApprovalRounds::generation($this->resource->getGeneration($record)), $target === null ? 409 : 404);
            }

            $records[] = [$key, $record];
        }

        if ($target !== null && $records[0][1] !== null) {
            abort_unless(ApprovalRounds::target($records[0][1], $this->resource, $snapshot) === $target, 404);
        }

        return $records;
    }

    /** @param array<array-key, mixed> $data */
    private function authorize(?Closure $callback, ?Model $record, int | string | null $key, array $data): void
    {
        $user = Context::currentUser() ?? throw new AuthenticationException;
        $response = app()->call($callback ?? throw new AuthorizationException, ['user' => $user, 'record' => $record, 'key' => $key, 'data' => $data]);

        if ($response instanceof Response) {
            $response->authorize();
        } elseif ($response !== true) {
            throw new AuthorizationException;
        }
    }
}
