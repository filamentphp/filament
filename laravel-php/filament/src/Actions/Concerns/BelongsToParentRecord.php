<?php

namespace Filament\Actions\Concerns;

use Closure;
use Filament\Actions\ParentRelationship;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

trait BelongsToParentRecord
{
    /** @param HasMany<*, *> | BelongsToMany<*, *, *, *> | Closure | null $relationship */
    public function relationship(HasMany | BelongsToMany | Closure | null $relationship): static
    {
        if ($this->ensureRegistered !== null) {
            throw new LogicException('Configure the relationship on the action definition.');
        }

        $this->records = null;
        $this->parentRelationship = $relationship === null ? null : app(ParentRelationship::class, ['relationship' => $relationship]);

        return $this;
    }

    public function forParent(int | string $key): static
    {
        if ($this->ensureRegistered === null || $this->parentRelationship?->registration === null) {
            throw new LogicException('Bind a parent on a registered relationship action.');
        }

        $action = clone $this;
        $action->parentRelationship = app(ParentRelationship::class, [
            'registration' => $this->parentRelationship->registration,
            'key' => $key,
        ]);

        return $action;
    }
}
