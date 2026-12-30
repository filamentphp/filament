<?php

namespace Filament\Resources;

use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;

/**
 * @extends CursorPaginator<int, Record>
 *
 * @internal
 */
class SourceCursorPaginator extends CursorPaginator
{
    /**
     * @param  list<Record>  $records
     * @param  array{perPage: int, previousCursor: ?string, nextCursor: ?string}  $pagination
     */
    public function __construct(
        array $records,
        private array $pagination,
    ) {
        parent::__construct($records, $pagination['perPage']);
    }

    public function previousCursor(): ?Cursor
    {
        return Cursor::fromEncoded($this->pagination['previousCursor']);
    }

    public function nextCursor(): ?Cursor
    {
        return Cursor::fromEncoded($this->pagination['nextCursor']);
    }

    public function hasMorePages(): bool
    {
        return $this->pagination['nextCursor'] !== null;
    }
}
