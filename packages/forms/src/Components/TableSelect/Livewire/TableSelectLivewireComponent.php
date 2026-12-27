<?php

namespace Filament\Forms\Components\TableSelect\Livewire;

use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Concerns\RestrictsFileUploadsToSchemaComponents;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Services\RelationshipJoiner;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Modelable;
use Livewire\Attributes\Reactive;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use LogicException;

class TableSelectLivewireComponent extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;
    use RestrictsFileUploadsToSchemaComponents;
    use WithoutUrlPagination;

    #[Locked]
    #[Reactive]
    public bool $isDisabled = false;

    #[Locked]
    public bool $shouldIgnoreRelatedRecords = false;

    #[Locked]
    public ?int $maxSelectableRecords = null;

    #[Locked]
    public ?string $model = null;

    #[Locked]
    public ?Model $record = null;

    #[Locked]
    public ?string $relationshipName = null;

    #[Locked]
    public string $tableConfiguration;

    /**
     * @var array<mixed>
     */
    #[Locked]
    public array $tableArguments = [];

    /**
     * @var string | array<string> | null
     */
    #[Modelable]
    public string | array | null $state = null;

    #[Unexposed]
    public function table(Table $table): Table
    {
        $tableConfiguration = base64_decode($this->tableConfiguration);

        if (! class_exists($tableConfiguration)) {
            throw new LogicException("Table configuration class [{$tableConfiguration}] does not exist.");
        }

        if (! method_exists($tableConfiguration, 'configure')) {
            throw new LogicException("Table configuration class [{$tableConfiguration}] does not have a [configure(Table \$table): Table] method.");
        }

        $tableConfiguration::configure($table);

        $table
            ->readOnly()
            ->selectable()
            ->trackDeselectedRecords(false)
            ->currentSelectionLivewireProperty('state')
            ->maxSelectableRecords(is_array($this->state) ? $this->maxSelectableRecords : 1)
            ->deselectAllRecordsWhenFiltered(false)
            ->disabledSelection($this->isDisabled)
            ->persistInSession(false)
            ->arguments($this->getTableArguments());

        if (filled($this->relationshipName)) {
            $table->query(function (): EloquentBuilder {
                $getRelationship = fn (): Relation => ($this->record ??= app($this->model))->{$this->relationshipName}();
                $relationship = $getRelationship();

                if (
                    ($relationship instanceof BelongsToMany) &&
                    $this->shouldIgnoreRelatedRecords
                ) {
                    // Native relationships may track their parent constraint to invert it themselves.
                    return app(RelationshipJoiner::class)->getUnattachedQuery($relationship);
                }

                $relationship = app(RelationshipJoiner::class)->getRelationshipWithoutConstraints($getRelationship);
                $relationshipQuery = app(RelationshipJoiner::class)->prepareQueryForNoConstraints($relationship);

                if (! ($relationship instanceof BelongsToMany)) {
                    return $relationshipQuery;
                }

                return app(RelationshipJoiner::class)->removeJoinForRelationship($relationshipQuery, $relationship);
            });
        }

        return $table;
    }

    /**
     * @return array<mixed>
     */
    #[Unexposed]
    public function getTableArguments(): array
    {
        return $this->tableArguments;
    }

    #[Unexposed]
    public function render(): string
    {
        return '{{ $this->table }}';
    }
}
