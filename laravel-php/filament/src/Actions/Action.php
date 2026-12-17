<?php

namespace Filament\Actions;

use Closure;
use Filament\Actions\Concerns\RunsActions;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Field;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Schemas\Components\Button;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Trigger;
use Filament\Schemas\Method;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\ContextualAttribute;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Reflector;
use LogicException;
use ReflectionAttribute;
use ReflectionMethod;

class Action extends ActionTrigger
{
    use RunsActions;

    /** @var Schema | Closure(mixed ...): (list<Component | string | Htmlable> | Schema) | null */
    protected Schema | Closure | null $actionSchema = null;

    /** @var array<string, mixed> | Closure(mixed ...): array<string, mixed> | null */
    protected array | Closure | null $fillForm = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool | null */
    protected bool | Expression | Closure | null $requiresConfirmation = null;

    protected ?string $modalLabel = null;

    protected bool | string $cancelParentActions = false;

    protected bool | string $cancelParentActionsOnClose = false;

    protected string | true | null $submitsForm = null;

    protected bool $closesSurface = false;

    protected bool $hasHiddenTrigger = false;

    protected bool $requiresEnabledOwner = false;

    protected string | Expression | Closure | null $url = null;

    protected ?Method $action = null;

    /** @var class-string | null */
    protected ?string $handler = null;

    protected ?Closure $ensureRegistered = null;

    protected ?Resource $resource = null;

    protected ?string $repeaterOperation = null;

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

    public function successNotificationTitle(string | Expression | Closure | null $title): static
    {
        return $this->option('successNotificationTitle', $title);
    }

    public function failureNotificationTitle(string | Expression | Closure | null $title): static
    {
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
            $current = clone $this->configuredModal();
            $result = $modal($current);

            if ($result !== null && ! $result instanceof Modal) {
                throw new LogicException('A modal callback must return a modal or nothing.');
            }

            $modal = $result ?? $current;
        }

        return $this->surface('modal', $modal);
    }

    protected function configuredModal(): Modal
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
        $this->actionSchema = $components === null || $components instanceof Closure ? $components : Schema::from($components);

        return $this;
    }

    /** @return array<string, array{type: string, required: bool, minLength?: int, maxLength?: int}> */
    public function getInputDefaults(): array
    {
        if (! $this->actionSchema instanceof Schema) {
            throw new LogicException("Define input explicitly for action [{$this->key}] without a fixed schema.");
        }

        $inputs = [];
        $names = [];

        foreach ($this->actionSchema->getComponents() as $component) {
            if ($component::class === Text::class) {
                continue;
            }

            if (! $component instanceof Field) {
                throw new LogicException("Define input explicitly for action [{$this->key}] with a non-field component.");
            }

            // Even a field with `submitted(false)` can validate another field's state.
            $name = $component->getName();

            if (isset($names[$name]) || ! preg_match('/\A[a-zA-Z_][a-zA-Z0-9_-]*\z/', $name)) {
                throw new LogicException("Define input explicitly for action [{$this->key}]. Each input needs a unique, flat name, got [{$name}].");
            }

            $names[$name] = true;
            $input = $component->getActionInput();

            if ($input !== null) {
                $inputs[$name] = $input;
            }
        }

        return $inputs;
    }

    /** @param array<string, mixed> | Closure | null $data */
    public function fillForm(array | Closure | null $data): static
    {
        $this->fillForm = $data;

        return $this;
    }

    protected function hasOperation(): bool
    {
        return $this->action !== null || $this->url !== null || $this->submitsForm !== null || $this->closesSurface;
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

        if (! $this->hasModal()) {
            return $surfaces;
        }

        if (in_array($this->repeaterOperation, ['collapse', 'expand', 'collapseAll', 'expandAll'], true)) {
            throw new LogicException("A repeater's {$this->repeaterOperation} action runs in the browser, so it can't open a modal.");
        }

        $modal = $this->configuredModal();

        if ($this->actionSchema !== null) {
            if ($this->hasOperation() && ! $this->action?->isWriting()) {
                throw new LogicException('An action form requires a writing action.');
            }

            $modal = $modal->withActionSchema(
                $this->actionSchema,
                $this->fillForm,
                $this->actionMethod(),
            );
        } elseif ($this->hasOperation()) {
            $modal = $modal->withOperation();
        }

        $label = $this->label;
        $surfaces['modal'] = $modal->withDefaultHeading($label instanceof Closure ? fn (Context $context): string => $this->evaluate($label, $context) : $label);

        return $surfaces;
    }

    public function submit(?string $form = null): static
    {
        $this->action(null);
        $this->submitsForm = $form ?? true;

        return $this;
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

    public function close(bool $condition = true): static
    {
        $this->action(null);
        $this->closesSurface = $condition;

        return $this;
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

        $this->handler = is_string($action) ? $action : null;
        $this->action = match (true) {
            is_string($action) => Method::write(static fn (Action $action, Context $context, array $data): mixed => $action->invokeHandler(null, $data, $context)),
            $action instanceof Closure => Method::write($action),
            $action instanceof Method => $action,
            default => null,
        };
        $this->repeaterOperation = null;
        $this->url = null;
        $this->submitsForm = null;
        $this->closesSurface = false;

        return $this;
    }

    /** @internal */
    public function bindRegistration(Closure $ensureRegistered, ?Resource $resource): static
    {
        $this->ensureRegistered = $ensureRegistered;
        $this->resource = $resource;

        return $this;
    }

    public function run(int | string | null $key = null, mixed $data = []): mixed
    {
        return $this->invokeHandler($key, $data, null);
    }

    private function invokeHandler(int | string | null $key, mixed $data, ?Context $context): mixed
    {
        if ($this->handler === null) {
            throw new LogicException("Action [{$this->key}] needs a handler class to run outside a page.");
        }

        $this->ensureRegistered?->__invoke();
        $user = Context::currentUser() ?? throw new AuthenticationException;
        $handler = app($this->handler);

        if (! is_callable($handler)) {
            throw new LogicException("Action handler [{$this->handler}] must be invokable.");
        }

        $named = ['data' => $data, 'user' => $user];
        $arguments = [];
        $record = null;

        foreach (new ReflectionMethod($handler, '__invoke')->getParameters() as $parameter) {
            $name = $parameter->getName();

            if (array_key_exists($name, $named)) {
                $arguments[$name] = $named[$name];

                continue;
            }

            if ($name === 'record') {
                $arguments[$name] = $record ??= $this->resolveHandlerRecord($key, $context);

                continue;
            }

            if ($parameter->getAttributes(ContextualAttribute::class, ReflectionAttribute::IS_INSTANCEOF) !== []) {
                continue;
            }

            $type = Reflector::getParameterClassName($parameter);

            if ($type === null) {
                continue;
            }

            $isRecord = $this->resource !== null && is_a($this->resource->getModel(), $type, true);

            if (is_a($type, Authenticatable::class, true) && $user instanceof $type) {
                if ($isRecord) {
                    throw new LogicException("Ambiguous action parameter [{$name}]. Use the parameter name [user] or [record].");
                }

                $arguments[$name] = $user;
            } elseif ($isRecord) {
                $arguments[$name] = $record ??= $this->resolveHandlerRecord($key, $context);
            } elseif (is_a($type, Model::class, true) && ! app()->bound($type) && ! $parameter->isDefaultValueAvailable()) {
                throw new LogicException("Action [{$this->key}] cannot resolve model [{$type}] without a matching resource or container binding.");
            }
        }

        if (($key !== null) && ($record === null)) {
            throw new LogicException("Action [{$this->key}] does not take a record.");
        }

        return app()->call($handler, $arguments);
    }

    private function resolveHandlerRecord(int | string | null $key, ?Context $context): Model
    {
        $resource = $this->resource ?? throw new LogicException("Action [{$this->key}] needs a resource.");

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

        return $resource->resolveActionRecord($key);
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
        $this->action(null);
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

    public function validate(): void
    {
        parent::validate();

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
            ...($this->actionSchema === null && ($method = $this->actionMethod()) !== null ? ['action' => $method] : []),
            ...($this->shouldValidateParentForm() && $this->hasModal() ? ['validateParentForm' => Method::write(static fn (): null => null)] : []),
        ];
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);

        if ($props['trigger'] === 'iconButton' && ! isset($props['icon'])) {
            throw new LogicException('An icon button needs an icon.');
        }

        $hasModal = $this->hasModal();
        $conditional = $this->requiresConfirmation !== null && $hasModal && $this->hasOperation() && $this->actionSchema === null
            && (! isset($this->surfaces['modal']) || ! $this->configuredModal()->hasBody());

        return [
            ...$props,
            ...($this->modalLabel !== null ? ['modalLabel' => $this->modalLabel] : []),
            'url' => $context->prop('url', $this->url, $this),
            'action' => $this->actionSchema === null && $this->action !== null ? [
                'method' => 'action',
                'writing' => $this->action->isWriting(),
                ...($this->repeaterOperation === null ? [] : ['repeaterOperation' => $this->repeaterOperation]),
            ] : null,
            ...($hasModal ? ['surface' => 'modal'] : []),
            ...($this->shouldValidateParentForm() ? ['validateParentForm' => true] : []),
            ...($hasModal || str_contains($this->getKey() ?? '', '.') ? ['actionName' => $this->getKey()] : []),
            ...($this->hasHiddenTrigger && $hasModal ? ['hiddenTrigger' => true] : []),
            ...($conditional ? ['requiresConfirmation' => $this->evaluateBoolean($this->requiresConfirmation, $context, 'requiresConfirmation')] : []),
            ...($this->cancelParentActions !== false ? ['cancelParentActions' => $this->cancelParentActions] : []),
            ...($this->cancelParentActionsOnClose !== false ? ['cancelParentActionsOnClose' => $this->cancelParentActionsOnClose] : []),
            ...($this->submitsForm !== null ? ['submit' => $this->submitsForm] : []),
            ...($this->closesSurface ? ['close' => true] : []),
        ];
    }
}
