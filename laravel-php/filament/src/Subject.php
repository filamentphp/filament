<?php

namespace Filament;

use Closure;
use Filament\Subject\DisplaySubject;
use Filament\Subject\SubjectScope;
use LogicException;
use stdClass;

/** @internal */
class Subject
{
    protected object $identity;

    /** @param class-string | object | array<array-key, mixed> | null $value */
    public function __construct(
        protected string | object | array | null $value,
        protected ?string $type = null,
        protected bool $allowsMissingSubject = false,
    ) {
        $this->identity = is_object($value) ? $value : new stdClass;
    }

    /** @param class-string | object | array<array-key, mixed> | null $value */
    public static function make(string | object | array | null $value): static
    {
        return app(static::class, ['value' => $value]);
    }

    /** @return class-string | null */
    public function getSubjectType(): ?string
    {
        return $this->value instanceof Closure || is_array($this->value) ? null : (is_object($this->value) ? $this->value::class : $this->value);
    }

    public function isDynamic(): bool
    {
        return $this->value instanceof Closure;
    }

    public function canSupplyInstance(): bool
    {
        return is_object($this->value) || is_array($this->value);
    }

    /**
     * @param  class-string  $subjectType
     *
     * @internal
     */
    public static function related(string $subjectType, Closure $resolve, object $identity): static
    {
        $subject = app(static::class, ['value' => $resolve, 'type' => $subjectType, 'allowsMissingSubject' => true]);
        $subject->identity = $identity;

        return $subject;
    }

    /** @internal */
    public function resolve(Context $context, string $address): Context
    {
        if ($this->value === null) {
            return $context->withSubjectScope(null);
        }

        $parent = $context->getSubjectScope();
        $cached = $context->subjects[$address] ?? null;
        $parentRevision = $parent->revision ?? 0;
        $parentResolution = $parent->resolution ?? 0;
        $passive = is_string($this->value);
        $same = $cached !== null && ($cached['identity'] === $this->identity
            || ($cached['passive'] && $passive && $cached['type'] === $this->value));
        $scope = null;

        if ($same && $cached['parent'] === $parent && $cached['container'] === $context->getContainer()
            && ($passive || $cached['parentRevision'] === $parentRevision)) {
            $scope = $cached['scope'];

            if ($passive || $scope->revision > 0 || ($cached['parentResolution'] === $parentResolution && $cached['state'] === $context->state->all())) {
                return $context->withSubjectScope($scope);
            }
        }

        // A View schema binds its native record for callbacks and projects only entry values.
        $display = $this->value instanceof DisplaySubject ? $this->value : null;
        $value = $display?->getRecord() ?? $context->evaluate($this->value);

        if (! is_string($value) && ! is_object($value) && ! is_array($value) && ! ($value === null && $this->allowsMissingSubject)) {
            throw new LogicException('A subject resolver must return a class, object or array, never a missing edit target.');
        }
        $subjectType = $this->type ?? (is_object($value) ? $value::class : (is_string($value) ? $value : null));

        if ($subjectType !== null && ! class_exists($subjectType) && ! interface_exists($subjectType)) {
            throw new LogicException('A subject requires a native class or object.');
        }
        $subject = is_string($value) ? null : $value;

        if ($this->type !== null && ! (($subject === null && $this->allowsMissingSubject) || $subject instanceof $this->type)) {
            throw new LogicException('A related subject must match the configured subject type.');
        }

        if ($scope === null || $scope->type !== $subjectType) {
            $scope = new SubjectScope($subjectType, instance: null, parent: $parent);
        }
        $scope->instance = $subject;
        $scope->display = $display;
        $scope->resolution++;

        $context->subjects[$address] = [
            'identity' => $this->identity, 'type' => $subjectType, 'passive' => $passive,
            'parent' => $parent, 'parentRevision' => $parentRevision, 'parentResolution' => $parentResolution,
            'container' => $context->getContainer(), 'state' => $context->state->all(), 'scope' => $scope,
        ];

        return $context->withSubjectScope($scope);
    }
}
