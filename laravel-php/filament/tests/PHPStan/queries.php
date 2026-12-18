<?php

namespace Filament\Tests\PHPStan;

use Filament\Context;
use Filament\Panel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Auth\User as Account;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** @param class-string<Model> $model */
function directQueries(string $model, Model $record, ?Model $optional, Builder $query, Relation $relation, ConnectionInterface $connection, Collection $records): void
{
    Account::query();
    Account::all();
    Account::with('posts');
    $model::query();
    $model::findOrFail(1);
    $model::create([]);
    $model::orderBy('name');
    $record->whereKey(1);
    $record->newQuery();
    $record->newModelQuery();
    $record->newQueryWithoutScopes();
    $optional?->newQueryWithoutRelationships();
    $record->fresh();
    $record->refresh();
    $record->resolveRouteBinding(1);
    $record->resolveSoftDeletableRouteBinding(1);
    $record->load('posts');
    $records->loadMissing('posts');
    $records->fresh();
    $records->toQuery();
    $query->with('posts');
    $query->withCount('posts');
    $query->whereHas('posts');
    $query->fromQuery('select * from users');
    $model::withoutGlobalScopes();
    $query->withoutGlobalScope('tenant');
    $query->withoutGlobalScopesExcept([]);
    $relation->withoutGlobalScopes();
    $query->from('users');
    DB::table('users');
    DB::connection()->table('users');
    $connection->table('users');
    DB::select('select id from users');
    DB::insert('insert into users (id) values (1)');
    DB::connection()->update('update users set active = 0');
    $connection->delete('delete from users');
    $connection->statement('delete from users');
    Rule::exists('users');
    Rule::unique('users');
}

function scopedQueries(Context $context, Panel $panel, Model $record, Relation $relation): void
{
    $context->newQuery(Account::class)->whereKey(1)->first();
    $panel->newQueryForTenant(Account::class, $record)->count();
    $relation->where('active', true)->exists();
    $record->getKey();
    $record->save();
    Arr::query([]);
    collect()->where('active', true)->unique()->all();
    DB::transaction(static fn () => null);
    Rule::in(['active']);
}
