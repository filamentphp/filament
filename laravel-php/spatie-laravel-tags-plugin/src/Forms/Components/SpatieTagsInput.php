<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Persistence\Association;
use Filament\SpatieLaravelTagsPlugin\Concerns\HasTagType;
use Filament\SpatieLaravelTagsPlugin\Types\AllTagTypes;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\Request;
use LogicException;
use Spatie\Tags\HasTags;
use Spatie\Tags\Tag;
use WeakMap;

/** Saves tags through the model's Spatie `tags()` relationship, in the same transaction as the record. */
class SpatieTagsInput extends TagsInput implements Association
{
    use HasTagType;

    /** @var WeakMap<Request, array<int|string, string>> | null */
    private ?WeakMap $linkedTagNames = null;

    public function getAssociation(): ?Association
    {
        return $this;
    }

    /** @return BelongsTo<Model, Model> | BelongsToMany<Model, Model> */
    public function getOptionRelationship(Context $context, Model $parent): BelongsTo | BelongsToMany
    {
        $relationship = (in_array(HasTags::class, class_uses_recursive($parent), true) && method_exists($parent, 'tags')) ? $parent->tags() : null;

        if (! $relationship instanceof BelongsToMany) {
            throw new LogicException('A Spatie tags input requires a model that uses the `' . HasTags::class . '` trait.');
        }

        if (! $this->isAnyTagTypeAllowed($context)) {
            $relationship->getQuery()->where($relationship->getRelated()->qualifyColumn('type'), $this->getTagType($context));
        }

        return $relationship;
    }

    /** @return list<int|string> */
    public function getLinkedOptionKeys(Context $context, BelongsTo | BelongsToMany $relationship): array
    {
        $linked = clone $relationship;

        if ($context->editSnapshot?->locking) {
            $linked->lockForUpdate();
        }

        $names = [];

        // The relationship selects the tag columns, so a pivot `id` can't replace the tag's key.
        foreach ($linked->get() as $tag) {
            $names[static::tagKey($tag)] = static::tagName($tag);
        }

        // Filling the field turns these keys into the names it displays.
        $this->linkedTagNames ??= new WeakMap;
        $this->linkedTagNames[$context->request] = $names + ($this->linkedTagNames[$context->request] ?? []);

        return array_keys($names);
    }

    /**
     * Finds the tag of the field's type for each submitted name, creating the ones that don't exist yet.
     * Persistence calls this in the save transaction, after it saves the record.
     *
     * @return list<int|string>
     */
    public function getAuthorizedOptionKeys(Context $context, BelongsTo | BelongsToMany $relationship, mixed $value, string $path): array
    {
        if (($value !== null) && ((! is_array($value)) || (! array_is_list($value)))) {
            throw new LogicException('A Spatie tags input saves a list of tag names.');
        }

        $names = array_values(array_unique(array_filter($value ?? [], static fn (mixed $name): bool => is_string($name) && ($name !== ''))));
        $tagClass = static::tagClass($relationship->getRelated()::class);
        $type = $this->getTagType($context);
        $keys = [];
        $linked = [];

        // Every linked tag with a submitted name keeps its link, including a fallback name from another locale and a name several types share.
        // A tag without a name in this locale keeps its link too, since the user can't see it.
        foreach ((clone $relationship)->get() as $tag) {
            if ((($name = static::tagName($tag)) === '') || in_array($name, $names, true)) {
                $keys[] = static::tagKey($tag);
                $linked[] = $name;
            }
        }

        $names = array_diff($names, $linked);

        $locale = $tagClass::getLocale();
        $locale = is_string($locale) ? $locale : null;

        foreach ($names as $name) {
            if (! $type instanceof AllTagTypes) {
                $keys[] = static::tagKey($tagClass::findOrCreateFromString($name, $type, $locale));

                continue;
            }

            $tags = $tagClass::findFromStringOfAnyType($name, $locale);
            $tags = ($tags instanceof Collection) ? $tags->all() : [];

            foreach (($tags === []) ? [$tagClass::findOrCreateFromString($name, locale: $locale)] : $tags as $tag) {
                $keys[] = static::tagKey($tag);
            }
        }

        return array_values(array_unique($keys));
    }

    /** Tags save through the `tags` relationship, so they can't be joined into one string. */
    public function separator(string | Closure | null $separator = ','): static
    {
        if ($separator !== null) {
            throw new LogicException("A Spatie tags input saves tags through the `tags` relationship, so it can't use `separator()`.");
        }

        return parent::separator(null);
    }

    /**
     * Spatie orders tags on the tags table, not on each record's links, so a record can't keep its own order.
     *
     * @param  bool | Expression<bool> | Closure  $condition
     */
    public function reorderable(bool | Expression | Closure $condition = true): static
    {
        if ($condition !== false) {
            throw new LogicException("A Spatie tags input keeps Spatie's tag order, so it can't use `reorderable()`.");
        }

        return parent::reorderable(false);
    }

    public function getPivotData(Context $context): array
    {
        return [];
    }

    /** @return list<string> */
    public function getSuggestions(Context $context): array
    {
        if ($this->suggestions !== null) {
            return parent::getSuggestions($context);
        }

        // Spatie shares each tag between every record, so suggestions come from the whole tags table.
        $model = $context->getSubjectType();
        $query = static::tagClass((is_string($model) && method_exists($model, 'getTagClassName')) ? $model::getTagClassName() : config('tags.tag_model', Tag::class))::query();

        if (! $this->isAnyTagTypeAllowed($context)) {
            $query->where('type', $this->getTagType($context));
        }

        $names = [];

        foreach ($query->get() as $tag) {
            $names[static::tagName($tag)] = true;
        }

        unset($names['']);

        return array_map(strval(...), array_keys($names));
    }

    protected function toFilledState(Context $context, mixed $value): mixed
    {
        $names = $this->linkedTagNames[$context->request] ?? [];

        if (is_array($value) && array_is_list($value) && ($names !== [])) {
            // A tag without a name in this locale stays linked without showing an empty tag.
            $value = array_values(array_unique(array_filter(
                array_map(static fn (mixed $key): int | string | null => (is_int($key) || is_string($key)) ? ($names[$key] ?? $key) : null, $value),
                static fn (int | string | null $name): bool => ($name !== null) && ($name !== ''),
            )));
        }

        return parent::toFilledState($context, $value);
    }

    /** @return class-string<Tag> */
    protected static function tagClass(mixed $class): string
    {
        if (! is_string($class) || ! is_a($class, Tag::class, true)) {
            throw new LogicException('The tag model must extend `' . Tag::class . '`.');
        }

        return $class;
    }

    protected static function tagKey(mixed $tag): int | string
    {
        $key = ($tag instanceof Model) ? $tag->getKey() : null;

        return (is_int($key) || is_string($key)) ? $key : throw new LogicException('A tag needs an integer or string key.');
    }

    protected static function tagName(Model $tag): string
    {
        $name = $tag->getAttributeValue('name');

        return is_string($name) ? $name : '';
    }
}
