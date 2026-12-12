<?php

declare(strict_types=1);

namespace Filament\Schemas\Commands\FileGenerators;

use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Concerns\HasJsRenderer;
use Filament\Support\Commands\FileGenerators\ClassGenerator;
use Illuminate\Support\Facades\Vite;
use Nette\PhpGenerator\ClassType;
use Nette\PhpGenerator\Method;
use Nette\PhpGenerator\Property;

class ComponentClassGenerator extends ClassGenerator
{
    final public function __construct(
        protected string $fqn,
        protected string $view,
        protected ?string $renderer = null,
    ) {}

    public function getNamespace(): string
    {
        return $this->extractNamespace($this->getFqn());
    }

    /**
     * @return array<string>
     */
    public function getImports(): array
    {
        return array_filter([
            $this->getExtends(),
            ...($this->renderer ? [HasJsRenderer::class, Vite::class] : []),
        ], fn (string $import): bool => strcasecmp(class_basename($import), $this->getBasename()) !== 0);
    }

    public function getBasename(): string
    {
        return class_basename($this->getFqn());
    }

    public function getExtends(): string
    {
        return Component::class;
    }

    protected function addPropertiesToClass(ClassType $class): void
    {
        if ($this->renderer) {
            return;
        }

        $this->addViewPropertyToClass($class);
    }

    protected function addTraitsToClass(ClassType $class): void
    {
        if ($this->renderer) {
            $class->addTrait(HasJsRenderer::class);
        }
    }

    protected function addMethodsToClass(ClassType $class): void
    {
        $this->addMakeMethodToClass($class);

        if ($this->renderer) {
            $class->addMethod('getRenderer')
                ->setPublic()
                ->setReturnType('string')
                ->setBody('return ' . $this->simplifyFqn(Vite::class) . '::asset(?);', [$this->renderer]);
        }
    }

    protected function addViewPropertyToClass(ClassType $class): void
    {
        $property = $class->addProperty('view', $this->getView())
            ->setProtected()
            ->setType('string');
        $this->configureViewProperty($property);
    }

    protected function configureViewProperty(Property $property): void {}

    protected function addMakeMethodToClass(ClassType $class): void
    {
        $method = $class->addMethod('make')
            ->setPublic()
            ->setStatic()
            ->setReturnType('static')
            ->setBody(<<<'PHP'
                $static = app(static::class);
                $static->configure();

                return $static;
                PHP);

        $this->configureMakeMethod($method);
    }

    protected function configureMakeMethod(Method $method): void {}

    public function getFqn(): string
    {
        return $this->fqn;
    }

    public function getView(): string
    {
        return $this->view;
    }
}
