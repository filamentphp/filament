<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Schema;
use Filament\Schemas\Concerns\RunsActions;
use Filament\Schemas\Method;
use Filament\Schemas\Modal;
use LogicException;

class Action extends ActionTrigger
{
    use RunsActions;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    /** @var Schema | Closure(mixed ...): (list<Component> | Schema) | null */
    protected Schema | Closure | null $actionSchema = null;

    /** @var array<string, mixed> | Closure(mixed ...): array<string, mixed> | null */
    protected array | Closure | null $fillForm = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool | null */
    protected bool | Expression | Closure | null $requiresConfirmation = null;

    /** @var array<string, mixed> */
    protected array $options = [];

    protected ?string $modalLabel = null;

    protected bool | string $cancelParentActions = false;

    protected bool | string $cancelParentActionsOnClose = false;

    protected string | true | null $submitsForm = null;

    protected bool $closesSurface = false;

    protected bool $hasTrigger = true;

    protected string $presentation = 'button';

    protected string | Expression | Closure | null $url = null;

    protected ?Method $action = null;

    protected ?string $repeaterOperation = null;

    protected function option(string $name, mixed $value): static
    {
        if ($value === null) {
            unset($this->options[$name]);
        } else {
            $this->options[$name] = $value;
        }

        return $this;
    }

    /** @param array<string, mixed> | Closure | null $arguments */
    public function arguments(array | Closure | null $arguments): static
    {
        return $this->option('arguments', $arguments);
    }

    /** @param 'sm' | 'md' | 'lg' | null $size */
    public function size(?string $size): static
    {
        return $this->option('size', $size);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function outlined(bool | Expression | Closure $condition = true): static
    {
        return $this->option('outlined', $condition);
    }

    /** @param 'before' | 'after' | null $position */
    public function iconPosition(?string $position): static
    {
        return $this->option('iconPosition', $position);
    }

    /** @param 'sm' | 'md' | 'lg' | null $breakpoint */
    public function labeledFrom(?string $breakpoint): static
    {
        return $this->option('labeledFrom', $breakpoint);
    }

    public function tooltip(string | Expression | Closure | null $tooltip): static
    {
        return $this->option('tooltip', $tooltip);
    }

    public function badge(string | Expression | Closure | null $badge): static
    {
        return $this->option('badge', $badge);
    }

    /** @param list<string> | null $bindings */
    public function keyBindings(?array $bindings): static
    {
        return $this->option('keyBindings', $bindings);
    }

    /** @param array<string, string> | null $attributes */
    public function extraAttributes(?array $attributes): static
    {
        return $this->option('extraAttributes', $attributes);
    }

    public function openUrlInNewTab(bool $condition = true): static
    {
        return $this->option('openUrlInNewTab', $condition);
    }

    public function postToUrl(bool $condition = true): static
    {
        return $this->option('postToUrl', $condition);
    }

    /** @param list<string> | null $retain */
    public function createAnother(?array $retain = []): static
    {
        return $this->option('createAnother', $retain);
    }

    public function openFromUrl(bool $condition = true): static
    {
        return $this->option('openFromUrl', $condition);
    }

    public function trigger(bool $condition = true): static
    {
        $this->hasTrigger = $condition;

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

    public function dispatch(string | Expression | Closure | null $event): static
    {
        return $this->option('dispatch', $event);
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
    public function requiresConfirmation(bool | Closure | Expression $condition = true): static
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

    public function modal(?Modal $modal): static
    {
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

    /** @param string | Expression<string> | Closure $heading */
    public function modalHeading(string | Expression | Closure $heading): static
    {
        return $this->modal((clone $this->configuredModal())->heading($heading));
    }

    /** @param string | Expression<string> | Closure | null $description */
    public function modalDescription(string | Expression | Closure | null $description): static
    {
        return $this->modal((clone $this->configuredModal())->description($description));
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function modalSubmitActionLabel(string | Expression | Closure | null $label): static
    {
        return $this->modal((clone $this->configuredModal())->submitActionLabel($label));
    }

    /** @param string | Expression<string> | Closure | null $label */
    public function modalCancelActionLabel(string | Expression | Closure | null $label): static
    {
        return $this->modal((clone $this->configuredModal())->cancelActionLabel($label));
    }

    /** @param list<Action | ActionGroup> $actions */
    public function extraModalFooterActions(array $actions): static
    {
        return $this->modal((clone $this->configuredModal())->extraFooterActions($actions));
    }

    public function modalSubmitActionUsing(?Closure $callback): static
    {
        return $this->modal((clone $this->configuredModal())->submitActionUsing($callback));
    }

    public function modalCancelActionUsing(?Closure $callback): static
    {
        return $this->modal((clone $this->configuredModal())->cancelActionUsing($callback));
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function slideOver(bool | Expression | Closure $condition = true): static
    {
        return $this->modal((clone $this->configuredModal())->slideOver($condition));
    }

    /** @param list<Component> | Schema | Closure | null $components */
    public function schema(array | Schema | Closure | null $components): static
    {
        $this->actionSchema = $components === null || $components instanceof Closure ? $components : Schema::from($components);

        return $this;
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

        $modal = $this->configuredModal();

        if ($this->actionSchema !== null) {
            if ($this->hasOperation() && ! $this->action?->isWriting()) {
                throw new LogicException('An action form requires a writing action.');
            }

            $modal = $modal->withActionSchema(
                $this->actionSchema,
                $this->fillForm,
                $this->actionMethod(),
                is_string($this->label) ? $this->label : 'Details',
            );
        } elseif ($this->hasOperation()) {
            $modal = $modal->withOperation();
        }

        $surfaces['modal'] = $modal;

        return $surfaces;
    }

    public function submit(?string $form = null): static
    {
        $this->action(null);
        $this->submitsForm = $form ?? true;

        return $this;
    }

    public function close(): static
    {
        $this->action(null);
        $this->closesSurface = true;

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

    public function action(Closure | Method | null $action): static
    {
        if ($action instanceof Method && ! $action->isReading() && ! $action->isWriting()) {
            throw new LogicException('Action handlers must be reading or writing methods. Isolated methods are internal surface transport.');
        }

        $this->action = $action instanceof Closure ? Method::write($action) : $action;
        $this->repeaterOperation = null;
        $this->url = null;
        $this->submitsForm = null;
        $this->closesSurface = false;

        return $this;
    }

    /** @internal */
    public function repeaterAction(string $operation, Closure $handler): static
    {
        $this->action($handler);
        $this->repeaterOperation = $operation;

        return $this;
    }

    /** @param string | Expression<string> | Closure | null $url */
    public function url(string | Expression | Closure | null $url): static
    {
        $this->action(null);
        $this->url = $url;

        return $this;
    }

    public function button(): static
    {
        $this->presentation = 'button';

        return $this;
    }

    public function link(): static
    {
        $this->presentation = 'link';

        return $this;
    }

    public function iconButton(): static
    {
        $this->presentation = 'icon';

        return $this;
    }

    public function validate(): void
    {
        parent::validate();

        if (isset($this->options['createAnother']) && $this->submitsForm === null) {
            throw new LogicException('createAnother() requires a submit action.');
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

        if ($this->presentation === 'icon' && ! isset($props['icon'])) {
            throw new LogicException('An icon button needs an icon.');
        }

        foreach ($this->options as $name => $option) {
            $value = $context->prop($name, $option, $this);
            $props[$name] = in_array($name, ['arguments', 'extraAttributes'], true) ? (object) $value : $value;
        }

        $hasModal = $this->hasModal();
        $conditional = $this->requiresConfirmation !== null && $hasModal && $this->hasOperation() && $this->actionSchema === null
            && (! isset($this->surfaces['modal']) || ! $this->configuredModal()->hasBody());

        return [
            ...$props,
            ...($this->modalLabel !== null ? ['modalLabel' => $this->modalLabel] : []),
            'presentation' => $this->presentation,
            'url' => $context->prop('url', $this->url, $this),
            'action' => $this->actionSchema === null && $this->action !== null ? [
                'method' => 'action',
                'writing' => $this->action->isWriting(),
                ...($this->repeaterOperation === null ? [] : ['repeaterOperation' => $this->repeaterOperation]),
            ] : null,
            ...($hasModal ? ['surface' => 'modal'] : []),
            ...($hasModal && $this->shouldValidateParentForm() ? ['validateParentForm' => true] : []),
            ...($hasModal || str_contains($this->getKey() ?? '', '.') ? ['actionName' => $this->getKey()] : []),
            ...(! $this->hasTrigger && $hasModal ? ['trigger' => false] : []),
            ...($conditional ? ['requiresConfirmation' => $context->prop('requiresConfirmation', $this->requiresConfirmation, $this)] : []),
            ...($this->cancelParentActions !== false ? ['cancelParentActions' => $this->cancelParentActions] : []),
            ...($this->cancelParentActionsOnClose !== false ? ['cancelParentActionsOnClose' => $this->cancelParentActionsOnClose] : []),
            ...($this->submitsForm !== null ? ['submit' => $this->submitsForm] : []),
            ...($this->closesSurface ? ['close' => true] : []),
        ];
    }
}
