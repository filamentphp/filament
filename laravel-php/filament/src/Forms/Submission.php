<?php

declare(strict_types=1);

namespace Filament\Forms;

use JsonSerializable;

/** @internal A nested submission can reject its owner's draft writes without losing its own field errors. */
class Submission implements JsonSerializable
{
    /** @param array<string, mixed> $response */
    public function __construct(
        protected array $response,
    ) {}

    public function isAccepted(): bool
    {
        return isset($this->response['submitted']);
    }

    public function reject(string $message): void
    {
        // Keep the child's pending hook changes without marking its draft as saved.
        /** @var array{schema: list<array<string, mixed>>} $submitted */
        $submitted = $this->response['submitted'];
        $this->response['schema'] = $submitted['schema'];
        unset($this->response['submitted'], $this->response['completion'], $this->response['replacement']);
        $this->response['result'] = null;
        $this->response['formErrors'] = [$message];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->response;
    }
}
