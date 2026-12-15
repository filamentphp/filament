<?php

namespace Filament\Actions\Concerns;

use Closure;
use Filament\Actions\ActionInterrupted;
use Filament\Actions\ActionResult;
use Filament\Context;
use Filament\Schemas\Method;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use LogicException;

trait RunsActions
{
    protected bool | string | Closure $authorization = true;

    protected int | Closure | null $rateLimit = null;

    protected int $decaySeconds = 60;

    protected bool | Closure $usesDatabaseTransaction = false;

    protected ?Closure $before = null;

    protected ?Closure $after = null;

    protected bool $validatesParentForm = false;

    /** @var array{action: string, arguments?: object} | null */
    protected ?array $replacement = null;

    public function authorize(bool | string | Closure $condition = true): static
    {
        $this->authorization = $condition;

        return $this;
    }

    public function isAuthorized(Context $context): bool
    {
        if (is_string($this->authorization)) {
            return Gate::allows($this->authorization, $context->getSubject() ?? $context->getSubjectType() ?? []);
        }

        $response = $this->evaluate($this->authorization, $context);

        return $response instanceof Response ? $response->allowed() : $response === true;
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
        throw new ActionInterrupted('halt', $shouldRollBackDatabaseTransaction);
    }

    public function cancel(bool $shouldRollBackDatabaseTransaction = true): never
    {
        throw new ActionInterrupted('cancel', $shouldRollBackDatabaseTransaction);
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

        return $this->action->isWriting() ? Method::write($this->execute(...)) : Method::make($this->execute(...));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<array-key, mixed>  $data
     */
    protected function execute(Context $context, array $arguments, array $data = []): mixed
    {
        if ($this->validatesParentForm && $context->getParentData() === null) {
            throw new LogicException('validateParentForm() requires a writing action inside a form.');
        }

        $context = $context->withArguments($arguments);
        // A schema action may serve multiple invocations. Only this invocation's hooks and handler share its replacement.
        $action = clone $this;
        $action->replacement = null;
        $parameters = ['action' => $action, 'data' => $data, 'parentData' => $context->getParentData()];
        $maxAttempts = $this->rateLimit instanceof Closure ? $action->evaluate($this->rateLimit, $context->inside(''), $parameters) : $this->rateLimit;

        if ($maxAttempts !== null) {
            $request = $context->request;
            $user = $request->user();
            $identity = $user instanceof Authenticatable ? $user->getAuthIdentifier() : $request->ip();
            $key = 'filament:action:' . hash('sha256', serialize([$request->path(), $context->getComponentDefinitionPath(), $identity]));
            abort_if(RateLimiter::increment($key, $this->decaySeconds) > $maxAttempts, 429);
        }

        $run = static function () use ($action, $context, $arguments, $parameters): mixed {
            $action->evaluate($action->before, $context, $parameters);
            $result = $action->action?->call($context, $arguments, $action, $parameters);
            $action->evaluate($action->after, $context, [...$parameters, 'result' => $result]);

            return $action->replacement === null ? $result : new ActionResult($result, $action->replacement);
        };

        if ($this->usesDatabaseTransaction === false || ! $action->evaluate($this->usesDatabaseTransaction, $context->inside(''), $parameters)) {
            return $run();
        }

        $result = DB::transaction(static function () use ($run): mixed {
            try {
                return $run();
            } catch (ActionInterrupted $interruption) {
                if ($interruption->rollBack) {
                    throw $interruption;
                }

                return $interruption;
            }
        });

        return $result instanceof ActionInterrupted ? throw $result : $result;
    }
}
