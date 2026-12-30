<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Forms\FormState;
use Filament\Inspection;
use Filament\Localization;
use Filament\Panel;
use Filament\Persistence\AfterSaveException;
use Filament\Resources\Api;
use Filament\Resources\DataSource;
use Filament\Resources\Pages\Page;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Filament\Subject;
use Filament\Subject\SubjectScope;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use LogicException;
use Throwable;

/** @internal */
abstract class ResourceAction extends Action
{
    protected const ?string SOURCE_OPERATION = null;

    protected ?Closure $using = null;

    protected bool $refreshesRecord = false;

    protected ?Context $apiWriteContext = null;

    abstract protected function resourceAuthorizationResponse(Resource $resource, Model | Record | null $record): Response;

    /** @internal */
    public function requiresExistingRecord(): bool
    {
        return $this->refreshesRecord || $this->requiresRecordLock;
    }

    public function using(?Closure $using): static
    {
        if ($using !== null && $this->resource?->getSource() !== null) {
            throw new LogicException('Configure writes on the data source instead of calling `using()` on the action.');
        }

        $this->using = $using;

        return $this;
    }

    /** @internal */
    public function bindRegistration(Closure $ensureRegistered, ?Resource $resource): static
    {
        if (($source = $resource?->getSource()) !== null) {
            $this->validateSource($source);
        }

        return parent::bindRegistration($ensureRegistered, $resource);
    }

    protected function validateSource(DataSource $source): void
    {
        if ($this->using !== null) {
            throw new LogicException('Configure writes on the data source instead of calling `using()` on the action.');
        }

        if (static::SOURCE_OPERATION !== null) {
            $source->requireWrite(static::SOURCE_OPERATION);
        } elseif (! $this instanceof ViewAction) {
            throw new LogicException("Action [{$this->key}] requires a model-backed resource.");
        } elseif (! $source->hasRecord()) {
            throw new LogicException("Action [{$this->key}] requires record lookups on the data source.");
        }
    }

    protected function inspectHandler(): array
    {
        return $this->using === null ? parent::inspectHandler() : Inspection::unknown('The using() callback runs its own checks and writes.');
    }

    protected function resource(): Resource
    {
        $resource = $this->resource ?? throw new LogicException("Register action [{$this->key}] on a resource first.");

        if ($this->ensureRegistered === null && is_string(request()->route('filamentPanel'))) {
            // Scope a standalone source to this request's panel without publishing a resource or routes.
            $resource = clone $resource;
            $resource->registerOnPanel(Panel::fromRequest(request()), $resource->getSlug());
        }

        return $resource;
    }

    /** @return class-string<Model | Record> */
    protected function recordType(): string
    {
        $resource = $this->resource();

        return $resource->getSource() === null ? $resource->getModel() : Record::class;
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

        if ($resource->getSource() !== null) {
            if ($context->getResolvedComponent()?->isRecordAction() && $context->getSubjectScope()?->resource === $resource) {
                return $context;
            }

            $record = $context->getSubject();
            $key = $this->subjectBinding !== null || $context->getSubjectScope() !== null
                ? ($record instanceof Record ? $record->key : null)
                : $this->pageRecordKey($context);

            if ($key === null || ! Context::currentUser() || ! $resource->canViewAny()) {
                return $context->withSubjectScope(null);
            }

            $record = $resource->findSourceRecord($key, requireView: static::SOURCE_OPERATION !== 'delete');

            return $context->withSubjectScope(new SubjectScope(Record::class, $record, $context->getSubjectScope()?->parent, $resource));
        }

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
        $record = $context->getSubject();

        return $record instanceof Model || $record instanceof Record ? $this->resource()->getRecordTitle($record) : $this->resource()->getTitleCaseModelLabel();
    }

    public function isAuthorized(Context $context): bool
    {
        if ($this->isStandaloneImport()) {
            return Context::currentUser() !== null && parent::isAuthorized($context);
        }

        $resource = $this->resource();

        if (! Context::currentUser() || ! $resource->canViewAny()) {
            return false;
        }

        $record = null;

        if ($this->requiresExistingRecord()) {
            $record = $context->getSubject();

            if ($resource->getSource() !== null) {
                return $record instanceof Record && $this->resourceAuthorizationResponse($resource, $record)->allowed() && parent::isAuthorized($context);
            }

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

    protected function authorizeRun(Model | Record | null $record): void
    {
        $resource = $this->resource();
        $resource->authorizeViewAny();
        $this->resourceAuthorizationResponse($resource, $record)->authorize();
    }

    protected function authorizeWrite(Context $context, Model | Record | null $record): void
    {
        if ($record instanceof Model) {
            // A resource can share reads of a model whose writes still belong to the tenant.
            Panel::fromRequest($context->request)->getTenantOwnershipForModel($record::class, $context->request)?->check($record, lock: true);
        }

        $this->authorizeRun($record);
        $context = $context->withSubjectScope(new SubjectScope($this->recordType(), $record));
        abort_unless($this->allowsAuthorization($context), 403);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function validateWrite(Context $context, Api $api, Model | Record | null $record, array $input): array
    {
        $resource = $this->resource();
        $context = $context->withSubjectScope(new SubjectScope($this->recordType(), $record));

        return $this instanceof DeleteAction ? [] : $resource->validateApiAttributes($api, $context->at(new FormState($input)), $record, $input);
    }

    protected function invokeHandler(int | string | null $key, mixed $data, ?Context $context, ?ActionReceipt $receipt = null, bool &$started = false): mixed
    {
        $user = Context::currentUser() ?? throw new AuthenticationException;
        $resource = $this->isStandaloneImport() && $context !== null ? null : $this->resource();
        $record = $this->checkedRecord;

        if ($this->handler === null || ($this->requiresRecordLock !== ($record !== null)) || ($record === null && $key !== null)) {
            throw new LogicException("Invalid target for action [{$this->key}].");
        }

        $isPage = $context !== null;
        $context ??= app(Context::class, ['request' => request()]);

        if ($resource?->getSource() !== null && $record === null && $this->apiWriteContext === null) {
            $this->authorizeWrite($context, null);
        } elseif ($resource !== null) {
            $this->authorizeRun($record);
        }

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
    protected function processSource(Context $context, array $parameters, bool &$started): Record | bool
    {
        $resource = $this->resource();
        $source = $resource->getSource() ?? throw new LogicException('A source action needs a data source.');
        $record = $this->checkedRecord;
        $tenant = $resource->getSourceTenant();
        $this->evaluate($this->before, $context, $parameters);
        $this->checkWriteFeedback();
        $started = true;

        $result = $this->writeSource($source, $record instanceof Record ? $record : null, $parameters['data'], $tenant);

        if ($result instanceof Record) {
            $context = $context->withSubjectScope(new SubjectScope(Record::class, $result));
            $parameters['record'] = $result;
        }

        // A remote write cannot be rolled back if an after hook fails.
        try {
            $this->evaluate($this->after, $context, [...$parameters, 'result' => $result]);
            $this->checkWriteFeedback();
        } catch (Throwable $exception) {
            throw new AfterSaveException('The source write completed but its action did not finish.', previous: $exception);
        }

        return $result;
    }

    protected function writeSource(DataSource $source, ?Record $record, mixed $data, ?Model $tenant): Record | bool
    {
        throw new LogicException('Unsupported source action.');
    }

    /** @param array<string, mixed> $parameters */
    protected function process(Context $context, array $parameters, bool &$started = false, ?ActionReceipt $receipt = null): mixed
    {
        if ($this->checkedRecord instanceof Record) {
            return $this->processSource($context, $parameters, $started);
        }

        $this->evaluate($this->before, $context, $parameters);
        $started = true;

        try {
            $result = $this->using === null
                ? parent::invokeHandler(null, $parameters['data'], $context, $receipt)
                : $this->evaluate($this->using, $context, $parameters);
        } catch (QueryException $exception) {
            if ($this->apiWriteContext === null || $this->handler !== DeleteRecord::class || ! $this->isWriteRefusal($exception)) {
                throw $exception;
            }

            throw new ActionFailed(Localization::get('filament-actions::delete.single.failure'), previous: $exception);
        }

        $this->evaluate($this->after, $context, [...$parameters, 'result' => $result]);

        if ($this->apiWriteContext !== null && $this->feedback !== null) {
            $this->throwWriteFeedback($this->feedback);
        }

        return $result;
    }

    protected function isWriteRefusal(QueryException $exception): bool
    {
        // SQLSTATE classes 22 and 23 are data and integrity constraint violations.
        if ($this->using !== null || ! in_array(substr((string) $exception->getCode(), 0, 2), ['22', '23'], true)) {
            return false;
        }

        // An observer or query listener may run the same SQL after an external effect.
        $trace = $exception->getTrace();
        $calls = array_column($trace, 'function');

        return ! in_array('fireModelEvent', $calls, true)
            && array_intersect($calls, ['performInsert', 'performUpdate', 'performDeleteOnModel']) !== []
            && count(array_filter($trace, static fn (array $call): bool => $call['function'] === 'run' && ($call['class'] ?? null) === Connection::class)) === 1;
    }

    private function checkWriteFeedback(): void
    {
        if ($this->feedback !== null) {
            $this->throwWriteFeedback($this->feedback);
        }
    }

    protected function throwWriteFeedback(ActionInterrupted $feedback): never
    {
        // Rolling back this transaction can't undo an external effect.
        if ($this->apiWriteContext !== null && $feedback->outcome !== 'failure') {
            throw new ActionInterrupted('unknown', true, $feedback->getMessage());
        }

        throw new ActionFailed($feedback->getMessage());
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
