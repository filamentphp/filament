<?php

namespace Filament\Forms\Components;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Expression;
use Filament\Forms\Components\Concerns\HasAffixes;
use Filament\Forms\Components\Concerns\HasOptions;
use Filament\Forms\Components\Concerns\HasRelationshipOptions;
use Filament\Forms\Components\Concerns\ManagesOptions;
use Filament\Forms\Concerns\CanLimitItemCount;
use Filament\Forms\Rules\SelectValue;
use Filament\Forms\SelectOption;
use Filament\Forms\SelectOptionPage;
use Filament\Localization;
use Filament\Persistence\Association;
use Filament\Schemas\Method;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use LogicException;
use ReflectionFunction;
use stdClass;
use Traversable;
use UnitEnum;
use WeakMap;

/**
 * @phpstan-import-type SelectOptionData from SelectOption
 *
 * @phpstan-type SelectOptionGroupData array{label: string, options: list<SelectOptionData>}
 */
class Select extends Field implements Association
{
    use CanLimitItemCount;
    use HasAffixes;
    use HasOptions {
        hasDisabledOptions as protected;
    }
    use HasRelationshipOptions;
    use ManagesOptions;

    public const int MAX_LABELS = 100;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    private const string BOOLEAN_LABELS = 'filament-forms::components.select.boolean';

    /** @var bool | Expression<bool> | Closure | null */
    protected bool | Expression | Closure | null $isMultiple = null;

    /** @var bool | Expression<bool> | Closure | null */
    protected bool | Expression | Closure | null $isSearchable = null;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isNative = true;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $loadingPlaceholder = null;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $canSelectPlaceholder = true;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $shouldSearchLabels = true;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $shouldSearchValues = false;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $canOptionLabelsWrap = true;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $noOptionsMessage = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $noSearchResultsMessage = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $searchPrompt = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $searchingMessage = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $maxItemsMessage = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $placeholder = null;

    protected int | Closure $searchDebounce = 1000;

    /** @var int | Expression<int> | Closure */
    protected int | Expression | Closure $optionsLimit = 50;

    protected bool $searchesServer = false;

    protected bool $searchesPages = false;

    protected ?Closure $getOptionLabelsUsing = null;

    protected bool $hasDefault = false;

    protected bool $isBoolean = false;

    protected ?Closure $relationshipOptionLabels = null;

    protected bool | Closure $isPreloaded = false;

    /** @var bool | Closure(mixed ...): bool | null */
    protected bool | Closure | null $isSearchForcedCaseInsensitive = null;

    /** @var list<string> | null */
    protected ?array $searchColumns = null;

    /**
     * The typed values of options the label callback returned, per request, so submission reuses what validation resolved.
     *
     * @var WeakMap<Request, array<string, array{state: array<array-key, mixed>, values: array<string, mixed>}>> | null
     */
    private static ?WeakMap $resolvedOptionValues = null;

    public function getType(): string
    {
        return 'select';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && ! $this->hasCreateOptionActionFormSchema() && ! $this->hasEditOptionActionFormSchema() && $this->hasFixedItemSettings() && $this->hasFixedOptions();
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function native(bool | Expression | Closure $condition = true): static
    {
        $this->isNative = $condition;

        return $this;
    }

    public function isNative(Context $context): bool
    {
        return $this->evaluateBoolean($this->isNative, $context, 'native');
    }

    /** @param string | Expression<string> | Closure | null $loadingPlaceholder */
    public function loadingPlaceholder(string | Expression | Closure | null $loadingPlaceholder): static
    {
        $this->loadingPlaceholder = $loadingPlaceholder;

        return $this;
    }

    public function getLoadingPlaceholder(Context $context): ?string
    {
        return $this->evaluateText($this->loadingPlaceholder, $context, 'loadingPlaceholder');
    }

    public function hasLocalItemDefault(): bool
    {
        if (! is_bool($this->getFixedMultiple()) || $this->fillUsing !== null) {
            return false;
        }

        return parent::hasLocalItemDefault()
            || (is_array($this->default) && array_is_list($this->default) && array_all($this->default, static fn (mixed $value): bool => is_scalar($value)));
    }

    public static function fromAttribute(HasAttribute $case): static
    {
        $field = parent::fromAttribute($case);
        $attribute = $case->getAttribute();

        return $field->options($attribute->getOptions() ?? static fn (Context $context) => $attribute->getOptions($context->getSubjectType()));
    }

    public static function fromPivotAttribute(HasAttribute $case): static
    {
        $field = parent::fromPivotAttribute($case);
        $name = $case->getAttribute()->getName();

        // The form's subject is the related record, so the field can't infer options from a cast on the pivot model.
        return $field->options($case->getAttribute()->getOptions() ?? throw new LogicException("Define the options of pivot attribute [{$name}] on the attribute."));
    }

    /** @param array<array-key, string | Htmlable | UnitEnum | array<array-key, string | Htmlable | UnitEnum | SelectOption> | SelectOption> | Arrayable<*, *> | class-string<UnitEnum> | Expression<mixed> | Closure | null $options */
    public function options(array | Arrayable | string | Expression | Closure | null $options): static
    {
        $this->isBoolean = false;
        $parameters = $options instanceof Closure ? array_column(new ReflectionFunction($options)->getParameters(), 'name') : [];
        $this->searchesPages = in_array('page', $parameters, true) || in_array('perPage', $parameters, true);
        $this->searchesServer = $this->searchesPages || in_array('search', $parameters, true);

        if ($this->hasRelationship() && ! $this->searchesServer) {
            // A local list labels and validates its own options; saving still authorizes each related record.
            $this->getOptionLabelsUsing = null;
        }

        return $this->setOptions($options);
    }

    public function boolean(?string $trueLabel = null, ?string $falseLabel = null): static
    {
        $this->options(array_filter([1 => $trueLabel, 0 => $falseLabel], is_string(...)));
        $this->isBoolean = true;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function multiple(bool | Expression | Closure $condition = true): static
    {
        $this->isMultiple = $condition;

        return $this;
    }

    public function isMultiple(Context $context): bool
    {
        return $this->evaluateBoolean($this->getMultipleSetting($context), $context);
    }

    /**
     * Without `multiple()`, a relationship select follows its relationship's kind.
     *
     * @return bool | Expression<bool> | Closure
     */
    protected function getMultipleSetting(Context $context): bool | Expression | Closure
    {
        return $this->isMultiple ?? ($this->hasRelationship() && $this->isRelationshipMultiple($context));
    }

    /** Returns `null` when a callback, an expression or the relationship decides. */
    protected function getFixedMultiple(): ?bool
    {
        if ($this->isMultiple === null) {
            return $this->hasRelationship() ? null : false;
        }

        return is_bool($this->isMultiple) ? $this->isMultiple : null;
    }

    protected function getInspectedSettings(Context $context): array
    {
        return [
            ...parent::getInspectedSettings($context),
            'multiple' => [$this->isMultiple, fn (): bool => $this->isMultiple($context)],
        ];
    }

    public function default(mixed $state): static
    {
        $this->hasDefault = true;

        return parent::default($state);
    }

    public function getDefault(Context $context): mixed
    {
        return (! $this->hasDefault && $this->isMultiple($context))
            ? $this->fillValue($context, [])
            : parent::getDefault($context);
    }

    /** @param bool | list<string> | Expression<bool> | Closure $condition */
    public function searchable(bool | array | Expression | Closure $condition = true): static
    {
        $this->searchColumns = is_array($condition) ? $condition : null;
        $this->isSearchable = is_array($condition) ? true : $condition;

        return $this;
    }

    public function searchDebounce(int | Closure $debounce): static
    {
        $this->searchDebounce = $debounce;

        return $this;
    }

    public function getSearchDebounce(Context $context): int
    {
        $milliseconds = $context->prop('searchDebounce', $this->searchDebounce, $this);

        if (! is_int($milliseconds) || $milliseconds < 0) {
            throw new LogicException('searchDebounce() must be a non-negative integer number of milliseconds.');
        }

        return $milliseconds;
    }

    /** @param int | Expression<int> | Closure $limit */
    public function optionsLimit(int | Expression | Closure $limit): static
    {
        $this->optionsLimit = $limit;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function searchLabels(bool | Expression | Closure $condition = true): static
    {
        $this->shouldSearchLabels = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function searchValues(bool | Expression | Closure $condition = true): static
    {
        $this->shouldSearchValues = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function selectablePlaceholder(bool | Expression | Closure $condition = true): static
    {
        $this->canSelectPlaceholder = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function wrapOptionLabels(bool | Expression | Closure $condition = true): static
    {
        $this->canOptionLabelsWrap = $condition;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $message */
    public function noOptionsMessage(string | Expression | Closure | null $message): static
    {
        $this->noOptionsMessage = $message;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $message */
    public function noSearchResultsMessage(string | Expression | Closure | null $message): static
    {
        $this->noSearchResultsMessage = $message;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $message */
    public function searchPrompt(string | Expression | Closure | null $message): static
    {
        $this->searchPrompt = $message;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $message */
    public function searchingMessage(string | Expression | Closure | null $message): static
    {
        $this->searchingMessage = $message;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $message */
    public function maxItemsMessage(string | Expression | Closure | null $message): static
    {
        $this->maxItemsMessage = $message;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $placeholder */
    public function placeholder(string | Expression | Closure | null $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function getOptionLabelsUsing(?Closure $callback): static
    {
        $this->getOptionLabelsUsing = $callback;

        return $this;
    }

    public function disableOptionWhen(?Closure $callback): static
    {
        $this->isOptionDisabled = $callback === null ? [] : [$callback];

        return $this;
    }

    public function relationship(string | Closure | null $name = null, string | Closure | null $titleAttribute = null, ?Closure $modifyQueryUsing = null, bool $ignoreRecord = false): static
    {
        $this->relationshipName = $name ?? $this->getName();
        $this->relationshipTitleAttribute = $titleAttribute;
        $this->modifyRelationshipQueryUsing = $modifyQueryUsing;
        $this->shouldIgnoreRelationshipRecord = $ignoreRecord;
        $this->relationshipOptionLabels = static fn (self $component, Context $context, array $values): array => $component->relationshipOptions($context, $values);

        return $this
            ->options(static fn (self $component, Context $context, ?string $search, int $page, int $perPage): SelectOptionPage => $component->getOptionsPageFromRelationship($context, $search, $page, $perPage))
            ->getOptionLabelsUsing($this->relationshipOptionLabels);
    }

    public function preload(bool | Closure $condition = true): static
    {
        $this->isPreloaded = $condition;

        return $this;
    }

    public function isPreloaded(Context $context): bool
    {
        return $this->evaluateBoolean($this->isPreloaded, $context);
    }

    /** As in Classic, a multiple select is searchable until `searchable(false)`. Other remote options search only with `searchable()`. */
    public function isSearchable(Context $context): bool
    {
        $default = ($this->hasRelationship() || ! $this->searchesServer()) ? $this->getMultipleSetting($context) : false;

        return $this->evaluateBoolean($this->isSearchable ?? $default, $context, $this->hasRelationship() ? null : 'searchable');
    }

    /** @return list<string> | null */
    public function getSearchColumns(?Context $context = null): ?array
    {
        return $this->searchColumns;
    }

    public function forceSearchCaseInsensitive(bool | Closure | null $condition = true): static
    {
        $this->isSearchForcedCaseInsensitive = $condition;

        return $this;
    }

    public function isSearchForcedCaseInsensitive(Context $context): ?bool
    {
        return $this->evaluate($this->isSearchForcedCaseInsensitive, $context);
    }

    public function getOptionsPageFromRelationship(Context $context, ?string $search, int $page, int $perPage): SelectOptionPage
    {
        return $this->getRelationshipOptionsSlice($context, $search, ($page - 1) * $perPage, $perPage);
    }

    /** Pages count only authorized options, so a later slice rechecks the records before it. */
    protected function getRelationshipOptionsSlice(Context $context, ?string $search, int $skip, int $limit): SelectOptionPage
    {
        $search = $search === '' ? null : $search;

        if ($search === null && $this->isSearchable($context) && ! $this->isPreloaded($context)) {
            return SelectOptionPage::make([], hasMore: false);
        }

        [$query, $key] = $this->optionSource($context, $search, false);

        if ($search !== null) {
            $columns = array_map($query->qualifyColumn(...), $this->getSearchColumns($context) ?? [$this->getRelationshipTitleAttribute($context) ?? $key]);
            $insensitive = $this->isSearchForcedCaseInsensitive($context) ?? true;
            $query->withGlobalScope('filament_search', static fn (Builder $query) => $query->where(static function (Builder $query) use ($columns, $search, $insensitive): void {
                foreach ($columns as $column) {
                    if ($insensitive) {
                        $query->orWhereLike($column, '%' . $search . '%');
                    } else {
                        $query->orWhere($column, 'like', '%' . $search . '%');
                    }
                }
            }));
        }

        if ($query->getQuery()->columns === null) {
            $query->select($query->qualifyColumn('*'));
        }

        $options = [];
        $seen = [];

        foreach ($query->lazy($limit + 1) as $record) {
            $value = $record->getAttribute($key);

            // A joined or unioned modifier can return a record more than once.
            if ((! is_string($value) && ! is_int($value) && ! $value instanceof BackedEnum) || isset($seen[$text = (string) ($value instanceof BackedEnum ? $value->value : $value)])) {
                continue;
            }
            $seen[$text] = true;

            if (! $this->canUseOption($context, $record)) {
                continue;
            }

            if ($skip > 0) {
                $skip--;

                continue;
            }

            if (count($options) === $limit) {
                return SelectOptionPage::make($options, hasMore: true);
            }
            $options[] = SelectOption::make($value, $this->getOptionLabelFromRecord($context, $record));
        }

        return SelectOptionPage::make($options, hasMore: false);
    }

    protected function getEnabledRelationshipLabels(Context $context, array $options): array
    {
        return $this->getEnabledLabels(static::flattenOptions($this->applyOptionDisabling($context, $this->normalizeOptions($options))));
    }

    public function searchesServer(): bool
    {
        return $this->searchesServer;
    }

    public function validate(): void
    {
        if (! $this->hasRelationship() && (
            $this->isPreloaded !== false ||
            $this->pivotData !== [] ||
            $this->searchColumns !== null ||
            $this->authorizeOptionUsing !== null ||
            $this->hasOptionLabelFromRecordUsingCallback() ||
            $this->isSearchForcedCaseInsensitive
        )) {
            throw new LogicException('Relationship option settings require relationship().');
        }

        if ($this->hasRelationship() && $this->authorizeOptionUsing === null) {
            throw new LogicException('A relationship select requires authorizeOptionUsing().');
        }

        if ($this->hasRelationship() && $this->relationshipTitleAttribute === null && ! $this->hasOptionLabelFromRecordUsingCallback()) {
            throw new LogicException('Provide a relationship title attribute or getOptionLabelFromRecordUsing().');
        }

        if ($this->searchesServer() !== ($this->getOptionLabelsUsing !== null)) {
            throw new LogicException('A select must configure remote options() and getOptionLabelsUsing() together; the label callback validates chosen values.');
        }

        if (is_int($this->searchDebounce) && $this->searchDebounce < 0) {
            throw new LogicException('searchDebounce() must be a non-negative integer number of milliseconds.');
        }

        $this->validateItemCountConfiguration();

        if (is_int($this->optionsLimit) && $this->optionsLimit < 1) {
            throw new LogicException('optionsLimit() must be a positive integer.');
        }

        $this->validateOptions();
    }

    /** @return list<SelectOptionData | SelectOptionGroupData> */
    public function getOptions(Context $context): array
    {
        if ($this->searchesPages) {
            return [];
        }

        $options = $this->evaluateOptions($context, $this->searchesServer() ? ['search' => null] : []);

        return $this->applyOptionDisabling($context, $this->normalizeOptions($options));
    }

    /**
     * @param  list<string>  $values
     * @return list<SelectOptionData>
     */
    public function resolveOptions(Context $context, array $values): array
    {
        return $this->resolveOptionBatch($context, $values, cacheForSubmission: true);
    }

    /**
     * @param  list<string>  $values
     * @return list<SelectOptionData>
     */
    protected function resolveOptionBatch(Context $context, array $values, bool $cacheForSubmission): array
    {
        if (! $this->searchesServer()) {
            return static::flattenOptions($this->getOptions($context));
        }

        if ($values === []) {
            return [];
        }

        $isolated = clone $context;
        $isolated->state = clone $context->state;
        $resolved = $this->evaluate($this->getOptionLabelsUsing, $isolated, ['values' => $values]);
        $options = static::flattenOptions($this->normalizeOptions($resolved));

        if ($cacheForSubmission) {
            $cache = self::$resolvedOptionValues ??= new WeakMap;
            $cache[$context->request] = [...($cache[$context->request] ?? []), $this->getResolvedOptionValuesKey($context, $values) => ['state' => $context->state->all(), 'values' => $this->getOptionValues($context, $resolved, fromLabels: true)]];
        }

        $requested = array_fill_keys($values, true);
        $matched = [];

        foreach ($options as $option) {
            $value = $option['value'];

            if (! isset($requested[$value])) {
                continue;
            }

            if (isset($matched[$value]) && $matched[$value] !== $option) {
                throw new LogicException('The select label callback returned conflicting options for the same value.');
            }
            $matched[$value] = $option;
        }

        $ordered = [];

        foreach ($values as $value) {
            if (isset($matched[$value])) {
                $ordered[] = $matched[$value];
            }
        }

        return $this->disableOptions($context, $ordered, $this->getSiblingRepeaterItemValues($context));
    }

    /**
     * @param  list<SelectOptionData | SelectOptionGroupData>  $options
     * @return list<SelectOptionData | SelectOptionGroupData>
     */
    protected function applyOptionDisabling(Context $context, array $options): array
    {
        $siblingValues = $this->getSiblingRepeaterItemValues($context);

        return array_map(fn (array $option): array => array_key_exists('options', $option)
            ? ['label' => $option['label'], 'options' => $this->disableOptions($context, $option['options'], $siblingValues)]
            : $this->disableOptions($context, [$option], $siblingValues)[0], $options);
    }

    /**
     * @param  list<SelectOptionData | SelectOptionGroupData>  $options
     * @return list<SelectOptionData>
     */
    public static function flattenOptions(array $options): array
    {
        $flat = [];

        foreach ($options as $option) {
            if (array_key_exists('options', $option)) {
                array_push($flat, ...$option['options']);
            } else {
                $flat[] = $option;
            }
        }

        return $flat;
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        $selection = $this->getPersistedSelection($context);

        if ($selection === null) {
            return null;
        }

        if (! $this->isMultiple($context)) {
            return $this->toText(is_array($value) && array_is_list($value) ? ($value[0] ?? null) : $value);
        }

        return $this->toMultiple($value === null && $selection !== false && $context->getRaw($this->getName()) === null ? $selection : $value);
    }

    /** @return list<mixed> */
    private function toMultiple(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $values = $value instanceof Traversable || (is_array($value) && array_is_list($value)) ? $value : [$value];
        $seen = [];
        $result = [];

        foreach ($values as $value) {
            $value = $this->toText($value);

            if (is_string($value)) {
                if (isset($seen[$value])) {
                    continue;
                }
                $seen[$value] = true;
            }
            $result[] = $value;
        }

        return $result;
    }

    protected function toText(mixed $value): mixed
    {
        return match (true) {
            is_bool($value) && $this->isBoolean => $value ? '1' : '0',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            $value instanceof UnitEnum => static::getEnumCaseValue($value),
            default => $value,
        };
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        return match (true) {
            // Validate a stale read-only draft against the current links, without submitting them for synchronization.
            $value === null && $this->isMultiple($context) => $this->toMultiple($this->getPersistedSelection($context) ?: []),
            $value === '' && ! $this->isMultiple($context) => null,
            default => $value,
        };
    }

    /** Validation checks the text the browser holds, so each chosen value becomes its option's own value only afterwards. */
    public function submitValue(Context $context, mixed $value): mixed
    {
        if ($value !== null && $value !== []) {
            $values = match (true) {
                $this->isBoolean => ['1' => true, '0' => false],
                $this->searchesServer() => $this->getResolvedOptionValues($context, is_array($value) ? $value : [$value]),
                default => $this->getOptionValues($context, $this->evaluateOptions($context)),
            };
            $convert = static fn (mixed $item): mixed => is_string($item) && array_key_exists($item, $values) ? $values[$item] : $item;
            $value = is_array($value) ? array_map($convert, $value) : $convert($value);
        }

        return parent::submitValue($context, $value);
    }

    /**
     * The typed values of the chosen options that the label callback returned, reusing what validation resolved while the state is unchanged.
     *
     * @param  array<mixed>  $values
     * @return array<string, mixed>
     */
    protected function getResolvedOptionValues(Context $context, array $values): array
    {
        // Validation bounds the values, but a repeater item's snapshot submits without it.
        $values = array_slice(array_values(array_unique(array_filter($values, is_string(...)))), 0, static::MAX_LABELS);
        $key = $this->getResolvedOptionValuesKey($context, $values);
        $resolved = self::$resolvedOptionValues[$context->request][$key] ?? null;

        if (($resolved['state'] ?? null) !== $context->state->all()) {
            $this->resolveOptions($context, $values);
            $resolved = self::$resolvedOptionValues[$context->request][$key] ?? null;
        }

        return $resolved['values'] ?? [];
    }

    /** @param list<string> $values */
    private function getResolvedOptionValuesKey(Context $context, array $values): string
    {
        return implode("\0", [spl_object_id($this), $context->getContainer(), $this->getName(), ...$values]);
    }

    protected function getTypeRules(Context $context): array
    {
        return [app(SelectValue::class, ['select' => $this, 'context' => $context])];
    }

    /** A fixed multiple select with a fixed minimum number of items rejects a missing value. */
    protected function requiresValue(): bool
    {
        return ($this->getFixedMultiple() === true) && is_int($this->minItems) && ($this->minItems > 0);
    }

    /** Lists fixed options unless the server searches or labels them. A required multiple select needs at least one. */
    public function getJsonSchema(bool $isRequired): array
    {
        $isMultiple = $this->getFixedMultiple();

        if (! is_bool($isMultiple)) {
            return [];
        }

        $value = ['type' => 'string'];
        $values = ($this->searchesServer() || $this->getOptionLabelsUsing !== null) ? null : $this->getFixedOptionValues();

        if ($values !== null) {
            $value['enum'] = $values;
        }

        if (! $isMultiple) {
            return $value;
        }

        $minItems = max(is_int($this->minItems) ? $this->minItems : 0, $isRequired ? 1 : 0);

        return array_filter([
            'type' => 'array',
            'items' => $value,
            'uniqueItems' => true,
            'minItems' => $minItems > 0 ? $minItems : null,
            'maxItems' => is_int($this->maxItems) ? $this->maxItems : null,
        ], static fn (mixed $setting): bool => $setting !== null);
    }

    public function getMethods(): array
    {
        if (! $this->searchesServer()) {
            return parent::getMethods();
        }

        return [...parent::getMethods(), ($this->searchesPages ? 'optionsPage' : 'search') => Method::make(function (Context $context, array $arguments): array {
            $search = $arguments['search'] ?? null;

            if (! is_string($search) && ! ($this->searchesPages && $search === null && array_key_exists('search', $arguments))) {
                throw ValidationException::withMessages(['arguments.search' => Localization::get('filament-forms::validation.select.search_required')]);
            }

            if ($search !== null && ! $this->isSearchable($context)) {
                throw ValidationException::withMessages(['arguments.search' => Localization::get('filament-forms::validation.select.not_searchable')]);
            }

            if (! $this->searchesPages) {
                if ($this->getPersistedSelection($context) === null) {
                    return [];
                }

                $options = $this->evaluateOptions($context, ['search' => $search]);

                return $this->applyOptionDisabling($context, $this->normalizeOptions($options));
            }

            $page = $arguments['page'] ?? null;

            if (! is_int($page) || $page < 1 || $page > 4294967295) {
                throw ValidationException::withMessages(['arguments.page' => Localization::get('filament-forms::validation.select.invalid_page')]);
            }

            if ($this->getPersistedSelection($context) === null) {
                return ['options' => [], 'hasMore' => false];
            }

            $perPage = $this->getOptionsLimit($context);
            $results = $this->evaluateOptions($context, ['search' => $search, 'page' => $page, 'perPage' => $perPage]);

            if ($results instanceof Paginator) {
                $results = SelectOptionPage::make($results->items(), $results->hasMorePages());
            }

            if (! $results instanceof SelectOptionPage) {
                throw new LogicException('Paginated options() must return a SelectOptionPage or a paginator.');
            }

            $options = $this->normalizeOptions($results->options);

            if (count(static::flattenOptions($options)) > $perPage) {
                throw new LogicException('A search page cannot exceed optionsLimit().');
            }

            return ['options' => $this->applyOptionDisabling($context, $options), 'hasMore' => $results->hasMore];
        })];
    }

    public function getOptionsLimit(Context $context): int
    {
        $limit = $context->prop('optionsLimit', $this->optionsLimit, $this);

        if (! is_int($limit) || $limit < 1) {
            throw new LogicException('optionsLimit() must be a positive integer.');
        }

        return $limit;
    }

    /** @return list<string> */
    protected function selectedValues(Context $context): array
    {
        $value = $context->get($this->getName());

        return is_array($value) && array_is_list($value) ? array_values(array_filter($value, is_string(...))) : (is_string($value) && $value !== '' ? [$value] : []);
    }

    /** @return array{label: string, ...<string, mixed>} */
    protected function getSelectFieldProps(Context $context, bool $overLimit): array
    {
        $props = parent::getProps($context);

        if ($overLimit) {
            $props['helperText'] = $context->prop('helperText', Localization::get('filament-forms::components.select.relationship_limit_message', ['limit' => static::MAX_LABELS]), $this);
        }

        return $props;
    }

    public function getProps(Context $context): array
    {
        $overLimit = $this->getPersistedSelection($context) === null;
        $options = $overLimit ? [] : $this->getOptions($context);
        $values = $overLimit ? [] : array_slice(array_values(array_unique($this->selectedValues($context))), 0, static::MAX_LABELS);
        $selectedOptions = $this->searchesServer() ? $this->resolveOptions($context, $values) : static::flattenOptions($options);
        $labels = $this->getEnabledLabels($selectedOptions);

        foreach ($selectedOptions as $option) {
            $labels[$option['value']] ??= $option['label'];
        }
        $optionLabels = [];

        foreach ($values as $value) {
            if (isset($labels[$value])) {
                $optionLabels[$value] = $labels[$value];
            } elseif ($this->searchesServer()) {
                // Override any label remembered from an earlier search.
                $optionLabels[$value] = $value;
            }
        }

        $optionsLimit = $this->getOptionsLimit($context);

        if (! $overLimit && ! $this->hasDisabledOptions() && $this->options instanceof Expression) {
            $context->prop('options', $this->options->mapResults($this->normalizeOptions(...)), $this);
        }

        return [
            ...$this->getSelectFieldProps($context, $overLimit),
            // As in Classic, a disabled select has no default placeholder.
            'placeholder' => $this->placeholder === null
                ? ($this->isDisabled($context) ? null : Localization::get('filament-forms::components.select.placeholder'))
                : $this->evaluateText($this->placeholder, $context, 'placeholder'),
            ...$this->getAffixProps($context),
            'native' => $this->isNative($context),
            'loadingPlaceholder' => $this->getLoadingPlaceholder($context),
            ...($this->hasCreateOptionActionFormSchema() || $this->hasEditOptionActionFormSchema() ? ['managesOptions' => true] : []),
            'multiple' => $this->evaluateBoolean($this->getMultipleSetting($context), $context, 'multiple'),
            'searchable' => $this->isSearchable($context),
            'searchesServer' => $this->searchesServer(),
            ...($this->searchesPages ? ['searchesPages' => true] : []),
            'options' => $options,
            'optionLabels' => (object) $optionLabels,
            'searchDebounce' => $this->getSearchDebounce($context),
            'optionsLimit' => $optionsLimit,
            'searchLabels' => $this->evaluateBoolean($this->shouldSearchLabels, $context, 'searchLabels'),
            'searchValues' => $this->evaluateBoolean($this->shouldSearchValues, $context, 'searchValues'),
            'wrapOptionLabels' => $this->evaluateBoolean($this->canOptionLabelsWrap, $context, 'wrapOptionLabels'),
            ...$this->getItemCountProps($context),
            'maxItemsMessage' => $this->evaluateMessage($this->maxItemsMessage, Localization::get('filament-forms::components.select.max_items_message'), $context, 'maxItemsMessage'),
            'selectablePlaceholder' => $this->evaluateBoolean($this->canSelectPlaceholder, $context, 'selectablePlaceholder'),
            'noOptionsMessage' => $this->evaluateMessage($this->noOptionsMessage, Localization::get('filament-forms::components.select.no_options_message'), $context, 'noOptionsMessage'),
            'noSearchResultsMessage' => $this->evaluateMessage($this->noSearchResultsMessage, Localization::get('filament-forms::components.select.no_search_results_message'), $context, 'noSearchResultsMessage'),
            'searchPrompt' => $this->evaluateMessage($this->searchPrompt, Localization::get('filament-forms::components.select.search_prompt'), $context, 'searchPrompt'),
            'searchingMessage' => $this->evaluateMessage($this->searchingMessage, Localization::get('filament-forms::components.select.searching_message'), $context, 'searchingMessage'),
        ];
    }

    /**
     * Options as the wire sends them: value-to-label arrays, `SelectOption` instances, option records,
     * an enum class or its cases, or groups of any of these under a label.
     *
     * @return list<SelectOptionData | SelectOptionGroupData>
     */
    protected function normalizeOptions(mixed $options): array
    {
        return $this->mapOptions($options, $this->normalizeOption(...));
    }

    /**
     * @template TOption
     *
     * @param  Closure(int | string, mixed): TOption  $map
     * @return list<TOption | array{label: string, options: list<TOption>}>
     */
    protected function mapOptions(mixed $options, Closure $map): array
    {
        $result = [];

        foreach ($this->getOptionItems($options) as $value => $option) {
            if ($option instanceof SelectOption && $option->getOptions() !== null) {
                $option = $option->jsonSerialize();
            } elseif ($option instanceof stdClass) {
                $option = (array) $option;
            } elseif (is_array($option) && ! is_array($option['options'] ?? null)) {
                // In a named group, `value` and `label` are ordinary option values. Lists may contain option records.
                $isRecord = isset($option['value'], $option['label']) && (is_bool($option['disabled'] ?? null) || (is_int($value) && count($option) === 2));

                if (! $isRecord) {
                    $option = ['label' => (string) $value, 'options' => $option];
                }
            }

            if (! (is_array($option) && array_key_exists('options', $option))) {
                $result[] = $map($value, $option);

                continue;
            }

            if (! is_string($option['label'] ?? null) || ! is_array($option['options'])) {
                throw new LogicException('A select option group must have a string label and a list of options.');
            }

            $groupOptions = [];

            foreach ($option['options'] as $groupValue => $groupOption) {
                $groupOptions[] = $map($groupValue, $groupOption);
            }

            $result[] = ['label' => $option['label'], 'options' => $groupOptions];
        }

        return $result;
    }
}
