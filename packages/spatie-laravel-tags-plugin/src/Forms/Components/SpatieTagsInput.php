<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\SpatieLaravelTagsPlugin\Types\AllTagTypes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\Tags\Tag;

class SpatieTagsInput extends TagsInput
{
    protected string | Closure | AllTagTypes | null $type = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->type(new AllTagTypes);

        $this->loadStateFromRelationshipsUsing(static function (SpatieTagsInput $component, ?Model $record): void {
            if (! method_exists($record, 'tagsWithType')) {
                return;
            }

            $type = $component->getType();
            $record->load('tags');

            if ($component->isAnyTagTypeAllowed()) {
                $tags = $record->getRelationValue('tags');
            } else {
                $tags = $record->tagsWithType($type);
            }

            $component->state($tags->pluck('name')->all());
        });

        $this->saveRelationshipsUsing(static function (SpatieTagsInput $component, ?Model $record, array $state): void {
            if (! method_exists($record, 'syncTagsWithType') || ! method_exists($record, 'syncTags')) {
                return;
            }

            if (! $component->isAnyTagTypeAllowed()) {
                $record->syncTagsWithType($component->resolveAttachedTags($record, $state), $component->getType());
                $record->unsetRelation('tags');

                return;
            }

            $component->syncTagsWithAnyType($record, $state);
            $record->unsetRelation('tags');
        });

        $this->dehydrated(false);
    }

    /**
     * Syncs tags with the record without taking types into account. This avoids recreating existing tags with an empty type.
     * Spatie's `HasTags` trait does not have functionality for this behavior.
     *
     * @param  array<string>  $state
     */
    protected function syncTagsWithAnyType(?Model $record, array $state): void
    {
        if (! $record instanceof Model || ! method_exists($record, 'tags')) {
            return;
        }

        $recordClassName = $record::class;
        $tagClassName = method_exists($recordClassName, 'getTagClassName')
            ? $recordClassName::getTagClassName()
            : config('tags.tag_model', Tag::class);

        $tags = collect($this->resolveAttachedTags($record, $state))->map(function (string | Model $tag) use ($tagClassName) { /** @phpstan-ignore argument.templateType */
            if ($tag instanceof Model) {
                return $tag;
            }

            $tagName = $tag;
            $locale = $tagClassName::getLocale();

            $tag = $tagClassName::findFromStringOfAnyType($tagName, $locale);

            if ($tag?->isEmpty() ?? true) {
                $tag = $tagClassName::create([
                    'name' => [$locale => $tagName],
                ]);
            }

            return $tag;
        })->flatten();

        $record->tags()->sync($tags->pluck('id'));
    }

    /**
     * Replaces the names of the tags that are already attached to the record with the tags themselves. A name does not identify
     * a tag, since tags of other types can have the same name, and the name can be a fallback from another locale.
     *
     * @param  array<string>  $state
     * @return array<string | Model>
     */
    protected function resolveAttachedTags(Model $record, array $state): array
    {
        $record->load('tags');

        $attachedTags = ($this->isAnyTagTypeAllowed() ? $record->getRelationValue('tags') : $record->tagsWithType($this->getType())) /** @phpstan-ignore method.notFound */
            ->filter(static fn (Model $tag): bool => in_array($tag->getAttributeValue('name'), $state, strict: true));

        return [
            ...$attachedTags->values()->all(),
            ...array_diff($state, $attachedTags->pluck('name')->all()),
        ];
    }

    public function type(string | Closure | AllTagTypes | null $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function getSuggestions(): array
    {
        if ($this->suggestions !== null) {
            return parent::getSuggestions();
        }

        $model = $this->getModel();
        $tagClass = ($model && method_exists($model, 'getTagClassName'))
            ? $model::getTagClassName()
            : config('tags.tag_model', Tag::class);
        $type = $this->getType();
        $query = $tagClass::query();

        if (! $this->isAnyTagTypeAllowed()) {
            $query->when(
                filled($type),
                fn (Builder $query) => $query->where('type', $type),
                fn (Builder $query) => $query->where('type', null),
            );
        }

        return $query->pluck('name')->all();
    }

    public function getType(): string | AllTagTypes | null
    {
        return $this->evaluate($this->type);
    }

    public function isAnyTagTypeAllowed(): bool
    {
        return $this->getType() instanceof AllTagTypes;
    }
}
