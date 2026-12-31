<?php

namespace Filament\Resources;

use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use LogicException;

/**
 * @extends CursorPaginator<int, Record>
 *
 * @internal
 */
class RecordCursorPaginator extends CursorPaginator
{
    /**
     * @param  list<Record>  $items
     * @param  array<int | string, array{key: mixed, link?: string, value: mixed, keyIsBlob: bool, sortIsBlob: bool}>  $positions
     */
    public function __construct(
        array $items,
        private readonly ListSelection $selection,
        ?Cursor $cursor,
        private readonly array $positions,
    ) {
        parent::__construct($items, $selection->perPage, $cursor);
    }

    /** @param Record | \ArrayAccess<*, *> | \stdClass $item */
    public function getCursorForItem(mixed $item, $isNext = true): Cursor
    {
        if (! $item instanceof Record) {
            throw new LogicException('Only resource records have a list cursor.');
        }

        // Laravel encodes cursors as JSON, but a database key or sort value may be binary.
        $parameters = array_map(static fn (mixed $value): mixed => is_string($value) ? base64_encode($value) : $value, $this->positions[$item->key]);

        return $this->selection->protectCursor(new Cursor($parameters, $isNext));
    }
}
