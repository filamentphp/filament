<?php

namespace Filament\Actions\Concerns;

use Closure;
use Filament\Actions\ActionFailed;
use Filament\Actions\ActionInterrupted;
use Filament\Actions\ActionReceipt;
use Filament\Actions\Approval;
use Filament\Actions\ApprovalConflict;
use Filament\Actions\ApprovalRequest;
use Filament\Color;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\History\Change;
use Filament\History\CurrentChange;
use Filament\Localization;
use Filament\Notifications\Notification;
use Filament\Persistence\EditConflict;
use Filament\Resources\AttributeGroup;
use Filament\Resources\RecordSelection;
use Filament\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

trait RequiresApproval
{
    protected ?Approval $approval = null;

    private bool $isRecovery = false;

    // Set only on the per-run copy, after the approval is checked inside the write.
    private bool $isApprovedRun = false;

    private ?string $approvalId = null;

    public function requiresApproval(?Approval $approval): static
    {
        if ($this->ensureRegistered !== null) {
            throw new LogicException('Configure approval on the registered action, not a copy.');
        }

        if ($approval?->isStandalone()) {
            throw new LogicException('An action\'s approval uses the action\'s name, so remove the name from `Approval::make()`.');
        }

        $this->approval = $approval === null ? null : clone $approval;

        return $this;
    }

    public function getApproval(): ?Approval
    {
        if ($this->approval === null) {
            return null;
        }

        $name = $this->registeredName ?? throw new LogicException('Register the action before requesting approval.');
        $this->ensureRegistered?->__invoke(null, true);

        return $this->approval->forAction(
            // Ordinary requests must never authorize a restore or expose its input outside history.
            match (true) {
                $this->isRecovery => 'recovery:',
                $this->bulkHandler !== null => 'bulk:',
                $this->hasRecordParameter() => 'record:',
                default => 'recordless:',
            } . $name,
            $this->resource,
            $this->approval->isAppliedByReviewer() ? $this->reviewFields() : [],
            $this->ensureRegistered,
            $this->requiresTrashedRecord,
        );
    }

    /** @return array<string, Field> */
    private function reviewFields(): array
    {
        if (! $this->actionSchema instanceof Schema || $this->resource === null || $this->actionSchema->getComponents() === []) {
            throw new LogicException('Reviewer-applied actions need a fixed schema of resource attributes.');
        }

        $attributes = [];

        foreach ($this->resource->getAttributes() as $definition) {
            foreach ($definition instanceof AttributeGroup ? $definition->getAttributes() : [$definition] as $attribute) {
                $attributes[$attribute->getName()] = true;
            }
        }

        $fields = [];

        foreach ($this->actionSchema->getComponents() as $field) {
            if (! $field instanceof Field || ! isset($attributes[$field->getName()]) || isset($fields[$field->getName()])) {
                throw new LogicException('Reviewer-applied actions need one field per resource attribute.');
            }
            $fields[$field->getName()] = $field;
        }

        return $fields;
    }

    /**
     * The label the requester saw for an input, from the action's form.
     *
     * @internal
     */
    public function getApprovalInputLabel(Context $context, string $name): ?string
    {
        return $this->actionSchema instanceof Schema ? $this->findInputLabel($context, $this->actionSchema, $name) : null;
    }

    private function findInputLabel(Context $context, Schema $schema, string $name): ?string
    {
        foreach ($schema->getComponents() as $component) {
            if ($component instanceof Field && $component->getName() === $name) {
                return $component->getLabel($context);
            }

            // Layout components such as sections and grids don't add to the input's path.
            if (! $component instanceof Field && $component->getStatePath() === ''
                && ($label = $this->findInputLabel($context, $component->getSchema($context), $name)) !== null) {
                return $label;
            }
        }

        return null;
    }

    /** @internal */
    public function getApprovalLabel(Context $context): string
    {
        return $context->evaluate($this->label, $this);
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     */
    public function getApprovalConfirmation(Context $context, string $label): array
    {
        $color = $context->evaluate($this->color, $this);

        return [
            ...$this->configuredModal()->confirmation($context, $label),
            'color' => $color === null ? null : Color::resolveName($color, 'action'),
        ];
    }

    /**
     * Sends the action's success notification and returns its redirect outside the modal.
     *
     * @internal
     */
    public function approvedRunFeedback(Context $context): ?string
    {
        $notification = $context->evaluate($this->options['successNotification'] ?? null, $this);
        $title = $context->evaluate($this->options['successNotificationTitle'] ?? null, $this);

        if ($notification instanceof Notification) {
            $notification->send();
        } elseif (is_string($title)) {
            Notification::make()->title($title)->success()->send();
        }

        $url = array_key_exists('successRedirectUrl', $this->options)
            ? $context->evaluate($this->options['successRedirectUrl'], $this)
            : $this->getDefaultSuccessRedirectUrl($context);

        return is_string($url) ? $url : null;
    }

    /** @param array<array-key, mixed> $data */
    public function requestApproval(int | string | RecordSelection | null $key = null, array $data = [], ?ApprovalRequest $previous = null, ?string $readIdentifier = null): ApprovalRequest
    {
        $approval = $this->getApproval() ?? throw new LogicException('This action does not require approval.');

        if ($this->bulkHandler !== null) {
            if ($key instanceof RecordSelection && $this->resource !== null) {
                $this->checkBulkLimit($key, $this->resource);
            } elseif ($this->handler === null) {
                throw new LogicException('Request approval for a record selection.');
            }
        }

        if (! $key instanceof RecordSelection && ($this->requiresReadIdentifier || $readIdentifier !== null || $this->expectedGeneration !== null)) {
            $request = $this->withCurrentRecord($key, null, $readIdentifier, static fn (): ApprovalRequest => $approval->createRequest($key, $data, $previous, $readIdentifier));

            return $request instanceof ApprovalRequest ? $request : throw new LogicException('Expected an approval request.');
        }

        return $approval->createRequest($key, $data, $previous, null);
    }

    public function findApproval(string $id): ApprovalRequest
    {
        $approval = $this->getApproval() ?? throw new LogicException('This action does not require approval.');

        return $approval->find($id);
    }

    /** @param array<array-key, mixed> $data */
    private function runApproved(int | string | null $key, array $data, ?string $identifier, ?string $id, Closure $run, ?Closure $map = null, ?string &$reportedOutcome = null): mixed
    {
        $approval = $this->getApproval() ?? throw new LogicException('This action does not require approval.');
        $this->resource?->authorizeViewAny();

        if ($id === null) {
            throw_unless($approval->hasDirectRunAuthorization(), ApprovalConflict::class, Localization::get('filament-actions::approval.errors.required'));
            $direct = static function (self $action, ?Model $record = null) use ($approval, $key, $run, $map, $data): mixed {
                if ($record !== null) {
                    $action->resource?->authorizeView($record);
                }
                throw_unless($approval->canRunDirectly($record, $key), ApprovalConflict::class, Localization::get('filament-actions::approval.errors.required'));
                $input = $map === null ? $data : $map($action, $record);
                throw_if($approval->isRequiredFor($record, $key, $input), ApprovalConflict::class, Localization::get('filament-actions::approval.errors.required'));
                $action->isApprovedRun = true;

                return $run($action, $input);
            };

            return $key === null && ! $this->requiresRecordLock && ! $this->requiresReadIdentifier && $identifier === null
                ? $direct(clone $this)
                : $this->withCurrentRecord($key, null, $identifier, $direct);
        }
        throw_if($approval->isAppliedByReviewer(), ApprovalConflict::class, Localization::get('filament-actions::approval.errors.review_and_apply'));
        $rounds = $approval->rounds();
        // The round keeps the record version the requester saw, so callers don't have to repeat it.
        $identifier ??= $rounds->snapshot($id)['readIdentifier'];
        $snapshot = $approval->snapshot($key, $data, $identifier);
        $rounds->check($id, $snapshot);

        $connection = $this->resource?->scopedQuery()->getConnection() ?? DB::connection();

        if ($connection !== DB::connection() || $connection->transactionLevel() !== 0) {
            throw new LogicException('Start approved actions outside a transaction on the approval database.');
        }

        // An external effect can survive a rollback. Reserve the round before entering the write transaction.
        $rounds->reserve($id);
        $started = false;
        $execute = static function (self $action, ?Model $record = null) use ($approval, $key, $data, $rounds, $id, $snapshot, $run, $map, &$started, &$reportedOutcome): mixed {
            if ($record !== null) {
                $action->resource?->authorizeView($record);
            }

            if ($map !== null) {
                $data = $map($action, $record);

                if (! is_array($data)) {
                    abort(422);
                }

                $snapshot['input'] = $data;
            }

            $rounds->check($id, $snapshot, lock: true, record: $record);
            $approval->authorizeRequest($record, $key, $data);
            // A refusal before the handler starts leaves the approval unused.
            $action->authorizeRun($record);
            $action->isApprovedRun = true;
            $action->approvalId = $id;
            $started = true;

            $result = $action->attributeApprovedRun($id, static fn (): mixed => $run($action, $data));
            $reportedOutcome = $action->feedback?->outcome;

            return $result;
        };

        try {
            $result = $key === null && ! $this->requiresRecordLock && ! $this->requiresReadIdentifier && $identifier === null
                ? $this->runInTransaction(fn (): mixed => $execute(clone $this))
                : $this->withCurrentRecord($key, null, $identifier, $execute);

            if ($result instanceof ActionInterrupted) {
                throw $result;
            }
        } catch (Throwable $exception) {
            if ($started) {
                $rounds->finish($id, self::approvalExceptionOutcome($exception));
            }

            throw $exception;
        } finally {
            if (! $started) {
                $rounds->finish($id, null);
            }
        }

        // The API result mapper decides the final outcome after the write commits.
        $rounds->finish($id, match (true) {
            $result instanceof ActionReceipt && $result->outcome === 'accepted' => 'accepted',
            $map !== null => 'unknown',
            default => $reportedOutcome ?? 'success',
        });

        return $result;
    }

    /** @param array<array-key, mixed> $data */
    private function invokeApprovedHandler(int | string | null $key, array $data): mixed
    {
        $result = $this->invokeHandler($key, $data, null);

        // Outside the modal there is no page action to collect the handler's final report.
        if ($this->feedback !== null && ! ($result instanceof ActionReceipt && $result->outcome === 'accepted')) {
            throw $this->feedback;
        }

        return $result;
    }

    private static function approvalExceptionOutcome(Throwable $exception): string
    {
        // Unexpected errors may follow an external effect that survives a rollback.
        return match (true) {
            $exception instanceof ActionInterrupted => $exception->outcome,
            $exception instanceof AuthorizationException, $exception instanceof ValidationException,
            $exception instanceof ActionFailed, $exception instanceof ModelNotFoundException,
            $exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500 => 'failure',
            default => 'unknown',
        };
    }

    /** @internal */
    public function canRunFromTimeline(Context $context): bool
    {
        // A reviewer needn't have permission to submit a request or bypass review.
        return $this->allowsAuthorization($context) && ! parent::isHidden($context) && ! $this->isDisabled($context);
    }

    /**
     * @internal
     *
     * @param  array<array-key, mixed>  $data
     */
    public function applyReviewedChanges(string $id, Model $subject, array $data, ?string $explanation): void
    {
        $approval = $this->getApproval() ?? abort(404);
        abort_unless($approval->isAppliedByReviewer(), 409);
        $rounds = $approval->rounds();
        $key = $subject->getKey();

        if (! is_int($key) && ! is_string($key)) {
            abort(404);
        }
        $result = $this->withCurrentRecord($key, null, null, static function (self $action, Model $record) use ($approval, $subject, $rounds, $key, $id, $data, $explanation): mixed {
            if ($record->getConnection() !== DB::connection()) {
                throw new LogicException('Apply reviewed changes on the approval database.');
            }

            $action->resource?->authorizeViewAny();
            $action->resource?->authorizeView($record);
            $row = $rounds->get($id, lock: true);
            abort_unless($rounds->matchesTarget($row, $record), 404);
            abort_if($rounds->isRequester($row) || ! $approval->canReadFields($record), 403);
            $snapshot = $rounds->snapshot($id);
            $current = $approval->values($record);

            if (array_diff_key($data, $current) !== [] || array_diff_key($current, $data) !== []) {
                abort(422);
            }
            abort_unless($approval->canDecide($snapshot, $record) && $approval->canDecide([...$snapshot, 'input' => $data], $record), 403);

            if ($current !== $approval->values($subject)) {
                throw new EditConflict;
            }
            $action->authorizeRun($record);
            $rounds->decide($id, 'approved', $explanation, [...$snapshot, 'reviewed' => array_intersect_key($data, $current)]);
            $action->isApprovedRun = true;
            $requester = $rounds->participantUser($row->requester);

            // Roll back failed edits to the savepoint without undoing the reviewer's decision.
            try {
                $result = Change::make('approval')->requestedBy($requester)->performedBy(Context::currentUser())->group($id)
                    ->run(static fn (): mixed => $action->runInTransaction(static fn (): mixed => $action->invokeApprovedHandler($key, $data)));
            } catch (Throwable $exception) {
                $result = $exception;
            }
            $rounds->finish($id, match (true) {
                $result instanceof Throwable => self::approvalExceptionOutcome($result),
                $result instanceof ActionReceipt && $result->outcome === 'accepted' => 'accepted',
                default => 'success',
            });

            return $result instanceof Throwable ? $result : null;
        });

        if ($result instanceof Throwable) {
            throw $result;
        }
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>  $data
     * @param  Closure(): void  $verify
     */
    public function runApprovedRecovery(Model $record, string $id, array $data, ?string $explanation, Closure $verify): ?Throwable
    {
        $approval = $this->getApproval() ?? abort(404);
        $rounds = $approval->rounds();
        $key = $record->getKey();

        if (! $this->isRecovery || (! is_int($key) && ! is_string($key)) || $record->getConnection() !== DB::connection() || ! DB::transactionLevel()) {
            abort(409);
        }

        $row = $rounds->get($id, lock: true);
        abort_unless($rounds->matchesTarget($row, $record), 404);
        $snapshot = $rounds->snapshot($row);
        $this->authorizeRun($record);

        if ($approval->isAppliedByReviewer()) {
            abort_if($rounds->isRequester($row) || ! $approval->canReadFields($record) || ! $approval->canDecide($snapshot, $record) || ! $approval->canDecide([...$snapshot, 'input' => $data], $record), 403);
            $rounds->decide($id, 'approved', $explanation, [...$snapshot, 'reviewed' => array_intersect_key($data, $snapshot['input'])]);
        } else {
            $rounds->check($id, $snapshot, lock: true, record: $record);
            $approval->authorizeRequest($record, $key, $data);
            $rounds->reserve($id);
        }

        $action = clone $this;
        $action->checkedRecord = $record;
        $action->isApprovedRun = true;
        $action->approvalId = $id;

        // Keep the decision and outcome even if verification rolls the edit back.
        try {
            DB::transaction(static function () use ($action, $key, $data, $verify): void {
                $action->invokeApprovedHandler($key, $data);
                $verify();
            });
        } catch (Throwable $exception) {
            $rounds->finish($id, self::approvalExceptionOutcome($exception));

            return $exception;
        }
        $rounds->finish($id, 'success');

        return null;
    }

    /** Checks the action's own policy, so an approved run can be refused before it counts as started. */
    protected function authorizeRun(?Model $record): void {}

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    private function attributeApprovedRun(string $id, Closure $callback): mixed
    {
        // Record history groups the run's writes under its round. A change the caller started takes precedence.
        if (app(CurrentChange::class)->change !== null) {
            return $callback();
        }

        return Change::make('approval')->performedBy(Context::currentUser())->group($id)->run($callback);
    }
}
