<?php

namespace Filament\Forms\Components\RichEditor\Concerns;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\RichEditor\RichContentCustomBlock;
use Filament\Forms\Components\RichEditor\TipTapExtensions\CustomBlockExtension;
use Filament\Localization;
use Filament\Schemas\Components\Modal;
use Filament\Width;
use Illuminate\Support\Collection;
use LogicException;

/** @phpstan-type Blocks array<array-key, class-string<RichContentCustomBlock> | array<mixed> | Closure> */
trait HasCustomBlocks
{
    /** @var Blocks | Closure(mixed ...): (Blocks | null) | null */
    protected array | Closure | null $customBlocks = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $hasMinimalCustomBlockControls = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $hasCustomBlocksGrid = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $hasSearchableCustomBlocks = false;

    /** @param Blocks | Closure | null $blocks */
    public function customBlocks(array | Closure | null $blocks): static
    {
        $this->customBlocks = $blocks;

        return $this;
    }

    protected function resolveCustomBlocks(?Context $context): RichContent
    {
        $blocks = $this->customBlocks;

        if ($blocks instanceof Closure) {
            $blocks = $context === null ? [] : $this->evaluate($blocks, $context->inside(''));
        }

        return $blocks === null ? ($this->richContent ?? RichContent::make()) : RichContent::make()->customBlocks($blocks);
    }

    /** @return list<class-string<RichContentCustomBlock>> */
    public function getCustomBlocks(?Context $context = null): array
    {
        return array_values($this->resolveCustomBlocks($context)->getCustomBlocks());
    }

    /** @return class-string<RichContentCustomBlock> | null */
    public function getCustomBlock(string $id, Context $context): ?string
    {
        return $this->resolveCustomBlocks($context)->getCustomBlocks()[$id] ?? null;
    }

    /** @return Collection<string, Collection<int, class-string<RichContentCustomBlock>>> */
    public function getGroupedCustomBlocks(Context $context): Collection
    {
        return collect($this->resolveCustomBlocks($context)->getGroupedCustomBlocks())->map(static fn (array $blocks): Collection => collect($blocks));
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function minimalCustomBlockControls(bool | Expression | Closure $condition = true): static
    {
        $this->hasMinimalCustomBlockControls = $condition;

        return $this;
    }

    public function hasMinimalCustomBlockControls(Context $context): bool
    {
        return $this->evaluateBoolean($this->hasMinimalCustomBlockControls, $context, 'minimalCustomBlockControls');
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function customBlocksGrid(bool | Expression | Closure $condition = true): static
    {
        $this->hasCustomBlocksGrid = $condition;

        return $this;
    }

    public function hasCustomBlocksGrid(Context $context): bool
    {
        return $this->evaluateBoolean($this->hasCustomBlocksGrid, $context, 'customBlocksGrid');
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function searchableCustomBlocks(bool | Expression | Closure $condition = true): static
    {
        $this->hasSearchableCustomBlocks = $condition;

        return $this;
    }

    public function hasSearchableCustomBlocks(Context $context): bool
    {
        return $this->evaluateBoolean($this->hasSearchableCustomBlocks, $context, 'searchableCustomBlocks');
    }

    /** @param class-string<RichContentCustomBlock> $block */
    protected function getCustomBlockAction(string $block): Action
    {
        return $block::configureEditorAction(Action::make('customBlock_' . bin2hex($block::getId()))
            ->label($block::getLabel())
            ->modal(Modal::make()->width(Width::Large)->submitActionLabel(static fn (array $arguments): string => Localization::get(
                ($arguments['mode'] ?? null) === 'edit'
                    ? 'filament-forms::components.rich_editor.actions.custom_block.modal.actions.save.label'
                    : 'filament-forms::components.rich_editor.actions.custom_block.modal.actions.insert.label',
            )))
            ->fillFormFromArgument('config')
            ->action(static fn (array $data): object => (object) $data));
    }

    /** @return array{} | array{customBlocks: list<array<string, mixed>>, customBlocksGrid: bool, searchableCustomBlocks: bool, minimalCustomBlockControls: bool} */
    protected function getCustomBlockProps(Context $context): array
    {
        $groups = [];

        foreach ($this->getGroupedCustomBlocks($context) as $label => $group) {
            $blocks = [];

            foreach ($group as $block) {
                $action = $this->getCustomBlockAction($block);
                $modal = $action->getActionFormModal($context);

                if ($modal === false) {
                    continue;
                }

                $icon = $block::getIcon();
                $icon = $icon instanceof BackedEnum ? $icon->value : $icon;

                if ($icon !== null && ! is_string($icon)) {
                    throw new LogicException('An icon must be a string or a string-backed enum.');
                }

                $blocks[] = [
                    'id' => $block::getId(), 'label' => $block::getLabel(), 'icon' => $icon,
                    ...($modal !== null ? ['action' => $action->getKey()] : []),
                    ...($modal !== null && ! $action->hasActionSchema() ? ['confirmationOnly' => true] : []),
                ];
            }

            if ($blocks !== []) {
                $groups[] = ['label' => $label, 'blocks' => $blocks];
            }
        }

        return $groups === [] ? [] : [
            'customBlocks' => $groups,
            'customBlocksGrid' => $this->hasCustomBlocksGrid($context),
            'searchableCustomBlocks' => $this->hasSearchableCustomBlocks($context),
            'minimalCustomBlockControls' => $this->hasMinimalCustomBlockControls($context),
        ];
    }

    /**
     * @param  array<mixed>  $customBlocks
     * @return list<array{key: int, label: string, preview: ?string, shouldApplyProseStylingToPreview: bool}>
     */
    public function getCustomBlockPreviewsForJs(Context $context, array $customBlocks = []): array
    {
        abort_unless(array_is_list($customBlocks) && count($customBlocks) <= 100, 422);
        $registered = $this->resolveCustomBlocks($context)->getCustomBlocks();
        $allowed = [];
        $previews = [];

        foreach ($customBlocks as $item) {
            if (! is_array($item)) {
                continue;
            }

            $id = $item['id'] ?? null;
            $key = $item['key'] ?? null;
            $settings = $item['config'] ?? [];

            if (! is_string($id) || ! isset($registered[$id]) || ! is_int($key) || ! is_array($settings)) {
                continue;
            }

            $block = $registered[$id];

            if (! ($allowed[$id] ??= $this->getCustomBlockAction($block)->getActionFormModal($context) !== false)) {
                continue;
            }

            $config = CustomBlockExtension::configuration($settings);
            $previews[] = [
                'key' => $key,
                'label' => $block::getPreviewLabel($config),
                'preview' => $block::toPreviewHtml($config),
                'shouldApplyProseStylingToPreview' => $block::shouldApplyProseStylingToPreview($config),
            ];
        }

        return $previews;
    }
}
