<?php

declare(strict_types=1);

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
     * `null` means the links cannot be edited as a set, not that the selection is empty.
     *
     * @param  BelongsTo<Model, Model> | BelongsToMany<Model, Model>  $relationship
     * @return ($relationship is BelongsTo<Model, Model> ? list<int|string> : list<int|string>|null)
     */
    public function getLinkedOptionKeys(Context $context, BelongsTo | BelongsToMany $relationship): ?array;

    /**
     * @param  BelongsTo<Model, Model> | BelongsToMany<Model, Model>  $relationship
     * @return list<int|string>
     */
    public function getAuthorizedOptionKeys(Context $context, BelongsTo | BelongsToMany $relationship, mixed $value, string $path): array;

    /** @return array<string, mixed> */
    public function getPivotData(Context $context): array;
}
