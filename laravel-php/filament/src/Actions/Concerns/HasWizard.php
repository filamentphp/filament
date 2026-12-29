<?php

namespace Filament\Actions\Concerns;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Schema;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use LogicException;

trait HasWizard
{
    protected bool $isWizard = false;

    /** @var int | Expression<int> | Closure(mixed ...): int */
    protected int | Expression | Closure $wizardStartStep = 1;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isWizardSkippable = false;

    protected ?Closure $modifyWizardUsing = null;

    /** @param list<Step> | Closure(mixed ...): list<Step> $steps */
    public function steps(array | Closure $steps): static
    {
        $this->schema($steps);
        $this->isWizard = true;

        return $this;
    }

    /** @param int | Expression<int> | Closure $startStep */
    public function startOnStep(int | Expression | Closure $startStep): static
    {
        $this->wizardStartStep = $startStep;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function skippableSteps(bool | Expression | Closure $condition = true): static
    {
        if ($condition instanceof Expression) {
            $condition->assertBooleanResult();
        }

        $this->isWizardSkippable = $condition;

        return $this;
    }

    /** @param (Closure(Wizard): (Wizard | null | void)) | null $callback */
    public function modifyWizardUsing(?Closure $callback): static
    {
        $this->modifyWizardUsing = $callback;

        return $this;
    }

    protected function getActionSchema(): Schema | Closure | null
    {
        $schema = $this->actionSchema;

        if (! $this->isWizard || $schema === null) {
            return $schema;
        }

        /** @var list<Step> | Closure(mixed ...): list<Step> $steps */
        $steps = $schema instanceof Schema ? $schema->getComponents() : $schema;
        $wizard = Wizard::make($steps instanceof Closure ? $this->wizardCallback($steps) : $steps)
            ->contained(false)
            ->startOnStep($this->wizardStartStep instanceof Closure ? $this->wizardCallback($this->wizardStartStep) : $this->wizardStartStep)
            ->skippable($this->isWizardSkippable instanceof Closure ? $this->wizardCallback($this->isWizardSkippable) : $this->isWizardSkippable);

        $result = $this->modifyWizardUsing?->__invoke($wizard);

        if ($result !== null && ! $result instanceof Wizard) {
            throw new LogicException('A wizard callback must return a wizard or nothing.');
        }

        return Schema::make()->components([($result ?? $wizard)->usesFormActions()]);
    }

    private function wizardCallback(Closure $callback): Closure
    {
        return fn (Context $context): mixed => $this->evaluate($callback, $context, ['action' => $this]);
    }
}
