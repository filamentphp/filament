<?php

namespace Filament\Forms\Components\RichEditor;

use Closure;
use Filament\Context;
use Filament\Forms\Components\RichEditor\Concerns\HasToolbarItemSettings;
use Filament\Html;
use Illuminate\Contracts\Support\Htmlable;

class RichEditorTool
{
    use HasToolbarItemSettings;

    protected const string EVALUATION_IDENTIFIER = 'tool';

    /** @var string | Htmlable | Closure(mixed ...): (string | Htmlable | null) | null */
    protected string | Htmlable | Closure | null $label = null;

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $iconAlias = null;

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $action = null;

    /** @var string | Closure(mixed ...): ?string | null */
    protected string | Closure | null $activeKey = null;

    /** @var array<string, mixed> | Closure(mixed ...): array<string, mixed> */
    protected array | Closure $activeOptions = [];

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isToggle = false;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isDisabledWhenNotActive = false;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $hasActiveStyling = true;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $isLabelHidden = true;

    public function __construct(
        protected string $name,
    ) {}

    public function label(string | Htmlable | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(Context $context): string
    {
        $label = Html::content($this->evaluate($this->label, $context) ?? '');
        $label = is_string($label) ? $label : $label['plain'];

        return blank($label) ? static::generateDefaultLabel($this->getName()) : $label;
    }

    public function iconAlias(string | Closure | null $alias): static
    {
        $this->iconAlias = $alias;

        return $this;
    }

    public function getIconAlias(Context $context): ?string
    {
        return $this->evaluate($this->iconAlias, $context);
    }

    public function action(string | Closure | null $action = null): static
    {
        $this->action = $action ?? static fn (RichEditorTool $tool): string => $tool->getName();

        return $this;
    }

    public function getAction(Context $context): ?string
    {
        return $this->action === null ? null : ($this->evaluate($this->action, $context) ?? $this->getName());
    }

    public function activeKey(string | Closure | null $key): static
    {
        $this->activeKey = $key;

        return $this;
    }

    public function getActiveKey(Context $context): string
    {
        return $this->evaluate($this->activeKey, $context) ?? $this->getName();
    }

    /** @param array<string, mixed> | Closure $options */
    public function activeOptions(array | Closure $options): static
    {
        $this->activeOptions = $options;

        return $this;
    }

    /** @return array<string, mixed> */
    public function getActiveOptions(Context $context): array
    {
        return $this->evaluate($this->activeOptions, $context);
    }

    public function toggle(bool | Closure $condition = true): static
    {
        $this->isToggle = $condition;

        return $this;
    }

    public function isToggle(Context $context): bool
    {
        return $this->evaluate($this->isToggle, $context);
    }

    public function disabledWhenNotActive(bool | Closure $condition = true): static
    {
        $this->isDisabledWhenNotActive = $condition;

        return $this;
    }

    public function isDisabledWhenNotActive(Context $context): bool
    {
        return $this->evaluate($this->isDisabledWhenNotActive, $context);
    }

    public function activeStyling(bool | Closure $condition = true): static
    {
        $this->hasActiveStyling = $condition;

        return $this;
    }

    public function hasActiveStyling(Context $context): bool
    {
        return $this->evaluate($this->hasActiveStyling, $context);
    }

    public function hiddenLabel(bool | Closure $condition = true): static
    {
        $this->isLabelHidden = $condition;

        return $this;
    }

    public function isLabelHidden(Context $context): bool
    {
        return $this->evaluate($this->isLabelHidden, $context);
    }

    /** @return array<string, mixed> */
    public function getProps(Context $context): array
    {
        $alias = $this->getIconAlias($context);
        $action = $this->getAction($context);
        $key = $this->getActiveKey($context);
        $options = $this->getActiveOptions($context);

        return [
            'name' => $this->getName(),
            'label' => $this->getLabel($context),
            ...$this->getToolbarItemProps($context),
            ...($alias === null ? [] : ['iconAlias' => $alias]),
            ...($action === null ? [] : ['action' => $action]),
            ...($key === $this->getName() ? [] : ['activeKey' => $key]),
            ...($options === [] ? [] : ['activeOptions' => (object) $options]),
            ...($this->isToggle($context) ? ['toggle' => true] : []),
            ...($this->isDisabledWhenNotActive($context) ? ['disabledWhenNotActive' => true] : []),
            ...($this->hasActiveStyling($context) ? [] : ['activeStyling' => false]),
            ...($this->isLabelHidden($context) ? [] : ['hiddenLabel' => false]),
        ];
    }
}
