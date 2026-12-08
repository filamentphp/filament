<?php

namespace Filament\QueryBuilder\Constraints\TextConstraint\Operators;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\TextInput;
use Filament\QueryBuilder\Constraints\Operators\Operator;
use Filament\Schemas\Components\Component;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;

use function Filament\Support\apply_search_constraint;
use function Filament\Support\generate_search_pattern;
use function Filament\Support\generate_search_term_expression;

class StartsWithOperator extends Operator
{
    public function getName(): string
    {
        return 'startsWith';
    }

    public function getLabel(): string
    {
        return __(
            $this->isInverse() ?
                'filament-query-builder::query-builder.operators.text.starts_with.label.inverse' :
                'filament-query-builder::query-builder.operators.text.starts_with.label.direct',
        );
    }

    public function getSummary(): string
    {
        return __(
            $this->isInverse() ?
                'filament-query-builder::query-builder.operators.text.starts_with.summary.inverse' :
                'filament-query-builder::query-builder.operators.text.starts_with.summary.direct',
            [
                'attribute' => $this->getConstraint()->getAttributeLabel(),
                'text' => $this->getStringSetting('text'),
            ],
        );
    }

    /**
     * @return array<Component | Action | ActionGroup>
     */
    public function getFormSchema(): array
    {
        return [
            TextInput::make('text')
                ->label(__('filament-query-builder::query-builder.operators.text.form.text.label'))
                ->required()
                ->columnSpanFull(),
        ];
    }

    public function apply(Builder $query, string $qualifiedColumn): Builder
    {
        // Security: skip applying the constraint when the tampered setting is not a scalar string.
        $text = $this->getStringSetting('text');

        if ($text === null) {
            return $query;
        }

        /** @var Connection $databaseConnection */
        $databaseConnection = $query->getConnection();

        if ($databaseConnection->getDriverName() === 'pgsql') {
            if (preg_match("/->\s*(?:>|')/", $qualifiedColumn)) {
                // Preserve explicit PostgreSQL JSON paths instead of interpreting them as Laravel selectors.
                $jsonPath = '->' . str($qualifiedColumn)->after('->');
                $qualifiedColumn = $query->getQuery()->getGrammar()->wrap((string) str($qualifiedColumn)->before('->')) . $jsonPath;
            } else {
                $qualifiedColumn = $query->getQuery()->getGrammar()->wrap($qualifiedColumn);
            }

            $qualifiedColumn = new Expression("lower(({$qualifiedColumn})::text)");
            $text = generate_search_term_expression($text, isSearchForcedCaseInsensitive: true, databaseConnection: $databaseConnection);
        }

        return apply_search_constraint(
            $query,
            $qualifiedColumn,
            generate_search_pattern($text, hasLeadingWildcard: false, hasTrailingWildcard: true, databaseConnection: $databaseConnection),
            isInverse: $this->isInverse(),
        );
    }
}
