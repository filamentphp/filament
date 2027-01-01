<?php

namespace Filament\Schemas;

use Filament\Actions\Action;
use Filament\Actions\ActionTrigger;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Item;
use Filament\Forms\FormState;
use Filament\Infolists\Components\Entry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Schema;
use Filament\Schemas\Components\Component;
use Filament\Subject\SubjectScope;
use Filament\Tables\Table;

/**
 * @internal
 *
 * @phpstan-import-type EntryScope from Context
 */
class ResolvedComponent
{
    public ?SubjectScope $subject = null;

    /** @var list<string> | false | null */
    public array | false | null $displayPaths = false;

    public ?bool $displayHidden = null;

    /** @var list<string> Page state that resolving the component read, such as a visibility callback reading page filters. */
    public array $pageStateReads = [];

    public ?bool $stateDeferred = null;

    /** @var EntryScope | null */
    public ?array $entryScope = null;

    public ?SubjectScope $persistenceOwner = null;

    public ?Schema $lazySchema = null;

    public ?Schema $layoutSchema = null;

    /** @var array<string, SubjectScope | null> */
    public array $itemSubjects = [];

    /** @var array<string, EntryScope> */
    public array $itemEntryScopes = [];

    /** @param list<ResolvedComponent> $ancestors */
    public function __construct(
        public Component $component,
        public string $key,
        public string $parentKey,
        public string $path,
        public string $container,
        public array $ancestors,
        public string $location,
        public Tree $tree,
        protected bool $inDisplayItem = false,
    ) {}

    /** @return list<ResolvedComponent> */
    public function lazyAncestors(): array
    {
        $owners = [];

        foreach ($this->ancestors as $index => $ancestor) {
            // A slot renders independently of the owner's body.
            if ($ancestor->lazySchema !== null && ! ($this->ancestors[$index + 1] ?? $this)->component instanceof Slot) {
                $owners[] = $ancestor;
            }
        }

        return $owners;
    }

    /** @param array<string, true> | null $keys */
    public function revealLazyAncestors(?array $keys = null): void
    {
        foreach ($this->lazyAncestors() as $ancestor) {
            if ($keys === null || isset($keys[$ancestor->key])) {
                $ancestor->lazySchema = null;
            }
        }
    }

    public function context(Context $context, FormState $state, bool $writing = false, mixed $old = null, bool $resolvingSchema = false): Context
    {
        $state = $writing ? $state : clone $state;

        if (! $this->inDisplayItem) {
            $context = $context->withoutItem();
        }

        // An action can address its row, but ordinary descendant callbacks don't own the item selector.
        if ($this->component instanceof ActionTrigger) {
            foreach (array_reverse($this->ancestors) as $ancestor) {
                if ($ancestor->isCollectionField()) {
                    break;
                }

                if ($ancestor->component instanceof Item) {
                    $context = $context->withItem((string) $ancestor->component->getKey(), $ancestor->component->getIndex());

                    break;
                }
            }
        }

        $here = $context->withSubjectScope($this->subject)->at($state, $this->container, $old)
            ->withResolvedComponent($this)
            ->withEntryScope($this->entryScope)
            ->withItemScopes($this->itemSubjects, $this->itemEntryScopes);

        // The schema and visibility callbacks determine which fields a preview can read.
        if ($resolvingSchema) {
            return $here->withExpressionValues(null);
        }

        return $here->withExpressionValues(fn (string $path): mixed => $this->tree->expressionValue($context, $state, $path), $this->tree);
    }

    public function isCollectionField(): bool
    {
        return $this->component instanceof Field && $this->component->getItemSchema() !== null;
    }

    public function isAttributeCollection(): bool
    {
        return $this->isCollectionField() && $this->component->getRelationship() === null;
    }

    /** @return list<self> */
    public function getStateAncestors(): array
    {
        // A field wraps its slots for visibility and hooks, but only its items belong to its data.
        $ancestors = $this->ancestors;

        foreach ($ancestors as $index => $ancestor) {
            if ($ancestor->component instanceof Field && ($ancestors[$index + 1] ?? $this)->component instanceof Slot) {
                unset($ancestors[$index]);
            }
        }

        return array_values($ancestors);
    }

    /** @return array<string, mixed> */
    public function getItemIdentities(FormState $state): array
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

    public function isFromDynamicSchema(): bool
    {
        if ($this->ancestors === []) {
            return false;
        }

        $parent = $this->ancestors[array_key_last($this->ancestors)];

        // A named slot has its own schema, independent of its owner's child schema.
        return (! $this->component instanceof Slot && $parent->component->hasDynamicSchema()) || $parent->isFromDynamicSchema();
    }

    public function isServerHidden(Context $context, FormState $state): bool
    {
        $reads = PageStateReads::of($context->request);

        return array_any([...$this->ancestors, $this], function (self $entry) use ($context, $state, $reads): bool {
            $reads->enter();

            try {
                return $entry->component->getHiddenExpression() === null
                    ? $entry->component->isHidden($entry->context($context, $state, resolvingSchema: true))
                    : ($entry->component instanceof Action && ! $entry->component->isAuthorized($entry->context($context, $state, resolvingSchema: true)))
                        || ((($entry->component instanceof Field) || ($entry->component instanceof Entry) || ($entry->component instanceof RepeatableEntry)) && $entry->component->getAttributeViewResponse($entry->context($context, $state, resolvingSchema: true))->denied());
            } finally {
                $paths = $reads->leave();

                // The ancestor refreshes its whole branch, so its children don't need their own subscription.
                if ($entry === $this) {
                    $reads->propagate($paths);
                }
            }
        });
    }

    public function maySubmitWhenHidden(): bool
    {
        return array_any([...$this->ancestors, $this], static fn (self $entry): bool => $entry->component instanceof Field && $entry->component->maySubmitWhenHidden());
    }

    public function isServerDisabled(Context $context, FormState $state): bool
    {
        return array_any([...$this->ancestors, $this], static fn (self $entry): bool => $entry->component->getDisabledExpression() === null
            ? $entry->component->isDisabled($entry->context($context, $state))
            : ($entry->component instanceof Field) && $entry->component->isUpdateRestricted($entry->context($context, $state)));
    }

    public function isHidden(Context $context, FormState $state): bool
    {
        if ($this->component instanceof Action && $this->component->doesRequireEnabledOwner() && $this->isDisabled($context, $state)) {
            return true;
        }

        return array_any([...$this->ancestors, $this], static fn (self $entry): bool => $entry->component->isHidden(
            $entry->context($context, $state, resolvingSchema: $entry->component->getHiddenExpression() === null),
        ));
    }

    public function isRecordAction(): bool
    {
        return $this->component instanceof ActionTrigger && array_any($this->ancestors, fn (self $ancestor): bool => $ancestor->component instanceof Table && str_starts_with($this->key, $ancestor->key . '.recordActions-'));
    }

    public function isInReadOnlyRelationship(): bool
    {
        return array_any([...$this->ancestors, $this], static fn (self $entry): bool => $entry->component instanceof Table && $entry->component->isRelationshipReadOnly());
    }

    public function isDisabled(Context $context, FormState $state): bool
    {
        return array_any([...$this->ancestors, $this], static fn (self $entry): bool => $entry->component->isDisabled($entry->context($context, $state)));
    }
}
