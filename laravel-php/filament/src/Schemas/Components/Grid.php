<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Schema;
use Filament\Schemas\Concerns\EntanglesStateWithSingularRelationship;

class Grid extends Component
{
    use EntanglesStateWithSingularRelationship;

    /** @param array<string, int | Closure | null> | int | Expression<mixed> | Closure | null $columns */
    public static function make(array | int | Expression | Closure | null $columns = 2): static
    {
        $grid = app(static::class);

        return func_num_args() === 0 ? $grid : $grid->columns($columns);
    }

    public function getSchema(?Context $context = null, array $parameters = []): Schema
    {
        $schema = parent::getSchema($context, $parameters);

        return $schema->hasCustomColumns() ? $schema : $schema->columns();
    }

    public function getType(): string
    {
        return 'grid';
    }

    public function supportsLocalItems(bool $fromState): bool
    {
        return static::class === self::class && $this->hasFixedItemSettings();
    }
}
