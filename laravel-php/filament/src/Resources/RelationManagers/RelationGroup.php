<?php

namespace Filament\Resources\RelationManagers;

use Closure;
use Filament\Context;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Model;

class RelationGroup
{
    /** @var Closure(mixed ...): Tab | null */
    protected ?Closure $tab = null;

    /**
     * @param  string | Closure(mixed ...): string  $label
     * @param  array<class-string<RelationManager> | RelationManager> | Closure(mixed ...): array<class-string<RelationManager> | RelationManager>  $managers
     */
    public function __construct(
        protected string | Closure $label,
        protected array | Closure $managers,
    ) {}

    /** @param array<class-string<RelationManager> | RelationManager> | Closure $managers */
    public static function make(string | Closure $label, array | Closure $managers): static
    {
        return app(static::class, ['label' => $label, 'managers' => $managers]);
    }

    public function tab(?Closure $callback): static
    {
        $this->tab = $callback;

        return $this;
    }

    /** @return array<RelationManager> */
    public function getManagers(Model $ownerRecord, string $pageClass): array
    {
        $managers = app(Context::class)->evaluate($this->managers, parameters: ['ownerRecord' => $ownerRecord, 'pageClass' => $pageClass]);

        $visible = [];

        foreach ($managers as $key => $definition) {
            $manager = is_string($definition) ? $definition::make() : $definition;

            if ($bound = $manager->forRecord($ownerRecord, $pageClass)) {
                $visible[$key] = $bound;
            }
        }

        return $visible;
    }

    public function getTabComponent(Model $ownerRecord, string $pageClass): Tab
    {
        $parameters = ['ownerRecord' => $ownerRecord, 'pageClass' => $pageClass];
        $context = app(Context::class);
        $tab = Tab::make($context->evaluate($this->label, parameters: $parameters));

        return $this->tab ? $context->evaluate($this->tab, $tab, ['tab' => $tab, ...$parameters]) : $tab;
    }
}
