<?php

namespace Filament\Actions;

use Closure;
use Filament\Actions\Concerns\CanCustomizeProcess;
use Filament\Actions\View\ActionsIconAlias;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class ReplicateAction extends Action
{
    use CanCustomizeProcess;

    protected ?Closure $beforeReplicaSaved = null;

    /**
     * @var array<string> | Closure | null
     */
    protected array | Closure | null $excludedAttributes = null;

    protected ?Model $replica = null;

    protected ?Closure $mutateRecordDataUsing = null;

    public static function getDefaultName(): ?string
    {
        return 'replicate';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('filament-actions::replicate.single.label'));

        $this->modalHeading(static fn (ReplicateAction $action): string => __('filament-actions::replicate.single.modal.heading', ['label' => $action->getRecordTitle()]));

        $this->modalSubmitActionLabel(__('filament-actions::replicate.single.modal.actions.replicate.label'));

        $this->successNotificationTitle(__('filament-actions::replicate.single.notifications.replicated.title'));

        $this->fillForm(static function (ReplicateAction $action, Model $record): array {
            $data = Arr::except($record->attributesToArray(), $action->getExcludedAttributes() ?? []);

            if ($action->mutateRecordDataUsing instanceof Closure) {
                $data = $action->evaluate($action->mutateRecordDataUsing, ['data' => $data]);
            }

            return $data;
        });

        $this->action(static function (ReplicateAction $action) {
            $result = $action->process(static function (ReplicateAction $action, array $data, Model $record, ?Schema $schema): void {
                if ((! $schema) && blank($data) && $action->mutateRecordDataUsing instanceof Closure) {
                    $data = $action->evaluate(
                        $action->mutateRecordDataUsing,
                        ['data' => Arr::except($record->attributesToArray(), $action->getExcludedAttributes() ?? [])],
                    );
                }

                $action->replica = $record->replicate($action->getExcludedAttributes());

                $action->replica->fill($data);

                $action->callBeforeReplicaSaved();

                $action->replica->save();
            });

            try {
                return $result;
            } finally {
                $action->success();
            }
        });

        $this->tableIcon(FilamentIcon::resolve(ActionsIconAlias::REPLICATE_ACTION) ?? Heroicon::Square2Stack);
        $this->groupedIcon(FilamentIcon::resolve(ActionsIconAlias::REPLICATE_ACTION_GROUPED) ?? Heroicon::Square2Stack);
    }

    public function beforeReplicaSaved(?Closure $callback): static
    {
        $this->beforeReplicaSaved = $callback;

        return $this;
    }

    public function mutateRecordDataUsing(?Closure $callback): static
    {
        $this->mutateRecordDataUsing = $callback;

        return $this;
    }

    /**
     * @deprecated Use `after()` instead.
     */
    public function afterReplicaSaved(?Closure $callback): static
    {
        $this->after($callback);

        return $this;
    }

    /**
     * @param  array<string> | Closure | null  $attributes
     */
    public function excludeAttributes(array | Closure | null $attributes): static
    {
        $this->excludedAttributes = $attributes;

        return $this;
    }

    public function callBeforeReplicaSaved(): void
    {
        $this->evaluate($this->beforeReplicaSaved);
    }

    /**
     * @return array<string> | null
     */
    public function getExcludedAttributes(): ?array
    {
        return $this->evaluate($this->excludedAttributes);
    }

    public function getReplica(): ?Model
    {
        return $this->replica;
    }

    /**
     * @return array<mixed>
     */
    protected function resolveDefaultClosureDependencyForEvaluationByName(string $parameterName): array
    {
        return match ($parameterName) {
            'replica' => [$this->getReplica()],
            default => parent::resolveDefaultClosureDependencyForEvaluationByName($parameterName),
        };
    }

    public function getSchema(Schema $schema): ?Schema
    {
        // By default, the schema's model will be set to the original record that is being replicated.
        // However, since the schema is used to create a new replica, it is more appropriate to set
        // the schema's model to the replica model FQN instead. This ensures that it does not
        // behave as if the original record is edited instead of a new record being created.
        return parent::getSchema($schema)?->model($this->getModel());
    }
}
