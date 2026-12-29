<?php

namespace Filament\Resources\Filters;

use Closure;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Localization;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

class TrashedFilter extends Filter
{
    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $placeholder = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $trueLabel = null;

    /** @var string | Closure(mixed ...): (string | null) | null */
    protected string | Closure | null $falseLabel = null;

    public static function make(?string $name = null): static
    {
        return parent::make($name ?? static::getDefaultName())
            ->label(static fn (): string => Localization::get('filament-tables::table.filters.trashed.label'))
            ->placeholder(static fn (): string => Localization::get('filament-tables::table.filters.trashed.without_trashed'))
            ->trueLabel(static fn (): string => Localization::get('filament-tables::table.filters.trashed.with_trashed'))
            ->falseLabel(static fn (): string => Localization::get('filament-tables::table.filters.trashed.only_trashed'))
            ->default(null)
            ->form(static fn (TrashedFilter $filter): array => [$filter->getFormField()])
            ->query(static function (Builder $query, array $data): void {
                $model = $query->getModel();

                if (! method_exists($model, 'getQualifiedDeletedAtColumn') || ! is_string($column = $model->getQualifiedDeletedAtColumn())) {
                    throw new LogicException('`TrashedFilter` requires a model that uses `SoftDeletes`.');
                }

                match ($data['value'] ?? null) {
                    '1' => null,
                    '0' => $query->whereNotNull($column),
                    default => $query->whereNull($column),
                };
            });
    }

    public static function getDefaultName(): string
    {
        return 'trashed';
    }

    public function placeholder(string | Closure | null $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function getPlaceholder(): ?string
    {
        return $this->placeholder instanceof Closure ? $this->evaluate($this->placeholder, ['filter' => $this]) : $this->placeholder;
    }

    public function trueLabel(string | Closure | null $trueLabel): static
    {
        $this->trueLabel = $trueLabel;

        return $this;
    }

    public function getTrueLabel(): ?string
    {
        return $this->trueLabel instanceof Closure ? $this->evaluate($this->trueLabel, ['filter' => $this]) : $this->trueLabel;
    }

    public function falseLabel(string | Closure | null $falseLabel): static
    {
        $this->falseLabel = $falseLabel;

        return $this;
    }

    public function getFalseLabel(): ?string
    {
        return $this->falseLabel instanceof Closure ? $this->evaluate($this->falseLabel, ['filter' => $this]) : $this->falseLabel;
    }

    public function getFormField(): Field
    {
        $state = $this->getDefaultState();

        return $this->modifyFormField(Select::make('value')
            ->label($this->getLabel())
            ->placeholder($this->getPlaceholder())
            ->options([
                1 => $this->getTrueLabel() ?? Localization::get('filament-forms::components.select.boolean.true'),
                0 => $this->getFalseLabel() ?? Localization::get('filament-forms::components.select.boolean.false'),
            ])
            ->default($state === null ? null : (int) $state));
    }

    public function getIndicators(array $data): array
    {
        if ($this->indicator !== null || $this->indicateUsing !== null) {
            return parent::getIndicators($data);
        }

        return match ($data['value'] ?? null) {
            '1' => [Indicator::make($this->getTrueLabel() ?? Localization::get('filament-forms::components.select.boolean.true'))],
            '0' => [Indicator::make($this->getFalseLabel() ?? Localization::get('filament-forms::components.select.boolean.false'))],
            default => [],
        };
    }
}
