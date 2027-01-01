<?php

namespace Filament\Forms\Components;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Expression;
use Filament\Forms\Components\Concerns\CanDisableOptions;
use Filament\Forms\Components\Concerns\HasDescriptions;
use Filament\Forms\Components\Concerns\HasGridDirection;
use Filament\Forms\Components\Concerns\HasOptions;
use Filament\Forms\Components\Concerns\HasRelationshipOptions;
use Filament\Forms\Concerns\CanLimitItemCount;
use Filament\Forms\Rules\CheckboxListValue;
use Filament\Forms\SelectOption;
use Filament\Localization;
use Filament\Persistence\Association;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Link;
use Filament\Schemas\Slot;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use LogicException;
use Traversable;
use UnitEnum;
use WeakMap;

/**
 * Checkboxes for choosing several options. Its state is a list of option values.
 *
 * @phpstan-import-type SelectOptionData from SelectOption
 *
 * @phpstan-type RelationshipOptions array{options: list<SelectOption>, descriptions: array<string, string | array{html: string, plain: string}>}
 */
class CheckboxList extends Field implements Association
{
    use CanDisableOptions;
    use CanLimitItemCount;
    use HasDescriptions;
    use HasGridDirection;
    use HasOptions {
        getEnabledLabels as protected;
    }
    use HasRelationshipOptions {
        getPersistedSelection as protected getLinkedSelection;
    }

    /** A relationship checkbox list lists and edits as many related records as a relationship select. */
    protected const int MAX_LABELS = Select::MAX_LABELS;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** `HasOptions` reads these for boolean options, which a checkbox list doesn't offer. */
    private const string BOOLEAN_LABELS = 'filament-forms::components.select.boolean';

    protected bool $isBoolean = false;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isSearchable = false;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $searchPrompt = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $noSearchResultsMessage = null;

    /** @var bool | Expression<bool> | Closure */
    protected bool | Expression | Closure $isBulkToggleable = false;

    protected ?Closure $modifySelectAllActionUsing = null;

    protected ?Closure $modifyDeselectAllActionUsing = null;

    /** @var Closure(mixed ...): (string | Htmlable | null) | null */
    protected ?Closure $getOptionDescriptionFromRecordUsing = null;

    /** The options callback that `relationship()` set, which `options()` can replace. */
    protected ?Closure $relationshipOptions = null;

    protected bool $hasDefault = false;

    /** @var WeakMap<Request, array<string, array{state: array<array-key, mixed>, options: RelationshipOptions | null}>> | null */
    private ?WeakMap $loadedRelationshipOptions = null;

    public function getType(): string
    {
        return 'checkbox-list';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && ! $this->hasRelationship() && $this->hasFixedItemSettings() && $this->hasFixedOptions();
    }

    public function hasLocalItemDefault(): bool
    {
        if ($this->fillUsing !== null) {
            return false;
        }

        return parent::hasLocalItemDefault()
            || (is_array($this->default) && array_is_list($this->default) && array_all($this->default, static fn (mixed $value): bool => is_scalar($value)));
    }

    public static function fromAttribute(HasAttribute $case): static
    {
        $field = parent::fromAttribute($case);
        $attribute = $case->getAttribute();

        // An attribute's options may hold groups, which a checkbox list rejects when it renders them.
        return $field->setOptions($attribute->getOptions() ?? static fn (Context $context) => $attribute->getOptions($context->getSubjectType()));
    }

    public static function fromPivotAttribute(HasAttribute $case): static
    {
        $field = parent::fromPivotAttribute($case);
        $name = $case->getAttribute()->getName();

        return $field->setOptions($case->getAttribute()->getOptions() ?? throw new LogicException("Define the options of pivot attribute [{$name}] on the attribute."));
    }

    /** @param array<array-key, string | Htmlable | SelectOption | UnitEnum> | Arrayable<*, covariant string | Htmlable | SelectOption | UnitEnum> | class-string<UnitEnum> | Expression<mixed> | Closure | null $options */
    public function options(array | Arrayable | string | Expression | Closure | null $options): static
    {
        return $this->setOptions($options);
    }

    /** @return list<SelectOptionData> */
    public function getOptions(Context $context): array
    {
        $options = $this->normalizeOptions($this->evaluateOptions($context));

        if ($this->usesRelationshipOptions()) {
            $descriptions = $this->getRelationshipOptions($context)['descriptions'] ?? [];

            foreach ($options as $index => $option) {
                if (isset($descriptions[$option['value']])) {
                    $options[$index]['description'] = $descriptions[$option['value']];
                }
            }
        }

        return $this->disableOptions($context, $options, $this->getSiblingRepeaterItemValues($context));
    }

    /** @return list<SelectOptionData> */
    protected function normalizeOptions(mixed $options): array
    {
        return $this->mapOptions($options, function (int | string $value, mixed $option): array {
            $option = $this->normalizeOption($value, $option);

            if ($option['value'] === '') {
                throw new LogicException('Checkbox list option values cannot be empty.');
            }

            return $option;
        });
    }

    /** @return array<array-key, string | array{html: string, plain: string}> */
    protected function getInferredDescriptions(Context $context): array
    {
        if ($this->usesRelationshipOptions()) {
            return $this->getRelationshipOptions($context)['descriptions'] ?? [];
        }

        return array_column($this->normalizeOptions($this->evaluateOptions($context)), 'description', 'value');
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function searchable(bool | Expression | Closure $condition = true): static
    {
        $this->isSearchable = $condition;

        return $this;
    }

    public function isSearchable(Context $context): bool
    {
        return $this->evaluateBoolean($this->isSearchable, $context, 'searchable');
    }

    /** @param string | Expression<string> | Closure | null $message */
    public function searchPrompt(string | Expression | Closure | null $message): static
    {
        $this->searchPrompt = $message;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $message */
    public function noSearchResultsMessage(string | Expression | Closure | null $message): static
    {
        $this->noSearchResultsMessage = $message;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function bulkToggleable(bool | Expression | Closure $condition = true): static
    {
        $this->isBulkToggleable = $condition;

        return $this;
    }

    public function isBulkToggleable(Context $context): bool
    {
        return $this->evaluateBoolean($this->isBulkToggleable, $context, 'bulkToggleable');
    }

    public function selectAllAction(?Closure $callback): static
    {
        $this->modifySelectAllActionUsing = $callback;

        return $this;
    }

    public function deselectAllAction(?Closure $callback): static
    {
        $this->modifyDeselectAllActionUsing = $callback;

        return $this;
    }

    public function getSlots(): array
    {
        $slots = parent::getSlots();

        foreach (['selectAll' => $this->modifySelectAllActionUsing, 'deselectAll' => $this->modifyDeselectAllActionUsing] as $operation => $callback) {
            if ($callback !== null) {
                $slots[] = $this->bulkToggleSlot($operation, $callback);
            }
        }

        return $slots;
    }

    /** A customized select all or deselect all button, which still checks the options in the browser. */
    protected function bulkToggleSlot(string $operation, Closure $callback): Slot
    {
        return app(Slot::class, ['name' => $operation . 'Button', 'owner' => $this])
            ->key('@' . $operation . 'Button')
            ->statePath($this->getName())
            ->smallActionTriggers(Link::make())
            ->schema(function (Context $context) use ($operation, $callback): array {
                $action = Action::make('button')
                    ->label(Localization::get('filament-forms::components.checkbox_list.actions.' . ($operation === 'selectAll' ? 'select_all' : 'deselect_all') . '.label'))
                    // The browser checks the options, so it never calls this handler.
                    ->repeaterAction($operation, static fn (): bool => false);
                $configured = $context->inside($this->getName())->evaluate($callback, $action, ['action' => $action]);

                if ($configured !== null && ! $configured instanceof Component) {
                    throw new LogicException('A button customization callback must return a schema component or null.');
                }

                return [$configured ?? $action];
            });
    }

    public function relationship(string | Closure | null $name = null, string | Closure | null $titleAttribute = null, ?Closure $modifyQueryUsing = null): static
    {
        $this->relationshipName = $name ?? $this->getName();
        $this->relationshipTitleAttribute = $titleAttribute;
        $this->modifyRelationshipQueryUsing = $modifyQueryUsing;
        $this->relationshipOptions = static fn (self $component, Context $context): array => $component->getRelationshipOptions($context)['options'] ?? [];

        return $this->options($this->relationshipOptions);
    }

    public function getOptionDescriptionFromRecordUsing(?Closure $callback): static
    {
        $this->getOptionDescriptionFromRecordUsing = $callback;

        return $this;
    }

    public function hasOptionDescriptionFromRecordUsingCallback(): bool
    {
        return $this->getOptionDescriptionFromRecordUsing !== null;
    }

    public function getOptionDescriptionFromRecord(Context $context, Model $record): string | Htmlable | null
    {
        return $this->evaluate($this->getOptionDescriptionFromRecordUsing, $context, ['record' => $record]);
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     *
     * A checkbox list always holds a list of values.
     */
    public function isMultiple(Context $context): bool
    {
        return true;
    }

    protected function usesRelationshipOptions(): bool
    {
        return $this->relationshipOptions !== null && $this->options === $this->relationshipOptions;
    }

    /**
     * Every authorized option of the relationship, loaded at once and searched in the browser.
     *
     * @return RelationshipOptions | null `null` when more authorized records match than the field can list.
     */
    protected function getRelationshipOptions(Context $context): ?array
    {
        $subject = $context->getSubject();
        $key = implode("\0", [spl_object_id($this), $context->getContainer(), $this->getName(), is_object($subject) ? spl_object_id($subject) : '']);
        $state = $context->state->all();
        $loaded = $this->loadedRelationshipOptions[$context->request][$key] ?? null;

        if ($loaded !== null && $loaded['state'] === $state) {
            return $loaded['options'];
        }

        [$query, $column] = $this->optionSource($context, null, false);

        if ($query->getQuery()->columns === null) {
            $query->select($query->qualifyColumn('*'));
        }

        $options = [];
        $descriptions = [];
        $seen = [];

        foreach ($query->lazy(static::MAX_LABELS + 1) as $record) {
            $value = $record->getAttribute($column);

            // A joined or unioned modifier can return a record more than once.
            if ((! is_string($value) && ! is_int($value) && ! $value instanceof BackedEnum) || isset($seen[$text = (string) ($value instanceof BackedEnum ? $value->value : $value)])) {
                continue;
            }
            $seen[$text] = true;

            if (! $this->canUseOption($context, $record)) {
                continue;
            }

            if (count($options) === static::MAX_LABELS) {
                $options = null;

                break;
            }
            $options[] = SelectOption::make($value, $this->getOptionLabelFromRecord($context, $record));

            if ($this->getOptionDescriptionFromRecordUsing !== null && filled($description = $this->getOptionDescriptionFromRecord($context, $record))) {
                $descriptions[$text] = $this->normalizeOptionText($description);
            }
        }

        $result = $options === null ? null : ['options' => $options, 'descriptions' => $descriptions];
        $this->loadedRelationshipOptions ??= new WeakMap;
        $this->loadedRelationshipOptions[$context->request] = [...($this->loadedRelationshipOptions[$context->request] ?? []), $key => ['state' => $state, 'options' => $result]];

        return $result;
    }

    /**
     * Above the limit, the field can't show every option it would save, so it edits none of them.
     *
     * @return list<int|string>|null|false
     */
    protected function getPersistedSelection(Context $context): array | false | null
    {
        if ($this->usesRelationshipOptions() && $this->getRelationshipOptions($context) === null) {
            return null;
        }

        return $this->getLinkedSelection($context);
    }

    protected function getEnabledRelationshipLabels(Context $context, array $options): array
    {
        return $this->getEnabledLabels($this->disableOptions($context, $this->normalizeOptions($options), $this->getSiblingRepeaterItemValues($context)));
    }

    public function validate(): void
    {
        if (! $this->hasRelationship() && (
            $this->pivotData !== [] ||
            $this->authorizeOptionUsing !== null ||
            $this->hasOptionLabelFromRecordUsingCallback() ||
            $this->hasOptionDescriptionFromRecordUsingCallback()
        )) {
            throw new LogicException('Relationship option settings require relationship().');
        }

        if ($this->hasRelationship() && $this->authorizeOptionUsing === null) {
            throw new LogicException('A relationship checkbox list requires authorizeOptionUsing().');
        }

        if ($this->hasRelationship() && $this->relationshipTitleAttribute === null && ! $this->hasOptionLabelFromRecordUsingCallback()) {
            throw new LogicException('Provide a relationship title attribute or getOptionLabelFromRecordUsing().');
        }

        $this->validateItemCountConfiguration();
        $this->validateOptions();

        if ($this->options instanceof Expression) {
            $this->options->mapResults($this->normalizeOptions(...));
        }
    }

    public function default(mixed $state): static
    {
        $this->hasDefault = true;

        return parent::default($state);
    }

    public function getDefault(Context $context): mixed
    {
        return $this->hasDefault ? parent::getDefault($context) : $this->fillValue($context, []);
    }

    /** @return list<mixed> | null */
    public function toBrowser(Context $context, mixed $value): ?array
    {
        $selection = $this->getPersistedSelection($context);

        if ($selection === null) {
            return null;
        }

        return $this->toList($value === null && $selection !== false && $context->getRaw($this->getName()) === null ? $selection : $value);
    }

    /** @return list<mixed> */
    private function toList(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $values = $value instanceof Traversable || (is_array($value) && array_is_list($value)) ? $value : [$value];
        $result = [];
        $seen = [];

        foreach ($values as $item) {
            $item = match (true) {
                is_bool($item) => $item ? 'true' : 'false',
                is_scalar($item) => (string) $item,
                $item instanceof UnitEnum => static::getEnumCaseValue($item),
                default => $item,
            };

            if (is_string($item)) {
                if (isset($seen[$item])) {
                    continue;
                }
                $seen[$item] = true;
            }
            $result[] = $item;
        }

        return $result;
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        // Validate a stale read-only draft against the current links, without submitting them for synchronization.
        return $value ?? $this->toList($this->getPersistedSelection($context) ?: []);
    }

    /** Validation checks the text the browser holds, so each chosen value becomes its option's own value only afterwards. */
    public function submitValue(Context $context, mixed $value): mixed
    {
        if (is_array($value) && $value !== []) {
            $values = $this->getOptionValues($context, $this->evaluateOptions($context));
            $value = array_map(static fn (mixed $item): mixed => is_string($item) && array_key_exists($item, $values) ? $values[$item] : $item, $value);
        }

        return parent::submitValue($context, $value);
    }

    /** @return list<string> */
    public function getInValidationRuleValues(Context $context): array
    {
        $values = array_map(strval(...), array_keys($this->getEnabledOptions($context)));
        $cases = $this->getEnumValues($context);

        return $cases === null ? $values : array_values(array_intersect($values, $cases));
    }

    protected function getTypeRules(Context $context): array
    {
        return [app(CheckboxListValue::class, ['checkboxList' => $this, 'context' => $context])];
    }

    /** A fixed minimum number of items rejects a missing value. */
    protected function requiresValue(): bool
    {
        return is_int($this->minItems) && ($this->minItems > 0);
    }

    /** Lists fixed options. A required checkbox list needs at least one. */
    public function getJsonSchema(bool $isRequired): array
    {
        $value = ['type' => 'string'];
        $values = $this->getFixedOptionValues();

        if ($values !== null) {
            $value['enum'] = $values;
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

    public function getProps(Context $context): array
    {
        $overLimit = $this->getPersistedSelection($context) === null;

        if (! $overLimit && ! $this->hasDisabledOptions() && $this->options instanceof Expression) {
            $context->prop('options', $this->options->mapResults($this->normalizeOptions(...)), $this);
        }

        $props = parent::getProps($context);

        if ($overLimit) {
            // Replaced options leave only the existing links over the limit, as for a select.
            $message = $this->usesRelationshipOptions() ? 'checkbox_list.relationship_limit_message' : 'select.relationship_limit_message';
            $props['helperText'] = $context->prop('helperText', Localization::get("filament-forms::components.{$message}", ['limit' => static::MAX_LABELS]), $this);
        }

        return [
            ...$props,
            'options' => $overLimit ? [] : $this->getOptions($context),
            'descriptions' => $this->getDescriptionsProp($context),
            ...$this->getOptionGridProps($context),
            'searchable' => $this->isSearchable($context),
            'searchPrompt' => $this->evaluateMessage($this->searchPrompt, Localization::get('filament-forms::components.select.search_prompt'), $context, 'searchPrompt'),
            'noSearchResultsMessage' => $this->evaluateMessage($this->noSearchResultsMessage, Localization::get('filament-forms::components.select.no_search_results_message'), $context, 'noSearchResultsMessage'),
            'bulkToggleable' => $this->isBulkToggleable($context),
            ...$this->getItemCountProps($context),
        ];
    }
}
