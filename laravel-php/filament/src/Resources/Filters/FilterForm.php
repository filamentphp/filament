<?php

namespace Filament\Resources\Filters;

use ArrayObject;
use Closure;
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

    /**
     * The fields' defaults, evaluated now, in the shape the browser sends them.
     *
     * @return array<string, mixed>
     */
    public function getDefaultInput(Context $context): array
    {
        $state = json_decode(json_encode($this->render($context->forSurface(), (string) $this->getKey())['props']['state'], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return is_array($state) ? self::named($state) ?? [] : [];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed> | null
     */
    public static function named(array $input): ?array
    {
        $named = [];

        foreach ($input as $name => $value) {
            if (! is_string($name)) {
                return null;
            }

            $named[$name] = $value;
        }

        return $named;
    }

    /**
     * Validates filters sent by the browser, reporting each field's errors under `filters.`.
     *
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    public function validatedRequestData(array $input): array
    {
        try {
            return $this->validatedData(self::named($input) ?? abort(422));
        } catch (InvalidSelection) {
            abort(422);
        } catch (ValidationException $exception) {
            $messages = [];

            foreach ($exception->errors() as $field => $errors) {
                $messages["filters.{$field}"] = $errors;
            }

            throw ValidationException::withMessages($messages);
        }
    }

    /**
     * Resolves the filters to show and apply before the browser sends any: stored values that are still valid, otherwise the defaults.
     *
     * @param  array<array-key, mixed> | null  $stored
     * @return array{array<string, mixed>, array<array-key, mixed>, array<string, mixed>} The input, its validated values and the defaults to show unapplied when they aren't valid.
     */
    public function resolveInitialInput(Context $context, ?array $stored, ?Closure $forget = null): array
    {
        $stored = $stored === null ? null : self::named($stored);

        if ($stored !== null) {
            try {
                return [$stored, $this->validatedData($stored), []];
            } catch (InvalidSelection | ValidationException) {
                // The form changed since the user applied these filters.
                $forget?->__invoke();
            }
        }

        $defaults = $this->getDefaultInput($context);

        try {
            return [$defaults, $this->validatedData($defaults), []];
        } catch (InvalidSelection | ValidationException) {
            return [[], [], $defaults];
        }
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<string, mixed>  $drafts
     * @return array{schema: list<array<string, mixed>>, applied: object, drafts?: object}
     */
    public function getFiltersProps(Context $context, array $input, array $drafts): array
    {
        return [
            'schema' => $this->render($context->forSurface(), (string) $this->getKey())['schema'],
            'applied' => (object) $input,
            ...$drafts === [] ? [] : ['drafts' => (object) $drafts],
        ];
    }
}
