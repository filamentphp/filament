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
use Filament\Panel;
use Filament\Resources\DataSource;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Record;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Tree;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class CreateAction extends ResourceAction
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
            ->label(static fn (CreateAction $action): string => Localization::get('filament-actions::create.single.label', ['label' => $action->resource()->getModelLabel()]))
            ->successNotificationTitle(static fn (): string => Localization::get(static::SUCCESS_TITLE_KEY));
    }

    protected function inspectPolicy(Inspection $inspection): ?array
    {
        return $this->resource?->inspectAuthorization($inspection, 'create');
    }

    protected function writeSource(DataSource $source, ?Record $record, mixed $data, ?Model $tenant): Record
    {
        return $source->create($this->formData($data), $tenant);
    }

    protected function resourceAuthorizationResponse(Resource $resource, Model | Record | null $record): Response
    {
        return $resource->getCreateAuthorizationResponse();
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
        return $this->makeActionForm($key)->hidden(fn (Context $context): bool => ! $this->isAuthorized($context));
    }

    private function prepareRepeat(Context $context): ?Closure
    {
        if (($context->getArguments()['another'] ?? false) !== true) {
            return null;
        }

        abort_unless($this->evaluateBoolean($this->canCreateAnother, $context), 403);

        return $this->preservedValues(...);
    }

    /** @internal */
    public function forListPage(Resource $resource): static
    {
        if ($this->resource !== $resource || ($this->getRegistration()[1] ?? null) !== 'create' || ! (($resource->getPages()['create'] ?? null) instanceof CreateRecord)) {
            return $this;
        }

        $link = clone $this;
        $link->url = static fn (): string => $resource->getUrl('create');

        return $link;
    }

    protected function hasModal(): bool
    {
        return $this->url === null;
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

        $resource = $this->resource();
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
    public function getPageForm(): Form
    {
        if ($this->approval !== null) {
            throw new LogicException('A create page cannot run an action that requires approval.');
        }

        $resource = $this->resource();
        $action = clone $this;
        $action->isRetryable = $resource->getSource() === null;
        $action->authorizeResultUsing ??= $resource->getCreateAuthorizationResponse(...);
        $action->redirect ??= static function (Context $context, Model | Record $record) use ($resource): ?string {
            $panel = Panel::fromRequest(request());

            if ($record instanceof Model && $resource->hasPage('edit')) {
                $page = $panel->getResourcePage($resource, 'edit');

                if ($page instanceof EditRecord && ($fresh = $page->resolveAccessibleRecord($context, $record)) !== null) {
                    return $resource->getUrl('edit', ['record' => $fresh]);
                }
            }

            return $resource->getAccessibleIndexUrl($context);
        };
        $cancel = null;

        if ($resource->hasPage('index')) {
            $index = static fn (): string => $resource->getUrl();
            $cancel = Action::make('cancel')->label(static fn (): string => Localization::get('filament-panels::resources/pages/create-record.form.actions.cancel.label'))->color('gray')
                ->visible(static fn (Context $context): bool => $resource->getAccessibleIndexUrl($context) !== null)
                ->url($index);
        }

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
