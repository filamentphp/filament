<?php

namespace Filament;

use Filament\Contracts\HasAttribute;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use LogicException;

/** @internal */
class AttributeInput
{
    /**
     * Keys pivot attributes by name, rejecting names that can't stand beside a link's keys.
     *
     * @param  list<HasAttribute>  $attributes
     * @return array<string, HasAttribute>
     */
    public static function pivotAttributes(array $attributes): array
    {
        $pivotAttributes = [];
        $names = [];

        foreach ($attributes as $case) {
            $name = (string) $case->value;

            if (! preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $name) || in_array(strtolower($name), ['id', 'recordid'], true) || isset($names[strtolower($name)])) {
                throw new LogicException("Invalid or duplicate pivot attribute [{$name}].");
            }

            $names[strtolower($name)] = true;
            $pivotAttributes[$name] = $case;
        }

        return $pivotAttributes;
    }

    /**
     * @param  HasMany<Model, Model> | BelongsToMany<Model, Model>  $relationship
     * @param  list<string>  $names
     * @return BelongsToMany<Model, Model>
     */
    public static function pivotRelationship(HasMany | BelongsToMany $relationship, array $names): BelongsToMany
    {
        if (! $relationship instanceof BelongsToMany) {
            throw new LogicException('Pivot attributes require a many-to-many relationship.');
        }

        $keys = array_map(strtolower(...), [$relationship->newPivot()->getKeyName(), $relationship->getForeignPivotKeyName(), $relationship->getRelatedPivotKeyName()]);

        foreach ($names as $name) {
            if (! $relationship->hasPivotColumn($name) || in_array(strtolower($name), $keys, true)) {
                throw new LogicException("Declare a non-key pivot column [{$name}] using `withPivot()`.");
            }
        }

        return $relationship;
    }

    /**
     * @param  array<string, HasAttribute | null>  $writable
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function validate(Context $context, ?Model $model, array $writable, array $input): array
    {
        $rules = [];

        foreach ($writable as $name => $case) {
            $rules[$name] = $case === null ? ['nullable'] : Hidden::fromAttribute($case)->getRules($context);
            $attribute = $case?->getAttribute();
            $type = $model === null ? null : $attribute?->getType($model);
            $rule = match ($type) {
                'int' => 'integer:strict',
                'bool' => 'boolean:strict',
                'float' => 'numeric:strict',
                'string' => 'string',
                'array', 'object', Collection::class => 'array',
                default => null,
            };

            if ($rule !== null) {
                $rules[$name][] = $rule;
            } elseif (is_array($input[$name] ?? null) && ! $model?->hasCast($name, ['array', 'json', 'object', 'collection'])) {
                $rules[$name][] = 'string';
            }

            // Laravel skips non-implicit rules on blank strings. JSON keeps them distinct from `null`.
            $blank = is_string($input[$name] ?? null) && blank($input[$name]);

            if ($blank && $rule !== null && $rule !== 'string') {
                $rules[$name][] = 'filled';
            }

            if (isset($input[$name]) && ($choices = $attribute?->getOptions($model)) !== null) {
                // A pivot's casts belong to the join model, even when the parent is the form subject.
                $select = Select::make($name)->options($choices);
                $options = $select->getEnabledLabels(Select::flattenOptions($select->getOptions($context)));
                $rules[$name][] = $blank && ! array_key_exists($input[$name], $options) ? 'filled' : Rule::in(array_keys($options));
            }
        }

        $validated = Validator::make($input, $rules)->validate();

        return array_intersect_key($input, $validated);
    }
}
