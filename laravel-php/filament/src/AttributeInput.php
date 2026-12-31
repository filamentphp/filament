<?php

namespace Filament;

use Filament\Contracts\HasAttribute;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** @internal */
class AttributeInput
{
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
