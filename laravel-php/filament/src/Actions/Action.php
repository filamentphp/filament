<?php

namespace Filament\Actions;

use ArrayObject;
use Closure;
use Filament\Actions\Concerns\EncodesActionData;
use Filament\Actions\Concerns\HasActionReceipts;
use Filament\Actions\Concerns\HasWizard;
use Filament\Actions\Concerns\RequiresApproval;
use Filament\Actions\Concerns\RunsActions;
use Filament\Actions\Concerns\RunsBulkActions;
use Filament\Actions\Files\FileAction;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Field;
use Filament\Inspection;
use Filament\Localization;
use Filament\Notifications\Notification;
use Filament\Resources\Api;
use Filament\Resources\Record;
use Filament\Resources\RecordSelection;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Button;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Trigger;
use Filament\Schemas\Method;
use Filament\Schemas\Surface;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\ContextualAttribute;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Reflector;
use LogicException;
use ReflectionAttribute;
use ReflectionMethod;
use ReflectionParameter;
use Throwable;

class Action extends ActionTrigger
{
    use EncodesActionData;
    use HasActionReceipts;
    use HasWizard;
    use RequiresApproval;
    use RunsActions;
    use RunsBulkActions;

    protected int | Closure | null $sort = null;

    /** @var Schema | Closure(mixed ...): (list<Component | string | Htmlable> | Schema) | null */
    protected Schema | Closure | null $actionSchema = null;

    /** @var array<string, mixed> | Closure(mixed ...): array<string, mixed> | null */
    protected array | Closure | null $fillForm = null;

    protected ?string $fillFormFromArgument = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool | null */
    protected bool | Expression | Closure | null $requiresConfirmation = null;

    protected ?string $modalLabel = null;

    protected bool $usesDefaultModal = true;

    protected bool | string $cancelParentActions = false;

    protected bool | string $cancelParentActionsOnClose = false;

    protected string | true | null $submitsForm = null;

    protected ?string $formComponentToSave = null;

    /** @var array{form: string | true, only?: array<array-key, mixed>} | null */
    protected ?array $refreshForm = null;

    protected bool $closesSurface = false;

    protected bool $hasHiddenTrigger = false;

    protected bool $requiresEnabledOwner = false;

    protected string | Expression | Closure | null $url = null;

    protected string | Closure | null $page = null;

    /** @var array{event: string, data: array<string, mixed>} | null */
    protected ?array $dispatch = null;

    protected bool | Closure $shouldMarkAsRead = false;

    protected bool | Closure $shouldMarkAsUnread = false;

    protected ?Method $action = null;

    /** @var class-string | null */
    protected ?string $handler = null;

    /** @var class-string | null */
    private ?string $registeredHandler = null;

    protected ?Closure $ensureRegistered = null;

    protected ?Resource $resource = null;

    protected ?ParentRelationship $parentRelationship = null;

    protected ?ActionApi $api = null;

    protected bool $requiresReadIdentifier = false;

    protected bool $requiresRecordLock = false;

    protected bool $requiresTrashedRecord = false;

    private string | int | null $expectedGeneration = null;

    /** @var Closure(Model): void | null */
    private ?Closure $checkRecordUsing = null;

    protected Model | Record | null $checkedRecord = null;

    protected ?Model $expectedRecord = null;

    protected ?string $repeaterOperation = null;

    /** @internal */
    public function copyForConfiguration(): static
    {
        $copy = parent::copyForConfiguration();

        if ($this->trigger !== null) {
            $copy->trigger = clone $this->trigger;
        }

        if ($this->defaultTrigger !== null) {
            $copy->defaultTrigger = clone $this->defaultTrigger;
        }

        if ($this->actionSchema instanceof Schema) {
            $copy->actionSchema = Schema::forConfiguration($this->actionSchema);
        }

        return $copy;
    }

    public function sort(int | Closure | null $sort): static
    {
        $this->sort = $sort;

        return $this;
    }

    public function getSort(): int
    {
        $sort = app(Context::class)->evaluate($this->sort, $this) ?? 0;

        return is_int($sort) ? $sort : throw new LogicException('An action sort must be an integer.');
    }

    public function requiresEnabledOwner(bool $condition = true): static
    {
        $this->requiresEnabledOwner = $condition;

        return $this;
    }

    public function doesRequireEnabledOwner(): bool
    {
        return $this->requiresEnabledOwner;
    }

    /** @param array<string, mixed> | Closure | null $arguments */
    public function arguments(array | Closure | null $arguments): static
    {
        return $this->option('arguments', $arguments);
    }

    /** @param list<string> | null $bindings */
    public function keyBindings(?array $bindings): static
    {
        return $this->option('keyBindings', $bindings);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function openUrlInNewTab(bool | Expression | Closure $condition = true): static
    {
        return $this->flag('openUrlInNewTab', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function postToUrl(bool | Expression | Closure $condition = true): static
    {
        return $this->flag('postToUrl', $condition);
    }

    /** @param list<string> | null $retain */
    public function resetFormAfterSubmit(?array $retain = []): static
    {
        return $this->option('resetFormAfterSubmit', $retain);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function openFromUrl(bool | Expression | Closure $condition = true): static
    {
        return $this->flag('openFromUrl', $condition);
    }

    public function hiddenTrigger(bool $condition = true): static
    {
        $this->hasHiddenTrigger = $condition;

        return $this;
    }

    public function successNotification(Notification | Closure | null $notification): static
    {
        unset($this->options['successNotificationTitle']);

        return $this->option('successNotification', $notification);
    }

    public function successNotificationTitle(string | Expression | Closure | null $title): static
    {
        unset($this->options['successNotification']);

        return $this->option('successNotificationTitle', $title);
    }

    public function failureNotification(Notification | Closure | null $notification): static
    {
        unset($this->options['failureNotificationTitle']);

        return $this->option('failureNotification', $notification);
    }

    public function failureNotificationTitle(string | Expression | Closure | null $title): static
    {
        unset($this->options['failureNotification']);

        return $this->option('failureNotificationTitle', $title);
    }

    public function successRedirectUrl(string | Expression | Closure | null $url): static
    {
        return $this->option('successRedirectUrl', $url);
    }

    public function failureRedirectUrl(string | Expression | Closure | null $url): static
    {
        return $this->option('failureRedirectUrl', $url);
    }

    /** @param string | Expression<string> | Closure $label */
    public function label(string | Expression | Closure $label): static
    {
        $this->modalLabel = null;

        return parent::label($label);
    }

    /** @internal */
    public function modalLabel(string $name, string $fallback): static
    {
        $this->label = $fallback;
        $this->modalLabel = $name;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function requiresConfirmation(bool | Expression | Closure $condition = true): static
    {
        $this->requiresConfirmation = $condition;

        return $this;
    }

    public function cancelParentActions(bool | string $toAction = true): static
    {
        $this->cancelParentActions = $toAction;

        return $this;
    }

    public function cancelParentActionsOnClose(bool | string $toAction = true): static
    {
        $this->cancelParentActionsOnClose = $toAction;

        return $this;
    }

    /** @param Modal | (Closure(Modal): (Modal | null | void)) | null $modal */
    public function modal(Modal | Closure | null $modal): static
    {
        if ($modal instanceof Closure) {
            $current = clone $this->configuredModal(forConfiguration: true);
            $result = $modal($current);

            if ($result !== null && ! $result instanceof Modal) {
                throw new LogicException('A modal callback must return a modal or nothing.');
            }

            // Customizing the existing modal keeps its request-time defaults. Replacing it does not.
            if ($result === null || $result === $current) {
                return parent::surface('modal', $current);
            }

            $modal = $result;
        }

        return $this->surface('modal', $modal);
    }

    public function surface(string $name, ?Surface $surface): static
    {
        if ($name === 'modal') {
            $this->usesDefaultModal = $surface === null;
        }

        return parent::surface($name, $surface);
    }

    protected function configuredModal(bool $forConfiguration = false): Modal
    {
        $modal = $this->surfaces['modal'] ?? Modal::make();

        if (! $modal instanceof Modal) {
            throw new LogicException('The modal surface of an action must be a modal.');
        }

        return $modal;
    }

    /** @param list<Component | string | Htmlable> | Schema | Closure | null $components */
    public function schema(array | Schema | Closure | null $components): static
    {
        $this->isWizard = false;
        $this->actionSchema = $components === null || $components instanceof Closure ? $components : Schema::from($components);

        return $this;
    }

    public function hasActionSchema(): bool
    {
        return $this->actionSchema !== null;
    }

    public function getActionFormModal(?Context $context): Modal | false | null
    {
        if ($this->shouldValidateParentForm()) {
            throw new LogicException('An embedded action cannot use validateParentForm().');
        }

        if ($context !== null && ($this->isHidden($context) || $this->isDisabled($context))) {
            return false;
        }

        $action = $this;

        if (! $this->hasActionSchema()) {
            $requiresConfirmation = $context === null
                ? $this->requiresConfirmation === true
                : $this->evaluateBoolean($this->requiresConfirmation ?? false, $context, 'requiresConfirmation');

            if (! $requiresConfirmation) {
                return null;
            }

            $action = (clone $this)->schema([]);
        }

        if (! $action->action?->isWriting()) {
            throw new LogicException('An embedded action form requires a writing action.');
        }

        $modal = $action->getSurfaces($context)['modal'] ?? null;

        if (! $modal instanceof Modal) {
            throw new LogicException('An embedded action form requires a modal.');
        }

        return $modal;
    }

    /** @param array<string, mixed> | Closure | null $data */
    public function fillForm(array | Closure | null $data): static
    {
        $this->fillForm = $data;
        $this->fillFormFromArgument = null;

        return $this;
    }

    public function fillFormFromArgument(?string $name): static
    {
        $this->fillForm = null;
        $this->fillFormFromArgument = $name;

        return $this;
    }

    protected function hasOperation(): bool
    {
        return $this->action !== null || $this->url !== null || $this->page !== null || $this->dispatch !== null || $this->submitsForm !== null || $this->refreshForm !== null || $this->closesSurface;
    }

    protected function hasModal(): bool
    {
        return isset($this->surfaces['modal']) || $this->actionSchema !== null || ($this->requiresConfirmation !== null && $this->requiresConfirmation !== false);
    }

    protected function resolveSurfaces(): array
    {
        $surfaces = parent::resolveSurfaces();

        if ($this->fillForm !== null && ($this->actionSchema === null || ! $this->action?->isWriting())) {
            throw new LogicException('fillForm() requires an action schema and a writing action.');
        }

        if ($this->fillFormFromArgument !== null && (blank($this->fillFormFromArgument) || $this->actionSchema === null || ! $this->action?->isWriting())) {
            throw new LogicException('fillFormFromArgument() requires an argument name, an action schema and a writing action.');
        }

        if (! $this->hasModal()) {
            return $surfaces;
        }

        if (in_array($this->repeaterOperation, ['collapse', 'expand', 'collapseAll', 'expandAll', 'selectAll', 'deselectAll'], true)) {
            throw new LogicException("The {$this->repeaterOperation} action runs in the browser, so it can't open a modal.");
        }

        $modal = $this->configuredModal();

        if ($this->approval?->isAppliedByReviewer()) {
            $modal = $modal->lazy()
                ->applyUsing('form', static fn (mixed $result): mixed => $result)
                ->schema(function (Context $context): array {
                    $record = $this->resolveHandlerRecord(null, $context);
                    $approval = $this->getApproval() ?? abort(404);

                    return [$approval->editForm($record)->submitUsing(function (Model $subject, array $data) use ($context): mixed {
                        $action = clone $this;
                        $action->expectedGeneration = $this->resource?->getGeneration($subject);

                        return $action->execute($context, $context->getArguments(), $data);
                    })];
                });
        } elseif (($schema = $this->getActionSchema()) !== null) {
            if ($this->hasOperation() && ! $this->action?->isWriting()) {
                throw new LogicException('An action form requires a writing action.');
            }

            $modal = $modal->withActionSchema(
                $schema,
                $this->fillForm,
                $this->actionMethod(),
                $this->fillFormFromArgument,
            );
        } elseif ($this->hasOperation()) {
            $modal = $modal->withOperation();
        }

        if ($this->approval !== null) {
            $modal = $modal->withDefaultSubmitActionLabel(function (Context $context, string $default): string {
                $approval = $this->getApproval();

                if (! $approval?->hasDirectRunAuthorization()) {
                    return Localization::get('filament-actions::approval.actions.request.label');
                }

                $key = $this->pageActionKey($context);

                return $approval->canRunDirectly($key === null ? null : $this->resolveHandlerRecord(null, $context), $key)
                    ? $default
                    : Localization::get('filament-actions::approval.actions.request.label');
            });
        }

        $label = $this->label;
        $surfaces['modal'] = $modal->withDefaultHeading($label instanceof Closure ? fn (Context $context): string => $this->evaluate($label, $context) : $label);

        return $surfaces;
    }

    public function submit(?string $form = null): static
    {
        $this->clearOperation();
        $this->submitsForm = $form ?? true;

        return $this;
    }

    public function saveFormComponentOnly(string $key): static
    {
        if (blank($key)) {
            throw new LogicException('A form component key is required.');
        }

        $this->action(Method::write(static function (Context $context) use ($key): void {
            if ($context->formComponentSaver === null) {
                throw new LogicException('Saving a form component requires an action inside a form.');
            }

            ($context->formComponentSaver)($key);
        }, settleUpdates: true));
        $this->formComponentToSave = $key;

        return $this;
    }

    /** @internal */
    public function getFormComponentToSave(): ?string
    {
        return $this->formComponentToSave;
    }

    /** @param list<string> | null $only */
    public function refreshForm(?string $form = null, ?array $only = null): static
    {
        $this->refreshForm = ['form' => $form ?? true, ...($only === null ? [] : ['only' => $only])];

        return $this;
    }

    /** @internal */
    public function getFormToRefresh(): string | true | null
    {
        return $this->refreshForm['form'] ?? null;
    }

    /**
     * @return ($callback is false ? null : self)
     *
     * @internal
     */
    public function configureFooterAction(Closure | false | null $callback): ?self
    {
        if ($callback === false) {
            return null;
        }

        if ($callback === null) {
            return $this;
        }

        $key = $this->getKey();
        $result = $callback($this);

        if ($result !== null && ! $result instanceof self) {
            throw new LogicException('A footer action callback must return an action or nothing.');
        }

        return ($result === null ? $this : clone $result)->key($key);
    }

    /** Closes the modal, or the notification after its button opens a URL, dispatches an event or runs a page action. */
    public function close(bool $condition = true): static
    {
        $this->clearOperation(keepNavigation: true);
        $this->closesSurface = $condition;

        return $this;
    }

    /**
     * Runs the action with this button's key, or the full key, on the page at the URL. Only notification buttons can run page actions.
     *
     * @param  string | Closure(mixed ...): ?string | null  $url
     */
    public function page(string | Closure | null $url): static
    {
        $this->clearOperation(keepClose: true);
        $this->page = $url;

        return $this;
    }

    /**
     * Dispatches a browser event on `window`, with the data as its `detail`. Only notification buttons can dispatch events.
     *
     * @param  array<string, mixed>  $data
     */
    public function dispatch(?string $event, array $data = []): static
    {
        if ($event === '') {
            throw new LogicException('A dispatched event needs a name.');
        }

        $this->clearOperation(keepClose: true);
        $this->dispatch = $event === null ? null : ['event' => $event, 'data' => $data];

        return $this;
    }

    /** Marks a stored notification as read after its button is used. */
    public function markAsRead(bool | Closure $condition = true): static
    {
        $this->shouldMarkAsRead = $condition;

        return $this;
    }

    /** Marks a stored notification as unread after its button is used. */
    public function markAsUnread(bool | Closure $condition = true): static
    {
        $this->shouldMarkAsUnread = $condition;

        return $this;
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     */
    public function getNotificationProps(Context $context): array
    {
        if ($this->action !== null || $this->submitsForm !== null || $this->refreshForm !== null || $this->hasModal() || $this->surfaces !== []) {
            throw new LogicException("Notification button [{$this->key}] can open a URL, dispatch a browser event or run an action on a page, but can't run its own handler or open a modal.");
        }

        $marksAsRead = $this->evaluateBoolean($this->shouldMarkAsRead, $context);
        $marksAsUnread = $this->evaluateBoolean($this->shouldMarkAsUnread, $context);

        if ($marksAsRead && $marksAsUnread) {
            throw new LogicException("Notification button [{$this->key}] can't mark the notification as both read and unread.");
        }

        $url = $this->url === null ? null : $context->evaluate($this->url, $this);
        $page = $this->page === null ? null : $context->evaluate($this->page, $this);

        $props = [
            'name' => $this->getKey(),
            ...$this->getTriggerProps($context),
            ...(filled($url) ? ['url' => $url] : []),
            ...(filled($page) ? ['page' => ['url' => $page, 'action' => $this->getKey()]] : []),
            ...($this->dispatch !== null ? ['dispatch' => ['event' => $this->dispatch['event'], ...$this->dispatch['data'] !== [] ? ['data' => (object) $this->dispatch['data']] : []]] : []),
            ...($this->closesSurface ? ['close' => true] : []),
            ...($marksAsRead ? ['markAsRead' => true] : []),
            ...($marksAsUnread ? ['markAsUnread' => true] : []),
        ];

        foreach (['openUrlInNewTab', 'postToUrl'] as $name) {
            if (isset($this->flags[$name]) && $this->evaluateBoolean($this->flags[$name], $context, $name)) {
                $props[$name] = true;
            }
        }

        if ($context->getExpressions() !== [] || $this->url instanceof Expression) {
            throw new LogicException("Notification button [{$this->key}] can't use expressions.");
        }

        return $props;
    }

    /** @internal */
    public function canRunFromNotification(): bool
    {
        return ! $this->hasModal() && isset($this->getMethods()['action']);
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     */
    public function getNotificationFeedback(Context $context): array
    {
        $names = ['successNotification', 'successNotificationTitle', 'successRedirectUrl', 'failureNotification', 'failureNotificationTitle', 'failureRedirectUrl'];

        return array_filter(array_intersect_key($this->getProps($context), array_flip($names)), static fn (mixed $value): bool => $value !== null);
    }

    public function getParentForm(?string $primary): ?string
    {
        return ($this->submitsForm !== null || $this->closesSurface) ? null : parent::getParentForm($primary);
    }

    public function getType(): string
    {
        return 'button';
    }

    protected function getBuiltInTrigger(): Trigger
    {
        return Button::make();
    }

    /** @param class-string | Closure | Method | null $action */
    public function action(string | Closure | Method | null $action): static
    {
        if ($action instanceof Method && ! $action->isReading() && ! $action->isWriting()) {
            throw new LogicException('Action handlers must be reading or writing methods. Isolated methods are internal surface transport.');
        }

        $this->clearOperation();

        if ($action === null) {
            $this->refreshForm = null;

            return $this;
        }

        $this->handler = is_string($action) ? $action : null;
        $this->action = match (true) {
            is_string($action) => Method::write(static fn (Action $action, Context $context, array $data): mixed => $action->invokeHandler(null, $data, $context)),
            $action instanceof Closure => Method::write($action),
            default => $action,
        };

        return $this;
    }

    private function clearOperation(bool $keepClose = false, bool $keepNavigation = false): void
    {
        if ($this instanceof BulkAction && $this->action !== null) {
            throw new LogicException('Register the record handler on the resource instead of replacing the bulk action.');
        }

        if ($this->isRetryable || $this->authorizeResultUsing !== null || $this->approval !== null) {
            $this->ensureReceiptConfigurable();
        }

        if ($this->ensureRegistered !== null && $this->handler !== null) {
            $this->api = null;
        }

        $this->handler = null;
        $this->action = null;
        $this->repeaterOperation = null;
        $this->submitsForm = null;
        $this->formComponentToSave = null;

        if (! $keepNavigation) {
            $this->url = null;
            $this->page = null;
            $this->dispatch = null;
        }

        if (! $keepClose) {
            $this->closesSurface = false;
        }
    }

    /** @internal */
    public function bindRegistration(Closure $ensureRegistered, ?Resource $resource): static
    {
        if ($resource?->getSource() !== null && ($this->approval !== null || $this->isRetryable())) {
            throw new LogicException('Approvals and retryable actions require a model-backed resource.');
        }

        if ($this->parentRelationship !== null && $this->api !== null) {
            throw new LogicException('Enable the write on the related resource API instead of calling `api()` on the action.');
        }

        $this->ensureRegistered = $ensureRegistered;
        $this->registeredHandler = $this->handler;
        $this->resource = $resource;
        $this->registeredName = $this->getKey();

        if ($this->bulkHandler !== null) {
            if ($resource === null || $this->approval?->isAppliedByReviewer()) {
                throw new LogicException('A bulk handler requires a resource action without reviewer-applied changes.');
            }

            if ($this->requiresReadIdentifier && ! $resource->hasReadIdentifier()) {
                throw new LogicException('Configure `readIdentifierUsing()` on the resource.');
            }
        }

        // An approved request runs outside the page that requested it.
        if ($this->approval !== null && $this->handler === null && ($this->bulkHandler === null || $this->action !== null)) {
            throw new LogicException("Action [{$this->key}] needs a handler class to require approval.");
        }

        if ($this->approval?->isAppliedByReviewer()) {
            $this->ensureRecordHandler();
            $this->reviewFields();

            if ($this->requiresReadIdentifier) {
                // Applying compares the locked record with the reviewed values instead.
                throw new LogicException("A reviewer-applied action can't require a read identifier.");
            }
        }

        return $this;
    }

    /** @param bool | ActionApi | (Closure(ActionApi): (ActionApi | null | void)) $api */
    public function api(bool | ActionApi | Closure $api = true): static
    {
        $configuration = $api instanceof ActionApi ? $api : ActionApi::make();

        if ($api instanceof Closure) {
            $result = $api($configuration);

            if ($result !== null && ! $result instanceof ActionApi) {
                throw new LogicException('An action API callback must return an ActionApi or nothing.');
            }

            $configuration = $result ?? $configuration;
        }

        $this->api = $api === false ? null : clone $configuration;

        return $this;
    }

    public function getApi(): ?ActionApi
    {
        return $this->api === null ? null : clone $this->api;
    }

    /** @internal */
    public function getParentRelationship(): ?ParentRelationship
    {
        return $this->parentRelationship;
    }

    /** @internal */
    public function prepareRecordAction(): void
    {
        if ($this->bulkHandler !== null && $this->handler === null && $this->api === null) {
            return;
        }

        $this->ensureRecordHandler();

        if ($this->api !== null) {
            $this->api = clone $this->api;
            $this->api->prepare($this->actionSchema, $this->isRetryable());
        }
    }

    /**
     * @internal
     *
     * @return array{class-string, ?Schema} | null
     */
    public function getTaskDefinition(): ?array
    {
        if (! $this->isRetryable() || $this->handler === null || $this->handler !== $this->registeredHandler || ! $this->hasRecordParameter()
            || $this->hasSubjectBinding() || $this->actionSchema instanceof Closure || $this->actionSchema?->hasSubjectBinding()) {
            return null;
        }

        return [$this->handler, $this->actionSchema];
    }

    /**
     * Recheck the confirmed change on the locked record, after claiming the receipt and before consuming an approval.
     *
     * @internal
     *
     * @param  Closure(Model): void  $check
     */
    public function checkRecordUsing(Closure $check): void
    {
        $this->requiresRecordLock = true;
        $this->checkRecordUsing = $check;
    }

    /**
     * The JSON Schema of the input inferred from the fixed settings of the action's fields, keyed by field name,
     * or `null` unless they're a fixed, flat list. Every interface maps it to its own names and validates input separately.
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>} | null
     *
     * @internal
     */
    public function getInputJsonSchema(): ?array
    {
        if ($this->actionSchema instanceof Closure) {
            return null;
        }

        $properties = [];
        $required = [];

        foreach ($this->actionSchema?->getComponents() ?? [] as $field) {
            if (! $field instanceof Field || $field->getType() === 'hidden' || $field->getItemSchema() !== null || str_contains($field->getName(), '.')) {
                return null;
            }

            // The API accepts and ignores values that the field doesn't submit.
            $input = $field->describeInput();

            if ($input === null) {
                continue;
            }

            $name = $field->getName();
            $schema = $input['schema'];

            if ($input['required']) {
                $required[] = $name;
            }

            if ($input['nullable'] && isset($schema['type'])) {
                $schema['type'] = in_array('null', (array) $schema['type'], true) ? $schema['type'] : [...(array) $schema['type'], 'null'];

                if (is_array($schema['enum'] ?? null)) {
                    $schema['enum'] = [...$schema['enum'], null];
                }
            }

            $properties[$name] = ($schema === []) ? new ArrayObject : $schema;
        }

        return ['type' => 'object', 'properties' => $properties, 'required' => $required];
    }

    /**
     * @internal
     *
     * @return array<string, Field>
     */
    public function prepareForRecovery(): array
    {
        $this->ensureRecordHandler();
        // A plain re-read can predate the locked preview under repeatable read.
        $this->requiresRecordLock = true;
        $this->isRecovery = true;

        if (! $this->actionSchema instanceof Schema || $this->actionSchema->hasSubjectBinding() || ! $this->actionSchema->getComponents()) {
            throw new LogicException('Recovery needs a fixed action schema.');
        }

        $fields = [];

        foreach ($this->actionSchema->getComponents() as $field) {
            if (
                ! $field instanceof Field || $field->hasSubjectBinding() || $field->getRelationship() !== null ||
                $field->getAssociation() !== null || $field->getItemSchema() !== null || $field->getUpload() !== null ||
                $field->getAttribute() !== $field->getName() || str_contains($field->getName(), '.') || isset($fields[$field->getName()])
            ) {
                throw new LogicException('Recovery needs one field per record attribute.');
            }

            $fields[$field->getName()] = $field;
        }

        return $fields;
    }

    private function ensureRecordHandler(): void
    {
        if (($this->handler === null) || ($this->resource === null)) {
            throw new LogicException('A record action needs a shared resource handler.');
        }

        if (! $this->hasRecordParameter()) {
            throw new LogicException('A record action requires a handler that accepts the resource record.');
        }

        if ($this->requiresReadIdentifier && ! $this->resource->hasReadIdentifier()) {
            throw new LogicException('Configure `readIdentifierUsing()` on the resource.');
        }
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @internal
     */
    public function runForApi(Context $context, int | string | null $key, array $input, ?string $identifier, ?string $requestId = null, ?string $approvalId = null, bool &$started = false, ?Api $write = null): mixed
    {
        $started = false;
        $this->ensureRegistered?->__invoke($context);
        $api = $write ?? $this->api ?? abort(404);

        if ($this instanceof RecordAction) {
            $this->apiWriteContext = $write === null ? null : $context;
        }

        abort_if($key === null && (! $this instanceof CreateAction || $identifier !== null), 400);
        abort_if($this->isRetryable() !== ($requestId !== null), 400);
        $receipt = null;

        throw_if($this->approval !== null && $approvalId === null && ! $this->approval->hasDirectRunAuthorization(), ApprovalConflict::class, Localization::get('filament-actions::approval.errors.required'));
        abort_if($this->approval === null && $approvalId !== null, 409);
        $approved = $approvalId === null ? null : $this->getApproval()?->rounds()->snapshot($approvalId)['input'];
        $expected = null;
        $map = static function (Action $action, Model | Record | null $record) use ($api, $context, $input, $requestId, &$expected): mixed {
            // Input validation can disclose the record's relationships.
            if ($api instanceof Api && $action instanceof RecordAction) {
                if ($record === null) {
                    $action->authorizeWrite($context, null);
                }

                $data = $action->validateWrite($context, $api, $record, $input);
            } else {
                if ($action instanceof RecordAction) {
                    $action->authorizeRun($record);
                }

                $data = $api instanceof ActionApi && $record !== null ? $api->validateInput($context, $action, $record, $action->actionSchema, $input) : abort(404);
            }

            if ($requestId !== null && $action->approval?->hasInputCondition() && is_array($data)) {
                // Revalidate under the lock, but never write different data under the claimed fingerprint.
                $mapped = $action->encode($data);
                throw_if($expected !== null && $expected !== $mapped, ApprovalConflict::class, Localization::get('filament-actions::approval.errors.changed'));
                $expected = $mapped;
            }

            return $data;
        };

        if ($requestId !== null) {
            [$receipt, $fresh] = $this->claimReceipt($key, $input, $requestId, $identifier, $approvalId, $approved, $map);

            if (! $fresh) {
                return null;
            }
        }

        try {
            $run = static function (Action $action, mixed $data) use ($key, $receipt, $write, &$started): mixed {
                if ($write !== null && $action instanceof RecordAction) {
                    return $action->invokeHandler($key, $data, null, $receipt, $started);
                }

                $started = true;

                return $action->invokeHandler($key, $data, null, $receipt);
            };
            $execute = static fn (Action $action, Model | Record | null $record): mixed => $run($action, $map($action, $record));
            $result = match (true) {
                $this->approval !== null => $this->runApproved($key, $approved ?? $input, $identifier, $approvalId, $run, $map),
                $key === null => $execute(clone $this, null),
                default => $this->withCurrentRecord($key, context: null, identifier: $identifier, run: $execute),
            };
        } catch (Throwable $exception) {
            if ($receipt === null) {
                throw $exception;
            }

            $rejected = match (true) {
                $write === null => ! $started,
                $exception instanceof ActionFailed => true,
                $started => false,
                default => $exception instanceof StaleRecord || in_array(self::approvalExceptionOutcome($exception), ['failure', 'halt', 'cancel'], true),
            };

            if ($rejected) {
                app(ActionReceipts::class)->settle($receipt->id, 'failure');

                throw $exception;
            }

            throw new LogicException('Check the result before continuing.', previous: $exception);
        }

        if ($receipt === null || ($result instanceof ActionReceipt && $result->outcome === 'accepted')) {
            return $result;
        }

        // A result callback can fail after the action has committed. Never report that as a rejection.
        try {
            $outcome = $write === null ? $this->apiResult($context, $result, $approvalId)['outcome'] : 'success';

            if (! $this->finishReceipt($receipt, $result, $outcome)) {
                return null;
            }

            return $write === null ? null : $result;
        } catch (Throwable $exception) {
            throw new LogicException('Check the result before continuing.', previous: $exception);
        }
    }

    /**
     * @return array{outcome: string, message?: string, result?: mixed}
     *
     * @internal
     */
    public function apiResult(Context $context, mixed $result, ?string $approvalId = null): array
    {
        $action = clone $this;
        $data = $this->api?->result($context, $action, $result);
        $outcome = $action->feedback->outcome ?? 'success';

        if ($approvalId !== null) {
            $this->getApproval()?->rounds()->finish($approvalId, $outcome);
        }

        return [
            'outcome' => $outcome,
            ...($action->feedback === null ? [] : ['message' => $action->feedback->getMessage()]),
            ...($data === null ? [] : ['result' => $data]),
        ];
    }

    public function requiresReadIdentifier(bool $condition = true): static
    {
        if ($this->ensureRegistered !== null) {
            throw new LogicException('Set `requiresReadIdentifier()` before registering the action.');
        }

        $this->requiresReadIdentifier = $condition;

        return $this;
    }

    public function isReadIdentifierRequired(): bool
    {
        return $this->requiresReadIdentifier;
    }

    /**
     * Returns the owning resource slug (`null` for the panel) and the name this action was registered under.
     *
     * @return array{?string, string} | null
     *
     * @internal
     */
    public function getRegistration(): ?array
    {
        return $this->registeredName === null ? null : [$this->resource?->getSlug(), $this->registeredName];
    }

    /**
     * Describes the restrictions each interface applies to this registered action, without running it.
     *
     * @param  array<string, mixed> | null  $ui
     * @param  array{route?: string, results?: string, write?: string} | null  $api
     * @param  list<Action>  $placements
     * @return array<string, mixed>
     *
     * @internal
     */
    public function getInspectionFacts(Inspection $inspection, ?array $ui, ?array $api, array $placements = []): array
    {
        $facts = ['handler' => $this->inspectHandler()];

        if ($this->approval?->getSharedPanels()) {
            $facts['approvalPanels'] = $this->approval->getSharedPanels();
        }

        $policy = $this->inspectPolicy($inspection);
        $retries = $this->isRetryable() ? Inspection::fixed(true) : Inspection::none();
        $approval = match (true) {
            $this->approval === null => Inspection::none(),
            $this->approval->hasDirectRunAuthorization() => $inspection->dynamic('authorizeDirectRunUsing() callback'),
            default => Inspection::fixed(true),
        };

        if ($ui !== null) {
            $context = $inspection->context();
            $settings = ($placements[0] ?? $this)->inspectPlacement($inspection, $context);

            foreach (array_slice($placements, 1) as $placement) {
                foreach ($placement->inspectPlacement($inspection, $context) as $name => $value) {
                    if ($settings[$name] !== $value) {
                        $unknown = Inspection::unknown('The action has different settings across placements.');
                        $settings[$name] = $name === 'fields' ? ['*' => $unknown] : $unknown;
                    }
                }
            }

            $facts['ui'] = [
                ...$ui,
                ...array_filter($settings),
                ...($policy === null ? [] : ['policy' => $policy]),
                'approval' => $approval,
                'readIdentifier' => $this->requiresReadIdentifier ? Inspection::fixed('required') : Inspection::none(),
            ];
        }

        if ($api !== null) {
            $configuration = $this->api ?? ActionApi::make();
            $input = isset($api['route']) ? $configuration->getInputSchema($this) : null;

            $facts['api'] = [
                ...array_intersect_key($api, ['route' => true]),
                'input' => match (true) {
                    $configuration->hasInputUsing() => Inspection::unknown('inputUsing() validates the input.'),
                    $input === ['type' => 'object'] => Inspection::unknown("Filament can't describe the fields of this action's form."),
                    default => Inspection::fixed($input),
                },
                'authorize' => Inspection::none(),
                ...($policy === null ? [] : ['policy' => $policy]),
                'hidden' => Inspection::none(),
                'disabled' => Inspection::none(),
                'confirmation' => Inspection::none(),
                'approval' => $approval,
                'rateLimit' => Inspection::none(),
                'readIdentifier' => match (true) {
                    $this->requiresReadIdentifier => Inspection::fixed('required'),
                    $this->resource?->hasReadIdentifier() === true => Inspection::fixed('optional'),
                    default => Inspection::none(),
                },
                'retries' => $retries,
                ...(isset($api['results']) ? ['results' => [
                    'route' => $api['results'],
                    'authorize' => $inspection->dynamic('authorizeResultUsing() callback'),
                ]] : []),
            ];

            if (isset($api['write'])) {
                $write = [
                    ...$facts['api'],
                    'route' => $api['write'],
                    'input' => $this instanceof DeleteAction ? Inspection::none() : $inspection->dynamic('Attribute update access'),
                    'authorize' => $this->inspectAuthorization($inspection, $inspection->context()),
                    'readIdentifier' => $this instanceof CreateAction ? Inspection::none() : $facts['api']['readIdentifier'],
                ];
                $facts['api'] = isset($api['route']) ? [...$facts['api'], 'write' => $write] : $write;
            }
        }

        return $facts;
    }

    /** @return array<string, mixed> */
    private function inspectAuthorization(Inspection $inspection, Context $context): array
    {
        return match (true) {
            // A resource action's ability takes the record or model it runs on, which inspection doesn't have.
            is_string($this->authorization) => $inspection->dynamic("Gate ability [{$this->authorization}]", $this->resource === null ? fn (): bool => $this->allowsAuthorization($context) : null),
            $this->authorization instanceof Closure => $inspection->dynamic('authorize() callback', fn (): bool => $this->allowsAuthorization($context)),
            $this->authorization === true => Inspection::none(),
            default => Inspection::fixed(false),
        };
    }

    /** @return array<string, mixed> */
    private function inspectPlacement(Inspection $inspection, Context $context): array
    {
        $confirmation = $this->requiresConfirmation;

        return [
            'authorize' => $this->inspectAuthorization($inspection, $context),
            'hidden' => $inspection->setting($this->isHidden, 'hidden()', fn (): bool => $this->evaluateBoolean($this->isHidden, $context)),
            'disabled' => $inspection->setting($this->isDisabled, 'disabled()', fn (): bool => $this->evaluateBoolean($this->isDisabled, $context)),
            'confirmation' => match (true) {
                $this->actionSchema !== null => Inspection::fixed('form'),
                isset($this->surfaces['modal']) => Inspection::fixed('dialog'),
                ($confirmation instanceof Closure) || ($confirmation instanceof Expression) => $inspection->setting($confirmation, 'requiresConfirmation()', fn (): bool => $this->evaluateBoolean($confirmation, $context)),
                $confirmation === true => Inspection::fixed('dialog'),
                default => Inspection::none(),
            },
            'rateLimit' => match (true) {
                $this->rateLimit instanceof Closure => $inspection->dynamic('rateLimit() callback', fn (): mixed => $this->evaluate($this->rateLimit, $context)),
                $this->rateLimit === null => Inspection::none(),
                default => Inspection::fixed(['attempts' => $this->rateLimit, 'seconds' => $this->decaySeconds]),
            },
            'retries' => $this->isRetryable() ? Inspection::fixed(true) : Inspection::none(),
            'fields' => $this->inspectFields($inspection, $context),
            ...(($handler = $this->inspectPlacementHandler()) === null ? [] : ['handler' => $handler]),
        ];
    }

    /**
     * Describes a placement that writes differently from the registered action, such as a bulk action's own delete.
     *
     * @return array<string, mixed> | null
     */
    protected function inspectPlacementHandler(): ?array
    {
        return null;
    }

    /** @return array<string, mixed> */
    protected function inspectHandler(): array
    {
        if ($this->bulkHandler !== null) {
            return Inspection::unknown("[{$this->bulkHandler}] runs its own checks and writes for the selection.");
        }

        if ($this->handler === null) {
            return $this->action === null ? Inspection::none() : Inspection::unknown('The action() callback runs its own checks and writes.');
        }

        return in_array($this->handler, [SaveRecord::class, DeleteRecord::class, RestoreRecord::class, ForceDeleteRecord::class], true)
            ? Inspection::fixed($this->handler)
            : Inspection::unknown("[{$this->handler}] runs its own checks and writes.");
    }

    /**
     * Describes a check that the action applies on every interface before its handler runs.
     *
     * @return array<string, mixed> | null
     */
    protected function inspectPolicy(Inspection $inspection): ?array
    {
        return null;
    }

    /** @return array<string, mixed> */
    private function inspectFields(Inspection $inspection, Context $context): array
    {
        if ($this->actionSchema instanceof Closure) {
            return ['*' => Inspection::unknown('schema() builds the form in a callback.')];
        }

        $fields = [];
        $this->collectFieldSettings($this->actionSchema?->getComponents() ?? [], $inspection, $context, $fields);

        return $fields;
    }

    /**
     * @param  list<Component>  $components
     * @param  array<string, mixed>  $fields
     */
    private function collectFieldSettings(array $components, Inspection $inspection, Context $context, array &$fields): void
    {
        foreach ($components as $component) {
            if ($component instanceof Field) {
                $settings = $component->getDynamicSettings($inspection, $context);

                if ($settings !== []) {
                    $fields[$component->getName()] = $settings;
                }

                continue;
            }

            // Layout components group fields without changing their names.
            if ($component->hasDynamicSchema()) {
                $fields['*'] = Inspection::unknown('A layout in the form builds its fields in a callback.');

                continue;
            }

            $this->collectFieldSettings($component->getSchema()->getComponents(), $inspection, $context, $fields);
        }
    }

    public function run(int | string | null $key = null, mixed $data = [], ?string $readIdentifier = null, ?ApprovalRequest $approval = null): mixed
    {
        $this->ensureRegistered?->__invoke(null);

        // An action bound with `forParent()` checks membership of that parent, even on a page whose route names another one.
        if (($this->parentRelationship?->key !== null) && ($resource = $this->resource) !== null) {
            return $resource->withExplicitParent(fn (): mixed => $this->runWithoutExplicitParent($key, $data, $readIdentifier, $approval));
        }

        return $this->runWithoutExplicitParent($key, $data, $readIdentifier, $approval);
    }

    private function runWithoutExplicitParent(int | string | null $key, mixed $data, ?string $readIdentifier, ?ApprovalRequest $approval): mixed
    {
        $action = clone $this;

        if ($action instanceof RecordAction) {
            $key = $action->prepareRun($key);
        }

        if ($this->bulkHandler !== null && $this->handler === null) {
            throw new LogicException('Use `runBulk()` with a record selection for this action.');
        }

        if ($this->approval !== null) {
            if (! is_array($data)) {
                abort(422);
            }

            return $action->runApproved($key, $data, $readIdentifier, $approval?->id, static fn (Action $action): mixed => $action->invokeApprovedHandler($key, $data));
        }

        abort_if($approval !== null, 409);

        if (! $this->requiresRecordLock && ! $this->requiresReadIdentifier && $readIdentifier === null) {
            $action->checkedRecord = null;

            return $action->invokeHandler($key, $data, null);
        }

        return $action->withCurrentRecord($key, null, $readIdentifier, static fn (Action $action): mixed => $action->invokeHandler($key, $data, null));
    }

    private function withCurrentRecord(int | string | null $key, ?Context $context, ?string $identifier, Closure $run, ?RecordSelection $selection = null): mixed
    {
        Context::currentUser() ?? throw new AuthenticationException;
        $resource = $this->resource;

        if ($this instanceof RecordAction && ($source = $resource?->getSource()) !== null) {
            $resource = $this->resource();
            $subject = $context?->getSubject();
            $key = $subject instanceof Record ? $subject->key : $key;
            $resource->authorizeViewAny();
            $record = $source->find($key ?? abort(404), $resource->getSourceTenant(), $resource->getParentRecord()) ?? abort(404);

            // The provider must compare this version atomically when applying the write.
            $this->authorizeWrite($context ?? $this->apiWriteContext ?? app(Context::class, ['request' => request()]), $record);

            return $this->runWithRecord($resource, $record, $identifier, $run);
        }

        $records = $this instanceof RecordAction ? $this->records($context) : $resource;

        if ($records === null || ($resource === null && ($identifier !== null || $this->requiresReadIdentifier || ($selection !== null && ! $this instanceof RecordAction)))) {
            throw new LogicException('Read identifiers require a resource action.');
        }

        $query = $selection?->query($resource) ?? $records->scopedQuery(withTrashed: $this->requiresTrashedRecord);

        $result = $this->runInTransaction(function () use ($resource, $query, $key, $context, $identifier, $run, $selection): mixed {
            $check = $this->requiresReadIdentifier || $identifier !== null;
            $record = $this->resolveHandlerRecord($key, $context, $query, $this->requiresRecordLock || $this->approval !== null || $check || $selection !== null);

            abort_if($this->approval !== null && Resource::isRecordTrashed($record) !== $this->requiresTrashedRecord, 404);

            // A stale response would confirm that an inaccessible record exists.
            if ($this instanceof RecordAction && $this->apiWriteContext !== null) {
                $this->authorizeWrite($this->apiWriteContext, $record);
            }

            $this->checkRecordUsing?->__invoke($record);

            return $this->runWithRecord($resource, $record, $identifier, $run);
        }, $query->getConnection());

        if ($result instanceof ActionInterrupted) {
            throw $result;
        }

        return $result;
    }

    private function runWithRecord(?Resource $resource, Model | Record $record, ?string $identifier, Closure $run): mixed
    {
        if (
            ($this->expectedGeneration !== null && $resource?->getGeneration($record) !== $this->expectedGeneration) ||
            (($this->requiresReadIdentifier || $identifier !== null) && ($identifier === null || ($current = $resource?->getReadIdentifier($record)) === null || ! hash_equals($current, $identifier)))
        ) {
            throw new StaleRecord(Localization::get('filament-actions::action.errors.stale_record'));
        }

        $action = clone $this;
        $action->checkedRecord = $record;

        return $run($action, $record);
    }

    private function hasRecordParameter(): bool
    {
        if ($this instanceof RecordAction) {
            return $this->requiresExistingRecord();
        }

        return $this->handler !== null && array_any(new ReflectionMethod($this->handler, '__invoke')->getParameters(), $this->isRecordParameter(...));
    }

    private function isRecordParameter(ReflectionParameter $parameter): bool
    {
        if ($parameter->getName() === 'record') {
            return true;
        }

        if ($this->resource === null || in_array($parameter->getName(), ['data', 'user'], true) || $parameter->getAttributes(ContextualAttribute::class, ReflectionAttribute::IS_INSTANCEOF) !== []) {
            return false;
        }

        $type = Reflector::getParameterClassName($parameter);

        return $type !== null && is_a($this->resource->getModel(), $type, true);
    }

    protected function invokeHandler(int | string | null $key, mixed $data, ?Context $context, ?ActionReceipt $receipt = null): mixed
    {
        abort_if($this->approval !== null && ! $this->isApprovedRun, 409, Localization::get('filament-actions::approval.errors.required'));

        if ($this->handler === null) {
            throw new LogicException("Action [{$this->key}] needs a handler class to run outside a page.");
        }

        $user = Context::currentUser() ?? throw new AuthenticationException;
        $handler = app($this->handler);

        if (! is_callable($handler)) {
            throw new LogicException("Action handler [{$this->handler}] must be invokable.");
        }

        $named = ['data' => $data, 'user' => $user];

        if ($receipt !== null) {
            $named['receiptId'] = $receipt->id;
        }

        $arguments = [];
        $record = null;

        foreach (new ReflectionMethod($handler, '__invoke')->getParameters() as $parameter) {
            $name = $parameter->getName();

            if (Reflector::getParameterClassName($parameter) === self::class) {
                $arguments[$name] = $this;

                continue;
            }

            if (array_key_exists($name, $named)) {
                $arguments[$name] = $named[$name];

                continue;
            }

            if ($name === 'record') {
                $arguments[$name] = $record ??= $this->checkedRecord ?? $this->resolveHandlerRecord($key, $context);

                continue;
            }

            if ($parameter->getAttributes(ContextualAttribute::class, ReflectionAttribute::IS_INSTANCEOF) !== []) {
                continue;
            }

            $type = Reflector::getParameterClassName($parameter);

            if ($type === null) {
                continue;
            }

            $isRecord = $this->isRecordParameter($parameter);

            if (is_a($type, Authenticatable::class, true) && $user instanceof $type) {
                if ($isRecord) {
                    throw new LogicException("Ambiguous action parameter [{$name}]. Use the parameter name [user] or [record].");
                }

                $arguments[$name] = $user;
            } elseif ($isRecord) {
                $arguments[$name] = $record ??= $this->checkedRecord ?? $this->resolveHandlerRecord($key, $context);
            } elseif (is_a($type, Model::class, true) && ! app()->bound($type) && ! $parameter->isDefaultValueAvailable()) {
                throw new LogicException("Action [{$this->key}] cannot resolve model [{$type}] without a matching resource or container binding.");
            }
        }

        if (($key !== null || $this->checkedRecord !== null) && ($record === null)) {
            throw new LogicException("Action [{$this->key}] does not take a record.");
        }

        $accepted = null;
        $target = $record instanceof Record ? $record->key : $record?->getKey();
        $this->acceptWork = $this->isBulk ? static fn (): never => throw new LogicException("Bulk actions can't accept background work.") : function () use ($receipt, $target, $record, $context, &$accepted): ActionReceipt {
            $receipts = app(ActionReceipts::class);

            if ($receipt !== null) {
                if (! $receipts->accept($receipt->id)) {
                    throw new LogicException('The action receipt was already resolved.');
                }

                return $accepted = new ActionReceipt($receipt->id, 'accepted');
            }

            if ($this->isRetryable()) {
                throw new LogicException('Use `attempt()` to accept retryable work.');
            }

            $identity = $this->acceptedReceiptIdentity($context);

            if ($this->approvalId !== null) {
                $identity['approval'] = $this->approvalId;
            }
            $identity['target'] = match (true) {
                $record === null => null,
                is_string($target), is_int($target) => (string) $target,
                default => throw new LogicException('Accepting work requires a saved record.'),
            };
            [$accepted] = $receipts->claim($identity, [], accepted: true);

            return $accepted;
        };

        try {
            $result = app()->call($handler, $arguments);

            if (($accepted !== null || ($result instanceof ActionReceipt && $result->outcome === 'accepted')) && $result !== $accepted) {
                throw new LogicException('Return the receipt from `accept()` in the action handler.');
            }

            return $result;
        } catch (Throwable $exception) {
            if ($accepted !== null) {
                app(ActionReceipts::class)->unknown($accepted->id);
            }

            throw $exception;
        } finally {
            $this->acceptWork = null;
        }
    }

    /** @param Builder<Model> | null $query */
    private function resolveHandlerRecord(int | string | null $key, ?Context $context, ?Builder $query = null, bool $lock = false): Model
    {
        $resource = $this instanceof RecordAction ? $this->records($context) : ($this->resource ?? throw new LogicException("Action [{$this->key}] needs a resource."));

        if ($context !== null) {
            $model = $resource->getModel();
            $subject = $context->getSubject();

            if (! ($subject instanceof $model) || ! $subject->exists) {
                throw new LogicException("Action [{$this->key}] needs a saved [{$model}] subject.");
            }

            $key = $subject->getKey();
        }

        if (! is_string($key) && ! is_int($key)) {
            throw new LogicException("Action [{$this->key}] needs a record key.");
        }

        if ($this->requiresTrashedRecord) {
            $query ??= $resource->scopedQuery(withTrashed: true);
        }

        $record = $resource->resolveActionRecord($key, $query, $lock);

        if ($this->expectedRecord !== null && ! $record->is($this->expectedRecord)) {
            throw new ModelNotFoundException;
        }

        if ($this->parentRelationship !== null) {
            $relation = $this->parentRelationship->resolve($resource, $lock);
            ParentRelationship::requireMember($context ?? app(Context::class, ['request' => request()]), $relation, $record, $lock);
        }

        if (isset($subject) && ! $record->is($subject)) {
            abort(404);
        }

        if (isset($subject) && $this->parentRelationship !== null) {
            ParentRelationship::keepLink($subject, $record);
        }

        return $record;
    }

    /** @internal */
    public function repeaterAction(string $operation, Closure $handler): static
    {
        $this->action($handler);
        $this->repeaterOperation = $operation;

        return $this;
    }

    /**
     * @param  string | Expression<string> | Closure | null  $url
     * @param  bool | Expression<bool> | Closure | null  $shouldOpenInNewTab
     */
    public function url(string | Expression | Closure | null $url, bool | Expression | Closure | null $shouldOpenInNewTab = null): static
    {
        $this->clearOperation(keepClose: true);
        $this->url = $url;

        if ($shouldOpenInNewTab !== null) {
            $this->openUrlInNewTab($shouldOpenInNewTab);
        }

        return $this;
    }

    /** @internal */
    public function isUrlAction(): bool
    {
        return filled($this->url) && $this->getMethods() === [] && $this->getSurfaces() === [];
    }

    /** @internal */
    public function isWriting(): bool
    {
        return $this->submitsForm !== null || $this->action?->isWriting() === true;
    }

    public function validate(): void
    {
        parent::validate();

        if ($this->refreshForm !== null) {
            if ($this->submitsForm !== null || $this->closesSurface || $this->url !== null) {
                throw new LogicException('refreshForm() cannot be combined with submit(), close() or url().');
            }

            $only = $this->refreshForm['only'] ?? [];

            if (! array_is_list($only) || ! array_all($only, static fn (mixed $path): bool => is_string($path) && filled($path))) {
                throw new LogicException('refreshForm() requires a list of non-empty state paths.');
            }
        }

        if ($this->page !== null || $this->dispatch !== null || $this->shouldMarkAsRead !== false || $this->shouldMarkAsUnread !== false) {
            throw new LogicException('page(), dispatch(), markAsRead() and markAsUnread() only work on notification buttons.');
        }

        if ($this->closesSurface && $this->url !== null) {
            throw new LogicException('close() cannot be combined with url() outside a notification.');
        }

        if (isset($this->options['resetFormAfterSubmit']) && $this->submitsForm === null) {
            throw new LogicException('resetFormAfterSubmit() requires a submit action.');
        }

        if ($this->action === null && ($this->before !== null || $this->after !== null)) {
            throw new LogicException('before() and after() require an action handler.');
        }

        if ($this->shouldValidateParentForm() && ! $this->action?->isWriting()) {
            throw new LogicException('validateParentForm() requires a writing action.');
        }

        if ($this->cancelParentActions === '' || $this->cancelParentActionsOnClose === '') {
            throw new LogicException('A parent action key cannot be empty.');
        }

        if ($this->cancelParentActions !== false && ($this->submitsForm !== null || $this->closesSurface || $this->url !== null)) {
            throw new LogicException('Only an independent action can cancel parent actions on success.');
        }

        if (isset($this->methods['action'])) {
            throw new LogicException('The action method is reserved for the action handler.');
        }

        if (isset($this->methods['validateParentForm'])) {
            throw new LogicException('The validateParentForm method is reserved for parent validation.');
        }
    }

    public function getMethods(): array
    {
        // Form handlers must only be reachable after validation through `applySurface`.
        return [
            ...parent::getMethods(),
            ...($this->authorizeResultUsing !== null ? ['actionResult' => Method::make(function (Context $context, array $arguments): ActionReceipt {
                if (! is_string($arguments['requestId'] ?? null)) {
                    abort(422);
                }

                if ($context->getResolvedComponent()?->isRecordAction()) {
                    return $this->resolveResult($arguments['requestId'], null, $context);
                }

                return $this instanceof FileAction
                    ? $this->resolveResult($arguments['requestId'], null, page: $context)
                    : $this->result($arguments['requestId']);
            })] : []),
            ...($this->actionSchema === null && ($method = $this->actionMethod()) !== null ? ['action' => $method] : []),
            ...($this->shouldValidateParentForm() && $this->hasModal() ? ['validateParentForm' => Method::write(static fn (): null => null)] : []),
        ];
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);

        $subject = $context->getSubject();

        if ($this->handler !== null && $this->requiresReadIdentifier && $this->resource !== null && ($subject instanceof Model || $subject instanceof Record)) {
            $props['arguments'] = (object) [...(array) ($props['arguments'] ?? []), 'readIdentifier' => $this->resource->getReadIdentifier($subject)];
        }

        foreach (['successNotification', 'failureNotification'] as $name) {
            if (($props[$name] ?? null) instanceof Notification) {
                $props[$name] = $props[$name]->popup();
            }
        }

        if ($props['trigger'] === 'iconButton' && ! isset($props['icon'])) {
            throw new LogicException('An icon button needs an icon.');
        }

        $hasModal = $this->hasModal();
        $conditional = $this->requiresConfirmation !== null && $hasModal && $this->hasOperation() && $this->actionSchema === null
            && (! isset($this->surfaces['modal']) || ! $this->configuredModal()->hasBody());

        return [
            ...$props,
            ...($this->isRetryable() ? ['retryable' => true] : []),
            ...($this->modalLabel !== null ? ['modalLabel' => $this->modalLabel] : []),
            'url' => $context->prop('url', $this->url, $this),
            'action' => $this->actionSchema === null && $this->action !== null ? [
                'method' => 'action',
                'writing' => $this->action->isWriting(),
                ...($this->formComponentToSave !== null ? ['savesFormComponent' => true] : []),
                ...($this->repeaterOperation === null ? [] : ['repeaterOperation' => $this->repeaterOperation]),
            ] : null,
            ...($hasModal ? ['surface' => 'modal'] : []),
            ...($this->shouldValidateParentForm() ? ['validateParentForm' => true] : []),
            ...($hasModal || str_contains($this->getKey() ?? '', '.') ? ['actionName' => $this->getKey()] : []),
            ...($this->hasHiddenTrigger && ($hasModal || $this->action !== null) ? ['hiddenTrigger' => true] : []),
            ...($conditional ? ['requiresConfirmation' => $this->evaluateBoolean($this->requiresConfirmation, $context, 'requiresConfirmation')] : []),
            ...($this->cancelParentActions !== false ? ['cancelParentActions' => $this->cancelParentActions] : []),
            ...($this->cancelParentActionsOnClose !== false ? ['cancelParentActionsOnClose' => $this->cancelParentActionsOnClose] : []),
            ...($this->submitsForm !== null ? ['submit' => $this->submitsForm] : []),
            ...($this->refreshForm !== null ? ['refreshForm' => $this->refreshForm] : []),
            ...($this->closesSurface ? ['close' => true] : []),
        ];
    }

    /**
     * Renders the props of a trigger whose owner runs it in the browser, such as the button that opens filters.
     *
     * @internal
     *
     * @return array<string, mixed>
     */
    public function renderStandaloneTrigger(Context $context): array
    {
        $triggerContext = $context->inside('');
        $trigger = ['props' => $this->getTriggerProps($triggerContext)];

        if ($attributes = $this->getExtraAttributes($triggerContext)) {
            $trigger['props']['extraAttributes'] = (object) $attributes;
        }
        $expressions = $triggerContext->getExpressions();

        if ($disabled = $this->getDisabledExpression()) {
            $expressions['disabled'] = $disabled->toArray($triggerContext->getContainer());
        }

        if ($expressions !== []) {
            $trigger['expressions'] = (object) $expressions;
        }
        $modal = $this->getSurfaces()['modal'] ?? null;

        if ($modal instanceof Modal) {
            $trigger['modal'] = $modal->presentation($triggerContext);
        }

        return $trigger;
    }
}
