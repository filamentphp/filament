<?php

namespace Filament;

use Closure;
use Filament\Binding\BindingScope;
use LogicException;
use stdClass;

class Binding
{
    protected ?Closure $recordUsing = null;

    protected bool $allowsMissingRecord = false;

    protected object $identity;

    /** @param class-string $model */
    public function __construct(protected string $model)
    {
        $this->identity = new stdClass;
    }

    /** @param class-string $model */
    public static function model(string $model): static
    {
        return app(static::class, ['model' => $model]);
    }

    public function recordUsing(Closure $callback): static
    {
        $this->recordUsing = $callback;
        $this->identity = new stdClass;

        return $this;
    }

    /**
     * @param  class-string  $model
     *
     * @internal
     */
    public static function related(string $model, Closure $resolve, object $identity): static
    {
        $binding = static::model($model)->recordUsing($resolve);
        $binding->allowsMissingRecord = true;
        $binding->identity = $identity;

        return $binding;
    }

    /** @internal */
    public function resolve(Context $context, string $address): Context
    {
        $parent = $context->getBindingScope();
        $cached = $context->bindings[$address] ?? null;
        $parentRevision = $parent->revision ?? 0;
        $parentResolution = $parent->resolution ?? 0;
        $same = $cached !== null && $cached['model'] === $this->model
            && ($cached['identity'] === $this->identity || ($cached['passive'] && $this->recordUsing === null));
        $scope = null;

        if ($same && ($this->recordUsing === null || ($cached['parent'] === $parent && $cached['parentRevision'] === $parentRevision && $cached['container'] === $context->getContainer()))) {
            $scope = $cached['scope'];
            if ($this->recordUsing === null || $scope->revision > 0 || ($cached['parentResolution'] === $parentResolution && $cached['state'] === $context->state->all())) {
                return $context->withBindingScope($scope);
            }
        }

        $scope ??= new BindingScope($this->model, null, $parent);
        if ($this->recordUsing !== null) {
            $record = $context->evaluate($this->recordUsing);
            if (! (($record === null && $this->allowsMissingRecord) || (is_object($record) && $record instanceof $this->model))) {
                throw new LogicException('An existing-record resolver must return a record of the bound model.');
            }
            $scope->record = $record;
            $scope->resolution++;
        }

        $context->bindings[$address] = [
            'identity' => $this->identity, 'model' => $this->model, 'passive' => $this->recordUsing === null,
            'parent' => $parent, 'parentRevision' => $parentRevision, 'parentResolution' => $parentResolution,
            'container' => $context->getContainer(), 'state' => $context->state->all(), 'scope' => $scope,
        ];

        return $context->withBindingScope($scope);
    }
}
