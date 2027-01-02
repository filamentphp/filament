<?php

namespace Filament\Tables\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Auth\ModelAuthorization;
use Filament\Context;
use Filament\Localization;
use Filament\Models\TenantOwnership;
use Filament\Panel;
use Filament\Persistence\SaveRecordOrder;
use Filament\Resources\Resource;
use Filament\Tables\TableReordering;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

trait CanReorderRecords
{
    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $reorderColumn = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $reorderDirection = null;

    protected bool | Closure $isReorderable = true;

    protected bool | Closure $isReorderAuthorized = true;

    protected bool | Closure $isPaginatedWhileReordering = false;

    protected ?Closure $modifyReorderRecordsTriggerActionUsing = null;

    protected ?Closure $beforeReorderingCallback = null;

    protected ?Closure $afterReorderingCallback = null;

    protected ?Action $reorderRecordsUsing = null;

    public function reorderable(string | Closure | null $column = null, bool | Closure | null $condition = null, string | Closure | null $direction = null): static
    {
        $this->reorderColumn = $column;
        $this->isReorderable = $condition ?? $this->isReorderable;
        $this->reorderDirection = $direction;

        return $this;
    }

    public function getReorderColumn(Context $context): ?string
    {
        return $context->evaluate($this->reorderColumn, $this);
    }

    public function getReorderDirection(Context $context): string
    {
        return $context->evaluate($this->reorderDirection, $this) ?? 'asc';
    }

    public function authorizeReorder(bool | Closure $condition = true): static
    {
        $this->isReorderAuthorized = $condition;

        return $this;
    }

    public function getReorderAuthorizationResponse(Context $context): Response
    {
        $decision = $context->evaluate($this->isReorderAuthorized, $this);

        return $decision instanceof Response ? $decision : ($decision === true ? Response::allow() : Response::deny());
    }

    public function isReorderAuthorized(Context $context): bool
    {
        return $this->getReorderAuthorizationResponse($context)->allowed();
    }

    public function paginatedWhileReordering(bool | Closure $condition = true): static
    {
        $this->isPaginatedWhileReordering = $condition;

        return $this;
    }

    public function isPaginatedWhileReordering(Context $context): bool
    {
        return $context->evaluateBoolean($this->isPaginatedWhileReordering, $this);
    }

    public function reorderRecordsUsing(?Action $action): static
    {
        $this->reorderRecordsUsing = $action;

        return $this;
    }

    public function beforeReordering(?Closure $callback): static
    {
        $this->beforeReorderingCallback = $callback;

        return $this;
    }

    public function afterReordering(?Closure $callback): static
    {
        $this->afterReorderingCallback = $callback;

        return $this;
    }

    public function reorderRecordsTriggerAction(?Closure $callback): static
    {
        $this->modifyReorderRecordsTriggerActionUsing = $callback;

        return $this;
    }

    public function getReorderRecordsTriggerAction(Context $context, bool $isReordering): Action
    {
        $action = Action::make('reorderRecords')
            ->label(Localization::get($isReordering ? 'filament-tables::table.actions.disable_reordering.label' : 'filament-tables::table.actions.enable_reordering.label'))
            ->iconButton()
            ->icon($isReordering ? 'tables::actions.disable-reordering' : 'tables::actions.enable-reordering')
            ->color('gray');

        $trigger = $context->evaluate($this->modifyReorderRecordsTriggerActionUsing, $this, ['action' => $action, 'isReordering' => $isReordering]) ?? $action;

        return $trigger instanceof Action ? $trigger : throw new LogicException('Expected a reorder trigger action.');
    }

    public function isReorderable(Context $context): bool
    {
        return $this->resolveReordering($context) !== null;
    }

    /** @param Builder<covariant Model> | \Filament\Resources\Resource | null $source */
    private function resolveReordering(Context $context, bool $saving = false, Builder | Resource | null $source = null): ?TableReordering
    {
        $owner = $context->getResolvedComponent();

        if (blank($column = $this->getReorderColumn($context)) || Context::currentUser() === null || $owner?->tree->isDisabled
            || ($owner?->isDisabled($context, $context->state) ?? $this->isDisabled($context))
            || ! $context->evaluateBoolean($this->isReorderable, $this)
            || ($this->reorderRecordsUsing !== null && ! $this->reorderRecordsUsing->isAuthorized($context))) {
            return null;
        }

        if ($saving) {
            $this->getReorderAuthorizationResponse($context)->authorize();
        } elseif (! $this->isReorderAuthorized($context)) {
            return null;
        }

        $source ??= $context->evaluate($this->query, $this);

        if ($source !== null && ! $source instanceof Resource && ! $source instanceof Builder) {
            throw new LogicException('A table query must return an Eloquent builder.');
        }

        if ($source instanceof Resource && $source->getSource() !== null) {
            throw new LogicException('Reordering requires a model-backed resource table.');
        }

        $model = $source instanceof Resource ? app($source->getModel()) : $source?->getModel();

        if ($model !== null) {
            $decision = $source instanceof Resource ? $source->getReorderAuthorizationResponse() : ModelAuthorization::inspect('reorder', $model::class, callback: null);

            if ($saving) {
                $decision->authorize();
            } elseif ($decision->denied()) {
                return null;
            }

            $column = str_starts_with($column, $model->getTable() . '.') ? substr($column, strlen($model->getTable()) + 1) : $column;

            if (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $column) || strcasecmp($column, $model->getKeyName()) === 0) {
                throw new LogicException('Reorder records by a position column on the model.');
            }

            if ($saving && $context->getTenantIdentity() !== null) {
                $panel = Panel::fromRequest($context->request);
                $ownership = $panel->getTenantOwnershipForModel($model::class, $context->request);
                abort_if($ownership?->ownsColumn($model, $column) === true, 403);

                if ($source instanceof Resource && $source->isScopedToTenant() && $source->getTenantOwnershipRelationshipName() !== $panel->getTenantOwnershipRelationshipName($model::class)) {
                    $ownership = app(TenantOwnership::class, ['tenant' => $context->request->attributes->get('filament.tenant'), 'name' => $source->getTenantOwnershipRelationshipName()]);
                    abort_if($ownership->ownsColumn($model, $column), 403);
                }
            }
        } elseif ($this->reorderRecordsUsing === null) {
            throw new LogicException('Custom records require a `reorderRecordsUsing()` action.');
        }

        $bound = ($this->getColumns()[$column] ?? null)?->getAttributeCase();
        $attributes = $bound ? [$bound->getAttribute()] : [];

        if ($source instanceof Resource && $source->hasDeclaredAttributes()) {
            $declared = [];
            $attribute = $source->readableDisplayAttributes($model, [$column], $declared)[$column] ?? null;

            if (isset($declared[$column]) && $attribute === null) {
                return null;
            }

            if (($case = $attribute?->getAttributeCase()) && $case !== $bound) {
                $attributes[] = $case->getAttribute();
            }
        }

        foreach ($attributes as $attribute) {
            $decision = $attribute->getViewAuthorizationResponse();

            if ($saving) {
                $decision->authorize();
            } elseif ($decision->denied()) {
                return null;
            }
        }

        $direction = $this->getReorderDirection($context);

        if (! in_array($direction, ['asc', 'desc'], true)) {
            throw new LogicException('The reorder direction must be asc or desc.');
        }

        $paginated = ($this->isPaginated || $model !== null) && $this->isPaginatedWhileReordering($context);

        return app(TableReordering::class, ['source' => $source, 'column' => $column, 'direction' => $direction, 'paginated' => $paginated, 'saving' => $saving, 'attributes' => $attributes]);
    }

    /** @param array<array-key, mixed> $arguments */
    private function reorderTable(Context $context, array $arguments): void
    {
        $movedKey = $arguments['movedKey'] ?? null;
        $toIndex = $arguments['toIndex'] ?? null;
        $token = $arguments['reorderToken'] ?? null;

        if (($arguments['reordering'] ?? null) !== true || ! is_string($token) || ! is_string($movedKey) || ! is_int($toIndex)
            || array_key_exists('key', $arguments) || array_key_exists('selection', $arguments)) {
            abort(422);
        }

        $reordering = $this->resolveReordering($context, saving: true) ?? abort(403);
        $save = function (?ConnectionInterface $connection = null) use ($context, $arguments, $reordering, $token, $movedKey, $toIndex): void {
            [$records, $pagination, , $subjects, $resource, $query, , $readOnly] = $this->selectedRecords($context, $arguments, opening: true, withSubjects: true, reordering: $reordering);

            if ($query?->getConnection() !== $connection) {
                throw new LogicException('Reorder records on the same connection as the model.');
            }

            $order = array_map(strval(...), array_keys($records));
            $fromIndex = array_search($movedKey, $order, true);

            if ($fromIndex === false || ! isset($order[$toIndex]) || ! hash_equals($reordering->token, $token)) {
                abort(409);
            }

            abort_if($readOnly || count($subjects) !== count($records), 403);

            foreach ($subjects as $subject) {
                $record = $subject->instance;

                if ($record instanceof Model) {
                    if ($resource !== null) {
                        $resource->authorizeEdit($record);
                    } else {
                        ModelAuthorization::inspect('view', $record, callback: null)->authorize();
                        ModelAuthorization::inspect('update', $record, callback: null)->authorize();
                    }
                }

                foreach ($reordering->attributes as $positionAttribute) {
                    $positionAttribute->getViewAuthorizationResponse($record)->authorize();
                    $positionAttribute->getUpdateAuthorizationResponse($record)->authorize();
                }
            }

            if ($fromIndex === $toIndex) {
                return;
            }

            array_splice($order, $fromIndex, 1);
            array_splice($order, $toIndex, 0, [$movedKey]);
            $positions = $reordering->positions();

            if ($reordering->paginated && $query !== null) {
                // A tie with a neighboring page could move a different key across the boundary.
                $edges = [head($positions), last($positions)];
                $column = $query->qualifyColumn($reordering->column);
                abort_unless((clone $query)->toBase()->whereIn($column, $edges)->lockForUpdate()->pluck($column)->count() === 2, 422);
            } elseif ($reordering->paginated) {
                $page = $pagination['page'];
                $perPage = $pagination['perPage'];

                if (! is_int($page) || ! is_int($perPage)) {
                    abort(409);
                }

                $hasMore = $pagination['hasMore'] ?? ($page * $perPage < $pagination['total']);

                foreach ([$page - 1, $page + 1] as $neighbor) {
                    if ($neighbor < 1 || ($neighbor > $page && ! $hasMore)) {
                        continue;
                    }

                    [$rows] = $this->selectedRecords($context, ['page' => $neighbor] + $arguments, opening: true, reordering: clone $reordering);
                    $edge = $neighbor < $page ? end($rows) : reset($rows);
                    $slot = $reordering->position($edge->attributes[$reordering->column] ?? null);
                    abort_if($slot === ($neighbor < $page ? reset($positions) : end($positions)), 422);
                }
            }

            $context->evaluate($this->beforeReorderingCallback, $this, ['order' => $order]);

            if ($this->reorderRecordsUsing !== null) {
                $this->reorderRecordsUsing->run(data: ['order' => $order, 'positions' => $positions]);
            } else {
                Action::make('reorderRecords')->action(SaveRecordOrder::class)->run(data: [
                    'query' => $query, 'records' => $subjects, 'column' => $reordering->column, 'positions' => array_combine($order, $positions),
                ]);
            }
            $context->evaluate($this->afterReorderingCallback, $this, ['order' => $order]);
        };

        $source = $reordering->source;

        if ($source === null) {
            $save();
        } else {
            $connection = $source instanceof Builder ? $source->getConnection() : app($source->getModel())->getConnection();
            $connection->transaction($save);
        }
    }
}
