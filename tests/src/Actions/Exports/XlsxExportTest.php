<?php

use Filament\Actions\Exports\Downloaders\XlsxDownloader;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Jobs\CreateXlsxFile;
use Filament\Actions\Exports\Models\Export;
use Filament\Tests\TestCase;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Style\Style;

uses(TestCase::class);

class XlsxTestExporter extends Exporter
{
    public static function getColumns(): array
    {
        return [
            ExportColumn::make('title'),
            ExportColumn::make('content'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        return 'Export completed';
    }
}

class StyledXlsxTestExporter extends XlsxTestExporter
{
    public function getXlsxHeaderCellStyle(): ?Style
    {
        // OpenSpout v5 styles are immutable and configured using constructor arguments.
        return method_exists(Style::class, 'setFontBold')
            ? (new Style)->setFontBold()
            : new Style(fontBold: true);
    }
}

function createXlsxTestExport(string $exporter): Export
{
    Storage::fake('local');

    $export = new Export;
    $export->id = 1;
    $export->exporter = $exporter;
    $export->file_disk = 'local';
    $export->file_name = 'posts';

    $export->getFileDisk()->put($export->getFileDirectory() . '/headers.csv', "Title,Content\n");
    $export->getFileDisk()->put($export->getFileDirectory() . '/0000000000000001.csv', "First,Lorem\n");

    return $export;
}

/**
 * @return array{sheet: string, styles: string}
 */
function readXlsxTestFile(string $path): array
{
    $archive = new ZipArchive;
    $archive->open($path);

    try {
        return [
            'sheet' => $archive->getFromName('xl/worksheets/sheet1.xml'),
            'styles' => $archive->getFromName('xl/styles.xml'),
        ];
    } finally {
        $archive->close();
    }
}

it('creates an XLSX file without styles by default', function () {
    $export = createXlsxTestExport(XlsxTestExporter::class);

    (new CreateXlsxFile($export, ['title' => 'Title', 'content' => 'Content']))->handle();

    $file = readXlsxTestFile($export->getFileDisk()->path($export->getFileDirectory() . '/posts.xlsx'));

    expect($file['sheet'])
        ->toContain('Title')
        ->toContain('Content')
        ->toContain('First')
        ->toContain('Lorem')
        ->and($file['styles'])->not->toContain('<b/>');
});

it('applies the header style to every header cell in an XLSX file', function () {
    $export = createXlsxTestExport(StyledXlsxTestExporter::class);

    (new CreateXlsxFile($export, ['title' => 'Title', 'content' => 'Content']))->handle();

    $file = readXlsxTestFile($export->getFileDisk()->path($export->getFileDirectory() . '/posts.xlsx'));

    expect($file['sheet'])
        ->toMatch('/<c r="A1"[^>]* s="1"/')
        ->toMatch('/<c r="B1"[^>]* s="1"/')
        ->not->toMatch('/<c r="A2"[^>]* s="1"/')
        ->and($file['styles'])->toContain('<b/>');
});

it('streams an XLSX file that has not been created yet', function () {
    $export = createXlsxTestExport(XlsxTestExporter::class);

    ob_start();
    app(XlsxDownloader::class)($export)->sendContent();
    $content = ob_get_clean();

    $path = tempnam(sys_get_temp_dir(), 'xlsx');
    file_put_contents($path, $content);

    try {
        expect(readXlsxTestFile($path)['sheet'])
            ->toContain('Title')
            ->toContain('Lorem');
    } finally {
        unlink($path);
    }
});
