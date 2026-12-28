<?php

namespace Filament\Actions\Files;

use Closure;
use Filament\Context;
use Filament\Localization;
use Generator;
use Illuminate\Validation\ValidationException;
use LogicException;

/** @internal */
trait HandlesFileRows
{
    protected int | Closure $chunkSize = 100;

    protected int | Closure | null $maxRows = null;

    public function chunkSize(int | Closure $size): static
    {
        $this->chunkSize = $size;

        return $this;
    }

    public function maxRows(int | Closure | null $rows): static
    {
        $this->maxRows = $rows;

        return $this;
    }

    public function getChunkSize(Context $context): int
    {
        $size = $this->evaluate($this->chunkSize, $context);

        return is_int($size) && $size > 0 ? $size : throw new LogicException('The chunk size must be a positive integer.');
    }

    public function getMaxRows(Context $context): ?int
    {
        $rows = $this->evaluate($this->maxRows, $context);

        return $rows === null || (is_int($rows) && $rows > 0) ? $rows : throw new LogicException('The row limit must be a positive integer.');
    }

    protected function checkRowLimit(int $rows, ?int $maximum, string $field): void
    {
        if ($maximum !== null && $rows > $maximum) {
            throw ValidationException::withMessages([$field => Localization::get('filament-actions::files.validation.max_rows', ['count' => $maximum])]);
        }
    }

    /**
     * @param  list<string>  $headings
     * @param  iterable<list<string|null>>  $rows
     * @return Generator<int, list<string|null>>
     */
    protected function checkedRows(array $headings, iterable $rows, ?int $maximum, string $field, int &$count): Generator
    {
        $count = 0;
        yield $headings;

        foreach ($rows as $row) {
            $this->checkRowLimit(++$count, $maximum, $field);
            yield $row;
        }
    }
}
