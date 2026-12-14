<?php

namespace Filament\Schema;

use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Item;
use Filament\Forms\State;
use Filament\Schema\Components\Action;
use Filament\Schema\Components\Component;
use Filament\Subject\SubjectScope;

/** @internal */
class ResolvedComponent
{
    public ?SubjectScope $subject = null;

    public ?SubjectScope $persistenceOwner = null;

    /** @var array{schemaLayout?: array{columns?: array<string, int>, gap?: string}} */
    public array $schemaLayoutProps = [];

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
        $context = $context->withItem(null, null);

        foreach ([...$this->ancestors, $this] as $ancestor) {
            if ($ancestor->component instanceof Item) {
                $context = $context->withItem((string) $ancestor->component->getKey(), $ancestor->component->getIndex());
            }
        }

        return $context->withSubjectScope($this->subject)->at($state, $this->container, $old)
            ->withResolvedComponent($this)
            ->withItemSubjects($this->itemSubjects)
            ->withExpressionValues(fn (string $path): mixed => $this->tree->expressionValue($context, $state, $path));
    }

    public function isAttributeCollection(): bool
    {
        return $this->component instanceof Field && $this->component->getItemSchema() !== null && $this->component->getRelationship() === null;
    }

    /** @return array<string, mixed> */
    public function getItemIdentities(State $state): array
    {
        $identities = [];

        foreach ($this->ancestors as $ancestor) {
            if (! $ancestor->component instanceof Item || ($identity = $ancestor->component->getItemIdentity()) === null) {
                continue;
            }

            $path = $ancestor->path . '.' . $identity;
            $identities[$path] = $state->get($path);
        }

        return $identities;
    }

    public function isServerHidden(Context $context, State $state): bool
    {
        return array_any([...$this->ancestors, $this], static fn (self $entry): bool => $entry->component->getHiddenExpression() === null
            ? $entry->component->isHidden($entry->context($context, $state)->withExpressionValues(null))
            : $entry->component instanceof Action && ! $entry->component->isAuthorized($entry->context($context, $state)));
    }

    public function isServerDisabled(Context $context, State $state): bool
    {
        return array_any([...$this->ancestors, $this], static fn (self $entry): bool => $entry->component->getDisabledExpression() === null && $entry->component->isDisabled($entry->context($context, $state)));
    }

    public function isHidden(Context $context, State $state): bool
    {
        return array_any([...$this->ancestors, $this], static fn (self $entry): bool => $entry->component->isHidden($entry->context($context, $state)));
    }

    public function isDisabled(Context $context, State $state): bool
    {
        return array_any([...$this->ancestors, $this], static fn (self $entry): bool => $entry->component->isDisabled($entry->context($context, $state)));
    }
}
