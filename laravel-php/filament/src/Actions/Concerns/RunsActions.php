<?php

namespace Filament\Actions\Concerns;

use Closure;
use Filament\Actions\ActionFailed;
use Filament\Actions\ActionInterrupted;
use Filament\Actions\ActionReceipt;
use Filament\Actions\ActionReceipts;
use Filament\Actions\ActionResult;
use Filament\Actions\ApprovalConflict;
use Filament\Actions\RecordAction;
use Filament\Actions\StaleRecord;
use Filament\Context;
use Filament\Localization;
use Filament\Notifications\Notification;
use Filament\Schemas\Method;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use LogicException;
use Throwable;

trait RunsActions
{
    protected bool | string | Closure $authorization = true;

    protected int | Closure | null $rateLimit = null;

    protected int $decaySeconds = 60;

    protected bool | Closure $usesDatabaseTransaction = false;

    protected ?Closure $before = null;

    protected ?Closure $after = null;

    protected bool $validatesParentForm = false;

    protected bool | Closure $canAccessTableFilters = false;

    protected ?ActionInterrupted $feedback = null;

    protected ?ActionReceipt $formReceipt = null;

    private ?Throwable $rejection = null;

    /** @var array{action: string, arguments?: object} | null */
    protected ?array $replacement = null;

    public function authorize(bool | string | Closure $condition = true): static
    {
        $this->authorization = $condition;

        return $this;
    }

    public function isAuthorized(Context $context): bool
    {
        if ($this->approval?->isAppliedByReviewer()) {
            try {
                $record = $this->resolveHandlerRecord(null, $context);
            } catch (ModelNotFoundException) {
                return false;
            }
            $approval = $this->getApproval();
            $key = $this->pageActionKey($context);

            if (! $approval?->canReadFields($record) || (! $approval->canRunDirectly($record, $key) && ! $approval->canRequest($record, $key, []))) {
                return false;
            }
        }

        return $this->allowsAuthorization($context);
    }

    /** Evaluates `authorize()` alone, without the checks an action type adds. */
    protected function allowsAuthorization(Context $context): bool
    {
        return $this->getActionAuthorizationResponse($context)->allowed();
    }

    protected function getActionAuthorizationResponse(Context $context): Response
    {
        if (is_string($this->authorization)) {
            return Gate::forUser(Context::currentUser())->inspect($this->authorization, $context->getSubject() ?? $context->getSubjectType() ?? []);
        }

        $response = $this->evaluate($this->authorization, $context);

        return $response instanceof Response ? $response : ($response === true ? Response::allow() : Response::deny());
    }

    public function isHidden(Context $context): bool
    {
        return ! $this->isAuthorized($context) || parent::isHidden($context);
    }

    public function rateLimit(int | Closure | null $maxAttempts, int $decaySeconds = 60): static
    {
        $this->rateLimit = $maxAttempts;
        $this->decaySeconds = $decaySeconds;

        return $this;
    }

    public function databaseTransaction(bool | Closure $condition = true): static
    {
        $this->usesDatabaseTransaction = $condition;

        return $this;
    }

    public function validateParentForm(bool $condition = true): static
    {
        $this->validatesParentForm = $condition;

        return $this;
    }

    public function shouldValidateParentForm(): bool
    {
        return $this->validatesParentForm;
    }

    public function accessTableFilters(bool | Closure $condition = true): static
    {
        $this->canAccessTableFilters = $condition;

        return $this;
    }

    public function before(?Closure $callback): static
    {
        $this->before = $callback;

        return $this;
    }

    public function after(?Closure $callback): static
    {
        $this->after = $callback;

        return $this;
    }

    public function halt(bool $shouldRollBackDatabaseTransaction = true): never
    {
        // A halt shows a reported failure's message, such as one from a create action's `before()`.
        $message = $this->feedback?->outcome === 'failure' ? $this->feedback->getMessage() : '';

        throw new ActionInterrupted('halt', $shouldRollBackDatabaseTransaction, $message);
    }

    public function cancel(bool $shouldRollBackDatabaseTransaction = true): never
    {
        throw new ActionInterrupted('cancel', $shouldRollBackDatabaseTransaction);
    }

    public function success(): void
    {
        $this->feedback = null;
    }

    public function failure(string $message): void
    {
        $this->feedback = new ActionInterrupted('failure', false, $message);
    }

    public function partialSuccess(string $message): void
    {
        $this->feedback = new ActionInterrupted('partialSuccess', false, $message);
    }

    public function unknown(string $message): void
    {
        $this->feedback = new ActionInterrupted('unknown', false, $message);
    }

    /** @param array<string, mixed> $arguments */
    public function replace(string $action, array $arguments = []): void
    {
        if ($action === '') {
            throw new LogicException('A replacement action key cannot be empty.');
        }

        $this->replacement = ['action' => $action, ...($arguments === [] ? [] : ['arguments' => (object) $arguments])];
    }

    protected function actionMethod(): ?Method
    {
        if ($this->action === null) {
            return null;
        }

        return $this->action->isWriting() ? Method::write($this->execute(...), $this->action->settlesUpdates) : Method::make($this->execute(...));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<array-key, mixed>  $data
     */
    protected function execute(Context $context, array $arguments, array $data = []): mixed
    {
        abort_if($this->approval === null && isset($arguments['approvalId']), 409);

        if ($this->handler !== null) {
            $this->ensureRegistered?->__invoke($context);
            // A delayed retry must not fall through to an ordinary write.
            abort_if(! $this->isRetryable() && isset($arguments['requestId']), 409);

            if ($this->approval !== null || $this->requiresRecordLock || $this->requiresReadIdentifier || array_key_exists('readIdentifier', $arguments)) {
                $identifier = array_key_exists('readIdentifier', $arguments)
                    ? (is_string($arguments['readIdentifier']) ? $arguments['readIdentifier'] : '')
                    : null;
                unset($arguments['readIdentifier']);

                try {
                    if ($this->approval !== null || $this->isRetryable()) {
                        return $this->executeChecked($context, $arguments, $data, $identifier);
                    }

                    return $this->withCurrentRecord(null, $context, $identifier, static fn (self $action): mixed => $action->executeChecked($context, $arguments, $data));
                } catch (StaleRecord $exception) {
                    throw new ActionInterrupted('failure', true, $exception->getMessage());
                }
            }
        }

        return $this->executeChecked($context, $arguments, $data);
    }

    /** @param array<array-key, mixed> $data */
    protected function claimPageReceipt(int | string | null $target, array $data, mixed $requestId, ?string $identifier = null, ?string $approvalId = null): ?ActionReceipt
    {
        if (! is_string($requestId)) {
            abort(422);
        }

        [$receipt, $fresh] = $this->claimReceipt($target, $data, $requestId, $identifier, approvalId: $approvalId);

        if ($fresh) {
            return $receipt;
        }

        $outcome = $this->result($requestId)->outcome;

        return match ($outcome) {
            'success' => null,
            'accepted' => throw new ActionInterrupted('accepted', false, requestId: $requestId),
            'halt', 'cancel' => throw new ActionInterrupted($outcome, false),
            'failure' => throw new ActionInterrupted('failure', false, Localization::get('filament-actions::action.errors.failure')),
            'partialSuccess' => throw new ActionInterrupted('partialSuccess', false, Localization::get('filament-actions::action.errors.partial_success')),
            default => throw new ActionInterrupted('unknown', false, Localization::get('filament-actions::action.errors.unknown')),
        };
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<array-key, mixed>  $data
     */
    private function executeChecked(Context $context, array $arguments, array $data, ?string $identifier = null): mixed
    {
        if ($this->validatesParentForm && $context->getParentData() === null) {
            throw new LogicException('validateParentForm() requires a writing action inside a form.');
        }

        $context = $context->withArguments($arguments);
        // Only this invocation's hooks and handler share feedback and replacement.
        $action = clone $this;
        $action->replacement = null;
        $action->feedback = null;
        $parameters = ['action' => $action, 'data' => $data, 'parentData' => $context->getParentData()];

        if ($context->evaluateBoolean($this->canAccessTableFilters, $action, parameters: $parameters)) {
            $parameters['tableFilters'] = $context->getTable()->resolveTableFilters($context);
        }

        $maxAttempts = $this->rateLimit instanceof Closure ? $action->evaluate($this->rateLimit, $context->inside(''), $parameters) : $this->rateLimit;

        if ($maxAttempts !== null) {
            $request = $context->request;
            $user = $request->user();
            $identity = $user instanceof Authenticatable ? $user->getAuthIdentifier() : $request->ip();
            $key = 'filament:action:' . hash('sha256', serialize([$request->path(), $context->getComponentDefinitionPath(), $identity]));
            abort_if(RateLimiter::increment($key, $this->decaySeconds) > $maxAttempts, 429);
        }

        $receipt = null;
        $target = null;
        $requestId = null;
        $approvalId = null;

        if (($approval = $action->getApproval()) !== null) {
            $target = $action->pageActionKey($context);
            $approvalId = $arguments['approvalId'] ?? null;
            $previous = $arguments['previousApprovalId'] ?? null;

            if (($approvalId !== null && ! is_string($approvalId)) || ($previous !== null && ! is_string($previous))) {
                abort(422);
            }

            $record = $approvalId === null && $target !== null
                ? $action->resolveHandlerRecord($target, null)
                : null;

            if ($approvalId === null && (! $approval->canRunDirectly($record, $target) || $approval->isRequiredFor($record, $target, $data))) {
                // Submitting again replaces the requester's open request, so an earlier approval stops being current.
                $action->requestApproval($target, $data, $previous === null ? $approval->findOpenRequest($target) : $approval->find($previous), $identifier);
                Notification::make('filament:approval-requested')->title(Localization::get('filament-actions::approval.notifications.requested.title'))->success()->send();

                // The action hasn't run, so close the modal without its success feedback or redirect.
                throw new ActionInterrupted('cancel', false);
            }
        }

        if ($this->isRetryable()) {
            $requestId = $arguments['requestId'] ?? null;

            if (! is_string($requestId)) {
                abort(422);
            }

            $target = $action->pageActionKey($context);
            $receipt = $this->formReceipt ?? $action->claimPageReceipt($target, $data, $requestId, $identifier, $approvalId);

            if ($receipt === null) {
                return null;
            }
        }

        $started = false;
        $handlerResult = null;
        $run = static function (self $action) use ($context, $arguments, $parameters, $receipt, $requestId, $target, $approvalId, &$started, &$handlerResult): mixed {
            $parameters['action'] = $action;
            $isShared = $action->handler !== null;

            if ($isShared && $action instanceof RecordAction) {
                $result = $action->invokeHandler($target, $parameters['data'], $context, $receipt, $started);
                $handlerResult = $result;
            } else {
                $action->evaluate($action->before, $context, $parameters);
                $started = true;
                // An approved run targets the approved record, not the page's subject.
                $result = $receipt === null && $approvalId === null
                    ? $action->action?->call($context, $arguments, $action, $parameters)
                    : $action->invokeHandler($target, $parameters['data'], null, $receipt);
                $handlerResult = $result;
                $action->evaluate($action->after, $context, [...$parameters, 'result' => $result]);
            }

            if ($isShared && $result instanceof ActionReceipt && $result->outcome === 'accepted') {
                return new ActionInterrupted('accepted', false, requestId: $requestId ?? $result->id);
            }

            if ($action->feedback !== null) {
                return $action->feedback;
            }

            // Shared handlers can return full models. Only the server-side hook sees them.
            if ($isShared) {
                $result = null;
            }

            return $action->replacement === null ? $result : new ActionResult($result, $action->replacement);
        };

        $finishing = false;

        try {
            try {
                if ($action->approval !== null) {
                    $result = $action->runApproved($target, $data, $identifier, $approvalId, $run);
                } elseif ($identifier !== null || ($receipt !== null && ($this->requiresRecordLock || $this->requiresReadIdentifier))) {
                    $result = $action->withCurrentRecord($target, null, $identifier, $run);
                } elseif ($this->usesDatabaseTransaction !== false && $action->evaluate($this->usesDatabaseTransaction, $context->inside(''), $parameters)) {
                    $result = $action->runInTransaction(static fn (): mixed => $run($action));
                } else {
                    $result = $run($action);
                }
            } catch (ActionFailed | ApprovalConflict | StaleRecord $exception) {
                if (! $exception instanceof ActionFailed && ($started || $receipt === null)) {
                    throw $exception;
                }

                if ($exception instanceof ActionFailed && ! $action instanceof RecordAction) {
                    throw $exception;
                }

                if ($receipt !== null) {
                    $finishing = true;
                    app(ActionReceipts::class)->settle($receipt->id, 'failure');
                    $receipt = null;
                }

                $result = new ActionInterrupted('failure', true, $exception->getMessage());
            } catch (ActionInterrupted $interruption) {
                if ($interruption->outcome === 'unknown' && $handlerResult instanceof ActionReceipt && $handlerResult->outcome === 'accepted') {
                    $finishing = true;
                    app(ActionReceipts::class)->unknown($handlerResult->id);
                }

                $result = $interruption;
            }

            if ($receipt !== null && $started && $result instanceof ActionInterrupted && in_array($result->outcome, ['halt', 'cancel'], true)) {
                $result = new ActionInterrupted('unknown', false, Localization::get('filament-actions::action.errors.unknown'));
            }

            $finishing = true;

            if ($receipt !== null && ! $action->finishReceipt($receipt, $handlerResult, $result instanceof ActionInterrupted ? $result->outcome : 'success')) {
                throw new LogicException('The action receipt was already resolved.');
            }
        } catch (Throwable $exception) {
            // In debug mode, an error from the action that Laravel would report surfaces instead of the unknown outcome, and the receipt stays unknown.
            if ($receipt === null || (! $finishing && app()->hasDebugModeEnabled() && app(ExceptionHandler::class)->shouldReport($exception))) {
                throw $exception;
            }

            report($exception);

            throw new ActionInterrupted('unknown', false, Localization::get('filament-actions::action.errors.unknown'));
        }

        if ($result instanceof ActionInterrupted) {
            throw $result;
        }

        if ($action->action?->isWriting()) {
            // A later form hook or render can fail after this write is permanent.
            $context->request->attributes->set('filament.actionFeedback', ['outcome' => 'unknown', 'message' => Localization::get('filament-actions::action.errors.unknown')]);
        }

        return $result;
    }

    protected function runInTransaction(Closure $run, ?ConnectionInterface $connection = null): mixed
    {
        $result = null;

        try {
            return ($connection ?? DB::connection())->transaction(function () use ($run, &$result): mixed {
                try {
                    return $result = $run();
                } catch (Throwable $exception) {
                    // A whole selection must roll back together, even on a non-rolling halt.
                    if ($exception instanceof ActionInterrupted && ! $exception->rollBack && ! ($this->isBulk && $this->bulkHandler !== null)) {
                        return $exception;
                    }

                    $this->rejection = $exception;

                    throw $exception;
                }
            });
        } catch (Throwable $exception) {
            // A commit listener can throw the same type after the write is permanent.
            if ($exception === $this->rejection) {
                throw $exception;
            }

            if ($result instanceof ActionReceipt && $result->outcome === 'accepted') {
                app(ActionReceipts::class)->unknown($result->id);
            }

            report($exception);

            throw new ActionInterrupted('unknown', false, Localization::get('filament-actions::action.errors.unknown'));
        }
    }
}
