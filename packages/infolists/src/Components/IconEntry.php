<?php

namespace Filament\Infolists\Components;

use BackedEnum;
use Closure;
use Filament\Infolists\View\Components\IconEntryComponent\IconComponent;
use Filament\Infolists\View\InfolistsIconAlias;
use Filament\Support\Components\Contracts\HasEmbeddedView;
use Filament\Support\Concerns\CanWrap;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\IconSize;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Filament\Support\View\ComponentAttributeBag as FilamentComponentAttributeBag;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Js;
use Stringable;

use function Filament\Support\generate_href_html;
use function Filament\Support\generate_icon_html;

class IconEntry extends Entry implements HasEmbeddedView
{
    use CanWrap;
    use Concerns\HasColor {
        getColor as getBaseColor;
    }
    use Concerns\HasIcon {
        getIcon as getBaseIcon;
    }

    protected bool | Closure | null $isBoolean = null;

    /**
     * @var string | array<string> | Closure | null
     */
    protected string | array | Closure | null $falseColor = null;

    protected string | BackedEnum | Htmlable | Closure | false | null $falseIcon = null;

    /**
     * @var string | array<string> | Closure | null
     */
    protected string | array | Closure | null $trueColor = null;

    protected string | BackedEnum | Htmlable | Closure | false | null $trueIcon = null;

    protected IconSize | string | Closure | null $size = null;

    protected bool | Closure $isListWithLineBreaks = false;

    public function boolean(bool | Closure $condition = true): static
    {
        $this->isBoolean = $condition;

        return $this;
    }

    /**
     * @param  string | array<int | string, string | int> | Closure | null  $color
     */
    public function false(string | BackedEnum | Htmlable | Closure | false | null $icon = null, string | array | Closure | null $color = null): static
    {
        $this->falseIcon($icon);
        $this->falseColor($color);

        return $this;
    }

    /**
     * @param  string | array<string> | Closure | null  $color
     */
    public function falseColor(string | array | Closure | null $color): static
    {
        $this->boolean();
        $this->falseColor = $color;

        return $this;
    }

    public function falseIcon(string | BackedEnum | Htmlable | Closure | false | null $icon): static
    {
        $this->boolean();
        $this->falseIcon = $icon;

        return $this;
    }

    /**
     * @param  string | array<int | string, string | int> | Closure | null  $color
     */
    public function true(string | BackedEnum | Htmlable | Closure | false | null $icon = null, string | array | Closure | null $color = null): static
    {
        $this->trueIcon($icon);
        $this->trueColor($color);

        return $this;
    }

    /**
     * @param  string | array<string> | Closure | null  $color
     */
    public function trueColor(string | array | Closure | null $color): static
    {
        $this->boolean();
        $this->trueColor = $color;

        return $this;
    }

    public function trueIcon(string | BackedEnum | Htmlable | Closure | false | null $icon): static
    {
        $this->boolean();
        $this->trueIcon = $icon;

        return $this;
    }

    public function size(IconSize | string | Closure | null $size): static
    {
        $this->size = $size;

        return $this;
    }

    public function getSize(mixed $state, ?Model $relatedRecord = null): IconSize | string | null
    {
        $size = $this->evaluate($this->size, [
            'state' => $state,
            'relatedRecord' => $relatedRecord,
        ]);

        if (is_string($size)) {
            $size = IconSize::tryFrom($size) ?? $size;
        }

        return $size;
    }

    public function getIcon(mixed $state, ?Model $relatedRecord = null): string | BackedEnum | Htmlable | null
    {
        if (filled($icon = $this->getBaseIcon($state, $relatedRecord))) {
            return $icon;
        }

        if (! $this->isBoolean($state, $relatedRecord)) {
            return null;
        }

        if ($state === null) {
            return null;
        }

        return $state ? $this->getTrueIcon($state, $relatedRecord) : $this->getFalseIcon($state, $relatedRecord);
    }

    /**
     * @return string | array<int | string, string | int> | null
     */
    public function getColor(mixed $state, ?Model $relatedRecord = null): string | array | null
    {
        if (filled($color = $this->getBaseColor($state, $relatedRecord))) {
            return $color;
        }

        if (! $this->isBoolean($state, $relatedRecord)) {
            return null;
        }

        if ($state === null) {
            return null;
        }

        return $state ? $this->getTrueColor($state, $relatedRecord) : $this->getFalseColor($state, $relatedRecord);
    }

    /**
     * @return string | array<string>
     */
    public function getFalseColor(mixed $state = null, ?Model $relatedRecord = null): string | array
    {
        return $this->evaluate(
            $this->falseColor,
            $this->getStateEvaluationParameters($state, $relatedRecord, hasState: func_num_args() > 0),
        ) ?? 'danger';
    }

    public function getFalseIcon(mixed $state = null, ?Model $relatedRecord = null): string | BackedEnum | Htmlable | null
    {
        $icon = $this->evaluate(
            $this->falseIcon,
            $this->getStateEvaluationParameters($state, $relatedRecord, hasState: func_num_args() > 0),
        );

        if ($icon === false) {
            return null;
        }

        return $icon
            ?? FilamentIcon::resolve(InfolistsIconAlias::COMPONENTS_ICON_ENTRY_FALSE)
            ?? Heroicon::OutlinedXCircle;
    }

    /**
     * @return string | array<string>
     */
    public function getTrueColor(mixed $state = null, ?Model $relatedRecord = null): string | array
    {
        return $this->evaluate(
            $this->trueColor,
            $this->getStateEvaluationParameters($state, $relatedRecord, hasState: func_num_args() > 0),
        ) ?? 'success';
    }

    public function getTrueIcon(mixed $state = null, ?Model $relatedRecord = null): string | BackedEnum | Htmlable | null
    {
        $icon = $this->evaluate(
            $this->trueIcon,
            $this->getStateEvaluationParameters($state, $relatedRecord, hasState: func_num_args() > 0),
        );

        if ($icon === false) {
            return null;
        }

        return $icon
            ?? FilamentIcon::resolve(InfolistsIconAlias::COMPONENTS_ICON_ENTRY_TRUE)
            ?? Heroicon::OutlinedCheckCircle;
    }

    public function listWithLineBreaks(bool | Closure $condition = true): static
    {
        $this->isListWithLineBreaks = $condition;

        return $this;
    }

    public function isListWithLineBreaks(): bool
    {
        return (bool) $this->evaluate($this->isListWithLineBreaks);
    }

    public function isBoolean(mixed $state = null, ?Model $relatedRecord = null): bool
    {
        if (blank($this->isBoolean)) {
            $record = $this->getRecord();

            $this->isBoolean = ($record instanceof Model) && $this->hasBooleanCast($record);
        }

        return (bool) $this->evaluate(
            $this->isBoolean,
            $this->getStateEvaluationParameters($state, $relatedRecord, hasState: func_num_args() > 0),
        );
    }

    protected function hasBooleanCast(Model $record): bool
    {
        $relationship = $this->getStateRelationship($record);

        // The state of a relationship entry, such as `author.is_admin`, is cast by the related model.
        return ($relationship instanceof Relation)
            ? $relationship->getRelated()->hasCast($this->getStateRelationshipAttribute(record: $record), ['bool', 'boolean'])
            : $record->hasCast($this->getName(), ['bool', 'boolean']);
    }

    public function toEmbeddedHtml(): string
    {
        $state = $this->getState();

        if ($state instanceof Collection) {
            $state = $state->all();
        }

        $attributes = $this->getExtraAttributeBag()
            ->class([
                'fi-in-icon',
            ]);

        if (blank($state)) {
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
                    <p class="fi-in-placeholder">
                        <?= e($placeholder) ?>
                    </p>
                <?php } ?>
            </div>

            <?php return $this->wrapEmbeddedHtml(ob_get_clean());
        }

        $state = Arr::wrap($state);
        $relatedRecords = $this->getRelatedRecordsForState($state);

        $alignment = $this->getAlignment();

        $attributes = $attributes
            ->class([
                'fi-in-icon-has-line-breaks' => $this->isListWithLineBreaks(),
                'fi-wrapped' => $this->canWrap(),
                ($alignment instanceof Alignment) ? "fi-align-{$alignment->value}" : (is_string($alignment) ? $alignment : ''),
            ]);

        $shouldOpenUrlInNewTab = $this->shouldOpenUrlInNewTab();

        $formatState = function (mixed $stateItem, ?Model $relatedRecord) use ($shouldOpenUrlInNewTab): string {
            $icon = $this->getIcon($stateItem, $relatedRecord);

            if (blank($icon)) {
                return '';
            }

            $color = $this->getColor($stateItem, $relatedRecord);
            $size = $this->getSize($stateItem, $relatedRecord);
            $tooltip = $this->getTooltip($stateItem, $relatedRecord);

            $item = generate_icon_html($icon, attributes: (new FilamentComponentAttributeBag)
                ->merge([
                    'x-tooltip' => filled($tooltip)
                        ? '{
                            content: ' . Js::from($tooltip) . ',
                            theme: $store.theme,
                            allowHTML: ' . Js::from($tooltip instanceof Htmlable) . ',
                        }'
                        : null,
                ], escape: false)
                ->color(IconComponent::class, $color), size: $size ?? IconSize::Large)
                ->toHtml();

            // The icon and its color are the only value carriers, but `generate_icon_html()` renders a
            // decorative icon with no accessible name and `x-tooltip` is hover-only, so screen readers get
            // nothing. Emit a visually-hidden text alternative (WCAG 1.1.1, 1.4.1) alongside each icon.
            $accessibleText = match (true) {
                filled($tooltip) => $tooltip instanceof Htmlable ? strip_tags($tooltip->toHtml()) : $tooltip,
                $this->isBoolean($stateItem, $relatedRecord) => $stateItem
                    ? __('filament-infolists::components.entries.icon.true')
                    : __('filament-infolists::components.entries.icon.false'),
                $stateItem instanceof HasLabel => $stateItem->getLabel() ?? (($stateItem instanceof BackedEnum) ? $stateItem->value : ''),
                $stateItem instanceof BackedEnum => $stateItem->value,
                $stateItem instanceof Htmlable => strip_tags($stateItem->toHtml()),
                is_scalar($stateItem) => (string) $stateItem,
                $stateItem instanceof Stringable => (string) $stateItem,
                default => '',
            };

            if (filled($accessibleText)) {
                $item .= '<span class="fi-sr-only">' . e($accessibleText) . '</span>';
            }

            if (filled($url = $this->getUrl($stateItem, $relatedRecord))) {
                $item = '<a ' . generate_href_html($url, $shouldOpenUrlInNewTab)->toHtml() . '>' . $item . '</a>';
            }

            return $item;
        };

        ob_start(); ?>

        <div <?= $attributes->toHtml() ?>>
            <?php foreach ($state as $stateItemIndex => $stateItem) { ?>
                <?= $formatState($stateItem, $relatedRecords[$stateItemIndex] ?? null) ?>
            <?php } ?>
        </div>

        <?php return $this->wrapEmbeddedHtml(ob_get_clean());
    }

    public function canWrapByDefault(): bool
    {
        return true;
    }
}
