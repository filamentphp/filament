<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Resources\RecordSelection;
use Filament\Resources\Resource;
use Filament\Schemas\Method;
use Filament\Subject\SubjectScope;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use LogicException;
use UnitEnum;

class BulkAction extends Action
{
    private readonly string $recordActionName;

    protected ?Method $selectionCallback = null;

    protected bool | Closure $shouldDeselectRecordsAfterCompletion = true;

    protected string | UnitEnum | Closure | null $individualRecordAuthorization = null;

    protected int | Closure | null $selectedRecordsChunkSize = null;

    public function __construct(string $key)
    {
        parent::__construct($key);
        $this->recordActionName = $key;

        parent::action(static function (Context $context, BulkAction $action, array $data): array {
            [$resource, $selection] = $context->getTable()->resolveSelection($context);
            $results = $action->runSelectedRecords($context, $resource, $selection, $data);

            // A setting cannot undo committed records or make their outcomes unknown.
            $clear = rescue(static fn (): bool => $context->evaluateBoolean($action->shouldDeselectRecordsAfterCompletion, $action), true);
            $message = $action->getBulkResultsMessage($context, $results);

            return ['bulkResults' => $results, 'deselectRecordsAfterCompletion' => $clear, ...($message === null ? [] : ['message' => $message])];
        });
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<array{key: string, status: string}>
     */
    protected function runSelectedRecords(Context $context, ?Resource $resource, RecordSelection $selection, array $data): array
    {
        $name = $this->getRecordActionName();

        if ($this->selectionCallback !== null) {
            if ($resource !== null && in_array($name, $resource->getRegisteredActionNames(), true)) {
                throw new LogicException("The bulk action cannot replace the registered action [{$name}].");
            }

            return $this->runBulkCallback($context, $this->selectionCallback, $resource, $selection, $data, $this->getIndividualRecordAuthorization($context), $this->getSelectedRecordsChunkSize($context));
        }

        if ($resource === null) {
            throw new LogicException("The bulk action [{$name}] needs an `action()` callback on a query table.");
        }

        if ($this->individualRecordAuthorization !== null) {
            throw new LogicException("Authorize each record in the registered action [{$name}] instead.");
        }

        $registered = $resource->getAction($name);
        $results = $registered->runBulk($selection, $data);
        $this->bulkDeniedKeys = $registered->getBulkDeniedKeys();

        return $results;
    }

    /**
     * Summarizes an incomplete run for the notification, or returns `null` to use the default summary.
     *
     * @param  list<array{key: string, status: string}>  $results
     */
    protected function getBulkResultsMessage(Context $context, array $results): ?string
    {
        return null;
    }

    public function action(string | Closure | Method | null $action): static
    {
        if (is_string($action) || ($action instanceof Method && ! $action->isWriting())) {
            throw new LogicException('Use a callback or a writing method for a bulk action.');
        }

        $this->selectionCallback = $action instanceof Closure ? Method::write($action) : $action;

        return $this;
    }

    /** @internal */
    public function getRecordActionName(): string
    {
        return $this->recordActionName;
    }

    /** @internal */
    public function hasBulkHandler(): bool
    {
        return $this->selectionCallback !== null;
    }

    public function deselectRecordsAfterCompletion(bool | Closure $condition = true): static
    {
        $this->shouldDeselectRecordsAfterCompletion = $condition;

        return $this;
    }

    /**
     * Checks a Gate ability, or a callback that returns a `bool` or `Response`, for each selected record. Denied records are rejected.
     */
    public function authorizeIndividualRecords(string | UnitEnum | Closure | null $callback): static
    {
        $this->individualRecordAuthorization = $callback;

        return $this;
    }

    /** @return (Closure(Model): Response) | null */
    protected function getIndividualRecordAuthorization(Context $context): ?Closure
    {
        $ability = $this->individualRecordAuthorization;

        if ($ability === null) {
            return null;
        }

        return function (Model $record) use ($context, $ability): Response {
            if (! $ability instanceof Closure) {
                return Gate::forUser(Context::currentUser())->inspect($ability, $record);
            }

            $result = $context->withSubjectScope(new SubjectScope($record::class, $record))->evaluate($ability, $this, ['record' => $record]);

            return $result instanceof Response ? $result : ($result === true ? Response::allow() : Response::deny());
        };
    }

    /**
     * Loads the selected records `$chunkSize` at a time and passes them to `action()` as a `LazyCollection`.
     */
    public function chunkSelectedRecords(int | Closure | null $chunkSize = 100): static
    {
        $this->selectedRecordsChunkSize = $chunkSize;

        return $this;
    }

    /** @return positive-int | null */
    protected function getSelectedRecordsChunkSize(Context $context): ?int
    {
        $size = $context->evaluate($this->selectedRecordsChunkSize, $this);

        if ($size !== null && (! is_int($size) || $size < 1)) {
            throw new LogicException('The chunk size must be a positive integer.');
        }

        return $size;
    }

    public function getProps(Context $context): array
    {
        return [...parent::getProps($context), 'bulk' => true];
    }
}
