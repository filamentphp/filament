<?php

namespace Filament\Tables\Columns;

use Filament\Actions\Action;
use Filament\Support\Components\ViewComponent;
use Filament\Support\Concerns\CanAggregateRelatedModels;
use Filament\Support\Concerns\CanGrow;
use Filament\Support\Concerns\CanLazyLoadState;
use Filament\Support\Concerns\CanSpanColumns;
use Filament\Support\Concerns\CanWrapHeader;
use Filament\Support\Concerns\HasAlignment;
use Filament\Support\Concerns\HasCellState;
use Filament\Support\Concerns\HasExtraAttributes;
use Filament\Support\Concerns\HasPlaceholder;
use Filament\Support\Concerns\HasRelatedRecord;
use Filament\Support\Concerns\HasVerticalAlignment;
use Filament\Support\Concerns\HasWidth;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\VerticalAlignment;
use Filament\Support\View\ComponentAttributeBag as FilamentComponentAttributeBag;
use Filament\Tables\Columns\Concerns\HasTooltip;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Livewire\Component;
use LogicException;

use function Filament\Support\generate_href_html;

class Column extends ViewComponent
{
    use CanAggregateRelatedModels;
    use CanGrow;
    use CanLazyLoadState;
    use CanSpanColumns;
    use CanWrapHeader;
    use Concerns\BelongsToGroup;
    use Concerns\BelongsToLayout;
    use Concerns\BelongsToTable;
    use Concerns\CanBeDisabled;
    use Concerns\CanBeHidden;
    use Concerns\CanBeInline;
    use Concerns\CanBeSearchable;
    use Concerns\CanBeSortable;
    use Concerns\CanBeSummarized;
    use Concerns\CanBeToggled;
    use Concerns\CanCallAction;
    use Concerns\CanOpenUrl;
    use Concerns\HasExtraCellAttributes;
    use Concerns\HasExtraHeaderAttributes;
    use Concerns\HasLabel;
    use Concerns\HasName;
    use Concerns\HasRecord;
    use Concerns\HasRowLoop;
    use Concerns\InteractsWithTableQuery;
    use HasAlignment;
    use HasCellState {
        getState as getBaseState;
    }
    use HasExtraAttributes;
    use HasPlaceholder;
    use HasRelatedRecord;
    use HasTooltip;
    use HasVerticalAlignment;
    use HasWidth;

    protected string $evaluationIdentifier = 'column';

    protected string $viewIdentifier = 'column';

    protected ?string $cachedCellAttributesHtml = null;

    final public function __construct(string $name)
    {
        $this->name($name);
    }

    public static function make(?string $name = null): static
    {
        $columnClass = static::class;

        $name ??= static::getDefaultName();

        if (blank($name)) {
            throw new LogicException("Column of class [{$columnClass}] must have a unique name, passed to the [make()] method.");
        }

        $static = app($columnClass, ['name' => $name]);
        $static->configure();

        return $static;
    }

    public static function getDefaultName(): ?string
    {
        return null;
    }

    public function getState(): mixed
    {
        if ((! $this->isRenderingLazyLoadedState) && $this->isStateLazyLoaded()) {
            return null;
        }

        return $this->getBaseState();
    }

    public function toHtml(): string
    {
        if ((! $this->isRenderingLazyLoadedState) && $this->isStateLazyLoaded()) {
            return $this->generateLazyLoadedStatePlaceholderHtml('loadTableColumnStates', [
                'column' => $this->getName(),
                'record' => $this->getRecordKey(),
            ]);
        }

        return parent::toHtml();
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    protected function wrapLazyLoadedStatePlaceholderHtml(string $html): string
    {
        return '<div class="fi-ta-state-placeholder">' . $html . '</div>';
    }

    public function getTable(): Table
    {
        return $this->table ?? $this->getGroup()?->getTable() ?? $this->getLayout()?->getTable() ?? throw new LogicException("The column [{$this->getName()}] is not mounted to a table.");
    }

    public function hasTable(): bool
    {
        return $this->table instanceof Table || ($this->getGroup()?->hasTable() ?? false) || ($this->getLayout()?->hasTable() ?? false);
    }

    /**
     * @return array<mixed>
     */
    protected function resolveDefaultClosureDependencyForEvaluationByName(string $parameterName): array
    {
        return match ($parameterName) {
            'livewire' => [$this->getLivewire()],
            'record' => [$this->getRecord()],
            'rowLoop' => [$this->getRowLoop()],
            'state' => [$this->getState()],
            'table' => [$this->getTable()],
            default => parent::resolveDefaultClosureDependencyForEvaluationByName($parameterName),
        };
    }

    /**
     * @return array<mixed>
     */
    protected function resolveDefaultClosureDependencyForEvaluationByType(string $parameterType): array
    {
        $record = is_a($parameterType, Model::class, allow_string: true) ? $this->getRecord() : null;

        if (! $record) {
            return parent::resolveDefaultClosureDependencyForEvaluationByType($parameterType);
        }

        if (! ($record instanceof Model)) {
            return parent::resolveDefaultClosureDependencyForEvaluationByType($parameterType);
        }

        return match ($parameterType) {
            Model::class, $record::class => [$record],
            default => parent::resolveDefaultClosureDependencyForEvaluationByType($parameterType),
        };
    }

    public function renderInLayout(): ?HtmlString
    {
        if ($this->isHidden()) {
            return null;
        }

        $attributes = (new FilamentComponentAttributeBag)
            ->gridColumn(
                $this->getColumnSpan(),
                $this->getColumnStart(),
            )
            ->class([
                'fi-growable' => $this->canGrow(),
                (filled($hiddenFrom = $this->getHiddenFrom()) ? "{$hiddenFrom}:fi-hidden" : ''),
                (filled($visibleFrom = $this->getVisibleFrom()) ? "{$visibleFrom}:fi-visible" : ''),
            ]);

        $this->inline();

        $action = $this->getTable()->isReadOnly() ? null : $this->getAction();
        $url = $this->getUrl();
        $isClickDisabled = $this->isClickDisabled();

        $wrapperTag = match (true) {
            $url && (! $isClickDisabled) => 'a',
            $action && (! $isClickDisabled) => 'button',
            default => 'div',
        };

        $attributes = $attributes
            ->merge([
                'type' => ($wrapperTag === 'button') ? 'button' : null,
                'wire:click.prevent.stop' => $wireClickAction = match (true) {
                    ($wrapperTag !== 'button') => null,
                    $action instanceof Action => "mountAction('{$action->getName()}', {}, " . Js::from(['table' => true, 'recordKey' => $this->getRecordKey()]) . ')',
                    filled($action) => "callTableColumnAction('{$this->getName()}', " . Js::from($this->getRecordKey()) . ')',
                    default => null,
                },
                'wire:loading.attr' => ($wrapperTag === 'button') ? 'disabled' : null,
                'wire:target' => $wireClickAction,
            ])
            ->class([
                'fi-ta-col',
                ((($alignment = $this->getAlignment()) instanceof Alignment) ? "fi-align-{$alignment->value}" : (is_string($alignment) ? $alignment : '')),
                'fi-ta-col-has-column-url' => ($wrapperTag === 'a') && filled($url),
            ]);

        ob_start(); ?>

        <<?= $wrapperTag ?>
            <?php if ($wrapperTag === 'a') {
                echo generate_href_html($url, $this->shouldOpenUrlInNewTab())->toHtml();
            } ?>
            <?= $attributes->toHtml() ?>
        >
            <?= $this->toHtml() ?>
        </<?= $wrapperTag ?>>

        <?php return new HtmlString(ob_get_clean());
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    public function renderInTableCell(?string $recordAction = null, ?string $recordUrl = null, bool $shouldOpenRecordUrlInNewTab = false, bool $isPartiallyRenderable = false, ?bool $isReordering = null, ?bool $isStackedOnMobile = null): HtmlString
    {
        $table = $this->getTable();
        $livewire = $this->getLivewire();
        $recordKey = $this->getRecordKey();
        $record = $this->getRecord();
        $previousStateCacheKey = $this->cachedStateCacheKey;

        // Reuse the renderer's identity only within this cell, preserving uncached state for unsaved models.
        $this->cachedStateCacheKey = (($record instanceof Model) && blank($record->getKey()) && (! $table->hasPivotRecordKeys()))
            ? null
            : $recordKey;

        try {

            $action = $table->isReadOnly() ? null : $this->getAction();
            $url = $this->getUrl();
            $hasStateBasedUrls = $this->hasStateBasedUrls();
            $isClickDisabled = $this->isClickDisabled() || ($isReordering ?? $table->isReordering());
            $isStackedOnMobile ??= $table->isStackedOnMobile();

            $wrapperTag = match (true) {
                ($url || ($recordUrl && $action === null)) && (! $hasStateBasedUrls) && (! $isClickDisabled) => 'a',
                ($action || $recordAction) && (! $hasStateBasedUrls) && (! $isClickDisabled) => 'button',
                default => 'div',
            };

            $wireClickAction = null;

            if ($wrapperTag === 'button') {
                if ($action instanceof Action) {
                    $wireClickAction = "mountAction('{$action->getName()}', {}, " . Js::from(['table' => true, 'recordKey' => $recordKey]) . ')';
                } elseif ($action instanceof \Closure) {
                    $wireClickAction = "callTableColumnAction('{$this->getName()}', " . Js::from($recordKey) . ')';
                } elseif ($table->getAction($recordAction) instanceof Action) {
                    $wireClickAction = "mountAction('{$recordAction}', {}, " . Js::from(['table' => true, 'recordKey' => $recordKey]) . ')';
                } else {
                    $wireClickAction = "{$recordAction}(" . Js::from($recordKey) . ')';
                }
            }

            ob_start(); ?>

        <td
            wire:key="<?= ($livewire instanceof Component) ? e($livewire->getId()) : '' ?>.table.record.<?= e($recordKey) ?>.column.<?= e($this->getName()) ?>"
            <?php if ($isPartiallyRenderable) { ?>
                wire:partial="<?= e($this->getTableCellPartialName()) ?>"
            <?php } ?>
            <?= $this->getCachedCellAttributesHtml() ?>
        >
            <?= $isStackedOnMobile ? '<div class="fi-ta-cell-label">' . e($this->getLabel()) . '</div><div class="fi-ta-cell-content">' : '' ?>
            <<?= $wrapperTag ?>
                <?php if ($wrapperTag === 'a') { ?>
                    <?= generate_href_html($url ?: $recordUrl, $url ? $this->shouldOpenUrlInNewTab() : $shouldOpenRecordUrlInNewTab, hasNestedClickEventHandler: true)->toHtml() ?>
                    <?php if (blank($url) && filled($recordUrl)) { ?>
                        <?= $table->getExtraRecordLinkAttributeBag($this->getRecord())->toHtml() ?>
                    <?php } ?>
                <?php } elseif ($wrapperTag === 'button') { ?>
                    type="button"
                    wire:click.prevent.stop="<?= e($wireClickAction) ?>"
                    wire:loading.attr="disabled"
                    wire:target="<?= e($wireClickAction) ?>"
                <?php } ?>
                class="<?= (($wrapperTag === 'a') && filled($url)) ? 'fi-ta-col fi-ta-col-has-column-url' : 'fi-ta-col' ?>"
            >
                <?= $this->toHtml() ?>
            </<?= $wrapperTag ?>>
            <?= $isStackedOnMobile ? '</div>' : '' ?>
        </td>

        <?php return new HtmlString(ob_get_clean());
        } finally {
            $this->cachedStateCacheKey = (($this->getRecord() === $record) && ($this->getRecordKey() === $recordKey))
                ? $previousStateCacheKey
                : null;
        }
    }

    public function getTableCellPartialName(): string
    {
        // Encode each segment, including the `.` delimiter, so distinct record keys and column names never share
        // a name, and the name is safe in the `wire:partial` attribute selector used to find the cell in the DOM.
        $encodeSegment = static fn (string $segment): string => str_replace('.', '%2E', rawurlencode($segment));

        return 'table.record.' . $encodeSegment((string) $this->getRecordKey()) . '.column.' . $encodeSegment($this->getName());
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    public function getCellAttributesHtml(): string
    {
        $columnAlignment = $this->getAlignment();
        $columnVerticalAlignment = $this->getVerticalAlignment();

        return $this->getExtraCellAttributeBag()->class([
            'fi-ta-cell',
            'fi-ta-cell-' . str($this->getName())->camel()->kebab(),
            (($columnAlignment instanceof Alignment) ? "fi-align-{$columnAlignment->value}" : (is_string($columnAlignment) ? $columnAlignment : '')),
            (($columnVerticalAlignment instanceof VerticalAlignment) ? "fi-vertical-align-{$columnVerticalAlignment->value}" : (is_string($columnVerticalAlignment) ? $columnVerticalAlignment : '')),
            (filled($columnHiddenFrom = $this->getHiddenFrom()) ? "{$columnHiddenFrom}:fi-hidden" : ''),
            (filled($columnVisibleFrom = $this->getVisibleFrom()) ? "{$columnVisibleFrom}:fi-visible" : ''),
        ])->toHtml();
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    public function getCachedCellAttributesHtml(): string
    {
        if ($this->cachedCellAttributesHtml !== null) {
            return $this->cachedCellAttributesHtml;
        }

        if (
            $this->hasDynamicExtraCellAttributes()
            || $this->hasDynamicAlignment()
            || $this->hasDynamicVerticalAlignment()
            || $this->hasDynamicHiddenFrom()
            || $this->hasDynamicVisibleFrom()
        ) {
            return $this->getCellAttributesHtml();
        }

        return $this->cachedCellAttributesHtml = $this->getCellAttributesHtml();
    }

    /**
     * @deprecated Use `getCachedCellAttributesHtml()` instead.
     *
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    public function getCachedCellAttributeHtml(): string
    {
        return $this->getCachedCellAttributesHtml();
    }

    /**
     * @return array<string, mixed>
     */
    public function getExtraViewData(): array
    {
        return [
            'record' => $this->getRecord(),
        ];
    }
}
