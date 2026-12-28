<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Inspection;
use Filament\Localization;
use Filament\Panel;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Subject;
use Filament\Subject\SubjectScope;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;

/** @internal */
abstract class ResourceAction extends Action
{
    protected ?Closure $using = null;

    protected bool $refreshesRecord = false;

    abstract protected function resourceAuthorizationResponse(Resource $resource, ?Model $record): Response;

    /** @internal */
    public function requiresExistingRecord(): bool
    {
        return $this->refreshesRecord || $this->requiresRecordLock;
    }

    public function using(?Closure $using): static
    {
        $this->using = $using;

        return $this;
    }

    protected function inspectHandler(): array
    {
        return $this->using === null ? parent::inspectHandler() : Inspection::unknown('The using() callback runs its own checks and writes.');
    }

    protected function resource(): Resource
    {
        return $this->resource ?? throw new LogicException("Register action [{$this->key}] on a resource first.");
    }

    protected function pageRecordKey(Context $context): ?string
    {
        $key = $context->request->route('record');
        $slug = $context->request->route('filamentPage');

        if (! is_string($key) || ! is_string($slug)) {
            return null;
        }

        $page = Panel::fromRequest($context->request)->getPage($slug);

        return $page instanceof Page && $page->getResource() === $this->resource() ? $key : null;
    }

    public function bindSubjectContext(Context $context, string $address): Context
    {
        $context = parent::bindSubjectContext($context, $address);

        if (! $this->requiresExistingRecord()) {
            return $context;
        }

        $resource = $this->resource();

        if ($this->subjectBinding !== null || $context->getSubjectScope() !== null) {
            $isRecordAction = $context->getResolvedComponent()?->isRecordAction();

            if (! $this->refreshesRecord || ($isRecordAction && $context->getSubjectScope()?->resource === $resource)) {
                return $context;
            }

            $record = $context->getSubject();
            $model = $resource->getModel();

            if (! $record instanceof $model || ! $record->exists || ! Context::currentUser() || ! $resource->canViewAny()) {
                return $context->withSubjectScope(null);
            }

            $key = $record->getKey();

            if (! is_int($key) && ! is_string($key)) {
                return $context->withSubjectScope(null);
            }

            try {
                $fresh = $resource->resolveActionRecord($key);
            } catch (ModelNotFoundException) {
                return $context->withSubjectScope(null);
            }

            if ($isRecordAction && ! $record->is($fresh)) {
                return $context->withSubjectScope(null);
            }

            return $context->withSubjectScope(new SubjectScope($model, $fresh, $context->getSubjectScope()?->parent));
        }

        if (($key = $this->pageRecordKey($context)) === null) {
            return $context;
        }

        return Subject::related($resource->getModel(), static function () use ($resource, $key): ?Model {
            if (! Context::currentUser() || ! $resource->canViewAny()) {
                return null;
            }

            return $resource->resolveRecordRouteBinding($key);
        }, $this)->resolve($context, $address);
    }

    protected function getRecordTitle(Context $context): string
    {
        $resource = $this->resource();
        $record = $context->getSubject();
        $attribute = $resource->getRecordTitleAttribute();
        $title = $record instanceof Model && $attribute !== null && $resource->canReadFormAttribute($record, $attribute) ? $record->getAttribute($attribute) : null;

        return is_scalar($title) && filled($title) ? (string) $title : $resource->getTitleCaseModelLabel();
    }

    public function isAuthorized(Context $context): bool
    {
        $resource = $this->resource();

        if (! Context::currentUser() || ! $resource->canViewAny()) {
            return false;
        }

        $record = null;

        if ($this->requiresExistingRecord()) {
            $record = $context->getSubject();
            $model = $resource->getModel();

            // A successful delete or restore makes the original target unavailable for a retry.
            if (($context->wireRequest->method ?? null) === 'actionResult' && $this->hasResultAuthorization()) {
                if ($record === null || ($record instanceof $model && Resource::isRecordTrashed($record) !== $this->requiresTrashedRecord)) {
                    return parent::isAuthorized($context);
                }
            }

            if (! $record instanceof $model || ! $record->exists) {
                return false;
            }
        }

        return $this->resourceAuthorizationResponse($resource, $record)->allowed() && parent::isAuthorized($context);
    }

    protected function authorizeRun(?Model $record): void
    {
        $resource = $this->resource();
        $resource->authorizeViewAny();
        $this->resourceAuthorizationResponse($resource, $record)->authorize();
    }

    protected function invokeHandler(int | string | null $key, mixed $data, ?Context $context, ?ActionReceipt $receipt = null, bool &$started = false): mixed
    {
        $user = Context::currentUser() ?? throw new AuthenticationException;
        $resource = $this->resource();
        $record = $this->checkedRecord;

        if ($this->handler === null || ($this->requiresRecordLock !== ($record !== null)) || ($record === null && $key !== null)) {
            throw new LogicException("Invalid target for action [{$this->key}].");
        }

        $this->authorizeRun($record);

        $isPage = $context !== null;
        $context ??= app(Context::class, ['request' => request()]);

        if ($record !== null) {
            $context = $context->withSubjectScope(new SubjectScope($record::class, $record, $context->getSubjectScope()?->parent));
        }

        $parameters = [
            'action' => $this,
            'resource' => $resource,
            'record' => $record,
            'user' => $user,
            'data' => $data,
            'parentData' => $context->getParentData(),
            'receiptId' => $receipt?->id,
        ];
        $result = $this->process($context, $parameters, $started, $receipt);

        if (! $isPage && $this->feedback !== null) {
            throw $this->feedback;
        }

        return $result;
    }

    /** @param array<string, mixed> $parameters */
    protected function process(Context $context, array $parameters, bool &$started = false, ?ActionReceipt $receipt = null): mixed
    {
        $this->evaluate($this->before, $context, $parameters);
        $started = true;
        $result = $this->using === null
            ? parent::invokeHandler(null, $parameters['data'], $context, $receipt)
            : $this->evaluate($this->using, $context, $parameters);
        $this->evaluate($this->after, $context, [...$parameters, 'result' => $result]);

        return $result;
    }

    protected function execute(Context $context, array $arguments, array $data = []): mixed
    {
        try {
            return parent::execute($context, $arguments, $data);
        } catch (ModelNotFoundException) {
            throw new ActionInterrupted('failure', true, Localization::get('filament-actions::action.errors.record_unavailable'));
        }
    }
}
