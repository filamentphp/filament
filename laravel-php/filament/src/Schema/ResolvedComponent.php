<?php

namespace Filament\Schema;

use Filament\Context;
use Filament\Forms\State;
use Filament\Schema\Components\Component;
use Filament\Subject\SubjectScope;

/** @internal */
class ResolvedComponent
{
    public ?SubjectScope $subject = null;

    public int $schemaColumns = 1;

    /** @var array<string, SubjectScope | null> */
    public array $itemSubjects = [];

    /** @param list<ResolvedComponent> $ancestors */
    public function __construct(
        public Component $component,
        public string $key,
        public string $parentKey,
        public string $path,
        public string $container,
        public array $ancestors,
        public string $location,
        protected Tree $tree,
    ) {}

    public function context(Context $context, State $state, bool $writing = false, mixed $old = null): Context
    {
        $state = $writing ? $state : clone $state;

        return $context->withSubjectScope($this->subject)->at($state, $this->container, $old)
            ->withItemSubjects($this->itemSubjects)
            ->withExpressionValues(fn (string $path): mixed => $this->tree->expressionValue($context, $state, $path));
    }

    public function isServerHidden(Context $context, State $state): bool
    {
        foreach ([...$this->ancestors, $this] as $entry) {
            if ($entry->component->getHiddenExpression() === null && $entry->component->isHidden($entry->context($context, $state)->withExpressionValues(null))) {
                return true;
            }
        }

        return false;
    }

    public function isServerDisabled(Context $context, State $state): bool
    {
        foreach ([...$this->ancestors, $this] as $entry) {
            if ($entry->component->getDisabledExpression() === null && $entry->component->isDisabled($entry->context($context, $state))) {
                return true;
            }
        }

        return false;
    }

    public function isHidden(Context $context, State $state): bool
    {
        foreach ([...$this->ancestors, $this] as $entry) {
            if ($entry->component->isHidden($entry->context($context, $state))) {
                return true;
            }
        }

        return false;
    }

    public function isDisabled(Context $context, State $state): bool
    {
        foreach ([...$this->ancestors, $this] as $entry) {
            if ($entry->component->isDisabled($entry->context($context, $state))) {
                return true;
            }
        }

        return false;
    }
}
