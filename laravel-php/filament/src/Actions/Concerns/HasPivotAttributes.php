<?php

namespace Filament\Actions\Concerns;

use Filament\AttributeInput;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Localization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use LogicException;

trait HasPivotAttributes
{
    /** @var array<string, HasAttribute> */
    protected array $pivotAttributes = [];

    /** @param list<HasAttribute> $attributes */
    public function allowPivotAttributes(array $attributes): static
    {
        if ($this->ensureRegistered !== null) {
            throw new LogicException('Configure the pivot attributes on the action definition.');
        }

        $this->pivotAttributes = [];
        $names = [];

        foreach ($attributes as $case) {
            $name = (string) $case->value;

            if (! preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $name) || in_array(strtolower($name), ['id', 'recordid'], true) || isset($names[strtolower($name)])) {
                throw new LogicException("Invalid or duplicate pivot attribute [{$name}].");
            }

            $names[strtolower($name)] = true;
            $this->pivotAttributes[$name] = $case;
        }

        return $this;
    }

    /**
     * @param  BelongsToMany<Model, Model>  $relationship
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $inputPaths
     * @param  bool  $partial  Whether omitted values stay unchanged, as when editing an existing link.
     * @return array<string, mixed>
     */
    protected function validatedPivotData(Context $context, BelongsToMany $relationship, array $data, array $inputPaths, bool $partial = false): array
    {
        if ($this->pivotAttributes === []) {
            return [];
        }

        $pivot = $relationship->newPivot();
        $keys = array_map(strtolower(...), [$pivot->getKeyName(), $relationship->getForeignPivotKeyName(), $relationship->getRelatedPivotKeyName()]);

        foreach (array_keys($this->pivotAttributes) as $name) {
            if (! $relationship->hasPivotColumn($name) || in_array(strtolower($name), $keys, true)) {
                throw new LogicException("Declare a non-key pivot column [{$name}] using `withPivot()`.");
            }
        }

        $writable = $this->getWritablePivotAttributes($relationship->getParent(), $data, $inputPaths);
        $values = [];

        foreach (array_keys($writable) as $name) {
            if (Arr::has($data, $this->getPivotStatePath($name))) {
                $values[$name] = Arr::get($data, $this->getPivotStatePath($name));
            }
        }

        try {
            return AttributeInput::validate($context, $pivot, $partial ? array_intersect_key($writable, $values) : $writable, $values);
        } catch (ValidationException $exception) {
            $messages = [];

            foreach ($exception->errors() as $name => $errors) {
                $messages[$this->getPivotStatePath((string) $name)] = $errors;
            }

            throw ValidationException::withMessages($messages);
        }
    }

    /**
     * @internal
     *
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $inputPaths
     * @return array<string, HasAttribute>
     */
    public function getWritablePivotAttributes(Model $ownerRecord, array $data, array $inputPaths = []): array
    {
        $writable = [];

        foreach ($this->pivotAttributes as $name => $case) {
            $path = $this->getPivotStatePath($name);
            $attribute = $case->getAttribute();
            $access = $attribute->getViewAuthorizationResponse($ownerRecord);

            // A disabled field may echo its original value. A field the caller can't see must never be sent.
            if ($access->denied() && in_array($path, $inputPaths, true)) {
                throw ValidationException::withMessages([$path => Localization::get('filament-forms::validation.form.unauthorized')]);
            }

            if ($access->allowed()) {
                $access = $attribute->getUpdateAuthorizationResponse($ownerRecord);
            }

            if ($access->allowed()) {
                $writable[$name] = $case;
            } elseif (Arr::has($data, $path)) {
                throw ValidationException::withMessages([$path => $access->message() ?? Localization::get('filament-forms::validation.form.unauthorized')]);
            }
        }

        return $writable;
    }

    // A related record form keeps pivot values under `pivot`, apart from the record's own attributes.
    protected function getPivotStatePath(string $name): string
    {
        return "pivot.{$name}";
    }
}
