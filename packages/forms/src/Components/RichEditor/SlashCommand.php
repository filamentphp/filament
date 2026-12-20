<?php

namespace Filament\Forms\Components\RichEditor;

use BackedEnum;
use Closure;
use Filament\Forms\Components\RichEditor;
use Filament\Support\Components\Component;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Js;

class SlashCommand extends Component
{
    protected string $name;

    protected string | Htmlable | Closure | null $label = null;

    protected string | BackedEnum | Htmlable | Closure | null $icon = null;

    /**
     * @var array<string> | Closure
     */
    protected array | Closure $keywords = [];

    protected string | Closure | null $jsHandler = null;

    protected RichEditor $editor;

    protected string $evaluationIdentifier = 'command';

    final public function __construct(string $name)
    {
        $this->name = $name;
    }

    public static function make(string $name): static
    {
        $static = app(static::class, ['name' => $name]);
        $static->configure();

        return $static;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function editor(RichEditor $editor): static
    {
        $this->editor = $editor;

        return $this;
    }

    public function getEditor(): RichEditor
    {
        return $this->editor;
    }

    public function label(string | Htmlable | Closure | null $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getLabel(): string | Htmlable | null
    {
        return $this->evaluate($this->label);
    }

    public function icon(string | BackedEnum | Htmlable | Closure | null $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    public function getIcon(): string | BackedEnum | Htmlable | null
    {
        return $this->evaluate($this->icon);
    }

    /**
     * @param  array<string> | Closure  $keywords
     */
    public function keywords(array | Closure $keywords): static
    {
        $this->keywords = $keywords;

        return $this;
    }

    /**
     * @return array<string>
     */
    public function getKeywords(): array
    {
        return array_values($this->evaluate($this->keywords));
    }

    /**
     * Mounts an editor action when the command is selected, in the same way as `RichEditorTool::action()`.
     */
    public function action(string | Closure | null $action = null, string | Closure | null $arguments = null): static
    {
        $this->jsHandler(static fn (SlashCommand $command): string => 'mountToolAction(' . Js::from($command->evaluate($action) ?? $command->getName()) . ', { editorSelection, ...' . ($command->evaluate($arguments) ?? '{}') . ' }, $el)');

        return $this;
    }

    public function jsHandler(string | Closure | null $handler): static
    {
        $this->jsHandler = $handler;

        return $this;
    }

    public function getJsHandler(): ?string
    {
        return $this->evaluate($this->jsHandler);
    }

    /**
     * @return array<mixed>
     */
    protected function resolveDefaultClosureDependencyForEvaluationByName(string $parameterName): array
    {
        return match ($parameterName) {
            'editor' => [$this->getEditor()],
            default => parent::resolveDefaultClosureDependencyForEvaluationByName($parameterName),
        };
    }
}
