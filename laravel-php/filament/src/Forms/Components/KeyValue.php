<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Concerns\HasItemActions;
use Filament\Forms\Items;
use Filament\Localization;
use Filament\Schema;
use Illuminate\Translation\PotentiallyTranslatedString;
use LogicException;
use stdClass;
use Traversable;

class KeyValue extends Field
{
    use HasItemActions;

    /** The row operations, in the order their buttons appear on a row. */
    protected const array ITEM_ACTIONS = ['reorder', 'delete'];

    /** The field's own buttons. */
    protected const array ACTIONS = ['add'];

    /** @var list<string> */
    protected const array ITEM_METHODS = ['add', 'delete', 'reorder'];

    protected const bool KEEPS_ITEM = true;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $deleteActionLabel = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $reorderActionLabel = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $keyLabel = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $valueLabel = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $keyPlaceholder = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $valuePlaceholder = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $hasEditableKeys = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $hasEditableValues = true;

    protected bool $isSubmittedAsList = false;

    /** Built once from the settings, since every row reads it. */
    protected ?Schema $rowSchema = null;

    /** @var array{string, string} | null */
    private ?array $rowDefaults = null;

    public function __clone(): void
    {
        parent::__clone();

        $this->rowSchema = null;
    }

    public function getType(): string
    {
        return 'key-value';
    }

    public function getItemType(): string
    {
        return 'repeater-item';
    }

    public function shouldRenderWithItem(): bool
    {
        // The headings and the rows' inputs share the same labels.
        return true;
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings() && $this->getLocalDefaultItemCount() !== null;
    }

    public function getLocalDefaultItemCount(): ?int
    {
        return $this->default === null && $this->fillUsing === null ? 1 : null;
    }

    public function hasFixedItemControls(): bool
    {
        return static::class === self::class && array_filter($this->actionCallbacks) === []
            && ! array_any([$this->isAddable, $this->isDeletable, $this->isReorderable], static fn (mixed $setting): bool => $setting instanceof Closure);
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function deleteActionLabel(string | Expression | Closure | null $label): static
    {
        $this->deleteActionLabel = $label;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function reorderActionLabel(string | Expression | Closure | null $label): static
    {
        $this->reorderActionLabel = $label;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function keyLabel(string | Expression | Closure | null $label): static
    {
        $this->keyLabel = $label;
        $this->rowSchema = null;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function valueLabel(string | Expression | Closure | null $label): static
    {
        $this->valueLabel = $label;
        $this->rowSchema = null;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $placeholder */
    public function keyPlaceholder(string | Expression | Closure | null $placeholder): static
    {
        $this->keyPlaceholder = $placeholder;
        $this->rowSchema = null;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $placeholder */
    public function valuePlaceholder(string | Expression | Closure | null $placeholder): static
    {
        $this->valuePlaceholder = $placeholder;
        $this->rowSchema = null;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function editableKeys(bool | Expression | Closure $condition = true): static
    {
        $this->hasEditableKeys = $condition;
        $this->rowSchema = null;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function editableValues(bool | Expression | Closure $condition = true): static
    {
        $this->hasEditableValues = $condition;
        $this->rowSchema = null;

        return $this;
    }

    /** Submits a list of `key` and `value` rows in their order, instead of a map of keys to values. */
    public function submitAsList(bool $condition = true): static
    {
        $this->isSubmittedAsList = $condition;

        return $this;
    }

    public function validate(): void
    {
        if ($this->getRelationship() !== null) {
            throw new LogicException("Key-value field [{$this->getName()}] doesn't support relationship(). Use a repeater to edit related records.");
        }
    }

    public function getItemSchema(?Context $context = null): ?Schema
    {
        $defaults = [Localization::get('filament-forms::components.key_value.fields.key.label'), Localization::get('filament-forms::components.key_value.fields.value.label')];

        if ($this->rowDefaults !== $defaults) {
            $this->rowDefaults = $defaults;
            $this->rowSchema = null;
        }

        return $this->rowSchema ??= Schema::from([
            TextInput::make('key')
                ->label($this->getRowText($this->withDefaultLabel($this->keyLabel, $defaults[0])))
                ->placeholder($this->getRowText($this->keyPlaceholder))
                ->readOnly($this->getReadOnlySetting($this->hasEditableKeys))
                ->rule('required', static fn (Context $context): bool => ! static::isBlankValue($context->get('value')))
                ->rule(static fn (Context $context, Field $component): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($context, $component): void {
                    static::validateKey($context, $component, $value, $fail);
                }),
            KeyValueInput::make('value')
                ->label($this->getRowText($this->withDefaultLabel($this->valueLabel, $defaults[1])))
                ->placeholder($this->getRowText($this->valuePlaceholder))
                ->readOnly($this->getReadOnlySetting($this->hasEditableValues)),
        ]);
    }

    public function getMapItem(): ?array
    {
        return $this->isSubmittedAsList ? null : ['key', 'value'];
    }

    /** Fully blank rows, such as the one a new field starts with, aren't submitted. */
    public function shouldSubmitItem(array $item): bool
    {
        return ! static::isBlankKey($item['key'] ?? null) || ! static::isBlankValue($item['value'] ?? null);
    }

    public function getDefault(Context $context): mixed
    {
        $items = Items::keyed($this->fillValue($context, $this->evaluate($this->default, $context)));
        $this->checkDefaultItems($context, count($items));

        return $items;
    }

    /**
     * Accepts a key-to-value map or a list of `key` and `value` rows, and starts an empty field with a blank row.
     *
     * @return list<array<string, mixed>>
     */
    public function getFilledItems(mixed $value): array
    {
        $isMap = $value instanceof stdClass;

        if ($isMap) {
            $value = (array) $value;
        } elseif ($value === null) {
            $value = [];
        }

        if (! is_iterable($value)) {
            throw new LogicException("Key-value field [{$this->getName()}] requires a map of keys to values or a list of rows. Cast its model attribute to an array.");
        }

        $value = is_array($value) ? $value : iterator_to_array($value);
        $isListOfRows = ! $isMap && array_is_list($value) && array_all($value, static fn (mixed $row): bool => is_object($row) || $row === [] || (is_array($row) && ! array_is_list($row)));
        $rows = [];

        foreach ($value as $key => $item) {
            $rows[] = $isListOfRows
                ? ['key' => data_get($item, 'key'), 'value' => data_get($item, 'value')]
                : ['key' => (string) $key, 'value' => $item];
        }

        return $rows === [] ? [[]] : $rows;
    }

    /**
     * Callbacks and rules read a map of keys to values, without rows that have a blank key. The last row with a key wins.
     *
     * A value that isn't a map or a list stays as it is.
     */
    public function getCallbackState(mixed $value): mixed
    {
        $value = $value instanceof Traversable ? iterator_to_array($value) : $value;
        $value = $value instanceof stdClass ? (array) $value : $value;

        if (! is_array($value)) {
            return $value ?? [];
        }

        if (Items::isKeyList($value) || ! Items::hasOnlyItems($value)) {
            return $value;
        }

        $values = [];

        foreach (Items::keyed($value) as $row) {
            $key = $row['key'] ?? null;

            // An unvalidated key can hold anything.
            if ((is_string($key) && ! static::isBlankKey($key)) || is_int($key) || is_float($key)) {
                $values[(string) $key] = $row['value'] ?? null;
            }
        }

        return $values;
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        return Items::keyed($value);
    }

    public function getProps(Context $context): array
    {
        return [
            ...parent::getProps($context),
            'keyLabel' => $this->getLabelProp($context, 'keyLabel', $this->keyLabel, Localization::get('filament-forms::components.key_value.fields.key.label')),
            'valueLabel' => $this->getLabelProp($context, 'valueLabel', $this->valueLabel, Localization::get('filament-forms::components.key_value.fields.value.label')),
            'addActionLabel' => $this->getLabelProp($context, 'addActionLabel', $this->addActionLabel, Localization::get('filament-forms::components.key_value.actions.add.label')),
            'deleteActionLabel' => $this->getLabelProp($context, 'deleteActionLabel', $this->deleteActionLabel, Localization::get('filament-forms::components.key_value.actions.delete.label')),
            'reorderActionLabel' => $this->getLabelProp($context, 'reorderActionLabel', $this->reorderActionLabel, Localization::get('filament-forms::components.key_value.actions.reorder.label')),
            'addable' => $this->evaluateBoolean($this->isAddable, $context, 'addable'),
            'reorderable' => $this->isReorderable($context, 'reorderable'),
        ];
    }

    /** Whether the row can be deleted, unless it always can. */
    public function getItemProps(Context $context): array
    {
        return $this->isDeletable === true
            ? []
            : ['deletable' => $this->evaluateBoolean($this->isDeletable, $context, 'deletable', ['state' => $context->get('../')])];
    }

    protected function getActionSlotLabel(string $operation, Context $scope): string | Expression
    {
        return match ($operation) {
            'add' => $this->getScopedLabel($scope, $this->addActionLabel, Localization::get('filament-forms::components.key_value.actions.add.label')),
            'delete' => $this->getScopedLabel($scope, $this->deleteActionLabel, Localization::get('filament-forms::components.key_value.actions.delete.label')),
            default => $this->getScopedLabel($scope, $this->reorderActionLabel, Localization::get('filament-forms::components.key_value.actions.reorder.label')),
        };
    }

    /**
     * Resolves a row input's text beside this field, not inside the row.
     *
     * @param  string | Expression<string> | Closure | null  $text
     * @return string | Expression<string> | Closure | null
     */
    protected function getRowText(string | Expression | Closure | null $text): string | Expression | Closure | null
    {
        return match (true) {
            $text instanceof Expression => $this->getRowExpression($text),
            $text instanceof Closure => $this->getRowCallback($text),
            default => $text,
        };
    }

    /**
     * @template TValue
     *
     * @param  Expression<TValue>  $expression
     * @return Expression<TValue>
     */
    protected function getRowExpression(Expression $expression): Expression
    {
        $toField = str_repeat('../', substr_count($this->getName(), '.') + 2);

        return $expression->mapPaths(static fn (string $path): string => str_starts_with($path, '/') ? $path : $toField . $path);
    }

    protected function getRowCallback(Closure $callback): Closure
    {
        return fn (Context $context): mixed => $this->evaluate($callback, $context->forComponent($this)->inside(''));
    }

    /**
     * @param  bool | Expression<bool> | Closure  $isEditable
     * @return bool | Expression<bool> | Closure
     */
    protected function getReadOnlySetting(bool | Expression | Closure $isEditable): bool | Expression | Closure
    {
        if ($isEditable instanceof Expression) {
            $isEditable->assertBooleanResult();
        }

        return match (true) {
            $isEditable instanceof Expression => $this->getRowExpression($isEditable->not()),
            $isEditable instanceof Closure => $this->getRowCallback(fn (Context $context): bool => ! $this->evaluateBoolean($isEditable, $context)),
            default => ! $isEditable,
        };
    }

    /** @param Closure(string, ?string=): PotentiallyTranslatedString $fail */
    protected static function validateKey(Context $context, Field $component, mixed $key, Closure $fail): void
    {
        // Laravel's `required` rule accepts a key of only Unicode spaces.
        if (static::isBlankKey($key)) {
            if (! static::isBlankValue($context->get('value'))) {
                $fail('validation.required')->translate();
            }

            return;
        }

        // `distinct()` would treat `1` and `01` as the same key.
        if (in_array($key, $component->getSiblingRepeaterItemStates($context), true)) {
            $fail('validation.distinct')->translate();
        }
    }

    /**
     * @param  string | Expression<string> | Closure | null  $label
     * @return string | Expression<string> | Closure
     */
    protected function withDefaultLabel(string | Expression | Closure | null $label, string $default): string | Expression | Closure
    {
        return match (true) {
            $label instanceof Expression => $label->orIfBlank($default),
            $label instanceof Closure => fn (Context $context): string => $this->getLabelProp($context, 'label', $label, $default),
            default => blank($label) ? $default : $label,
        };
    }

    protected static function isBlankKey(mixed $key): bool
    {
        return $key === null || (is_string($key) && preg_match('/\A[\p{Z}\x{0009}-\x{000D}\x{0085}]*\z/u', $key) === 1);
    }

    /** `0` and `false` are values. */
    protected static function isBlankValue(mixed $value): bool
    {
        return $value === null || $value === '';
    }
}
