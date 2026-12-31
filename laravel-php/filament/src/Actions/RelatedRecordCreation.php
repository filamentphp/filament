<?php

namespace Filament\Actions;

use Closure;
use Filament\Persistence\SaveRejectedException;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;

/** @internal */
#[Singleton]
class RelatedRecordCreation
{
    /** @var array<class-string<Model>, list<array{Connection, string, mixed}> | null> */
    private array $inserts = [];

    /** @param class-string<Model> $model */
    public function run(string $model, Closure $using): Model
    {
        // `wasRecentlyCreated` stays true if another action returns the same instance later.
        if (! array_key_exists($model, $this->inserts)) {
            Event::listen("eloquent.created: {$model}", function (Model $record) use ($model): void {
                if (isset($this->inserts[$model])) {
                    $this->inserts[$model][] = $this->identity($record);
                }
            });
        }

        $previous = $this->inserts[$model] ?? null;
        $this->inserts[$model] = [];

        try {
            $saved = $using();

            if (! $saved instanceof $model || ! $this->wasInserted($saved)) {
                throw new SaveRejectedException('A related create action must return a new record.');
            }

            return $saved;
        } finally {
            $this->inserts[$model] = $previous;
        }
    }

    private function wasInserted(Model $record): bool
    {
        return in_array($this->identity($record), $this->inserts[$record::class] ?? [], true);
    }

    /** @return array{Connection, string, mixed} */
    private function identity(Model $record): array
    {
        return [$record->getConnection(), $record->getTable(), $record->getKey()];
    }
}
