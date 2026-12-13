<?php

namespace Filament\QueryBuilder\Forms\Components;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\View\FormsIconAlias;
use Filament\QueryBuilder\Concerns\HasConstraints;
use Filament\QueryBuilder\Constraints\Constraint;
use Filament\QueryBuilder\View\QueryBuilderIconAlias;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Size;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

class RuleBuilder extends Builder
{
    use HasConstraints;

    public const OR_BLOCK_NAME = 'or';

    public const OR_BLOCK_GROUPS_REPEATER_NAME = 'groups';

    protected int | Closure | null $maxRules = 100;

    protected int | Closure | null $maxNestingDepth = 5;

    // Rule trees use `maxRules()` and `maxNestingDepth()` instead of the generic item limit.
    protected ?int $maxItemsForProcessing = null;

    protected int $nestingDepth = 1;

    protected ?RuleBuilder $rootRuleBuilder = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('filament-query-builder::query-builder.form.rules.label'))
            ->blocks(static function (RuleBuilder $component): array {
                $blocks = array_map(
                    static fn (Constraint | array $constraints): Builder\Block | array => is_array($constraints)
                        ? array_map(static fn (Constraint $constraint): Builder\Block => $constraint->getBuilderBlock(), $constraints)
                        : $constraints->getBuilderBlock(),
                    $component->getGroupedConstraints(),
                );

                $orBlock = Builder\Block::make(static::OR_BLOCK_NAME)
                    ->label(__('filament-query-builder::query-builder.form.or_groups.block.label'))
                    ->icon(FilamentIcon::resolve(QueryBuilderIconAlias::OR_GROUP_BLOCK) ?? Heroicon::Slash)
                    ->schema([
                        Flex::make(static function (Flex $component): array {
                            /** @var RuleBuilder $builder */
                            $builder = $component->getContainer()->getParentComponent()->getContainer()->getParentComponent();

                            return [
                                Repeater::make(static::OR_BLOCK_GROUPS_REPEATER_NAME)
                                    ->label(__('filament-query-builder::query-builder.form.or_groups.label'))
                                    ->maxItemsForProcessing(null)
                                    ->schema([
                                        Flex::make([
                                            static::make('rules')
                                                ->hiddenLabel()
                                                ->partiallyRenderAfterActionsCalled($builder->shouldPartiallyRenderAfterActionsCalled())
                                                ->constraints($builder->getGroupedConstraints())
                                                ->blockPickerColumns($builder->getBlockPickerColumns())
                                                ->blockPickerWidth($builder->getBlockPickerWidth())
                                                ->maxRules($builder->getMaxRules())
                                                ->maxNestingDepth($builder->getMaxNestingDepth())
                                                ->nestingDepth($builder->getNestingDepth() + 1)
                                                ->rootRuleBuilder($builder->getRootRuleBuilder()),
                                            Actions::make(static function (Actions $component): array {
                                                /** @var Repeater $repeater */
                                                $repeater = $component->getContainer()->getParentComponent()->getContainer()->getParentComponent();

                                                return [
                                                    Action::make($deleteActionName = $repeater->getDeleteActionName())
                                                        ->label(__('filament-forms::components.repeater.actions.delete.label'))
                                                        ->icon(FilamentIcon::resolve(FormsIconAlias::COMPONENTS_REPEATER_ACTIONS_DELETE) ?? Heroicon::Trash)
                                                        ->color('danger')
                                                        ->iconButton()
                                                        ->size(Size::Small)
                                                        ->action($repeater->getAction($deleteActionName)(['item' => (string) str($component->getContainer()->getParentComponent()->getContainer()->getStatePath(isAbsolute: false))->beforeLast('.data')])->getLivewireClickHandler())
                                                        ->visible(static fn (Get $get): bool => blank($get('rules')) && (count($repeater->getRawState()) > 2)),
                                                ];
                                            })->grow(false),
                                        ])
                                            ->verticallyAlignCenter()
                                            ->extraAttributes([
                                                'role' => 'group',
                                                'aria-label' => __('filament-query-builder::query-builder.form.or_groups.group.label'),
                                            ]),
                                    ])
                                    ->addAction(static fn (Action $action, Repeater $component) => $action
                                        ->label(__('filament-query-builder::query-builder.actions.add_rule_group.label'))
                                        ->icon(FilamentIcon::resolve(QueryBuilderIconAlias::OR_GROUP_ADD_GROUP_ACTION) ?? Heroicon::Plus)
                                        ->hidden(static fn (): bool => filled(array_filter($component->getRawState() ?? [], static fn (array $itemState): bool => blank($itemState['rules'] ?? null))))
                                        ->disabled(static fn (): bool => $builder->isAtRuleLimit())
                                        ->tooltip(static fn (): ?string => $builder->getRuleLimitReachedTooltip()))
                                    ->addActionAlignment(Alignment::End)
                                    ->labelBetweenItems(__('filament-query-builder::query-builder.item_separators.or'))
                                    ->itemHeaders(false)
                                    ->defaultItems(2)
                                    ->minItems(2)
                                    ->cloneable()
                                    ->cloneAction(static fn (Action $action) => $action
                                        ->disabled(static fn (): bool => $builder->isAtRuleLimit())
                                        ->tooltip(static fn (): ?string => $builder->getRuleLimitReachedTooltip()))
                                    ->hiddenLabel()
                                    ->generateUuidUsing(static fn (): string => Str::random(4))
                                    ->partiallyRenderAfterActionsCalled($builder->shouldPartiallyRenderAfterActionsCalled()),
                                Actions::make([
                                    Action::make($cloneActionName = $builder->getCloneActionName())
                                        ->label(__('filament-forms::components.builder.actions.clone.label'))
                                        ->icon(FilamentIcon::resolve(FormsIconAlias::COMPONENTS_BUILDER_ACTIONS_CLONE) ?? Heroicon::Square2Stack)
                                        ->color('gray')
                                        ->iconButton()
                                        ->size(Size::Small)
                                        ->disabled(static fn (): bool => $builder->isAtRuleLimit())
                                        ->tooltip(static fn (): ?string => $builder->getRuleLimitReachedTooltip())
                                        ->action($builder->getAction($cloneActionName)(['item' => (string) str($component->getContainer()->getStatePath(isAbsolute: false))->beforeLast('.data')])->getLivewireClickHandler()),
                                    Action::make($deleteActionName = $builder->getDeleteActionName())
                                        ->label(__('filament-forms::components.builder.actions.delete.label'))
                                        ->icon(FilamentIcon::resolve(FormsIconAlias::COMPONENTS_BUILDER_ACTIONS_DELETE) ?? Heroicon::Trash)
                                        ->color('danger')
                                        ->iconButton()
                                        ->size(Size::Small)
                                        ->action($builder->getAction($deleteActionName)(['item' => (string) str($component->getContainer()->getStatePath(isAbsolute: false))->beforeLast('.data')])->getLivewireClickHandler()),
                                ])->grow(false),
                            ];
                        })
                            // Name the whole OR condition as a group so screen readers convey the boundary of
                            // each OR-joined branch of the query (WCAG 1.3.1).
                            ->extraAttributes([
                                'role' => 'group',
                                'aria-label' => __('filament-query-builder::query-builder.form.or_groups.block.label'),
                            ]),
                    ]);

                $blocks[] = $orBlock;

                return $blocks;
            })
            ->addAction(static fn (Action $action) => $action
                ->label(__('filament-query-builder::query-builder.actions.add_rule.label'))
                ->icon(FilamentIcon::resolve(QueryBuilderIconAlias::ADD_RULE_ACTION) ?? Heroicon::Plus)
                ->disabled(static fn (RuleBuilder $component): bool => $component->isAtRuleLimit())
                ->tooltip(static fn (RuleBuilder $component): ?string => $component->getRuleLimitReachedTooltip()))
            ->addBetweenAction(static fn (Action $action) => $action->hidden())
            ->addActionAlignment(Alignment::Start)
            ->labelBetweenItems(__('filament-query-builder::query-builder.item_separators.and'))
            ->blockHeaders(false)
            ->cloneable()
            ->cloneAction(static fn (Action $action) => $action
                ->disabled(static fn (RuleBuilder $component): bool => $component->isAtRuleLimit())
                ->tooltip(static fn (RuleBuilder $component): ?string => $component->getRuleLimitReachedTooltip()))
            ->generateUuidUsing(static fn (): string => Str::random(4))
            ->partiallyRenderAfterActionsCalled(false)
            ->extraAttributes(['class' => 'fi-fo-builder-not-contained']);
    }

    /**
     * @return array<Schema>
     */
    public function getDefaultChildSchemas(): array
    {
        // Rules can be filled from the URL or the session, so rules that do not match a constraint or do not have the structure of a rule are removed before their schemas are built.
        $rawState = $this->getRawState();
        $validRules = $this->getValidRules($rawState);

        if ($validRules !== $rawState) {
            $this->rawState($validRules);
        }

        return parent::getDefaultChildSchemas();
    }

    /**
     * @return array<array<string, mixed>>
     */
    protected function getValidRules(mixed $rules): array
    {
        if (! is_array($rules)) {
            return [];
        }

        return array_filter($rules, function (mixed $rule): bool {
            if (! is_array($rule)) {
                return false;
            }

            $type = $rule['type'] ?? null;

            if (! is_string($type)) {
                return false;
            }

            $data = $rule['data'] ?? [];

            if (! is_array($data)) {
                return false;
            }

            if ($type === static::OR_BLOCK_NAME) {
                $groups = $data[static::OR_BLOCK_GROUPS_REPEATER_NAME] ?? [];

                if (! is_array($groups)) {
                    return false;
                }

                foreach ($groups as $group) {
                    if (! is_array($group)) {
                        return false;
                    }

                    if (! is_array($group['rules'] ?? [])) {
                        return false;
                    }
                }

                return true;
            }

            if (! $this->getConstraint($type) instanceof Constraint) {
                return false;
            }

            $operator = $data[Constraint::OPERATOR_SELECT_NAME] ?? null;

            if (($operator !== null) && (! is_string($operator))) {
                return false;
            }

            $settings = $data['settings'] ?? null;

            return ($settings === null) || is_array($settings);
        });
    }

    protected function getBlockGroup(Builder\Block $block): ?string
    {
        if (($block->getName() === static::OR_BLOCK_NAME) && filled($this->blockGroups)) {
            return __('filament-query-builder::query-builder.form.or_groups.block.picker_group');
        }

        return parent::getBlockGroup($block);
    }

    public function getConstraint(string $name): ?Constraint
    {
        return $this->getConstraints()[$name] ?? null;
    }

    /**
     * @param  array<string, ?int> | int | null  $columns
     */
    public function constraintPickerColumns(array | int | null $columns = 2): static
    {
        $this->blockPickerColumns($columns);

        return $this;
    }

    public function maxRules(int | Closure | null $count): static
    {
        $this->maxRules = $count;

        return $this;
    }

    public function getMaxRules(): ?int
    {
        $count = $this->evaluate($this->maxRules);

        return ($count === null) ? null : (int) $count;
    }

    public function maxNestingDepth(int | Closure | null $depth): static
    {
        $this->maxNestingDepth = $depth;

        return $this;
    }

    public function getMaxNestingDepth(): ?int
    {
        $depth = $this->evaluate($this->maxNestingDepth);

        return ($depth === null) ? null : (int) $depth;
    }

    public function nestingDepth(int $depth): static
    {
        $this->nestingDepth = $depth;

        return $this;
    }

    public function getNestingDepth(): int
    {
        return $this->nestingDepth;
    }

    public function rootRuleBuilder(RuleBuilder $ruleBuilder): static
    {
        $this->rootRuleBuilder = $ruleBuilder;

        return $this;
    }

    public function getRootRuleBuilder(): RuleBuilder
    {
        return $this->rootRuleBuilder ?? $this;
    }

    public function canAddOrBlock(): bool
    {
        $maxNestingDepth = $this->getMaxNestingDepth();

        if ($maxNestingDepth === null) {
            return true;
        }

        // An "OR" block nests its rules one level deeper than the current builder, so it is only offered while that deeper level stays within the limit.
        return $this->getNestingDepth() < $maxNestingDepth;
    }

    /**
     * @return array<Builder\Block>
     */
    public function getBlockPickerBlocks(): array
    {
        // Security: The picker dropdown opens from its wrapper regardless of the trigger button's disabled state, so removing the pickable blocks is what actually prevents adding rules. Offer nothing once the tree is at the `maxRules()` limit, and drop the "OR" block, which nests one level deeper, once `maxNestingDepth()` would be exceeded. The disabled state and tooltip on the add button remain purely for feedback.
        if ($this->isAtRuleLimit()) {
            return [];
        }

        $blocks = parent::getBlockPickerBlocks();

        if ($this->canAddOrBlock()) {
            return $blocks;
        }

        return array_filter(
            $blocks,
            fn (Builder\Block $block): bool => $block->getName() !== static::OR_BLOCK_NAME,
        );
    }

    public function getTreeRuleCount(): int
    {
        return $this->countTreeRules($this->getRootRuleBuilder()->getRawState() ?? []);
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    public function countTreeRules(array $rules): int
    {
        $count = 0;

        foreach ($rules as $rule) {
            if (! is_array($rule)) {
                continue;
            }

            // Only leaf conditions count towards the limit; "OR" blocks and their groups are structural containers, so the count matches the number of conditions the user sees. Nesting is bounded separately by `maxNestingDepth()`.
            if (($rule['type'] ?? null) === static::OR_BLOCK_NAME) {
                foreach ($rule['data'][static::OR_BLOCK_GROUPS_REPEATER_NAME] ?? [] as $orGroup) {
                    $count += $this->countTreeRules($orGroup['rules'] ?? []);
                }

                continue;
            }

            $count++;
        }

        return $count;
    }

    public function isAtRuleLimit(): bool
    {
        $maxRules = $this->getMaxRules();

        if ($maxRules === null) {
            return false;
        }

        return $this->getTreeRuleCount() >= $maxRules;
    }

    public function getRuleLimitReachedTooltip(): ?string
    {
        if (! $this->isAtRuleLimit()) {
            return null;
        }

        return __('filament-query-builder::query-builder.max_rules_reached_tooltip', ['count' => $this->getMaxRules()]);
    }
}
