<?php

namespace Filament\Actions\Testing;

use Filament\Testing\RenderedExpression;
use Filament\Testing\TestPage;
use Illuminate\Testing\Assert;

/**
 * @phpstan-import-type Node from TestPage
 * @phpstan-import-type TableAction from TestPage
 *
 * @phpstan-type Descriptor array{name:string, arguments?:array<string,mixed>, context?:array{schemaComponent?:string,table?:bool,recordKey?:string|int,bulk?:bool}}
 * @phpstan-type Target string|TestAction|Descriptor|list<string|TestAction|Descriptor>
 * @phpstan-type Button array{name:string,key:string,form:?string,table?:TableAction|null,hidden:bool,arguments:array<string,mixed>,props:array<string,mixed>,modal:?array{key:string,applyForm:?string,content?:array<string,mixed>,closeAfterSubmit:bool}}
 */
trait TestsActions
{
    use AssertsActions;

    /** @var array{owner:TestPage,button:Button,applyForm:?string}|null */
    protected ?array $mountedAction = null;

    /** @var list<Button> */
    protected array $lastAction = [];

    protected ?string $actionOutcome = null;

    protected ?string $actionRedirect = null;

    /** @var array<string, string|list<string>>|null */
    protected ?array $actionErrors = null;

    /** @var Node|null */
    protected ?array $actionErrorForm = null;

    /** @var list<array<string,mixed>> */
    protected array $notifications = [];

    /** @var list<list<array{string, mixed}>> */
    protected array $blockedActions = [];

    /**
     * @param  Target  $actions
     * @param  array<string,mixed>  $arguments
     * @return non-empty-list<TestAction>
     */
    protected function actionPath(string | TestAction | array $actions, array $arguments = []): array
    {
        $nested = is_array($actions) && ! isset($actions['name']);
        $path = [];
        /** @var list<string|TestAction|Descriptor> $targets */
        $targets = $nested ? $actions : [$actions];

        foreach ($targets as $action) {
            $path[] = match (true) {
                is_string($action) => TestAction::make($action),
                is_array($action) => TestAction::make($action['name'])
                    ->schemaComponent($action['context']['schemaComponent'] ?? null)
                    ->table($action['context']['recordKey'] ?? $action['context']['table'] ?? null)
                    ->bulk($action['context']['bulk'] ?? false)
                    ->arguments($action['arguments'] ?? null),
                default => clone $action,
            };
        }

        if ($path === []) {
            Assert::fail('Specify an action.');
        }

        $keyed = $nested && array_any($path, static fn (TestAction $action): bool => is_array($arguments[$action->getName()] ?? null));

        foreach ($path as $target) {
            if ($arguments === [] || $target->getArguments() !== null) {
                continue;
            }
            /** @var array<string,mixed> $values */
            $values = $keyed ? ($arguments[$target->getName()] ?? []) : $arguments;
            $target->arguments($values);
        }

        return $path;
    }

    /** @return Button|null */
    protected function findAction(TestAction $target): ?array
    {
        if (! isset($this->methodsUrl)) {
            $this->response->assertOk();
        }
        $matches = [];
        $name = $target->getName();
        $component = $target->getSchemaComponent();
        $schema = $target->getSchema();
        $sources = [null, ...array_keys($this->forms)];
        $table = null;

        if ($target->isBulk() || ! in_array($target->getTable(), [null, false], true)) {
            [$actions, $table, $owner] = $this->tableActionSource($target);
            $sources = [$owner];
        }

        foreach ($sources as $form) {
            if (($schema !== null && $form !== $schema) || ($component === true && $form === null)) {
                continue;
            }
            $nodes = isset($actions)
                ? $this->components($actions, $form === null ? [] : $this->shown($form), stopAtTables: true)
                : ($form === null ? $this->components($this->schema, []) : $this->nodes($form));
            $scope = is_string($component) && $form !== null ? $this->path($component, $this->forms[$form]) : $component;

            foreach ($nodes as $node) {
                if ($node['type'] !== 'button' || ! isset($node['key'])) {
                    continue;
                }
                $key = $node['key'];
                $props = $node['props'];

                if ((($props['bulk'] ?? false) !== $target->isBulk()) && ! (($node['hidden'] ?? false) && ($props === []))) {
                    continue;
                }
                $local = $props['actionName'] ?? str($key)->afterLast('.')->toString();

                if ($key !== $name && $local !== $name) {
                    continue;
                }

                if (is_string($scope) && ! str_starts_with($key, $scope . '.') && ($form === null || ! str_starts_with($key, "{$form}.{$scope}."))) {
                    continue;
                }
                /** @var array<string,mixed> $defaults */
                $defaults = $props['arguments'] ?? [];
                /** @var Button $button */
                $button = [
                    'name' => $local, 'key' => $key, 'form' => $form, 'props' => $props,
                    'table' => $table,
                    'hidden' => ($node['hidden'] ?? false) || ($target->isBulk() && ! isset($table['selection'])),
                    'arguments' => [...$defaults, ...($target->getArguments() ?? [])],
                    'modal' => $node['surfaces']['modal'] ?? null,
                ];

                if ($key === $name) {
                    return $button;
                }
                $matches[] = $button;
            }
        }
        Assert::assertLessThan(2, count($matches), "Several actions match [{$name}]. Specify the component key.");

        return $matches[0] ?? null;
    }

    /**
     * @param  Target  $actions
     * @param  array<string,mixed>  $arguments
     */
    public function mountAction(string | TestAction | array $actions, array $arguments = []): static
    {
        return $this->runAction($this->actionPath($actions, $arguments), null);
    }

    /**
     * @param  Target  $actions
     * @param  array<string,mixed>  $data
     * @param  array<string,mixed>  $arguments
     */
    public function callAction(string | TestAction | array $actions, array $data = [], array $arguments = []): static
    {
        return $this->runAction($this->actionPath($actions, $arguments), $data);
    }

    /**
     * @param  non-empty-list<TestAction>  $path
     * @param  array<string,mixed>|null  $data
     */
    protected function runAction(array $path, ?array $data): static
    {
        $this->resetActionResult();

        foreach ($path as $index => $target) {
            $button = $this->findAction($target) ?? Assert::fail("Action [{$target->getName()}] not found.");
            $this->checkSubmission([...$this->mountedPath(), $button]);
            $props = $button['props'];

            if ($button['hidden'] && $props === [] && ($data || $index !== array_key_last($path))) {
                // A redacted editor has no `action` method. Request its dialog before attempting to fill it.
                Assert::assertNull($this->prepareAction($button), 'The server opened a hidden dialog.');

                return $this;
            }

            if ($button['modal'] !== null && ($props['requiresConfirmation'] ?? true)) {
                if (! $this->openAction($button)) {
                    return $this;
                }

                continue;
            }
            Assert::assertSame(array_key_last($path), $index, "Action [{$button['key']}] has no dialog.");

            if (isset($props['submit'])) {
                return $this->submitActionForm($button, $data ?? []);
            }

            if (($props['close'] ?? false) && $this->mountedAction !== null) {
                return $this->unmountAction();
            }

            if (! $button['hidden']) {
                Assert::assertEmpty($data, "Action [{$button['key']}] has no form.");
            }
            $this->executeAction($button);

            return $this;
        }

        if ($data === null) {
            return $this;
        }

        if ($data && isset($button['props']['submit'])) {
            $this->unmountAction(false);

            return $this->submitActionForm($button, $data);
        }

        if ($data !== []) {
            $this->fillForm($data);
        }

        return $this->response->isOk() ? $this->callMountedAction() : $this;
    }

    /** @param list<Button> $path */
    protected function checkSubmission(array $path): void
    {
        Assert::assertNull($this->failedStatus, "The last request failed with HTTP {$this->failedStatus}.");
        Assert::assertNotContains($this->actionAddress($path), $this->blockedActions, 'Reload the page before repeating this action.');
    }

    /**
     * @param  list<Button>  $path
     * @return list<array{string, mixed}>
     */
    protected function actionAddress(array $path): array
    {
        return array_map(static fn (array $button): array => [$button['key'], $button['table']['selection'] ?? null], $path);
    }

    /**
     * @param  Button  $button
     * @param  array<string,mixed>  $data
     */
    protected function submitActionForm(array $button, array $data): static
    {
        Assert::assertArrayNotHasKey('resetFormAfterSubmit', $button['props'], 'Test form resets in a browser.');
        $target = $button['props']['submit'];
        $form = is_string($target) ? $target : ($button['form'] ?? $this->mountedAction['applyForm'] ?? null);

        if ($form !== null && ($this->forms[$form]['props']['submitDirectly'] ?? false)) {
            Assert::assertEmpty($button['arguments'], 'Direct form submissions do not support action arguments.');
        }

        if ($data !== []) {
            $this->fillForm($data, $form);

            if (! $this->response->isOk()) {
                return $this;
            }
        }

        if ($this->mountedAction !== null && $form === $this->mountedAction['applyForm']) {
            return $this->callMountedAction($button['arguments']);
        }

        $form = $this->formKey($form);
        $props = $this->forms[$form]['props'];

        if ($props['submitDirectly'] ?? false) {
            $this->submitForm($form);
            $this->actionErrors = $this->errors[$form] ?? null;
            $this->actionErrorForm = $this->forms[$form];

            if ($this->actionErrors === []) {
                $this->notifyAction($props, 'success');
            } elseif ($this->actionErrors && isset($props['failureNotification'])) {
                $this->notifyAction($props, 'failure');
            }

            return $this;
        }

        $button['form'] = $form;
        $result = $this->call($form, $form, 'submit', $button['arguments']);
        $this->recordAction($button, $result);

        return $this;
    }

    /**
     * @param  Button  $button
     * @return array<string,mixed>|null
     */
    protected function prepareAction(array $button): ?array
    {
        return $this->call($button['form'], $button['key'], 'prepareSurface', [
            'surface' => 'modal',
            'key' => $button['modal']['key'] ?? 'modal',
            'mount' => (object) $button['arguments'],
        ], 'read', $button['table'] ?? null);
    }

    /** @param Button $button */
    protected function openAction(array $button): bool
    {
        if ($button['props']['validateParentForm'] ?? false) {
            $validation = $this->call($button['form'], $button['key'], 'validateParentForm', table: $button['table'] ?? null);

            if ($validation === null || isset($validation['outcome']) || ! empty($validation['errors']) || ! empty($validation['formErrors'])) {
                $this->recordAction($button, $validation);

                return false;
            }
        }

        return $this->loadActionDialog($button);
    }

    /** @param Button $button */
    protected function loadActionDialog(array $button): bool
    {
        $modal = $button['modal'];
        Assert::assertNotNull($modal);
        $content = $modal['content'] ?? null;

        if ($content === null) {
            $prepared = $this->prepareAction($button);

            if ($prepared === null) {
                return false;
            }
            $content = $prepared['result'];
        }
        /** @var array{schema:list<Node>,fill?:array<string,array<string,array<string,mixed>>>} $content */
        $values = $button['form'] === null ? [] : $this->shown($button['form']);
        $this->mountedAction = ['owner' => clone $this, 'button' => $button, 'applyForm' => $modal['applyForm']];
        $this->loadSchema($content['schema']);

        foreach ($content['fill'] ?? [] as $form => $bindings) {
            $state = $this->state($form);

            foreach ($bindings as $path => $expression) {
                $state[$path] = RenderedExpression::resolve($expression, $values);
            }
            $this->forms[$form]['props']['state'] = $state;
        }

        return true;
    }

    /**
     * @param  array<string,mixed>  $request
     * @return array<string,mixed>|null
     */
    protected function callInModal(array $request, string $mode): ?array
    {
        $mounted = $this->mountedAction;
        Assert::assertNotNull($mounted);
        $button = $mounted['button'];
        Assert::assertNotNull($button['modal']);
        $apply = $request['method'] === 'submit' && $request['component'] === $mounted['applyForm'];
        $arguments = $button['arguments'];

        if ($apply) {
            $arguments = array_replace($arguments, (array) $request['arguments']);

            if ($button['props']['retryable'] ?? false) {
                $arguments['requestId'] = bin2hex(random_bytes(16));
            }
        }
        $owner = $mounted['owner'];
        $response = $owner->call($button['form'], $button['key'], $apply ? 'applySurface' : ($mode === 'read' ? 'readSurface' : 'surface'), [
            'surface' => 'modal', 'key' => $button['modal']['key'], 'mount' => (object) $arguments, 'request' => $request,
        ], $apply ? 'write' : ($mode === 'read' ? 'read' : 'isolated'), $button['table'] ?? null);
        $this->response = $owner->response;

        if ($response === null || isset($response['outcome']) || isset($response['conflict']) || ($response['savedWithoutReload'] ?? false) || ! empty($response['errors']) || ! empty($response['formErrors'])) {
            return $response;
        }

        /** @var array<string,mixed> */
        return $response['result'];
    }

    /** @param array<string,mixed> $arguments */
    public function callMountedAction(array $arguments = []): static
    {
        $mounted = $this->mountedAction ?? Assert::fail('No action is mounted.');
        $button = $mounted['button'];
        $this->checkSubmission($this->mountedPath());
        $this->resetActionResult();
        $form = $mounted['applyForm'];

        if ($form !== null) {
            unset($this->errors[$form]);
            $result = $this->call($this->formKey($form), $form, 'submit', $arguments);
        } else {
            $button['arguments'] = array_replace($button['arguments'], $arguments);

            if (isset($button['props']['submit'])) {
                $this->unmountAction(false);

                return $this->submitActionForm($button, []);
            }

            $owner = $mounted['owner'];
            $result = $owner->executeAction($button, true);
            $this->response = $owner->response;
        }
        $this->recordAction($button, $result, true);

        return $this;
    }

    /**
     * @param  Button  $button
     * @return array<string,mixed>|null
     */
    protected function executeAction(array $button, bool $confirmation = false): ?array
    {
        /** @var array{component?:string,method:string,writing:bool,arguments?:array<string,mixed>}|null $action */
        $action = $button['props']['action'] ?? null;

        if ($action === null && ! $button['hidden']) {
            Assert::fail("Action [{$button['key']}] has no server method.");
        }
        $arguments = [...($action['arguments'] ?? []), ...$button['arguments']];

        if ($button['props']['retryable'] ?? false) {
            $arguments['requestId'] = bin2hex(random_bytes(16));
        }
        $result = $this->call($button['form'], $action['component'] ?? $button['key'], $action['method'] ?? 'action', $arguments, ($action['writing'] ?? true) ? 'write' : 'read', $button['table'] ?? null);

        if (! $confirmation) {
            $this->recordAction($button, $result);
        }

        return $result;
    }

    public function unmountAction(bool | string | null $cancelParentActions = null): static
    {
        $mounted = $this->mountedAction ?? Assert::fail('No action is mounted.');
        /** @var bool|string $cancel */
        $cancel = $cancelParentActions ?? $mounted['button']['props']['cancelParentActionsOnClose'] ?? false;
        $this->restoreActionScope($mounted['owner'], $cancel);

        return $this;
    }

    protected function restoreActionScope(TestPage $owner, bool | string $cancelParents): void
    {
        for ($parent = $owner->mountedAction; $parent !== null && $cancelParents; $parent = $parent['owner']->mountedAction) {
            if ($parent['button']['name'] === $cancelParents) {
                $owner = $parent['owner'];

                break;
            }

            if ($cancelParents === true) {
                $owner = $parent['owner'];
            }
        }

        $this->mountedAction = $owner->mountedAction;
        $this->schema = $owner->schema;
        $this->tableKey = $owner->tableKey;
        $this->tableSelections = $owner->tableSelections;
        $this->forms = $owner->forms;
        $this->changes = $owner->changes;
        $this->errors = $owner->errors;
    }

    protected function resetActionResult(): void
    {
        $this->lastAction = [];
        $this->notifications = [];
        $this->actionOutcome = null;
        $this->actionRedirect = null;
        $this->actionErrors = null;
        $this->actionErrorForm = null;
    }

    /** @return list<Button> */
    protected function mountedPath(): array
    {
        $path = [];

        for ($mounted = $this->mountedAction; $mounted !== null; $mounted = $mounted['owner']->mountedAction) {
            $path[] = $mounted['button'];
        }

        return array_reverse($path);
    }

    /**
     * @param  Button  $button
     * @param  array<string,mixed>|null  $result
     */
    protected function recordAction(array $button, ?array $result, bool $mounted = false): void
    {
        if ($result === null) {
            return;
        }

        if (isset($button['table']['selection'])) {
            $owner = $mounted && $this->mountedAction !== null ? $this->mountedAction['owner'] : $this;
            $result = $owner->finishBulkAction($button['table'], $result);
        }

        $this->lastAction = $this->mountedPath();

        if (! $mounted) {
            $this->lastAction[] = $button;
        }
        /** @var list<array<string,mixed>> $notifications */
        $notifications = $this->response->json('notifications') ?? [];
        $this->notifications = $notifications;
        /** @var array{outcome?:string,message?:string,requestId?:string,errors?:array<string,string|list<string>>,formErrors?:list<string>,actionSuccess?:array{redirectUrl?:string},completion?:array{close:bool},replacement?:array{action:string,arguments?:array<string,mixed>},conflict?:mixed,savedWithoutReload?:bool} $result */
        $this->actionErrors = $result['errors'] ?? [];

        if (! empty($result['formErrors'])) {
            $this->actionErrors[''] = $result['formErrors'];
        }

        if ($this->actionErrors) {
            $form = $mounted ? ($button['modal']['applyForm'] ?? null) : (isset($button['props']['submit']) ? $button['form'] : null);
            $owner = $mounted && $form === null ? ($this->mountedAction['owner'] ?? $this) : $this;
            $this->actionErrorForm = $owner->forms[$form ?? $button['form']] ?? null;

            if ($form !== null && isset($this->forms[$form]['props']['failureNotification'])) {
                $this->notifyAction($this->forms[$form]['props'], 'failure');
            }

            return;
        }

        if (isset($result['conflict']) || ($result['savedWithoutReload'] ?? false)) {
            return;
        }
        $outcome = $result['outcome'] ?? 'success';
        $this->actionOutcome = $outcome;
        /** @var array{submit?:bool|string,successRedirectUrl?:string,cancelParentActions?:bool|string} $props */
        $props = $button['props'];

        if (in_array($outcome, ['partialSuccess', 'unknown', 'accepted'], true)) {
            $this->blockedActions[] = $this->actionAddress($this->lastAction);
        }

        $message = trim($result['message'] ?? '');

        if (isset($props['submit'], $button['form'])) {
            $form = $this->forms[$button['form']]['props'];

            if ($outcome === 'success') {
                $this->notifyAction($form, 'success');

                if (! isset($result['replacement'])) {
                    $this->actionRedirect = $result['actionSuccess']['redirectUrl'] ?? null;
                }
            } elseif ($outcome === 'failure') {
                $this->notifyAction($form, 'failure', $message !== '' ? $message : null);
            }

            return;
        }

        if ($outcome === 'success') {
            if (! isset($result['actionSuccess'])) {
                $this->notifyAction($props, 'success');
            }

            if (! isset($result['replacement'])) {
                $this->actionRedirect = $result['actionSuccess']['redirectUrl'] ?? $props['successRedirectUrl'] ?? null;
            }
        } elseif (in_array($outcome, ['partialSuccess', 'unknown'], true)) {
            $fallback = $outcome === 'unknown'
                ? 'filament-actions::feedback.unknown'
                : 'filament-actions::feedback.partial_success';
            $this->notifications[] = ['status' => 'warning', 'title' => $message !== '' ? $message : $this->translations[$fallback], 'persistent' => true];
        } elseif ($outcome === 'accepted' && ! empty($result['requestId'])) {
            $this->notifications[] = [
                'status' => 'info',
                'title' => $this->translations['filament-actions::status.notifications.accepted.title'],
                'body' => $this->translations['filament-actions::status.notifications.accepted.body'],
            ];
        } elseif ($outcome === 'failure' || ($outcome === 'halt' && $message !== '' && ! isset($button['modal']['applyForm']))) {
            $this->notifyAction($props, 'failure', $message !== '' ? $message : null);
        }

        if ((isset($button['table']['key']) || isset($button['table']['selection'])) && ($mounted || isset($result['replacement']))) {
            $owner = $mounted && $this->mountedAction !== null ? $this->mountedAction['owner'] : $this;
            $table = $owner->findTable($button['table']['component']);
            $current = isset($button['table']['key'])
                ? in_array($button['table']['key'], array_column($table['props']['records'] ?? [], 'key'), true)
                : ($table['props']['recordSelection']['token'] ?? null) === ($button['table']['selection'] ?? null);

            if (! $current) {
                if ($mounted) {
                    $this->unmountAction(false);
                }

                return;
            }
        }

        if ($outcome !== 'success') {
            if ($mounted && in_array($outcome, ['cancel', 'accepted'], true)) {
                $this->unmountAction(false);
            }

            return;
        }

        $replacement = $result['replacement'] ?? null;
        $cancel = $props['cancelParentActions'] ?? false;

        if ($mounted) {
            if (! $replacement && ! ($result['completion']['close'] ?? $button['modal']['closeAfterSubmit'] ?? true)) {
                return;
            }
            $this->unmountAction($cancel);
        } elseif ($cancel && $this->mountedAction !== null) {
            $this->restoreActionScope($this, $cancel);
        }

        if ($replacement !== null) {
            $key = substr($button['key'], 0, -strlen($button['name'])) . $replacement['action'];
            $next = $this->findAction(TestAction::make($key)
                ->table($button['table']['key'] ?? (isset($button['table']) ? true : null))
                ->bulk(isset($button['table']['selection']))
                ->arguments($replacement['arguments'] ?? []));

            if ($next !== null && ! $next['hidden'] && ! ($next['props']['disabled'] ?? false) && $next['modal'] !== null) {
                $this->openAction($next);
            }
        }
    }

    /** @param array<string,mixed> $props */
    protected function notifyAction(array $props, string $kind, ?string $message = null): void
    {
        $title = $message ?? $props[$kind . 'NotificationTitle'] ?? ($kind === 'failure' ? $this->translations['filament-actions::feedback.failure'] : null);
        /** @var array<string,mixed>|null $notification */
        $notification = $message === null ? ($props[$kind . 'Notification'] ?? null) : null;

        if ($notification !== null || $title) {
            $this->notifications[] = [...($notification ?? ['title' => $title]), 'status' => $notification['status'] ?? ($kind === 'success' ? 'success' : 'danger')];
        }
    }
}
