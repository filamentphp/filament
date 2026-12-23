<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Forms\FormState;
use Filament\History\Change;
use Filament\Persistence\ModelPersistence;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Tree;
use Filament\Subject\SubjectScope;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** @internal */
class CreateRecord
{
    public Model $record;

    /** @param array<string, true> $submitted */
    public function __construct(
        private FormState $source,
        private Tree $tree,
        private array $submitted,
    ) {}

    /** @param array<string, mixed> $data */
    public function __invoke(Resource $resource, Context $context, Schema $schema, array $data, ?Closure $using): Model
    {
        $model = $resource->getModel();
        $mapping = ModelPersistence::make()->withModel($model)->withSchema($schema)
            ->authorizeUsing($resource->getCreateAuthorizationResponse(...));

        if ($using !== null) {
            $mapping->saveUsing($using);
        } else {
            foreach (array_diff_key($data, $context->state->all()) as $column => $value) {
                $mapping->value($column, $value);
            }
        }

        $mapping->validate();
        $writing = $context->withSubjectScope(new SubjectScope($model, null, null))->at(new FormState($data))->writingSubjects();
        // The signed-in user submitted the create form, like any panel form save.
        $mapping->save($writing, $this->source, $this->tree, $this->submitted, Change::make('panel')->performedBy(Context::currentUser()));
        $record = $writing->getSubject($model);
        if (! $record instanceof Model) {
            throw new LogicException('Creation requires a saved record.');
        }

        return $this->record = $record;
    }
}
