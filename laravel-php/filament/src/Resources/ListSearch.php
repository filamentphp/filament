<?php

namespace Filament\Resources;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Support\Str;

/** @internal */
class ListSearch
{
    public ?string $search = null;

    /** @var array<string, string> */
    public array $columnSearches = [];

    /** @var list<string> */
    public array $searchWords = [];

    /** @var array<string, list<string>> */
    public array $columnSearchWords = [];

    /** @var array<string, Closure(): Builder<Model>> */
    public array $related = [];

    /** @var array<string, true> */
    public array $aggregateColumns = [];

    /**
     * @param  array<string | Closure>  $global
     * @param  array<string, array<string | Closure>>  $individual
     * @param  array<string, bool>  $splitIndividual
     */
    public function __construct(
        public array $global,
        public array $individual,
        public bool $enabled,
        private readonly bool $split,
        private readonly array $splitIndividual = [],
        private readonly ?Closure $using = null,
    ) {}

    public function resolve(mixed $search, mixed $columnSearches, string $field = 'search'): self
    {
        if ($search !== null) {
            if (! $this->enabled) {
                throw new InvalidSelection($field);
            }

            $this->search = self::term($search, $field);
            $this->searchWords = self::words($this->search, $this->split);
        }

        if (! is_array($columnSearches)) {
            throw new InvalidSelection('columnSearches');
        }

        foreach ($columnSearches as $name => $value) {
            if (! is_string($name) || ! isset($this->individual[$name])) {
                throw new InvalidSelection('columnSearches.' . $name);
            }

            $term = self::term($value, 'columnSearches.' . $name);

            if ($term !== null) {
                $this->columnSearches[$name] = $term;
                $this->columnSearchWords[$name] = self::words($term, $this->splitIndividual[$name] ?? $this->split);
            }
        }

        return $this;
    }

    private static function term(mixed $value, string $field): ?string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0") || (mb_strlen($value) > 1000)) {
            throw new InvalidSelection($field);
        }

        $value = Str::trim($value);

        return $value === '' ? null : $value;
    }

    /** @return list<string> */
    private static function words(?string $search, bool $split): array
    {
        if ($search === null) {
            return [];
        }

        if (! $split) {
            return [$search];
        }

        $words = array_filter(str_getcsv((string) preg_replace('/(\s|\x{3164}|\x{1160})+/u', ' ', $search), separator: ' ', escape: '\\'), filled(...));

        return count($words) > 50 ? [$search] : array_values($words);
    }

    /** @param Builder<Model> $query */
    public function apply(Builder $query): void
    {
        if ($this->search === null && ! $this->columnSearchWords) {
            return;
        }

        $scope = clone $query;

        foreach ($this->columnSearchWords as $name => $words) {
            $this->matchWords($query, $scope, $words, $this->individual[$name]);
        }

        if ($this->search !== null && $this->using !== null) {
            $this->matchWords($query, $scope, [$this->search], [$this->using]);

            return;
        }

        $this->matchWords($query, $scope, $this->searchWords, $this->global);
    }

    /**
     * @param  Builder<Model>  $query
     * @param  Builder<Model>  $scope
     * @param  list<string>  $words
     * @param  array<string | Closure>  $targets
     */
    private function matchWords(Builder $query, Builder $scope, array $words, array $targets): void
    {
        $operator = $query->getQuery()->getGrammar() instanceof PostgresGrammar ? 'ilike' : 'like';

        foreach ($words as $word) {
            $pattern = '%' . strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_', '[' => '![']) . '%';
            $query->where(function (Builder $query) use ($scope, $targets, $operator, $pattern, $word): void {
                $value = $query->getQuery()->raw("? escape '!'");

                foreach ($targets as $target) {
                    if ($target instanceof Closure) {
                        $key = $scope->getModel()->getQualifiedKeyName();
                        // Keep Eloquent extensions like `onlyTrashed()` without copying earlier alternatives.
                        $matches = (clone $query)->setQuery($query->getQuery()->forNestedWhere());
                        // @phpstan-ignore filament.directQuery (The authorized list supplies the constraints, including for reads in the callback.)
                        $matches->withoutGlobalScopes()->withGlobalScope('filament.search', static function (Builder $query) use ($scope, $key): void {
                            $query->whereIn($key, (clone $scope)->reorder()->select($key));
                        });
                        $target($matches, $word);
                        // @phpstan-ignore filament.directQuery (The outer list already enforces this scope.)
                        $conditions = $matches->withoutGlobalScope('filament.search')->toBase();

                        if ($conditions->wheres || $conditions->joins || $conditions->havings) {
                            $query->orWhereIn($key, $conditions->reorder()->select($key));
                        }

                        continue;
                    }

                    if (isset($this->related[$target])) {
                        $related = ($this->related[$target])();
                        $grammar = $query->getQuery()->getGrammar();
                        $type = match (true) {
                            $grammar instanceof MySqlGrammar => 'char',
                            $grammar instanceof SqlServerGrammar => 'nvarchar(max)',
                            default => 'text',
                        };

                        if (! isset($this->aggregateColumns[$target]) && $related->getQuery()->limit === null) {
                            /** @var literal-string $field Grammar-quoted identifier from the readable relationship. */
                            $field = $grammar->wrap($related->qualifyColumn(Str::after($target, '.')));
                            $query->orWhereExists($related->whereRaw("cast({$field} as {$type}) {$operator} ? escape '!'", [$pattern]));
                        } else {
                            $scalar = $related->toBase();
                            /** @var literal-string $sql Compiled subquery with separate parameter bindings. */
                            $sql = $scalar->toSql();
                            $query->orWhereRaw("cast(({$sql}) as {$type}) {$operator} ? escape '!'", [...$scalar->getBindings(), $pattern]);
                        }

                        continue;
                    }

                    $query->orWhere($query->qualifyColumn($target), $operator, $value);
                    $query->getQuery()->addBinding($pattern);
                }
            });
        }
    }
}
