<?php

namespace Filament\Schemas\Concerns;

use Closure;
use Filament\Expression;
use Filament\Persistence\ModelPersistence;
use Illuminate\Database\Eloquent\Model;
use LogicException;

trait EntanglesStateWithSingularRelationship
{
    /**
     * @param  bool | Expression<bool> | Closure  $condition
     * @param  ModelPersistence | Closure(ModelPersistence): (ModelPersistence | null) | null  $persistence
     */
    public function relationship(string $name, bool | Expression | Closure $condition = true, ModelPersistence | Closure | null $persistence = null, string | Closure | null $relatedModel = null): static
    {
        if (is_string($relatedModel) && ! is_subclass_of($relatedModel, Model::class)) {
            throw new LogicException('The related model must be an Eloquent model class.');
        }

        $this->configureRelationship($name, $persistence);
        $this->relationshipCondition = $condition;
        $this->relatedModel = $relatedModel;

        return $this;
    }
}
