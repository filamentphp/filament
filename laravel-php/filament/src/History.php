<?php

namespace Filament;

use Filament\Collaboration\Audience;
use Filament\History\Change;
use Filament\History\CurrentChange;
use Filament\History\RecordHistory;
use Filament\History\RecoveryChange;
use Filament\History\Tracking;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use LogicException;
use WeakMap;

#[Singleton]
class History
{
    /** @var array<class-string<Model>, Tracking> */
    protected array $models = [];

    public static function record(string $resource): RecordHistory
    {
        return app(RecordHistory::class, ['resource' => $resource]);
    }

    /** @param class-string<Model> $model */
    public function observe(string $model, Tracking $tracking): static
    {
        if (! isset($this->models[$model])) {
            Event::listen("eloquent.created: {$model}", function (Model $record): void {
                $created = $this->snapshot($record);

                if ($created) {
                    $this->reportChange($created, [], $created->getRawOriginal());
                }
            });

            // Eloquent can retain rolled-back values or an unsaved primary key on the instance.
            foreach (['updating' => 'updated', 'deleting' => 'deleted'] as $start => $end) {
                $snapshots = new WeakMap;
                Event::listen("eloquent.{$start}: {$model}", function (Model $record) use ($snapshots): void {
                    $snapshots[$record] = $this->snapshot($record);
                });
                Event::listen("eloquent.{$end}: {$model}", function (Model $record) use ($snapshots, $end): void {
                    $snapshot = $snapshots[$record] ?? null;
                    unset($snapshots[$record]);

                    if (! $snapshot instanceof Model) {
                        return;
                    }

                    $after = $this->snapshot($snapshot);

                    if ($after || $end === 'deleted') {
                        $this->reportChange($after ?? $snapshot, $snapshot->getRawOriginal(), $after?->getRawOriginal() ?? []);
                    }
                });
            }
        }

        $this->models[$model] = $tracking;

        return $this;
    }

    protected function snapshot(Model $record): ?Model
    {
        if (app(CurrentChange::class)->change instanceof RecoveryChange) {
            // @phpstan-ignore filament.directQuery (Read the locked version of the observed record, not an earlier transaction snapshot.)
            $query = $record->newQueryWithoutScopes()->whereKey($record->getRawOriginal($record->getKeyName()) ?? $record->getKey());
            $query->lockForUpdate();

            return $query->first();
        }

        // @phpstan-ignore filament.directQuery (Use the exact key and connection of the Eloquent write, including outside a panel.)
        return $record->fresh();
    }

    /** @param class-string<Model> $model */
    public function getTracking(string $model): ?Tracking
    {
        return $this->models[$model] ?? null;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function reportChange(Model $record, array $before, array $after): void
    {
        $tracking = $this->getTracking($record::class) ?? throw new LogicException('Register history tracking before reporting a change.');
        $change = app(CurrentChange::class)->change;

        if ($change instanceof RecoveryChange) {
            abort_if(++$change->reports > 1, 422);
        }

        if (! $tracking->shouldTrack($record)) {
            return;
        }

        $fields = [];

        foreach ($tracking->getFields() as $name) {
            $hadValue = array_key_exists($name, $before);
            $hasValue = array_key_exists($name, $after);

            if ($hadValue === $hasValue && (! $hadValue || $before[$name] === $after[$name])) {
                continue;
            }

            $field = ['name' => $name];

            if (! in_array($name, $tracking->getFieldsWithoutValues(), true)) {
                if ($hadValue) {
                    $field['before'] = $before[$name];
                }

                if ($hasValue) {
                    $field['after'] = $after[$name];
                }
            }

            $fields[] = $field;
        }

        if ($fields === []) {
            return;
        }

        $change ??= Change::make('model');
        // Nested transactions can run their callbacks before earlier writes in the parent.
        $time = now();
        $entry = [
            'id' => (string) Str::ulid($time),
            'subject' => self::identity($record),
            'occurred_at' => $time->toISOString(),
            'payload' => json_encode([...$change->toArray(), 'fields' => $fields], JSON_THROW_ON_ERROR),
        ];
        $query = self::entries($record);

        // Signal live timelines only once the entry exists, even if the model's own signal arrives first.
        if ($change instanceof RecoveryChange) {
            $query->insert($entry);
            $change->entryId = $entry['id'];
            app(Realtime::class)->signalRecord($record);

            return;
        }

        AfterCommit::run($record, static function () use ($query, $entry, $record): void {
            $query->insert($entry);
            app(Realtime::class)->signalRecord($record);
        });
    }

    /** @internal */
    public static function identity(Model $record): string
    {
        // A reported deletion keeps its key after Eloquent marks it as missing.
        if (! $record->exists) {
            $record = clone $record;
            $record->exists = true;
        }

        $identity = Audience::recordIdentity($record) ?? throw new LogicException('History requires a persisted model key.');

        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }

    /** @internal */
    public static function entries(Model $record): Builder
    {
        // @phpstan-ignore filament.directQuery (The history table is scoped by the authorized record on its own connection.)
        return $record->getConnection()->table('filament_history')->where('subject', self::identity($record));
    }
}
