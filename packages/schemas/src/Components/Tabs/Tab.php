<?php

namespace Filament\Schemas\Components\Tabs;

use BackedEnum;
use Closure;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Concerns\HasLabel;
use Filament\Schemas\Components\Tabs;
use Filament\Support\Components\Contracts\HasEmbeddedView;
use Filament\Support\Concerns\HasBadge;
use Filament\Support\Concerns\HasBadgeTooltip;
use Filament\Support\Concerns\HasIcon;
use Filament\Support\Concerns\HasIconPosition;
use Filament\Support\Enums\IconPosition;
use Filament\Support\View\ComponentAttributeBag as FilamentComponentAttributeBag;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Js;
use Illuminate\Support\Str;

class Tab extends Component implements HasEmbeddedView
{
    use HasBadge;
    use HasBadgeTooltip;
    use HasIcon;
    use HasIconPosition;
    use HasLabel;

    protected ?string $publishedViewOverrideCheckPath = 'filament-schemas::components.tabs.tab';

    protected ?Closure $modifyQueryUsing = null;

    protected bool | Closure $shouldExcludeQueryWhenResolvingRecord = false;

    protected string | BackedEnum | Htmlable | Closure | null $badgeIcon = null;

    protected IconPosition | string | Closure | null $badgeIconPosition = null;

    protected bool | Closure $isBadgeLazyLoaded = false;

    final public function __construct(string | Htmlable | Closure | null $label = null)
    {
        $this->label($label);
    }

    public static function make(string | Htmlable | Closure | null $label = null): static
    {
        $static = app(static::class, ['label' => $label]);
        $static->configure();

        return $static;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->key(static function (Tab $component): string {
            $label = $component->getLabel();
            $statePath = $component->getStatePath();

            return Str::slug(Str::transliterate($label, strict: true)) . '::' . (filled($statePath) ? "{$statePath}::tab" : 'tab');
        }, isInheritable: false);
    }

    /**
     * @return array<string, int | null>
     */
    public function getAllColumns(): array
    {
        if ($this->columns === null) {
            return $this->getContainer()->getAllColumns();
        }

        return parent::getAllColumns();
    }

    public function query(?Closure $callback): static
    {
        $this->modifyQueryUsing($callback);

        return $this;
    }

    public function modifyQueryUsing(?Closure $callback): static
    {
        $this->modifyQueryUsing = $callback;

        return $this;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function modifyQuery(Builder $query): Builder
    {
        return $this->evaluate($this->modifyQueryUsing, [
            'query' => $query,
        ]) ?? $query;
    }

    public function badgeIcon(string | BackedEnum | Htmlable | Closure | null $icon): static
    {
        $this->badgeIcon = $icon;

        return $this;
    }

    public function badgeIconPosition(IconPosition | string | Closure | null $position): static
    {
        $this->badgeIconPosition = $position;

        return $this;
    }

    public function getBadgeIcon(?string $badge = null): string | BackedEnum | Htmlable | null
    {
        return $this->evaluate($this->badgeIcon, [
            'badge' => $badge,
        ]);
    }

    public function getBadgeIconPosition(?string $badge = null): IconPosition | string
    {
        return $this->evaluate($this->badgeIconPosition, [
            'badge' => $badge,
        ]) ?? IconPosition::Before;
    }

    public function lazyLoadedBadge(bool | Closure $condition = true): static
    {
        $this->isBadgeLazyLoaded = $condition;

        return $this;
    }

    /**
     * @deprecated Use `lazyLoadedBadge()` instead.
     */
    public function deferBadge(bool | Closure $condition = true): static
    {
        return $this->lazyLoadedBadge($condition);
    }

    public function isBadgeLazyLoaded(): bool
    {
        return (bool) $this->evaluate($this->isBadgeLazyLoaded);
    }

    /**
     * @deprecated Use `isBadgeLazyLoaded()` instead.
     */
    public function isBadgeDeferred(): bool
    {
        return $this->isBadgeLazyLoaded();
    }

    public function getTabId(): string
    {
        if (filled($id = $this->getExtraAttributeBag()->get('id'))) {
            return $id;
        }

        /** @var Tabs $tabs */
        $tabs = $this->getContainer()->getParentComponent();

        return 'fi-sc-tab-' . hash('xxh128', json_encode([
            $this->getLivewire()->getId(),
            $tabs->getContainer()->getInheritanceKey(),
            $tabs->getKey() ?? $tabs->getId(),
            $this->getKey(isAbsolute: false),
        ], JSON_THROW_ON_ERROR));
    }

    public function getPanelId(): string
    {
        return $this->getId() ?? ($this->getTabId() . '-panel');
    }

    public function getTabVisibilityJs(): string
    {
        $hiddenJs = $this->getHiddenJs();
        $visibleJs = $this->getVisibleJs();

        return match ([filled($hiddenJs), filled($visibleJs)]) {
            [true, true] => "(! ({$hiddenJs})) && ({$visibleJs})",
            [true, false] => "! ({$hiddenJs})",
            [false, true] => "({$visibleJs})",
            default => 'true',
        };
    }

    public function toEmbeddedHtml(): string
    {
        $key = $this->getKey(isAbsolute: false);
        /** @var Tabs $tabs */
        $tabs = $this->getContainer()->getParentComponent();
        $livewireProperty = $tabs->getLivewireProperty();

        if (! $tabs->hasTabPanels()) {
            return '';
        }

        $isActive = blank($livewireProperty) || (strval($tabs->getLivewire()->{$livewireProperty}) === strval($key));

        $visibilityJs = $this->getTabVisibilityJs();

        // As in `Component::toSchemaHtml()`, a `disabled` `<fieldset>` bars the controls
        // of a hidden tab from native browser validation. It is inside the panel, since a
        // `<fieldset>` cannot have the `tabpanel` role.
        $hasVisibilityJs = filled($this->getHiddenJs()) || filled($this->getVisibleJs());

        $attributes = (new FilamentComponentAttributeBag)
            ->merge([
                'aria-labelledby' => e($this->getTabId()),
                'id' => e($this->getPanelId()),
                'role' => 'tabpanel',
                'tabindex' => 0,
                'wire:key' => ($this->getLivewireKey() ?? $this->getTabId()) . '.container',
                'x-show' => $visibilityJs,
                'x-bind:class' => "{ 'fi-active': isTabSelected(" . Js::from($key) . ') }',
                'x-on:expand' => 'revealTab(' . Js::from($key) . ')',
                'x-data' => 'filamentSchemaComponent(' . Js::from($this->getAlpineScopeConfiguration()) . ')',
            ], escape: false)
            ->merge($this->getExtraAttributes(), escape: false)
            ->class(['fi-sc-tabs-tab']);

        ob_start(); ?>

        <div <?= $attributes->toHtml() ?>>
            <?php if ($hasVisibilityJs) { ?>
                <fieldset
                    disabled
                    role="none"
                    x-bind:disabled="! (<?= $visibilityJs ?>)"
                    class="fi-sc-visibility-fieldset"
                >
            <?php } ?>

            <?= $isActive ? $this->getChildSchema()->toHtml() : '' ?>

            <?php if ($hasVisibilityJs) { ?>
                </fieldset>
            <?php } ?>
        </div>

        <?php return ob_get_clean();
    }

    public function excludeQueryWhenResolvingRecord(bool | Closure $condition = true): static
    {
        // Security: Do NOT use this on tabs that enforce authorization
        // scopes (e.g. restricting records by tenant or user ownership).
        // Excluding the query allows direct URL access to records
        // that the tab's scope would otherwise prevent.

        $this->shouldExcludeQueryWhenResolvingRecord = $condition;

        return $this;
    }

    public function shouldExcludeQueryWhenResolvingRecord(): bool
    {
        return (bool) $this->evaluate($this->shouldExcludeQueryWhenResolvingRecord);
    }
}
