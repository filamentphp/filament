<?php

namespace Filament\Resources\Filters;

use ArrayObject;
use Filament\Context;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Form;
use Filament\Forms\FormState;
use Filament\Resources\InvalidSelection;
use Illuminate\Validation\ValidationException;

/** @internal */
class FilterForm extends Form
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<array-key, mixed>
     */
    public function validatedData(array $input): array
    {
        $context = app(Context::class)->withCollectionFields(new ArrayObject);
        $key = (string) $this->getKey();
        $initial = null;
        $state = $this->browserState($context, $key, $input, $initial);
        $tree = $this->tree($context, $state, $key);

        if (array_diff_key($input, $tree->flat($context, $state))) {
            throw new InvalidSelection('filters.' . $key);
        }

        foreach ($tree->fields() as $entry) {
            // Field defaults apply on the initial render, not when a user removes an indicator.
            if (! array_key_exists($entry->path, $input) && ! $entry->isDisabled($context, $state) && ! $entry->isHidden($context, $state)) {
                $state->set($entry->path, null);

                continue;
            }

            // Query parameters arrive as text, so convert them as the field converts its state for the browser.
            $value = $state->get($entry->path);

            if (is_string($value) && ($entry->component instanceof Field)) {
                $state->set($entry->path, $entry->component->toBrowser($entry->context($context, $state), $value));
            }
        }

        $values = new FormState;
        $errors = $this->handleSubmit($context, $state, $key, $input, $result, null, $initial, validateOnly: $values);

        if (isset($errors['errors'])) {
            throw ValidationException::withMessages((array) $errors['errors']);
        }

        return $values->all();
    }
}
