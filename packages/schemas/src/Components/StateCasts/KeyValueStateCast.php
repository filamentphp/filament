<?php

namespace Filament\Schemas\Components\StateCasts;

use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Illuminate\Support\Arr;

class KeyValueStateCast implements StateCast
{
    /**
     * @return array<mixed, mixed>
     */
    public function get(mixed $state): array
    {
        if (blank($state)) {
            return [];
        }

        if (! is_array($state)) {
            $state = json_decode($state, associative: true);
        }

        if (empty($state) || (! is_array($state))) {
            return [];
        }

        if (! $this->isListOfRows($state)) {
            return $state;
        }

        $state = Arr::pluck($state, 'value', 'key');

        if (array_key_exists('', $state)) {
            unset($state['']);
        }

        return $state;
    }

    /**
     * @return array<array{key: mixed, value: mixed}>
     */
    public function set(mixed $state): array
    {
        if (blank($state)) {
            return [];
        }

        if (! is_array($state)) {
            $state = json_decode($state, associative: true);
        }

        if (empty($state) || (! is_array($state))) {
            return [];
        }

        if ($this->isListOfRows($state)) {
            return $state;
        }

        if (array_key_exists('', $state)) {
            unset($state['']);
        }

        return array_map(
            fn ($value, $key): array => ['key' => $key, 'value' => $value],
            $state,
            array_keys($state),
        );
    }

    /**
     * @param  array<mixed, mixed>  $state
     */
    protected function isListOfRows(array $state): bool
    {
        if (! array_is_list($state)) {
            return false;
        }

        foreach ($state as $item) {
            if (! is_array($item)) {
                return false;
            }
        }

        return true;
    }
}
