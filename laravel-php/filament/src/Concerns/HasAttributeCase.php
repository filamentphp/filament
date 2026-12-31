<?php

namespace Filament\Concerns;

use Filament\Attribute;
use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Resources\Record;
use Filament\Subject\DisplaySubject;
use Filament\Tables\Columns\Column;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use LogicException;

trait HasAttributeCase
{
    protected ?HasAttribute $attributeCase = null;

    protected bool $isPivotAttribute = false;

    /** The case passed to `fromAttribute()`, or `null` for a component built with `make()`. */
    public function getAttributeCase(): ?HasAttribute
    {
        return $this->attributeCase;
    }

    /** @internal Whether `fromPivotAttribute()` built the component, so its value belongs to the parent's link. */
    public function isPivotAttribute(): bool
    {
        return $this->isPivotAttribute;
    }

    /**
     * Whether the caller may view the attribute for `$record`, or without a record.
     *
     * @internal
     *
     * @param  object | array<array-key, mixed> | null  $record
     */
    public function canViewAttribute(object | array | null $record = null): bool
    {
        // The related record alone never grants access to its link's values.
        if ($this->isPivotAttribute) {
            return false;
        }

        return $this->attributeCase?->getAttribute()->getViewAuthorizationResponse($record)->allowed() ?? true;
    }

    /** @internal */
    public function getAttributeViewResponse(Context $context): Response
    {
        // A pivot value belongs to the parent's link. Without a parent, it stays hidden.
        if ($this->isPivotAttribute) {
            $owner = $this->getPivotOwner($context);

            return $owner === null ? Response::deny() : $owner[0]->getViewAuthorizationResponse($owner[1]);
        }

        return $this->attributeCase?->getAttribute()->getViewAuthorizationResponse($this->getAttributeRecord($context)) ?? Response::allow();
    }

    /** @internal */
    public function getAttributeUpdateResponse(Context $context): Response
    {
        if ($this->isPivotAttribute) {
            $owner = $this->getPivotOwner($context);

            return $owner === null ? Response::deny() : $owner[0]->getUpdateAuthorizationResponse($owner[1]);
        }

        return $this->attributeCase?->getAttribute()->getUpdateAuthorizationResponse($this->getAttributeRecord($context)) ?? Response::allow();
    }

    /** @return array{Attribute, Model} | null */
    private function getPivotOwner(Context $context): ?array
    {
        $attribute = $this->attributeCase?->getAttribute() ?? throw new LogicException('A pivot attribute component needs its attribute.');

        // A field never grants a write by itself, so the related record action must allow its attribute.
        if (! in_array($attribute->getName(), $context->pivotAttributes, true)) {
            throw new LogicException("Allow pivot attribute [pivot.{$attribute->getName()}] on the action using `allowPivotAttributes()`.");
        }

        $owner = $context->getParentSubject();

        return $owner instanceof Model ? [$attribute, $owner] : null;
    }

    /** @return object | array<array-key, mixed> | null */
    private function getAttributeRecord(Context $context): object | array | null
    {
        $subject = $context->getSubject();

        if ($subject instanceof DisplaySubject) {
            $subject = $subject->getRecord();
        }

        // A standalone table's `records()` callback supplies a `Record`, not a data source row.
        if ($this instanceof Column && $context->getSubjectScope()?->resource === null) {
            return $subject;
        }

        return $subject instanceof Record ? $subject->attributes : $subject;
    }
}
