<?php

namespace Filament\Resources\Filters;

use BackedEnum;
use Closure;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\EnumPresentation;
use Filament\Forms\Components\Select;
use Filament\Forms\SelectOption;
use Filament\Localization;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use ReflectionMethod;
use UnitEnum;

class SelectFilter extends TextFilter
{
    public const EMPTY_RELATIONSHIP_OPTION_KEY = '__empty';

    /** @var array<array-key, string | UnitEnum | SelectOption> | class-string<UnitEnum> | Closure | null */
    protected array | string | Closure | null $options = null;

    protected bool | Closure $isMultiple = false;

    /** @var string | Closure(mixed ...): string | null */
    protected string | Closure | null $relationshipName = null;

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $relationshipTitleAttribute = null;

    protected ?Closure $modifyRelationshipQueryUsing = null;

    protected bool $hasEmptyRelationshipOption = false;

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $emptyRelationshipOptionLabel = null;

    protected ?Closure $authorizeOptionUsing = null;

    protected ?Closure $getOptionLabelFromRecordUsing = null;

    /** @var bool | list<string> | Closure(mixed ...): (bool | list<string>) | null */
    protected bool | array | Closure | null $searchable = null;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isPreloaded = false;

    /** @var int | Closure(mixed ...): ?int | null */
    protected int | Closure | null $optionsLimit = null;

    /** @var bool | Closure(mixed ...): ?bool | null */
    protected bool | Closure | null $isSearchForcedCaseInsensitive = null;

    protected bool | Closure $canSelectPlaceholder = true;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isNative = true;

    /** @var class-string<Model> | null */
    protected ?string $model = null;

    public static function fromAttribute(HasAttribute $case): static
    {
        $filter = parent::fromAttribute($case);
        $options = $case->getAttribute()->getOptions();

        // An options callback or expression takes form context, which filtering a list doesn't have.
        if (is_array($options)) {
            $choices = [];

            foreach ($options as $value => $option) {
                if ($option instanceof SelectOption) {
                    $key = $option->getValue();
                    $key = $key instanceof BackedEnum ? $key->value : $key;

                    // A filter can't group options or use other values as keys.
                    if (($option->getOptions() !== null) || ! (is_string($key) || is_int($key))) {
                        return $filter;
                    }

                    if (! $option->isDisabled()) {
                        $choices[$key] = $option;
                    }
                } elseif ($option instanceof UnitEnum) {
                    $choices[$option instanceof BackedEnum ? $option->value : $option->name] = $option;
                } elseif (is_string($option)) {
                    $choices[$value] = $option;
                } else {
                    return $filter;
                }
            }

            $filter->options = $choices;

            return $filter;
        }

        return is_string($options) ? $filter->options($options) : $filter;
    }

    /** @internal */
    public function forSelection(?Model $model, bool $resolveOptions): static
    {
        if ($this->hasRelationship()) {
            if ($model === null) {
                throw new LogicException("Relationship filter [{$this->getName()}] requires a model.");
            }

            $filter = clone $this;
            $filter->model = $model::class;

            return $filter;
        }

        if ($resolveOptions && $this->options instanceof Closure) {
            $filter = clone $this;
            $filter->options = $this->resolveOptions();

            return $filter;
        }

        if ($model !== null && $this->options === null && is_string($options = $this->attributeCase?->getAttribute()->getOptions($model))) {
            return (clone $this)->options($options);
        }

        return $this;
    }

    /** @param array<int | string, string> | Arrayable<array-key, string> | class-string<UnitEnum> | Closure | null $options */
    public function options(array | Arrayable | string | Closure | null $options): static
    {
        $this->options = $options instanceof Closure ? $options : $this->normalizeOptions($options);

        return $this;
    }

    public function multiple(bool | Closure $condition = true): static
    {
        $this->isMultiple = $condition;

        return $this;
    }

    public function isMultiple(): bool
    {
        return (bool) $this->resolveSetting($this->isMultiple);
    }

    /**
     * @param  string | Closure(mixed ...): string  $name
     * @param  string | Closure(mixed ...): ?string | null  $titleAttribute
     */
    public function relationship(string | Closure $name, string | Closure | null $titleAttribute = null, ?Closure $modifyQueryUsing = null, bool $hasEmptyOption = false): static
    {
        $this->relationshipName = $name;
        $this->relationshipTitleAttribute = $titleAttribute;
        $this->modifyRelationshipQueryUsing = $modifyQueryUsing;
        $this->hasEmptyRelationshipOption = $hasEmptyOption;

        return $this;
    }

    public function hasRelationship(): bool
    {
        return $this->relationshipName !== null;
    }

    public function getRelationshipName(): ?string
    {
        return $this->resolveSetting($this->relationshipName);
    }

    public function hasEmptyRelationshipOption(): bool
    {
        return $this->hasEmptyRelationshipOption;
    }

    /** @param  string | Closure(mixed ...): ?string | null  $label */
    public function emptyRelationshipOptionLabel(string | Closure | null $label): static
    {
        $this->emptyRelationshipOptionLabel = $label;

        return $this;
    }

    public function getEmptyRelationshipOptionLabel(): string
    {
        return $this->resolveSetting($this->emptyRelationshipOptionLabel) ?? Localization::get('filament-tables::table.filters.select.relationship.empty_option_label');
    }

    public function authorizeOptionUsing(?Closure $callback): static
    {
        $this->authorizeOptionUsing = $callback;

        return $this;
    }

    public function getOptionLabelFromRecordUsing(?Closure $callback): static
    {
        $this->getOptionLabelFromRecordUsing = $callback;

        return $this;
    }

    /** @param  bool | list<string> | Closure(mixed ...): (bool | list<string>) | null  $condition */
    public function searchable(bool | array | Closure | null $condition = true): static
    {
        $this->searchable = $condition;

        return $this;
    }

    /** @param  bool | Closure(mixed ...): bool  $condition */
    public function preload(bool | Closure $condition = true): static
    {
        $this->isPreloaded = $condition;

        return $this;
    }

    /** @param  int | Closure(mixed ...): ?int | null  $limit */
    public function optionsLimit(int | Closure | null $limit): static
    {
        $this->optionsLimit = $limit;

        return $this;
    }

    /** @param  bool | Closure(mixed ...): ?bool | null  $condition */
    public function forceSearchCaseInsensitive(bool | Closure | null $condition = true): static
    {
        $this->isSearchForcedCaseInsensitive = $condition;

        return $this;
    }

    public function selectablePlaceholder(bool | Closure $condition = true): static
    {
        $this->canSelectPlaceholder = $condition;

        return $this;
    }

    public function canSelectPlaceholder(): bool
    {
        return (bool) $this->resolveSetting($this->canSelectPlaceholder);
    }

    /** @param  bool | Closure(mixed ...): bool  $condition */
    public function native(bool | Closure $condition = true): static
    {
        $this->isNative = $condition;

        return $this;
    }

    public function isNative(): bool
    {
        return (bool) $this->resolveSetting($this->isNative);
    }

    /**
     * @template TValue
     * @template TResult = mixed
     *
     * @param  TValue | Closure(mixed ...): TResult  $setting
     * @return ($setting is Closure ? TResult : TValue)
     */
    private function resolveSetting(mixed $setting): mixed
    {
        return $setting instanceof Closure ? $this->evaluate($setting, ['filter' => $this]) : $setting;
    }

    /** @internal */
    public function getFormField(): Select
    {
        $multiple = $this->isMultiple();
        $field = $this->hasRelationship() ? RelationshipSelect::make($this->getName()) : Select::make($this->getName());
        $field
            ->label($this->getLabel())
            ->placeholder(Localization::get($multiple ? 'filament-tables::table.filters.multi_select.placeholder' : 'filament-tables::table.filters.select.placeholder'))
            ->multiple($multiple)
            ->selectablePlaceholder($this->canSelectPlaceholder())
            ->native($this->isNative());

        if (($searchable = $this->resolveSetting($this->searchable)) !== null) {
            $field->searchable($searchable);
        }

        if (($limit = $this->resolveSetting($this->optionsLimit)) !== null) {
            $field->optionsLimit($limit);
        }

        if (! $field instanceof RelationshipSelect) {
            return $field->options($this->getFormOptions());
        }

        return $field
            ->filteredModel($this->model ?? throw new LogicException("Relationship filter [{$this->getName()}] requires a model."))
            ->relationship($this->getRelationshipName(), $this->resolveSetting($this->relationshipTitleAttribute), $this->modifyRelationshipQueryUsing)
            ->authorizeOptionUsing($this->authorizeOptionUsing)
            ->getOptionLabelFromRecordUsing($this->getOptionLabelFromRecordUsing)
            ->preload((bool) $this->resolveSetting($this->isPreloaded))
            ->forceSearchCaseInsensitive($this->resolveSetting($this->isSearchForcedCaseInsensitive))
            ->emptyOption($this->hasEmptyRelationshipOption ? $this->getEmptyRelationshipOptionLabel() : null);
    }

    /** @return array<int | string, string> */
    public function getOptions(): array
    {
        $options = $this->resolveOptions();

        $labels = [];

        foreach (is_string($options) ? $options::cases() : $options as $value => $option) {
            if ($option instanceof UnitEnum) {
                $labels[$option instanceof BackedEnum ? $option->value : $option->name] = EnumPresentation::label($option);
            } else {
                $labels[$value] = $option instanceof SelectOption ? $option->getLabel() : $option;
            }
        }

        return $labels;
    }

    /**
     * @internal
     *
     * @return array<array-key, string | UnitEnum | SelectOption> | class-string<UnitEnum>
     */
    public function getFormOptions(): array | string
    {
        // A custom getter may restrict which options the user can see.
        if (new ReflectionMethod($this, 'getOptions')->getDeclaringClass()->name !== self::class) {
            return $this->getOptions();
        }

        return $this->resolveOptions();
    }

    /** @return array<array-key, string | UnitEnum | SelectOption> | class-string<UnitEnum> */
    private function resolveOptions(): array | string
    {
        return $this->options instanceof Closure ? $this->normalizeOptions($this->evaluate($this->options)) : ($this->options ?? []);
    }

    /**
     * @return array{SelectFilter, SelectFilter}
     *
     * @internal
     */
    public function shareOptionsWith(self $filter): array
    {
        $loader = $this->options;

        if ((! $loader instanceof Closure) || ($loader !== $filter->options)) {
            return [$this, $filter];
        }

        // A route can inherit a loader but still have its own comparison.
        $options = null;
        $load = function () use ($loader, &$options): array | string {
            return $options ??= $this->normalizeOptions($this->evaluate($loader));
        };
        $source = clone $this;
        $filter = clone $filter;
        $source->options = $load;
        $filter->options = $load;

        return [$source, $filter];
    }

    /** @return array<int | string, string> | class-string<UnitEnum> */
    private function normalizeOptions(mixed $options): array | string
    {
        if ($options === null) {
            return [];
        }

        if (is_string($options) && enum_exists($options)) {
            return $options;
        }

        if ($options instanceof Arrayable) {
            $options = $options->toArray();
        }

        if (! is_array($options)) {
            throw new LogicException('Select filter options must map values to labels.');
        }

        foreach ($options as $label) {
            if (! is_string($label)) {
                throw new LogicException('Select filter labels must be strings.');
            }
        }

        return $options;
    }

    /** @return string | non-empty-list<string> | null */
    public function resolveValue(mixed $value): string | array | null
    {
        $multiple = $this->isMultiple();
        $values = $multiple ? $value : [$value];

        if (! is_array($values) || ! array_is_list($values) || ($values === [])) {
            return null;
        }

        // PHP converts numeric string keys to integers. Compare codes like `10` and `010` as text.
        $chosen = [];

        foreach ($values as $item) {
            if (! is_string($item) && ! is_int($item)) {
                return null;
            }

            $chosen[] = (string) $item;
        }

        $values = array_values(array_unique($chosen));

        if ($this->hasRelationship()) {
            // A select labels and checks at most this many chosen records.
            if (count($values) > Select::MAX_LABELS) {
                return null;
            }

            $allowed = array_column($this->getFormField()->resolveOptions(app(Context::class, ['request' => request()]), $values), 'value');
        } else {
            $allowed = array_map(strval(...), array_keys($this->getOptions()));
        }

        if (array_diff($values, $allowed) !== []) {
            return null;
        }

        return $multiple ? $values : $values[0];
    }

    /**
     * Matches records related to any chosen key, or without a related record for the empty option.
     *
     * @internal
     *
     * @param  Builder<Model>  $query
     * @param  string | array<array-key, mixed>  $value  A value from `resolveValue()`.
     */
    public function applyRelationship(Builder $query, string | array $value): void
    {
        $name = $this->getRelationshipName() ?? throw new LogicException("Filter [{$this->getName()}] has no relationship.");
        $keys = array_values(array_filter((array) $value, static fn (mixed $key): bool => $key !== self::EMPTY_RELATIONSHIP_OPTION_KEY));
        $empty = $this->hasEmptyRelationshipOption && in_array(self::EMPTY_RELATIONSHIP_OPTION_KEY, (array) $value, true);
        $context = app(Context::class, ['request' => request()]);
        $relationship = $this->getFormField()->getOptionRelationship($context, $query->getModel());
        $column = $relationship instanceof BelongsTo ? $relationship->getQualifiedOwnerKeyName() : $relationship->getQualifiedRelatedKeyName();

        // Only related records the tenant can see count, so the empty option also matches records related to another tenant's record.
        $query->where(static function (Builder $query) use ($name, $keys, $empty, $column, $context): void {
            if ($keys !== []) {
                // @phpstan-ignore filament.directQuery (The related records are scoped to the tenant.)
                $query->whereHas($name, static fn (Builder $related) => $context->scopeToTenant($related)->whereIn($column, $keys));
            }

            if ($empty) {
                // @phpstan-ignore filament.directQuery (The related records are scoped to the tenant.)
                $query->orWhereDoesntHave($name, static fn (Builder $related) => $context->scopeToTenant($related));
            }
        });
    }
}
