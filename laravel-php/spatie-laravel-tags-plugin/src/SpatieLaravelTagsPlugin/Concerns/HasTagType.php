<?php

namespace Filament\SpatieLaravelTagsPlugin\Concerns;

use Closure;
use Filament\Context;
use Filament\Resources\Record;
use Filament\SpatieLaravelTagsPlugin\Types\AllTagTypes;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use LogicException;
use Spatie\Tags\HasTags;

trait HasTagType
{
    /** @var string | AllTagTypes | Closure(mixed ...): (string | AllTagTypes | null) | null */
    protected string | AllTagTypes | Closure | null $tagType = null;

    /** Limits the component to tags of one type. `null` means tags without a type, and `AllTagTypes::make()` means tags of every type. */
    public function type(string | AllTagTypes | Closure | null $type): static
    {
        $this->tagType = $type;

        return $this;
    }

    public function getTagType(Context $context): string | AllTagTypes | null
    {
        $type = $this->evaluate($this->tagType, $context);

        if (($type !== null) && (! is_string($type)) && (! $type instanceof AllTagTypes)) {
            throw new LogicException('A tag type must be a string, `null` or `AllTagTypes::make()`.');
        }

        return $type;
    }

    public function isAnyTagTypeAllowed(Context $context): bool
    {
        return $this->getTagType($context) instanceof AllTagTypes;
    }

    /**
     * The names of the tags of the component's type, from a model's `tags` relationship, or from the `tags.name` and `tags.type` lists of a resource record.
     *
     * @return list<string>
     */
    protected function getTagNames(Context $context, mixed $source): array
    {
        if ($source instanceof Model) {
            $tags = in_array(HasTags::class, class_uses_recursive($source), true) ? $source->getRelationValue('tags') : null;
            $names = [];
            $types = [];

            foreach (($tags instanceof Collection) ? $tags : [] as $tag) {
                $names[] = $tag->getAttributeValue('name');
                $types[] = $tag->getAttributeValue('type');
            }
        } else {
            $attributes = ($source instanceof Record) ? $source->attributes : (is_array($source) ? $source : []);
            $names = $attributes['tags.name'] ?? Arr::get($attributes, 'tags.name');
            $types = $attributes['tags.type'] ?? Arr::get($attributes, 'tags.type');

            // Without both lists, such as when the resource can't read one, there is no tag to show.
            if ((! is_array($names)) || (! is_array($types)) || (count($names) !== count($types))) {
                return [];
            }

            $names = array_values($names);
            $types = array_values($types);
        }

        $isAnyTagTypeAllowed = $this->isAnyTagTypeAllowed($context);
        $type = $this->getTagType($context);
        $tags = [];

        foreach ($names as $index => $name) {
            if ((is_string($name) && ($name !== '')) && ($isAnyTagTypeAllowed || ($types[$index] === $type))) {
                $tags[$name] = $name;
            }
        }

        return array_values($tags);
    }
}
