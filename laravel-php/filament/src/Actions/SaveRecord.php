<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Forms\FormState;
use Filament\History\Change;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\SaveRejectedException;
use Filament\Resources\Record;
use Filament\Schema;
use Filament\Schemas\Tree;
use Filament\Subject\SubjectScope;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** @internal */
class SaveRecord
{
    public Model | Record $record;

    public bool $committed = false;

    /** @param array<string, bool> $submitted */
    public function __construct(
        private readonly FormState $source,
        public readonly Tree $tree,
        private readonly array $submitted,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  HasMany<Model, Model> | BelongsToMany<Model, Model> | null  $relationship
     * @param  (Closure(Model): Model) | null  $prepare  Seeds a new model before form values are mapped.
     * @param  (Closure(Model): void) | null  $beforeCreate
     */
    public function __invoke(ActionRecords $records, Model $prototype, Context $context, ?Schema $schema, array $data, ?Model $record, ?Closure $using, HasMany | BelongsToMany | null $relationship = null, ?Closure $prepare = null, ?Closure $beforeCreate = null): Model
    {
        if ($relationship !== null && ($relationship->getRelated()->getConnection() !== $prototype->getConnection() || $relationship->getRelated()->getTable() !== $prototype->getTable())) {
            throw new LogicException('The relationship must use the action model table and connection.');
        }

        $model = $records->getModel();
        $mapping = ModelPersistence::make()->withModel($prototype)->withSchema($schema ?? Schema::make());

        if ($record === null && $prepare !== null) {
            $mapping->withNewRecord($prepare($prototype->newInstance()));
        }

        if ($record === null) {
            $mapping->authorizeUsing(static fn (): Response => $records->authorization('create'));
        } else {
            // Compare the action's mutation with the reconciled draft before writing relationships.
            $mapping->forActionEdit($records)->mutateDataBeforeSaveUsing(static fn (): array => $data);
        }

        if ($using !== null) {
            $mapping->saveUsing(static function () use ($using, $record, $relationship, $model): mixed {
                $saved = $relationship !== null && $record === null
                    ? app(RelatedRecordCreation::class)->run($model, $using)
                    : $using();

                if ($record !== null && ($saved === null || is_bool($saved))) {
                    if ($saved === false || $record->isDirty()) {
                        throw new SaveRejectedException('The model rejected the update.');
                    }

                    return $record;
                }

                return $saved;
            });
        } else {
            foreach ($schema === null ? $data : array_diff_key($data, $context->state->all()) as $column => $value) {
                $mapping->value($column, $value);
            }

            if ($record === null && ($relationship instanceof HasMany || $beforeCreate !== null)) {
                $mapping->createUsing(static function (Model $subject) use ($relationship, $beforeCreate): Model {
                    $beforeCreate?->__invoke($subject);
                    $saved = $relationship instanceof HasMany ? $relationship->save($subject) : $subject->save();

                    return $saved ? $subject : throw new SaveRejectedException('The model rejected the insert.');
                });
            }
        }

        $mapping->validate();
        $writing = $context->withSubjectScope(new SubjectScope($model, $record))->writingSubjects();

        if ($record === null) {
            $writing = $writing->at(new FormState($data));
        }
        $mapping->save($writing, $this->source, $this->tree, $this->submitted, Change::make($schema === null ? 'api' : 'panel')->performedBy(Context::currentUser()));
        $record = $writing->getSubject($model);

        if (! $record instanceof Model) {
            throw new LogicException('The action requires a saved record.');
        }

        return $this->record = $record;
    }
}
