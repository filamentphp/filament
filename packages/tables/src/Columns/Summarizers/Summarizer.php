<?php

namespace Filament\Tables\Columns\Summarizers;

use Closure;
use Filament\Support\Components\Contracts\HasEmbeddedView;
use Filament\Support\Components\ViewComponent;
use Filament\Support\Concerns\HasExtraAttributes;
use Filament\Support\Services\RelationshipJoiner;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use LogicException;

use function Filament\Support\is_database_driver_supported;

class Summarizer extends ViewComponent implements HasEmbeddedView
{
    use Concerns\BelongsToColumn;
    use Concerns\CanBeHidden;
    use Concerns\CanFormatState;
    use Concerns\HasLabel;
    use Concerns\InteractsWithTableQuery;
    use HasExtraAttributes;

    protected string $evaluationIdentifier = 'summarizer';

    protected string $viewIdentifier = 'summarizer';

    protected ?string $id = null;

    /**
     * @var array<string, mixed>
     */
    protected array $selectedState = [];

    protected ?Closure $using = null;

    final public function __construct(?string $id = null)
    {
        $this->id($id);
    }

    public static function make(?string $id = null): static
    {
        $static = app(static::class, ['id' => $id]);
        $static->configure();

        return $static;
    }

    public function id(?string $id): static
    {
        $this->id = $id;

        return $this;
    }

    public function using(?Closure $using): static
    {
        $this->using = $using;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function selectedState(array $state): static
    {
        $this->selectedState = $state;

        return $this;
    }

    public function getState(): mixed
    {
        if (filled($state = $this->getSelectedState())) {
            return $state;
        }

        $column = $this->getColumn();
        $attribute = $column->getName();
        $query = $this->getQuery()?->clone();

        $hasRelationship = $query && $column->hasRelationship($query->getModel());

        if ($this->hasQueryModificationCallback() && $hasRelationship) {
            $baseQueryForModification = $query->getQuery();
            $this->evaluate($this->modifyQueryUsing, [
                'attribute' => $attribute,
                'query' => $baseQueryForModification,
            ]);
        }

        if ($hasRelationship && (! is_database_driver_supported($query->getConnection()))) {
            $attribute = $column->getFullAttributeName($query->getModel());
            $baseQuery = $query->toBase();

            if ($baseQuery->distinct || $baseQuery->groups || $baseQuery->havings || $baseQuery->unions) {
                throw new LogicException('Native database summaries do not support distinct(), groupBy(), having(), union(), or unionAll() on the source query.');
            }

            if ($baseQuery->joins && (($baseQuery->limit !== null) || $baseQuery->offset)) {
                throw new LogicException('Native database summaries do not support joins on source queries with a limit or offset.');
            }

            foreach (explode('.', $column->getRelationshipName($query->getModel())) as $relationshipName) {
                // Materialize the admitted parents before following the forward relationship, so
                // query-specific scopes, source windows and relationship constraints are retained.
                $records = ($query->toBase()->limit === 0)
                    ? $query->getModel()->newCollection()
                    : $query->clone()->withoutEagerLoads()->select([$query->getModel()->getTable() . '.*'])->get();

                $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints(fn (): Relation => $query->getModel()->{$relationshipName}());

                if (($relationship instanceof MorphTo) || (! ($relationship instanceof BelongsTo || $relationship instanceof BelongsToMany || $relationship instanceof HasOneOrMany || $relationship instanceof HasOneOrManyThrough))) {
                    throw new LogicException('Native relationship summaries require a query-backed belongs-to, has-one, has-many, or through relationship.');
                }

                if ($relationship instanceof HasOneOrMany || $relationship instanceof HasOneOrManyThrough) {
                    $records = $records->filter(static fn ($record): bool => $record->getAttribute($relationship->getLocalKeyName()) !== null);
                }

                $relationship->addEagerConstraints($records->all());
                $query = $relationship->getQuery();
            }

            if ($query->toBase()->joins) {
                // A join can repeat a related model for several parents; summarize it only once.
                $keyName = $query->getModel()->getQualifiedKeyName();
                $keys = $query->clone()->select([$keyName])->pluck($keyName);
                $query = $query->getModel()->newModelQuery()->whereKey($keys);
            }
        } elseif ($hasRelationship) {
            $relationship = $column->getRelationship($query->getModel());
            $attribute = $column->getFullAttributeName($query->getModel());

            $relatedModel = clone $relationship->getRelated();
            $relatedTable = $relatedModel->getTable();
            $relatedModel->setTable($relationship->getRelationCountHash());

            $baseQuery = $query->toBase();

            if (($baseQuery->limit === null) && ($baseQuery->offset === null) && ($baseQuery->unionLimit === null) && ($baseQuery->unionOffset === null)) {
                $baseQuery->reorder();
            }

            // Keep the table's filters, scopes and limits inside the derived query.
            // Eloquent builds every forward relationship constraint in `whereHas()`.
            $parentQuery = $query->getModel()->newModelQuery()
                ->whereIn(
                    $query->getModel()->getQualifiedKeyName(),
                    $query->getConnection()->table($baseQuery, $query->getModel()->getTable())
                        ->select($query->getModel()->getQualifiedKeyName()),
                )
                ->whereHas(
                    $column->getRelationshipName($query->getModel()),
                    fn (EloquentBuilder $relatedQuery) => $relatedQuery->whereColumn(
                        $relatedQuery->getModel()->getQualifiedKeyName(),
                        $relatedModel->getQualifiedKeyName(),
                    ),
                );

            $query = $relationship->getRelated()->newModelQuery()
                ->from("{$relatedTable} as {$relatedModel->getTable()}")
                ->whereExists($parentQuery->selectRaw('1')->toBase());
        } elseif ($query && is_database_driver_supported($query->getConnection())) {
            // https://github.com/filamentphp/filament/issues/12501
            // Handle pivot columns in `BelongsToMany` context.
            // This handles two cases:
            // 1. Columns defined as `pivot.quantity` (direct pivot access)
            // 2. Columns defined as `quantity` in a `RelationManager` (implicit pivot column)

            $pivotAttribute = str($attribute)->startsWith('pivot.')
                ? (string) str($attribute)->after('pivot.')->prepend('pivot_')
                : 'pivot_' . $attribute;

            $isPivotAttributeSelected = collect($query->getQuery()->getColumns())
                ->contains(fn (string $column): bool => str($column)->endsWith(" as {$pivotAttribute}"));

            if ($isPivotAttributeSelected) {
                $attribute = $pivotAttribute;
            }

            // Remove the join table's wildcard to prevent duplicate column
            // errors (e.g., both tables have `id`) when the query is used
            // as a subquery in MySQL. This applies to all columns in a
            // `BelongsToMany` context, not just pivot columns.
            $hasPivotColumns = collect($query->getQuery()->getColumns())
                ->contains(fn (string $column): bool => str($column)->contains(' as pivot_'));

            if ($hasPivotColumns && ($joinTable = ($query->getQuery()->joins[0]->table ?? null))) {
                $query->getQuery()->columns = array_filter(
                    $query->getQuery()->columns,
                    fn (mixed $column): bool => ! is_string($column) || $column !== "{$joinTable}.*",
                );
            }
        }

        if ($query && (! is_database_driver_supported($query->getConnection()))) {
            $baseQuery = $query->toBase();

            if ($baseQuery->distinct || $baseQuery->groups || $baseQuery->havings || $baseQuery->unions) {
                throw new LogicException('Native database summaries do not support distinct(), groupBy(), having(), union(), or unionAll() on the source query.');
            }

            $sourceQuery = $baseQuery;
            $baseQuery = $baseQuery->cloneWithoutBindings(['where']);
            $baseQuery->wheres = [];
            $baseQuery->addNestedWhereQuery($sourceQuery);

            if (($baseQuery->limit !== null) || $baseQuery->offset) {
                if ($baseQuery->joins) {
                    throw new LogicException('Native database summaries do not support joins on source queries with a limit or offset.');
                }

                $keyName = $query->getModel()->getQualifiedKeyName();
                $keys = ($baseQuery->limit === 0) ? [] : $query->clone()->select([$keyName])->pluck($keyName);

                // Native aggregates may apply pagination after aggregation rather than to its input rows.
                $baseQuery->whereIn($keyName, $keys);
                $baseQuery->limit = null;
                $baseQuery->offset = null;
            }

            $query = $baseQuery->reorder();
        } else {
            $asName = (string) str($query?->getModel()->getTable())->afterLast('.');
            $baseQuery = $query?->toBase();

            if (($baseQuery?->getGrammar() instanceof SqlServerGrammar) && ($baseQuery->limit === null) && ($baseQuery->offset === null) && ($baseQuery->unionLimit === null) && ($baseQuery->unionOffset === null)) {
                $baseQuery->reorder();
            }

            $query = $query?->getModel()->resolveConnection($query->getModel()->getConnectionName())
                ->table($baseQuery, $asName);
        }

        if ($this->hasQueryModificationCallback() && ! $hasRelationship) {
            $sourceQuery = null;

            if ($query && (! is_database_driver_supported($query->getConnection()))) {
                $sourceQuery = $query;
                $query = $query->cloneWithoutBindings(['where']);
                $query->wheres = [];
            }

            $query = $this->evaluate($this->modifyQueryUsing, [
                'attribute' => $attribute,
                'query' => $query,
            ]) ?? $query;

            if ($sourceQuery) {
                $modifiedQuery = $query;
                $query = $query->cloneWithoutBindings(['where']);
                $query->wheres = [];
                $query->addNestedWhereQuery($sourceQuery)->addNestedWhereQuery($modifiedQuery);
            }
        }

        if ($this->using instanceof Closure) {
            return $this->evaluate($this->using, [
                'attribute' => $attribute,
                'query' => $query,
            ]);
        }

        return $this->summarize($query, $attribute);
    }

    public function getSelectedState(): mixed
    {
        return null;
    }

    public function summarize(Builder $query, string $attribute): mixed
    {
        return null;
    }

    /**
     * @return array<string, string>
     */
    public function getSelectStatements(string $column): array
    {
        return [];
    }

    public function getId(): ?string
    {
        return $this->id;
    }

    /**
     * @return array<mixed>
     */
    protected function resolveDefaultClosureDependencyForEvaluationByName(string $parameterName): array
    {
        return match ($parameterName) {
            'livewire' => [$this->getLivewire()],
            'table' => [$this->getTable()],
            'query' => [$this->getQuery()],
            default => parent::resolveDefaultClosureDependencyForEvaluationByName($parameterName),
        };
    }

    public function toEmbeddedHtml(): string
    {
        $label = $this->getLabel();
        $isLabelHidden = $this->isLabelHidden();

        $attributes = $this->getExtraAttributeBag()
            ->class(['fi-ta-text-summary']);

        ob_start(); ?>

        <div <?= $attributes->toHtml() ?>>
            <?php if (filled($label)) { ?>
                <span class="fi-ta-text-summary-label<?= $isLabelHidden ? ' fi-sr-only' : '' ?>">
                    <?= e($label) ?>
                </span>
            <?php } ?>

            <span>
                <?= e($this->formatState($this->getState())) ?>
            </span>
        </div>

        <?php return ob_get_clean();
    }
}
