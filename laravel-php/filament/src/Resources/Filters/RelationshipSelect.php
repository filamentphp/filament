<?php

namespace Filament\Resources\Filters;

use Filament\Context;
use Filament\Forms\Components\Select;
use Filament\Forms\SelectOption;
use Filament\Forms\SelectOptionPage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Str;
use LogicException;

/**
 * The field of a relationship `SelectFilter`. It only reads options, so a single or multiple choice may use
 * either kind of relationship of the filtered model.
 *
 * @internal
 */
class RelationshipSelect extends Select
{
    /** @var class-string<Model> */
    protected string $model;

    protected ?string $emptyOptionLabel = null;

    /** @param class-string<Model> $model */
    public function filteredModel(string $model): static
    {
        $this->model = $model;

        return $this;
    }

    public function emptyOption(?string $label): static
    {
        $this->emptyOptionLabel = $label;

        return $this;
    }

    protected function optionParent(Context $context): Model
    {
        return app($this->model);
    }

    protected function isRelationshipMultiple(Context $context): bool
    {
        return false;
    }

    public function getOptionRelationship(Context $context, Model $parent): BelongsTo | BelongsToMany
    {
        try {
            $name = $this->checkedRelationshipName($context, $parent, BelongsTo::class);
        } catch (LogicException) {
            try {
                $name = $this->checkedRelationshipName($context, $parent, BelongsToMany::class);
            } catch (LogicException) {
                $name = $this->getRelationshipName($context) ?? $this->getName();

                throw new LogicException("The relationship [{$name}] must declare a [BelongsTo] or [BelongsToMany] return type.");
            }
        }

        $relationship = $parent->{$name}();

        if ((! $relationship instanceof BelongsTo && ! $relationship instanceof BelongsToMany) || $relationship instanceof MorphTo || $relationship instanceof MorphToMany) {
            throw new LogicException('A select filter requires a BelongsTo or BelongsToMany relationship.');
        }

        return $relationship;
    }

    public function getOptionsPageFromRelationship(Context $context, ?string $search, int $page, int $perPage): SelectOptionPage
    {
        $label = $this->emptyOptionLabel;

        $search = $search === '' ? null : $search;

        // Like the relationship's options, the empty option waits for a search unless the filter preloads.
        $waitsForSearch = ($search === null) && $this->isSearchable($context) && ! $this->isPreloaded($context);

        if (($label === null) || $waitsForSearch || (($search !== null) && ! Str::contains($label, $search, ignoreCase: true))) {
            return parent::getOptionsPageFromRelationship($context, $search, $page, $perPage);
        }

        $empty = SelectOption::make(SelectFilter::EMPTY_RELATIONSHIP_OPTION_KEY, $label);

        // The empty option leads the first page, so the records after it shift back by one.
        if ($page > 1) {
            return $this->getRelationshipOptionsSlice($context, $search, (($page - 1) * $perPage) - 1, $perPage);
        }

        $results = $this->getRelationshipOptionsSlice($context, $search, 0, $perPage - 1);

        return SelectOptionPage::make([$empty, ...collect($results->options)->all()], hasMore: $results->hasMore);
    }

    protected function relationshipOptions(Context $context, array $values, BelongsTo | BelongsToMany | null $relationship = null): array
    {
        $related = array_values(array_filter($values, static fn (mixed $value): bool => $value !== SelectFilter::EMPTY_RELATIONSHIP_OPTION_KEY));
        $options = parent::relationshipOptions($context, $related, $relationship);

        if (($this->emptyOptionLabel !== null) && in_array(SelectFilter::EMPTY_RELATIONSHIP_OPTION_KEY, $values, true)) {
            array_unshift($options, SelectOption::make(SelectFilter::EMPTY_RELATIONSHIP_OPTION_KEY, $this->emptyOptionLabel));
        }

        return $options;
    }
}
