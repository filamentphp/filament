<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Concerns\HasAttributeCase;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Expression;
use Filament\Forms\Concerns\CanBeValidated;
use Filament\Inspection;
use Filament\Persistence\Association;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Concerns\CanLimitItemsForProcessing;
use Filament\Schemas\Concerns\HasContentSlots;
use Filament\Schemas\Concerns\HasHint;
use Filament\Schemas\Concerns\HasName;
use Filament\Schemas\Contracts\RendersDisabledState;
use Filament\Schemas\Slot;
use Filament\Schemas\TableColumn;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

abstract class Field extends Component implements RendersDisabledState
{
    use CanBeValidated;
    use CanLimitItemsForProcessing;
    use HasAttributeCase;
    use HasContentSlots;
    use HasHint;
    use HasName;

    public const DEFAULT_MAX_ITEMS_FOR_PROCESSING = 100;

    protected ?string $attribute = null;

    protected ?Closure $loadStateFromRelationshipsUsing = null;

    protected ?Closure $saveRelationshipsUsing = null;

    public function getAssociation(): ?Association
    {
        return null;
    }

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isTrimmed = false;

    /** @var string | array<string> | Closure(mixed ...): (string | array<string> | null) | null */
    protected string | array | Closure | null $stripCharacters = null;

    public function attribute(?string $attribute): static
    {
        $this->attribute = $attribute;

        return $this;
    }

    public function getAttribute(): string
    {
        return $this->attribute ?? $this->getName();
    }

    /** @internal */
    public function showsConflictValues(Context $context): bool
    {
        return false;
    }

    public function canPreserveValue(Context $context): bool
    {
        return true;
    }

    /**
     * The context is inside the item; `null` checks fixed configuration without running callbacks.
     * Override `hasDynamicSchema()` too if you build children from context outside `schema()`.
     */
    public function getItemSchema(?Context $context = null): ?Schema
    {
        return null;
    }

    /** The path inside each item for its schema's fields. Its selector, props and slots stay at the item root. */
    public function getItemDataPath(): string
    {
        return '';
    }

    public function getItemType(): string
    {
        return 'collection-item';
    }

    /** Whether a partial render targeting an item must refresh the collection as a whole. */
    public function shouldRenderWithItem(): bool
    {
        return false;
    }

    /**
     * The props of one item's node besides its `item` key, for a field with an item schema. The
     * context is inside the item, so `$context->get('status')` reads its fields. Settings sent with `$context->prop()`
     * send their expressions too.
     *
     * @return array<string, mixed>
     */
    public function getItemProps(Context $context): array
    {
        return [];
    }

    /** @return list<Slot> */
    public function getItemSlots(string $item, int $index): array
    {
        return [];
    }

    /** @internal A collection must opt into editing existing items without refreshing its controls. */
    public function hasFixedItemControls(): bool
    {
        return false;
    }

    /**
     * The name of the one field each item holds, for a field with an item schema whose value is a flat list of that
     * field's values, such as a simple repeater, or `null` for a list of arrays. The form fills each item from one
     * value, holding it under this name, and submits each item as its value.
     */
    public function getSimpleItem(): ?string
    {
        return null;
    }

    /**
     * The items for a filled value, after `fillUsing()`, or for a map or list a callback set with an entry that isn't an
     * item, for a field with an item schema. Override it when the field's stored value has another shape.
     */
    public function getFilledItems(mixed $value): mixed
    {
        return $value;
    }

    /**
     * The value callbacks and the field's rules read for a field with an item schema, such as through `$get()` and
     * `$state`. It receives the items by their keys, or what a callback just set.
     */
    public function getCallbackState(mixed $value): mixed
    {
        return $value;
    }

    /**
     * The names of the two fields each item holds, its key and its value, for a field with an item schema that submits a
     * map, such as a key-value field, or `null` for a list. The form leaves out items without a key, the last item with a
     * key wins, and a handler's error for a key belongs to that item's value.
     *
     * @return array{string, string} | null
     */
    public function getMapItem(): ?array
    {
        return null;
    }

    /**
     * Whether one item belongs in the submitted value, for a field with an item schema. `$item` holds the values its fields
     * submit. The form leaves out the others and still maps a handler's errors to the right items.
     *
     * @param  array<array-key, mixed>  $item
     */
    public function shouldSubmitItem(array $item): bool
    {
        return true;
    }

    /** The item's selector. `type` selects a schema and may repeat; other selectors identify records. */
    public function getItemIdentity(): ?string
    {
        return ($this->getRelationship() !== null && $this->getItemSchema() !== null) ? '_record' : null;
    }

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $label = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $helperText = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isRequired = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool | null */
    protected bool | Expression | Closure | null $isMarkedAsRequired = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isLabelHidden = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool | null */
    protected bool | Expression | Closure | null $isLabelInline = null;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isAutofocused = false;

    /** @var list<array<string, scalar | null> | Closure(mixed ...): array<string, scalar | null>> */
    protected array $extraFieldWrapperAttributes = [];

    protected mixed $default = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isSubmitted = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isValidated = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isSubmittedWhenHidden = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isSubmittedWhenDisabled = false;

    /** @var list<array<string, scalar | null> | Closure(mixed ...): array<string, scalar | null>> */
    protected array $extraInputAttributes = [];

    /** @var Closure(mixed ...): mixed | null */
    protected ?Closure $fillUsing = null;

    /** @var Closure(mixed ...): mixed | null */
    protected ?Closure $deriveUsing = null;

    /** @var Closure(mixed ...): mixed | null */
    protected ?Closure $submitUsing = null;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isLive = false;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isLiveOnBlur = false;

    /** @var int | Closure(mixed ...): (int | null) | null */
    protected int | Closure | null $liveDebounce = null;

    /** @var list<string> | Expression<list<string>> | Closure(mixed ...): list<string> */
    protected array | Expression | Closure $componentsToPartiallyRenderAfterStateUpdated = [];

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isPartiallyRenderedAfterStateUpdated = false;

    /** @var list<array{mixed, bool | Expression<bool> | Closure(mixed ...): bool}> */
    protected array $rules = [];

    /** @var array<string, string> | Closure(mixed ...): array<string, string> */
    protected array | Closure $validationMessages = [];

    /** @var string | Closure(mixed ...): string | null */
    protected string | Closure | null $validationAttribute = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $shouldShowAllValidationMessages = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $shouldAllowHtmlValidationMessages = false;

    public function __construct(
        protected string $name,
    ) {
        $this->key = $name;
    }

    public static function fromAttribute(HasAttribute $case): static
    {
        return static::make($case->getAttribute()->getName())->configureFromAttribute($case);
    }

    /** A field for a value stored on the link to the parent record, such as a member's role on a team. */
    public static function fromPivotAttribute(HasAttribute $case): static
    {
        $field = static::make('pivot.' . $case->getAttribute()->getName())->configureFromAttribute($case);
        $field->isPivotAttribute = true;

        return $field;
    }

    private function configureFromAttribute(HasAttribute $case): static
    {
        $attribute = $case->getAttribute();
        $this->attributeCase = $case;

        if (($label = $attribute->getLabel()) !== null) {
            $this->label($label);
        }

        foreach ($attribute->getRules() as [$rules, $condition]) {
            $this->rules($rules, $condition);
        }

        return $this;
    }

    public function isHidden(Context $context): bool
    {
        return parent::isHidden($context) || $this->getAttributeViewResponse($context)->denied();
    }

    public function isDisabled(Context $context): bool
    {
        return parent::isDisabled($context) || $this->isUpdateRestricted($context);
    }

    /** @internal */
    public function isUpdateRestricted(Context $context): bool
    {
        return $this->getAttributeUpdateResponse($context)->denied();
    }

    public function statePath(?string $path): static
    {
        if (($path ?? '') !== '') {
            throw new LogicException('A field uses its name as its state path. Set the name when constructing the field.');
        }

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function label(string | Expression | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(Context $context): string
    {
        return $this->evaluate($this->label, $context) ?? static::generateDefaultLabel($this->getName());
    }

    /** @internal Whether `Repeater::table()` can derive this field's column without running callbacks or expressions. */
    public function hasFixedTableColumn(): bool
    {
        return ($this->label === null || (is_string($this->label) && filled($this->label))) && is_bool($this->isMarkedAsRequired ?? $this->isRequired);
    }

    /** @internal The column `Repeater::table()` derives from this field's label and required indicator. */
    public function getTableColumn(Context $context): TableColumn
    {
        return TableColumn::make($this->getLabel($context))->markAsRequired(($this->isMarkedAsRequired ?? $this->isRequired) === true);
    }

    protected static function lcfirstPreservingAcronyms(string $value): string
    {
        return preg_match('/^\p{Uppercase}/u', mb_substr($value, 1, 1)) ? $value : Str::lcfirst($value);
    }

    public function getValidationAttribute(Context $context): string
    {
        return $this->evaluate($this->validationAttribute, $context) ?? static::lcfirstPreservingAcronyms($this->getLabel($context));
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function hiddenLabel(bool | Expression | Closure $condition = true): static
    {
        $this->isLabelHidden = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure | null $condition */
    public function inlineLabel(bool | Expression | Closure | null $condition = true): static
    {
        $this->isLabelInline = $condition;

        return $this;
    }

    public function autofocus(bool | Closure $condition = true): static
    {
        $this->isAutofocused = $condition;

        return $this;
    }

    public function isAutofocused(Context $context): bool
    {
        return $this->evaluateBoolean($this->isAutofocused, $context);
    }

    /** @param bool | Expression<bool> | Closure | null $condition */
    public function markAsRequired(bool | Expression | Closure | null $condition = true): static
    {
        $this->isMarkedAsRequired = $condition;

        return $this;
    }

    /** @param array<string, scalar | null> | Closure $attributes */
    public function extraFieldWrapperAttributes(array | Closure $attributes, bool $merge = false): static
    {
        if (! $merge) {
            $this->extraFieldWrapperAttributes = [];
        }

        $this->extraFieldWrapperAttributes[] = $attributes;

        return $this;
    }

    /** @return array<string, string | true> */
    public function getExtraFieldWrapperAttributes(Context $context): array
    {
        return $this->evaluateAttributes($this->extraFieldWrapperAttributes, $context);
    }

    /** @param string | Expression<string> | Closure | null $text */
    public function helperText(string | Expression | Closure | null $text): static
    {
        $this->helperText = $text;

        return $this;
    }

    /** @param array<string, scalar | null> | Closure $attributes */
    public function extraInputAttributes(array | Closure $attributes, bool $merge = false): static
    {
        if (! $merge) {
            $this->extraInputAttributes = [];
        }

        $this->extraInputAttributes[] = $attributes;

        return $this;
    }

    /** @return array<string, string | true> */
    public function getExtraInputAttributes(Context $context): array
    {
        $attributes = $this->evaluateAttributes($this->extraInputAttributes, $context);

        if (($id = $this->getId($context)) !== null) {
            $attributes['id'] = $id;
        }

        return $attributes;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function required(bool | Expression | Closure $condition = true): static
    {
        $this->isRequired = $condition;

        return $this;
    }

    public function isRequired(Context $context): bool
    {
        return $this->evaluateBoolean($this->isRequired, $context);
    }

    /**
     * Describes the settings a callback or expression decides, resolved for the inspection's caller and form state.
     *
     * @return array<string, array<string, mixed>>
     *
     * @internal
     */
    public function getDynamicSettings(Inspection $inspection, Context $context): array
    {
        $settings = [];

        foreach ($this->getInspectedSettings($context) as $name => [$value, $resolve]) {
            if (($value instanceof Closure) || ($value instanceof Expression)) {
                $settings[$name] = $inspection->setting($value, "{$name}()", $resolve);
            }
        }

        return $settings;
    }

    /** @return array<string, array{mixed, Closure(): mixed}> */
    protected function getInspectedSettings(Context $context): array
    {
        return [
            'required' => [$this->isRequired, fn (): bool => $this->isRequired($context)],
            'hidden' => [$this->isHidden, fn (): bool => $this->isHidden($context)],
            'disabled' => [$this->isDisabled, fn (): bool => $this->isDisabled($context)],
        ];
    }

    public function default(mixed $state): static
    {
        $this->default = $state;

        return $this;
    }

    public function getDefault(Context $context): mixed
    {
        $value = $this->evaluate($this->default, $context);

        if ((is_array($value) || $value instanceof stdClass) && $this->getItemSchema() !== null) {
            $this->checkDefaultItems($context, count((array) $value));
        }

        return $this->fillValue($context, $value);
    }

    protected function checkDefaultItems(Context $context, int $count): void
    {
        if ($count < 0) {
            throw new LogicException("The {$this->getName()} field needs a non-negative default item count.");
        }

        if ($context->checkDefaultItems !== null) {
            ($context->checkDefaultItems)($count);
        } elseif ($count > ($limit = $this->getMaxItemsForProcessing($context))) {
            throw new LogicException("The {$this->getName()} field may not have more than {$limit} items.");
        }
    }

    /** @internal Whether the default is a fixed value, which no browser input can change. */
    public function hasConstantDefault(): bool
    {
        return ! $this->hasFillCallback() && ! $this->default instanceof Closure && ! $this->default instanceof Expression;
    }

    /** @internal */
    public function hasFillCallback(): bool
    {
        return $this->fillUsing !== null;
    }

    /** Whether adding, cloning or removing a sibling item requires rendering this field again. */
    public function dependsOnSiblingItems(): bool
    {
        return false;
    }

    /** Whether a new item can use a constant browser value without running application code. */
    public function hasLocalItemDefault(): bool
    {
        if ($this->fillUsing !== null) {
            return false;
        }

        return $this->default === null || (is_scalar($this->default) && (! is_float($this->default) || is_finite($this->default)));
    }

    /** How many empty items a new surrounding item starts this field's items with in the browser, or `null` when only the server can build them. */
    public function getLocalDefaultItemCount(): ?int
    {
        return ($this->default === null && $this->fillUsing === null) ? 0 : null;
    }

    public function fillUsing(Closure $callback): static
    {
        $this->fillUsing = $callback;

        return $this;
    }

    public function fillValue(Context $context, mixed $value): mixed
    {
        $value = $this->fillUsing === null ? $value : $this->evaluate($this->fillUsing, $context, ['state' => $value, 'rawState' => $value]);

        return $this->toFilledState($context, $this->prepareItems($value));
    }

    /** @internal */
    public function prepareItems(mixed $value): mixed
    {
        $value = $this->getFilledItems($value);

        if (($name = $this->getSimpleItem()) !== null) {
            $value = $value instanceof stdClass ? (array) $value : $value;

            if (is_array($value)) {
                $value = array_map(static fn (mixed $item): array => Arr::undot([$name => $item]), $value);
            }
        }

        return $value;
    }

    protected function toFilledState(Context $context, mixed $value): mixed
    {
        return $this->toBrowser($context, $value);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function submitted(bool | Expression | Closure $condition = true): static
    {
        $this->isSubmitted = $condition;

        return $this;
    }

    public function isSubmitted(Context $context): bool
    {
        return $this->evaluateBoolean($this->isSubmitted, $context);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function validated(bool | Expression | Closure $condition = true): static
    {
        $this->isValidated = $condition;

        return $this;
    }

    public function isValidated(Context $context): bool
    {
        return $this->evaluateBoolean($this->isValidated, $context);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function submittedWhenHidden(bool | Expression | Closure $condition = true): static
    {
        $this->isSubmittedWhenHidden = $condition;

        return $this;
    }

    public function isSubmittedWhenHidden(Context $context): bool
    {
        return $this->evaluateBoolean($this->isSubmittedWhenHidden, $context);
    }

    /** @internal */
    public function maySubmitWhenHidden(): bool
    {
        return $this->isSubmittedWhenHidden !== false;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function submittedWhenDisabled(bool | Expression | Closure $condition = true): static
    {
        $this->isSubmittedWhenDisabled = $condition;

        return $this;
    }

    public function isSubmittedWhenDisabled(Context $context): bool
    {
        return $this->evaluateBoolean($this->isSubmittedWhenDisabled, $context);
    }

    /** Loads the field's state from the record with `ModelPersistence`, and saves it only through `saveRelationshipsUsing()`, instead of using an attribute. */
    public function loadStateFromRelationshipsUsing(?Closure $callback): static
    {
        $this->loadStateFromRelationshipsUsing = $callback;

        return $this;
    }

    /** Runs with `ModelPersistence` in the save transaction, after the record and its attributes save. */
    public function saveRelationshipsUsing(?Closure $callback): static
    {
        $this->saveRelationshipsUsing = $callback;

        return $this;
    }

    public function loadsStateFromRelationships(): bool
    {
        return $this->loadStateFromRelationshipsUsing !== null;
    }

    public function savesRelationships(): bool
    {
        return $this->saveRelationshipsUsing !== null;
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    public function loadStateFromRelationships(Context $context, Model $record): mixed
    {
        return $this->evaluate($this->loadStateFromRelationshipsUsing, $context, ['record' => $record]);
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    public function saveRelationships(Context $context, Model $record, mixed $state): void
    {
        $this->evaluate($this->saveRelationshipsUsing, $context, ['record' => $record, 'state' => $state]);
    }

    public function deriveUsing(?Closure $callback): static
    {
        $this->deriveUsing = $callback;

        return $this;
    }

    public function hasDerivedState(): bool
    {
        return $this->deriveUsing !== null;
    }

    public function getDerivedState(Context $context): mixed
    {
        return $this->toBrowser($context, $this->evaluate($this->deriveUsing, $context));
    }

    public function submitUsing(Closure $callback): static
    {
        $this->submitUsing = $callback;

        return $this;
    }

    public function trim(bool | Closure $condition = true): static
    {
        $this->isTrimmed = $condition;

        return $this;
    }

    public function isTrimmed(Context $context): bool
    {
        return $this->evaluateBoolean($this->isTrimmed, $context);
    }

    /** @param string | array<string> | Closure | null $characters */
    public function stripCharacters(string | array | Closure | null $characters): static
    {
        $this->stripCharacters = $characters;

        return $this;
    }

    /** @return array<string> */
    public function getStripCharacters(Context $context): array
    {
        return Arr::wrap($this->evaluate($this->stripCharacters, $context));
    }

    public function hasStripCharacters(Context $context): bool
    {
        return $this->getStripCharacters($context) !== [];
    }

    public function hasStateCleanup(): bool
    {
        return $this->stripCharacters !== null || $this->isTrimmed !== false;
    }

    /** @internal */
    public function normalizeState(Context $context, mixed $value): mixed
    {
        return $this->toSubmitted($context, is_string($value) ? $this->cleanState($context, $value) : $value);
    }

    /** Strips characters, then trims whitespace, as `stripCharacters()` and `trim()` configure. */
    protected function cleanState(Context $context, string $value): string
    {
        if ($this->stripCharacters !== null) {
            $value = str_replace($this->getStripCharacters($context), '', $value);
        }

        return $this->isTrimmed($context) ? Str::trim($value) : $value;
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        return $value;
    }

    public function submitValue(Context $context, mixed $value): mixed
    {
        if ($context->pendingUploadMoves !== null) {
            $value = $this->saveFileAttachments($context, $value);
        }

        return $this->submitUsing === null ? $value : $this->evaluate($this->submitUsing, $context, ['state' => $value]);
    }

    protected function saveFileAttachments(Context $context, mixed $value): mixed
    {
        return $value;
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        return $value;
    }

    public function getBrowserStateFormat(): ?string
    {
        return null;
    }

    /** Reject malformed wire values before conversion or update hooks. */
    public function validateBrowserState(string $path, mixed $value): void {}

    /** @param bool | Expression<bool> | Closure $condition */
    public function rule(mixed $rule, bool | Expression | Closure $condition = true): static
    {
        $this->rules[] = [$rule, $condition];

        return $this;
    }

    /**
     * @param  string | list<mixed> | Closure  $rules
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function rules(string | array | Closure $rules, bool | Expression | Closure $condition = true): static
    {
        if ($rules instanceof Closure) {
            return $this->rule($rules, $condition);
        }

        foreach (is_string($rules) ? explode('|', $rules) : $rules as $rule) {
            $this->rule($rule, $condition);
        }

        return $this;
    }

    /** @param array<string, string> | Closure $messages */
    public function validationMessages(array | Closure $messages): static
    {
        $this->validationMessages = $messages;

        return $this;
    }

    /** @return array<string, string> */
    public function getValidationMessages(Context $context): array
    {
        return $this->evaluate($this->validationMessages, $context);
    }

    public function validationAttribute(string | Closure | null $label): static
    {
        $this->validationAttribute = $label;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function showAllValidationMessages(bool | Expression | Closure $condition = true): static
    {
        $this->shouldShowAllValidationMessages = $condition;

        return $this;
    }

    public function shouldShowAllValidationMessages(Context $context): bool
    {
        return $this->evaluateBoolean($this->shouldShowAllValidationMessages, $context);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function allowHtmlValidationMessages(bool | Expression | Closure $condition = true): static
    {
        $this->shouldAllowHtmlValidationMessages = $condition;

        return $this;
    }

    public function shouldAllowHtmlValidationMessages(Context $context): bool
    {
        return $this->evaluateBoolean($this->shouldAllowHtmlValidationMessages, $context);
    }

    /** @return list<mixed> */
    public function getRules(Context $context): array
    {
        return [$this->isRequired($context) ? 'required' : 'nullable', ...$this->getTypeRules($context), ...$this->getShortcutRules($context), ...$this->evaluateRules($this->rules, $context)];
    }

    /**
     * The rules each item of the field's list must pass, such as each tag of a tags input. Its errors show on the field.
     *
     * @return list<mixed>
     */
    public function getNestedRecursiveValidationRules(Context $context): array
    {
        return [];
    }

    /**
     * @param  list<array{mixed, bool | Expression<bool> | Closure}>  $rules
     * @return list<mixed>
     */
    protected function evaluateRules(array $rules, Context $context): array
    {
        $evaluated = [];

        foreach ($rules as [$rule, $condition]) {
            if (! $this->evaluateBoolean($condition, $context)) {
                continue;
            }

            $rule = $this->evaluate($rule, $context);
            $evaluated = is_array($rule) ? [...$evaluated, ...array_values($rule)] : [...$evaluated, $rule];
        }

        return $evaluated;
    }

    /** @return list<mixed> */
    protected function getTypeRules(Context $context): array
    {
        return [];
    }

    /**
     * The JSON Schema of the value an API or agent sends for this field, without its presence or `null`. Uses only fixed settings,
     * so a setting from a callback or expression leaves the value unrestricted. Describes nothing by default.
     *
     * @return array<string, mixed>
     *
     * @internal
     */
    public function getJsonSchema(bool $isRequired): array
    {
        return [];
    }

    /**
     * Describes the field's input from its fixed settings, or returns `null` when the API ignores its value.
     * A field that rejects a missing value is required unless a default fills it, and never accepts `null`.
     *
     * @return array{schema: array<string, mixed>, required: bool, nullable: bool} | null
     *
     * @internal
     */
    public function describeInput(): ?array
    {
        $isSubmitted = static::fixedSetting($this->isSubmitted);
        $isHidden = static::fixedSetting($this->isHidden);
        $isDisabled = static::fixedSetting($this->isDisabled);

        if (($isSubmitted === false)
            || (($isHidden === true) && (static::fixedSetting($this->isSubmittedWhenHidden) === false))
            || (($isDisabled === true) && (static::fixedSetting($this->isSubmittedWhenDisabled) === false))) {
            return null;
        }

        $isRequired = ($isSubmitted === true) && ($isHidden === false) && ($isDisabled === false)
            && ((static::fixedSetting($this->isRequired) === true) || $this->requiresValue());
        $hasDefault = ($this->fillUsing !== null) || ! in_array($this->default, [null, '', []], true);

        return ['schema' => $this->getJsonSchema($isRequired), 'required' => $isRequired && ! $hasDefault, 'nullable' => ! $isRequired];
    }

    /** Whether a fixed setting other than `required()` rejects a missing value. */
    protected function requiresValue(): bool
    {
        return false;
    }

    /** Returns `null` for a setting that a callback or expression supplies. */
    protected static function fixedSetting(mixed $setting): mixed
    {
        return ($setting instanceof Closure || $setting instanceof Expression) ? null : $setting;
    }

    /**
     * Checks that must also run for submitted server-protected values, such as reference authorization.
     * `$wireValue` preserves JSON objects for unchanged browser input and is `null` otherwise.
     *
     * @return list<mixed>
     */
    public function getSubmissionRules(Context $context, mixed $wireValue): array
    {
        return [];
    }

    public function live(bool | Closure $condition = true, bool | Closure $onBlur = false, int | Closure | null $debounce = null): static
    {
        $this->isLive = $condition;
        $this->isLiveOnBlur = $onBlur;
        $this->liveDebounce = $debounce;

        return $this;
    }

    public function isLive(Context $context): bool
    {
        return $this->evaluateBoolean($this->isLive, $context);
    }

    public function isLiveOnBlur(Context $context): bool
    {
        return $this->evaluateBoolean($this->isLiveOnBlur, $context);
    }

    public function getLiveDebounce(Context $context): ?int
    {
        $debounce = $this->evaluate($this->liveDebounce, $context);

        if ($debounce !== null && $debounce < 0) {
            throw new LogicException('The live debounce must be a non-negative integer number of milliseconds or null.');
        }

        return $debounce ?: null;
    }

    /** @param list<string> | Expression<list<string>> | Closure $components */
    public function partiallyRenderComponentsAfterStateUpdated(array | Expression | Closure $components): static
    {
        $this->componentsToPartiallyRenderAfterStateUpdated = $components;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function partiallyRenderAfterStateUpdated(bool | Expression | Closure $condition = true): static
    {
        $this->isPartiallyRenderedAfterStateUpdated = $condition;

        return $this;
    }

    /** @return list<string> */
    public function getComponentsToPartiallyRenderAfterStateUpdated(Context $context): array
    {
        return [
            ...$this->evaluate($this->componentsToPartiallyRenderAfterStateUpdated, $context),
            ...($this->evaluateBoolean($this->isPartiallyRenderedAfterStateUpdated, $context) ? [$this->getKey() ?? ''] : []),
        ];
    }

    /** @return array{label: string, ...<string, mixed>} */
    public function getProps(Context $context): array
    {
        $props = [
            'name' => $this->getName(),
            'label' => $this->label instanceof Expression ? $context->prop('label', $this->label, $this) : $this->getLabel($context),
            'helperText' => $this->evaluateText($this->helperText, $context, 'helperText'),
            'required' => $this->isRequired instanceof Expression ? $this->evaluateBoolean($this->isRequired, $context, 'required') : $this->isRequired($context),
            'disabled' => $this->isDisabled($context),
            'live' => $this->isLive($context) ? ['onBlur' => $this->isLiveOnBlur($context), 'debounce' => $this->getLiveDebounce($context)] : null,
        ];

        if (($attributes = $this->getExtraInputAttributes($context)) !== []) {
            $props['extraInputAttributes'] = $attributes;
        }

        if (($attributes = $this->getExtraFieldWrapperAttributes($context)) !== []) {
            $props['extraFieldWrapperAttributes'] = $attributes;
        }

        if ($this->isMarkedAsRequired !== null) {
            $props['markedAsRequired'] = $this->evaluateBoolean($this->isMarkedAsRequired, $context, 'markedAsRequired');
        }

        if ($this->isLabelHidden !== false) {
            $props['hiddenLabel'] = $this->evaluateBoolean($this->isLabelHidden, $context, 'hiddenLabel');
        }

        // A schema's `inlineLabel()` applies to the fields inside it that don't set their own.
        if (($inline = $this->isLabelInline ?? $context->getEntryScope()['inlineLabel'] ?? false) !== false) {
            $props['inlineLabel'] = $this->evaluateBoolean($inline, $context, 'inlineLabel');
        }

        if ($this->isAutofocused($context)) {
            $props['autofocus'] = true;
        }

        if ($this->shouldAllowHtmlValidationMessages($context)) {
            $props['allowHtmlValidationMessages'] = true;
        }

        return [...$props, ...$this->getHintProps($context)];
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure | null $components */
    public function aboveErrorMessage(array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        return $this->contentSlot('aboveErrorMessage', $components);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure | null $components */
    public function belowErrorMessage(array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        return $this->contentSlot('belowErrorMessage', $components);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | Closure(mixed ...): (list<Component | string | Htmlable> | Schema | Component | string | Htmlable | null) | null $components */
    protected function contentSlot(string $name, array | Schema | Component | string | Htmlable | Closure | null $components): static
    {
        if ($components === null) {
            unset($this->slots[$name]);

            return $this;
        }

        $this->slots[$name] = app(Slot::class, ['name' => $name, 'owner' => $this])
            ->key("@{$name}")
            ->statePath('')
            ->smallActionTriggers()
            ->schema($components instanceof Closure
                ? static fn (Context $context, Field $component): Schema => Slot::toContentSchema($component->evaluate($components, $context->forComponent($component)))
                : Slot::toContentSchema($components));

        return $this;
    }

    public function getSlots(): array
    {
        return [...parent::getSlots(), ...(($slot = $this->getHintActionsSlot()) === null ? [] : [$slot])];
    }

    /**
     * The default stands in for a message that's unset or blank.
     *
     * @param  string | Expression<string> | Closure | null  $message
     */
    protected function evaluateMessage(string | Expression | Closure | null $message, string $default, Context $context, string $name): string
    {
        $text = $this->evaluateText($message instanceof Expression ? $message->orIfBlank($default) : $message, $context, $name);

        return trim($text ?? '') === '' ? $default : $text;
    }

    /**
     * @param  string | Expression<string> | Closure(mixed ...): string | null  $value
     * @param  array<string, mixed>  $parameters
     */
    protected function evaluateText(string | Expression | Closure | null $value, Context $context, string $name, array $parameters = []): ?string
    {
        $text = $context->prop($name, $value, $this, $parameters);

        return $text === '' ? null : $text;
    }
}
