<?php

namespace Filament\Resources\RelationManagers;

use Closure;
use Filament\Context;
use Filament\Panel;
use Filament\Resources\Concerns\InteractsWithRelationshipTable;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schema;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;

class RelationManager
{
    use InteractsWithRelationshipTable;

    protected Model $ownerRecord;

    protected string $pageClass;

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $title = null;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isLazyLoaded = true;

    /** @var View | Htmlable | Closure(mixed ...): (View | Htmlable | null) | null */
    protected View | Htmlable | Closure | null $loadingPlaceholder = null;

    /** @var bool | Closure(mixed ...): ?bool | null */
    protected bool | Closure | null $isReadOnly = null;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isVisible = true;

    /** @var Closure(mixed ...): Tab | null */
    protected ?Closure $tab = null;

    public static function make(?string $relationship = null): static
    {
        $manager = app(static::class);

        return $relationship === null ? $manager : $manager->relationship($relationship);
    }

    /** @internal */
    final public function forRecord(Model $ownerRecord, string $pageClass): ?static
    {
        $manager = clone $this;
        $manager->ownerRecord = $ownerRecord;
        $manager->pageClass = $pageClass;

        return $manager->getRelationshipAuthorizationResponse()->allowed() && $manager->canViewForRecord($ownerRecord, $pageClass) ? $manager : null;
    }

    public function getOwnerRecord(): Model
    {
        return $this->ownerRecord;
    }

    public function getPageClass(): string
    {
        return $this->pageClass;
    }

    /**
     * @template TValue
     * @template TResult = mixed
     *
     * @param  TValue | Closure(mixed ...): TResult  $value
     * @return ($value is Closure ? TResult : TValue)
     */
    private function evaluate(mixed $value): mixed
    {
        return app(Context::class)->evaluate($value, parameters: ['ownerRecord' => $this->ownerRecord, 'pageClass' => $this->pageClass]);
    }

    public function visible(bool | Closure $condition = true): static
    {
        $this->isVisible = $condition;

        return $this;
    }

    public function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $this->evaluate($this->isVisible);
    }

    public function title(string | Closure | null $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return $this->evaluate($this->title) ?? $this->getRelationshipTitle();
    }

    public function tab(?Closure $callback): static
    {
        $this->tab = $callback;

        return $this;
    }

    public function getTabComponent(Model $ownerRecord, string $pageClass): Tab
    {
        $tab = Tab::make($this->getTitle($ownerRecord, $pageClass));

        return $this->tab ? app(Context::class)->evaluate($this->tab, $tab, ['tab' => $tab, 'ownerRecord' => $ownerRecord, 'pageClass' => $pageClass]) : $tab;
    }

    public function readOnly(bool | Closure | null $condition = true): static
    {
        $this->isReadOnly = $condition;

        return $this;
    }

    public function isReadOnly(): bool
    {
        return $this->evaluate($this->isReadOnly) ?? (is_a($this->pageClass, ViewRecord::class, true) && Panel::fromRequest(request())->hasReadOnlyRelationManagersOnResourceViewPagesByDefault());
    }

    public function lazyLoaded(bool | Closure $condition = true): static
    {
        $this->isLazyLoaded = $condition;

        return $this;
    }

    public function isLazyLoaded(): bool
    {
        return $this->evaluate($this->isLazyLoaded);
    }

    public function loadingPlaceholder(View | Htmlable | Closure | null $loadingPlaceholder): static
    {
        $this->loadingPlaceholder = $loadingPlaceholder;

        return $this;
    }

    public function getLoadingPlaceholder(): View | Htmlable | null
    {
        return $this->evaluate($this->loadingPlaceholder);
    }

    /** @internal */
    final public function component(string $key): Group
    {
        $table = $this->getRelationshipTable($this->getTitle($this->ownerRecord, $this->pageClass), $this->isReadOnly());

        return Group::make(Schema::make()->components([$table])
            ->lazyLoaded($this->isLazyLoaded())
            ->loadingPlaceholder($this->getLoadingPlaceholder(...)))->key($key);
    }
}
