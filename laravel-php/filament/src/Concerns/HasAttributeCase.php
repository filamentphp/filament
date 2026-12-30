<?php

namespace Filament\Concerns;

use Filament\Context;
use Filament\Contracts\HasAttribute;
use Filament\Resources\Record;
use Filament\Subject\DisplaySubject;
use Filament\Tables\Columns\Column;
use Illuminate\Auth\Access\Response;

trait HasAttributeCase
{
    protected ?HasAttribute $attributeCase = null;

    /** The case passed to `fromAttribute()`, or `null` for a component built with `make()`. */
    public function getAttributeCase(): ?HasAttribute
    {
        return $this->attributeCase;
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
        return $this->attributeCase?->getAttribute()->getViewAuthorizationResponse($record)->allowed() ?? true;
    }

    /** @internal */
    public function getAttributeViewResponse(Context $context): Response
    {
        return $this->attributeCase?->getAttribute()->getViewAuthorizationResponse($this->getAttributeRecord($context)) ?? Response::allow();
    }

    /** @internal */
    public function getAttributeUpdateResponse(Context $context): Response
    {
        return $this->attributeCase?->getAttribute()->getUpdateAuthorizationResponse($this->getAttributeRecord($context)) ?? Response::allow();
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
