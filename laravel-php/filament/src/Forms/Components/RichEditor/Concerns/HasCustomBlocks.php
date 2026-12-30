<?php

namespace Filament\Forms\Components\RichEditor\Concerns;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Concerns\EncodesActionData;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\RichEditor\RichContentCustomBlock;
use Filament\Forms\Components\RichEditor\TipTapExtensions\CustomBlockExtension;
use Filament\Localization;
use Filament\Schemas\Components\Modal;
use Filament\Width;
use Generator;
use Illuminate\Support\Collection;
use LogicException;

/** @phpstan-type Blocks array<array-key, class-string<RichContentCustomBlock> | array<mixed> | Closure> */
trait HasCustomBlocks
{
    use EncodesActionData;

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

    protected function getCustomBlockRule(Context $context): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($context): void {
            if (! $context->canResolveInitialValue() || (is_string($value) && ! str_contains($value, 'data-type="customBlock"'))) {
                return;
            }

            $document = $value;

            if (! is_array($document)) {
                $content = $this->getRichContent($context);
                $raw = $context->getRaw($this->getName());
                $document = $content->getRenderer(is_array($raw) || is_string($raw) ? $raw : null)->toStorageArray();
            }

            $allowed = [];

            foreach ($this->customBlockSettings($document) as $id => $config) {
                $content ??= $this->getRichContent($context);
                $registered ??= $content->getCustomBlocks();

                if ($allowed[$id] ??= isset($registered[$id]) && $this->getCustomBlockAction($registered[$id])->getActionFormModal($context) !== false) {
                    continue;
                }

                // Count copies, not positions, so an unavailable block can move without being duplicated.
                if (! isset($remaining)) {
                    $remaining = [];
                    $initial = $context->getInitialValue();
                    $original = $content->getRenderer(is_array($initial) || is_string($initial) ? $initial : null)->toStorageArray();

                    foreach ($this->customBlockSettings($original) as $originalId => $settings) {
                        $remaining[$originalId][$settings] = ($remaining[$originalId][$settings] ?? 0) + 1;
                    }
                }

                if (empty($remaining[$id][$config])) {
                    $fail($this->getValidationMessages($context)['custom_block'] ?? Localization::get('filament-forms::validation.rich_editor.custom_block'));

                    return;
                }

                $remaining[$id][$config]--;
            }
        };
    }

    /**
     * @param  array<mixed>  $node
     * @return Generator<string, string>
     */
    private function customBlockSettings(array $node): Generator
    {
        if (($node['type'] ?? null) === 'customBlock' && is_array($node['attrs'] ?? null) && is_string($node['attrs']['id'] ?? null)) {
            // The browser serializes `2.0` as `2`. Keep integer IDs exact and preserve list order.
            $config = CustomBlockExtension::configuration($node['attrs']['config'] ?? null);
            yield $node['attrs']['id'] => json_encode($this->canonical($config), JSON_THROW_ON_ERROR);
        }

        if (! is_array($node['content'] ?? null)) {
            return;
        }

        foreach ($node['content'] as $child) {
            if (is_array($child)) {
                yield from $this->customBlockSettings($child);
            }
        }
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
