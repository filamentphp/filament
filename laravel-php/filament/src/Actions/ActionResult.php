<?php

namespace Filament\Actions;

/** @internal Keeps a replacement separate from the application's return value. */
class ActionResult
{
    /** @param array{action: string, arguments?: object} $replacement */
    public function __construct(
        public mixed $result,
        public array $replacement,
    ) {}

    /** @return array{result: mixed, replacement?: array{action: string, arguments?: object}} */
    public static function response(mixed $result): array
    {
        return $result instanceof self
            ? ['result' => $result->result, 'replacement' => $result->replacement]
            : ['result' => $result];
    }
}
