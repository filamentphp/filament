<?php

namespace Filament\Actions\Concerns;

use Closure;
use Filament\Actions\ActionReceipt;
use Filament\Actions\ActionReceipts;
use Filament\Actions\ApprovalConflict;
use Filament\Actions\ApprovalRequest;
use Filament\Actions\DeleteOrRestoreAction;
use Filament\Actions\Files\FileAction;
use Filament\Actions\Files\StartFile;
use Filament\Actions\ParentRelationship;
use Filament\Actions\StaleRecord;
use Filament\Context;
use Filament\Localization;
use Filament\Resources\Api;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use LogicException;
use stdClass;
use Throwable;

trait HasActionReceipts
{
    protected bool $isRetryable = false;

    protected ?Closure $authorizeResultUsing = null;

    protected ?Closure $resultDataUsing = null;

    private ?string $registeredName = null;

    /** @var (Closure(): ActionReceipt) | null */
    private ?Closure $acceptWork = null;

    protected bool $isBulk = false;

    public function accept(): ActionReceipt
    {
        $accept = $this->acceptWork ?? throw new LogicException('Call `accept()` once inside a registered action handler.');
        $this->acceptWork = null;

        return $accept();
    }

    public function retryable(bool $condition = true): static
    {
        $this->ensureReceiptConfigurable();
        $this->isRetryable = $condition;

        return $this;
    }

    public function isRetryable(): bool
    {
        return $this->isRetryable;
    }

    /** @internal */
    public function ensureReceiptConfiguration(): void
    {
        if ($this->isRetryable() && ($this->authorizeResultUsing === null || $this->handler === null)) {
            throw new LogicException('Retryable actions require a handler and explicit result authorization.');
        }
    }

    public function authorizeResultUsing(?Closure $callback): static
    {
        $this->ensureReceiptConfigurable();
        $this->authorizeResultUsing = $callback;

        return $this;
    }

    public function resultDataUsing(?Closure $callback): static
    {
        $this->ensureReceiptConfigurable();
        $this->resultDataUsing = $callback;

        return $this;
    }

    private function ensureReceiptConfigurable(): void
    {
        if ($this->registeredName !== null) {
            throw new LogicException('Configure receipts on the registered action, not a copy.');
        }
    }

    private function pageActionKey(Context $context): int | string | null
    {
        $model = $this->resource?->getModel();

        if ($model === null || ! $this->hasRecordParameter()) {
            return null;
        }

        $subject = $context->getSubject();
        $key = $subject instanceof $model && $subject->exists ? $subject->getKey() : null;

        if (! is_int($key) && ! is_string($key)) {
            abort(404);
        }

        // An approval or receipt keeps only the key, so check the bound record's identity first.
        if ($this->requiresRecordLock || $context->getResolvedComponent()?->isRecordAction()) {
            $this->resolveHandlerRecord(null, $context);
        }

        return $key;
    }

    /** @param array<array-key, mixed> $data */
    public function attempt(int | string | null $key, array $data, string $requestId, ?string $readIdentifier = null, ?ApprovalRequest $approval = null): ActionReceipt
    {
        [$receipt, $fresh] = $this->claimReceipt($key, $data, $requestId, $readIdentifier, approvalId: $approval?->id);

        if ($fresh) {
            $started = false;
            $reportedOutcome = null;
            $run = static function (self $action) use ($key, $data, $receipt, &$started, &$reportedOutcome): mixed {
                $started = true;
                $result = $action->invokeHandler($key, $data, null, $receipt);
                $reportedOutcome = $action->feedback?->outcome;

                return $result;
            };

            try {
                $result = match (true) {
                    $this->approval !== null => $this->runApproved($key, $data, $readIdentifier, $approval?->id, $run, reportedOutcome: $reportedOutcome),
                    $this->requiresRecordLock || $this->requiresReadIdentifier || $readIdentifier !== null => $this->withCurrentRecord($key, null, $readIdentifier, $run),
                    default => $run(clone $this),
                };
            } catch (Throwable $exception) {
                // Nothing ran when the approval or the record check refused the attempt.
                if (! $started && ($exception instanceof StaleRecord || $this->approval !== null || $this->checkRecordUsing !== null)) {
                    app(ActionReceipts::class)->settle($receipt->id, 'failure');
                }

                throw $exception;
            }

            $this->finishReceipt($receipt, $result, $reportedOutcome ?? 'success');
        }

        return $this->result($requestId);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<array-key, mixed> | null  $approved
     * @param  Closure(self, Model): mixed | null  $map
     * @return array{ActionReceipt, bool}
     */
    private function claimReceipt(int | string | null $key, array $data, string $requestId, ?string $readIdentifier, ?string $approvalId = null, ?array $approved = null, ?Closure $map = null): array
    {
        if (! $this->isRetryable()) {
            throw new LogicException('This action does not support safe retries.');
        }

        $resource = $this->receiptResource();
        $identity = $this->receiptIdentity($resource);
        $identity['target'] = $key === null ? null : (string) $key;
        $receipts = app(ActionReceipts::class);
        $record = $this->authorizeReceipt($resource, $key, $requestId, $data);

        $approval = $this->getApproval();

        if ($approval !== null && $approvalId === null) {
            throw_unless($approval->canRunDirectly($record, $key), ApprovalConflict::class, Localization::get('filament-actions::approval.errors.required'));
        } elseif ($approval !== null) {
            throw_if($approval->isAppliedByReviewer(), ApprovalConflict::class, Localization::get('filament-actions::approval.errors.review_and_apply'));
            // The round keeps the record version the requester saw, so callers don't have to repeat it.
            $readIdentifier ??= $approval->rounds()->snapshot($approvalId)['readIdentifier'];
            $approval->rounds()->check($approvalId, $approval->snapshot($key, $approved ?? $data, $readIdentifier), record: $record);
            $approval->authorizeRequest($record, $key, $approved ?? $data);
            $identity['approval'] = $approvalId;

            // A used approval can only replay an existing attempt.
            if ($approval->rounds()->get($approvalId)->outcome !== null && rescue(static fn (): array => $receipts->find($identity['scope'], $requestId), report: false) === null) {
                throw new ApprovalConflict(Localization::get('filament-actions::approval.errors.unavailable'));
            }
        } else {
            abort_if($approvalId !== null, 409);
        }

        if ($key !== null && $record === null) {
            [$existing] = $receipts->find($identity['scope'], $requestId);
            abort_if(in_array($existing->outcome, ['unknown', 'accepted'], true), 404);
        }

        $fingerprint = [$map !== null, $readIdentifier, $data];

        if ($approval?->hasInputCondition()) {
            $input = $data;

            if ($map !== null) {
                // A retry may have the same wire input but map to different handler data.
                $input = $map(clone $this, $record ?? abort(404));

                if (! is_array($input)) {
                    abort(422);
                }

                $fingerprint[] = $input;
            }

            if ($approvalId === null) {
                throw_if($approval->isRequiredFor($record, $key, $input), ApprovalConflict::class, Localization::get('filament-actions::approval.errors.required'));
            } elseif ($map !== null) {
                $approval->rounds()->check($approvalId, $approval->snapshot($key, $input, $readIdentifier), record: $record);
            }
        }

        return $receipts->claim($identity, $fingerprint, $requestId);
    }

    private function finishReceipt(ActionReceipt $receipt, mixed $result, string $outcome = 'success'): bool
    {
        if ($result instanceof ActionReceipt && $result->outcome === 'accepted' && $result->id === $receipt->id) {
            return true;
        }

        if (in_array($outcome, ['halt', 'cancel'], true)) {
            return app(ActionReceipts::class)->settle($receipt->id, $outcome);
        }

        if ($outcome === 'unknown') {
            return true;
        }

        $projection = $this->resultDataUsing === null ? [] : app()->call($this->resultDataUsing, ['result' => $result]);

        if (! is_array($projection) || array_filter(array_keys($projection), is_int(...)) !== []) {
            throw new LogicException('Action results must be an array of named values.');
        }

        /** @var array<string, mixed> $projection */
        return app(ActionReceipts::class)->settle($receipt->id, $outcome, $projection);
    }

    /** @internal */
    public function hasResultAuthorization(): bool
    {
        return $this->authorizeResultUsing !== null;
    }

    public function result(string $requestId): ActionReceipt
    {
        return $this->resolveResult($requestId, null);
    }

    /** @internal */
    public function resolveResult(string $requestId, ?Api $api, ?Context $row = null, ?Context $page = null): ActionReceipt
    {
        $identity = $this->acceptedReceiptIdentity($page);
        [$receipt, $stored] = app(ActionReceipts::class)->find($identity['scope'], $requestId);
        abort_unless($stored['action'] === $identity['action'] && $stored['resource'] === $identity['resource'], 404);
        abort_unless(($stored['mount'] ?? null) === ($identity['mount'] ?? null), 404);
        $key = $stored['target'];

        if ($identity['resource'] === null) {
            abort_unless($key === null && $api === null && $row === null, 404);
            $this->authorizeReceiptResult(null, null, $requestId, null);

            return $receipt;
        }

        $resource = $this->resource ?? abort(404);

        if (! is_string($key) && $key !== null) {
            abort(404);
        }

        if ($row !== null) {
            $table = $row->wireRequest->table ?? null;

            if (! $table instanceof stdClass) {
                abort(404);
            }

            // A duplicate link's table key identifies the pivot, not the receipt target.
            $subject = $row->getSubject();
            $target = $subject instanceof Model ? $subject->getKey() : ($table->key ?? null);
            abort_unless((is_string($target) || is_int($target)) && $key === (string) $target, 404);
        }

        $record = $this->authorizeReceipt($resource, $key, $requestId, null, $row);

        $approval = $this->getApproval();

        if ($approval !== null && ! is_string($stored['approval'] ?? null)) {
            abort_unless($approval->canRunDirectly($record, $key), 403);
        } elseif ($approval !== null) {
            $rounds = $approval->rounds();
            $rounds->check($stored['approval'], record: $record);
            $approval->authorizeRequest($record, $key, $rounds->snapshot($stored['approval'])['input']);
        }

        $data = $receipt->data;

        if (($key !== null) || ($api !== null)) {
            $data = $record === null || $data === [] ? [] : $resource->filterActionResult($record, $data, $api);
        }

        return new ActionReceipt($requestId, $receipt->outcome, $data);
    }

    private function receiptResource(): Resource
    {
        $this->ensureRegistered?->__invoke(null);

        if ($this->authorizeResultUsing === null || $this->handler === null || $this->resource === null || $this->registeredName === null) {
            throw new LogicException('Receipts require a registered resource handler with explicit result authorization.');
        }

        return $this->resource;
    }

    /** @return array{scope: array<string, mixed>, action: ?string, resource: ?string, mount?: string} */
    private function acceptedReceiptIdentity(?Context $page): array
    {
        if ($page === null || ! $this instanceof FileAction || $this->handler !== StartFile::class || $this->isRetryable() || $this->authorizeResultUsing === null) {
            return $this->receiptIdentity($this->receiptResource());
        }

        $identity = $this->getRegistration() === null
            ? ['scope' => $this->receiptScope(), 'resource' => null, 'action' => $this->getKey()]
            : $this->receiptIdentity($this->receiptResource());

        return [...$identity, 'mount' => $this->fileMount($page)];
    }

    /** @return array{scope: array<string, mixed>, action: ?string, resource: string} */
    private function receiptIdentity(Resource $resource): array
    {
        return [
            'scope' => [
                ...$this->receiptScope(),
                ...($this->parentRelationship === null ? [] : ['parent' => $this->parentRelationship->identity($resource)]),
            ],
            'resource' => $resource->getSlug(),
            'action' => $this->registeredName,
        ];
    }

    /** @return array<string, mixed> */
    private function receiptScope(): array
    {
        $user = Context::currentUser() ?? throw new AuthenticationException;
        $tenant = request()->attributes->get('filament.tenant');
        $identifier = $user->getAuthIdentifier();

        if ((! is_int($identifier) && ! is_string($identifier)) || blank($identifier)) {
            throw new AuthenticationException;
        }

        return [
            'requester' => [Auth::getDefaultDriver(), $user instanceof Model ? $user->getMorphClass() : $user::class, (string) $identifier],
            'panel' => request()->route('filamentPanel'),
            'tenant' => $tenant instanceof Model ? [$tenant->getMorphClass(), $tenant->getKey()] : null,
        ];
    }

    /** @param array<array-key, mixed> | null $data */
    private function authorizeReceipt(Resource $resource, int | string | null $key, string $requestId, ?array $data, ?Context $row = null): ?Model
    {
        // Building the scoped query also verifies tenancy for recordless actions.
        $subject = $row?->getSubject();
        $query = $resource->scopedQuery(withTrashed: $this->requiresTrashedRecord || ($this instanceof DeleteOrRestoreAction && $subject instanceof Model));

        if ($data !== null && $query->getConnection()->transactionLevel() !== 0) {
            throw new LogicException('Start a retryable action outside the resource transaction.');
        }

        $query->useWritePdo();
        $record = $key === null ? null : $query->whereKey($key)->first();

        // A row can stay visible after deletion or restoration. Verify its identity before discarding its data.
        if ($subject !== null) {
            abort_unless($subject instanceof Model && $subject->is($record), 404);
        }

        if ($this instanceof DeleteOrRestoreAction && $record !== null && Resource::isRecordTrashed($record) !== $this->requiresTrashedRecord) {
            $record = null;
        }

        abort_if($row !== null && $subject === null && $record !== null, 404);

        if ($this->parentRelationship !== null && $record !== null) {
            ParentRelationship::requireMember($row ?? app(Context::class, ['request' => request()]), $this->parentRelationship->resolve($resource), $record, lock: false);
        }

        if ($this->approval !== null) {
            $resource->authorizeViewAny();

            if ($record !== null) {
                $resource->authorizeView($record);
            }
        }
        $this->authorizeReceiptResult($record, $key, $requestId, $data);

        return $record;
    }

    /** @param array<array-key, mixed> | null $data */
    private function authorizeReceiptResult(?Model $record, int | string | null $key, string $requestId, ?array $data): void
    {
        $decision = app()->call($this->authorizeResultUsing ?? throw new AuthorizationException, [
            'user' => Context::currentUser(),
            'record' => $record,
            'key' => $key,
            'requestId' => $requestId,
            'data' => $data,
        ]);

        if ($decision instanceof Response) {
            $decision->authorize();
        } elseif ($decision !== true) {
            throw new AuthorizationException;
        }
    }
}
