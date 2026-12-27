<?php

namespace Filament\Persistence;

use Filament\Context;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

interface Association
{
    /** @return BelongsTo<Model, Model> | BelongsToMany<Model, Model> */
    public function getOptionRelationship(Context $context, Model $parent): BelongsTo | BelongsToMany;

    /**
     * @param  BelongsTo<Model, Model> | BelongsToMany<Model, Model>  $relationship
     * @return list<int|string>
     */
    public function getLinkedOptionKeys(Context $context, BelongsTo | BelongsToMany $relationship): array;

    /**
     * @param  BelongsTo<Model, Model> | BelongsToMany<Model, Model>  $relationship
     * @return list<int|string>
     */
    public function getAuthorizedOptionKeys(Context $context, BelongsTo | BelongsToMany $relationship, mixed $value, string $path): array;

    /** @return array<string, mixed> */
    public function getPivotData(Context $context): array;
}
