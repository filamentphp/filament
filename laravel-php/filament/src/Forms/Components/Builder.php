<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Actions\Action;
use Filament\Alignment;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\InvalidItemArguments;
use Filament\Forms\Items;
use Filament\Html;
use Filament\Localization;
use Filament\Schema;
use Filament\Schemas\Columns;
use Filament\Schemas\Components\Modal;
use Filament\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use LogicException;

class Builder extends RepeatingField
{
    protected const string ACTION_TRANSLATIONS = 'filament-forms::components.builder.actions.';

    protected const array ITEM_METHODS = ['delete', 'clone', 'reorder'];

    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var array<array-key, Block | list<Block>> | Closure(mixed ...): array<array-key, Block | list<Block>> */
    protected array | Closure $blocks = [];

    protected bool | Expression | Closure $hasBlockLabels = true;

    protected bool | Expression | Closure $hasBlockIcons = false;

    protected bool | Expression | Closure $hasBlockPreviews = false;

    protected bool | Expression | Closure $hasInteractiveBlockPreviews = false;

    /** @var list<array<string, int | Closure | null> | int | Closure> */
    protected array $blockPickerColumns = [];

    protected Width | string | Expression | Closure | null $blockPickerWidth = null;

    protected bool | Expression | Closure | null $isSearchable = false;

    protected string | Htmlable | Expression | Closure | null $searchPrompt = null;

    protected string | Htmlable | Expression | Closure | null $noSearchResultsMessage = null;

    public function __construct(string $name)
    {
        parent::__construct($name);

        $this->hasItemNumbers = true;
        $this->canAddBetween = true;
        $this->isReorderable = true;
    }

    public function getType(): string
    {
        return 'builder';
    }

    public function getItemType(): string
    {
        return 'builder-item';
    }

    public function getItemIdentity(): string
    {
        return 'type';
    }

    public function getItemDataPath(): string
    {
        return 'data';
    }

    public function hasDynamicSchema(): bool
    {
        return true;
    }

    /** @param array<array-key, Block | list<Block>> | Closure $blocks */
    public function blocks(array | Closure $blocks): static
    {
        $this->blocks = $blocks;

        return $this;
    }

    public function blockLabels(bool | Expression | Closure $condition = true): static
    {
        $this->hasBlockLabels = $condition;

        return $this;
    }

    public function blockHeaders(bool | Expression | Closure $condition = true): static
    {
        $this->hasItemHeaders = $condition;

        return $this;
    }

    public function blockIcons(bool | Expression | Closure $condition = true): static
    {
        $this->hasBlockIcons = $condition;

        return $this;
    }

    public function blockNumbers(bool | Expression | Closure $condition = true): static
    {
        $this->hasItemNumbers = $condition;

        return $this;
    }

    public function truncateBlockLabel(bool | Expression | Closure $condition = true): static
    {
        $this->isItemLabelTruncated = $condition;

        return $this;
    }

    public function blockPreviews(bool | Expression | Closure $condition = true, bool | Expression | Closure $areInteractive = false): static
    {
        $this->hasBlockPreviews = $condition;
        $this->hasInteractiveBlockPreviews = $areInteractive;

        return $this;
    }

    public function editAction(?Closure $callback): static
    {
        return $this->actionUsing('edit', $callback);
    }

    public function addActionAlignment(Alignment | string | Expression | Closure | null $addActionAlignment): static
    {
        return parent::addActionAlignment(is_string($addActionAlignment) ? Alignment::from($addActionAlignment) : ($addActionAlignment ?? Alignment::Center));
    }

    /** @param list<Action | Closure> | Closure(mixed ...): list<Action> $actions */
    public function extraItemActions(array | Closure $actions): static
    {
        $this->extraItemActions = [...$this->extraItemActions, ...Arr::wrap($actions)];

        return $this;
    }

    /** @param array<string, int | Closure | null> | int | Closure | null $columns */
    public function blockPickerColumns(array | int | Closure | null $columns = 2): static
    {
        $this->blockPickerColumns[] = $columns ?? ['lg' => null];

        return $this;
    }

    public function blockPickerWidth(Width | string | Expression | Closure | null $width): static
    {
        $this->blockPickerWidth = $width;

        return $this;
    }

    public function searchable(bool | Expression | Closure | null $condition = true): static
    {
        $this->isSearchable = $condition;

        return $this;
    }

    public function searchPrompt(string | Htmlable | Expression | Closure | null $message): static
    {
        $this->searchPrompt = $message;

        return $this;
    }

    public function noSearchResultsMessage(string | Htmlable | Expression | Closure | null $message): static
    {
        $this->noSearchResultsMessage = $message;

        return $this;
    }

    public function validate(): void
    {
        $this->validateItemCountConfiguration();

        if ($this->getRelationship() !== null) {
            throw new LogicException('A builder stores blocks in one attribute. Use a repeater for related records.');
        }
    }

    public function validateFixedSchema(): void
    {
        if (is_array($this->blocks)) {
            foreach ($this->normalizeBlocks($this->blocks) as [$block]) {
                Schema::validate($block->getSchema()->getComponents(), isPage: false);
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $blocks
     * @return array<string, array{Block, ?string}>
     */
    protected function normalizeBlocks(array $blocks): array
    {
        $ungrouped = $grouped = [];

        foreach ($blocks as $group => $definition) {
            foreach (is_array($definition) ? $definition : [$definition] as $block) {
                if (! $block instanceof Block || isset($ungrouped[$block->getName()]) || isset($grouped[$block->getName()])) {
                    throw new LogicException('Each builder block must have a unique name.');
                }

                if (is_string($group) && is_array($definition)) {
                    $grouped[$block->getName()] = [$block, $group];
                } else {
                    $ungrouped[$block->getName()] = [$block, null];
                }
            }
        }

        return $ungrouped + $grouped;
    }

    /** @return array<string, array{Block, ?string}> */
    protected function getBlocks(Context $context): array
    {
        return $this->normalizeBlocks($this->evaluate($this->blocks, $context, ['state' => $context->get($this->name)]));
    }

    protected function getBlock(Context $context, mixed $type): Block
    {
        $block = is_string($type) ? ($this->getBlocks($context)[$type][0] ?? null) : null;

        if ($block === null) {
            throw InvalidItemArguments::withMessages(['state' => Localization::get('filament-forms::validation.builder.invalid_block')]);
        }

        $block->getAuthorizationResponse($context)->authorize();

        return $block;
    }

    public function getItemSchema(?Context $context = null): Schema
    {
        if ($context === null) {
            return Schema::make();
        }

        $block = $this->getBlock($context->forComponent($this)->inside(''), $context->get('type'));

        return $block->getSchema($context->inside('data'), ['state' => $context->get('data') ?? []]);
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        if ($value !== null && ! is_array($value)) {
            throw new LogicException('A builder must be filled with a list of blocks.');
        }

        foreach ($value ?? [] as $item) {
            if (! is_array($item) || ! is_string($item['type'] ?? null) || ! is_array($item['data'] ?? null) || ($item['data'] !== [] && array_is_list($item['data']))) {
                throw new LogicException('A builder block needs a type and an associative data array.');
            }
        }

        return Items::keyed($value);
    }

    protected function getTypeRules(Context $context): array
    {
        return [...parent::getTypeRules($context), function (string $attribute, mixed $value, Closure $fail) use ($context): void {
            $counts = array_count_values(array_filter(array_column(Items::keyed($value), 'type'), is_string(...)));

            foreach ($this->getBlocks($context) as [$block]) {
                $maximum = $block->getMaxItems($context);

                if ($maximum !== null && ($counts[$block->getName()] ?? 0) > $maximum) {
                    $fail(Localization::get('filament-forms::validation.builder.max_items', ['block' => $block->getLabel($context, inPicker: true), 'max' => $maximum]));
                }
            }
        }];
    }

    protected function atLimit(Block $block, Context $context): bool
    {
        $maximum = $block->getMaxItems($context);

        if ($maximum === null) {
            return false;
        }

        $items = $context->getRaw($this->name);

        return $maximum === 0 || (is_array($items) && count(array_keys(array_column($items, 'type'), $block->getName(), true)) >= $maximum);
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);
        $blocks = [];

        foreach ($this->getBlocks($context) as [$block, $group]) {
            if ($block->getAuthorizationResponse($context)->denied() || $block->isHidden($context) || $this->atLimit($block, $context)) {
                continue;
            }

            $blocks[] = ['name' => $block->getName(), 'label' => $block->getLabel($context, inPicker: true), 'icon' => $block->getIcon($context), 'group' => $group];
        }

        $columns = ['default' => 1];

        foreach ($this->blockPickerColumns as $setting) {
            $resolved = $this->evaluate($setting, $context);

            foreach (is_array($resolved) ? $resolved : ['lg' => $resolved] as $breakpoint => $column) {
                $count = $this->evaluate($column, $context);

                if (! is_string($breakpoint) || ($count !== null && ! is_int($count))) {
                    throw new LogicException('Specify a column count for each block picker breakpoint.');
                }

                if ($count === null) {
                    unset($columns[$breakpoint]);
                } else {
                    $columns = Columns::merge($columns, [$breakpoint => $count]);
                }
            }
        }

        $columns += ['default' => 1];
        $width = Width::resolve($this->blockPickerWidth, $context, 'blockPickerWidth', $this) ?? ([2 => 'md', 3 => '2xl', 4 => '4xl', 5 => '6xl', 6 => '7xl'][max($columns)] ?? null);
        $prompt = $context->prop('searchPrompt', $this->searchPrompt, $this) ?? Localization::get('filament-forms::components.builder.block_picker.search_prompt');
        $empty = $context->prop('noSearchResultsMessage', $this->noSearchResultsMessage, $this) ?? Localization::get('filament-forms::components.builder.block_picker.no_search_results_message');

        return [
            ...$props,
            'simple' => false,
            'compact' => false,
            'blocks' => $blocks,
            'blockLabels' => $this->evaluateBoolean($this->hasBlockLabels, $context, 'blockLabels'),
            'blockPreviews' => $this->evaluateBoolean($this->hasBlockPreviews, $context),
            'interactiveBlockPreviews' => $this->evaluateBoolean($this->hasInteractiveBlockPreviews, $context, 'interactiveBlockPreviews'),
            'blockPickerColumns' => $columns,
            'blockPickerWidth' => $width,
            'searchable' => $this->evaluateBoolean($this->isSearchable ?? false, $context, 'searchable'),
            'searchPrompt' => $prompt instanceof Htmlable ? Html::content($prompt)['plain'] ?? '' : $prompt,
            'noSearchResultsMessage' => $empty instanceof Htmlable ? Html::content($empty)['plain'] ?? '' : $empty,
        ];
    }

    public function getItemProps(Context $context): array
    {
        $scope = $context->forComponent($this)->inside('');
        $block = $this->getBlock($scope, $context->get('type'));
        $data = $context->inside('data');
        $props = parent::getItemProps($context);

        if ($this->atLimit($block, $scope)) {
            $props['cloneable'] = $context->prop('cloneable', false);
        }

        return [
            ...$props,
            'label' => $block->isLabelHidden($data) ? null : $block->getLabel($data),
            'icon' => $this->evaluateBoolean($this->hasBlockIcons, $scope) ? $block->getIcon($data) : null,
            'preview' => $this->evaluateBoolean($this->hasBlockPreviews, $scope) ? $block->getPreview($data) : null,
            'visible' => ! $block->isHidden($scope),
        ];
    }

    protected function isAllowed(string $operation, Context $context, ?Context $itemContext, bool $isBetween, int $count): bool
    {
        if (! parent::isAllowed($operation, $context, $itemContext, $isBetween, $count)) {
            return false;
        }

        if ($itemContext === null) {
            return true;
        }

        $block = $this->getBlock($context, $itemContext->get('type'));

        return ! $block->isHidden($context) && ($operation !== 'clone' || ! $this->atLimit($block, $context));
    }

    protected function hasActionCallback(string $operation): bool
    {
        return in_array($operation, ['add', 'addBetween'], true) || parent::hasActionCallback($operation);
    }

    public function getItemSlots(string $item, int $index): array
    {
        $slots = parent::getItemSlots($item, $index);

        if ($this->hasBlockPreviews !== false) {
            $slots[] = $this->actionSlot('edit', $item, $index);
        }

        return $slots;
    }

    protected function configureItemAction(Action $action, string $operation, Context $scope, ?string $item, ?int $index): void
    {
        if (! in_array($operation, ['add', 'addBetween', 'edit'], true)) {
            parent::configureItemAction($action, $operation, $scope, $item, $index);

            return;
        }

        $editing = $operation === 'edit';
        $previews = $this->evaluateBoolean($this->hasBlockPreviews, $scope);

        if ($editing && ! $previews) {
            $action->hidden();

            return;
        }

        $resolve = function (Context $context, array $arguments) use ($editing, $item): Block {
            $owner = $context->forComponent($this)->inside('');
            $items = Items::keyed($owner->getRaw($this->name));

            if ($item !== null && (! isset($items[$item]) || ($arguments['identity'] ?? null) !== $items[$item]['type'])) {
                throw InvalidItemArguments::withMessages(['arguments' => Localization::get('filament-forms::validation.items.stale_action')]);
            }

            $block = $this->getBlock($owner, $editing ? $arguments['identity'] : ($arguments['block'] ?? null));
            abort_if($this->isDisabled($owner) || $block->isHidden($owner), 403);

            if (! $editing) {
                abort_unless($this->isAllowed('add', $owner, null, $item !== null, count($items)) && ! $this->atLimit($block, $owner), 403);
                abort_if(count($items) >= $this->getMaxItemsForProcessing($owner), 422);
            }

            return $block;
        };

        $save = function (Context $context, array $arguments, array $data) use ($resolve, $editing, $item): bool {
            $block = $resolve($context, $arguments);
            $owner = $context->forComponent($this);
            $items = Items::keyed($owner->getRaw($this->name));
            $value = ['type' => $block->getName(), 'data' => $data];

            if ($editing) {
                $items[$item] = $value;
            } elseif ($item === null) {
                $items[Items::newKey($items)] = $value;
            } else {
                $items = $this->insertAfter($items, $item, Items::newKey($items), $value);
            }

            $owner->set($this->name, $items);

            return true;
        };

        if ($editing) {
            $action->action($save)->fillForm(static fn (Context $context): array => (array) $context->getRaw('data'));
        } else {
            $action->repeaterAction($operation, $save);
        }

        if ($previews) {
            $prefix = self::ACTION_TRANSLATIONS . Str::snake($operation) . '.modal.';
            $action->modal(Modal::make()
                ->heading(Localization::get($prefix . 'heading', ['label' => $this->getLabel($scope)]))
                ->submitActionLabel(Localization::get($prefix . ($editing ? 'actions.save.label' : 'actions.add.label'))))
                ->schema(function (Context $context, array $arguments) use ($resolve, $editing): Schema {
                    $block = $resolve($context, $arguments);
                    // A new block has no item yet. Keep parent paths relative to an empty sibling, not the insertion target.
                    $data = $editing ? $context->inside('data') : $context->forComponent($this)->withoutItem()->inside($this->name . '.@new.data');
                    $schema = clone $block->getSchema($data, ['state' => $data->get('') ?? []]);
                    $schema->editsDraft = true;

                    return $schema->lazyLoaded(false);
                });
        }
    }
}
