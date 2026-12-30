<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Forms\FormState;
use Filament\History\Change;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\SaveRejectedException;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Tree;
use Filament\Subject\SubjectScope;
use Illuminate\Database\Eloquent\Model;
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

    /** @param array<string, mixed> $data */
    public function __invoke(Resource $resource, Context $context, ?Schema $schema, array $data, ?Model $record, ?Closure $using): Model
    {
        $model = $resource->getModel();
        $mapping = ModelPersistence::make()->withModel($model)->withSchema($schema ?? Schema::make());

        if ($record === null) {
            $mapping->authorizeUsing($resource->getCreateAuthorizationResponse(...));
        } else {
            // Compare the action's mutation with the reconciled draft before writing relationships.
            $mapping->forResourceEdit($resource)->mutateDataBeforeSaveUsing(static fn (): array => $data);
        }

        if ($using !== null) {
            $mapping->saveUsing(static function () use ($using, $record): mixed {
                $saved = $using();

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
