<?php

namespace Filament\History;

use Filament\Actions\Action;
use Filament\Actions\ApprovalRounds;
use Filament\Actions\Approvals;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Forms\FormState;
use Filament\History;
use Filament\Localization;
use Filament\Persistence\EditSnapshot;
use Filament\Resources\Attribute;
use Filament\Resources\Resource;
use Filament\Subject\SubjectScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/** @internal */
class Recovery
{
    private string $id;

    private string $scope;

    private ?string $mode = null;

    private ?string $approvalId = null;

    private ?string $requester = null;

    private ?string $fingerprint = null;

    private bool $canWrite = false;

    /** @var array<string, array{name: string, label: string, previous: mixed, current: mixed, conflict: bool}> */
    private array $changes = [];

    /**
     * @param  array<string, Field>  $fields
     * @param  array<string, mixed>  $current
     */
    public function __construct(
        public readonly Context $context,
        private readonly Resource $resource,
        private readonly Model $record,
        private readonly int | string $key,
        private readonly Action $action,
        private readonly array $fields,
        private readonly array $current,
        private readonly ?string $identifier,
    ) {}

    /** @param array<string, Attribute> $attributes */
    public static function forRecord(Context $context, Resource $resource, Model $record, array $attributes, string $name): ?self
    {
        $action = $resource->getAction($name);
        $key = $record->getKey();

        if (! is_string($key) && ! is_int($key)) {
            return null;
        }

        $fields = $action->prepareForRecovery();
        $current = array_intersect_key($record->getRawOriginal(), $fields);
        $context = new Context($context->request, new FormState($current))->withSubjectScope(new SubjectScope($record::class, $record));

        $recovery = new self($context, $resource, $record, $key, $action, $fields, $current, $action->isReadIdentifierRequired() ? $resource->getReadIdentifier($record) : null);
        // Deciding a request needn't grant permission to write its full action input.
        $recovery->canWrite = ! isset($fields[$record->getKeyName()]) && ! array_diff_key($fields, $attributes) && ! array_diff_key($fields, $current)
            && array_all($current, static fn (mixed $value, string $name): bool => self::canPreview($value) && $attributes[$name]->getAttributeUpdateResponse($context)->allowed())
            && $recovery->available($context);
        $approval = $action->getApproval();

        if ($recovery->canWrite && $approval && ! $approval->canRunDirectly($record, $key)) {
            $recovery->mode = 'request';
            $recovery->canWrite = $record->getConnection() === DB::connection() && (! $approval->isAppliedByReviewer() || $approval->canReadFields($record));
        }

        return $recovery;
    }

    private function available(Context $context): bool
    {
        return $this->action->canRunFromTimeline($context) &&
            array_all($this->fields, static fn (Field $field): bool => ! $field->isHidden($context) && ! $field->isDisabled($context) && $field->isSubmitted($context) && $field->canPreserveValue($context));
    }

    private static function canPreview(mixed $value): bool
    {
        return $value === null || is_string($value) || is_bool($value) || ((is_int($value) || is_float($value)) && abs($value) <= TextInput::MAX_SAFE_INTEGER);
    }

    /** @param list<array{name: string, before?: mixed, after?: mixed}> $fields */
    public function canRecover(array $fields): bool
    {
        if (! $this->canWrite) {
            return false;
        }

        $changes = array_column(array_filter($fields, $this->eligible(...)), 'before', 'name');

        if (! $changes || $this->mode !== 'request') {
            return (bool) $changes;
        }
        $approval = $this->action->getApproval() ?? abort(404);

        return $approval->canRequest($this->record, $this->key, $this->approvalInput($approval->isAppliedByReviewer() ? $changes : array_replace($this->current, $changes)));
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function approvalInput(array $values): array
    {
        // Approval policies see submitted booleans, even when history stores `0` and `1`.
        foreach ($values as $name => $value) {
            if (($value === 0 || $value === 1) && $this->fields[$name]->toSubmitted($this->context, $value) === (bool) $value) {
                $values[$name] = (bool) $value;
            }
        }

        return $values;
    }

    /** @param array<int, string> $retained */
    public function approvals(array $retained): ?RecoveryApprovals
    {
        if (! $this->action->getApproval() || $this->record->getConnection() !== DB::connection()) {
            return null;
        }

        return new RecoveryApprovals($this->resource, $this->action, array_intersect($retained, array_keys($this->fields)), $this->canWrite ? $this->approvalInput($this->current) : null);
    }

    /**
     * @param  array{name: string, before?: mixed, after?: mixed}  $field
     *
     * @phpstan-assert-if-true array{name: string, before: mixed, after?: mixed} $field
     */
    private function eligible(array $field): bool
    {
        return isset($this->fields[$field['name']]) && array_key_exists('before', $field) && self::canPreview($field['before']) && $this->current[$field['name']] !== $field['before'];
    }

    /** @param list<array{name: string, before?: mixed, after?: mixed}> $fields */
    public function forEntry(string $scope, string $id, array $fields): self
    {
        abort_unless($this->canWrite, 404);
        $this->scope = $scope;
        $this->id = $id;

        foreach ($fields as $field) {
            if (! $this->eligible($field)) {
                continue;
            }

            $name = $field['name'];
            $current = $this->current[$name];
            $this->changes[$name] = [
                'name' => $name,
                'label' => $this->fields[$name]->getLabel($this->context),
                'previous' => $field['before'],
                'current' => $current,
                // A report may retain the previous value without a baseline to compare against.
                'conflict' => ! array_key_exists('after', $field) || EditSnapshot::mergeField($field['after'], $field['before'], $current) === null,
            ];
        }

        return $this;
    }

    public function forApproval(RecoveryApprovals $timeline, string $id, bool $lock): self
    {
        $approval = $this->action->getApproval() ?? abort(404);
        $row = $timeline->round($this->record, $id, $lock);
        $rounds = $approval->rounds();
        $snapshot = $rounds->snapshot($row);
        abort_unless(($snapshot['recoveryOf'] ?? null) === $this->id, 404);
        $this->approvalId = $id;
        $this->changes = array_intersect_key($this->changes, $snapshot['input']);
        $previous = $this->approvalInput(array_column($this->changes, 'previous', 'name'));
        $reviewer = $approval->isAppliedByReviewer();

        if ($reviewer) {
            abort_if($row->decision !== null || $rounds->isRequester($row) || ! $approval->canDecide($snapshot, $this->record), 403);
            $this->mode = 'apply';
            $this->requester = $row->requester;
        } else {
            $rounds->check($id, $snapshot, $lock, $this->record);
            $this->mode = 'run';
            $this->fingerprint = $snapshot['fingerprint'] ?? abort(409);
            abort_unless(count($this->changes) === count($snapshot['input']) && $this->identifier === $snapshot['readIdentifier'], 409);
            $data = array_replace($this->approvalInput($this->current), $previous);
            abort_unless($this->fingerprint === $this->inputFingerprint($data), 409);
            $approval->authorizeRequest($this->record, $this->key, $data);
        }
        $original = $snapshot['original'] ?? abort(409);

        foreach ($this->changes as $name => $field) {
            abort_unless($previous[$name] === $snapshot['input'][$name] && array_key_exists($name, $original), 409);
            $changed = $field['current'] !== $original[$name];
            abort_if(! $reviewer && $changed, 409);
            $this->changes[$name]['conflict'] = $reviewer && ($changed || $field['conflict']);
        }

        return $this;
    }

    /** @return array{fields: list<array<string, mixed>>, token: string, approval?: string} */
    public function preview(): array
    {
        if ($this->mode === 'request') {
            $approval = $this->action->getApproval() ?? abort(404);
            $changes = array_column($this->changes, 'previous', 'name');
            abort_unless($approval->canRequest($this->record, $this->key, $this->approvalInput($approval->isAppliedByReviewer() ? $changes : array_replace($this->current, $changes))), 404);
        }

        $generation = $this->resource->getGeneration($this->record);

        return [
            'fields' => array_values($this->changes),
            'token' => hash_hmac('sha256', serialize([
                $this->scope, $this->id, $this->changes, $this->identifier, $this->mode, $this->approvalId,
                ...($generation === null ? [] : [$generation]),
            ]), Crypt::getKey()),
            ...($this->mode === null ? [] : ['approval' => $this->mode]),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed> | Throwable | null
     */
    public function apply(array $arguments): array | Throwable | null
    {
        $token = $arguments['token'] ?? null;
        $restore = $arguments['restore'] ?? null;

        if (! is_string($token) || ! is_array($restore) || ! array_is_list($restore) || ! $restore) {
            abort(422);
        }

        $preview = $this->preview();

        if (! hash_equals($preview['token'], $token)) {
            return $preview;
        }

        $values = $this->current;
        $expected = [];

        foreach ($this->changes as $name => $field) {
            if (in_array($name, $restore, true)) {
                $values[$name] = $field['previous'];
                $expected[] = ['name' => $name, 'before' => $field['current'], 'after' => $field['previous']];
            }
        }

        abort_unless(count($expected) === count($restore), 422);

        $context = $this->context->at(new FormState($values));

        if (! $this->available($context)) {
            throw self::invalidRecovery();
        }

        $submitted = Form::make('recovery')->subject($this->record)->schema(array_values($this->fields))->submitDirectly()
            ->submitUsing(static fn (array $data): array => $data)
            ->submitOnce($context, 'recovery', $values);

        if (! is_array($submitted) || count($submitted) !== count($values) || array_diff_key($values, $submitted)) {
            throw self::invalidRecovery();
        }

        $data = [];

        foreach ($values as $name => $raw) {
            $value = $submitted[$name];

            // SQLite and MySQL store boolean fields as `0` and `1`.
            if ($raw !== $value && (! is_bool($value) || $raw !== (int) $value)) {
                throw self::invalidRecovery();
            }
            $data[$name] = $value;
        }

        if ($this->mode === 'request') {
            abort_unless($this->record->getConnection() === DB::connection(), 409);
            $approval = $this->action->getApproval() ?? abort(404);
            $input = array_intersect_key($data, array_column($expected, 'after', 'name'));
            $approval->authorizeRequest($this->record, $this->key, $approval->isAppliedByReviewer() ? $input : $data);
            $snapshot = $approval->snapshot($this->key, $input, $this->identifier);
            $snapshot['recoveryOf'] = $this->id;
            $snapshot['original'] = array_column($expected, 'before', 'name');

            if (! $approval->isAppliedByReviewer()) {
                $snapshot['fingerprint'] = $this->inputFingerprint($data);
            }
            $rounds = $approval->rounds();
            $target = ApprovalRounds::target($this->record, $this->resource);
            $rounds->request($snapshot, $target, $rounds->openFor($target));

            return ['requested' => true];
        }

        $user = Context::currentUser() ?? abort(403);
        $change = RecoveryChange::make('recovery')->performedBy($user)->group($this->id);
        $approvalId = $this->approvalId;

        if ($approvalId !== null) {
            if ($this->requester !== null) {
                $change->requestedByParticipant($this->requester);
            } else {
                abort_unless($this->fingerprint === $this->inputFingerprint($data) && count($restore) === count($this->changes), 409);
            }

            return $change->run(fn (): ?Throwable => $this->action->runApprovedRecovery(
                clone $this->record,
                $approvalId,
                $data,
                Approvals::explanation($arguments),
                fn () => $this->verify($change, $values, $expected),
            ));
        }
        $change->run(fn (): mixed => $this->action->run($this->key, $data, $this->identifier));
        $this->verify($change, $values, $expected);

        return null;
    }

    private static function invalidRecovery(): ValidationException
    {
        return ValidationException::withMessages(['recovery' => Localization::get('filament-schemas::components.history.recovery.validation.unavailable')]);
    }

    /** @param array<string, mixed> $data */
    private function inputFingerprint(array $data): string
    {
        ksort($data);

        return hash_hmac('sha256', serialize(['recovery.input', $this->id, $data]), Crypt::getKey());
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<array{name: string, before: mixed, after: mixed}>  $expected
     */
    private function verify(RecoveryChange $change, array $values, array $expected): void
    {
        // The handler may have caught a history error or rolled back a savepoint.
        if ($change->reports !== 1 || $change->entryId === null) {
            throw self::invalidRecovery();
        }

        $saved = $this->resource->resolveActionRecord($this->key, $this->resource->scopedQuery(), lock: true);
        $payload = History::entries($saved)->where('id', $change->entryId)->value('payload');

        if (! is_string($payload) || ! app(History::class)->getTracking($saved::class)?->shouldTrack($saved)) {
            throw self::invalidRecovery();
        }

        /** @var array{fields: list<array{name: string, before?: mixed, after?: mixed}>} $entry */
        $entry = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        $reported = $entry['fields'];
        $attributes = array_replace($this->record->getRawOriginal(), $values);
        $timestamp = $saved->getUpdatedAtColumn();

        if ($timestamp !== null && $saved->usesTimestamps() && ! array_key_exists($timestamp, $values)) {
            $attributes[$timestamp] = $saved->getRawOriginal($timestamp);
            $reported = array_filter($reported, static fn (array $field): bool => $field['name'] !== $timestamp);
        }

        if (count($reported) !== count($expected) || array_any($expected, static fn (array $field): bool => ! in_array($field, $reported, true)) || $saved->getRawOriginal() !== $attributes) {
            throw self::invalidRecovery();
        }
    }
}
