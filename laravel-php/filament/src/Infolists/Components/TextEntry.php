<?php

namespace Filament\Infolists\Components;

use Closure;
use DateTimeInterface;
use Filament\Color;
use Filament\Concerns\CanFormatText;
use Filament\Context;
use Filament\EnumPresentation;
use Filament\Expression;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Infolists\Concerns\CanAggregateRelatedModels;
use Filament\Infolists\Concerns\CanListWithLineBreaks;
use Filament\Infolists\Concerns\HasColor;
use Filament\Infolists\Concerns\HasEntryList;
use Filament\Infolists\Concerns\HasIcon;
use Filament\Schemas\Components\Component;
use Illuminate\Support\HtmlString;
use UnitEnum;

class TextEntry extends Entry
{
    use CanAggregateRelatedModels;
    use CanFormatText;
    use CanListWithLineBreaks;
    use HasColor;
    use HasEntryList;
    use HasIcon;

    protected const array DEFAULT_TEXT_PROPS = [
        'items' => null, 'color' => null, 'icon' => null, 'iconColor' => null, 'iconPosition' => 'before',
        'badge' => false, 'size' => null, 'weight' => null, 'fontFamily' => null, 'lineClamp' => null,
        'wrap' => true, 'html' => false, 'markdown' => false, 'prose' => false, 'copyable' => false,
        'copyMessage' => null, 'listWithLineBreaks' => false,
        'bulleted' => false, 'limitList' => null, 'moreListItemsCount' => null,
    ];

    protected ?Closure $formatStateUsing = null;

    protected ?RichContent $richContent = null;

    protected bool | Expression | Closure $isProse = false;

    public function getType(): string
    {
        return 'text-entry';
    }

    public function formatStateUsing(?Closure $callback): static
    {
        $this->formatStateUsing = $callback;

        return $this;
    }

    public function prefixAction(Component $action): static
    {
        return $this->prefixActions([$action]);
    }

    /** @param list<Component> | Closure $actions */
    public function prefixActions(array | Closure $actions): static
    {
        return $this->addAffixActions('prefixActions', $actions);
    }

    public function suffixAction(Component $action): static
    {
        return $this->suffixActions([$action]);
    }

    /** @param list<Component> | Closure $actions */
    public function suffixActions(array | Closure $actions): static
    {
        return $this->addAffixActions('suffixActions', $actions);
    }

    /** @param list<Component> | Closure $actions */
    protected function addAffixActions(string $name, array | Closure $actions): static
    {
        if (! isset($this->slots[$name])) {
            return $this->entrySlot($name, $actions);
        }

        $this->slots[$name]->smallActionTriggers()->appendActions($actions);

        return $this;
    }

    public function richContent(?RichContent $content): static
    {
        $this->richContent = $content;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function prose(bool | Expression | Closure $condition = true): static
    {
        $this->isProse = $condition;

        return $this;
    }

    protected function normalizeResolvedState(mixed $state, Context $context): mixed
    {
        if ($this->richContent !== null) {
            return is_string($state) || is_array($state)
                ? static::normalizeState($this->richContent->getRenderer($state)->toHtml($context))
                : null;
        }

        return $this->normalizeList($this->splitSeparatedText($state, $context, []));
    }

    protected function normalizeItem(mixed $state): mixed
    {
        if (($state instanceof UnitEnum) || ($state instanceof DateTimeInterface)) {
            return $state;
        }

        return static::normalizeState($state);
    }

    protected function canDisplayStateInBrowser(): bool
    {
        return ! $this->default instanceof UnitEnum && ($this->richContent === null) && (! $this->needsTextFormatting());
    }

    protected function resolveTextProp(string $prop, mixed $setting, Context $context, array $parameters): mixed
    {
        return $context->prop($prop, $setting, $this, $parameters);
    }

    protected function getValueProps(Context $context, mixed $state, array $parameters): array
    {
        $isList = is_array($state);
        $cases = EnumPresentation::cases($this->attributeCase?->getAttribute()->getOptions($context->getSubjectType()));
        $case = EnumPresentation::resolve($state, $cases);

        if ($case !== null || $cases !== []) {
            $context->setEntryStateExpression(null);
        }

        $isListWithLineBreaks = $this->evaluateBoolean($this->isListWithLineBreaks, $context, 'listWithLineBreaks', $parameters);
        $isBulleted = $this->evaluateBoolean($this->isBulleted, $context, 'bulleted', $parameters);
        $isHtml = ($this->richContent !== null) || $this->evaluate($this->isHtml, $context->inside(''), $parameters);
        $isMarkdown = ($this->richContent === null) && $this->evaluate($this->isMarkdown, $context->inside(''), $parameters);
        $isCopyable = $this->evaluateBoolean($this->isCopyable, $context, 'copyable', $parameters);

        $props = [
            ...($isList ? [
                'tooltip' => null,
                'url' => null,
                'openUrlInNewTab' => $this->evaluateBoolean($this->shouldOpenUrlInNewTab, $context, 'openUrlInNewTab', $parameters),
            ] : parent::getValueProps($context, $state, $parameters)),
            'color' => $isList ? null : $this->getColor($context, $state, $case),
            'icon' => $isList ? null : $this->getIcon($context, $state, $case),
            'iconColor' => $isList ? null : $this->resolveColor($this->iconColor, $context, 'iconColor', $parameters),
            'badge' => $this->evaluateBoolean($this->isBadge, $context, 'badge', $parameters),
            ...$this->getTextStyleProps($context, $parameters),
            'wrap' => $this->evaluateBoolean($this->canWrap, $context, 'wrap', $parameters),
            'html' => $isHtml || $isMarkdown,
            ...($this->richContent !== null ? ['richContent' => true] : []),
            'markdown' => $isMarkdown,
            'prose' => $this->evaluateBoolean($this->isProse, $context, 'prose', $parameters),
            'copyable' => $isCopyable,
            'copyMessage' => $this->resolveCopyMessage($isCopyable, $context, $parameters),
            'listWithLineBreaks' => $isListWithLineBreaks,
            'bulleted' => $isBulleted,
            'limitList' => null,
            'moreListItemsCount' => null,
        ];

        if ($isList) {
            $canBreakLines = $isListWithLineBreaks || $isBulleted || $this->isListWithLineBreaks instanceof Expression || $this->isBulleted instanceof Expression;
            [$state, $props['limitList'], $props['moreListItemsCount']] = $this->limitTextList($state, $canBreakLines, $context, $parameters);
        }

        $props['items'] = match (true) {
            $state === null => null,
            $isList => array_map(fn (mixed $item): array => $this->getItem($context, $item, $isHtml || $isMarkdown, EnumPresentation::resolve($item, $cases)), $state),
            ($case === null && $this->canDisplayStateInBrowser() && is_scalar($state)) => null,
            // A single value takes its color, icon, link and tooltip from the entry's props, which follow their expressions.
            default => [[
                ...$this->formatItem($context, $state, $isHtml || $isMarkdown, $case),
                'color' => null,
                'icon' => null,
                'iconColor' => null,
                'url' => null,
                'tooltip' => null,
            ]],
        };

        // Items built on the server replace the state, which may hold text a formatter hides.
        if ($props['items'] !== null) {
            $props['state'] = null;
        }

        // Text settings are optional props, sent only when they differ from the default.
        foreach (static::DEFAULT_TEXT_PROPS as $name => $default) {
            if ($props[$name] === $default) {
                unset($props[$name]);
            }
        }

        return $props;
    }

    /** @return array<string, mixed> */
    protected function getItem(Context $context, mixed $item, bool $isHtml, ?UnitEnum $case): array
    {
        $parameters = ['state' => $item];
        $context = $context->inside('');

        return [
            ...$this->formatItem($context, $item, $isHtml, $case),
            'color' => $this->getColor($context, $item, $case),
            'icon' => $this->getIcon($context, $item, $case),
            'iconColor' => $this->resolveColor($this->iconColor, $context, null, $parameters),
            'url' => $this->resolveText($this->url, $context, $parameters),
            'tooltip' => $this->resolveText($this->tooltip, $context, $parameters),
        ];
    }

    /** @return array{prefix: ?string, text: string | array{html: string, plain: string}, suffix: ?string, copyableState: ?string} */
    protected function formatItem(Context $context, mixed $item, bool $isHtml, ?UnitEnum $case): array
    {
        $isRichText = ($this->formatStateUsing === null) && ($this->richContent !== null) && is_string($item);

        return $this->formatTextItem($context, $item, $isHtml, $case, text: $isRichText ? new HtmlString($item) : null);
    }

    /** @param array<string, mixed> $parameters */
    protected function resolveColor(mixed $setting, Context $context, ?string $prop, array $parameters): ?string
    {
        $color = $prop === null ? $this->evaluate($setting, $context, $parameters) : $context->prop($prop, $setting, $this, $parameters);

        return $color === null ? null : Color::resolveName($color, 'text entry');
    }
}
