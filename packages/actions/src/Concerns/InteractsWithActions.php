<?php

namespace Filament\Actions\Concerns;

use Closure;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Filament\Actions\Action;
use Filament\Actions\Enums\ActionStatus;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Contracts\ExposesStateToActionData;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Components\ViewComponent;
use Filament\Support\Events\RecordChangedBroadcast;
use Filament\Support\Exceptions\Cancel;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Livewire\Partials\PartialsComponentHook;
use Filament\Support\View\Concerns\InteractsWithLivewireRendering;
use Filament\Tables\Columns\Column;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;
use Throwable;
use WeakMap;

use function Livewire\store;

trait InteractsWithActions /** @phpstan-ignore trait.unused */
{
    use InteractsWithLivewireRendering;
    use WithRateLimiting;

    /**
     * @var array<array<string, mixed>> | null
     */
    public ?array $mountedActions = [];

    protected ?int $originallyMountedActionIndex = null;

    protected int $mountActionNestingLevel = 0;

    protected bool $isResolvingActionToMount = false;

    /**
     * @var mixed
     */
    #[Url(as: 'action')]
    #[Locked]
    public $defaultAction = null;

    /**
     * @var mixed
     */
    #[Url(as: 'actionArguments')]
    #[Locked]
    public $defaultActionArguments = null;

    /**
     * @var mixed
     */
    #[Url(as: 'actionContext')]
    #[Locked]
    public $defaultActionContext = null;

    /**
     * @var mixed
     */
    #[Url(as: 'tableAction')]
    #[Locked]
    public $defaultTableAction = null;

    /**
     * @var mixed
     */
    #[Url(as: 'tableActionRecord')]
    #[Locked]
    public $defaultTableActionRecord = null;

    /**
     * @var mixed
     */
    #[Url(as: 'tableActionArguments')]
    #[Locked]
    public $defaultTableActionArguments = null;

    /** @var mixed */
    #[Url(as: 'actionComponent')]
    #[Locked]
    public $defaultActionComponent = null;

    #[Locked]
    public bool $hasDefaultActionMounted = false;

    #[Locked]
    public bool $hasDefaultTableActionMounted = false;

    /**
     * @var array<string, Action>
     */
    protected array $cachedActions = [];

    /**
     * @var array<Action> | null
     */
    protected ?array $cachedMountedActions = null;

    /**
     * @var array<string, mixed> | null
     */
    protected ?array $cachedMountedActionContext = null;

    /**
     * @var array<Action> | null
     */
    protected ?array $resolvingMountedActions = null;

    /**
     * Track explicit updates per active call, rather than replaying raw mount
     * arguments that may predate `bootUsing()` normalization.
     *
     * @var array<array{action: Action, arguments: array<string, mixed>}>
     */
    protected array $mountedActionArgumentUpdates = [];

    protected bool $hasActionsModalRendered = false;

    /**
     * @return array<array<string, mixed>>
     */
    #[Unexposed]
    public function getActionEventListeners(Action $action): array
    {
        return [
            ...$this->getActionLivewireListeners($action),
            ...$this->getActionWebSocketListeners($action),
        ];
    }

    /**
     * @return array<array<string, mixed>>
     */
    protected function getActionWebSocketListeners(Action $action): array
    {
        if (
            blank(config('filament.broadcasting.echo'))
            || (class_exists(Filament::class) && (Filament::getCurrentPanel()?->hasBroadcasting() === false))
            || (! $this->isActionMounted($action))
        ) {
            return [];
        }

        $listeners = [];

        foreach ($action->getWebSocketListeners() as $name => $configuration) {
            [$channel, $eventName] = array_pad(explode(',', $name, 2), 2, null);
            $channelType = 'channel';

            foreach (['private' => 'private', 'presence' => 'join', 'encrypted-private' => 'encryptedPrivate'] as $prefix => $method) {
                if (str_starts_with($channel, "{$prefix}:")) {
                    $channelType = $method;
                    $channel = substr($channel, strlen($prefix) + 1);

                    break;
                }
            }

            if (blank($channel) || blank($eventName) || str_starts_with($name, 'echo:') || str_starts_with($name, 'echo-')) {
                throw new InvalidArgumentException("Invalid action WebSocket listener [{$name}]. Use [channel,event], [private:channel,event], or [presence:channel,event] without an Echo prefix.");
            }

            $listeners[] = [
                ...Arr::except($configuration, ['callback']),
                'key' => $action->getNestingIndex() . ':webSocket:' . $name,
                'channel' => $channel,
                'channelType' => $channelType,
                'eventName' => $eventName,
                'parameters' => [$action->getNestingIndex(), $name],
                'refreshMethod' => 'callActionWebSocketListener',
            ];
        }

        return $listeners;
    }

    /**
     * @return array<array<string, mixed>>
     */
    protected function getActionLivewireListeners(Action $action): array
    {
        if (! $this->isActionMounted($action)) {
            return [];
        }

        $listeners = [];

        foreach ($action->getLivewireListeners() as $name => $callback) {
            $listeners[] = [
                'key' => $action->getNestingIndex() . ':livewire:' . $name,
                'eventType' => 'livewire',
                'eventName' => $name,
                'parameters' => [$action->getNestingIndex(), $name],
                'refreshMethod' => 'callActionLivewireListener',
            ];
        }

        return $listeners;
    }

    protected function resolveActionForEventListener(int $actionNestingIndex): ?Action
    {
        if (! array_key_exists($actionNestingIndex, $this->mountedActions ?? [])) {
            return null;
        }

        $action = $this->getMountedAction($actionNestingIndex);

        abort_unless($action instanceof Action, 404);

        foreach (array_slice($this->getMountedActions(), 0, $actionNestingIndex + 1) as $parentAction) {
            $parentAction->clearVisibilityCache();
            abort_unless($parentAction->isAuthorized() && (! $parentAction->isDisabled()), 403);
        }

        return $action;
    }

    protected function renderActionForEvent(Action $action): ?Schema
    {
        $schema = $this->getMountedActionSchema(mountedAction: $action);

        app(PartialsComponentHook::class)->renderPartial($this, fn (): array => [
            "action-modals.{$action->getNestingIndex()}" => $action->renderModal(),
        ]);

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    #[Exposed]
    public function callActionWebSocketListener(int $actionNestingIndex, string $name, array $event = []): bool
    {
        return $this->callActionEventListener($actionNestingIndex, $name, $event, isWebSocket: true);
    }

    /**
     * @param  array<string, mixed>  $event
     */
    #[Exposed]
    public function callActionLivewireListener(int $actionNestingIndex, string $name, array $event = []): bool
    {
        return $this->callActionEventListener($actionNestingIndex, $name, $event, isWebSocket: false);
    }

    /**
     * @param  array<string, mixed>  $event
     */
    protected function callActionEventListener(int $actionNestingIndex, string $name, array $event, bool $isWebSocket): bool
    {
        if (! $action = $this->resolveActionForEventListener($actionNestingIndex)) {
            return false;
        }

        if ($isWebSocket) {
            abort_if(blank($this->getActionWebSocketListeners($action)), 404);
        }

        $listeners = $isWebSocket ? $action->getWebSocketListeners() : $action->getLivewireListeners();

        abort_unless(array_key_exists($name, $listeners), 404);

        $schema = $this->renderActionForEvent($action);

        $action->evaluate($isWebSocket ? $listeners[$name]['callback'] : $listeners[$name], ['event' => $event, 'schema' => $schema, 'form' => $schema]);

        return true;
    }

    /**
     * @return array<string, mixed> | null
     */
    #[Exposed]
    #[Renderless]
    public function authorizeActionRecordUpdates(int $actionNestingIndex, string $name, string $socketId): ?array
    {
        if (! $action = $this->resolveActionForEventListener($actionNestingIndex)) {
            return null;
        }

        if (
            blank($this->getActionWebSocketListeners($action))
            || (($action->getWebSocketListeners()[$name]['authorizationMethod'] ?? null) !== 'authorizeActionRecordUpdates')
        ) {
            return null;
        }

        Validator::make(['socketId' => $socketId], ['socketId' => ['required', 'regex:/\A\d+\.\d+\z/']])->validate();

        $request = clone request();
        $request->replace([
            'channel_name' => 'private-' . RecordChangedBroadcast::getChannel($action->getRecord()),
            'socket_id' => $socketId,
        ]);

        return Broadcast::connection()->validAuthenticationResponse($request, true);
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    #[Unexposed]
    public function generateActionModalsHtml(): HtmlString
    {
        if (ViewComponent::hasPublishedEmbeddedViewOverride('filament-actions::components.modals')) {
            return new HtmlString(view('filament-actions::components.modals')->render());
        }

        if ($this->hasActionsModalRendered) {
            return new HtmlString('');
        }

        $mountedActions = $this->getMountedActions();
        $mountedActionsCount = count($mountedActions);
        $mountedActionIndex = 0;

        ob_start(); ?>

        <div
            wire:partial="action-modals"
            x-data="filamentActionModals({
                    livewireId: <?= Js::from($this->getId()) ?>,
                })"
            style="height: 0"
        >
            <?= $this->generateMorphMarkerHtml(); ?>
            <?php foreach ($this->iterateRenderLoop($mountedActions) as $action) { ?>
                <?= $this->generateMorphMarkerHtml(); ?>
                <?php if ((++$mountedActionIndex < $mountedActionsCount) || $this->mountedActionShouldOpenModal()) { ?>
                    <?= e($action->toModalHtmlable()) ?>
                <?php } ?>
                <?= $this->generateMorphMarkerHtml(isEnd: true); ?>
            <?php } ?>
            <?= $this->generateMorphMarkerHtml(isEnd: true); ?>
        </div>

        <?php if ($this->shouldMountDefaultActions()) { ?>
            <div wire:init="mountDefaultActions"></div>
        <?php } ?>

        <?php
        $this->hasActionsModalRendered = true;

        return new HtmlString(ob_get_clean());
    }

    #[Unexposed]
    public function getDefaultActionUrlIdentifier(): ?string
    {
        return null;
    }

    protected function getDefaultActionUrlTarget(): mixed
    {
        return $this->defaultActionComponent;
    }

    protected function isDefaultActionUrlTarget(): bool
    {
        $identifier = $this->getDefaultActionUrlIdentifier();
        $target = $this->getDefaultActionUrlTarget();

        return filled($identifier) && is_scalar($target) && ((string) $target === $identifier);
    }

    #[Unexposed]
    public function shouldMountDefaultActions(): bool
    {
        if (! $this->isDefaultActionUrlTarget()) {
            return false;
        }

        if ((! $this->hasDefaultTableActionMounted) && is_scalar($this->defaultTableAction) && filled($this->defaultTableAction) && ($this instanceof HasTable) && (! $this->isTableLoaded())) {
            return false;
        }

        return ((! $this->hasDefaultActionMounted) && is_scalar($this->defaultAction) && filled($this->defaultAction))
            || ((! $this->hasDefaultTableActionMounted) && is_scalar($this->defaultTableAction) && filled($this->defaultTableAction) && ($this instanceof HasTable) && $this->isTableLoaded());
    }

    #[Exposed]
    public function mountDefaultActions(): void
    {
        if (! $this->shouldMountDefaultActions()) {
            return;
        }

        $defaultAction = $this->defaultAction;
        $defaultActionArguments = $this->defaultActionArguments;
        $defaultActionContext = $this->getDefaultActionUrlContext();

        if ((! $this->hasDefaultTableActionMounted) && is_scalar($this->defaultTableAction) && filled($this->defaultTableAction) && ($this instanceof HasTable) && $this->isTableLoaded()) {
            $this->hasDefaultTableActionMounted = true;

            if (($this->defaultTableActionRecord === null) || is_string($this->defaultTableActionRecord) || is_int($this->defaultTableActionRecord)) {
                $this->mountAction(
                    (string) $this->defaultTableAction,
                    is_array($this->defaultTableActionArguments) ? $this->defaultTableActionArguments : [],
                    $this->getDefaultTableActionUrlContext(),
                );
            }
        }

        if ((! $this->hasDefaultActionMounted) && is_scalar($defaultAction) && filled($defaultAction)) {
            $this->hasDefaultActionMounted = true;

            if (isset($defaultActionContext['schemaComponent']) && (! is_string($defaultActionContext['schemaComponent']))) {
                return;
            }

            if (isset($defaultActionContext['recordKey']) && (! is_string($defaultActionContext['recordKey'])) && (! is_int($defaultActionContext['recordKey']))) {
                return;
            }

            $this->mountAction(
                (string) $defaultAction,
                is_array($defaultActionArguments) ? $defaultActionArguments : [],
                $defaultActionContext,
            );
        }
    }

    /**
     * Context for the `mountAction()` call that opens the `?action=` default action on
     * page load. `mountedFromUrl` is forced on last, so a crafted `?actionContext=` value
     * cannot unset it to run a modal-less action.
     *
     * @return array<string, mixed>
     */
    #[Unexposed]
    public function getDefaultActionUrlContext(): array
    {
        return array_merge(
            is_array($this->defaultActionContext) ? $this->defaultActionContext : [],
            ['mountedFromUrl' => true],
        );
    }

    /**
     * @return array<string, mixed>
     */
    #[Unexposed]
    public function getDefaultTableActionUrlContext(): array
    {
        return [
            'table' => true,
            'recordKey' => $this->defaultTableActionRecord,
            'mountedFromUrl' => true,
        ];
    }

    #[Unexposed]
    public function bootedInteractsWithActions(): void
    {
        if (filled($originallyMountedActionIndex = array_key_last($this->mountedActions))) {
            $this->originallyMountedActionIndex = $originallyMountedActionIndex;
        }

        $this->cacheTraitActions();

        // Boot the InteractsWithTable trait first so the table object is available.
        if (! ($this instanceof HasTable)) {
            if (empty($this->cacheMountedActions($this->mountedActions))) {
                $this->mountedActions = [];
            }
        }
    }

    #[Unexposed]
    public function updatedInteractsWithActions(string $statePath): void
    {
        $statePathSegments = explode('.', $statePath);

        if ($statePathSegments[0] !== 'mountedActions') {
            return;
        }

        // Modal fields are bound to `mountedActions.{index}.data`, which does not decide which actions are mounted.
        if (($statePathSegments[2] ?? null) === 'data') {
            return;
        }

        // The stack was resolved and its schemas were cached before this update replaced it. Resolve it again,
        // with the restore checks, rather than handing a new entry the action or schema cached for its index.
        foreach ($this->cachedMountedActions ?? [] as $action) {
            $action->mountedParentAction(null);
        }

        $this->cachedMountedActions = null;

        $this->forgetCachedMountedActionSchemas();
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $context
     */
    #[Exposed]
    public function mountAction(string $name, array $arguments = [], array $context = []): mixed
    {
        $this->mountActionNestingLevel++;

        try {
            $this->mountedActions[] = [
                'name' => $name,
                'arguments' => $arguments,
                'context' => $context,
            ];

            // `cacheMountedActions()` skips the availability check for this entry only, since its
            // authorization notification is sent below.
            $this->isResolvingActionToMount = true;

            try {
                $action = $this->getMountedAction();
            } catch (ActionNotResolvableException $exception) {
                $action = null;
            } finally {
                $this->isResolvingActionToMount = false;
            }

            if (! $action) {
                $this->unmountAction(cancelParentActions: false);

                return null;
            }

            if (
                ($this instanceof HasTable) &&
                $action->hasCanAccessSelectedRecords() &&
                method_exists($this, 'flushCachedTableRecords')
            ) {
                $this->flushCachedTableRecords();
            }

            if ($action->isDisabled() || (filled($action->getUrl()) && (! $action->isLivewireClickHandlerEnabled()))) {
                $this->unmountAction(cancelParentActions: false);

                return null;
            }

            // Keep a reference to this entry since the action's mount lifecycle may replace it.
            $mountedActionState = &$this->mountedActions[$action->getNestingIndex()];

            try {
                if (
                    $action->hasAuthorizationNotification() &&
                    ($response = $action->getAuthorizationResponseWithMessage())->denied()
                ) {
                    $action->sendUnauthorizedNotification($response);

                    throw new Cancel;
                }

                if (($actionComponent = $action->getSchemaComponent()) instanceof ExposesStateToActionData) {
                    foreach ($actionComponent->getChildSchemas() as $actionComponentChildSchema) {
                        if ($actionComponentChildSchema->isDirectlyHidden()) {
                            continue;
                        }

                        $actionComponentChildSchema->validate();
                    }
                }

                $hasSchema = $this->mountedActionHasSchema(mountedAction: $action);

                if ($hasSchema) {
                    $action->callBeforeFormFilled();
                }

                $schema = $this->getMountedActionSchema(mountedAction: $action);

                $action->mount([
                    'form' => $schema,
                    'schema' => $schema,
                ]);

                if ($hasSchema) {
                    $action->callAfterFormFilled();
                }
            } catch (Halt $exception) {
                $this->unmountAction(cancelParentActions: false);

                return null;
            } catch (Cancel $exception) {
                $this->unmountAction(cancelParentActions: false);

                return null;
            } catch (ValidationException $exception) {
                $this->unmountAction(cancelParentActions: false);

                throw $exception;
            }

            $mountedActionState['hasUnsavedChangesAlert'] = $action->hasUnsavedChangesAlert();
            unset($mountedActionState);

            if (! $this->mountedActionShouldOpenModal(mountedAction: $action)) {
                if ($context['mountedFromUrl'] ?? false) {
                    // A modal-less action mounted from the URL has nothing to show the user, so
                    // running it here would let a crafted link trigger it with no interaction.
                    $this->unmountAction(cancelParentActions: false);

                    return null;
                }

                $result = $this->callMountedAction();

                // The action can have stopped itself without unmounting, by halting, and it has no
                // modal to stop in. If another action was mounted while it was running, it must remain
                // on the stack until that action closes.
                if ($this->getMountedAction() === $action) {
                    $this->unmountAction(cancelParentActions: false);
                }

                return $result;
            }

            $this->syncActionModals();

            $this->resetErrorBag();

            return null;
        } finally {
            $this->mountActionNestingLevel--;
        }
    }

    /**
     * Unmounts every action on top of the stack that has no modal to be seen in.
     */
    protected function unmountActionsWithoutModals(): void
    {
        while (filled($this->mountedActions ?? [])) {
            try {
                $action = $this->getMountedAction();
            } catch (ActionNotResolvableException $exception) {
                $action = null;
            }

            if ($action && $this->mountedActionShouldOpenModal(mountedAction: $action)) {
                break;
            }

            array_pop($this->mountedActions);

            $this->truncateCachedMountedActions();
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    #[Exposed]
    public function callMountedAction(array $arguments = []): mixed
    {
        $action = $this->getMountedAction();

        if (! $action) {
            return null;
        }

        $mountedActions = $this->getMountedActions();

        if (! $this->refreshMountedActionTableRecord()) {
            return null;
        }

        foreach ($mountedActions as $mountedAction) {
            if (
                ($this instanceof HasTable) &&
                $mountedAction->hasCanAccessSelectedRecords() &&
                method_exists($this, 'flushCachedTableRecords')
            ) {
                $this->flushCachedTableRecords();
            }
        }

        $originalActionArguments = $action->hasArguments() ? $action->getArguments() : null;

        $this->mountedActionArgumentUpdates[] = ['action' => $action, 'arguments' => []];

        try {
            $action->mergeArguments($arguments);

            foreach ($mountedActions as $mountedAction) {
                if (! $this->isMountedActionAvailable($mountedAction)) {
                    if ($mountedAction !== $action) {
                        $this->unmountAction(cancelParentActions: true);
                    }

                    return null;
                }
            }

            if ($rateLimit = $action->getRateLimit()) {
                try {
                    $this->rateLimit($rateLimit, method: json_encode(array_map(fn (array $action): array => Arr::except($action, ['data']), $this->mountedActions)));
                } catch (TooManyRequestsException $exception) {
                    $action->sendRateLimitedNotification($exception);

                    return null;
                }
            }

            $schema = $this->getMountedActionSchema(mountedAction: $action);

            $originallyMountedActions = $this->mountedActions;

            $result = null;

            $hasFinalizedDatabaseTransaction = false;

            try {
                $action->beginDatabaseTransaction();

                $callBefore = function (array $schemaState) use ($action, $schema): void {
                    if (! $this->mountedActionHasSchema(mountedAction: $action)) {
                        $action->data($schemaState);

                        $action->callBefore();

                        return;
                    }

                    $action->callBeforeFormValidated();

                    $schema->getState(afterValidate: function (array $state) use ($action, $schemaState): void {
                        $action->callAfterFormValidated();

                        $action->data([
                            ...$schemaState,
                            ...$state,
                        ]);

                        $action->callBefore();
                    });
                };

                if (($actionComponent = $action->getSchemaComponent()) instanceof ExposesStateToActionData) {
                    // Each schema saves its relationships after its `afterValidate` callback returns, so the schemas of
                    // the action's component wrap the action's own schema and `before()`, and none of their relationships
                    // are saved when the action's schema is invalid, or when the action is halted or cancelled.
                    foreach (array_reverse($actionComponent->getChildSchemas()) as $actionComponentChildSchema) {
                        if ($actionComponentChildSchema->isDirectlyHidden()) {
                            continue;
                        }

                        $callBefore = fn (array $schemaState) => $actionComponentChildSchema->getState(
                            afterValidate: fn (array $state) => $callBefore([
                                ...$schemaState,
                                ...$state,
                            ]),
                        );
                    }
                }

                $callBefore([]);

                $result = $action->call([
                    'form' => $schema,
                    'schema' => $schema,
                ]);

                $result = $action->callAfter() ?? $result;

                $this->afterActionCalled($action);

                (match ($action->getStatus()) {
                    ActionStatus::Success => function () use ($action): void {
                        $action->sendSuccessNotification();
                        $action->dispatchSuccessRedirect();
                    },
                    ActionStatus::Failure => function () use ($action): void {
                        $action->sendFailureNotification();
                        $action->dispatchFailureRedirect();
                    },
                })();
            } catch (Halt $exception) {
                $exception->shouldRollbackDatabaseTransaction() ?
                    $action->rollBackDatabaseTransaction() :
                    $action->commitDatabaseTransaction();

                $this->discardUnsavedRecordChanges($action->getRecord());

                return null;
            } catch (Cancel $exception) {
                $exception->shouldRollbackDatabaseTransaction() ?
                    $action->rollBackDatabaseTransaction() :
                    $action->commitDatabaseTransaction();

                $this->discardUnsavedRecordChanges($action->getRecord());

                $hasFinalizedDatabaseTransaction = true;
            } catch (ValidationException $exception) {
                $action->rollBackDatabaseTransaction();

                $this->discardUnsavedRecordChanges($action->getRecord());

                if (! $this->mountedActionShouldOpenModal(mountedAction: $action)) {
                    $action->arguments($originalActionArguments);
                    $action->resetData();

                    $this->unmountAction(cancelParentActions: false);
                }

                throw $exception;
            } catch (Throwable $exception) {
                $action->rollBackDatabaseTransaction();

                throw $exception;
            }

            if (! $hasFinalizedDatabaseTransaction) {
                $action->commitDatabaseTransaction();
            }

            $this->discardUnsavedRecordChanges($action->getRecord(), hasSucceeded: true);

            if (store($this)->has('redirect')) {
                $this->unmountAction();

                return $result;
            }

            $this->partiallyRenderActionParentSchema($action);

            $action->arguments($originalActionArguments);
            $action->resetData();

            $onlyActionNamesAndContexts = fn (array $actions): array => collect($actions)
                ->map(fn (array $action): array => Arr::only($action, ['name', 'context']))
                ->all();

            // If the action was replaced while it was being called,
            // we don't want to unmount it.
            if ($onlyActionNamesAndContexts($originallyMountedActions) !== $onlyActionNamesAndContexts($this->mountedActions)) {
                $action->clearRecordAfter();

                return null;
            }

            $this->unmountAction();

            return $result;
        } finally {
            $argumentUpdates = array_pop($this->mountedActionArgumentUpdates)['arguments'];

            // Preserve explicit `mergeMountedActionArguments()` updates, not temporary call-time arguments.
            $action->arguments(
                ($argumentUpdates && $this->isActionMounted($action))
                    ? array_merge($originalActionArguments ?? [], $argumentUpdates)
                    : $originalActionArguments,
            );
        }
    }

    protected function refreshMountedActionTableRecord(): bool
    {
        $context = $this->cachedMountedActionContext ?? [];

        if (! ($this instanceof HasTable) || (! ($context['table'] ?? false))) {
            return true;
        }

        $recordKey = $context['recordKey'] ?? null;
        $submittedRecordKey = $this->mountedActions[0]['context']['recordKey'] ?? null;

        if (
            (! ($this->mountedActions[0]['context']['table'] ?? false)) ||
            (($recordKey === null) ? ($submittedRecordKey !== null) : (
                ((! is_string($submittedRecordKey)) && (! is_int($submittedRecordKey))) ||
                ((string) $submittedRecordKey !== (string) $recordKey)
            ))
        ) {
            $this->unmountAction(cancelParentActions: true);

            return false;
        }

        if (blank($recordKey)) {
            return true;
        }

        if (! $this->getTable()->hasQuery() && method_exists($this, 'flushCachedTableRecords')) {
            $this->flushCachedTableRecords();
        }

        $record = $this->getTableRecord($recordKey);

        if (! $record) {
            $this->unmountAction(cancelParentActions: true);

            return false;
        }

        $mountedActions = $this->getMountedActions();
        $originalRecord = ($mountedActions[0]->getRootGroup() ?? $mountedActions[0])->getRecord();
        $schemas = [];

        foreach ($mountedActions as $actionNestingIndex => $mountedAction) {
            $mountedAction->replaceRecord($originalRecord, $record);

            for ($group = $mountedAction->getGroup(); $group !== null; $group = $group->getGroup()) {
                $group->replaceRecord($originalRecord, $record);
            }

            if ($schema = $this->cachedSchemas["mountedActionSchema{$actionNestingIndex}"] ?? null) {
                $schemas[] = $schema;
            }

            for ($schema = $mountedAction->getSchemaContainer() ?? $mountedAction->getSchemaComponent()?->getContainer(); $schema !== null; $schema = $schema->getParentComponent()?->getContainer()) {
                $schemas[] = $schema;
            }
        }

        /** @var WeakMap<Component | Schema, bool> $updatedSchemaObjects */
        $updatedSchemaObjects = new WeakMap;

        foreach ($schemas as $schema) {
            $schema->replaceRecord($originalRecord, $record, $updatedSchemaObjects);
        }

        return true;
    }

    #[Exposed]
    public function forceRender(): void
    {
        app(PartialsComponentHook::class)->forceRender($this);
    }

    protected function partiallyRenderActionParentSchema(Action $action): void
    {
        $actionSchema = $action->getSchemaContainer() ?? $action->getSchemaComponent()?->getContainer();
        $schemaToPartiallyRender = null;

        while ($actionSchema !== null) {
            if ($actionSchema->shouldPartiallyRender()) {
                $schemaToPartiallyRender = $actionSchema;
            }

            $actionSchema = $actionSchema->getParentComponent()?->getContainer();
        }

        if (! $schemaToPartiallyRender) {
            return;
        }

        app(PartialsComponentHook::class)->renderPartial($this, function () use ($schemaToPartiallyRender): array {
            for ($schema = $schemaToPartiallyRender; $schema !== null; $schema = $schema->getParentComponent()?->getContainer()) {
                if ($schema->isHidden()) {
                    return [];
                }
            }

            return [
                "schema.{$schemaToPartiallyRender->getKey()}" => $schemaToPartiallyRender->toHtml(...),
            ];
        });
    }

    protected function afterActionCalled(Action $action): void {}

    /**
     * The record instance is reused for the rest of the Livewire request, so reload it after a save that did not
     * complete, as it may hold attributes or related records that are not in the database. After a successful save,
     * it only needs reloading if it or a related model loaded on it is still dirty, such as when a model event cancelled
     * the update.
     *
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    protected function discardUnsavedRecordChanges(mixed $record, bool $hasSucceeded = false): void
    {
        if ((! ($record instanceof Model)) || (! $record->exists)) {
            return;
        }

        if ($hasSucceeded && (! $this->hasUnsavedRecordChanges($record))) {
            return;
        }

        $originalAttributes = $record->getRawOriginal();

        try {
            $record->refresh();
        } catch (ModelNotFoundException) {
            // The row was inserted, or its key changed, in a transaction that was rolled back.
            $record->exists = false;

            return;
        }

        // Keep attributes that the refresh query does not select, such as aggregates.
        $record->setRawAttributes([...$originalAttributes, ...$record->getAttributes()], sync: true);
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     *
     * @param  WeakMap<Model, bool> | null  $checkedRecords
     */
    protected function hasUnsavedRecordChanges(Model $record, ?WeakMap $checkedRecords = null): bool
    {
        $checkedRecords ??= new WeakMap;

        if (isset($checkedRecords[$record])) {
            return false;
        }

        $checkedRecords[$record] = true;

        if ($record->isDirty()) {
            return true;
        }

        foreach ($record->getRelations() as $relation) {
            $relatedRecords = ($relation instanceof Model) ? [$relation] : (is_iterable($relation) ? $relation : []);

            foreach ($relatedRecords as $relatedRecord) {
                if (($relatedRecord instanceof Model) && $this->hasUnsavedRecordChanges($relatedRecord, $checkedRecords)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $context
     */
    #[Exposed]
    public function replaceMountedAction(string $name, array $arguments = [], array $context = []): void
    {
        $this->mountedActions = [];
        $this->truncateCachedMountedActions();
        $this->cachedMountedActions = null;

        $this->forgetCachedMountedActionSchemas();

        $this->mountAction($name, $arguments, $context);
    }

    protected function forgetCachedMountedActionSchemas(int $fromNestingIndex = 0): void
    {
        foreach (array_keys($this->cachedSchemas) as $schemaName) {
            if (! str_starts_with($schemaName, 'mountedActionSchema')) {
                continue;
            }

            if (((int) substr($schemaName, strlen('mountedActionSchema'))) >= $fromNestingIndex) {
                unset($this->cachedSchemas[$schemaName]);
            }
        }
    }

    #[Unexposed]
    public function cacheAction(Action $action): Action
    {
        $action->livewire($this);

        return $this->cachedActions[$action->getName()] = $action;
    }

    /**
     * @param  array<string, Action>  $actions
     */
    protected function mergeCachedActions(array $actions): void
    {
        $this->cachedActions = [
            ...$this->cachedActions,
            ...$actions,
        ];
    }

    #[Unexposed]
    public function mountedActionShouldOpenModal(?Action $mountedAction = null): bool
    {
        return ($mountedAction ?? $this->getMountedAction())->shouldOpenModal(
            checkForSchemaUsing: $this->mountedActionHasSchema(...),
        );
    }

    #[Unexposed]
    public function mountedActionHasSchema(?Action $mountedAction = null): bool
    {
        return (bool) count($this->getMountedActionSchema(mountedAction: $mountedAction)?->getComponents() ?? []);
    }

    /**
     * @deprecated Use `mountedActionHasSchema()` instead.
     */
    #[Unexposed]
    public function mountedActionHasForm(?Action $mountedAction = null): bool
    {
        return $this->mountedActionHasSchema($mountedAction);
    }

    /**
     * @return array<Action>
     */
    #[Unexposed]
    public function getMountedActions(): array
    {
        if ($this->resolvingMountedActions !== null) {
            return $this->resolvingMountedActions;
        }

        if (blank($this->mountedActions ?? [])) {
            return [];
        }

        if (($this->mountedActions[0]['context']['table'] ?? false) && ($this instanceof HasTable) && $this->getTable()->isReadOnly()) {
            return [];
        }

        if (array_key_exists(count($this->mountedActions) - 1, $this->cachedMountedActions ?? [])) {
            return $this->cachedMountedActions;
        }

        return $this->cacheMountedActions($this->mountedActions);
    }

    #[Unexposed]
    public function cacheTraitActions(): void
    {
        foreach (class_uses_recursive($class = static::class) as $trait) {
            $traitBasename = class_basename($trait);

            if (
                str($traitBasename)->endsWith('Actions') &&
                method_exists($class, $method = "cache{$traitBasename}")
            ) {
                $this->{$method}();
            }
        }
    }

    #[Unexposed]
    public function getMountedAction(?int $actionNestingIndex = null): ?Action
    {
        if (! count($this->mountedActions ?? [])) {
            return null;
        }

        if (($this->mountedActions[0]['context']['table'] ?? false) && ($this instanceof HasTable) && $this->getTable()->isReadOnly()) {
            return null;
        }

        // A stack over the limit never resolves, so it is not sliced again for each entry that is unmounted.
        if (count($this->mountedActions) > $this->getMaxMountedActions()) {
            return null;
        }

        $actionNestingIndex ??= (count($this->mountedActions) - 1);

        if ($this->resolvingMountedActions !== null) {
            return $this->resolvingMountedActions[$actionNestingIndex] ?? null;
        }

        if (array_key_exists($actionNestingIndex, $this->cachedMountedActions ?? [])) {
            return $this->cachedMountedActions[$actionNestingIndex];
        }

        $this->cacheMountedActions(
            Arr::take($this->mountedActions, $actionNestingIndex + 1),
        );

        return Arr::last($this->cachedMountedActions);
    }

    #[Unexposed]
    public function isActionMounted(Action $action): bool
    {
        $actionNestingIndex = $action->getNestingIndex();

        return ($actionNestingIndex !== null) && ((($this->resolvingMountedActions ?? $this->cachedMountedActions)[$actionNestingIndex] ?? null) === $action);
    }

    /**
     * @param  array<array<string, mixed>>  $mountedActions
     * @return array<Action>
     */
    protected function cacheMountedActions(array $mountedActions): array
    {
        $this->resolvingMountedActions = [];

        try {
            // Every stack Filament builds is a list. Schemas are cached and forgotten by key, so a stack
            // written with other keys, such as `-1`, is rejected. The property is checked because
            // callers may pass a copy whose keys have already been renumbered.
            if (! array_is_list($this->mountedActions ?? [])) {
                throw new ActionNotResolvableException('The mounted actions are not a list.');
            }

            $actions = $this->resolvingMountedActions = $this->resolveActions($mountedActions);

            // Every entry must be available, even one that would only send an authorization notification. The only
            // exception is the entry `mountAction()` is resolving, which sends its own notification if it is denied.
            foreach ($this->isResolvingActionToMount ? array_slice($actions, 0, -1) : $actions as $action) {
                if (! $this->isMountedActionAvailable($action)) {
                    throw new ActionNotResolvableException('The mounted action is not available.');
                }
            }

            if (empty($actions)) {
                $this->forgetCachedMountedActionSchemas();
                $this->cachedMountedActionContext = null;
            } else {
                // Keep the resolved context, not Livewire's later bundled updates.
                $this->cachedMountedActionContext ??= $mountedActions[0]['context'] ?? [];
            }

            return $this->cachedMountedActions = $actions;
        } catch (ActionNotResolvableException) {
            $this->forgetCachedMountedActionSchemas();
            $this->cachedMountedActionContext = null;

            return $this->cachedMountedActions = [];
        } finally {
            $this->resolvingMountedActions = null;
        }
    }

    // Far deeper than any real stack of nested modals. A method, not a constant, so that a class using
    // this trait can override it.
    protected function getMaxMountedActions(): int
    {
        return 20;
    }

    /**
     * @param  array<array<string, mixed>>  $actions
     * @return array<Action>
     */
    protected function resolveActions(array $actions, bool $isMounting = true): array
    {
        // The mounted actions are client-writable, and every action has default modal actions to nest under,
        // so a stack of any depth would otherwise be resolved, at a cost that grows with its depth, and rendered.
        if (count($actions) > $this->getMaxMountedActions()) {
            throw new ActionNotResolvableException('Too many actions are mounted.');
        }

        $resolvedActions = [];

        foreach ($actions as $actionNestingIndex => $action) {
            if (
                ($parentAction = Arr::last($resolvedActions)) &&
                ($parentAction->isDisabled() || (! $parentAction->isAuthorized()))
            ) {
                throw new ActionNotResolvableException('The parent action is not available.');
            }

            if (blank($action['name'] ?? null)) {
                throw new ActionNotResolvableException('An action tried to resolve without a name.');
            }

            $column = null;
            $isTableRecordAction = false;

            if (filled($action['context']['schemaComponent'] ?? null)) {
                $resolvedAction = $this->resolveSchemaComponentAction($action, $resolvedActions);
            } elseif ($this instanceof HasTable && filled($action['context']['table'] ?? null)) {
                $resolvedAction = $this->resolveTableAction($action, $resolvedActions);

                if (blank($resolvedActions)) {
                    $column = Arr::last($this->getTable()->getColumns(), static fn (Column $column): bool => $column->getAction() === $resolvedAction);
                    $isTableRecordAction = $column || in_array($resolvedAction, $this->getTable()->getFlatRecordActions(), strict: true);
                }
            } else {
                $resolvedAction = $this->resolveAction($action, $resolvedActions);
            }

            if (! $resolvedAction) {
                return [];
            }

            // Actions are cached, so an action mounted on top of itself, such as a schema component
            // action with different arguments, resolves to the same object. Each entry needs its own
            // instance, so that its parent, arguments and nesting index do not replace those of the
            // entry below, which stays open if this one is refused.
            if (in_array($resolvedAction, $resolvedActions, strict: true)) {
                $resolvedAction = $resolvedAction->getClone();
            }

            $resolvedAction->mountedParentAction(Arr::last($resolvedActions));

            if (filled($action['arguments'] ?? [])) {
                $resolvedAction->mergeArguments($action['arguments']);
            }

            // A schema component key can hold the position of an item in a list of records, such as a repeatable entry,
            // and that position can belong to another record by now. An action that takes its record from its schema
            // must resolve to the record it was rendered for. An action with its own `record()` is not tied to a position.
            if (
                filled($action['context']['schemaComponent'] ?? null) &&
                filled($recordKey = $action['context']['recordKey'] ?? null) &&
                (
                    (! ($actionRecord = $resolvedAction->getRecord(withDefault: false))) ||
                    ($actionRecord === ($resolvedAction->getSchemaContainer()?->getRecord() ?? $resolvedAction->getSchemaComponent()?->getRecord()))
                ) &&
                ((! is_scalar($recordKey)) || (strval($resolvedAction->getContext()['recordKey'] ?? null) !== strval($recordKey)))
            ) {
                throw new ActionNotResolvableException("Action [{$action['name']}] no longer belongs to the record it was mounted for.");
            }

            // A table record or column action runs on a record from the table, so it is not mounted without one,
            // rather than falling back to the component's default record.
            if (
                $isTableRecordAction &&
                ($this->resolvingMountedActions !== null) &&
                (! $resolvedAction->getRecord(withDefault: false))
            ) {
                throw new ActionNotResolvableException("Table record action [{$action['name']}] cannot be mounted without a record.");
            }

            if ($column && ($record = $resolvedAction->getRecord())) {
                $column->record($record);
            }

            if ($column?->isHidden()) {
                throw new ActionNotResolvableException("Action [{$action['name']}] belongs to a hidden table column.");
            }

            $resolvedAction->nestingIndex($actionNestingIndex);
            $resolvedAction->boot();

            $resolvedActions[] = $resolvedAction;

            if ($this->resolvingMountedActions !== null) {
                $this->resolvingMountedActions = $resolvedActions;
            }

            if ($isMounting) {
                $this->cacheSchema(
                    "mountedActionSchema{$actionNestingIndex}",
                    $this->getMountedActionSchema($actionNestingIndex, $resolvedAction),
                );
            }
        }

        return $resolvedActions;
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  array<Action>  $parentActions
     */
    protected function resolveAction(array $action, array $parentActions): ?Action
    {
        if (count($parentActions)) {
            $parentAction = Arr::last($parentActions);
            $resolvedAction = $parentAction->getModalAction($action['name']) ?? throw new ActionNotResolvableException("Action [{$action['name']}] was not found for action [{$parentAction->getName()}].");
        } elseif (array_key_exists($action['name'], $this->cachedActions)) {
            $resolvedAction = $this->cachedActions[$action['name']];
        } else {
            $resolvedAction = $this->resolveActionFromMethod($action['name']);

            if (! $resolvedAction) {
                return null;
            }

            // An action is only found by its own name. A method that returns an action with another name, such as
            // a helper used to build a registered action, must not provide or replace it.
            if ($resolvedAction->getName() !== $action['name']) {
                return null;
            }

            $this->cacheAction($resolvedAction);
        }

        return $resolvedAction;
    }

    /**
     * Calls the method for this name, `{$name}Action()` or `{$name}()`, and returns its action without checking that
     * action's name.
     */
    protected function resolveActionFromMethod(string $name): ?Action
    {
        if (
            (! str($name)->endsWith('Action')) &&
            method_exists($this, "{$name}Action")
        ) {
            $methodName = "{$name}Action";
        } elseif (method_exists($this, $name)) {
            $methodName = $name;
        } else {
            return null;
        }

        $methodReflection = new ReflectionMethod($this, $methodName);

        if ($methodReflection->getNumberOfRequiredParameters()) {
            return null;
        }

        $returnTypeReflection = $methodReflection->getReturnType();

        if (! $returnTypeReflection) {
            return null;
        }

        $returnTypes = $returnTypeReflection instanceof ReflectionUnionType ? $returnTypeReflection->getTypes() : [$returnTypeReflection];

        $hasActionReturnType = collect($returnTypes)
            ->filter(fn ($returnType) => $returnType instanceof ReflectionNamedType)
            ->contains(fn (ReflectionNamedType $returnType) => is_a($returnType->getName(), Action::class, allow_string: true));

        if (! $hasActionReturnType) {
            return null;
        }

        $resolvedAction = $this->{$methodName}();

        if (! $resolvedAction instanceof Action) {
            throw new ActionNotResolvableException('Actions must be an instance of ' . Action::class . ". The [{$methodName}] method on the Livewire component returned [" . get_debug_type($resolvedAction) . '].');
        }

        return $resolvedAction;
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  array<Action>  $parentActions
     */
    protected function resolveTableAction(array $action, array $parentActions): Action
    {
        if (! ($this instanceof HasTable)) {
            throw new ActionNotResolvableException('Failed to resolve table action for Livewire component without the [' . HasTable::class . '] trait.');
        }

        if (count($parentActions)) {
            $parentAction = Arr::last($parentActions);

            return $parentAction->getModalAction($action['name']) ?? throw new ActionNotResolvableException("Action [{$action['name']}] was not found for action [{$parentAction->getName()}].");
        }

        if ($action['context']['bulk'] ?? false) {
            $resolvedAction = $this->getTable()->getBulkAction($action['name']);
        }

        $resolvedAction ??= $this->getTable()->getAction($action['name']) ?? throw new ActionNotResolvableException("Action [{$action['name']}] not found on table.");

        if (filled($action['context']['recordKey'] ?? null)) {
            if ((! is_string($action['context']['recordKey'])) && (! is_int($action['context']['recordKey']))) {
                throw new ActionNotResolvableException('The record key must be a string or an integer.');
            }

            if (
                (! in_array($resolvedAction, $this->getTable()->getFlatRecordActions(), strict: true)) &&
                (! Arr::first($this->getTable()->getColumns(), static fn (Column $column): bool => $column->getAction() === $resolvedAction))
            ) {
                throw new ActionNotResolvableException("Action [{$action['name']}] is not registered as a table record action.");
            }

            $record = $this->getTableRecord($action['context']['recordKey']);

            if (! $record) {
                throw new ActionNotResolvableException("Record [{$action['context']['recordKey']}] no longer exists.");
            }

            $resolvedAction->getRootGroup()?->record($record) ?? $resolvedAction->record($record);
        }

        return $resolvedAction;
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  array<Action>  $parentActions
     */
    protected function resolveSchemaComponentAction(array $action, array $parentActions): Action
    {
        if (! $this instanceof HasSchemas) {
            throw new ActionNotResolvableException('Failed to resolve action schema for Livewire component without the [' . InteractsWithSchemas::class . '] trait.');
        }

        $key = $action['context']['schemaComponent'];

        $schemaName = (string) str($key)->before('.');

        $schema = $this->getCachedSchema($schemaName);

        if (! $schema) {
            throw new ActionNotResolvableException("Schema [{$schemaName}] not found.");
        }

        $resolvedAction = $schema->getAction(
            $action['name'],
            str($key)->contains('.') ? (string) str($key)->after('.') : null,
        );

        if (! $resolvedAction) {
            throw new ActionNotResolvableException("Action [{$action['name']}] not found in schema at [{$action['context']['schemaComponent']}].");
        }

        return $resolvedAction;
    }

    /**
     * @param  string | array<string | array<string, mixed>>  $actions
     */
    #[Unexposed]
    public function getAction(string | array $actions, bool $isMounting = true): ?Action
    {
        $actions = array_map(
            fn (string | array $action): array => is_array($action) ? $action : ['name' => $action],
            Arr::wrap($actions),
        );

        return Arr::last($this->resolveActions($actions, $isMounting));
    }

    #[Unexposed]
    public function getMountedActionSchemaName(): ?string
    {
        if (empty($this->mountedActions)) {
            return null;
        }

        return 'mountedActionSchema' . array_key_last($this->mountedActions);
    }

    protected function getMountedActionSchema(?int $actionNestingIndex = null, ?Action $mountedAction = null): ?Schema
    {
        $actionNestingIndex ??= $mountedAction?->getNestingIndex() ?? array_key_last($this->mountedActions);

        $mountedAction ??= $this->getMountedAction($actionNestingIndex);

        if (! ($mountedAction instanceof Action)) {
            return null;
        }

        if ((! $this->isCachingSchemas) && $this->hasCachedSchema("mountedActionSchema{$actionNestingIndex}")) {
            return $this->getSchema("mountedActionSchema{$actionNestingIndex}");
        }

        return $mountedAction->getSchema(
            $this->makeSchema()
                ->model(function () use ($mountedAction): Model | array | string | null {
                    $schemaComponent = $mountedAction->getSchemaComponent();

                    return $mountedAction->getRecord(withDefault: blank($schemaComponent)) ?? $mountedAction->getModel(withDefault: blank($schemaComponent)) ?? $schemaComponent?->getActionSchemaModel() ?? $this->getMountedActionSchemaModel();
                })
                ->key("mountedActionSchema{$actionNestingIndex}")
                ->statePath("mountedActions.{$actionNestingIndex}.data")
                ->operation(
                    collect($this->mountedActions)
                        ->take($actionNestingIndex + 1)
                        ->pluck('name')
                        ->implode('.'),
                )
                ->rootHeadingLevel(3),
        );
    }

    /**
     * @deprecated Use `getMountedActionSchema()` instead.
     */
    protected function getMountedActionForm(?int $actionNestingIndex = null, ?Action $mountedAction = null): ?Schema
    {
        return $this->getMountedActionSchema($actionNestingIndex, $mountedAction);
    }

    /**
     * @return Model|class-string<Model>|null
     */
    protected function getMountedActionSchemaModel(): Model | string | null
    {
        return null;
    }

    #[Exposed]
    public function unmountAction(bool | string | null $cancelParentActions = null): void
    {
        try {
            $action = $this->getMountedAction();
        } catch (ActionNotResolvableException $exception) {
            $action = null;
        }

        if (($cancelParentActions === false) || (! $action)) {
            array_pop($this->mountedActions);
        } elseif (
            ($cancelParentActions === true) ||
            (($cancelParentActions === null) && $action->shouldCancelAllParentActions())
        ) {
            $this->mountedActions = [];
        } else {
            $parentActionToCancelTo = is_string($cancelParentActions)
                ? $cancelParentActions
                : $action->getParentActionToCancelTo();

            while (true) {
                $recentlyClosedParentAction = array_pop($this->mountedActions);

                if (
                    blank($parentActionToCancelTo) ||
                    ($recentlyClosedParentAction === null) ||
                    ($recentlyClosedParentAction['name'] === $parentActionToCancelTo)
                ) {
                    break;
                }
            }
        }

        if ($this->mountActionNestingLevel === 0) {
            // Closing a modal can expose an action that has no modal of its own, which
            // would then be stuck on the stack with nothing to show.
            $this->unmountActionsWithoutModals();
        }

        $this->syncActionModals();

        $this->truncateCachedMountedActions();

        // The schemas of the actions that have just closed, which are cached by nesting index: an
        // action mounted at one of those indexes later in this request would otherwise be handed
        // the schema of the action that used to be there, since `getMountedActionSchema()` reads
        // the cache before it builds anything.
        $this->forgetCachedMountedActionSchemas(fromNestingIndex: count($this->mountedActions));

        if (! count($this->mountedActions)) {
            $action?->clearRecordAfter();

            if ($this->isDefaultActionUrlTarget()) {
                // Setting these to `null` creates a bug where the properties are
                // actually set to `'null'` strings and remain in the URL.
                $this->defaultAction = [];
                $this->defaultActionArguments = [];
                $this->defaultActionContext = [];
            }

            return;
        }

        $this->resetErrorBag();
    }

    /**
     * The mounted stack is checked when it is restored, before the request's property updates are applied. They can
     * make an action unavailable, so it is checked again before the modal renders or its schemas are used.
     *
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    #[Unexposed]
    public function unmountUnavailableActions(): void
    {
        if (blank($this->mountedActions ?? [])) {
            return;
        }

        $actions = $this->getMountedActions();

        if (empty($actions)) {
            // The stack no longer resolves, so none of it can be rendered or used.
            $this->mountedActions = [];
            $this->syncActionModals();

            return;
        }

        foreach ($actions as $action) {
            if ($this->isMountedActionAvailable($action)) {
                continue;
            }

            $this->unmountAction(cancelParentActions: true);

            // A schema partial of the closed modal may already be queued.
            app(PartialsComponentHook::class)->forceRender($this);

            return;
        }
    }

    /**
     * Whether a mounted action may still be shown and used: it is enabled, authorized, not only a link,
     * and neither its containing schema components nor its table column are hidden.
     */
    protected function isMountedActionAvailable(Action $action): bool
    {
        if ($action->isDisabled() || (! $action->isAuthorized()) || (filled($action->getUrl()) && (! $action->isLivewireClickHandlerEnabled()))) {
            return false;
        }

        for ($component = $action->getSchemaComponent(); $component !== null; $component = $component->getContainer()->getParentComponent()) {
            if ($component->isHidden() || $component->getContainer()->isDirectlyHidden()) {
                return false;
            }
        }

        if ($action->getSchemaContainer()?->isHidden() ?? false) {
            return false;
        }

        if (! $action->hasTable()) {
            return true;
        }

        $column = Arr::last($action->getTable()->getColumns(), static fn (Column $column): bool => $column->getAction() === $action);

        if ($column && ($record = $action->getRecord())) {
            $column->record($record);
        }

        return ! ($column?->isHidden() ?? false);
    }

    protected function truncateCachedMountedActions(): void
    {
        while (count($this->cachedMountedActions ?? []) > count($this->mountedActions)) {
            array_pop($this->cachedMountedActions)->mountedParentAction(null);
        }

        if (empty($this->mountedActions)) {
            $this->cachedMountedActionContext = null;
        }
    }

    protected function syncActionModals(): void
    {
        $this->dispatch(
            'sync-action-modals',
            id: $this->getId(),
            newActionNestingIndex: array_key_last($this->mountedActions),
            shouldOverlayParentActions: $this->getMountedAction()?->shouldOverlayParentActions() ?? false,
        );
    }

    #[Unexposed]
    public function getOriginallyMountedActionIndex(): ?int
    {
        return $this->originallyMountedActionIndex;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    #[Unexposed]
    public function mergeMountedActionArguments(array $arguments): void
    {
        $this->mountedActions[array_key_last($this->mountedActions)]['arguments'] = array_merge(
            $this->mountedActions[array_key_last($this->mountedActions)]['arguments'],
            $arguments,
        );

        $action = $this->getMountedAction();
        $action->mergeArguments($arguments);

        // Reentrant calls on the same action must all retain explicitly persisted updates.
        foreach ($this->mountedActionArgumentUpdates as $index => $argumentUpdates) {
            if ($argumentUpdates['action'] === $action) {
                $this->mountedActionArgumentUpdates[$index]['arguments'] = array_merge($argumentUpdates['arguments'], $arguments);
            }
        }
    }

    #[Unexposed]
    public function getDefaultActionRecord(Action $action): ?Model
    {
        return null;
    }

    #[Unexposed]
    public function getDefaultActionRecordTitle(Action $action): ?string
    {
        return null;
    }

    /**
     * @return ?class-string<Model>
     */
    #[Unexposed]
    public function getDefaultActionModel(Action $action): ?string
    {
        return null;
    }

    #[Unexposed]
    public function getDefaultActionModelLabel(Action $action): ?string
    {
        return null;
    }

    #[Unexposed]
    public function getDefaultActionUrl(Action $action): ?string
    {
        return null;
    }

    #[Unexposed]
    public function getDefaultActionSuccessRedirectUrl(Action $action): ?string
    {
        return null;
    }

    #[Unexposed]
    public function getDefaultActionFailureRedirectUrl(Action $action): ?string
    {
        return null;
    }

    #[Unexposed]
    public function getDefaultActionRelationship(Action $action): ?Relation
    {
        return null;
    }

    #[Unexposed]
    public function getDefaultActionSchemaResolver(Action $action): ?Closure
    {
        return null;
    }

    #[Unexposed]
    public function getDefaultActionAuthorizationResponse(Action $action): ?Response
    {
        return null;
    }

    #[Unexposed]
    public function getDefaultActionIndividualRecordAuthorizationResponseResolver(Action $action): ?Closure
    {
        return null;
    }
}
