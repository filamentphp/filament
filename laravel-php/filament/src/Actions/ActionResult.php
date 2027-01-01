<?php

declare(strict_types=1);

namespace Filament\Actions;

/** @internal Keeps a replacement separate from the application's return value. */
class ActionResult
{
    /**
     * @param  array{action: string, arguments?: object} | null  $replacement
     * @param  array{redirectUrl?: string, preserve?: object}  $success
     */
    public function __construct(
        public mixed $result,
        public ?array $replacement,
        public array $success = [],
    ) {}

    /** @return array{result: mixed, replacement?: array{action: string, arguments?: object}, actionSuccess?: array<string, mixed>} */
    public static function response(mixed $result): array
    {
        return $result instanceof self
            ? [
                'result' => $result->result,
                ...$result->replacement === null ? [] : ['replacement' => $result->replacement],
                ...$result->success === [] ? [] : ['actionSuccess' => $result->success],
            ]
            : ['result' => $result];
    }
}
