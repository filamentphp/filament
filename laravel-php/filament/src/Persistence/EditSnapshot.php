<?php

namespace Filament\Persistence;

use Closure;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Item;
use Filament\Forms\FormState;
use Filament\Forms\Items;
use Filament\Schemas\ResolvedComponent;
use Filament\Schemas\Tree;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * @internal
 *
 * @phpstan-type Scope array{actor: string, target: string}
 * @phpstan-type Baseline array{scope: Scope, identities: array<string, string>, records: array<string, string>, parents: array<string, string>, relationships: array<string, list<string>>, fields: array<string, string>, attributes: array<string, string>, definitions: array<string, string>}
 */
class EditSnapshot
{
    /** @var array<string, string> */
    private array $identities = [];

    /** @var array<string, string> */
    private array $records = [];

    /** @var array<string, string> */
    private array $parents = [];

    /** @var array<string, string> */
    private array $attributes = [];

    /** @var array<string, array<string, mixed>> */
    private array $raw = [];

    /** @var array<string, string> */
    private array $owners = [];

    /** @var array<string, true> */
    private array $ambiguous = [];

    /** @var array<string, list<string>> */
    private array $relationships = [];

    /** @var array<string, list<Model>> */
    private array $loaded = [];

    /** @var array<string, Model> */
    private array $lockedItems = [];

    /** @var array<string, list<Model>> */
    private array $revealed = [];

    /** @var array<string, list<Model>> */
    private array $children = [];

    /** @var array<string, string> */
    private array $fields = [];

    /** @var array<string, string> */
    private array $definitions = [];

    /** @var array<string, string> */
    private array $checkedDefinitions = [];

    /** @var array<string, ResolvedComponent> */
    private array $entries = [];

    /** @var array<string, list<ResolvedComponent>> */
    private array $siblings = [];

    /** @var array<string, array<string, int|string>> */
    private array $items = [];

    /** @var array<string, true> */
    private array $preserved = [];

    /** @var array<string, true> */
    private array $adopted = [];

    /** @var array<string, true> */
    private array $changedChildren = [];

    /** @var array<string, true> */
    private array $blockedCollections = [];

    /** @var array<string, true> */
    private array $changedPaths = [];

    /** @var array<string, bool> */
    private array $conditions = [];

    /** @var Scope */
    private readonly array $scope;

    /** @var Baseline|null */
    private ?array $original = null;

    /** @var array<string, mixed> */
    private array $submitted = [];

    public function preserves(string $path): bool
    {
        return isset($this->preserved[$path]);
    }

    public function adopted(string $path): bool
    {
        return isset($this->adopted[$path]);
    }

    public function condition(string $location): ?bool
    {
        return $this->conditions[$location] ?? null;
    }

    public function __construct(Context $context, string $key, public bool $locking = false)
    {
        $user = $context->request->user();
        $this->scope = [
            'actor' => self::hash($user instanceof Authenticatable ? [$user::class, $user->getAuthIdentifier()] : null),
            'target' => self::hash([$context->request->path(), $context->request->query(), $context->getComponentDefinitionPath(), $key]),
        ];

        if ($locking) {
            $this->original = $context->editSnapshot?->original;
            $this->submitted = $context->editSnapshot->submitted ?? [];
        }
    }

    private static function hash(mixed $value): string
    {
        return base64_encode(substr(hash('sha256', serialize($value), true), 0, 16));
    }

    public static function item(string $path, mixed $selector): string
    {
        if (! is_int($selector) && ! is_string($selector)) {
            throw ValidationException::withMessages(['_record' => 'The record identifier is invalid.']);
        }

        return $path . '.@' . self::hash((string) $selector);
    }

    public function record(string $binding, Model $record, string | int | null $generation): void
    {
        $this->identities[$binding] = self::hash([$record::class, $record->getConnectionName(), $record->getTable(), $record->getKey(), $generation]);
        $raw = $record->getRawOriginal();
        ksort($raw);
        $this->records[$binding] = self::hash($raw);
        $this->raw[$binding] = $raw;
    }

    public function subject(string $key): void
    {
        $this->identities[''] = self::hash(['subject', $key]);
    }

    /**
     * @param  list<Model>|null  $records  `null` when reconstructing descendants for deletion only.
     * @param  list<Model>|null  $children
     */
    public function relationship(string $owner, string $path, Model $parent, string $name, string $relative, ?array $records, bool $many, ?array $children): string
    {
        $key = self::hash([$parent::class, $parent->getKey(), $name, $relative]);
        $binding = $many ? $path : self::singular($path, $owner, $name);
        $this->parents[$binding] = $owner;

        if ($records !== null) {
            $this->loaded[$key] = $records;
            $this->relationships[$binding] = array_map(static fn (Model $record): string => $many ? self::item($path, $record->getKey()) : $key, $records);
        }

        if ($many) {
            foreach ($children ?? $records ?? [] as $child) {
                $this->parents[self::item($path, $child->getKey())] = $binding;
            }
        }

        if ($children !== null) {
            $this->children[$key] = $children;
            $this->parents[$binding . '.*'] = $binding;
            $this->records[$binding . '.*'] = self::hash(array_map(static fn (Model $child): array => $child->getRawOriginal(), $children));
        }

        return $binding;
    }

    private static function singular(string $path, string $owner, string $name): string
    {
        // Different owners may reveal singular relationships independently at the same state path.
        return $path . '.#' . self::hash([$owner, $name]);
    }

    /** @return list<Model>|null */
    public function loaded(Model $parent, string $name, string $relative, bool $deleting = false): ?array
    {
        $key = self::hash([$parent::class, $parent->getKey(), $name, $relative]);

        return $deleting && isset($this->children[$key]) ? $this->children[$key] : ($this->loaded[$key] ?? null);
    }

    /** @param list<Model> $records */
    public function indexLockedItems(Model $parent, string $name, array $records): void
    {
        $key = self::hash([$parent::class, $parent->getKey(), $name]);

        foreach ($records as $record) {
            $this->lockedItems[self::item($key, $record->getKey())] = $record;
        }
    }

    public function lockedItem(Model $parent, string $name, string | int $identifier): ?Model
    {
        $key = self::hash([$parent::class, $parent->getKey(), $name]);
        $record = $this->lockedItems[self::item($key, $identifier)] ?? null;

        if ($record === null || $record->getRelations() !== []) {
            return null;
        }

        // A shallow clone shares mutable casts with the instance that the saver receives.
        return $record->newFromBuilder($record->getRawOriginal());
    }

    /**
     * @param  Closure(): list<Model>  $load
     * @return list<Model>
     */
    public function reveal(string $path, Model $parent, string $name, Closure $load): array
    {
        if ($this->locking) {
            return $load();
        }

        // A second query could certify an edit made after filling the newly visible rows.
        return $this->revealed[self::hash([$path, $parent::class, $parent->getKey(), $name])] ??= $load();
    }

    public static function canonical(ResolvedComponent $entry, FormState $state): string
    {
        $path = $entry->path;

        foreach (array_reverse($entry->getItemIdentities($state), true) as $identity => $selector) {
            if ($selector === null || ! str_ends_with($identity, '._record')) {
                continue;
            }
            $row = substr($identity, 0, -8);
            $path = self::item(substr($row, 0, (int) strrpos($row, '.')), $selector) . substr($path, strlen($row));
        }

        return $path;
    }

    /** @param list<mixed> $items */
    public function changesCheckedItems(ResolvedComponent $entry, FormState $state, array $items, mixed $transformed): bool
    {
        $path = self::canonical($entry, $state);

        if (! isset($this->changedChildren[$path]) || ! is_array($transformed)) {
            return false;
        }

        return self::changesStructure($items, $transformed);
    }

    public function changesRelationship(string $path, mixed $before, mixed $after): bool
    {
        return isset($this->changedPaths[$path]) && self::changesStructure($before, $after);
    }

    private static function changesStructure(mixed $before, mixed $after): bool
    {
        if (! is_array($before) || ! is_array($after)) {
            return is_array($before) !== is_array($after);
        }

        if (($before['_record'] ?? null) !== ($after['_record'] ?? null)) {
            return true;
        }

        return array_any($before + $after, static fn ($value, $key) => self::changesStructure($before[$key] ?? null, $after[$key] ?? null));
    }

    private static function relationshipBinding(ResolvedComponent $entry, FormState $state): ?string
    {
        $relationship = $entry->component->getRelationship();

        if ($relationship === null) {
            return null;
        }
        $path = self::canonical($entry, $state);

        if ($entry->isCollectionField()) {
            return $path;
        }
        [$owner] = self::relationshipOwner($entry, $state);

        return $owner === null ? null : self::singular($path, $owner, $relationship['name']);
    }

    /** @return array{?string, string} */
    public static function relationshipOwner(ResolvedComponent $entry, FormState $state): array
    {
        $owner = '';
        $relative = $entry->path;

        foreach ($entry->getStateAncestors() as $ancestor) {
            if ($ancestor->component instanceof Item) {
                $selector = $state->get($ancestor->path . '._record');

                if ($selector === null) {
                    return [null, $relative];
                }
                $owner = self::item($owner, $selector);
            } elseif (($parent = $ancestor->component->getRelationship()) !== null) {
                $parentPath = self::canonical($ancestor, $state);
                $owner = $ancestor->isCollectionField() ? $parentPath : self::singular($parentPath, $owner, $parent['name']);
            } else {
                continue;
            }
            $relative = substr($entry->path, strlen($ancestor->path) + 1);
        }

        return [$owner, $relative];
    }

    /** @param array<string, true> $submitted */
    public function conflictsWithSubmission(Context $context, FormState $state, Tree $tree, array $submitted): bool
    {
        if ($this->changedChildren === [] && $this->blockedCollections === [] && $this->items === []) {
            return false;
        }

        foreach ($tree->entries as $entry) {
            if (! isset($submitted[$entry->location])) {
                continue;
            }

            $binding = self::relationshipBinding($entry, $state);

            if ($entry->isCollectionField()) {
                $path = self::canonical($entry, $state);

                // An attribute repeater can write JSON even when a relationship fills the same path.
                if ($binding === null && isset($this->items[$path]) && ($this->attributes[$path] ?? null) !== ($this->original['attributes'][$path] ?? null)) {
                    return true;
                }

                if ($binding !== null && isset($this->blockedCollections[$binding])) {
                    return true;
                }
            }

            if ($binding === null || ! isset($this->changedChildren[$binding])) {
                continue;
            }
            $this->changedPaths[$entry->path] = true;

            if (! $entry->isCollectionField()) {
                $this->conditions[$entry->location] = $entry->component->getRelationshipCondition($entry->context($context, $state));

                if (! $this->conditions[$entry->location]) {
                    return true;
                }
            }
        }

        return false;
    }

    public function changesMapping(FormState $state, Tree $tree): bool
    {
        if ($this->preserved === [] && $this->adopted === []) {
            return false;
        }

        $definitions = [];
        $values = $tree->stateForComparison($state);

        foreach ($tree->fieldsForComparison() as $entry) {
            $path = self::canonical($entry, $state);
            $definitions[$path] = self::definition($entry, $definitions[$path] ?? null);

            if (! isset($this->checkedDefinitions[$path]) && (! isset($this->raw['']) || isset($this->attributes[$path]))) {
                if (self::fieldHash($values->get($entry->path)) !== ($this->fields[$path] ?? null)) {
                    return true;
                }
                $this->preserved[$entry->path] = true;
            }
        }

        return array_any($definitions, fn (string $definition, string $path): bool => $definition !== ($this->checkedDefinitions[$path] ?? $this->definitions[$path] ?? null));
    }

    private static function definition(ResolvedComponent $entry, ?string $previous): string
    {
        /** @var Field $field */
        $field = $entry->component;
        $definition = [$previous, $field::class, $field->getAttribute(), $field->getRelationship()['name'] ?? null];

        foreach ($entry->getStateAncestors() as $ancestor) {
            if (($relationship = $ancestor->component->getRelationship()) !== null) {
                $definition[] = [$relationship['name'], $ancestor->component->getStatePath()];
            }
        }

        return self::hash($definition);
    }

    private static function fieldHash(mixed $value): string
    {
        // JSON doesn't distinguish the numeric input `10.0` from `10`. Raw attributes still do.
        return self::hash(json_encode($value, JSON_THROW_ON_ERROR));
    }

    public function capture(Context $context, FormState $state, Tree $tree): void
    {
        // Defaults and transformed values can reveal a section after the initial model mapping.
        if (isset($this->raw[''])) {
            foreach ($tree->entries as $entry) {
                if ($entry->isCollectionField() || ($binding = self::relationshipBinding($entry, $state)) === null || isset($this->relationships[$binding])) {
                    continue;
                }
                $here = $entry->context($context, $state)->withSubjectScope($entry->persistenceOwner);
                $parent = $here->getParentSubject();

                if (! $parent instanceof Model) {
                    continue;
                }
                $relationship = $entry->component->getRelationship($parent::class);
                [$owner, $relative] = self::relationshipOwner($entry, $state);

                if ($owner === null || ! isset($relationship['mapping'])) {
                    continue;
                }
                $child = $here->getSubject();
                $this->relationship($owner, self::canonical($entry, $state), $parent, $relationship['name'], $relative, $child instanceof Model ? [$child] : [], false, null);

                if ($child instanceof Model) {
                    $this->record($binding, $child, $relationship['mapping']->getGeneration($here));
                }
            }
        }

        $values = $tree->stateForComparison($state);

        foreach ($tree->fieldsForComparison() as $entry) {
            /** @var Field $field */
            $field = $entry->component;
            $path = self::canonical($entry, $state);
            [$owner] = self::relationshipOwner($entry, $state);

            if ($owner !== null && isset($this->raw[$owner]) && $field->getRelationship() === null) {
                $this->owners[$path] = $owner;
                $raw = $this->raw[$owner];
                $column = $field->getAttribute();
                $attribute = self::hash([$this->identities[$owner], $column, array_key_exists($column, $raw), $raw[$column] ?? null]);

                // A shared path can fill from a different owner or column than the one it writes.
                if (isset($this->attributes[$path]) && $this->attributes[$path] !== $attribute) {
                    $this->ambiguous[$path] = true;
                    $attribute = self::hash([$this->attributes[$path], $attribute]);
                }
                $this->attributes[$path] = $attribute;
            }

            if (! isset($this->entries[$path]) || $field->getRelationship() !== null) {
                $this->entries[$path] = $entry;
            }
            $this->siblings[$path][] = $entry;
            $this->definitions[$path] = self::definition($entry, $this->definitions[$path] ?? null);
            $value = $values->get($entry->path);

            if ($entry->persistenceOwner !== null && $entry->isCollectionField() && $field->getRelationship() !== null) {
                $this->items[$path] = self::itemKeys($path, $value);
                $value = array_keys($this->items[$path]);
            }
            $this->fields[$path] = self::fieldHash($value);
        }
    }

    private function showsValues(string $path, Context $context, FormState $state): bool
    {
        $show = true;

        foreach ($this->siblings[$path] as $entry) {
            if ($entry->isHidden($context, $state) || $entry->isDisabled($context, $state)) {
                throw new EditConflict;
            }

            $show = $show && $entry->component instanceof Field && $entry->component->showsConflictValues($entry->context($context, $state));
        }

        return $show;
    }

    /** @return array<string, int|string> */
    private static function itemKeys(string $path, mixed $value): array
    {
        $keys = [];

        foreach (Items::keyed($value) as $key => $item) {
            $id = $item['_record'] ?? null;
            $keys[$id === null ? 'new:' . $key : self::item($path, $id)] = $key;
        }

        return $keys;
    }

    public function needsShape(Tree $tree, FormState $state): bool
    {
        return self::reveals($tree, $state, $this->fields, $this->relationships);
    }

    /**
     * @param  array<string, string>  $fields
     * @param  array<string, list<string>>  $relationships
     */
    private static function reveals(Tree $tree, FormState $state, array $fields, array $relationships): bool
    {
        foreach ($tree->fieldsForComparison() as $entry) {
            if (! $entry->isFromDynamicSchema()) {
                continue;
            }
            $path = self::canonical($entry, $state);

            if (! isset($fields[$path]) || ($entry->component->getRelationship() !== null && ! isset($relationships[$path]))) {
                return true;
            }
        }

        return false;
    }

    public function extend(FormState $state, Tree $tree, Closure $load): ?string
    {
        $original = $this->original;

        if (($original['scope'] ?? null) !== $this->scope) {
            return null;
        }

        if (! self::reveals($tree, $state, $original['fields'], $original['relationships'])) {
            return null;
        }
        $load($this);

        $newRelationships = array_diff_key($this->relationships, $original['relationships']);

        if ($original['identities'][''] !== $this->identities[''] || (array_diff_key($this->fields, $original['fields']) === [] && $newRelationships === [])) {
            return null;
        }

        // A removed parent hides the entire relationship, even its unfiltered deletion set.
        $unseen = array_diff_key($this->records, $original['records']);

        foreach ($tree->entries as $entry) {
            if ($unseen === []) {
                break;
            }
            $binding = self::relationshipBinding($entry, $state);

            if ($binding === null) {
                continue;
            }

            if ($entry->isCollectionField()) {
                foreach (self::itemKeys($binding, $state->get($entry->path)) as $item => $key) {
                    unset($unseen[$item]);
                }
                unset($unseen[$binding . '.*']);
            } else {
                unset($unseen[$binding]);
            }
        }

        // Keep verified empty sets so a later insert still changes the subtree.
        if (array_any($unseen, static fn (string $value, string $path): bool => ! str_ends_with($path, '.*') || $value !== self::hash([]))) {
            return null;
        }

        // A hook may make new paths editable, but it never accepts a newer version of an old path.
        $this->fields = $original['fields'] + $this->fields;
        $this->definitions = $original['definitions'] + $this->definitions;
        $this->identities = $original['identities'] + $this->identities;
        $this->attributes = $original['attributes'] + $this->attributes;
        $this->records = $original['records'] + $this->records;
        $this->parents = $original['parents'] + $this->parents;
        $this->relationships = $original['relationships'] + $this->relationships;

        return $this->seal();
    }

    public function seal(): string
    {
        return Crypt::encryptString(json_encode([
            'scope' => $this->scope, 'identities' => $this->identities, 'records' => $this->records, 'parents' => $this->parents,
            'relationships' => $this->relationships, 'fields' => $this->fields, 'attributes' => $this->attributes, 'definitions' => $this->definitions,
        ], JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $submitted */
    public function open(mixed $proof, array $submitted): void
    {
        if (! is_string($proof)) {
            return;
        }

        try {
            $original = json_decode(Crypt::decryptString($proof), true);
        } catch (DecryptException) {
            return;
        }

        if (is_array($original) && is_array($original['scope'] ?? null) && isset($original['scope']['actor'], $original['scope']['target'])) {
            /** @var Baseline $original */
            $this->original = $original;
            $this->submitted = $submitted;
        }
    }

    public function hasDifferentActor(): bool
    {
        return $this->original !== null && $this->original['scope']['actor'] !== $this->scope['actor'];
    }

    public function matchesOriginalSubject(self $current): bool
    {
        return ($this->original['scope'] ?? null) === $current->scope && ($this->original['identities'][''] ?? null) === $current->identities[''];
    }

    public function hadItem(ResolvedComponent $collection, FormState $state, string $selector, string | int $identifier): bool
    {
        if (($this->original['scope'] ?? null) !== $this->scope || ($this->submitted[$collection->path . '.' . $selector] ?? null) !== $identifier) {
            return false;
        }
        $path = self::canonical($collection, $state);

        return in_array(self::item($path, $identifier), $this->original['relationships'][$path] ?? [], true);
    }

    /**
     * @param  Closure(): Tree  $rebuild
     * @return array<string, mixed>
     */
    public function reconcile(Context $context, FormState $fresh, FormState $draft, Tree $tree, Closure $rebuild): array
    {
        $original = $this->original;

        if (($original['scope'] ?? null) !== $this->scope || ($original['identities'][''] ?? null) !== $this->identities['']) {
            return ['fields' => [], 'reason' => 'reload'];
        }

        $local = new self($context, '');
        $local->capture($context, $draft, $tree);
        $this->checkedDefinitions = $local->definitions;
        $structure = ['fields' => [], 'reason' => 'structure'];

        foreach ($this->identities as $path => $identity) {
            if (isset($original['identities'][$path]) && $original['identities'][$path] !== $identity) {
                return $structure;
            }
        }

        $changed = $this->changedSubtrees($original);

        foreach ($this->relationships as $binding => $now) {
            $path = explode('.#', $binding, 2)[0];

            if (! isset($original['relationships'][$binding])) {
                if ($now !== []) {
                    $this->changedChildren[$binding] = true;
                }

                if (isset($local->items[$path]) && array_diff($now, array_keys($local->items[$path])) !== []) {
                    $this->blockedCollections[$path] = true;
                }

                continue;
            }
            $before = $original['relationships'][$binding];

            if ($before !== $now || ($now !== [] && isset($changed[$binding]))) {
                $this->changedChildren[$binding] = true;
            }

            if (! isset($local->items[$path])) {
                if ($before !== $now) {
                    return $structure;
                }

                continue;
            }
            $keys = $local->items[$path];
            $mine = array_keys($keys);

            foreach (array_diff($before, $mine) as $removed) {
                if (isset($this->records[$removed], $changed[$removed])) {
                    $this->blockedCollections[$path] = true;
                }
            }

            if ($before === $now || $mine === $now) {
                continue;
            }

            if ($mine !== $before) {
                $this->blockedCollections[$path] = true;

                continue;
            }

            foreach (array_diff($before, $now) as $removed) {
                if (array_any(array_keys($local->fields), static fn (string $field): bool => str_starts_with($field, $removed . '.') && $local->fields[$field] !== ($original['fields'][$field] ?? null))) {
                    return $structure;
                }
            }
            $target = $local->entries[$path]->path;
            $rows = Items::keyed($draft->get($target));
            $saved = Items::keyed($fresh->get($this->entries[$path]->path));
            $merged = [];

            foreach ($now as $item) {
                if (isset($keys[$item])) {
                    $merged[$keys[$item]] = $rows[$keys[$item]];
                } elseif (isset($this->items[$path][$item])) {
                    $key = Items::newKey($rows + $merged);
                    $this->adopted[$target . '.' . $key] = true;
                    $merged[$key] = $saved[$this->items[$path][$item]];
                } else {
                    return $structure;
                }
            }
            $draft->set($target, $merged);
        }

        $divergent = [];

        foreach ($local->entries as $path => $entry) {
            if (isset($this->items[$path])) {
                continue;
            }

            if (isset($this->ambiguous[$path]) && $this->attributes[$path] !== ($original['attributes'][$path] ?? null)) {
                return $structure;
            }

            if (! isset($this->entries[$path], $original['fields'][$path])) {
                if (! isset($this->raw[''])) {
                    return $structure;
                }
                $owner = $this->owners[$path] ?? null;

                if ($owner !== null && $this->records[$owner] !== ($original['records'][$owner] ?? null)) {
                    if ($local->fields[$path] !== ($this->fields[$path] ?? null)) {
                        return $structure;
                    }
                    $this->preserved[$entry->path] = true;
                }

                continue;
            }
            $current = $this->entries[$path];
            $stored = $this->attributes[$path] ?? null;
            $before = $original['fields'][$path];
            $mine = $local->fields[$path];
            $now = $this->fields[$path];
            $resolution = $context->wireRequest->resolutions->{$entry->path} ?? null;

            if ($this->definitions[$path] !== $original['definitions'][$path] || $local->definitions[$path] !== $original['definitions'][$path]) {
                return $structure;
            }

            if ($resolution === null && $before === $now && $stored === ($original['attributes'][$path] ?? null)) {
                continue;
            }

            $value = $fresh->get($current->path);

            if (($resolution === null && $mine === $before) || $mine === $now) {
                $this->preserved[$entry->path] = true;
                $draft->set($entry->path, $value);

                continue;
            }
            $owner = $this->owners[$path] ?? '';
            $comparison = json_encode([
                $this->scope, $this->identities[''], $this->identities[$owner], $path, $this->definitions[$path],
                $before, $original['attributes'][$path] ?? null, $mine, $now, $stored,
            ], JSON_THROW_ON_ERROR);
            $token = static fn (bool $show): string => hash_hmac('sha256', $comparison . (int) $show, Crypt::getKey());
            $previous = $resolution instanceof stdClass ? ($resolution->token ?? null) : null;
            $choice = $resolution instanceof stdClass ? ($resolution->choice ?? null) : null;

            if ($choice === 'saved') {
                $display = $local->showsValues($path, $context, $draft) && $this->showsValues($path, $context, $fresh);

                if ($previous === $token($display)) {
                    $this->preserved[$entry->path] = true;
                    $draft->set($entry->path, $value);
                } else {
                    $choice = null;
                }
            }
            $divergent[$path] = [$token, $choice, $previous];
        }

        // A later field can decide whether an earlier field participates in this save.
        if ($divergent !== [] && ($this->preserved !== [] || $this->adopted !== [])) {
            $tree = $rebuild();

            if ($this->changesMapping($draft, $tree)) {
                return $structure;
            }
            $local = new self($context, '');
            $local->capture($context, $draft, $tree);
        }
        $fields = [];

        foreach ($divergent as $path => [$token, $choice, $previous]) {
            $entry = $local->entries[$path] ?? null;

            if ($entry === null) {
                return $structure;
            }

            if (! array_any($local->siblings[$path], static fn (ResolvedComponent $sibling): bool => self::participates($sibling, $context, $draft))) {
                continue;
            }
            $current = $this->entries[$path];

            if ($entry->isCollectionField()) {
                return $structure;
            }

            $showDraft = $local->showsValues($path, $context, $draft);
            $show = $this->showsValues($path, $context, $fresh) && $showDraft;
            $currentToken = $token($show);

            if ($choice === 'saved' && $previous !== $currentToken) {
                return $structure;
            }

            if ($previous !== $currentToken || ($choice !== 'draft' && $choice !== 'saved')) {
                $comparison = ['path' => $entry->path, 'token' => $currentToken];

                if ($show) {
                    $comparison += ['draft' => $draft->get($entry->path), 'saved' => $fresh->get($current->path)];
                }
                $fields[] = $comparison;
            }
        }

        return $fields === [] ? [] : ['fields' => $fields];
    }

    private static function participates(ResolvedComponent $entry, Context $context, FormState $state): bool
    {
        foreach ([...$entry->ancestors, $entry] as $ancestor) {
            if ($ancestor->component instanceof Field && ! $ancestor->component->isSubmitted($ancestor->context($context, $state))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  Baseline  $original
     * @return array<string, true>
     */
    private function changedSubtrees(array $original): array
    {
        $changed = [];

        foreach (array_keys($this->records + $original['records']) as $key) {
            if (($this->records[$key] ?? null) === ($original['records'][$key] ?? null)) {
                continue;
            }

            // Browser paths can overlap. A deletion only affects the record's actual descendants.
            foreach ([$original['parents'], $this->parents] as $parents) {
                for ($owner = $key; $owner !== ''; $owner = $parents[$owner] ?? '') {
                    $changed[$owner] = true;
                }
            }
        }

        return $changed;
    }
}
