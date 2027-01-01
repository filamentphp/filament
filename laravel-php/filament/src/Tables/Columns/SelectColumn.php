<?php

namespace Filament\Tables\Columns;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\FormState;
use Filament\Forms\SelectOption;
use Filament\Resources\Record;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use ReflectionFunction;
use UnitEnum;

class SelectColumn extends EditableColumn
{
    /** The column's own options callback, which a request may load once. */
    protected ?Closure $options = null;

    protected bool $hasOptions = false;

    protected bool | Closure $areOptionsRemembered = true;

    public function getType(): string
    {
        return 'select-column';
    }

    protected function getFieldClass(): string
    {
        return CellSelect::class;
    }

    /** @param array<array-key, string | Htmlable | UnitEnum | array<array-key, string | Htmlable | UnitEnum | SelectOption> | SelectOption> | Arrayable<*, *> | class-string<UnitEnum> | Closure | null $options */
    public function options(array | Arrayable | string | Closure | null $options): static
    {
        $this->options = $options instanceof Closure ? $options : null;
        $this->hasOptions = true;

        return $this->configureSelect(static fn (Select $select) => $select->options($options));
    }

    /** @param class-string<BackedEnum> | Closure | null $enum */
    public function enum(string | Closure | null $enum): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->enum($enum));
    }

    public function native(bool | Closure $condition = true): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->native($condition));
    }

    /** @param bool | list<string> | Closure $condition */
    public function searchableOptions(bool | array | Closure $condition = true): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->searchable($condition));
    }

    public function getOptionLabelsUsing(?Closure $callback): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->getOptionLabelsUsing($callback));
    }

    public function noOptionsMessage(string | Closure | null $message): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->noOptionsMessage($message));
    }

    public function noOptionsSearchResultsMessage(string | Closure | null $message): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->noSearchResultsMessage($message));
    }

    public function optionsSearchPrompt(string | Closure | null $message): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->searchPrompt($message));
    }

    public function optionsSearchingMessage(string | Closure | null $message): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->searchingMessage($message));
    }

    public function optionsSearchDebounce(int | Closure $debounce): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->searchDebounce($debounce));
    }

    public function searchOptionLabels(bool | Closure $condition = true): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->searchLabels($condition));
    }

    public function searchOptionValues(bool | Closure $condition = true): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->searchValues($condition));
    }

    public function forceOptionsSearchCaseInsensitive(bool | Closure | null $condition = true): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->forceSearchCaseInsensitive($condition));
    }

    public function optionsLimit(int | Closure $limit): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->optionsLimit($limit));
    }

    public function wrapOptionLabels(bool | Closure $condition = true): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->wrapOptionLabels($condition));
    }

    public function selectablePlaceholder(bool | Closure $condition = true): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->selectablePlaceholder($condition));
    }

    /** @param string | Expression<string> | Closure | null $placeholder */
    public function placeholder(string | Expression | Closure | null $placeholder): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->placeholder($placeholder));
    }

    public function disableOptionWhen(?Closure $callback): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->disableOptionWhen($callback));
    }

    public function optionsRelationship(string | Closure | null $name = null, string | Closure | null $titleAttribute = null, ?Closure $modifyQueryUsing = null): static
    {
        $this->options = null;
        $this->hasOptions = true;

        return $this->configureSelect(static fn (Select $select) => $select->relationship($name, $titleAttribute, $modifyQueryUsing));
    }

    public function authorizeOptionUsing(?Closure $callback): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->authorizeOptionUsing($callback));
    }

    public function getOptionLabelFromRecordUsing(?Closure $callback): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->getOptionLabelFromRecordUsing($callback));
    }

    public function preloadOptions(bool | Closure $condition = true): static
    {
        return $this->configureSelect(static fn (Select $select) => $select->preload($condition));
    }

    public function rememberOptions(bool | Closure $condition = true): static
    {
        $this->areOptionsRemembered = $condition;

        return $this;
    }

    /** The props of the select that a cell shows, leaving out its field wrapper. */
    private const array SELECT_PROPS = ['placeholder', 'native', 'loadingPlaceholder', 'searchable', 'searchesServer', 'searchesPages', 'options', 'optionLabels', 'searchDebounce', 'optionsLimit', 'searchLabels', 'searchValues', 'wrapOptionLabels', 'selectablePlaceholder', 'noOptionsMessage', 'noSearchResultsMessage', 'searchPrompt', 'searchingMessage'];

    protected function getCellProps(Context $context, mixed $state, Record $record): array
    {
        $props = parent::getCellProps($context, $state, $record);
        [$select, $here] = $this->getCellField($context, $props['state']);
        assert($select instanceof Select);

        return [...$props, ...array_intersect_key($select->getProps($here), array_flip(self::SELECT_PROPS))];
    }

    /** A cell holds one value, so the select is never multiple. */
    protected function getField(): Select
    {
        $select = parent::getField();
        assert($select instanceof Select);

        return $select->multiple(false);
    }

    /**
     * Notes the chosen values of a page's cells, so each cell's labels load with one lookup for every cell with the same dependencies.
     *
     * @internal
     *
     * @param  list<array{Context, Record}>  $cells
     */
    public function prepareCells(array $cells): void
    {
        $select = $this->getField();

        if (($cells === []) || ! $select->searchesServer()) {
            return;
        }

        $pages = [];

        foreach ($cells as [$context, $display]) {
            $state = $select->toBrowser($context, Column::getCellProps($context, $this->getState($context, $display), $display)['state']);

            if (! is_string($state) || ($state === '')) {
                continue;
            }

            $values = $this->getCellState($context, $select, $state);

            if ($context->at(new FormState($values))->evaluateBoolean($this->areOptionsRemembered, parameters: ['column' => $this])) {
                $pages[$this->getRequestKey($values)][$state] = true;
            }
        }

        foreach ($pages as $key => $values) {
            $cells[0][0]->request->attributes->set("{$key}.page", array_map(strval(...), array_keys($values)));
            $cells[0][0]->request->attributes->remove("{$key}.labels");
        }
    }

    protected function getCellField(Context $context, mixed $state): array
    {
        $select = $this->getField();
        assert($select instanceof CellSelect);
        $values = $this->getCellState($context, $select, $state);
        $here = $context->at(new FormState($values));
        $source = $this->hasOptions ? $this->options : $this->attributeCase?->getAttribute()->getOptions();
        $key = $this->getRequestKey($values);
        $remembers = $here->evaluateBoolean($this->areOptionsRemembered, parameters: ['column' => $this]);
        /** @var list<string> $page */
        $page = $remembers ? $context->request->attributes->get("{$key}.page", []) : [];
        $select->pageLabels($page, "{$key}.labels");

        // A callback that reads the row's record or the cell's own value runs for each row. A paginated search loads no starting list.
        $parameters = $source instanceof Closure ? array_column(new ReflectionFunction($source)->getParameters(), 'name') : [];

        if ($source instanceof Closure && ! array_intersect($parameters, ['state', 'rawState', 'page', 'perPage']) && ! $this->usesRecord($source, hasState: false) && $remembers) {
            $searchesServer = $select->searchesServer();
            $load = static function (Context $context) use ($key, $source, $select, $searchesServer): mixed {
                if (! $context->request->attributes->has($key)) {
                    $context->request->attributes->set($key, $context->evaluate($source, $select, $searchesServer ? ['search' => null] : []));
                }

                return $context->request->attributes->get($key);
            };

            // A server search loads only its starting list once; each search still runs.
            $select->options($searchesServer
                ? static fn (Context $context, ?string $search): mixed => $search === null ? $load($context) : $context->evaluate($source, $select, ['search' => $search])
                : static fn (Context $context): mixed => $load($context));
        }

        return [$select, $here];
    }

    /**
     * The key under which a request remembers this column's options and labels for cells whose dependencies have these values.
     *
     * @param  array<string, mixed>  $values
     */
    private function getRequestKey(array $values): string
    {
        return 'filament.select-column.' . spl_object_id($this) . '.' . json_encode(array_slice($values, 1));
    }

    /** @param Closure(Select): mixed $configure */
    private function configureSelect(Closure $configure): static
    {
        $this->configureField[] = static function (EditableColumn $column, Field $field) use ($configure): void {
            assert($field instanceof Select);
            $configure($field);
        };

        return $this;
    }
}
