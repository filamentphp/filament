<?php

namespace Filament\Schema\Components;

use BackedEnum;
use Closure;
use Filament\Color;
use Filament\Context;
use Filament\Expression;
use Filament\Schema;
use Filament\Schema\Method;
use Filament\Schema\Modal;
use Illuminate\Support\Str;
use LogicException;

class Action extends Component
{
    /** @var Schema | Closure(mixed ...): (list<Component> | Schema) | null */
    protected Schema | Closure | null $actionSchema = null;

    /** @var array<string, mixed> | Closure(mixed ...): array<string, mixed> | null */
    protected array | Closure | null $fillForm = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool | null */
    protected bool | Expression | Closure | null $requiresConfirmation = null;

    protected string | Expression | Closure $label;

    protected ?string $modalLabel = null;

    protected bool | string $cancelParentActions = false;

    protected bool | string $cancelParentActionsOnClose = false;

    protected string | true | null $submitsForm = null;

    protected bool $closesSurface = false;

    protected string $presentation = 'button';

    protected string | Expression | Closure | null $icon = null;

    /** @var string | BackedEnum | Expression<string | BackedEnum | null> | Closure(mixed ...): (string | BackedEnum | null) | null */
    protected string | BackedEnum | Expression | Closure | null $color = null;

    protected string | Expression | Closure | null $url = null;

    protected ?Method $action = null;

    protected ?string $repeaterOperation = null;

    public function __construct(string $key)
    {
        $this->key = $key;
        $this->label = Str::ucfirst(str_replace(['-', '_'], ' ', Str::kebab(Str::afterLast($key, '.'))));
    }

    public static function make(string $key): static
    {
        return app(static::class, ['key' => $key]);
    }

    /** @param string | Expression<string> | Closure $label */
    public function label(string | Expression | Closure $label): static
    {
        $this->label = $label;
        $this->modalLabel = null;

        return $this;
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

    /** @param list<Action> $actions */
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
                $this->action,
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

    public function getType(): string
    {
        return 'button';
    }

    public function slot(string $name, array | Schema | Closure $components): static
    {
        throw new LogicException('A button cannot contain named slots.');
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

    /** @param string | Expression<string> | Closure | null $icon */
    public function icon(string | Expression | Closure | null $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    /** @param string | BackedEnum | Expression<string | BackedEnum | null> | Closure | null $color */
    public function color(string | BackedEnum | Expression | Closure | null $color): static
    {
        $this->color = $color;

        return $this;
    }

    public function validate(): void
    {
        if ($this->key === null || $this->key === '') {
            throw new LogicException('An action needs a key.');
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
    }

    public function getMethods(): array
    {
        // Form handlers must only be reachable after validation through `applySurface`.
        return [...parent::getMethods(), ...($this->actionSchema === null && $this->action !== null ? ['action' => $this->action] : [])];
    }

    public function getProps(Context $context): array
    {
        $icon = $context->prop('icon', $this->icon, $this);

        if ($this->presentation === 'icon' && $icon === null) {
            throw new LogicException('An icon button needs an icon.');
        }

        $color = $context->prop('color', $this->color, $this);
        $conditional = $this->requiresConfirmation !== null && $this->hasModal() && $this->hasOperation() && $this->actionSchema === null
            && (! isset($this->surfaces['modal']) || ! $this->configuredModal()->hasBody());

        return [
            'label' => $context->prop('label', $this->label, $this),
            ...($this->modalLabel !== null ? ['modalLabel' => $this->modalLabel] : []),
            'presentation' => $this->presentation,
            'icon' => $icon,
            ...($this->color !== null ? ['color' => $color === null ? null : Color::resolveName($color, 'action')] : []),
            'url' => $context->prop('url', $this->url, $this),
            'disabled' => $this->isDisabled($context),
            'action' => $this->actionSchema === null && $this->action !== null ? [
                'method' => 'action',
                'writing' => $this->action->isWriting(),
                ...($this->repeaterOperation === null ? [] : ['repeaterOperation' => $this->repeaterOperation]),
            ] : null,
            ...($this->hasModal() ? ['surface' => 'modal', 'actionName' => $this->getKey()] : []),
            ...($conditional ? ['requiresConfirmation' => $context->prop('requiresConfirmation', $this->requiresConfirmation, $this)] : []),
            ...($this->cancelParentActions !== false ? ['cancelParentActions' => $this->cancelParentActions] : []),
            ...($this->cancelParentActionsOnClose !== false ? ['cancelParentActionsOnClose' => $this->cancelParentActionsOnClose] : []),
            ...($this->submitsForm !== null ? ['submit' => $this->submitsForm] : []),
            ...($this->closesSurface ? ['close' => true] : []),
        ];
    }
}
