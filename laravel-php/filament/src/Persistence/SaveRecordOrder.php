<?php

namespace Filament\Persistence;

use Filament\Subject\SubjectScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Grammars\MySqlGrammar;

/** @internal */
class SaveRecordOrder
{
    /** @param array{query: Builder<Model>, records: array<array-key, SubjectScope>, column: string, positions: array<array-key, int>} $data */
    public function __invoke(array $data): void
    {
        $changes = [];

        foreach ($data['records'] as $key => $subject) {
            $record = $subject->instance;
            assert($record instanceof Model);
            $position = $data['positions'][$key];

            if (! in_array($record->getRawOriginal($data['column']), [$position, (string) $position], true)) {
                $changes[$key] = $position;
            }
        }

        $model = $data['query']->getModel();
        $query = $data['query']->toBase();
        $primary = $model->getQualifiedKeyName();
        $key = $query->getGrammar()->wrap($primary);

        if ($query->getGrammar() instanceof MySqlGrammar) {
            // MySQL requires a materialized subquery when a list scope reads the update target.
            $listed = (clone $query)->reorder()->select($primary)->distinct();
            $keys = $query->newQuery()->fromSub($listed, 'filament_listed')->select($model->getKeyName());
            // @phpstan-ignore filament.directQuery (The materialized keys retain the complete tenant and list scope.)
            $query = $query->newQuery()->from($model->getTable())->whereIn($primary, $keys);
        }

        foreach (array_chunk($changes, 400, preserve_keys: true) as $chunk) {
            $keys = array_keys($chunk);
            $cases = implode(' ', array_map(static fn (int $position): string => "when ? then {$position}", $chunk));
            /** @var literal-string $expression Grammar-quoted identifier and integer positions, with bound record keys. */
            $expression = "case {$key} {$cases} end";
            $values = $query->newQuery()->selectRaw($expression, $keys);
            $updated = (clone $query)->whereIn($primary, $keys)->update([$data['column'] => $values]);
            abort_unless($updated === count($keys), 409);
        }
    }
}
