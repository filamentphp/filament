<?php

namespace Filament\Actions;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\FormState;
use Filament\Heroicon;
use Filament\Inspection;
use Filament\Notifications\Notification;
use Filament\Persistence\AfterSaveException;
use Filament\Persistence\SaveRejectedException;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Tree;
use Filament\Subject\SubjectScope;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use LogicException;
use Throwable;

class CreateAction extends ResourceAction
{
    protected ?Closure $mutateDataUsing = null;

    protected bool | Expression | Closure $canCreateAnother = true;

    protected ?Closure $modifyCreateAnotherActionUsing = null;

    /** @var list<string> | Closure | null */
    protected array | Closure | null $preserve = null;

    protected ?Closure $beforeFormFilled = null;

    protected ?Closure $afterFormFilled = null;

    protected ?Closure $beforeFormValidated = null;

    protected ?Closure $afterFormValidated = null;

    private ?CreateRecord $submission = null;

    protected string | Expression | Closure | null $successNotificationTitle = 'Created';

    protected Notification | Closure | null $successNotification = null;

    protected string | Expression | Closure | null $redirect = null;

    public static function getDefaultName(): string
    {
        return 'create';
    }

    public static function make(?string $key = null): static
    {
        return parent::make($key ?? static::getDefaultName())->action(CreateRecord::class)
            ->label(static fn (CreateAction $action): string => 'New ' . $action->resource()->getModelLabel());
    }

    public function requiresConfirmation(bool | Expression | Closure $condition = true): static
    {
        throw new LogicException('Create actions always open their form, so they cannot require confirmation.');
    }

    public function bindRegistration(Closure $ensureRegistered, ?Resource $resource): static
    {
        parent::bindRegistration($ensureRegistered, $resource);
        $resource = $this->resource();
        $this->actionSchema ??= $resource->getForm();

        return $this;
    }

    protected function inspectPolicy(Inspection $inspection): ?array
    {
        return $this->resource?->inspectAuthorization($inspection, 'create');
    }

    protected function resourceAuthorizationResponse(Resource $resource, ?Model $record): Response
    {
        return $resource->getCreateAuthorizationResponse();
    }

    public function schema(array | Schema | Closure | null $components): static
    {
        return parent::schema($components ?? $this->resource?->getForm());
    }

    public function mutateDataUsing(?Closure $callback): static
    {
        $this->mutateDataUsing = $callback;

        return $this;
    }

    public function successNotification(Notification | Closure | null $notification): static
    {
        $this->successNotification = $notification;
        $this->successNotificationTitle = null;

        return $this;
    }

    public function successNotificationTitle(string | Expression | Closure | null $title): static
    {
        $this->successNotificationTitle = $title;
        $this->successNotification = null;

        return $this;
    }

    public function successRedirectUrl(string | Expression | Closure | null $url): static
    {
        $this->redirect = $url;

        return $this;
    }

    public function beforeFormFilled(?Closure $callback): static
    {
        $this->beforeFormFilled = $callback;

        return $this;
    }

    public function afterFormFilled(?Closure $callback): static
    {
        $this->afterFormFilled = $callback;

        return $this;
    }

    public function beforeFormValidated(?Closure $callback): static
    {
        $this->beforeFormValidated = $callback;

        return $this;
    }

    public function afterFormValidated(?Closure $callback): static
    {
        $this->afterFormValidated = $callback;

        return $this;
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

        $action = Action::make('createAnother')->label('Create & create another')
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

    protected function resolveSurfaces(): array
    {
        $resource = $this->resource();
        $form = $this->makeForm('form')->submitAction(false);
        $modal = $this->configuredModal()->withDefaultHeading('Create ' . $resource->getTitleCaseModelLabel());

        return [...$this->surfaces, 'modal' => $modal->withSubmitForm($form, $this->getCreateAnotherAction(), 'Create', $this->fillForm)];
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

        $form = $this->makeForm($this->key ?? static::getDefaultName())->submitActionLabel('Create');
        if ($this->fillForm !== null) {
            $form->fillUsing(fn (Context $context): array => $this->evaluate($this->fillForm, $context) ?? []);
        }
        $another = $this->getCreateAnotherAction();

        return $another === null ? $form : $form->footer(Schema::start([$another]));
    }

    private function formSchema(): Schema
    {
        if ($this->handler !== CreateRecord::class) {
            throw new LogicException('Use `using()` to customize how a create action saves the record.');
        }

        $schema = $this->actionSchema ?? $this->resource()->getForm();
        if (! $schema instanceof Schema) {
            throw new LogicException('A create form needs a fixed schema. Put dynamic fields inside a section.');
        }

        return $schema;
    }

    protected function makeForm(string $key): Form
    {
        return Form::make($key)->subject($this->resource()->getModel())->schema($this->formSchema())->successNotification(null)
            ->hidden(fn (Context $context): bool => ! $this->isAuthorized($context))
            ->submitActionUsing($this->submitForm(...), function (string $hook, Context $context): void {
                $callback = match ($hook) {
                    'beforeFormFilled' => $this->beforeFormFilled,
                    'afterFormFilled' => $this->afterFormFilled,
                    'beforeFormValidated' => $this->beforeFormValidated,
                    'afterFormValidated' => $this->afterFormValidated,
                    default => null,
                };
                $this->evaluate($callback, $context, ['action' => $this, 'data' => $context->state->all()]);
            });
    }

    /** @param array<string, true> $submitted */
    private function submitForm(Context $context, FormState $source, Tree $tree, array $submitted): ActionResult
    {
        $action = clone $this;
        $arguments = $context->getArguments();
        $another = ($arguments['another'] ?? false) === true;
        abort_if($another && ! $this->evaluateBoolean($this->canCreateAnother, $context), 403);
        $action->submission = app(CreateRecord::class, compact('source', 'tree', 'submitted'));
        $result = $action->execute($context, $arguments, $context->state->all());
        // Replaying a successful receipt doesn't run the handler or its effects again.
        if (! isset($action->submission->record)) {
            return new ActionResult(null, null);
        }

        try {
            $success = $action->successEffects($context, $action->submission->record, $source, $tree, $another);
        } catch (Throwable $exception) {
            throw new AfterSaveException('The record was created but its success feedback failed.', previous: $exception);
        }

        return new ActionResult(null, $result instanceof ActionResult ? $result->replacement : null, $success);
    }

    /** @return array{redirectUrl?: string, preserve?: object} */
    private function successEffects(Context $context, Model $record, FormState $source, Tree $tree, bool $another): array
    {
        $saved = $context->withSubjectScope(new SubjectScope($record::class, $record));
        $parameters = ['record' => $record, 'action' => $this, 'data' => $source->all()];
        $success = [];
        $title = $this->evaluate($this->successNotificationTitle, $saved, $parameters);
        $notification = (is_string($title) && filled($title)) ? Notification::make()->success()->title($title) : null;
        if ($this->successNotification !== null) {
            $notification = $this->evaluate($this->successNotification, $saved, [...$parameters, 'notification' => Notification::make()->success()->title('Created')]);
            if (! ($notification === null || $notification instanceof Notification)) {
                throw new LogicException('A success notification callback must return a notification or `null`.');
            }
        }
        if ($another && $this->preserve !== null) {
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
            $success['preserve'] = (object) $preserve;
        } elseif (! $another) {
            $url = $this->evaluate($this->redirect, $saved, $parameters);
            if (is_string($url) && filled($url)) {
                $success['redirectUrl'] = $url;
            }
        }

        $notification?->send();

        return $success;
    }

    protected function process(Context $context, array $parameters, bool &$started = false, ?ActionReceipt $receipt = null): Model
    {
        if ($this->submission !== null) {
            return $this->create($context, $this->submission, $parameters, $started);
        }

        $form = $this->makeForm('form')->submitActionUsing(function (Context $context, FormState $source, Tree $tree, array $submitted) use ($parameters, &$started): Model {
            return $this->create($context, app(CreateRecord::class, compact('source', 'tree', 'submitted')), [...$parameters, 'data' => $context->state->all()], $started);
        });

        $record = $form->submitOnce($context, 'form', $this->formData($parameters['data']));
        if (! $record instanceof Model) {
            throw new LogicException('Creation requires a saved record.');
        }

        return $record;
    }

    /** @return array<string, mixed> */
    private function formData(mixed $data): array
    {
        if (! is_array($data)) {
            throw new LogicException('Create data must be an array keyed by form field.');
        }

        $fields = [];
        foreach ($data as $path => $value) {
            if (! is_string($path)) {
                throw new LogicException('Create data must be keyed by form field.');
            }
            $fields[$path] = $value;
        }

        return $fields;
    }

    /** @param array<string, mixed> $parameters */
    private function create(Context $context, CreateRecord $submission, array $parameters, bool &$started): Model
    {
        $resource = $this->resource();
        $connection = $resource->scopedQuery()->getConnection();
        $parameters['model'] = $resource->getModel();
        if ($this->mutateDataUsing !== null) {
            $parameters['data'] = $this->evaluate($this->mutateDataUsing, $context, $parameters);
        }
        $this->evaluate($this->before, $context, $parameters);
        $started = true;

        try {
            $result = $this->runInTransaction(function () use ($submission, $resource, $context, $parameters): Model {
                $record = $submission(
                    $resource, $context, $this->formSchema(), $this->formData($parameters['data']),
                    $this->using === null ? null : fn (): mixed => $this->evaluate($this->using, $context, $parameters),
                );
                $this->evaluate($this->after, $context->withSubjectScope(new SubjectScope($record::class, $record)), [...$parameters, 'record' => $record, 'result' => $record]);
                if ($this->feedback !== null) {
                    throw new ActionFailed($this->feedback->getMessage());
                }

                return $record;
            }, $connection);
        } catch (QueryException | SaveRejectedException $exception) {
            throw new ActionFailed('The record could not be created.', previous: $exception);
        }

        if ($result instanceof ActionInterrupted) {
            throw $result;
        }

        return $submission->record;
    }
}
