<?php

namespace Filament\Forms\Components\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Auth\ModelAuthorization;
use Filament\Context;
use Filament\Expression;
use Filament\Localization;
use Filament\Persistence\ModelPersistence;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Slot;
use Filament\Subject\SubjectScope;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

trait ManagesOptions
{
    /** @var list<Component> | Schema | Closure(mixed ...): (list<Component> | Schema) | null */
    protected array | Schema | Closure | null $createOptionActionForm = null;

    /** @var list<Component> | Schema | Closure(mixed ...): (list<Component> | Schema) | null */
    protected array | Schema | Closure | null $editOptionActionForm = null;

    protected ?Closure $createOptionUsing = null;

    /** @var Closure(mixed ...): array<string, mixed> | null */
    protected ?Closure $fillEditOptionActionFormUsing = null;

    protected ?Closure $updateOptionUsing = null;

    protected ?Closure $modifyManageOptionActionsUsing = null;

    protected ?Closure $modifyCreateOptionActionUsing = null;

    protected ?Closure $modifyEditOptionActionUsing = null;

    /** @var string | Expression<string> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $createOptionModalHeading = null;

    /** @var string | Expression<string> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $editOptionModalHeading = null;

    /** @param list<Component> | Schema | Closure | null $schema */
    public function createOptionForm(array | Schema | Closure | null $schema): static
    {
        $this->createOptionActionForm = $schema;

        return $this;
    }

    /** @param list<Component> | Schema | Closure | null $schema */
    public function editOptionForm(array | Schema | Closure | null $schema): static
    {
        $this->editOptionActionForm = $schema;

        return $this;
    }

    /** @param list<Component> | Schema | Closure | null $schema */
    public function manageOptionForm(array | Schema | Closure | null $schema): static
    {
        return $this->createOptionForm($schema)->editOptionForm($schema);
    }

    public function createOptionUsing(?Closure $callback): static
    {
        $this->createOptionUsing = $callback;

        return $this;
    }

    public function getCreateOptionUsing(): ?Closure
    {
        return $this->createOptionUsing;
    }

    public function fillEditOptionActionFormUsing(?Closure $callback): static
    {
        $this->fillEditOptionActionFormUsing = $callback;

        return $this;
    }

    public function updateOptionUsing(?Closure $callback): static
    {
        $this->updateOptionUsing = $callback;

        return $this;
    }

    public function getUpdateOptionUsing(): ?Closure
    {
        return $this->updateOptionUsing;
    }

    public function createOptionAction(?Closure $callback): static
    {
        $this->modifyCreateOptionActionUsing = $callback;

        return $this;
    }

    public function editOptionAction(?Closure $callback): static
    {
        $this->modifyEditOptionActionUsing = $callback;

        return $this;
    }

    public function manageOptionActions(?Closure $callback): static
    {
        $this->modifyManageOptionActionsUsing = $callback;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $heading */
    public function createOptionModalHeading(string | Expression | Closure | null $heading): static
    {
        $this->createOptionModalHeading = $heading;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $heading */
    public function editOptionModalHeading(string | Expression | Closure | null $heading): static
    {
        $this->editOptionModalHeading = $heading;

        return $this;
    }

    public function getCreateOptionModalHeading(Context $context): ?string
    {
        return $this->evaluate($this->createOptionModalHeading, $context);
    }

    public function getEditOptionModalHeading(Context $context): ?string
    {
        return $this->evaluate($this->editOptionModalHeading, $context);
    }

    public function hasCreateOptionActionFormSchema(): bool
    {
        return (bool) $this->createOptionActionForm;
    }

    public function hasEditOptionActionFormSchema(): bool
    {
        return (bool) $this->editOptionActionForm;
    }

    public function validateFixedSchema(): void
    {
        foreach ([$this->createOptionActionForm, $this->editOptionActionForm] as $form) {
            if (is_array($form) || $form instanceof Schema) {
                Schema::validate($form);
            }
        }
    }

    public function isLive(Context $context): bool
    {
        // The available actions depend on the current selection.
        return $this->hasEditOptionActionFormSchema() || ($this->hasCreateOptionActionFormSchema() && $this->isMultiple($context)) || parent::isLive($context);
    }

    public function getSlots(): array
    {
        $slots = parent::getSlots();

        if (! $this->hasCreateOptionActionFormSchema() && ! $this->hasEditOptionActionFormSchema()) {
            return $slots;
        }

        $suffix = $this->slots['suffixActions'] ?? null;
        $index = $suffix === null ? count($slots) : array_search($suffix, $slots, true);
        $slot = $suffix === null ? app(Slot::class, ['name' => 'suffixActions', 'owner' => $this])
            ->key($this->getActionSlotKey('suffixActions'))->smallActionTriggers()->statePath('') : clone $suffix;
        $slot->appendActions(fn (Context $context): array => array_values(array_filter([
            $this->getCreateOptionAction($context->at(clone $context->state, $context->getContainer())),
            $this->getEditOptionAction($context),
        ])));
        $slots[$index] = $slot;

        return array_values($slots);
    }

    public function getCreateOptionActionName(): string
    {
        return 'createOption';
    }

    public function getEditOptionActionName(): string
    {
        return 'editOption';
    }

    public function getCreateOptionAction(Context $context): ?Action
    {
        if (! $this->hasCreateOptionActionFormSchema() || ($this->getDisabledExpression() === null && $this->isDisabled($context))) {
            return null;
        }

        if ($this->hasRelationship() && ModelAuthorization::inspect('create', $this->getOptionRelationship($context, $this->optionParent($context))->getRelated()::class, callback: null)->denied()) {
            return null;
        }

        $modal = Modal::make()
            ->heading($this->getCreateOptionModalHeading($context) ?? Localization::get('filament-forms::components.select.actions.create_option.modal.heading'))
            ->submitActionLabel(Localization::get('filament-forms::components.select.actions.create_option.modal.actions.create.label'));

        if ($this->isMultiple($context)) {
            $limit = $this->getMaxItems($context) ?? PHP_INT_MAX;

            if ($this->searchesServer()) {
                $limit = min($limit, static::MAX_LABELS);
            }

            if (count($this->toMultiple($context->get($this->getName()))) >= $limit) {
                return null;
            }

            $modal->extraFooterActions([
                Action::make('createAnother')
                    ->label(Localization::get('filament-forms::components.select.actions.create_option.modal.actions.create_another.label'))
                    ->submit()->resetFormAfterSubmit(),
            ]);
        }

        $action = Action::make($this->getCreateOptionActionName())
            ->label(Localization::get('filament-forms::components.select.actions.create_option.label'))->color('gray')->icon('forms::components.select.actions.create-option')
            ->modal($modal)
            ->schema(fn (Context $context): Schema => $this->getCreateOptionActionForm($context->forComponent($this), Schema::make()))
            ->action(function (Context $context, array $data): void {
                $schema = $context->actionForm['schema'] ?? null;
                $scope = $context->forComponent($this);
                $callback = $this->getCreateOptionUsing();
                $key = $callback === null
                    ? $this->saveRelationshipOption($scope)
                    : $this->evaluate($callback, $scope, ['data' => $data, 'schema' => $schema, 'form' => $schema]);

                if ((! is_int($key) && ! is_string($key)) || $key === '') {
                    throw new LogicException('createOptionUsing() must return a non-empty string or integer key.');
                }

                $value = $this->isMultiple($scope) ? [...$this->toMultiple($scope->get($this->getName())), (string) $key] : (string) $key;
                $scope->set($this->getName(), $this->toBrowser($scope, $value));
            });

        return $this->configureOptionAction($context, $action, $this->modifyCreateOptionActionUsing);
    }

    public function getEditOptionAction(Context $context): ?Action
    {
        if (! $this->hasEditOptionActionFormSchema() || $this->isMultiple($context) || ($this->getDisabledExpression() === null && $this->isDisabled($context))) {
            return null;
        }

        $value = $context->getString($this->getName());

        if ($value === '' || ! isset($this->getEnabledLabels($this->resolveOptions($context, [$value]))[$value])) {
            return null;
        }

        $cases = $this->getEnumValues($context);

        if ($cases !== null && ! in_array($value, $cases, true)) {
            return null;
        }

        $record = null;

        if ($this->hasRelationship()) {
            $record = $this->editableOption($context, $value);

            if ($record === null || ModelAuthorization::inspect('update', $record, callback: null)->denied()) {
                return null;
            }
        }

        $action = Action::make($this->getEditOptionActionName())
            ->label(Localization::get('filament-forms::components.select.actions.edit_option.label'))->color('gray')->icon('forms::components.select.actions.edit-option')
            ->modal(Modal::make()
                ->heading($this->getEditOptionModalHeading($context) ?? Localization::get('filament-forms::components.select.actions.edit_option.modal.heading'))
                ->submitActionLabel(Localization::get('filament-forms::components.select.actions.edit_option.modal.actions.save.label')))
            ->schema(fn (Context $context): Schema => $this->getEditOptionActionForm($context->forComponent($this), Schema::make()))
            ->fillForm(function (Context $context, Schema $schema) use ($record): array {
                $scope = $context->forComponent($this);

                if ($record === null || $this->fillEditOptionActionFormUsing !== null) {
                    return $this->getEditOptionActionFormData($scope) ?? [];
                }

                return $this->optionPersistence($record)->withSchema($schema)
                    ->load($scope->withSubjectScope(new SubjectScope($record::class, $record)));
            })
            ->action(function (Context $context, array $data) use ($value): void {
                if (($callback = $this->getUpdateOptionUsing()) === null) {
                    $this->saveRelationshipOption($context->forComponent($this), $value);

                    return;
                }
                $schema = $context->actionForm['schema'] ?? null;
                $this->evaluate($callback, $context->forComponent($this), ['value' => $value, 'data' => $data, 'schema' => $schema, 'form' => $schema]);
            });

        return $this->configureOptionAction($context, $action, $this->modifyEditOptionActionUsing, $value)
            ->modal(static fn (Modal $modal): Modal => $modal->key('editOption:' . $value));
    }

    private function editableOption(Context $context, string $value, bool $lock = false): ?Model
    {
        $relationship = $this->getOptionRelationship($context, $this->optionParent($context));

        if (! $relationship instanceof BelongsTo) {
            return null;
        }

        $key = $relationship->getOwnerKeyName();
        $query = $this->getRelationshipOptionsQuery($context, $relationship, forLookup: true);
        $query->withGlobalScope('filament_edit', static fn (Builder $query) => $query->where($query->qualifyColumn($key), $value));
        $query->addSelect($query->qualifyColumn('*'));

        if ($lock) {
            $query->lockForUpdate();
        }

        $record = $query->first();
        $id = $record?->getRawOriginal($key);

        return $record !== null && (is_string($id) || is_int($id)) && (string) $id === $value && $this->canUseOption($context, $record) ? $record : null;
    }

    private function optionPersistence(Model $record): ModelPersistence
    {
        return ModelPersistence::make()->withModel($record::class)
            ->authorizeUsing(static fn (): Response => $record->exists ? ModelAuthorization::inspect('update', $record, callback: null) : ModelAuthorization::inspect('create', $record::class, callback: null));
    }

    private function saveRelationshipOption(Context $context, ?string $value = null): string | int
    {
        if (! $this->hasRelationship()) {
            throw new LogicException($value === null ? 'Set createOptionUsing() to create a select option.' : 'Set updateOptionUsing() to edit a select option.');
        }

        $relationship = $this->getOptionRelationship($context, $this->optionParent($context));
        $related = $relationship->getRelated();
        $key = $relationship instanceof BelongsTo ? $relationship->getOwnerKeyName() : $relationship->getRelatedKeyName();

        if ($related->getConnection() !== app($related::class)->getConnection()) {
            throw new LogicException('Automatic option writes require the related model’s own database connection.');
        }

        return $related->getConnection()->transaction(function () use ($context, $value, $related, $key, $relationship): string | int {
            $record = $value === null ? $related : ($this->editableOption($context, $value, lock: true) ?? abort(404));
            $target = $context->withSubjectScope(new SubjectScope($related::class, $value === null ? null : $record))->writingSubjects();
            $target->editSnapshot = null;
            $save = $context->actionForm['save'] ?? throw new LogicException('Missing option form submission.');
            $save($this->optionPersistence($record), $target);
            $selected = $target->getSubject($related::class)?->getRawOriginal($key);

            if ((! is_int($selected) && ! is_string($selected)) || ($value !== null && (string) $selected !== $value)) {
                abort(403);
            }
            $this->getAuthorizedOptionKeys($context, $relationship, $relationship instanceof BelongsTo ? $selected : [$selected], $this->getName());
            abort_unless(isset($this->getEnabledLabels($this->resolveOptions($context, [(string) $selected]))[$selected]), 403);

            return $selected;
        });
    }

    protected function configureOptionAction(Context $context, Action $action, ?Closure $callback, ?string $value = null): Action
    {
        foreach ([$this->modifyManageOptionActionsUsing, $callback] as $configure) {
            if ($configure === null) {
                continue;
            }

            $scope = $context->at(clone $context->state, $context->getContainer());
            $result = $this->evaluate($configure, $scope, ['action' => $action, 'value' => $value]);

            if ($result !== null && ! $result instanceof Action) {
                throw new LogicException('An option action callback must return an action or nothing.');
            }

            $action = $result ?? $action;
        }

        return $action->requiresEnabledOwner();
    }

    public function getCreateOptionActionForm(Context $context, Schema $schema): Schema
    {
        return Schema::from($this->evaluate($this->createOptionActionForm, $context, ['schema' => $schema, 'form' => $schema]) ?? []);
    }

    public function getEditOptionActionForm(Context $context, Schema $schema): Schema
    {
        return Schema::from($this->evaluate($this->editOptionActionForm, $context, ['schema' => $schema, 'form' => $schema, 'value' => $context->get($this->getName())]) ?? []);
    }

    /** @return array<string, mixed> | null */
    public function getEditOptionActionFormData(Context $context): ?array
    {
        return $this->evaluate($this->fillEditOptionActionFormUsing, $context, ['value' => $context->get($this->getName())]);
    }
}
