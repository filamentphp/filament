<?php

namespace Filament\Actions\Concerns;

use InvalidArgumentException;
use stdClass;

/** @internal */
trait EncodesActionData
{
    /** @param array<array-key, mixed> $data */
    private function encode(array $data): string
    {
        return json_encode($this->canonical($data), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    private function canonical(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $fields = get_object_vars($value);
            ksort($fields, SORT_STRING);

            return (object) array_map($this->canonical(...), $fields);
        }

        if (! is_array($value)) {
            if (! is_scalar($value) && ($value !== null)) {
                throw new InvalidArgumentException('Action values must be JSON data.');
            }

            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);

            return (object) array_map($this->canonical(...), $value);
        }

        return array_map($this->canonical(...), $value);
    }
}
