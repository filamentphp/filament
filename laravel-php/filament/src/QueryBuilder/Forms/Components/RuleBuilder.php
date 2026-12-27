<?php

namespace Filament\QueryBuilder\Forms\Components;

use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Resources\Filters\QueryBuilder;

/** @internal */
class RuleBuilder extends Field
{
    protected const bool CAN_CONTAIN_CHILDREN = false;

    protected QueryBuilder $filter;

    public function filter(QueryBuilder $filter): static
    {
        $this->filter = $filter;

        return $this;
    }

    public function getType(): string
    {
        return 'rule-builder';
    }

    public function getProps(Context $context): array
    {
        $constraints = [];

        foreach ($this->filter->getGroupedConstraints() as $group => $items) {
            foreach (is_array($items) ? $items : [$items] as $constraint) {
                $operators = [];

                foreach ($this->filter->getAvailableOperators()[$constraint->getName()] as $operator) {
                    $form = $operator->getForm()?->render($context->forSurface(), 'settings');
                    $operators[] = [
                        'name' => $operator->getName(),
                        'label' => $operator->getLabel(),
                        'inverseLabel' => (clone $operator)->inverse()->getLabel(),
                        'schema' => $form['schema'] ?? [],
                        'defaults' => (object) ($form['props']['state'] ?? []),
                    ];
                }

                $constraints[] = [
                    'name' => $constraint->getName(), 'label' => $constraint->getLabel(),
                    'group' => is_string($group) ? $group : null, 'icon' => $constraint->getIcon(),
                    'operators' => $operators,
                ];
            }
        }

        return parent::getProps($context) + [
            'constraints' => $constraints,
            'maxRules' => $this->filter->getMaxRules(),
            'maxNestingDepth' => $this->filter->getMaxNestingDepth(),
        ];
    }
}
