<?php

namespace Filament\Resources\Concerns;

use Closure;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Enums\PaginationMode;
use LogicException;

trait SummarizesRecords
{
    /** @var array<string, array{string, Summarizer}> */
    protected array $summarizers = [];

    protected bool | Closure | null $hasPageSummary = null;

    protected bool | Closure | null $hasAllTableSummary = null;

    /**
     * Adds summaries of an attribute. A summarizer replaces an earlier one with the same ID.
     *
     * @param  Summarizer | list<Summarizer>  $summarizers
     */
    public function summarize(string $attribute, Summarizer | array $summarizers): static
    {
        if (blank($attribute)) {
            throw new LogicException('Expected an attribute to summarize.');
        }

        foreach (is_array($summarizers) ? $summarizers : [$summarizers] as $summarizer) {
            $id = $summarizer->getId() ?? $summarizer->getDefaultId($attribute);

            // PHP would turn an all-digit ID into an integer array key.
            if (! preg_match('/\A(?!\d+\z)[a-zA-Z0-9][a-zA-Z0-9_-]*\z/D', $id)) {
                throw new LogicException("Summary IDs may contain only letters, numbers, underscores and hyphens, and not only digits: [{$id}].");
            }

            $this->summarizers[$id] = [$attribute, $summarizer];
        }

        return $this;
    }

    /**
     * Chooses whether the current page and all matching records have summaries. Pass `null` to inherit the default: both with numbered pagination, and only the page with simple or cursor pagination, which don't count every record.
     */
    public function summaries(bool | Closure | null $pageCondition = null, bool | Closure | null $allTableCondition = null): static
    {
        $this->hasPageSummary = $pageCondition;
        $this->hasAllTableSummary = $allTableCondition;

        return $this;
    }

    /** @return array<string, array{string, Summarizer}> */
    public function getSummarizers(): array
    {
        $summarizers = $this->defaults?->getSummarizers() ?? [];

        foreach ($this->summarizers as $id => $summarizer) {
            unset($summarizers[$id]);
            $summarizers[$id] = $summarizer;
        }

        return $summarizers;
    }

    public function hasPageSummary(): bool
    {
        $isEnabled = $this->getSummaryCondition('hasPageSummary') ?? true;

        return $this->isNarrowed ? ($isEnabled && ($this->defaults?->hasPageSummary() ?? true)) : $isEnabled;
    }

    public function hasAllTableSummary(): bool
    {
        // Simple and cursor pagination avoid reading every matching record unless the list asks for it.
        $isEnabled = $this->getSummaryCondition('hasAllTableSummary') ?? ($this->getPaginationMode() === PaginationMode::Default);

        return $this->isNarrowed ? ($isEnabled && ($this->defaults?->hasAllTableSummary() ?? true)) : $isEnabled;
    }

    /** @param 'hasPageSummary' | 'hasAllTableSummary' $property */
    private function getSummaryCondition(string $property): ?bool
    {
        $condition = $this->{$property};

        if ($condition === null) {
            return $this->isNarrowed ? null : $this->defaults?->getSummaryCondition($property);
        }

        return (bool) ($condition instanceof Closure ? $this->evaluate($condition) : $condition);
    }
}
