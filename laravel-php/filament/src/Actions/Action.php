<?php

namespace Filament\Actions;

use BackedEnum;
use Closure;
use Filament\Actions\Concerns\RunsActions;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\IconPosition;
use Filament\IconSize;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Method;
use Filament\Size;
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

    /** @var array<string, bool | Expression<bool> | Closure> */
    protected array $flags = [];

    /** @var Size | string | Expression<Size | string | null> | Closure(mixed ...): (Size | string | null) | null */
    protected Size | string | Expression | Closure | null $size = null;

    /** @var IconSize | string | Expression<IconSize | string | null> | Closure(mixed ...): (IconSize | string | null) | null */
    protected IconSize | string | Expression | Closure | null $iconSize = null;

    /** @var IconPosition | string | Expression<IconPosition | string | null> | Closure(mixed ...): (IconPosition | string | null) | null */
    protected IconPosition | string | Expression | Closure | null $iconPosition = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): ?string | null */
    protected string | Expression | Closure | null $labeledFrom = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $badgeColor = null;

    protected ?string $modalLabel = null;

    protected bool | string $cancelParentActions = false;

    protected bool | string $cancelParentActionsOnClose = false;

    protected string | true | null $submitsForm = null;

    protected bool $closesSurface = false;

    protected bool $hasHiddenTrigger = false;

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

    /** @param bool | Expression<bool> | Closure $condition */
    protected function flag(string $name, bool | Expression | Closure $condition): static
    {
        $this->flags[$name] = $condition;

        return $this;
    }

    /** @param array<string, mixed> | Closure | null $arguments */
    public function arguments(array | Closure | null $arguments): static
    {
        return $this->option('arguments', $arguments);
    }

    /** @param Size | string | Expression<Size | string | null> | Closure | null $size */
    public function size(Size | string | Expression | Closure | null $size): static
    {
        $this->size = $size;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function outlined(bool | Expression | Closure $condition = true): static
    {
        return $this->flag('outlined', $condition);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function hiddenLabel(bool | Expression | Closure $condition = true): static
    {
        return $this->flag('hiddenLabel', $condition);
    }

    /** @param IconPosition | string | Expression<IconPosition | string | null> | Closure | null $position */
    public function iconPosition(IconPosition | string | Expression | Closure | null $position): static
    {
        $this->iconPosition = $position;

        return $this;
    }

    /** @param IconSize | string | Expression<IconSize | string | null> | Closure | null $size */
    public function iconSize(IconSize | string | Expression | Closure | null $size): static
    {
        $this->iconSize = $size;

        return $this;
    }

    /** @param 'sm' | 'md' | 'lg' | 'xl' | '2xl' | Expression<string | null> | Closure | null $breakpoint */
    public function labeledFrom(string | Expression | Closure | null $breakpoint): static
    {
        $this->labeledFrom = $breakpoint;

        return $this;
    }

    public function tooltip(string | Expression | Closure | null $tooltip): static
    {
        return $this->option('tooltip', $tooltip);
    }

    public function badge(string | int | float | Expression | Closure | null $badge): static
    {
        return $this->option('badge', $badge);
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function badgeColor(string | BackedEnum | Expression | Closure | null $color): static
    {
        $this->badgeColor = $color;

        return $this;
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

        $surfaces['modal'] = $modal->withDefaultHeading($this->label);

        return $surfaces;
    }

    public function submit(?string $form = null): static
    {
        $this->action(null);
        $this->submitsForm = $form ?? true;

        return $this;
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

    /**
     * @param  BackedEnum | string | Expression<BackedEnum | string | null> | Closure(mixed ...): (BackedEnum | string | null)  $setting
     * @param  list<string>  $choices
     */
    protected function resolveChoice(BackedEnum | string | Expression | Closure $setting, Context $context, string $prop, array $choices, string $name): ?string
    {
        $normalize = static function (mixed $value) use ($choices, $name): ?string {
            $value = $value instanceof BackedEnum ? $value->value : $value;

            if (($value !== null) && (! in_array($value, $choices, true))) {
                throw new LogicException(sprintf('Unsupported %s [%s].', $name, var_export($value, true)));
            }

            return $value;
        };

        // Check every result an expression could send to the browser.
        if ($setting instanceof Expression) {
            $setting = $setting->mapResults($normalize);
        }

        return $normalize($context->prop($prop, $setting, $this));
    }

    public function getProps(Context $context): array
    {
        $props = parent::getProps($context);

        if ($this->presentation === 'icon' && ! isset($props['icon'])) {
            throw new LogicException('An icon button needs an icon.');
        }

        foreach ($this->options as $name => $option) {
            $value = $context->prop($name, $option, $this);
            $props[$name] = $name === 'arguments' ? (object) $value : $value;
        }

        foreach ($this->flags as $name => $condition) {
            $props[$name] = $this->evaluateBoolean($condition, $context, $name);
        }

        if ($this->size !== null) {
            $props['size'] = Size::resolve($this->size, $context, 'size', $this);
        }

        if ($this->iconSize !== null) {
            $props['iconSize'] = $this->resolveChoice($this->iconSize, $context, 'iconSize', ['sm', 'md', 'lg'], 'action icon size');
        }

        if ($this->iconPosition !== null) {
            $props['iconPosition'] = IconPosition::resolve($this->iconPosition, $context, 'iconPosition', $this);
        }

        if ($this->labeledFrom !== null) {
            $props['labeledFrom'] = $this->resolveChoice($this->labeledFrom, $context, 'labeledFrom', ['sm', 'md', 'lg', 'xl', '2xl'], 'breakpoint');
        }

        if ($this->badgeColor !== null) {
            $badgeColor = $context->prop('badgeColor', $this->badgeColor, $this);
            $props['badgeColor'] = ($badgeColor === null) ? null : Color::resolveName($badgeColor, 'badge');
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
