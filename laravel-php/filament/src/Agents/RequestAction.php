<?php

namespace Filament\Agents;

use Filament\Localization;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/** @internal */
class RequestAction implements Approvable, Tool
{
    use InteractsWithApprovals;

    /**
     * @param  array<string, mixed>  $inputs
     * @param  array<string, array{arguments: array<string, mixed>, outcome: string}>  $results
     */
    public function __construct(
        private readonly array $inputs,
        private readonly array $results,
    ) {}

    public function name(): string
    {
        return 'requestAction';
    }

    public function description(): string
    {
        return Localization::get('filament-panels::agent.task.tools.request_action', ['inputs' => json_encode($this->inputs, JSON_THROW_ON_ERROR)]);
    }

    public function schema(JsonSchema $schema): array
    {
        if (! $this->inputs) {
            return [];
        }

        return ['action' => $schema->string()->enum(array_keys($this->inputs))->required(), 'input' => $schema->string()->required()];
    }

    public function handle(Request $request): string
    {
        // Continuation only reports the result. It never invokes a handler.
        $result = $this->results[$request->toolCallId()] ?? abort(409);
        abort_unless($result['arguments'] === $request->all(), 409);

        return json_encode(['outcome' => $result['outcome']], JSON_THROW_ON_ERROR);
    }
}
