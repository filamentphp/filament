<?php

namespace Filament\Agents;

use Filament\Localization;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/** @internal */
class AskUser implements Approvable, Tool
{
    use InteractsWithApprovals;

    /** @param array<string, array{question: string, answer: string}> $answers */
    public function __construct(
        private readonly array $answers = [],
        private readonly bool $stale = false,
    ) {}

    public function name(): string
    {
        return 'askUser';
    }

    public function description(): string
    {
        return Localization::get('filament-panels::agent.task.tools.ask_user');
    }

    public function schema(JsonSchema $schema): array
    {
        return ['question' => $schema->string()->required()];
    }

    public function handle(Request $request): string
    {
        $reply = $this->answers[$request->toolCallId()] ?? abort(409);
        abort_unless($request->all() === ['question' => $reply['question']], 409);

        return json_encode([
            'answer' => $reply['answer'],
            ...($this->stale ? ['warning' => Localization::get('filament-panels::agent.task.tools.stale')] : []),
        ], JSON_THROW_ON_ERROR);
    }
}
