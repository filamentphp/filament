<?php

namespace Filament\Resources\Concerns;

use Closure;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\EnumPresentation;
use Filament\Resources\Attribute;
use Filament\Resources\DataSource;
use Filament\Resources\ListSearch;
use Filament\Resources\Record;
use Filament\Tables\Enums\PaginationMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;
use LogicException;
use ReflectionMethod;
use UnitEnum;

trait HasGlobalSearch
{
    protected bool $isGloballySearchable = false;

    /** @var list<string> | (Closure(mixed ...): list<string>) | null */
    protected array | Closure | null $globallySearchableAttributes = null;

    protected int $globalSearchResultsLimit = 50;

    protected ?int $globalSearchSort = null;

    protected bool $shouldSplitGlobalSearchTerms = true;

    /** @var string | (Closure(mixed ...): string) | null */
    protected string | Closure | null $globalSearchResultTitle = null;

    /** @var array<string, string> | (Closure(mixed ...): array<string, mixed>) */
    protected array | Closure $globalSearchResultDetails = [];

    /** @var string | (Closure(mixed ...): ?string) | null */
    protected string | Closure | null $globalSearchResultUrl = null;

    public function globallySearchable(bool $condition = true): static
    {
        $this->isGloballySearchable = $condition;

        return $this;
    }

    final public function canGloballySearch(): bool
    {
        return $this->prepareGlobalSearch() !== null;
    }

    /** @param list<string> | Closure | null $attributes */
    public function globallySearchableAttributes(array | Closure | null $attributes): static
    {
        $this->globallySearchableAttributes = $attributes;

        return $this;
    }

    /** @return list<string> */
    public function getGloballySearchableAttributes(): array
    {
        if ($this->globallySearchableAttributes instanceof Closure) {
            return $this->evaluate($this->globallySearchableAttributes);
        }

        return $this->globallySearchableAttributes ?? array_keys(array_filter(
            $this->viewableAttributes($this->readableDisplayAttributes(app($this->getModel()), null)),
            static fn (Attribute $attribute): bool => $attribute->isSearchable(),
        ));
    }

    public function globalSearchResultsLimit(int $limit): static
    {
        $this->globalSearchResultsLimit = $limit;

        return $this;
    }

    public function getGlobalSearchResultsLimit(): int
    {
        return $this->globalSearchResultsLimit;
    }

    public function globalSearchSort(?int $sort): static
    {
        $this->globalSearchSort = $sort;

        return $this;
    }

    public function getGlobalSearchSort(): ?int
    {
        return $this->globalSearchSort;
    }

    public function splitGlobalSearchTerms(bool $condition = true): static
    {
        $this->shouldSplitGlobalSearchTerms = $condition;

        return $this;
    }

    public function shouldSplitGlobalSearchTerms(): bool
    {
        return $this->shouldSplitGlobalSearchTerms;
    }

    public function globalSearchResultTitle(string | Closure | null $title): static
    {
        $this->globalSearchResultTitle = $title;

        return $this;
    }

    public function getGlobalSearchResultTitle(Record $record): string
    {
        if ($this->globalSearchResultTitle instanceof Closure) {
            return $this->evaluate($this->globalSearchResultTitle, ['record' => $record]);
        }

        return $this->globalSearchResultTitle ?? DataSource::label($record->attributes, $this->getRecordTitleAttribute(), $record->key);
    }

    /** @param array<string, string> | Closure $details */
    public function globalSearchResultDetails(array | Closure $details): static
    {
        $this->globalSearchResultDetails = $details;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getGlobalSearchResultDetails(Record $record): array
    {
        if ($this->globalSearchResultDetails instanceof Closure) {
            return $this->evaluate($this->globalSearchResultDetails, ['record' => $record]);
        }

        return array_map(static fn (string $path): mixed => $record->attributes[$path] ?? null, $this->globalSearchResultDetails);
    }

    public function globalSearchResultUrl(string | Closure | null $url): static
    {
        $this->globalSearchResultUrl = $url;

        return $this;
    }

    public function getGlobalSearchResultUrl(Record $record): ?string
    {
        if ($this->globalSearchResultUrl !== null) {
            return $this->globalSearchResultUrl instanceof Closure
                ? $this->evaluate($this->globalSearchResultUrl, ['record' => $record])
                : $this->globalSearchResultUrl;
        }

        return $this->defaultGlobalSearchResultUrl($record);
    }

    /** @param  list<string>  $dialogs */
    private function defaultGlobalSearchResultUrl(Record $record, ?Model $row = null, array $dialogs = []): ?string
    {
        $panel = $this->resolvePagePanel();
        $model = $row ?? app($this->getModel());
        $key = $model->getRouteKeyName() === $model->getKeyName() ? $record->key : ($record->attributes[$model->getRouteKeyName()] ?? null);

        if (! is_int($key) && ! is_string($key)) {
            return null;
        }

        if ($row) {
            $routeKey = $row->getRouteKey();

            if ((! is_string($routeKey) && ! is_int($routeKey)) || (string) $routeKey !== (string) $key) {
                return null;
            }
        }

        foreach (['view', 'edit'] as $name) {
            if (! $this->hasPage($name)) {
                continue;
            }

            $page = $panel->getResourcePage($this, $name);

            if (str_contains($page->getSlug(), '{record}') && $panel->canAccessPageDestination($page, (string) $key, record: $row, parents: $this->getParentRouteKeys())) {
                return $this->getUrl($name, ['record' => $key], isAbsolute: false);
            }
        }

        if ($row === null) {
            return null;
        }

        // Without an accessible record page, open the record's dialog on the list.
        foreach ($dialogs as $name) {
            if (($name === 'edit') && ! $this->canEdit($row)) {
                continue;
            }

            $parameters = ['tableAction' => $name, 'tableActionRecord' => (string) $record->key];

            if ($panel->canAccessPageDestination($panel->getResourcePage($this, 'index'), null, http_build_query($parameters), parents: $this->getParentRouteKeys())) {
                return $this->getUrl(parameters: $parameters, isAbsolute: false);
            }
        }

        return null;
    }

    /**
     * The `view` and `edit` record actions that open their dialog from a URL, in that order.
     *
     * @return list<string>
     */
    private function getUrlRecordDialogs(): array
    {
        $components = $this->getTable()->getRecordActions();
        $dialogs = [];

        while (($component = array_pop($components)) !== null) {
            if ($component instanceof Action && in_array($component->getKey(), ['view', 'edit'], true) && $component->opensFromUrl()) {
                $dialogs[] = $component->getKey();
            }

            if ($component instanceof ActionGroup && ! $component->hasDynamicSchema()) {
                array_push($components, ...$component->getSchema()->getComponents());
            }
        }

        return array_values(array_intersect(['view', 'edit'], $dialogs));
    }

    /** @return array{Builder<Model>, array<string, Attribute>, ListSearch}|null */
    private function prepareGlobalSearch(): ?array
    {
        // A nested resource only searches the parent of the current page, never every parent's records.
        if (! $this->isGloballySearchable || ! $this->hasCurrentParentRecord() || ! $this->canViewAny()) {
            return null;
        }

        $matcher = app(ListSearch::class, ['global' => [], 'individual' => [], 'enabled' => true, 'split' => $this->shouldSplitGlobalSearchTerms()]);
        $list = $this->getList();
        $query = $this->scopedQuery($list, PaginationMode::Simple);
        $model = $query->getModel();
        $attributes = $this->viewableAttributes($this->readableDisplayAttributes($model, $list?->hasExplicitOnly() ? $list->getOnly() : null));
        $targets = $this->getGloballySearchableAttributes();
        $columns = $this->getTableDefinition()->getColumns() ?? [];

        foreach ($attributes as $name => $attribute) {
            if (isset($columns[$name]) && $columns[$name]->hasAggregate()) {
                unset($attributes[$name]);

                continue;
            }

            if (str_contains($name, '.')) {
                [$relationship, $field] = explode('.', $name, 2);
                $relationships ??= $this->getRelationships();
                $target = [null, $relationship, $field, null];

                if (! in_array($relationship, $relationships, true) || $field === '*' || ! $this->canReadRelatedValue($query, $target, $this)) {
                    unset($attributes[$name]);

                    continue;
                }

                if ($attribute->getAttributeCase()?->getAttribute()->hasViewAuthorizationCallback()) {
                    continue;
                }

                $matcher->related[$name] = fn () => $this->relatedQuery($query, $target);
            }

            if (in_array($name, $targets, true)) {
                $matcher->global[] = $name;
            }
        }

        return $matcher->global ? [$query, $attributes, $matcher] : null;
    }

    /** @return list<array{title: string, url: string, details: list<array{label: string, value: string}>}> */
    final public function getGlobalSearchResults(string $search): array
    {
        $prepared = $this->prepareGlobalSearch();

        if (! $prepared) {
            return [];
        }

        [$query, $attributes, $matcher] = $prepared;

        if (! $matcher->resolve($search, [])->searchWords) {
            return [];
        }

        $limit = $this->getGlobalSearchResultsLimit();

        if ($limit < 1) {
            throw new InvalidArgumentException('Expected a positive global search results limit.');
        }

        if ($this->hasPage('view') || $this->hasPage('edit')) {
            $binding = $this->getRecordRouteBindingEloquentQuery();
            $this->prepareTenantQuery($binding)?->scope($binding);
            $this->restrictQuery($query, $binding->applyScopes(), PaginationMode::Simple);
        }

        $scope = $query;
        $query = clone $scope;
        $matcher->apply($query);

        if ($query->getQuery()->columns === null) {
            $query->select($query->qualifyColumn('*'));
        }

        // Collections participate through `exists` only. Never load every child of a matching record.
        $collections = [];

        foreach ($attributes as $name => $attribute) {
            if (! str_contains($name, '.')) {
                continue;
            }

            [$relationship] = explode('.', $name, 2);
            $relation = $query->getRelation($relationship);

            if ($relation instanceof HasMany || $relation instanceof BelongsToMany) {
                $collections[$name] = $attribute;
                unset($attributes[$name]);
            }
        }

        $this->selectAttributes($query, $attributes);
        $loads = [];

        // Policies and accessors can also depend on the resource's own to-one eager loads.
        foreach ($query->getEagerLoads() as $name => $load) {
            if (str_contains($name, '.')) {
                continue;
            }

            $relation = $query->getRelation($name);

            if (! $relation instanceof HasOne && (! $relation instanceof BelongsTo || $relation instanceof MorphTo)) {
                continue;
            }

            if (! is_callable($load)) {
                throw new LogicException("Expected an eager load callback for [{$name}].");
            }

            $loads[$name] = static function (Relation $relation) use ($load): void {
                $load($relation);
                $relation->getQuery()->setEagerLoads([]);

                if ($relation instanceof HasOne) {
                    $relation->limit(1);
                }
            };
        }

        $query->setEagerLoads($loads);
        $query->orderBy($query->getModel()->getQualifiedKeyName())->limit($limit);
        $rows = $query->get();
        $matches = [];
        $results = [];
        $customUrl = $this->globalSearchResultUrl !== null || new ReflectionMethod($this, 'getGlobalSearchResultUrl')->getDeclaringClass()->getName() !== self::class;
        $dialogs = ($customUrl || ! $this->hasPage('index')) ? [] : $this->getUrlRecordDialogs();

        foreach ($rows as $row) {
            if (! $this->canView($row)) {
                continue;
            }

            $record = $this->toRecord($row, $attributes);
            $readable = $this->visibleAttributes($row, $collections);
            $visible = array_filter($matcher->global, static fn (string | Closure $name): bool => is_string($name) && (isset($record->attributes[$name]) || isset($readable[$name])));

            if ($visible === []) {
                continue;
            }

            // Recheck the bounded candidates once per set of readable fields, using the database's matching rules.
            if ($visible !== $matcher->global) {
                $selection = implode(',', array_keys($visible));

                if (! isset($matches[$selection])) {
                    $restricted = clone $matcher;
                    $restricted->global = $visible;
                    $candidates = (clone $scope)->whereKey($rows->modelKeys());
                    $restricted->apply($candidates);
                    $matches[$selection] = $candidates->toBase()->select($row->getQualifiedKeyName())->pluck($row->getKeyName())->flip();
                }

                if (! $matches[$selection]->has($record->key)) {
                    continue;
                }
            }

            $url = $customUrl ? $this->getGlobalSearchResultUrl($record) : $this->defaultGlobalSearchResultUrl($record, $row, $dialogs);

            if ($url === null || blank($url) || ($customUrl && ! $this->resolvePagePanel()->canOpenGlobalSearchResult($this, $row, $url))) {
                continue;
            }

            $details = [];

            foreach ($this->getGlobalSearchResultDetails($record) as $label => $value) {
                $value = match (true) {
                    $value instanceof UnitEnum => EnumPresentation::label($value),
                    $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
                    is_bool($value) => $value ? 'true' : 'false',
                    default => $value,
                };

                if (is_scalar($value) && filled((string) $value)) {
                    $details[] = ['label' => $label, 'value' => (string) $value];
                }
            }

            $results[] = ['title' => $this->getGlobalSearchResultTitle($record), 'url' => $url, 'details' => $details];
        }

        return $results;
    }
}
