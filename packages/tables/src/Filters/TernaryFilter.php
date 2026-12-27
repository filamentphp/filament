<?php

namespace Filament\Tables\Filters;

use Closure;
use Filament\Forms\Components\Select;
use Illuminate\Database\Eloquent\Builder;

class TernaryFilter extends SelectFilter
{
    protected string | Closure | null $trueLabel = null;

    protected string | Closure | null $falseLabel = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->trueLabel(__('filament-forms::components.select.boolean.true'));
        $this->falseLabel(__('filament-forms::components.select.boolean.false'));
        $this->placeholder('-');

        $this->boolean();

        $this->indicateUsing(static function (TernaryFilter $filter, array $state): array {
            if (blank($state['value'] ?? null)) {
                return [];
            }

            $stateLabel = $state['value'] ?
                $filter->getTrueLabel() :
                $filter->getFalseLabel();

            $indicator = $filter->getIndicator();

            if (! $indicator instanceof Indicator) {
                $indicator = Indicator::make("{$indicator}: {$stateLabel}");
            }

            return [$indicator];
        });
    }

    public function trueLabel(string | Closure | null $trueLabel): static
    {
        $this->trueLabel = $trueLabel;

        return $this;
    }

    public function falseLabel(string | Closure | null $falseLabel): static
    {
        $this->falseLabel = $falseLabel;

        return $this;
    }

    public function getTrueLabel(): ?string
    {
        return $this->evaluate($this->trueLabel);
    }

    public function getFalseLabel(): ?string
    {
        return $this->evaluate($this->falseLabel);
    }

    public function getFormField(): Select
    {
        return parent::getFormField()
            ->boolean(
                trueLabel: $this->getTrueLabel(),
                falseLabel: $this->getFalseLabel(),
                placeholder: $this->getPlaceholder(),
            );
    }

    public function nullable(): static
    {
        $this->queries(
            true: static function (TernaryFilter $filter, Builder $query): Builder {
                if ($filter->hasRelationship()) {
                    return $query->whereRelation(
                        $filter->getRelationshipName(),
                        $filter->getRelationshipTitleAttribute(),
                        '!=',
                        null,
                    );
                }

                return $query->whereNotNull($query->qualifyColumn($filter->getAttribute()));
            },
            false: static function (TernaryFilter $filter, Builder $query): Builder {
                if ($filter->hasRelationship()) {
                    return $query->whereRelation(
                        $filter->getRelationshipName(),
                        $filter->getRelationshipTitleAttribute(),
                        null,
                    );
                }

                return $query->whereNull($query->qualifyColumn($filter->getAttribute()));
            },
        );

        return $this;
    }

    public function boolean(): static
    {
        $this->queries(
            true: static function (TernaryFilter $filter, Builder $query): Builder {
                if ($filter->hasRelationship()) {
                    return $query->whereRelation(
                        $filter->getRelationshipName(),
                        $filter->getRelationshipTitleAttribute(),
                        true,
                    );
                }

                return $query->where($query->qualifyColumn($filter->getAttribute()), true);
            },
            false: static function (TernaryFilter $filter, Builder $query): Builder {
                if ($filter->hasRelationship()) {
                    return $query->whereRelation(
                        $filter->getRelationshipName(),
                        $filter->getRelationshipTitleAttribute(),
                        false,
                    );
                }

                return $query->where($query->qualifyColumn($filter->getAttribute()), false);
            },
        );

        return $this;
    }

    public function queries(Closure $true, Closure $false, ?Closure $blank = null): static
    {
        $this->query(static function (TernaryFilter $filter, Builder $query, array $data) use ($blank, $false, $true) {
            $callback = blank($data['value'] ?? null)
                ? $blank
                : ($data['value'] ? $true : $false);

            if (! $callback instanceof Closure) {
                return $query;
            }

            return $filter->evaluate($callback, [
                'data' => $data,
                'query' => $query,
                'state' => $data,
            ]);
        });

        return $this;
    }

    public function getDefaultState(): mixed
    {
        $defaultState = $this->evaluate($this->defaultState);

        // Ensure that the default state is cast to an integer
        // so that it matches the value of a select option.
        if (is_bool($defaultState)) {
            $defaultState = $defaultState ? 1 : 0;
        }

        return $defaultState;
    }
}
