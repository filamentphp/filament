<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Actions\Action;
use Filament\Context;
use Filament\Expression;
use Filament\Html;
use Filament\Localization;
use Filament\Schema;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Concerns\EntanglesStateWithSingularRelationship;
use Filament\Schemas\Method;
use Filament\Schemas\Slot;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use LogicException;

class Wizard extends Component
{
    use EntanglesStateWithSingularRelationship;

    /** @var string | Htmlable | Expression<string | null> | Closure(mixed ...): (string | Htmlable | null) | null */
    protected string | Htmlable | Expression | Closure | null $label = null;

    /** @var int | Expression<int> | Closure(mixed ...): int */
    protected int | Expression | Closure $startStep = 1;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isSkippable = false;

    /** @var string | Expression<string | null> | Closure(mixed ...): (string | null) | null */
    protected string | Expression | Closure | null $stepQueryStringKey = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isContained = true;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $isHeaderHidden = false;

    protected bool $usesFormActions = false;

    protected ?Closure $modifyNextActionUsing = null;

    protected ?Closure $modifyPreviousActionUsing = null;

    /** @param list<Step> | Closure $steps */
    public function __construct(array | Closure $steps = [])
    {
        $this->steps($steps);
    }

    /** @param list<Step> | Closure $steps */
    public static function make(array | Closure $steps = []): static
    {
        return app(static::class, ['steps' => $steps]);
    }

    public function getType(): string
    {
        return 'wizard';
    }

    public function getKey(): ?string
    {
        $slug = is_string($this->label) ? Str::slug(Str::transliterate($this->label, strict: true)) : '';
        $path = $this->getStatePath();

        return parent::getKey() ?? ($slug === '' ? '' : "{$slug}::") . (filled($path) ? "{$path}::wizard" : 'wizard');
    }

    /** @param list<Step> | Closure $steps */
    public function steps(array | Closure $steps): static
    {
        return $this->schema($steps);
    }

    public function getSchema(?Context $context = null, array $parameters = []): Schema
    {
        $schema = parent::getSchema($context, $parameters);

        foreach ($schema->getComponents() as $step) {
            if (! $step instanceof Step) {
                throw new LogicException('A wizard must contain steps.');
            }
        }

        return $schema;
    }

    /** @param string | Htmlable | Expression<string | null> | Closure | null $label */
    public function label(string | Htmlable | Expression | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    /** @param int | Expression<int> | Closure $startStep */
    public function startOnStep(int | Expression | Closure $startStep): static
    {
        $this->startStep = $startStep;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function skippable(bool | Expression | Closure $condition = true): static
    {
        $this->isSkippable = $condition;

        return $this;
    }

    /** @param string | Expression<string | null> | Closure | null $key */
    public function persistStepInQueryString(string | Expression | Closure | null $key = 'step'): static
    {
        $this->stepQueryStringKey = $key;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function contained(bool | Expression | Closure $condition = true): static
    {
        $this->isContained = $condition;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function hiddenHeader(bool | Expression | Closure $condition = true): static
    {
        $this->isHeaderHidden = $condition;

        return $this;
    }

    /** @internal */
    public function usesFormActions(): static
    {
        $this->usesFormActions = true;

        return $this;
    }

    public function nextAction(?Closure $callback): static
    {
        $this->modifyNextActionUsing = $callback;

        return $this;
    }

    public function previousAction(?Closure $callback): static
    {
        $this->modifyPreviousActionUsing = $callback;

        return $this;
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | null $action */
    public function cancelAction(array | Schema | Component | string | Htmlable | null $action): static
    {
        return $this->actionSlot('cancelAction', $action);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | null $action */
    public function submitAction(array | Schema | Component | string | Htmlable | null $action): static
    {
        return $this->actionSlot('submitAction', $action);
    }

    /** @param list<Component | string | Htmlable> | Schema | Component | string | Htmlable | null $action */
    protected function actionSlot(string $name, array | Schema | Component | string | Htmlable | null $action): static
    {
        if ($action === null) {
            unset($this->slots[$name]);

            return $this;
        }

        return $this->slot($name, Slot::toContentSchema($action));
    }

    public function getSlots(): array
    {
        $slots = parent::getSlots();

        foreach (['previousAction' => $this->modifyPreviousActionUsing, 'nextAction' => $this->modifyNextActionUsing] as $name => $callback) {
            $action = $name === 'nextAction'
                ? Action::make('next')->label(static fn (): string => Localization::get('filament-schemas::components.wizard.actions.next_step.label'))->action(Method::write($this->nextStep(...), settleUpdates: true))
                : Action::make('previous')->label(static fn (): string => Localization::get('filament-schemas::components.wizard.actions.previous_step.label'))->color('gray');

            $slots[] = app(Slot::class, ['name' => $name, 'owner' => $this, 'allowsFields' => false])->statePath('')->schema($callback === null
                ? [$action]
                : function (Context $context) use ($action, $callback): array {
                    $configured = clone $action;

                    return [$this->evaluate($callback, $context->forComponent($this), ['action' => $configured]) ?? $configured];
                });
        }

        return $slots;
    }

    /** @param array<string, mixed> $arguments */
    protected function nextStep(Context $context, array $arguments, Action $action): bool
    {
        $context = $context->forComponent($this);
        $steps = [];

        foreach ($context->getChildComponents() as $entry) {
            if ($entry->component instanceof Step && ! $entry->isHidden($context, $context->state)) {
                $steps[] = $entry;
            }
        }

        $index = $arguments['currentStepIndex'] ?? null;

        if (! is_int($index) || $index < 0 || $index >= count($steps) - 1 || $steps[$index]->key !== ($arguments['currentStepKey'] ?? null)) {
            return false;
        }

        if ($this->evaluateBoolean($this->isSkippable, $context->inside(''))) {
            return true;
        }

        $entry = $steps[$index];
        /** @var Step $step */
        $step = $entry->component;
        $here = $entry->context($context, $context->state, writing: true);

        try {
            $step->callBeforeValidation($here);
            $here->validateSchema($entry->key);
            $step->callAfterValidation($here);
        } catch (Halt) {
            $action->halt();
        }

        return true;
    }

    public function getProps(Context $context): array
    {
        $label = $context->prop('label', $this->label, $this);

        return [
            ...($this->label === null ? [] : ['label' => $label instanceof Htmlable ? (Html::content($label)['plain'] ?? '') : $label]),
            ...($this->startStep === 1 ? [] : ['startStep' => $context->prop('startStep', $this->startStep, $this)]),
            ...($this->stepQueryStringKey === null ? [] : ['stepQueryStringKey' => $context->prop('stepQueryStringKey', $this->stepQueryStringKey, $this)]),
            ...($this->isSkippable === false ? [] : ['skippable' => $this->evaluateBoolean($this->isSkippable, $context, 'skippable')]),
            ...($this->isHeaderHidden === false ? [] : ['hiddenHeader' => $this->evaluateBoolean($this->isHeaderHidden, $context, 'hiddenHeader')]),
            ...($this->isContained === true ? [] : ['contained' => $this->evaluateBoolean($this->isContained, $context, 'contained')]),
            ...($this->usesFormActions ? ['usesFormActions' => true] : []),
        ];
    }
}
