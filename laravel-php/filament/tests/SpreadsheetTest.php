<?php

use Filament\Actions\Exports\Enums\ExportFormat;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Files\Spreadsheet;
use Filament\Context;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

it('protects final CSV headers and cells without corrupting signed numbers or quoted fields', function (): void {
    $column = ExportColumn::make('price')->prefix('=')->suffix('+1');
    $value = $column->getFormattedState(new Context(Request::create('/')), new class extends Model {}, 5);
    $rows = static function () use ($value): Generator {
        yield ["\u{FEFF}=Header", '=Renamed', 'Same', 'Same', 'Empty'];
        yield [$value, '+42', '-3.14', '-1.5e+3', null];
        yield ['+44 123', '-2+3', '@name', "\t5", "\r5"];
        yield ["\n5", '  =5', "\u{FEFF}\u{FEFF}=5", "\xFF\xFE=5", "\x00\x00\xFE\xFF=5"];
        yield ['a;b', 'a"b', 'ends\\', "two\nlines", 'Café'];
    };
    $path = Spreadsheet::write(ExportFormat::Csv->value, $rows(), ';');
    $stream = fopen($path, 'rb');

    try {
        expect(fread($stream, 3))->toBe("\u{FEFF}")
            ->and(fgetcsv($stream, separator: ';', escape: ''))->toBe(["'\u{FEFF}=Header", "'=Renamed", 'Same', 'Same', 'Empty'])
            ->and(fgetcsv($stream, separator: ';', escape: ''))->toBe(["'=5+1", '+42', '-3.14', '-1.5e+3', ''])
            ->and(fgetcsv($stream, separator: ';', escape: ''))->toBe(["'+44 123", "'-2+3", "'@name", "'\t5", "'\r5"])
            ->and(fgetcsv($stream, separator: ';', escape: ''))->toBe(["'\n5", "'  =5", "'\u{FEFF}\u{FEFF}=5", "'\xFF\xFE=5", "'\x00\x00\xFE\xFF=5"])
            ->and(fgetcsv($stream, separator: ';', escape: ''))->toBe(['a;b', 'a"b', 'ends\\', "two\nlines", 'Café'])
            ->and(fgetcsv($stream, separator: ';', escape: ''))->toBeFalse();
    } finally {
        fclose($stream);
        unlink($path);
    }
});

it('writes XLSX headers and cells as literal strings without formula nodes or added apostrophes', function (): void {
    $rows = [['=Title', '@Header', 'Number'], ['=1+1', "\u{FEFF}=2", '+42'], ['-2+3', '00100', '-3.14']];
    $path = Spreadsheet::write(ExportFormat::Xlsx->value, $rows);
    $archive = new ZipArchive;

    try {
        expect($archive->open($path))->toBeTrue();
        $document = new DOMDocument;
        $document->loadXML($archive->getFromName('xl/worksheets/sheet1.xml'));
        $cells = iterator_to_array($document->getElementsByTagName('c'));

        expect($document->getElementsByTagName('f'))->toHaveCount(0)
            ->and(array_map(static fn (DOMElement $cell): string => $cell->getAttribute('t'), $cells))->toBe(array_fill(0, 9, 'inlineStr'))
            ->and(array_map(static fn (DOMElement $cell): string => $cell->textContent, $cells))->toBe(array_merge(...$rows));
    } finally {
        $archive->close();
        unlink($path);
    }
});

it('rejects invalid spreadsheet formats and CSV delimiters before consuming rows', function (): void {
    $rows = static function (): Generator {
        throw new LogicException('Rows were consumed.');
        yield [];
    };

    expect(static fn (): string => Spreadsheet::write('pdf', $rows()))->toThrow(InvalidArgumentException::class)
        ->and(static fn (): string => Spreadsheet::write('csv', $rows(), '||'))->toThrow(InvalidArgumentException::class)
        ->and(static fn (): string => Spreadsheet::write('csv', $rows(), '"'))->toThrow(InvalidArgumentException::class);
});

it('propagates an interrupted row stream rather than publishing partial files', function (ExportFormat $format): void {
    $rows = static function (): Generator {
        yield ['Name'];
        yield ['First'];

        throw new RuntimeException('Interrupted');
    };

    expect(static fn (): string => Spreadsheet::write($format->value, $rows()))->toThrow(RuntimeException::class, 'Interrupted');
})->with(ExportFormat::cases());
