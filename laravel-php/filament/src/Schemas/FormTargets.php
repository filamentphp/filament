<?php

namespace Filament\Schemas;

use Filament\Actions\Action;
use Filament\Forms\Components\Form;
use LogicException;

/** @internal Form keys are local to one page or surface, including its footer. */
class FormTargets
{
    /** @var array<string, bool> */
    private array $forms = [];

    /** @var list<string> */
    private array $dynamicPrefixes = [];

    /** @var array<string, true> */
    private array $required = [];

    /** @var array<string, true> */
    private array $componentsToSave = [];

    public function __construct(
        public ?string $primary = null,
        public ?string $footerKey = null,
        public bool $protectsEditorsByDefault = false,
    ) {}

    public function register(string $key, Form $form): void
    {
        $this->forms[$key] = $form->shouldProtectAgainstConflicts();
    }

    public function deferChildren(string $key): void
    {
        $this->dynamicPrefixes[] = $key === '' ? '' : $key . '.';
    }

    public function collect(Action $action, ?string $enclosingForm): void
    {
        if (($component = $action->getFormComponentToSave()) !== null) {
            if ($enclosingForm === null) {
                throw new LogicException('saveFormComponentOnly() requires an enclosing form.');
            }

            $this->componentsToSave[$enclosingForm . '.' . $component] = true;
        }

        $target = $action->getFormToRefresh();

        if ($target === null) {
            return;
        }

        $key = $target === true ? ($enclosingForm ?? $this->primary) : $target;

        if ($key === null || trim($key) === '') {
            throw new LogicException('refreshForm() requires a local form key, an enclosing form or a primary modal form.');
        }

        $this->required[$key] = true;
    }

    /** @param array<string, true> | null $fixedKeys */
    public function validate(?array $fixedKeys = null): void
    {
        if ($fixedKeys !== null) {
            foreach (array_keys($this->componentsToSave) as $key) {
                if (! isset($fixedKeys[$key]) && ! array_any($this->dynamicPrefixes, static fn (string $prefix): bool => str_starts_with($key, $prefix))) {
                    throw new LogicException("saveFormComponentOnly() must target a component in the form [{$key}].");
                }
            }
        }
        $this->componentsToSave = [];

        foreach (array_keys($this->required) as $key) {
            if (! isset($this->forms[$key])) {
                if (array_any($this->dynamicPrefixes, static fn (string $prefix): bool => str_starts_with((string) $key, $prefix))) {
                    continue;
                }

                throw new LogicException("refreshForm() must address a local form [{$key}].");
            }

            if (! $this->forms[$key]) {
                throw new LogicException("refreshForm() requires `protectAgainstConflicts()` on form [{$key}].");
            }
        }

        $this->required = [];
    }
}
