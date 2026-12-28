<?php

namespace Filament\Forms\Components\RichEditor;

use Closure;
use Filament\Context;
use Filament\Forms\Components\RichEditor\Concerns\HasToolbarItemSettings;

class ToolbarButtonGroup
{
    use HasToolbarItemSettings;

    protected const string EVALUATION_IDENTIFIER = 'toolbarButtonGroup';

    protected string $name;

    /** @var bool | Closure(mixed ...): bool */
    protected bool | Closure $hasTextualButtons = false;

    /** @param list<string> | Closure(mixed ...): list<string> $buttons */
    public function __construct(
        string $label,
        protected array | Closure $buttons = [],
    ) {
        $this->name($label);
    }

    /** @param list<string> | Closure $buttons */
    public static function make(string $label, array | Closure $buttons = []): static
    {
        return app(static::class, ['label' => $label, 'buttons' => $buttons]);
    }

    /** @param list<string> | Closure $buttons */
    public function buttons(array | Closure $buttons): static
    {
        $this->buttons = $buttons;

        return $this;
    }

    /** @return list<string> */
    public function getButtons(Context $context): array
    {
        return $this->evaluate($this->buttons, $context);
    }

    public function textualButtons(bool | Closure $condition = true): static
    {
        $this->hasTextualButtons = $condition;

        return $this;
    }

    public function hasTextualButtons(Context $context): bool
    {
        return $this->evaluate($this->hasTextualButtons, $context);
    }

    /** @return array<string, mixed> */
    public function getProps(Context $context): array
    {
        return [
            'label' => $this->getName(),
            'buttons' => $this->getButtons($context),
            ...$this->getToolbarItemProps($context),
            ...($this->hasTextualButtons($context) ? ['textualButtons' => true] : []),
        ];
    }
}
