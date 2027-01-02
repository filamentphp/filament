<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Forms\FormState;
use Filament\Inspection;
use Filament\Localization;
use Filament\Panel;
use Filament\Persistence\AfterSaveException;
use Filament\Persistence\SaveRejectedException;
use Filament\Resources\Api;
use Filament\Resources\DataSource;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Subject;
use Filament\Subject\SubjectScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use LogicException;
use Throwable;

/** @internal */
abstract class RecordAction extends Action
{
    protected const ?string SOURCE_OPERATION = null;

    protected bool $hasStandaloneSource = false;

    protected ?Closure $using = null;

    protected bool $refreshesRecord = false;

    protected ?Context $apiWriteContext = null;

    protected ?ActionRecords $records = null;

    private ?Closure $canAccessDestination = null;

    /** @var class-string<Model> | Closure | null */
    protected string | Closure | null $model = null;

    /** @param class-string<Model> | Closure | null $model */
    public function model(string | Closure | null $model): static
    {
        $this->model = $model;

        if ($this->ensureRegistered === null) {
            $this->records = null;
        }

        return $this;
    }

    public function record(Model | Closure | null $record): static
    {
        $this->subjectBinding = $record === null ? null : Subject::make($record);

        if ($this->ensureRegistered === null) {
            $this->records = null;
        }

        return $this;
    }

    /** @internal */
    public function defaultUrl(Closure $url, Closure $canAccess): void
    {
        if ($this->url === null && $this->surfaces === [] && $this->parentRelationship === null) {
            $this->url = $url;
            $this->canAccessDestination = $canAccess;
            $this->cancelParentActions = false;
        }
    }

    /** @internal */
    public function defaultSuccessRedirectUrl(string | Closure $url): void
    {
        $this->options['successRedirectUrl'] ??= $url;
    }

    /** @internal */
    public function bindRegistration(Closure $ensureRegistered, ?Resource $resource): static
    {
        if ($this->hasStandaloneSource) {
            throw new LogicException('Set the source on the resource instead of its registered action.');
        }

        if ($resource !== null) {
            $this->useRecords($resource->getActionRecords());
        }

        return parent::bindRegistration($ensureRegistered, $resource);
    }

    private function useRecords(ActionRecords $records): ActionRecords
    {
        $this->resource = $records->resource;

        if ($this instanceof CreateAction || $this instanceof EditAction || $this instanceof DeleteAction || $this instanceof ReplicateAction) {
            if ($records->parent !== null && $this->parentRelationship !== null) {
                throw new LogicException('A nested action already has a parent relationship.');
            }

            $this->parentRelationship ??= $records->parent;
        }

        if (($source = $this->resource?->getSource()) !== null) {
            $this->validateSource($source);
        }

        if ($this instanceof CreateAction || $this instanceof EditAction) {
            $this->actionSchema ??= $records->resource?->getForm();
        }

        return $this->records = $records;
    }

    /**
     * @internal
     *
     * @param  Relation<covariant Model, covariant Model, mixed> | null  $relationship
     */
    public function bindDefaults(Context $context, ?ActionRecords $source, string $address, ?Relation $relationship = null): bool
    {
        if ($this->hasStandaloneSource) {
            $this->records($context);

            return false;
        }

        $this->parentRelationship = $this->parentRelationship?->bind($context, $this);

        if ($this->records === null && $source !== null) {
            if ($this->model instanceof Closure) {
                $model = $this->evaluate($this->model, $context);

                if ($model !== null && (! is_string($model) || ! is_subclass_of($model, Model::class))) {
                    throw new LogicException('Return an Eloquent model class from the model callback.');
                }

                $this->model = $model;
            }

            $related = $this->parentRelationship?->relatedModel();
            $model = $related === null ? $this->model : $related::class;

            if ($model === null && ($this->subjectBinding !== null || $this->requiresExistingRecord())) {
                $model = parent::bindSubjectContext($context, $address)->getSubjectType();
            }

            if ($model === null || $source->getRecordType() === $model) {
                $this->useRecords($source);
            }
        }

        if ($relationship !== null && $this->parentRelationship === null &&
            ($this instanceof CreateAction || $this instanceof EditAction || $this instanceof DeleteAction || $this instanceof ReplicateAction) &&
            $this->records?->getRecordType() === $relationship->getRelated()::class) {
            if (! $relationship instanceof HasMany && ! $relationship instanceof BelongsToMany) {
                throw new LogicException('Use a has-many or many-to-many relationship for related record actions.');
            }

            $this->parentRelationship = app(ParentRelationship::class, ['relationship' => $relationship]);
        }

        if ($this instanceof RelationshipAction) {
            $this->actionSchema ??= Schema::from([$this->getRecordSelect()]);
        }

        return $this->resource !== null && $this->resource === $source?->resource;
    }

    protected function records(?Context $context = null): ActionRecords
    {
        if ($this->records !== null) {
            return $this->records;
        }

        if ($this->hasStandaloneSource) {
            return $this->useRecords($this->resource()->getActionRecords());
        }

        $context ??= app(Context::class, ['request' => request()]);
        $model = $this->resource?->getModel() ?? $this->evaluate($this->model, $context)
            ?? $this->parentRelationship?->relatedModel() ?? $context->getSubject() ?? $this->subjectBinding?->getSubjectType() ?? $context->getSubjectType();

        if (! $model instanceof Model && (! is_string($model) || ! is_subclass_of($model, Model::class))) {
            throw new LogicException("Provide a model or record for action [{$this->key}].");
        }

        return $this->records = app(ActionRecords::class, ['model' => $model, 'resource' => $this->resource]);
    }

    protected function prepareRun(int | string | null $key): int | string | null
    {
        $context = app(Context::class, ['request' => request()]);
        $this->bindDefaults($context, null, 'record');

        if ($this->subjectBinding !== null) {
            $context = $this->subjectBinding->resolve($context, 'record');
            $record = $context->getSubject();

            if ($this->requiresExistingRecord() && $this->resource?->getSource() !== null) {
                if (! $record instanceof Record || ($key !== null && (string) $record->key !== (string) $key)) {
                    abort(404);
                }

                $key = $record->key;
            } elseif ($this->requiresExistingRecord()) {
                $recordKey = $record instanceof Model ? $record->getKey() : null;

                if (! $record instanceof Model || ! $record->exists || (! is_string($recordKey) && ! is_int($recordKey)) || ($key !== null && (string) $recordKey !== (string) $key)) {
                    throw new ModelNotFoundException;
                }

                $this->expectedRecord = $record;
                $key = $recordKey;
            }
        }

        $this->records($context);

        return $key;
    }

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

    protected function validateSource(DataSource $source): void
    {
        if ($this->using !== null) {
            throw new LogicException('Configure writes on the data source instead of calling `using()` on the action.');
        }

        if ($this->parentRelationship !== null || $this->model !== null) {
            throw new LogicException('A source action cannot use an Eloquent model or relationship.');
        }

        if ($this->approval !== null || $this->isRetryable()) {
            throw new LogicException('Approvals and retryable actions require a model-backed resource.');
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

        if ($this->hasStandaloneSource && is_string(request()->route('filamentPanel'))) {
            // Scope a standalone source to this request's panel without publishing a resource or routes.
            $resource = clone $resource;
            $resource->registerOnPanel(Panel::fromRequest(request()), $resource->getSlug());
        }

        return $resource;
    }

    public function bindSubjectContext(Context $context, string $address): Context
    {
        $context = parent::bindSubjectContext($context, $address);

        if (! $this->requiresExistingRecord()) {
            $this->records($context);

            return $context;
        }

        if ($this->resource === null && ! $context->getSubject() instanceof Model) {
            return $context->withSubjectScope(null);
        }

        $records = $this->records($context);

        if ($this->subjectBinding === null && $context->getSubjectScope() === null) {
            if ($this->parentRelationship !== null || $this->resource === null) {
                return $context;
            }

            return $this->resource->bindPageRecord($context, $address, $this);
        }

        $isRecordAction = $context->getResolvedComponent()?->isRecordAction();

        if ($this->resource?->getSource() !== null) {
            if ($isRecordAction && $context->getSubjectScope()?->resource === $this->resource) {
                return $context;
            }

            $record = $context->getSubject();

            if (! $record instanceof Record || ! Context::currentUser()) {
                return $context->withSubjectScope(null);
            }

            $resource = $this->resource();
            $fresh = $resource->findSourceRecord($record->key, requireView: static::SOURCE_OPERATION !== 'delete');

            return $context->withSubjectScope(new SubjectScope(Record::class, $fresh, $context->getSubjectScope()?->parent, $resource));
        }

        // A page record is the owner, even if it is also a member of its own relationship.
        if ($this->parentRelationship !== null && $this->subjectBinding === null && ! $isRecordAction
            && ($context->getSubjectScope()?->resource !== null || $context->getSubjectScope()?->display !== null)) {
            return $context->withSubjectScope(null);
        }

        if ($this->parentRelationship === null && $this->subjectBinding === null && (
            (! $this->refreshesRecord && $this->resource !== null) ||
            ($isRecordAction && $context->getSubjectScope()?->resource === $records->resource)
        )) {
            return $context;
        }

        $record = $context->getSubject();
        $model = $records->getModel();

        if (! $record instanceof $model || ! $record->exists || ! Context::currentUser() || $records->resource?->canViewAny() === false) {
            return $context->withSubjectScope(null);
        }

        $key = $record->getKey();

        if (! is_int($key) && ! is_string($key)) {
            return $context->withSubjectScope(null);
        }

        try {
            $fresh = $records->resolveActionRecord($key, $this->requiresTrashedRecord ? $records->scopedQuery(withTrashed: true) : null);
        } catch (ModelNotFoundException) {
            return $context->withSubjectScope(null);
        }

        if (! $record->is($fresh)) {
            return $context->withSubjectScope(null);
        }

        ParentRelationship::keepLink($record, $fresh);

        return $context->withSubjectScope(new SubjectScope($model, $fresh, $context->getSubjectScope()?->parent));
    }

    protected function getRecordTitle(Context $context): string
    {
        $record = $context->getSubject();

        return $record instanceof Model || $record instanceof Record ? $this->records($context)->getRecordTitle($record) : $this->records($context)->getTitleCaseModelLabel();
    }

    public function isAuthorized(Context $context): bool
    {
        if (! Context::currentUser() || $this->resource?->canViewAny() === false || ($this->requiresExistingRecord() && $this->resource === null && ! $context->getSubject() instanceof Model)) {
            return false;
        }

        try {
            $resource = $this->records($context);
            $relationship = $this->parentRelationship?->resolve($resource);

            if ($relationship !== null && $this->requiresExistingRecord() && ($subject = $context->getSubject()) instanceof Model) {
                ParentRelationship::requireMember($context, $relationship, $subject, lock: false);
            }
        } catch (ModelNotFoundException | AuthorizationException) {
            return false;
        }

        $record = null;

        if ($this->requiresExistingRecord()) {
            $record = $context->getSubject();

            if ($this->resource?->getSource() !== null) {
                return $record instanceof Record && $this->recordAccess($record)->allowed() && parent::isAuthorized($context);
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

        return $this->recordAccess($record)->allowed() && parent::isAuthorized($context)
            && ($this->canAccessDestination === null || $this->evaluate($this->canAccessDestination, $context));
    }

    protected function recordAccess(Model | Record | null $record): Response
    {
        return $this->records()->authorization('view', $record);
    }

    protected function authorizeRun(Model | Record | null $record): void
    {
        $this->resource?->authorizeViewAny();
        $this->recordAccess($record)->authorize();
    }

    protected function authorizeWrite(Context $context, Model | Record | null $record): void
    {
        if ($record instanceof Model) {
            // A resource can share reads of a model whose writes still belong to the tenant.
            Panel::fromRequest($context->request)->getTenantOwnershipForModel($record::class, $context->request)?->check($record, lock: true);
        }

        $this->authorizeRun($record);
        $context = $context->withSubjectScope(new SubjectScope($this->records()->getRecordType(), $record));
        abort_unless($this->allowsAuthorization($context), 403);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function validateWrite(Context $context, Api $api, Model | Record | null $record, array $input): array
    {
        $resource = $this->resource();
        $context = $context->withSubjectScope(new SubjectScope($this->records()->getRecordType(), $record));

        if ($this instanceof DeleteAction) {
            return [];
        }

        // The request's `data.meta.pivot` holds values for the link to the parent. The save validates them against the link.
        $pivot = [];

        if ($this->parentRelationship !== null && array_key_exists('pivot', $input)) {
            $pivot['pivot'] = $input['pivot'];
            unset($input['pivot']);
        }

        return [...$resource->validateApiAttributes($api, $context->at(new FormState($input)), $record, $input), ...$pivot];
    }

    protected function invokeHandler(int | string | null $key, mixed $data, ?Context $context, ?ActionReceipt $receipt = null, bool &$started = false): mixed
    {
        $user = Context::currentUser() ?? throw new AuthenticationException;
        $resource = $this->records($context);
        $record = $this->checkedRecord;

        if ($this->handler === null || ($this->requiresRecordLock !== ($record !== null)) || ($record === null && $key !== null)) {
            throw new LogicException("Invalid target for action [{$this->key}].");
        }

        $isPage = $context !== null;
        $context ??= app(Context::class, ['request' => request()]);

        if ($this->resource?->getSource() !== null && $record === null && $this->apiWriteContext === null) {
            $this->authorizeWrite($context, null);
        } else {
            $this->authorizeRun($record);
        }

        $relationship = $this->parentRelationship?->resolve($resource);

        if ($record !== null) {
            $context = $context->withSubjectScope(new SubjectScope($record::class, $record, $context->getSubjectScope()?->parent));
        }

        if (! $isPage || $record !== null) {
            $this->getActionAuthorizationResponse($context)->authorize();
        }

        $parameters = [
            'action' => $this,
            'resource' => $this->resource,
            'record' => $record,
            'user' => $user,
            'data' => $data,
            'parentData' => $context->getParentData(),
            'receiptId' => $receipt?->id,
        ];

        if ($relationship !== null) {
            $parameters['relationship'] = $relationship;
            $parameters['ownerRecord'] = $relationship->getParent();
        }
        $result = $this->process($context, $parameters, $started, $receipt);

        if (! $isPage && $this->feedback !== null) {
            throw $this->feedback;
        }

        return $result;
    }

    /** @return HasMany<Model, Model> | BelongsToMany<Model, Model> | null */
    protected function lockParentRelationship(Context $context, mixed $key): HasMany | BelongsToMany | null
    {
        $relationship = $this->parentRelationship?->resolve($this->records(), lock: true);

        if ($relationship !== null && $this->checkedRecord instanceof Model) {
            $fresh = ParentRelationship::refreshMember($context, $this->records(), $key, $relationship);

            if (! $this->checkedRecord->is($fresh)) {
                throw new ModelNotFoundException;
            }

            $this->authorizeRun($fresh);
        }

        return $relationship;
    }

    /** @param array<string, mixed> $parameters */
    protected function processSource(Context $context, array $parameters, bool &$started): Record | bool
    {
        $resource = $this->resource();
        $source = $resource->getSource() ?? throw new LogicException('A source action needs a data source.');
        $record = $this->checkedRecord;
        $tenant = $resource->getSourceTenant();
        $parentRecord = $resource->getParentRecord();
        $this->evaluate($this->before, $context, $parameters);
        $this->checkWriteFeedback();
        $started = true;

        $result = $this->writeSource($source, $record instanceof Record ? $record : null, $parameters['data'], $tenant, $parentRecord);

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

    protected function writeSource(DataSource $source, ?Record $record, mixed $data, ?Model $tenant, ?Model $parentRecord): Record | bool
    {
        throw new LogicException('Unsupported source action.');
    }

    /** @param array<string, mixed> $parameters */
    protected function process(Context $context, array $parameters, bool &$started = false, ?ActionReceipt $receipt = null): mixed
    {
        if ($this->checkedRecord instanceof Record) {
            return $this->processSource($context, $parameters, $started);
        }

        $key = $this->checkedRecord?->getKey();
        $this->evaluate($this->before, $context, $parameters);

        if ($this->before !== null) {
            $this->lockParentRelationship($context, $key);
        }
        $started = true;

        try {
            $result = $this->using === null
                ? parent::invokeHandler(null, $parameters['data'], $context, $receipt)
                : $this->evaluate($this->using, $context, $parameters);
        } catch (QueryException $exception) {
            if ($this->apiWriteContext === null || $this->handler !== DeleteRecord::class || ! $this->isWriteRefusal($exception)) {
                throw $exception;
            }

            $this->failWrite(Localization::get('filament-actions::delete.single.failure'), $exception);
        }

        $this->evaluate($this->after, $context, [...$parameters, 'result' => $result]);
        $this->parentRelationship?->resolve($this->records(), lock: true);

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

    /**
     * Reports why the database rejected a write, then shows the user `$message`. In debug mode, an error that isn't a write refusal surfaces instead, except for one record of a bulk action.
     */
    protected function failWrite(string $message, QueryException | SaveRejectedException $exception): never
    {
        if ($exception instanceof QueryException) {
            if (app()->hasDebugModeEnabled() && ! $this->isBulk && ! $this->isWriteRefusal($exception)) {
                throw $exception;
            }

            report($exception);
        }

        throw new ActionFailed($message, previous: $exception);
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
