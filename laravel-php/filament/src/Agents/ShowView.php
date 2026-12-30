<?php

namespace Filament\Agents;

use Filament\Localization;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/** @internal */
class ShowView implements Tool
{
    /** @var array<string, array{name: string, inputs: array<string, string>, result: bool}> */
    public array $requests = [];

    /** @param array<string, View> $views */
    public function __construct(
        private array $views,
    ) {}

    public function name(): string
    {
        return 'showView';
    }

    public function description(): string
    {
        $definitions = array_map(static fn (View $view): array => [
            'result' => $view->isResult(), 'inputs' => (object) $view->getInputs(),
        ], $this->views);

        return Localization::get('filament-panels::agent.view.tool', ['views' => json_encode($definitions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    }

    public function schema(JsonSchema $schema): array
    {
        $shapes = [];

        foreach ($this->views as $view) {
            $inputs = [];

            foreach ($view->getInputs() as $name => $options) {
                $inputs[$name] = $schema->string()->required();

                if ($options) {
                    $inputs[$name]->enum($options);
                }
            }

            $shapes[] = $schema->object($inputs)->withoutAdditionalProperties();
        }

        return [
            'view' => $schema->string()->enum(array_keys($this->views))->required(),
            'inputs' => $schema->anyOf($shapes)->required(),
        ];
    }

    public function handle(Request $request): string
    {
        $arguments = $request->all();
        $name = $arguments['view'] ?? null;
        $inputs = $arguments['inputs'] ?? null;

        if (count($arguments) !== 2 || ! is_string($name) || ! isset($this->views[$name]) || ! is_array($inputs) || ! $this->views[$name]->accepts($inputs)) {
            return Localization::get('filament-panels::agent.view.not_shown');
        }

        $this->requests[$name] = ['name' => $name, 'inputs' => $inputs, 'result' => $this->views[$name]->isResult()];

        return Localization::get('filament-panels::agent.view.requested');
    }
}
