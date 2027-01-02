<?php

namespace Filament\Resources\Concerns;

use Closure;
use Filament\Auth\ModelAuthorization;
use Filament\Context;
use Filament\Panel;
use Filament\Resources\Resource;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use LogicException;

trait InteractsWithRelationshipTable
{
    protected string $relationship;

    /** @var \Filament\Resources\Resource | class-string<\Filament\Resources\Resource> | null */
    protected Resource | string | null $relatedResource = null;

    /** @var Table | Closure(mixed ...): Table | null */
    protected Table | Closure | null $table = null;

    abstract public function getOwnerRecord(): Model;

    public function relationship(string $name): static
    {
        $this->relationship = $name;

        return $this;
    }

    public function getRelationshipName(): string
    {
        return $this->relationship;
    }

    /** @return Relation<covariant Model, covariant Model, mixed> */
    public function getRelationship(): Relation
    {
        $relationship = $this->getOwnerRecord()->{$this->getRelationshipName()}();

        if (! $relationship instanceof Relation) {
            throw new LogicException('A relation manager needs an Eloquent relationship on its owner record.');
        }

        return $relationship;
    }

    /** @param \Filament\Resources\Resource | class-string<\Filament\Resources\Resource> | null $resource */
    public function relatedResource(Resource | string | null $resource): static
    {
        $this->relatedResource = $resource;

        return $this;
    }

    public function getRelatedResource(): ?Resource
    {
        $resource = $this->relatedResource;

        if ($resource === null) {
            return null;
        }

        $definition = is_string($resource) ? app($resource) : $resource;
        $registered = Panel::fromRequest(request())->getResource($definition->getSlug());

        if ($registered::class !== $definition::class || $registered->getModel() !== $this->getRelationship()->getRelated()::class) {
            throw new LogicException('The related resource must match the registered resource and relationship model.');
        }

        return $registered;
    }

    protected function getRelationshipAuthorizationResponse(): Response
    {
        return $this->getRelatedResource()?->getViewAnyAuthorizationResponse()
            ?? ModelAuthorization::inspect('viewAny', $this->getRelationship()->getRelated()::class, callback: null);
    }

    public function getRelationshipTitle(): string
    {
        return $this->getRelatedResource()?->getTitleCasePluralModelLabel() ?? Str::headline($this->getRelationshipName());
    }

    public function table(Table | Closure | null $table): static
    {
        $this->table = $table;

        return $this;
    }

    public function configureTable(Table $table): Table
    {
        return $table;
    }

    public function getTable(): Table
    {
        $resource = $this->getRelatedResource();
        $table = $this->table instanceof Table ? clone $this->table : ($resource?->getTable() ?? Table::make());

        if ($this->table instanceof Closure) {
            $table = app(Context::class)->evaluate($this->table, $table, ['table' => $table, 'ownerRecord' => $this->getOwnerRecord()]);
        }

        return $this->configureTable($table);
    }

    private function getRelationshipTable(string $heading, bool $readOnly): Table
    {
        return (clone $this->getTable())->forRelationship($this->getOwnerRecord(), $this->getRelationship(), $this->getRelatedResource(), $heading, $readOnly);
    }
}
