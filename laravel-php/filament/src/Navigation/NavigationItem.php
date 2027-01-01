<?php

namespace Filament\Navigation;

use BackedEnum;
use Closure;
use Filament\Color;
use Filament\Page;
use Filament\Resources\Concerns\EvaluatesResourceCallbacks;
use Filament\Resources\Pages\Page as ResourcePage;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use UnitEnum;

class NavigationItem
{
    use EvaluatesResourceCallbacks {
        evaluate as evaluateCallback;
    }

    private ?Page $page = null;

    private ?Model $record = null;

    private bool $isResolved = false;

    /** @var string | (Closure(mixed ...): ?string) | null */
    protected string | Closure | null $key = null;

    /** @var string | UnitEnum | (Closure(mixed ...): (string | UnitEnum | null)) | null */
    protected string | UnitEnum | Closure | null $group = null;

    /** @var string | (Closure(mixed ...): ?string) | null */
    protected string | Closure | null $parentItem = null;

    /** @var string | BackedEnum | (Closure(mixed ...): (string | BackedEnum | null)) | null */
    protected string | BackedEnum | Closure | null $icon = null;

    /** @var string | BackedEnum | (Closure(mixed ...): (string | BackedEnum | null)) | null */
    protected string | BackedEnum | Closure | null $activeIcon = null;

    /** @var int | (Closure(mixed ...): ?int) | null */
    protected int | Closure | null $sort = null;

    /** @var string | (Closure(mixed ...): ?string) | null */
    protected string | Closure | null $url = null;

    /** @var bool | (Closure(mixed ...): bool) */
    protected bool | Closure $shouldOpenUrlInNewTab = false;

    /** @var bool | (Closure(mixed ...): bool) */
    protected bool | Closure $isVisible = true;

    /** @var bool | (Closure(mixed ...): bool) */
    protected bool | Closure $isHidden = false;

    /** @var bool | (Closure(mixed ...): bool) | null */
    protected bool | Closure | null $isActive = null;

    /** @var string | int | (Closure(mixed ...): (string | int | null)) | null */
    protected string | int | Closure | null $badge = null;

    /** @var string | BackedEnum | (Closure(mixed ...): (string | BackedEnum | null)) | null */
    protected string | BackedEnum | Closure | null $badgeColor = null;

    /** @var string | (Closure(mixed ...): ?string) | null */
    protected string | Closure | null $badgeTooltip = null;

    /** @var list<NavigationItem> */
    protected array $childItems = [];

    /** @var list<array<string, scalar | null> | Closure(mixed ...): array<string, scalar | null>> */
    protected array $extraAttributes = [];

    /** @param string | (Closure(mixed ...): string) | null $label */
    public function __construct(
        protected string | Closure | null $label = null,
    ) {}

    public static function make(string | Closure | null $label = null): static
    {
        return app(static::class, ['label' => $label]);
    }

    /** @internal */
    public static function fromPage(Page $page, string $url, ?Page $current): static
    {
        $item = static::make($page->getNavigationLabel())
            ->url($url)
            ->group($page->getNavigationGroup())
            ->parentItem($page->getNavigationParentItem())
            ->sort($page->getNavigationSort())
            ->icon($page->getNavigationIcon())
            ->activeIcon($page->getActiveNavigationIcon())
            ->badge($page->getNavigationBadge(...), $page->getNavigationBadgeColor(...))
            ->badgeTooltip($page->getNavigationBadgeTooltip(...));
        $item->page = $page;
        $item->isActive = $page === $current || ($page instanceof ResourcePage && $current instanceof ResourcePage && $page->getResource() === $current->getResource());

        return $item;
    }

    /** @internal */
    public function withRecord(Model $record): static
    {
        $item = clone $this;
        $item->record = $record;

        return $item;
    }

    /** @internal */
    public function getPage(): ?Page
    {
        return $this->page;
    }

    public function label(string | Closure $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(): string
    {
        return $this->label instanceof Closure ? $this->evaluate($this->label) : ($this->label ?? throw new LogicException('A navigation item requires a label.'));
    }

    public function key(string | Closure | null $key): static
    {
        $this->key = $key;

        return $this;
    }

    public function getKey(): string
    {
        return ($this->key instanceof Closure ? $this->evaluate($this->key) : $this->key) ?? $this->page?->getSlug() ?? $this->getLabel();
    }

    public function group(string | UnitEnum | Closure | null $group): static
    {
        $this->group = $group;

        return $this;
    }

    public function getGroup(): string | UnitEnum | null
    {
        $group = $this->group instanceof Closure ? $this->evaluate($this->group) : $this->group;

        return filled($group) ? $group : null;
    }

    public function parentItem(string | Closure | null $group): static
    {
        $this->parentItem = $group;

        return $this;
    }

    public function getParentItem(): ?string
    {
        $parent = $this->parentItem instanceof Closure ? $this->evaluate($this->parentItem) : $this->parentItem;

        return filled($parent) ? $parent : null;
    }

    public function icon(string | BackedEnum | Closure | null $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    public function getIcon(): string | BackedEnum | null
    {
        return $this->icon instanceof Closure ? $this->evaluate($this->icon) : $this->icon;
    }

    public function activeIcon(string | BackedEnum | Closure | null $activeIcon): static
    {
        $this->activeIcon = $activeIcon;

        return $this;
    }

    public function getActiveIcon(): string | BackedEnum | null
    {
        return $this->activeIcon instanceof Closure ? $this->evaluate($this->activeIcon) : $this->activeIcon;
    }

    public function sort(int | Closure | null $sort): static
    {
        $this->sort = $sort;

        return $this;
    }

    public function getSort(): int
    {
        return ($this->sort instanceof Closure ? $this->evaluate($this->sort) : $this->sort) ?? -1;
    }

    public function url(string | Closure | null $url, bool | Closure | null $shouldOpenInNewTab = null): static
    {
        $this->url = $url;

        if ($shouldOpenInNewTab !== null) {
            $this->openUrlInNewTab($shouldOpenInNewTab);
        }

        return $this;
    }

    public function getUrl(): ?string
    {
        return $this->url instanceof Closure ? $this->evaluate($this->url) : $this->url;
    }

    public function openUrlInNewTab(bool | Closure $condition = true): static
    {
        $this->shouldOpenUrlInNewTab = $condition;

        return $this;
    }

    public function shouldOpenUrlInNewTab(): bool
    {
        return $this->shouldOpenUrlInNewTab instanceof Closure ? $this->evaluate($this->shouldOpenUrlInNewTab) : $this->shouldOpenUrlInNewTab;
    }

    public function visible(bool | Closure $condition = true): static
    {
        $this->isVisible = $condition;

        return $this;
    }

    public function hidden(bool | Closure $condition = true): static
    {
        $this->isHidden = $condition;

        return $this;
    }

    public function isVisible(): bool
    {
        return ! $this->isHidden();
    }

    public function isHidden(): bool
    {
        return ($this->isHidden instanceof Closure ? $this->evaluate($this->isHidden) : $this->isHidden)
            || ! ($this->isVisible instanceof Closure ? $this->evaluate($this->isVisible) : $this->isVisible);
    }

    public function activeWhen(?Closure $callback): static
    {
        $this->isActive = $callback;

        return $this;
    }

    public function isActive(): bool
    {
        if ($this->isActive instanceof Closure) {
            if (! $this->isResolved) {
                return $this->evaluate($this->isActive);
            }

            $this->isActive = $this->evaluate($this->isActive);
        }

        return $this->isActive ?? false;
    }

    public function hasActiveChildItems(): bool
    {
        return array_any($this->getChildItems(), static fn (self $child): bool => $child->isActive());
    }

    public function badge(string | int | Closure | null $badge, string | BackedEnum | Closure | null $color = null): static
    {
        $this->badge = $badge;
        $this->badgeColor = $color;

        return $this;
    }

    public function getBadge(): ?string
    {
        $badge = $this->badge instanceof Closure ? $this->evaluate($this->badge) : $this->badge;

        return filled($badge) ? (string) $badge : null;
    }

    public function getBadgeColor(?string $badge = null): string | BackedEnum | null
    {
        return $this->badgeColor instanceof Closure ? $this->evaluate($this->badgeColor, ['badge' => $badge]) : $this->badgeColor;
    }

    public function badgeTooltip(string | Closure | null $tooltip): static
    {
        $this->badgeTooltip = $tooltip;

        return $this;
    }

    public function getBadgeTooltip(?string $badge = null): ?string
    {
        return $this->badgeTooltip instanceof Closure ? $this->evaluate($this->badgeTooltip, ['badge' => $badge]) : $this->badgeTooltip;
    }

    /** @param array<NavigationItem> | Arrayable<array-key, NavigationItem> $items */
    public function childItems(array | Arrayable $items): static
    {
        $this->childItems = array_values($items instanceof Arrayable ? $items->toArray() : $items);

        return $this;
    }

    /** @return list<NavigationItem> */
    public function getChildItems(): array
    {
        return $this->childItems;
    }

    /** @param array<string, scalar | null> | Closure $attributes */
    public function extraAttributes(array | Closure $attributes, bool $merge = false): static
    {
        if (! $merge) {
            $this->extraAttributes = [];
        }

        $this->extraAttributes[] = $attributes;

        return $this;
    }

    /** @return array<string, string | true> */
    public function getExtraAttributes(): array
    {
        $attributes = [];

        foreach ($this->extraAttributes as $registration) {
            foreach ($registration instanceof Closure ? $this->evaluate($registration) : $registration as $name => $value) {
                if ($value === null || $value === false) {
                    unset($attributes[$name]);
                } elseif ($name === 'class' && isset($attributes[$name])) {
                    $attributes[$name] .= ' ' . $value;
                } else {
                    $attributes[$name] = $value === true ? true : (string) $value;
                }
            }
        }

        return $attributes;
    }

    /**
     * @template TResult = mixed
     *
     * @param  Closure(mixed ...): TResult  $callback
     * @param  array<string, mixed>  $context
     * @return TResult
     */
    protected function evaluate(Closure $callback, array $context = []): mixed
    {
        return $this->evaluateCallback($callback, $this->record === null ? $context : ['record' => $this->record, ...$context]);
    }

    /** @internal */
    public function resolve(): static
    {
        $item = clone $this;
        $item->isResolved = true;
        $item->label = $this->getLabel();
        $item->key = $item->getKey();
        $item->sort = $this->getSort();
        $item->url = $this->getUrl();

        return $item;
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     */
    public function getProps(): array
    {
        $active = $this->isActive();
        $icon = $active ? ($this->getActiveIcon() ?? $this->getIcon()) : $this->getIcon();
        $badge = $this->getBadge();
        $color = $badge === null ? null : $this->getBadgeColor($badge);

        return array_filter([
            'label' => $this->getLabel(),
            'url' => $this->getUrl(),
            'icon' => $icon instanceof BackedEnum ? (string) $icon->value : $icon,
            'active' => $active,
            'custom' => $this->page === null ? true : null,
            'key' => $this->page === null ? $this->getKey() : null,
            'openUrlInNewTab' => $this->shouldOpenUrlInNewTab() ?: null,
            'badge' => $badge,
            'badgeColor' => $color === null ? null : Color::resolveName($color, 'navigation badge'),
            'badgeTooltip' => $badge === null ? null : $this->getBadgeTooltip($badge),
            'extraAttributes' => $this->getExtraAttributes() ?: null,
            'childItems' => array_map(static fn (self $child): array => $child->getProps(), $this->getChildItems()) ?: null,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
