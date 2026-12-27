<?php

namespace Filament\Resources\Concerns;

use Closure;
use Filament\Resources\Api;
use Filament\Resources\Attribute;
use Filament\Resources\InvalidSelection;
use Filament\Resources\ListSelection;
use Filament\Resources\Record;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Support\Str;
use LogicException;

trait HasApi
{
    private ?Api $api = null;

    private bool $usesTableDefaults = true;

    /** @param bool | Api | (Closure(Api): (Api | null | void)) $api */
    public function api(bool | Api | Closure $api = true): static
    {
        if ($api instanceof Api) {
            $this->api = clone $api;

            return $this;
        }

        $current = $this->resolveApi()->enabled($api !== false);

        if ($api instanceof Closure) {
            $result = $api($current);

            if (($result !== null) && (! $result instanceof Api)) {
                throw new LogicException('An API callback must return an API or nothing.');
            }

            $current = $result ?? $current;
        }

        $this->api = clone $current;

        return $this;
    }

    public function getApi(): Api
    {
        if ($this->api !== null) {
            return clone $this->api;
        }

        return $this->configureApi(Api::make()->enabled(false));
    }

    public function configureApi(Api $api): Api
    {
        return $api;
    }

    /** @internal */
    final public function resolveApi(): Api
    {
        return clone ($this->api ?? $this->getApi());
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     *
     * @internal
     */
    public function withoutTableDefaults(Closure $callback): mixed
    {
        $previous = $this->usesTableDefaults;
        $this->usesTableDefaults = false;

        try {
            return $callback();
        } finally {
            $this->usesTableDefaults = $previous;
        }
    }

    /**
     * @return array<string, Attribute>
     *
     * @internal
     */
    public function apiRecordAttributes(Model $model, Api $api): array
    {
        return $this->viewableAttributes($this->withoutTableDefaults(fn (): array => $this->getReadableAttributes($model, $api->getRecordOnly())));
    }

    /** @internal */
    public function findForApi(Api $api, int | string $key): ?Record
    {
        $only = array_keys($this->apiRecordAttributes(app($this->getModel()), $api));

        return $this->withoutTableDefaults(fn (): ?Record => $this->find($key, $only));
    }

    /** @internal */
    public function apiListSelection(Model $model, Api $api, ?string $name): ListSelection
    {
        return $this->withoutTableDefaults(function () use ($model, $api, $name): ListSelection {
            $list = $api->applyToList($this->resolveList($name), $name);
            $declared = [];
            $attributes = $this->getReadableAttributes($model, $list->getSourceOnly(), $declared);

            return $list->select($attributes, [], null, 'asc', 1, null, $api->getOnly(), describe: true, model: $model, declared: $declared);
        });
    }

    /** @param Builder<Model> $query */
    private function applyApiSearch(Builder $query, ListSelection $selection, string $searchTerm): void
    {
        $names = $selection->getSearchableAttributes();

        if (($names === []) || str_contains($searchTerm, "\0") || (mb_strlen($searchTerm) > 1000)) {
            throw new InvalidSelection('searchTerm');
        }

        $searchTerm = Str::trim($searchTerm);
        $words = array_filter(str_getcsv((string) preg_replace('/(\s|\x{3164}|\x{1160})+/u', ' ', $searchTerm), separator: ' ', escape: '\\'), filled(...));
        $operator = $query->getQuery()->getGrammar() instanceof PostgresGrammar ? 'ilike' : 'like';

        foreach (count($words) > 50 ? [$searchTerm] : $words as $word) {
            $pattern = '%' . strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_', '[' => '![']) . '%';
            $query->where(static function (Builder $query) use ($names, $operator, $pattern): void {
                $value = $query->getQuery()->raw("? escape '!'");

                foreach ($names as $name) {
                    $query->orWhere($query->qualifyColumn($name), $operator, $value);
                    $query->getQuery()->addBinding($pattern);
                }
            });
        }
    }
}
