<?php

namespace Filament\Actions;

use Closure;
use Filament\Actions\Concerns\SavesRecords;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Heroicon;
use Filament\Inspection;
use Filament\Localization;
use Filament\Persistence\ModelPersistence;
use Filament\Resources\DataSource;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Filament\Schemas\Tree;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Arr;
use LogicException;

class EditAction extends RecordAction
{
    use SavesRecords;

    protected const string SOURCE_OPERATION = 'update';

    protected const string SUCCESS_TITLE_KEY = 'filament-actions::edit.single.notifications.saved.title';

    protected bool $requiresRecordLock = true;

    protected bool $refreshesRecord = true;

    protected ?Closure $mutateRecordDataUsing = null;

    public static function getDefaultName(): string
    {
        return 'edit';
    }

    public static function make(?string $key = null): static
    {
        return parent::make($key ?? static::getDefaultName())->action(SaveRecord::class)
            ->openFromUrl()
            ->label(static fn (): string => Localization::get('filament-actions::edit.single.label'))
            ->successNotificationTitle(static fn (): string => Localization::get(static::SUCCESS_TITLE_KEY));
    }

    public function mutateRecordDataUsing(?Closure $callback): static
    {
        $this->mutateRecordDataUsing = $callback;

        return $this;
    }

    /** @internal */
    public function ensureReceiptConfiguration(): void
    {
        // Both operations must start outside the edit comparison transaction.
        if ($this->approval !== null || $this->isRetryable()) {
            throw new LogicException('Edit actions cannot require approval or be retryable.');
        }
    }

    protected function inspectPolicy(Inspection $inspection): ?array
    {
        return $this->resource?->inspectAuthorization($inspection, 'update');
    }

    protected function writeSource(DataSource $source, ?Record $record, mixed $data, ?Model $tenant, ?Model $parentRecord): Record
    {
        return $source->update($record ?? abort(404), $this->formData($data), $tenant, $parentRecord);
    }

    protected function recordAccess(Model | Record | null $record): Response
    {
        if ($record === null || parent::recordAccess($record)->denied() || ($record instanceof Model && Resource::isRecordTrashed($record))) {
            return Response::denyAsNotFound(Localization::get('filament-actions::edit.single.unavailable'));
        }

        return $this->records()->authorization('update', $record);
    }

    /** @internal */
    public function getPageAuthorizationResponse(Context $context): Response
    {
        $record = $context->getSubject();
        $access = $this->recordAccess($record instanceof Model || $record instanceof Record ? $record : null);

        return $access->denied() ? $access : $this->getActionAuthorizationResponse($context);
    }

    protected function makeForm(string $key): Form
    {
        if ($this->resource?->getSource() !== null) {
            return $this->makeActionForm($key)->fillUsing(function (Context $context, Record $record): array {
                $data = [];
                $tree = new Tree($this->formSchema(), $context, $context->state);

                foreach ($this->sourceFields($tree, $record) as $path => $name) {
                    if (array_key_exists($name, $record->attributes)) {
                        Arr::set($data, $path, $record->attributes[$name]);
                    }
                }

                return $this->mutateFill($context, $this->formData($data));
            });
        }

        $mapping = ModelPersistence::make()->forActionEdit($this->records, $this->getActionAuthorizationResponse(...));

        if ($this->fillForm !== null || $this->mutateRecordDataUsing !== null || $this->pivotAttributes !== []) {
            $mapping->mutateDataBeforeFillUsing($this->mutateFill(...));
        }

        return $this->makeActionForm($key)->persistence($mapping)->protectAgainstConflicts();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function mutateFill(Context $context, array $data): array
    {
        if (is_array($this->fillForm)) {
            return $this->splitFormFill($this->fillForm)[0];
        }

        $data = $this->fillPivotData($context, $data);

        if ($this->fillForm !== null) {
            $context = $context->withSurfaceOwnerState();
        }

        $callback = $this->fillForm ?? $this->mutateRecordDataUsing;

        return $callback === null ? $data : $this->formData($this->evaluate($callback, $context, [
            'action' => $this, 'record' => $context->getSubject(), 'data' => $data,
        ]));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function fillPivotData(Context $context, array $data): array
    {
        $record = $context->getSubject();

        if ($this->pivotAttributes === [] || ! $record instanceof Model) {
            return $data;
        }

        $action = $this->forForm($context);
        $relationship = $action->parentRelationship?->resolve($action->records($context));

        if (! $relationship instanceof BelongsToMany) {
            throw new LogicException('Pivot attributes require a many-to-many relationship.');
        }

        // Fill only the values the caller may view, from the one link the action changes. Lock it while checking a save for conflicts.
        $pivot = $action->pivotLink($relationship, $record, lock: $context->editSnapshot?->locking === true);

        if ($pivot === null) {
            return $data;
        }

        $values = [];

        foreach ($this->pivotAttributes as $name => $case) {
            if ($case->getAttribute()->getViewAuthorizationResponse($relationship->getParent())->allowed()) {
                $values[$name] = $pivot->getAttribute($name);
            }
        }

        return $values === [] ? $data : [...$data, 'pivot' => $values];
    }

    public function getForm(): Form
    {
        return $this->makeForm($this->key ?? static::getDefaultName())->submitActionLabel(static fn (): string => Localization::get('filament-actions::edit.single.modal.actions.save.label'))
            ->subject(function (Context $context) {
                $action = $this->forForm($context);
                $bound = $action->bindSubjectContext($context, 'record');
                abort_unless($action->isAuthorized($bound), 404);

                return $bound->getSubject();
            });
    }

    /** @internal */
    public function getPageForm(): Form
    {
        return $this->makeForm($this->key ?? static::getDefaultName());
    }

    protected function resolveSurfaces(): array
    {
        if ($this->url !== null) {
            return [];
        }

        if ($this->records === null && $this->resource === null) {
            return $this->surfaces;
        }

        $form = $this->makeForm('form')->submitAction(false);
        $modal = $this->configuredModal()->withDefaultHeading(fn (Context $context): string => Localization::get('filament-actions::edit.single.modal.heading', ['label' => $this->getRecordTitle($context)]));

        $bindings = is_array($this->fillForm) ? $this->splitFormFill($this->fillForm)[1] : null;

        return [...$this->surfaces, 'modal' => $modal->lazy()->withSubmitForm($form, null, Localization::get('filament-actions::edit.single.modal.actions.save.label'), $bindings)];
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);

        if ($this->isInMenu && $this->icon === null) {
            $props['icon'] = Heroicon::PencilSquare->value;
        }

        return $props;
    }
}
