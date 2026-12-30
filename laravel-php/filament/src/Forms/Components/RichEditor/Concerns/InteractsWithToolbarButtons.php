<?php

namespace Filament\Forms\Components\RichEditor\Concerns;

use Closure;
use Filament\Context;
use Filament\Forms\Components\RichEditor\Plugins\Contracts\HasToolbarButtons;
use Filament\Forms\Components\RichEditor\ToolbarButtonGroup;
use Illuminate\Support\Arr;

/**
 * @phpstan-type Button string | ToolbarButtonGroup
 * @phpstan-type Buttons list<Button | list<Button>>
 * @phpstan-type Modification array{enable: Buttons | Closure(mixed ...): Buttons} | array{disable: list<string | list<string>> | Closure(mixed ...): list<string | list<string>>} | array{disableAll: bool | Closure(mixed ...): bool}
 */
trait InteractsWithToolbarButtons
{
    /** @var Buttons | Closure(mixed ...): (Buttons | null) | null */
    protected array | Closure | null $toolbarButtons = null;

    /** @var list<Modification> */
    protected array $toolbarButtonsModifications = [];

    /** @var array<string, list<Button>> | Closure(mixed ...): (array<string, list<Button>> | null) | null */
    protected array | Closure | null $floatingToolbars = null;

    /** @param Buttons | Closure | null $buttons */
    public function toolbarButtons(array | Closure | null $buttons): static
    {
        $this->toolbarButtons = $buttons;
        $this->toolbarButtonsModifications = [];

        return $this;
    }

    /** @param Buttons | Closure $buttonsToEnable */
    public function enableToolbarButtons(array | Closure $buttonsToEnable = []): static
    {
        $this->toolbarButtonsModifications[] = ['enable' => $buttonsToEnable];

        return $this;
    }

    /** @param list<string | list<string>> | Closure $buttonsToDisable */
    public function disableToolbarButtons(array | Closure $buttonsToDisable = []): static
    {
        $this->toolbarButtonsModifications[] = ['disable' => $buttonsToDisable];

        return $this;
    }

    public function disableAllToolbarButtons(bool | Closure $condition = true): static
    {
        $this->toolbarButtonsModifications[] = ['disableAll' => $condition];

        return $this;
    }

    public function hasCustomToolbarButtons(Context $context): bool
    {
        return $this->evaluate($this->toolbarButtons, $context->inside('')) !== null;
    }

    /** @param string | list<string> $button */
    public function hasToolbarButton(string | array $button, Context $context): bool
    {
        $names = $this->getToolbarButtonNames($this->getToolbarButtons($context), $context);

        return array_intersect((array) $button, $names) !== [];
    }

    /** @return Buttons */
    public function getDefaultToolbarButtons(?Context $context = null): array
    {
        $showImages = $this->getUpload() !== null && ($context === null
            ? $this->hasFileAttachments !== false
            : ($context->getAncestorDrafts() !== [] || $this->evaluate($this->hasFileAttachments, $context->inside('')) !== false));

        return [
            ['bold', 'italic', 'underline', 'strike', 'subscript', 'superscript', 'link'],
            ['h2', 'h3'],
            ['alignStart', 'alignCenter', 'alignEnd'],
            ['blockquote', 'codeBlock', 'bulletList', 'orderedList'],
            [
                'table',
                ...($showImages ? ['attachFiles'] : []),
                ...($this->getCustomBlocks($context) ? ['customBlocks'] : []),
                ...($this->getMergeTags($context) ? ['mergeTags'] : []),
            ],
            ['undo', 'redo'],
        ];
    }

    /** @return list<Modification> */
    protected function getExtraToolbarButtonsModifications(Context $context): array
    {
        $modifications = [];

        foreach ($this->getPlugins($context) as $plugin) {
            if ($plugin instanceof HasToolbarButtons) {
                $modifications[] = ['enable' => $plugin->getEnabledToolbarButtons()];
                $modifications[] = ['disable' => $plugin->getDisabledToolbarButtons()];
            }
        }

        return $modifications;
    }

    /** @return list<list<Button>> */
    public function getToolbarButtons(Context $context): array
    {
        $buttons = $this->evaluate($this->toolbarButtons, $context->inside('')) ?? $this->getDefaultToolbarButtons($context);
        $buttons = $this->mapToolbarButtons($buttons, fn ($item) => $this->resolveToolbarButton($item, $context));

        foreach ([...$this->getExtraToolbarButtonsModifications($context), ...$this->toolbarButtonsModifications] as $modification) {
            if (isset($modification['disableAll'])) {
                if ($this->evaluateBoolean($modification['disableAll'], $context->inside(''))) {
                    $buttons = [];
                }
            } elseif (isset($modification['disable'])) {
                $disabled = $this->evaluate($modification['disable'], $context->inside(''));
                $buttons = $this->applyDisableToolbarButtonsModification($buttons, $this->getToolbarButtonNames($disabled, $context), $context);
            } else {
                $enabled = $this->evaluate($modification['enable'], $context->inside(''));
                $buttons = $this->applyEnableToolbarButtonsModification($buttons, $enabled, $context);
            }
        }

        // Consecutive loose buttons form a group. An explicit array always starts a new group.
        $groups = [];
        $loose = [];

        foreach ($buttons as $button) {
            if (! is_array($button)) {
                $loose[] = $button;

                continue;
            }

            if ($loose !== []) {
                $groups[] = $loose;
                $loose = [];
            }

            $groups[] = $button;
        }

        if ($loose !== []) {
            $groups[] = $loose;
        }

        return $groups;
    }

    /**
     * @param  Buttons  $buttons
     * @param  Closure(Button): (Button | null)  $map
     * @return Buttons
     */
    protected function mapToolbarButtons(array $buttons, Closure $map): array
    {
        $resolved = [];

        foreach ($buttons as $button) {
            $group = array_values(array_filter(array_map($map, Arr::wrap($button)), filled(...)));

            if ($group !== []) {
                $resolved[] = is_array($button) ? $group : $group[0];
            }
        }

        return $resolved;
    }

    protected function resolveToolbarButton(string | ToolbarButtonGroup $item, Context $context): string | ToolbarButtonGroup | null
    {
        if (is_string($item)) {
            return $item;
        }

        $item = (clone $item)->editor($this);
        $names = $item->getButtons($context);

        return $names === [] ? null : $item->buttons($names);
    }

    /**
     * @param  Buttons  $buttons
     * @return list<string>
     */
    protected function getToolbarButtonNames(array $buttons, Context $context): array
    {
        $names = [];

        foreach ($buttons as $button) {
            foreach (Arr::wrap($button) as $item) {
                if ($item instanceof ToolbarButtonGroup) {
                    array_push($names, ...$item->getButtons($context));
                } else {
                    $names[] = $item;
                }
            }
        }

        return $names;
    }

    /**
     * @param  Buttons  $buttons
     * @param  Buttons  $buttonsToEnable
     * @return Buttons
     */
    protected function applyEnableToolbarButtonsModification(array $buttons, array $buttonsToEnable, Context $context): array
    {
        $names = $this->getToolbarButtonNames($buttons, $context);
        $enabled = $this->mapToolbarButtons($buttonsToEnable, function ($item) use (&$names, $context) {
            $item = $this->resolveToolbarButton($item, $context);

            if ($item instanceof ToolbarButtonGroup) {
                array_push($names, ...$item->getButtons($context));
            } elseif ($item === null || in_array($item, $names, true)) {
                return null;
            } else {
                $names[] = $item;
            }

            return $item;
        });

        return [...$buttons, ...$enabled];
    }

    /**
     * @param  Buttons  $buttons
     * @param  list<string>  $buttonsToDisable
     * @return Buttons
     */
    protected function applyDisableToolbarButtonsModification(array $buttons, array $buttonsToDisable, Context $context): array
    {
        return $this->mapToolbarButtons($buttons, static function ($item) use ($buttonsToDisable, $context) {
            if (is_string($item)) {
                return in_array($item, $buttonsToDisable, true) ? null : $item;
            }

            $names = array_values(array_diff($item->getButtons($context), $buttonsToDisable));

            return $names === [] ? null : $item->buttons($names);
        });
    }

    /** @param array<string, list<Button>> | Closure | null $toolbars */
    public function floatingToolbars(array | Closure | null $toolbars): static
    {
        $this->floatingToolbars = $toolbars;

        return $this;
    }

    /** @return array<string, list<Button>> */
    public function getDefaultFloatingToolbars(): array
    {
        return [
            'grid' => ['gridAddColumnBefore', 'gridAddColumnAfter', 'gridDeleteColumn', 'gridDelete'],
            'table' => [
                'tableAddColumnBefore', 'tableAddColumnAfter', 'tableDeleteColumn',
                'tableAddRowBefore', 'tableAddRowAfter', 'tableDeleteRow',
                'tableMergeCells', 'tableSplitCell', 'tableToggleHeaderRow', 'tableToggleHeaderCell', 'tableDelete',
            ],
        ];
    }

    /** @return array<string, list<Button>> */
    public function getFloatingToolbars(Context $context): array
    {
        $toolbars = $this->evaluate($this->floatingToolbars, $context->inside('')) ?? $this->getDefaultFloatingToolbars();

        return array_map(fn (array $buttons): array => array_values(array_filter(array_map(
            fn (string | ToolbarButtonGroup $item): string | ToolbarButtonGroup | null => $this->resolveToolbarButton($item, $context),
            $buttons,
        ), filled(...))), $toolbars);
    }
}
