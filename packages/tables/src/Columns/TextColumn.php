<?php

namespace Filament\Tables\Columns;

use Closure;
use Filament\Forms\Components\RichEditor\RichContentAttribute;
use Filament\Support\Components\Contracts\HasEmbeddedView;
use Filament\Support\Concerns\CanBeCopied;
use Filament\Support\Concerns\CanWrap;
use Filament\Support\Concerns\HasFontFamily;
use Filament\Support\Concerns\HasLineClamp;
use Filament\Support\Concerns\HasWeight;
use Filament\Support\Contracts\HasIcon as HasIconInterface;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Enums\IconSize;
use Filament\Support\Enums\TextSize;
use Filament\Support\Facades\FilamentColor;
use Filament\Support\View\ComponentAttributeBag as FilamentComponentAttributeBag;
use Filament\Support\View\Components\BadgeComponent;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Filament\Tables\View\Components\Columns\TextColumnComponent\ItemComponent;
use Filament\Tables\View\Components\Columns\TextColumnComponent\ItemComponent\IconComponent;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Js;
use Illuminate\View\ComponentAttributeBag;
use stdClass;

use function Filament\Support\generate_href_html;
use function Filament\Support\generate_icon_html;

class TextColumn extends Column implements HasEmbeddedView
{
    use CanBeCopied;
    use CanWrap;
    use Concerns\CanFormatState;
    use Concerns\HasColor;
    use Concerns\HasDescription;
    use Concerns\HasIcon;
    use Concerns\HasIconColor;
    use HasFontFamily;
    use HasLineClamp;
    use HasWeight;

    protected bool | Closure $isBadge = false;

    protected bool | Closure $isBulleted = false;

    protected bool | Closure $isListWithLineBreaks = false;

    protected int | Closure | null $listLimit = null;

    protected TextSize | string | Closure | null $size = null;

    protected bool | Closure $isLimitedListExpandable = false;

    public function badge(bool | Closure $condition = true): static
    {
        $this->isBadge = $condition;

        return $this;
    }

    public function bulleted(bool | Closure $condition = true): static
    {
        $this->isBulleted = $condition;

        return $this;
    }

    public function listWithLineBreaks(bool | Closure $condition = true): static
    {
        $this->isListWithLineBreaks = $condition;

        return $this;
    }

    public function limitList(int | Closure | null $limit = 3): static
    {
        $this->listLimit = $limit;

        return $this;
    }

    public function rowIndex(bool $isFromZero = false): static
    {
        $this->state(static function (HasTable $livewire, stdClass $rowLoop, Table $table) use ($isFromZero): string {
            // In a columns layout, `$rowLoop` is the loop of the layout components, and its parent is the loop of the rows.
            if ($table->hasColumnsLayout() && ! $table->getContent()) {
                $rowLoop = $rowLoop->parent ?? $rowLoop;
            }

            $rowIndex = $rowLoop->{$isFromZero ? 'index' : 'iteration'};

            $recordsPerPage = $livewire->getTableRecordsPerPage();

            if (! is_numeric($recordsPerPage)) {
                return (string) $rowIndex;
            }

            return (string) ($rowIndex + ($recordsPerPage * ($livewire->getTablePage() - 1)));
        });

        return $this;
    }

    public function size(TextSize | string | Closure | null $size): static
    {
        $this->size = $size;

        return $this;
    }

    public function getSize(mixed $state, ?Model $relatedRecord = null): TextSize | string
    {
        $size = $this->evaluate($this->size, [
            'state' => $state,
            'relatedRecord' => $relatedRecord,
        ]);

        if (blank($size)) {
            return TextSize::Small;
        }

        if (is_string($size)) {
            $size = TextSize::tryFrom($size) ?? $size;
        }

        if ($size === 'base') {
            return TextSize::Medium;
        }

        return $size;
    }

    public function isBadge(): bool
    {
        return (bool) $this->evaluate($this->isBadge);
    }

    public function isBulleted(): bool
    {
        return (bool) $this->evaluate($this->isBulleted);
    }

    public function isListWithLineBreaks(): bool
    {
        return $this->evaluate($this->isListWithLineBreaks) || $this->isBulleted();
    }

    public function getListLimit(): ?int
    {
        return $this->evaluate($this->listLimit);
    }

    public function expandableLimitedList(bool | Closure $condition = true): static
    {
        $this->isLimitedListExpandable = $condition;

        return $this;
    }

    public function isLimitedListExpandable(): bool
    {
        return (bool) $this->evaluate($this->isLimitedListExpandable);
    }

    public function hasBulleted(): bool
    {
        return $this->isBulleted !== false;
    }

    public function hasListWithLineBreaks(): bool
    {
        return $this->isListWithLineBreaks !== false;
    }

    public function hasSize(): bool
    {
        return $this->size !== null;
    }

    /**
     * When adding a new property that affects the rendered cell HTML, add
     * a `has*()` predicate to the trait that owns the property and reference
     * it here.
     */
    protected function canRenderOptimized(mixed $state): bool
    {
        if (
            is_array($state) ||
            $state instanceof Collection ||
            $state instanceof Htmlable ||
            $state instanceof HasIconInterface
        ) {
            return false;
        }

        if (blank($state)) {
            return false;
        }

        return ! $this->hasBulleted()
            && ! $this->hasListWithLineBreaks()
            && ! $this->hasIcon()
            && ! $this->hasTooltip()
            && ! $this->hasCopyable()
            && ! $this->hasWeight()
            && ! $this->hasFontFamily()
            && ! $this->hasLineClamp()
            && ! $this->hasSize()
            && ! $this->hasDescription()
            && ! $this->hasWrap()
            && ! $this->hasExtraAttributes();
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    protected function toOptimizedHtml(mixed $state, ?Model $relatedRecord = null): string
    {
        $formattedState = e($this->formatState($state, $relatedRecord));
        $url = $this->getUrl($state, $relatedRecord);

        if (filled($url)) {
            $formattedState = '<a ' . generate_href_html($url, $this->shouldOpenUrlInNewTab())->toHtml() . '>' . $formattedState . '</a>';
        }

        $isBadge = $this->isBadge();
        $color = $this->getColor($state, $relatedRecord);

        if ($isBadge) {
            $badgeColor = filled($color) ? $color : 'primary';

            if (is_array($badgeColor)) {
                $badgeStyle = implode('; ', FilamentColor::getComponentCustomStyles(BadgeComponent::class, $badgeColor));
                $formattedState = '<span class="fi-badge fi-size-sm fi-color" style="' . $badgeStyle . '">' . $formattedState . '</span>';
            } else {
                $badgeColorClasses = implode(' ', FilamentColor::getComponentClasses(BadgeComponent::class, $badgeColor));
                $formattedState = '<span class="fi-badge fi-size-sm ' . $badgeColorClasses . '">' . $formattedState . '</span>';
            }
        }

        $classString = $isBadge
            ? 'fi-ta-text fi-ta-text-item fi-ta-text-has-badges'
            : 'fi-ta-text fi-ta-text-item fi-size-sm';

        $styleString = '';

        if ((! $isBadge) && filled($color)) {
            if (is_array($color)) {
                $classString .= ' fi-color';
                $styleString = ' style="' . implode('; ', FilamentColor::getComponentCustomStyles(ItemComponent::class, $color)) . '"';
            } else {
                $classString .= ' ' . implode(' ', FilamentColor::getComponentClasses(ItemComponent::class, $color));
            }
        }

        if ($this->isInline()) {
            $classString .= ' fi-inline';
        }

        if ($this->isNumeric() || $this->isMoney()) {
            $classString .= ' fi-numeric';
        }

        $alignment = $this->getAlignment();

        if ($alignment instanceof Alignment) {
            $classString .= " fi-align-{$alignment->value}";
        } elseif (is_string($alignment) && $alignment !== '') {
            $classString .= ' ' . e($alignment);
        }

        return '<div class="' . $classString . '"' . $styleString . '>' . $formattedState . '</div>';
    }

    public function toEmbeddedHtml(): string
    {
        $state = $this->getState();

        if ($this->canRenderOptimized($state)) {
            return $this->toOptimizedHtml($state, Arr::first($this->getRelatedRecords()));
        }

        $isBadge = $this->isBadge();
        $isListWithLineBreaks = $this->isListWithLineBreaks();
        $isLimitedListExpandable = $this->isLimitedListExpandable();

        if ($state instanceof Collection) {
            $state = $state->all();
        }

        $attributes = $this->getExtraAttributeBag()
            ->class([
                'fi-ta-text',
                'fi-inline' => $this->isInline(),
                'fi-numeric' => $this->isNumeric() || $this->isMoney(),
            ]);

        $alignment = $this->getAlignment();

        $attributes = $attributes
            ->class([
                ($alignment instanceof Alignment) ? "fi-align-{$alignment->value}" : (is_string($alignment) ? $alignment : ''),
            ]);

        $isEmpty = match (true) {
            $state instanceof RichContentAttribute => $state->isEmpty(),
            is_array($state) => collect($state)->every(static fn (mixed $stateItem): bool => ($stateItem instanceof RichContentAttribute) && $stateItem->isEmpty()),
            default => blank($state instanceof Htmlable ? $state->toHtml() : $state),
        };

        if ($isEmpty) {
            $attributes = $attributes
                ->merge([
                    'x-tooltip' => filled($tooltip = $this->getEmptyTooltip())
                        ? '{
                            content: ' . Js::from($tooltip) . ',
                            theme: $store.theme,
                            allowHTML: ' . Js::from($tooltip instanceof Htmlable) . ',
                        }'
                        : null,
                ], escape: false);

            $placeholder = $this->getPlaceholder();

            ob_start(); ?>

            <div <?= $attributes->toHtml() ?>>
                <?php if (filled($placeholder)) { ?>
                    <p class="fi-ta-placeholder">
                        <?= e($placeholder) ?>
                    </p>
                <?php } ?>
            </div>

            <?php return ob_get_clean();
        }

        $shouldOpenUrlInNewTab = $this->shouldOpenUrlInNewTab();

        $formatState = function (mixed $stateItem, ?Model $relatedRecord, mixed $formattedState = null) use ($shouldOpenUrlInNewTab): string {
            $url = $this->getUrl($stateItem, $relatedRecord);

            $item = '';

            if (filled($url)) {
                $item .= '<a ' . generate_href_html($url, $shouldOpenUrlInNewTab)->toHtml() . '>';
            }

            $item .= e($formattedState ?? $this->formatState($stateItem, $relatedRecord));

            if (filled($url)) {
                $item .= '</a>';
            }

            return $item;
        };

        /** @var array<mixed> $state */
        $state = Arr::wrap($state);
        $relatedRecords = $this->getRelatedRecordsForState($state);

        $stateCount = count($state);

        $listLimit = $this->getListLimit() ?? $stateCount;
        $stateOverListLimitCount = 0;

        if ($listLimit && ($stateCount > $listLimit)) {
            $stateOverListLimitCount = $stateCount - $listLimit;

            if (
                (! $isListWithLineBreaks) ||
                (! $isLimitedListExpandable)
            ) {
                $state = array_slice($state, 0, $listLimit);
                $relatedRecords = array_slice($relatedRecords, 0, $listLimit);
            }
        }

        $isCollapsedList = false;

        if (($stateCount > 1) && (! $isListWithLineBreaks) && (! $isBadge)) {
            $state = [
                implode(
                    ', ',
                    array_map(
                        fn (mixed $stateItem, ?Model $relatedRecord): string => $formatState($stateItem, $relatedRecord),
                        $state,
                        $relatedRecords,
                    ),
                ),
            ];
            $relatedRecords = [null];

            $stateCount = 1;
            $formatState = fn (mixed $stateItem, ?Model $relatedRecord, mixed $formattedState = null): string => $stateItem;
            $isCollapsedList = true;
        }

        $lineClamp = $this->getLineClamp();

        $attributes = $attributes
            ->class([
                'fi-ta-text-has-badges' => $isBadge,
                'fi-ta-text-has-line-clamp' => $lineClamp && (! $isBadge),
                'fi-wrapped' => $this->canWrap(),
            ]);

        $iconPosition = $this->getIconPosition();
        $isBulleted = $this->isBulleted();

        $getStateItemData = function (mixed $stateItem, ?Model $relatedRecord) use ($formatState, $iconPosition, $isBadge, $isCollapsedList, $lineClamp): array {
            $formattedState = $isCollapsedList ? $stateItem : $this->formatState($stateItem, $relatedRecord);
            $color = $this->getColor($stateItem, $relatedRecord) ?? ($isBadge ? 'primary' : null);
            $iconColor = $this->getIconColor($stateItem, $relatedRecord);

            $size = $this->getSize($stateItem, $relatedRecord);

            $iconHtml = generate_icon_html($this->getIcon($stateItem, $relatedRecord), attributes: (new FilamentComponentAttributeBag)
                ->merge(['aria-hidden' => 'true'], escape: false)
                ->color(IconComponent::class, $iconColor), size: match ($size) {
                    TextSize::Medium => IconSize::Medium,
                    TextSize::Large => IconSize::Large,
                    default => IconSize::Small,
                })?->toHtml();

            $isCopyable = $this->isCopyable($stateItem, $relatedRecord);

            if ($isCopyable) {
                $copyableState = $this->getCopyableState($stateItem, $relatedRecord) ?? $formattedState;

                // JSON cannot encode `INF` or `NAN`, so they are copied as text.
                if (is_float($copyableState) && (! is_finite($copyableState))) {
                    $copyableState = (string) $copyableState;
                }

                $copyableStateJs = Js::from($copyableState);
                $copyMessageJs = Js::from($this->getCopyMessage($stateItem, $relatedRecord));
                $copyMessageDurationJs = Js::from($this->getCopyMessageDuration($stateItem, $relatedRecord));
                $copyLabelJs = Js::from(__('filament::components/copyable.label', [
                    'label' => ($formattedState instanceof Htmlable)
                        ? html_entity_decode(strip_tags($formattedState->toHtml()), ENT_QUOTES | ENT_HTML5)
                        : ($isCollapsedList ? html_entity_decode(strip_tags($formattedState), ENT_QUOTES | ENT_HTML5) : $formattedState),
                ]));
                $copyFailureMessageJs = Js::from(__('filament::components/copyable.messages.failed'));
            }

            $tooltip = $this->getTooltip($stateItem, $relatedRecord);

            return [
                'attributes' => (new FilamentComponentAttributeBag)
                    ->class([
                        'fi-ta-text-item',
                        (($fontFamily = $this->getFontFamily($stateItem, $relatedRecord)) instanceof FontFamily) ? "fi-font-{$fontFamily->value}" : (is_string($fontFamily) ? $fontFamily : ''),
                    ])
                    ->when(
                        ! $isBadge,
                        fn (ComponentAttributeBag $attributes) => $attributes
                            ->class([
                                ($size instanceof TextSize) ? "fi-size-{$size->value}" : $size,
                                (($weight = $this->getWeight($stateItem, $relatedRecord)) instanceof FontWeight) ? "fi-font-{$weight->value}" : (is_string($weight) ? $weight : ''),
                            ])
                            ->when($lineClamp, fn (ComponentAttributeBag $attributes) => $attributes->style([
                                "--line-clamp: {$lineClamp}",
                            ]))
                            ->color(ItemComponent::class, $color),
                    ),
                'contentAttributes' => ($isBadge || $isCopyable || filled($tooltip))
                    ? (new FilamentComponentAttributeBag)
                        ->merge([
                            'x-data' => $isCopyable ? 'filamentCopyable' : null,
                            'x-bind' => $isCopyable ? 'bindings' : null,
                            'x-bind:aria-label' => $isCopyable ? "isStandalone ? {$copyLabelJs} : null" : null,
                            'x-on:click.prevent.stop' => $isCopyable
                                ? <<<JS
                                if (isStandalone) {
                                    copy({$copyableStateJs}, {$copyMessageJs}, {$copyMessageDurationJs}, {$copyFailureMessageJs})
                                } else {
                                    window.navigator.clipboard.writeText({$copyableStateJs})
                                    \$tooltip({$copyMessageJs}, {
                                        theme: \$store.theme,
                                        timeout: {$copyMessageDurationJs},
                                    })
                                }
                                JS
                                : null,
                            'x-tooltip' => filled($tooltip)
                                ? '{
                                content: ' . Js::from($tooltip) . ',
                                theme: $store.theme,
                                allowHTML: ' . Js::from($tooltip instanceof Htmlable) . ',
                            }'
                                : null,
                        ], escape: false)
                        ->class([
                            'fi-copyable' => $isCopyable,
                        ])
                        ->when(
                            $isBadge,
                            fn (ComponentAttributeBag $attributes) => $attributes
                                ->class([
                                    'fi-badge' => $isBadge,
                                    ($size instanceof TextSize) ? "fi-size-{$size->value}" : $size,
                                ])
                                ->color(BadgeComponent::class, $color ?? 'primary'),
                        )
                    : null,
                'iconAfterHtml' => ($iconPosition === IconPosition::After) ? $iconHtml : '',
                'iconBeforeHtml' => ($iconPosition === IconPosition::Before) ? $iconHtml : '',
                'html' => $formatState($stateItem, $relatedRecord, $formattedState),
            ];
        };

        $descriptionAbove = $this->getDescriptionAbove();
        $descriptionBelow = $this->getDescriptionBelow();
        $hasDescriptions = filled($descriptionAbove) || filled($descriptionBelow);

        if (
            ($stateCount === 1) &&
            (! $isBulleted) &&
            (! $hasDescriptions) &&
            (! $lineClamp)
        ) {
            $stateItem = Arr::first($state);
            $relatedRecord = Arr::first($relatedRecords);
            [
                'attributes' => $stateItemAttributes,
                'contentAttributes' => $stateItemContentAttributes,
                'html' => $stateItemHtml,
                'iconAfterHtml' => $stateItemIconAfterHtml,
                'iconBeforeHtml' => $stateItemIconBeforeHtml,
            ] = $getStateItemData($stateItem, $relatedRecord);

            ob_start(); ?>

            <div <?= $attributes
                ->merge($stateItemAttributes->getAttributes(), escape: false)
                ->toHtml() ?>>
                <?php if ($stateItemContentAttributes instanceof FilamentComponentAttributeBag) { ?>
                    <span <?= $stateItemContentAttributes->toHtml() ?>>
                <?php } ?>

                <?= $stateItemIconBeforeHtml ?>
                <?= $stateItemHtml ?>
                <?= $stateItemIconAfterHtml ?>

                <?php if ($stateItemContentAttributes instanceof FilamentComponentAttributeBag) { ?>
                    </span>
                <?php } ?>
            </div>

            <?php return ob_get_clean();
        }

        $attributes = $attributes
            ->class([
                'fi-bulleted' => $isBulleted,
                'fi-ta-text-has-line-breaks' => $isListWithLineBreaks,
            ]);

        if ($hasDescriptions || $stateOverListLimitCount) {
            $attributes = $attributes
                ->merge([
                    'x-data' => ($stateOverListLimitCount && $isLimitedListExpandable)
                        ? '{ isLimited: true }'
                        : null,
                ], escape: false)
                ->class([
                    'fi-ta-text-has-descriptions' => $hasDescriptions,
                    'fi-ta-text-list-limited' => $stateOverListLimitCount,
                ]);

            ob_start(); ?>

            <div <?= $attributes->toHtml() ?>>
                <?php if (filled($descriptionAbove)) { ?>
                    <p class="fi-ta-text-description">
                        <?= e($descriptionAbove) ?>
                    </p>
                <?php } ?>

                <?php if (($stateCount === 1) && (! $isBulleted)) { ?>
                    <?php
                        $stateItem = Arr::first($state);
                    $relatedRecord = Arr::first($relatedRecords);
                    [
                        'attributes' => $stateItemAttributes,
                        'contentAttributes' => $stateItemContentAttributes,
                        'html' => $stateItemHtml,
                        'iconAfterHtml' => $stateItemIconAfterHtml,
                        'iconBeforeHtml' => $stateItemIconBeforeHtml,
                    ] = $getStateItemData($stateItem, $relatedRecord);
                    ?>

                    <p <?= $stateItemAttributes->toHtml() ?>>
                        <?php if ($stateItemContentAttributes instanceof FilamentComponentAttributeBag) { ?>
                            <span <?= $stateItemContentAttributes->toHtml() ?>>
                        <?php } ?>

                        <?= $stateItemIconBeforeHtml ?>
                        <?= $stateItemHtml ?>
                        <?= $stateItemIconAfterHtml ?>

                        <?php if ($stateItemContentAttributes instanceof FilamentComponentAttributeBag) { ?>
                            </span>
                        <?php } ?>
                    </p>
                <?php } else { ?>
                    <ul>
                        <?php $stateIteration = 1; ?>

                        <?php foreach ($state as $stateItemIndex => $stateItem) { ?>
                            <?php [
                                'attributes' => $stateItemAttributes,
                                'contentAttributes' => $stateItemContentAttributes,
                                'html' => $stateItemHtml,
                                'iconAfterHtml' => $stateItemIconAfterHtml,
                                'iconBeforeHtml' => $stateItemIconBeforeHtml,
                            ] = $getStateItemData($stateItem, $relatedRecords[$stateItemIndex] ?? null); ?>

                            <li
                                <?php if ($stateIteration > $listLimit) { ?>
                                    x-show="! isLimited"
                                    x-cloak
                                    x-transition
                                <?php } ?>
                                <?= $stateItemAttributes->toHtml() ?>
                            >
                                <?php if ($stateItemContentAttributes instanceof FilamentComponentAttributeBag) { ?>
                                    <span <?= $stateItemContentAttributes->toHtml() ?>>
                                <?php } ?>

                                <?= $stateItemIconBeforeHtml ?>
                                <?= $stateItemHtml ?>
                                <?= $stateItemIconAfterHtml ?>

                                <?php if ($stateItemContentAttributes instanceof FilamentComponentAttributeBag) { ?>
                                    </span>
                                <?php } ?>
                            </li>

                            <?php $stateIteration++ ?>
                        <?php } ?>
                    </ul>
                <?php } ?>

                <?php if ($stateOverListLimitCount) { ?>
                    <div class="fi-ta-text-list-limited-message">
                        <?php
                            // These stay `<div role="button">` — not a real `<button>`, and deliberately without
                            // `tabindex`. When the column has a record URL or action, the table wraps the whole cell
                            // content in an `<a>` / `<button>` (see the record-content wrapper in the tables view), and
                            // a `<button>` — or any element with `tabindex` — is interactive content that is invalid
                            // nested inside a link/button. `role="button"` + `aria-expanded` expose the control's
                            // purpose and state to assistive tech without introducing that invalid nesting.
                    ?>
                        <?php if ($isLimitedListExpandable) { ?>
                            <div
                                role="button"
                                x-bind:aria-expanded="(! isLimited).toString()"
                                x-on:click.prevent.stop="isLimited = false"
                                x-show="isLimited"
                                class="fi-link fi-size-xs"
                            >
                                <?= trans_choice('filament-tables::table.columns.text.actions.expand_list', $stateOverListLimitCount) ?>
                            </div>

                            <div
                                role="button"
                                x-bind:aria-expanded="(! isLimited).toString()"
                                x-on:click.prevent.stop="isLimited = true"
                                x-cloak
                                x-show="! isLimited"
                                class="fi-link fi-size-xs"
                            >
                                <?= trans_choice('filament-tables::table.columns.text.actions.collapse_list', $stateOverListLimitCount) ?>
                            </div>
                        <?php } else { ?>
                            <?= trans_choice('filament-tables::table.columns.text.more_list_items', $stateOverListLimitCount) ?>
                        <?php } ?>
                    </div>
                <?php } ?>

                <?php if (filled($descriptionBelow)) { ?>
                    <p class="fi-ta-text-description">
                        <?= e($descriptionBelow) ?>
                    </p>
                <?php } ?>
            </div>

            <?php return ob_get_clean();
        }

        ob_start(); ?>

        <ul <?= $attributes->toHtml() ?>>
            <?php foreach ($state as $stateItemIndex => $stateItem) { ?>
                <?php [
                    'attributes' => $stateItemAttributes,
                    'contentAttributes' => $stateItemContentAttributes,
                    'html' => $stateItemHtml,
                    'iconAfterHtml' => $stateItemIconAfterHtml,
                    'iconBeforeHtml' => $stateItemIconBeforeHtml,
                ] = $getStateItemData($stateItem, $relatedRecords[$stateItemIndex] ?? null); ?>

                <li <?= $stateItemAttributes->toHtml() ?>>
                    <?php if ($stateItemContentAttributes instanceof FilamentComponentAttributeBag) { ?>
                        <span <?= $stateItemContentAttributes->toHtml() ?>>
                    <?php } ?>

                    <?= $stateItemIconBeforeHtml ?>
                    <?= $stateItemHtml ?>
                    <?= $stateItemIconAfterHtml ?>

                    <?php if ($stateItemContentAttributes instanceof FilamentComponentAttributeBag) { ?>
                        </span>
                    <?php } ?>
                </li>
            <?php } ?>
        </ul>

        <?php return ob_get_clean();
    }
}
