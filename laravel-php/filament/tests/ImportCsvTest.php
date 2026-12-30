<?php

namespace Filament\Tests\Imports;

use Filament\Actions\Files\Spreadsheet;
use Filament\Actions\Imports\Csv;
use Filament\Localization;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Assert;

it('detects the delimiter from the header without counting quoted separators or preamble rows', function (string $delimiter): void {
    $file = UploadedFile::fake()->createWithContent('orders.csv', "\u{FEFF}Notes,about,the,orders\r\n\r\n\"الاسم,;|\t\"{$delimiter}Code\r\n\"Café\"{$delimiter}001\r\n\r\nZero{$delimiter}0");
    $csv = new Csv($file->getPathname(), headerOffset: 1);

    expect($csv->headers())->toBe(["الاسم,;|\t", 'Code'])
        ->and(iterator_to_array($csv->rows()))->toBe([['Café', '001'], ['Zero', '0']]);
})->with([',', ';', '|', "\t"]);

it('round trips exported CSV with a custom delimiter, backslashes, quoted and multiline fields', function (): void {
    $headers = ['Name, type', 'Description'];
    $rows = [['A', 'quote\\" and :'], ['B', 'trailing:slash\\'], ['C', "one\r\n\r\ntwo"], ['D', '']];
    $path = Spreadsheet::write('csv', [$headers, ...$rows], ':');

    try {
        $csv = new Csv($path, ':');

        expect($csv->headers())->toBe($headers)
            ->and(iterator_to_array($csv->rows()))->toBe($rows);
    } finally {
        unlink($path);
    }
});

it('distinguishes empty lines from explicitly empty fields and zero in a single column', function (): void {
    $file = UploadedFile::fake()->createWithContent('orders.csv', "\u{FEFF}\"0\"\n\n0\n\"\"\n\n");
    $csv = new Csv($file->getPathname());

    expect($csv->headers())->toBe(['0'])
        ->and(iterator_to_array($csv->rows()))->toBe([['0'], ['']]);
});

it('only validates as far as the requested record', function (): void {
    $file = UploadedFile::fake()->createWithContent('orders.csv', "Name,Code\nFirst,0\nInvalid,\xFF\n");
    $csv = new Csv($file->getPathname());
    $rows = $csv->rows();

    expect($csv->headers())->toBe(['Name', 'Code'])
        ->and($rows->current())->toBe(['First', '0'])
        ->and(static fn () => $rows->next())->toThrow(ValidationException::class);
});

it('rejects missing or ambiguous headers before mapping columns', function (string $contents): void {
    $file = UploadedFile::fake()->createWithContent('orders.csv', $contents);
    $csv = new Csv($file->getPathname(), ',', 1);

    expect(static fn (): array => $csv->headers())->toThrow(ValidationException::class);
})->with(["Notes\n", "Notes\nName, Name\n", "Notes\nName,\"\"\n"]);

it('rejects invalid CSV without including file contents in the validation error', function (string $contents, ?string $delimiter = null, int $offset = 0): void {
    $file = UploadedFile::fake()->createWithContent('orders.csv', $contents);
    $csv = new Csv($file->getPathname(), $delimiter, $offset);

    try {
        iterator_to_array($csv->rows());
        Assert::fail('Expected an invalid CSV file.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toBe(['file' => [Localization::get('filament-actions::import.validation.file')]]);
    }
})->with([
    'empty file' => [''],
    'header only' => ["Name,Code\n\n"],
    'missing header' => ["Notes\n", null, 1],
    'negative offset' => ["Name\nA\n", null, -1],
    'invalid delimiter' => ["Name\nA\n", '::'],
    'invalid UTF-8 preamble' => ["\xff\nName\nA\n", null, 1],
    'invalid UTF-8 header' => ["N\xffame\nA\n"],
    'duplicate header' => ["Secret,Secret\nA,B\n"],
    'empty header' => ["Name,\nA,B\n"],
    'whitespace header' => ["Name,  \nA,B\n"],
    'too few fields' => ["Name,Code\nA\n"],
    'too many fields' => ["Name,Code\nA,B,C\n"],
    'invalid header quote' => ["\"Name\"x,Code\nA,B\n"],
    'unclosed quote' => ["Name,Code\nA,\"secret\n"],
    'quotes inside an unquoted cell' => ["Name,Code\nA,se\"cre\"t\n"],
    'text after a closing quote' => ["Name,Code\nA,\"secret\"suffix\n"],
]);
