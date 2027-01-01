<?php

namespace Filament\Actions;

use Closure;
use Filament\Actions\Concerns\SavesRecords;
use Filament\Context;
use Filament\Expression;
use Filament\Expression\Operand;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\FormState;
use Filament\Heroicon;
use Filament\Inspection;
use Filament\Localization;
use Filament\Resources\DataSource;
use Filament\Resources\Record;
use Filament\Schema;
use Filament\Schemas\Tree;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class CreateAction extends RecordAction
{
    use SavesRecords;

    protected const string SOURCE_OPERATION = 'create';

    protected const string SUCCESS_TITLE_KEY = 'filament-actions::create.single.notifications.created.title';

    protected bool | Expression | Closure $canCreateAnother = true;

    protected ?Closure $modifyCreateAnotherActionUsing = null;

    /** @var list<string> | Closure | null */
    protected array | Closure | null $preserve = null;

    public static function getDefaultName(): string
    {
        return 'create';
    }

    public static function make(?string $key = null): static
    {
        return parent::make($key ?? static::getDefaultName())->action(SaveRecord::class)
            ->openFromUrl()
            ->label(static fn (CreateAction $action): string => Localization::get('filament-actions::create.single.label', ['label' => $action->records()->getModelLabel()]))
            ->successNotificationTitle(static fn (): string => Localization::get(static::SUCCESS_TITLE_KEY));
    }

    protected function inspectPolicy(Inspection $inspection): ?array
    {
        return $this->resource?->inspectAuthorization($inspection, 'create');
    }

    protected function writeSource(DataSource $source, ?Record $record, mixed $data, ?Model $tenant, ?Model $parentRecord): Record
    {
        return $source->create($this->formData($data), $tenant, $parentRecord);
    }

    protected function recordAccess(Model | Record | null $record): Response
    {
        return $this->records()->authorization('create');
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function createAnother(bool | Expression | Closure $condition = true): static
    {
        $this->canCreateAnother = $condition;

        return $this;
    }

    public function createAnotherAction(Closure $callback): static
    {
        $this->modifyCreateAnotherActionUsing = $callback;

        return $this;
    }

    /** @param list<string> | Closure | null $fields */
    public function preserveFormDataWhenCreatingAnother(array | Closure | null $fields): static
    {
        $this->preserve = $fields;

        return $this;
    }

    public function getCreateAnotherAction(): ?Action
    {
        if ($this->canCreateAnother === false) {
            return null;
        }

        $action = Action::make('createAnother')->label(static fn (): string => Localization::get('filament-actions::create.single.modal.actions.create_another.label'))
            ->color('gray')
            ->submit()->arguments(['another' => true])
            ->resetFormAfterSubmit();

        if ($this->canCreateAnother instanceof Expression) {
            $action->visible($this->canCreateAnother);
        } elseif ($this->canCreateAnother instanceof Closure) {
            $action->visible(fn (Context $context): bool => $this->evaluateBoolean($this->canCreateAnother, $context));
        }

        return $action->configureFooterAction($this->modifyCreateAnotherActionUsing);
    }

    protected function makeForm(string $key): Form
    {
        return $this->makeActionForm($key)->hidden(fn (Context $context): bool => ! $this->forForm($context)->isAuthorized($context));
    }

    private function prepareRepeat(Context $context): ?Closure
    {
        if (($context->getArguments()['another'] ?? false) !== true) {
            return null;
        }

        abort_unless($this->evaluateBoolean($this->canCreateAnother, $context), 403);

        return $this->preservedValues(...);
    }

    /** @return array<string, Operand> | Closure(mixed ...): array<string, mixed> | null */
    private function fillCreateForm(Form $form): array | Closure | null
    {
        if (! is_array($this->fillForm)) {
            return $this->fillForm;
        }

        [$values, $bindings] = $this->splitFormFill($this->fillForm);
        $form->fillUsing(static fn (): array => $values);

        return $bindings;
    }

    protected function resolveSurfaces(): array
    {
        if (! $this->hasModal()) {
            return [];
        }

        if ($this->records === null && $this->resource === null) {
            return $this->surfaces;
        }

        $resource = $this->records();
        $form = $this->makeForm('form')->submitAction(false);
        $modal = $this->configuredModal()->withDefaultHeading(Localization::get('filament-actions::create.single.modal.heading', ['label' => $resource->getTitleCaseModelLabel()]));
        $fill = $this->fillCreateForm($form);

        return [...$this->surfaces, 'modal' => $modal->withSubmitForm($form, $this->getCreateAnotherAction(), Localization::get('filament-actions::create.single.modal.actions.create.label'), $fill)];
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);

        if ($this->isInMenu && $this->icon === null) {
            $props['icon'] = Heroicon::Plus->value;
        }

        return $props;
    }

    public function getForm(): Form
    {
        if ($this->isRetryable()) {
            throw new LogicException('Retryable create actions require a modal or slide-over.');
        }

        return $this->inlineForm('filament-actions::create.single.modal.actions.create.label');
    }

    /** @internal */
    public function getPageForm(Closure $redirect, ?Action $cancel): Form
    {
        if ($this->approval !== null) {
            throw new LogicException('A create page cannot run an action that requires approval.');
        }

        $action = clone $this;
        $action->isRetryable = $this->resource()->getSource() === null;
        $action->authorizeResultUsing ??= $this->resource()->getCreateAuthorizationResponse(...);
        $action->redirect ??= $redirect;

        $form = $action->inlineForm('filament-panels::resources/pages/create-record.form.actions.create.label', $cancel);

        if (! $action->isRetryable()) {
            return $form;
        }

        return $form->claimSubmissionUsing(static function (array $input, array $arguments) use ($action): ?ActionReceipt {
            abort_if(array_key_exists('approvalId', $arguments), 409);

            return $action->claimPageReceipt(null, ['state' => $input, 'arguments' => $arguments], $arguments['requestId'] ?? null);
        });
    }

    private function inlineForm(string $submitLabelKey, ?Action $cancel = null): Form
    {
        $form = $this->makeForm($this->key ?? static::getDefaultName())->submitActionLabel(static fn (): string => Localization::get($submitLabelKey));

        $fill = $this->fillCreateForm($form);

        if ($fill instanceof Closure) {
            $form->fillUsing(fn (Context $context): array => $this->evaluate($fill, $context));
        }

        $actions = array_values(array_filter([$this->getCreateAnotherAction(), $cancel]));

        return $actions === [] ? $form : $form->footer(Schema::start($actions));
    }

    /** @param array<string, mixed> $parameters */
    private function preservedValues(Context $context, Context $saved, array $parameters, FormState $source, Tree $tree): ?object
    {
        if ($this->preserve === null) {
            return null;
        }

        // A listed field keeps its submitted value, and a listed repeater keeps its rows.
        $listed = is_array($this->preserve) ? $this->preserve : null;
        $values = $listed === null ? new FormState($this->formData($this->evaluate($this->preserve, $saved, $parameters) ?? [])) : $source;
        $flat = $tree->flat($context, $values, includeHidden: true);
        $preserve = [];

        foreach ($tree->fields() as $entry) {
            if ($listed !== null && ! array_any($listed, static fn (string $root): bool => $entry->path === $root || str_starts_with($entry->path, $root . '.'))) {
                continue;
            }

            if (! $values->has($entry->path) || $entry->isHidden($context, $source)) {
                continue;
            }

            if (! $entry->component instanceof Field || ! $entry->component->canPreserveValue($entry->context($context, $source))) {
                continue;
            }
            $preserve[$entry->path] = $flat[$entry->path];
        }

        return (object) $preserve;
    }
}
