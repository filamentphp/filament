<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Alignment;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Items;
use Filament\Persistence\ModelPersistence;
use Filament\Schema;
use Filament\Schemas\Concerns\HasTable;
use Filament\Schemas\Method;
use Filament\Schemas\TableColumn;
use Illuminate\Validation\ValidationException;
use LogicException;

class Repeater extends Field
{
    use HasTable;

    protected bool $hasRecordIdentity = false;

    protected ?string $simpleItem = null;

    /** @param bool | Expression<bool> | Closure $condition */
    public function relationship(?string $name = null, ?ModelPersistence $persistence = null, bool | Expression | Closure $condition = true): static
    {
        return parent::relationship($name ?? $this->getName(), $persistence, $condition);
    }

    public function recordIdentity(bool $condition = true): static
    {
        $this->hasRecordIdentity = $condition;

        return $this;
    }

    public function getItemIdentity(): ?string
    {
        return $this->hasRecordIdentity ? '_record' : parent::getItemIdentity();
    }

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $addActionLabel = null;

    /** @var string | Expression<string> | Closure(mixed ...): string | null */
    protected string | Expression | Closure | null $addBetweenActionLabel = null;

    /** @var Alignment | Expression<Alignment | string> | Closure(mixed ...): (Alignment | string) */
    protected Alignment | Expression | Closure $addActionAlignment = Alignment::Start;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isAddable = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $canAddBetween = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isDeletable = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isDuplicable = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isReorderable = true;

    public function getType(): string
    {
        return 'repeater';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings() && $this->hasFixedTable()
            && $this->getItemIdentity() === null && $this->fillUsing === null && $this->default === null;
    }

    public function getItemType(): string
    {
        return 'repeater-item';
    }

    public function shouldRenderWithItem(): bool
    {
        // Resolve the headings and check every row against them in the same render.
        return $this->table !== null && $this->table !== [];
    }

    public function validate(): void
    {
        if ($this->default !== null) {
            throw new LogicException('Repeater defaults are not supported. Use fillUsing() to supply items.');
        }

        if ($this->simpleItem !== null && $this->getItemIdentity() !== null) {
            throw new LogicException("Repeater [{$this->getName()}] has simple() with relationship() or recordIdentity(), which need items that are arrays.");
        }
    }

    public function schema(array | Schema | Closure $components): static
    {
        $this->simpleItem = null;

        return parent::schema($components);
    }

    /**
     * Makes each item hold only `$field`, shown beside its actions where space allows without its label, so its value is a flat list
     * of the field's values. Inside an item, the value is still under the field's name, so hooks set the items as
     * arrays such as `[['email' => 'dan@example.com']]`. It replaces `schema()`.
     */
    public function simple(Field $field): static
    {
        $this->table = null;
        $this->schema([$field]);
        $this->simpleItem = $field->getName();

        return $this;
    }

    /** @param list<TableColumn> | Closure(mixed ...): (list<TableColumn> | null) | null $columns */
    public function table(array | Closure | null $columns): static
    {
        // The item shape cannot depend on a callback's result at render time.
        if ($columns !== null && $columns !== []) {
            $this->simpleItem = null;
        }

        $this->table = $columns;

        return $this;
    }

    public function getSimpleItem(): ?string
    {
        return $this->simpleItem;
    }

    public function getItemSchema(?Context $context = null): ?Schema
    {
        return $this->getSchema($context);
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function addActionLabel(string | Expression | Closure | null $label): static
    {
        $this->addActionLabel = $label;

        return $this;
    }

    /** @param Alignment | Expression<Alignment | string> | Closure $alignment */
    public function addActionAlignment(Alignment | Expression | Closure $alignment): static
    {
        $this->addActionAlignment = $alignment;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function addable(bool | Expression | Closure $condition = true): static
    {
        $this->isAddable = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function addBetween(bool | Expression | Closure $condition = true): static
    {
        $this->canAddBetween = $condition;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function addBetweenActionLabel(string | Expression | Closure | null $label): static
    {
        $this->addBetweenActionLabel = $label;

        return $this;
    }

    /**
     * Evaluated for each item, inside it, so `$context->get('status')` reads the item's `status`.
     *
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function deletable(bool | Expression | Closure $condition = true): static
    {
        $this->isDeletable = $condition;

        return $this;
    }

    /**
     * Evaluated for each item, as `deletable()` is. Record-backed items are never duplicated.
     *
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function duplicable(bool | Expression | Closure $condition = true): static
    {
        $this->isDuplicable = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function reorderable(bool | Expression | Closure $condition = true): static
    {
        $this->isReorderable = $condition;

        return $this;
    }

    public function getDefault(Context $context): mixed
    {
        return $this->fillValue($context, []);
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        return Items::keyed($value);
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);
        $table = $this->getTableProps($context);
        $fallback = $this->label instanceof Expression ? '' : 'Add to ' . static::formatLabelForSentence($props['label']);

        return [
            ...$props,
            'addActionLabel' => $this->getLabelProp($context, 'addActionLabel', $this->addActionLabel, $fallback),
            'addable' => $this->evaluateBoolean($this->isAddable, $context, 'addable'),
            'reorderable' => $this->evaluateBoolean($this->isReorderable, $context, 'reorderable'),
            'addBetween' => $this->evaluateBoolean($this->canAddBetween, $context, 'addBetween'),
            'addBetweenActionLabel' => $this->getLabelProp($context, 'addBetweenActionLabel', $this->addBetweenActionLabel, 'Insert between'),
            'addActionAlignment' => $this->evaluateAlignment($this->addActionAlignment, $context, 'addActionAlignment'),
            'simple' => $this->simpleItem !== null,
            ...($table === null ? [] : ['table' => $table]),
        ];
    }

    /** Whether the item can be deleted and duplicated, each only when it's not always allowed. */
    public function getItemProps(Context $context): array
    {
        $props = [];
        $duplicable = $this->getItemIdentity() === null ? $this->isDuplicable : false;

        foreach (['deletable' => $this->isDeletable, 'duplicable' => $duplicable] as $name => $setting) {
            if ($setting !== true) {
                $props[$name] = $this->evaluateBoolean($setting, $context, $name, ['state' => $context->get('../')]);
            }
        }

        return $props;
    }

    /** @param string | Expression<string> | Closure | null $label */
    protected function getLabelProp(Context $context, string $name, string | Expression | Closure | null $label, string $fallback): string
    {
        $label = $label instanceof Expression ? $label->orIfBlank($fallback) : $label;
        $label = $context->prop($name, $label, $this);

        return is_string($label) && preg_match('/[^\p{Z}\x{0009}-\x{000D}\x{0085}]/u', $label) ? $label : $fallback;
    }

    /**
     * `add` takes `{}`, or `{ after }` to add the item right after another. Each method checks the setting that allows
     * it again, for the state the request holds, and changes nothing when it doesn't.
     */
    public function getMethods(): array
    {
        $methods = [];

        foreach (['add', 'delete', 'duplicate', 'reorder'] as $operation) {
            $methods[$operation] = Method::write(function (Context $context, array $arguments) use ($operation): void {
                abort_if($operation === 'duplicate' && $this->getItemIdentity() !== null, 403);

                if (in_array($operation, ['delete', 'duplicate'], true) && ! is_string($arguments['item'] ?? null)) {
                    throw ValidationException::withMessages(['arguments' => 'The arguments are invalid.']);
                }
                $after = $operation === 'add' ? ($arguments['after'] ?? null) : null;

                if ($after !== null && ! is_string($after)) {
                    throw ValidationException::withMessages(['arguments' => 'The arguments are invalid.']);
                }

                if ($operation === 'reorder' && (! is_array($arguments['items'] ?? null) || ! array_is_list($arguments['items']) || count(array_filter($arguments['items'], is_string(...))) !== count($arguments['items']))) {
                    throw ValidationException::withMessages(['arguments' => 'The arguments are invalid.']);
                }

                $items = Items::keyed($context->get($this->getName()));

                if (in_array($operation, ['delete', 'duplicate'], true) && ! array_key_exists($arguments['item'], $items)) {
                    return;
                }
                $item = $arguments['item'] ?? $after;
                $itemContext = is_string($item) ? $context->inside($this->getName() . '.' . $item) : null;

                if (! $this->isAllowed($operation, $context, $itemContext, $after !== null)) {
                    return;
                }

                if ($operation === 'add' && count($items) < $this->getItemLimit($context)) {
                    $newKey = Items::newKey($items);

                    if ($after !== null) {
                        $items = $this->insertAfter($items, $after, $newKey, []);
                    } else {
                        $items[$newKey] = [];
                    }
                } elseif ($operation === 'delete') {
                    unset($items[$arguments['item']]);
                } elseif ($operation === 'duplicate' && count($items) < $this->getItemLimit($context)) {
                    $items = $this->insertAfter($items, $arguments['item'], Items::newKey($items), $items[$arguments['item']]);
                } elseif ($operation === 'reorder') {
                    $reordered = [];

                    foreach ($arguments['items'] as $key) {
                        if (is_string($key) && array_key_exists($key, $items)) {
                            $reordered[$key] = $items[$key];
                        }
                    }
                    $items = $reordered + $items;
                }
                $context->set($this->getName(), $items);
            });
        }

        return [...parent::getMethods(), ...$methods];
    }

    protected function isAllowed(string $operation, Context $context, ?Context $itemContext, bool $isBetween): bool
    {
        return (bool) match ($operation) {
            'add' => $this->evaluateBoolean($this->isAddable, $context->inside('')) && (! $isBetween || $this->evaluateBoolean($this->canAddBetween, $context->inside(''))),
            'reorder' => $this->evaluateBoolean($this->isReorderable, $context->inside('')),
            'delete' => $itemContext !== null && $this->evaluateBoolean($this->isDeletable, $itemContext, parameters: ['state' => $itemContext->get('../')]),
            'duplicate' => $itemContext !== null && $this->evaluateBoolean($this->isDuplicable, $itemContext, parameters: ['state' => $itemContext->get('../')]),
            default => false,
        };
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array<array-key, mixed>
     */
    protected function insertAfter(array $items, string $after, string $key, mixed $value): array
    {
        $inserted = [];

        foreach ($items as $existing => $item) {
            $inserted[$existing] = $item;

            if ((string) $existing === $after) {
                $inserted[$key] = $value;
            }
        }

        return $inserted;
    }
}
