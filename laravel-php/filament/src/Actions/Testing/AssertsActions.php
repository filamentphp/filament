<?php

namespace Filament\Actions\Testing;

use BackedEnum;
use Closure;
use Filament\Notifications\Notification;
use Illuminate\Testing\Assert;

/**
 * @phpstan-import-type Target from TestsActions
 * @phpstan-import-type Button from TestsActions
 */
trait AssertsActions
{
    /**
     * @param  Target  $actions
     * @param  array<string,mixed>  $arguments
     * @return Button|null
     */
    protected function inspectAction(string | TestAction | array $actions, array $arguments = []): ?array
    {
        $path = $this->actionPath($actions, $arguments);
        $target = array_pop($path);
        $scope = $this;

        if ($path !== []) {
            $scope = clone $this;

            foreach ($path as $parent) {
                $button = $scope->findAction($parent);

                if ($button === null || $button['hidden'] || $button['modal'] === null) {
                    return null;
                }
                Assert::assertTrue($scope->loadActionDialog($button), "Could not open [{$button['key']}].");
                $this->response = $scope->response;
            }
        }

        return $scope->findAction($target);
    }

    /**
     * @param  Target  $actions
     * @param  (Closure(array<string,mixed>):bool)|null  $checkActionUsing
     * @param  (Closure(string,string):string)|null  $generateMessageUsing
     * @param  array<string,mixed>  $arguments
     */
    public function assertActionExists(string | TestAction | array $actions, ?Closure $checkActionUsing = null, ?Closure $generateMessageUsing = null, array $arguments = []): static
    {
        $button = $this->inspectAction($actions, $arguments);

        if ($button === null || ($checkActionUsing && ! $checkActionUsing($button['props']))) {
            $name = implode(' > ', array_map(static fn (TestAction $action): string => $action->getName(), $this->actionPath($actions)));
            Assert::fail($generateMessageUsing ? $generateMessageUsing($name, $this->url) : "No matching action [{$name}] on [{$this->url}].");
        }

        return $this;
    }

    /**
     * @param  Target  $actions
     * @param  (Closure(array<string,mixed>):bool)|null  $checkActionUsing
     * @param  (Closure(string,string):string)|null  $generateMessageUsing
     */
    public function assertActionDoesNotExist(string | TestAction | array $actions, ?Closure $checkActionUsing = null, ?Closure $generateMessageUsing = null): static
    {
        $button = $this->inspectAction($actions);

        if ($button !== null && (! $checkActionUsing || $checkActionUsing($button['props']))) {
            Assert::fail($generateMessageUsing ? $generateMessageUsing($button['key'], $this->url) : "Unexpected action [{$button['key']}].");
        }

        return $this;
    }

    /**
     * @param  Target  $actions
     * @param  array<string,mixed>  $arguments
     */
    protected function assertActionProperty(string | TestAction | array $actions, string $property, string | bool | BackedEnum $expected, bool $matches = true, array $arguments = []): static
    {
        $button = $this->inspectAction($actions, $arguments) ?? Assert::fail('Action not found.');
        $props = $button['props'];

        if ($property === 'hidden') {
            $actual = $button['hidden'] || ($props['hiddenTrigger'] ?? false);
        } else {
            Assert::assertNotEmpty($props, "Action [{$button['key']}] has no rendered properties.");
            $actual = $props[$property] ?? (is_bool($expected) ? false : null);
        }
        $expected = $expected instanceof BackedEnum ? $expected->value : $expected;
        $message = "Unexpected [{$property}] on action [{$button['key']}].";

        if ($matches) {
            Assert::assertSame($expected, $actual, $message);
        } else {
            Assert::assertNotSame($expected, $actual, $message);
        }

        return $this;
    }

    /**
     * @param  Target  $actions
     * @param  array<string,mixed>  $arguments
     */
    public function assertActionVisible(string | TestAction | array $actions, array $arguments = []): static
    {
        return $this->assertActionProperty($actions, 'hidden', false, arguments: $arguments);
    }

    /**
     * @param  Target  $actions
     * @param  array<string,mixed>  $arguments
     */
    public function assertActionHidden(string | TestAction | array $actions, array $arguments = []): static
    {
        return $this->assertActionProperty($actions, 'hidden', true, arguments: $arguments);
    }

    /** @param Target $actions */
    public function assertActionEnabled(string | TestAction | array $actions): static
    {
        return $this->assertActionProperty($actions, 'disabled', false);
    }

    /** @param Target $actions */
    public function assertActionDisabled(string | TestAction | array $actions): static
    {
        return $this->assertActionProperty($actions, 'disabled', true);
    }

    /** @param Target $actions */
    public function assertActionHasLabel(string | TestAction | array $actions, string $label): static
    {
        return $this->assertActionProperty($actions, 'label', $label);
    }

    /** @param Target $actions */
    public function assertActionDoesNotHaveLabel(string | TestAction | array $actions, string $label): static
    {
        return $this->assertActionProperty($actions, 'label', $label, false);
    }

    /** @param Target $actions */
    public function assertActionHasIcon(string | TestAction | array $actions, string | BackedEnum $icon): static
    {
        return $this->assertActionProperty($actions, 'icon', $icon);
    }

    /** @param Target $actions */
    public function assertActionDoesNotHaveIcon(string | TestAction | array $actions, string | BackedEnum $icon): static
    {
        return $this->assertActionProperty($actions, 'icon', $icon, false);
    }

    /** @param Target $actions */
    public function assertActionHasColor(string | TestAction | array $actions, string | BackedEnum $color): static
    {
        return $this->assertActionProperty($actions, 'color', $color);
    }

    /** @param Target $actions */
    public function assertActionDoesNotHaveColor(string | TestAction | array $actions, string | BackedEnum $color): static
    {
        return $this->assertActionProperty($actions, 'color', $color, false);
    }

    /** @param Target $actions */
    public function assertActionHasUrl(string | TestAction | array $actions, string $url): static
    {
        return $this->assertActionProperty($actions, 'url', $url);
    }

    /** @param Target $actions */
    public function assertActionDoesNotHaveUrl(string | TestAction | array $actions, string $url): static
    {
        return $this->assertActionProperty($actions, 'url', $url, false);
    }

    /** @param Target $actions */
    public function assertActionShouldOpenUrlInNewTab(string | TestAction | array $actions): static
    {
        return $this->assertActionProperty($actions, 'openUrlInNewTab', true);
    }

    /** @param Target $actions */
    public function assertActionShouldNotOpenUrlInNewTab(string | TestAction | array $actions): static
    {
        return $this->assertActionProperty($actions, 'openUrlInNewTab', false);
    }

    /**
     * @param  Target  $actions
     * @param  list<Button>  $buttons
     */
    protected function matchesActions(string | TestAction | array $actions, array $buttons): bool
    {
        if ($actions === []) {
            return $buttons !== [];
        }
        $path = $this->actionPath($actions);

        $offset = count($buttons) - count($path);

        if ($offset < 0) {
            return false;
        }

        foreach ($path as $index => $target) {
            $button = $buttons[$offset + $index];
            $scope = $target->getSchemaComponent();
            $record = $target->getTable();
            $key = (is_bool($record) || $record === null) ? null : $this->tableRecordKey($record);

            if (! in_array($target->getName(), [$button['name'], $button['key']], true) || ! $target->checkArguments($button['arguments'])
                || ($key !== ($button['table']['key'] ?? null))
                || ($target->isBulk() !== ($button['props']['bulk'] ?? false))
                || ($target->getSchema() !== null && $target->getSchema() !== $button['form'])
                || ($scope === true && $button['form'] === null)
                || (is_string($scope) && ! str_starts_with($button['key'], "{$scope}.") && ! str_starts_with($button['key'], "{$button['form']}.{$scope}."))) {
                return false;
            }
        }

        return true;
    }

    /** @param Target $actions */
    public function assertActionMounted(string | TestAction | array $actions = []): static
    {
        Assert::assertTrue($this->matchesActions($actions, $this->mountedPath()), 'Expected action is not mounted.');

        return $this;
    }

    /** @param Target $actions */
    public function assertActionNotMounted(string | TestAction | array $actions = []): static
    {
        Assert::assertFalse($this->matchesActions($actions, $this->mountedPath()), 'Unexpected mounted action.');

        return $this;
    }

    public function assertActionOutcome(string $outcome): static
    {
        Assert::assertSame($outcome, $this->actionOutcome, 'Unexpected action outcome.');

        return $this;
    }

    /** @param Target $actions */
    public function assertActionHalted(string | TestAction | array $actions = []): static
    {
        Assert::assertTrue($this->matchesActions($actions, $this->lastAction), 'Expected a different action.');

        return $this->assertActionOutcome('halt');
    }

    /** @param array<int|string, string|list<string>> $keys */
    public function assertHasActionErrors(array $keys = []): static
    {
        Assert::assertNotNull($this->actionErrors, 'No action response.');

        return $this->assertErrors($keys, $this->actionErrors, true, $this->actionErrorForm);
    }

    /** @param array<int|string, string|list<string>> $keys */
    public function assertHasNoActionErrors(array $keys = []): static
    {
        Assert::assertNotNull($this->actionErrors, 'No action response.');

        return $this->assertErrors($keys, $this->actionErrors, false, $this->actionErrorForm);
    }

    public function assertNotified(Notification | string | null $notification = null): static
    {
        Assert::assertTrue($this->wasNotified($notification), 'Expected notification was not sent.');

        return $this;
    }

    public function assertNotNotified(Notification | string | null $notification = null): static
    {
        Assert::assertFalse($this->wasNotified($notification), 'Unexpected notification.');

        return $this;
    }

    protected function wasNotified(Notification | string | null $notification): bool
    {
        foreach ($this->notifications as $sent) {
            if ($notification === null || (is_string($notification) && ($sent['title'] ?? null) === $notification)) {
                return true;
            }

            if ($notification instanceof Notification) {
                $expected = $notification->popup();
                unset($expected['id'], $sent['id']);
                ksort($expected);
                ksort($sent);

                if ($expected === $sent) {
                    return true;
                }
            }
        }

        return false;
    }
}
