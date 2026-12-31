<?php

namespace Filament\Agents;

use Closure;
use Filament\Auth\ModelAuthorization;
use Filament\Collaboration\Audience;
use Filament\Context;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Pages\Page as ResourcePage;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Laravel\Ai\Contracts\Agent as LaravelAgent;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\ToolNameResolver;
use LogicException;

class Agent
{
    /** @var list<class-string<Tool>> | Closure */
    protected array | Closure $tools = [];

    /** @var list<View> | Closure */
    protected array | Closure $views = [];

    /** @var array<array-key, mixed> | Closure */
    protected array | Closure $resourceTools = [];

    protected ?Closure $authorizeUsing = null;

    protected ?Closure $audienceUsing = null;

    protected bool | Closure $hasTasks = false;

    /** @var list<string> | Closure */
    protected array | Closure $taskActions = [];

    protected ?Closure $taskAudienceUsing = null;

    /** @param class-string<LaravelAgent> $agent */
    public function __construct(
        protected string $agent,
    ) {}

    /** @param class-string<LaravelAgent> $agent */
    public static function make(string $agent): static
    {
        return app(static::class, ['agent' => $agent]);
    }

    /** @return class-string<LaravelAgent> */
    public function getAgent(): string
    {
        return $this->agent;
    }

    /** @param list<class-string<Tool>> | Closure $tools */
    public function tools(array | Closure $tools): static
    {
        $this->tools = $tools;

        return $this;
    }

    /** @param array<string, list<string>> | Closure $resources */
    public function resourceTools(array | Closure $resources): static
    {
        $this->resourceTools = $resources;

        return $this;
    }

    /**
     * @return array<array-key, mixed> | Closure
     *
     * @internal
     */
    public function getResourceTools(): array | Closure
    {
        return $this->resourceTools;
    }

    /** @return array<string, Tool> */
    public function getTools(Context $context): array
    {
        $classes = $context->evaluate($this->tools);

        if (! is_array($classes) || ! array_is_list($classes)) {
            throw new LogicException('Agent tools must be a list of Laravel AI tool classes.');
        }

        $tools = [];

        foreach ($classes as $class) {
            if (! is_string($class) || ! is_a($class, Tool::class, true)) {
                throw new LogicException('Agent tools must implement the Laravel AI `Tool` contract.');
            }

            $tool = app($class, ['context' => $context]);
            $name = ToolNameResolver::resolve($tool);

            if (blank($name) || in_array($name, ['readContext', 'suggestChange', 'editDraft', 'showView', 'askUser', 'requestAction'], true) || isset($tools[$name])) {
                throw new LogicException("The agent tool name [{$name}] is empty, reserved or already in use.");
            }

            $tools[$name] = $tool;
        }

        $resources = $context->evaluate($this->resourceTools);

        if (! is_array($resources)) {
            throw new LogicException('Agent resource tools must map resource slugs to operations.');
        }

        foreach (app(ResourceTools::class, ['resources' => $resources])->resolve($context) as $name => $tool) {
            if (isset($tools[$name])) {
                throw new LogicException("The agent tool name [{$name}] is already in use by a resource tool.");
            }

            $tools[$name] = $tool;
        }

        return $tools;
    }

    /** @param list<View> | Closure $views */
    public function views(array | Closure $views): static
    {
        $this->views = $views;

        return $this;
    }

    /** @return array<string, View> */
    public function getViews(Context $context): array
    {
        $definitions = $context->evaluate($this->views);

        if (! is_array($definitions) || ! array_is_list($definitions)) {
            throw new LogicException('Agent views must be a list of views.');
        }

        $views = [];

        foreach ($definitions as $view) {
            if (! $view instanceof View || isset($views[$view->getName()])) {
                throw new LogicException('Each agent view needs a unique name.');
            }

            $views[$view->getName()] = $view;
        }

        return $views;
    }

    public function authorizeUsing(?Closure $callback): static
    {
        $this->authorizeUsing = $callback;

        return $this;
    }

    public function audienceUsing(?Closure $callback): static
    {
        $this->audienceUsing = $callback;

        return $this;
    }

    public function tasks(bool | Closure $condition = true): static
    {
        $this->hasTasks = $condition;

        return $this;
    }

    public function hasTasks(Context $context): bool
    {
        return (bool) $context->evaluate($this->hasTasks);
    }

    /** @param list<string> | Closure $actions */
    public function taskActions(array | Closure $actions): static
    {
        $this->taskActions = $actions;

        return $this;
    }

    /** @return list<string> */
    public function getTaskActions(Context $context): array
    {
        $names = $context->evaluate($this->taskActions);

        if (! is_array($names) || ! array_is_list($names)) {
            throw new LogicException('Task actions must be a list of registered action names.');
        }

        return array_map(static fn (mixed $name): string => is_string($name) && filled($name) ? $name : throw new LogicException('A task action needs a nonblank name.'), $names);
    }

    public function taskAudienceUsing(?Closure $callback): static
    {
        $this->taskAudienceUsing = $callback;

        return $this;
    }

    /**
     * @return array<string, Authenticatable>
     *
     * @internal
     */
    public function getParticipants(Audience $audience, Page $page, ?Model $record, bool $task = false): array
    {
        $callback = $task ? $this->taskAudienceUsing : $this->audienceUsing;

        if (! $callback) {
            return [];
        }

        if (! $this->authorizeUsing) {
            throw new LogicException('Sharing answers requires a participant check with `authorizeUsing()`.');
        }

        $members = $audience->context->evaluate($callback);

        if (! is_iterable($members)) {
            throw new LogicException('The agent audience must be an iterable of users.');
        }

        $participants = [];
        $ancestors = [];

        // Access to a nested record requires access to each of its parents.
        for ($resource = $page instanceof ResourcePage ? $page->getResource() : null; ($registration = $resource?->resolveParentRegistration()) !== null; $resource = $registration->getParentResource()) {
            $ancestors[] = $resource->getParentRecord() ?? abort(404);
        }

        foreach ($members as $member) {
            if (! $member instanceof Authenticatable) {
                throw new LogicException('The agent audience must contain users.');
            }

            $identity = Audience::identity($member);
            $participant = $audience->participant($identity);

            if (! $participant || ($page instanceof ResourcePage && ModelAuthorization::inspectFor($participant, 'viewAny', $page->getResource()->getModel())->denied()) || ($record && ModelAuthorization::inspectFor($participant, 'view', $record)->denied())
                || array_any($ancestors, static fn (Model $ancestor): bool => ModelAuthorization::inspectFor($participant, 'viewAny', $ancestor::class)->denied() || ModelAuthorization::inspectFor($participant, 'view', $ancestor)->denied())) {
                return [];
            }

            $participants[hash('sha256', $identity)] = $participant;
        }

        ksort($participants);

        return $participants;
    }

    /**
     * @return array{agent: self, level: string}|null
     *
     * @internal
     */
    public static function forPage(Panel $panel, Page $page): ?array
    {
        $resource = $page instanceof ResourcePage ? $page->getResource() : null;

        foreach (['page' => $page, 'resource' => $resource, 'panel' => $panel] as $level => $owner) {
            $agent = $owner?->getAgent();

            if ($agent !== null) {
                return $agent ? ['agent' => $agent, 'level' => $level] : null;
            }
        }

        return null;
    }

    /** @internal */
    public function getAudience(Context $context): ?Audience
    {
        return Audience::resolve($context, false, $this->authorizeUsing ?? static fn (): bool => true);
    }
}
