<?php

use Filament\Actions\Exports\Enums\ExportFormat;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

uses(TestCase::class);

// Concrete test subclass to test abstract Exporter
class TestPostExporter extends Exporter
{
    /**
     * @return array<ExportColumn>
     */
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

class TestPostWithHiddenColumnExporter extends Exporter
{
    /**
     * @return array<ExportColumn>
     */
    public static function getColumns(): array
    {
        return [
            ExportColumn::make('title'),
            ExportColumn::make('content')->hidden(),
            ExportColumn::make('status'),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        return 'Export completed';
    }
}

describe('`makeXlsxRow()`', function (): void {
    $writeXlsxRow = static function (?Style $style, ?Options $options = null): array {
        $exporter = new TestPostExporter(Mockery::mock(Export::class), [], []);
        $path = tempnam(sys_get_temp_dir(), 'xlsx');

        try {
            $writer = app(Writer::class, ['options' => $options]);
            $writer->openToFile($path);
            $writer->addRow($exporter->makeXlsxRow(['title' => 'Title', 'content' => 'Content'], $style));
            $writer->close();

            $archive = new ZipArchive;
            $archive->open($path);
            $sheet = $archive->getFromName('xl/worksheets/sheet1.xml');
            $styles = $archive->getFromName('xl/styles.xml');
            $archive->close();
        } finally {
            unlink($path);
        }

        return [$sheet, $styles];
    };

    it('writes cells without a style by default', function () use ($writeXlsxRow): void {
        [$sheet, $styles] = $writeXlsxRow(null);

        expect($sheet)->toContain('Title')->toContain('Content')
            ->and($styles)->not->toContain('<b/>');
    });

    it('applies the style to every cell', function () use ($writeXlsxRow): void {
        $style = method_exists(Style::class, 'setFontBold')
            ? (new Style)->setFontBold()
            : new Style(fontBold: true);

        [$sheet, $styles] = $writeXlsxRow($style);

        expect($sheet)->toContain('Title')->toContain('Content')
            ->toMatch('/<c r="A1"[^>]* s="1"/')
            ->toMatch('/<c r="B1"[^>]* s="1"/')
            ->and($styles)->toContain('<b/>');
    });

    it('supports writer options with a custom temp folder', function () use ($writeXlsxRow): void {
        $tempFolder = sys_get_temp_dir() . '/filament-xlsx-' . uniqid();
        File::ensureDirectoryExists($tempFolder);

        try {
            if (method_exists(Options::class, 'setTempFolder')) {
                $options = new Options;
                $options->setTempFolder($tempFolder);
            } else {
                $options = new Options(tempFolder: $tempFolder);
            }

            [$sheet, $styles] = $writeXlsxRow(null, $options);
        } finally {
            File::deleteDirectory($tempFolder);
        }

        expect($sheet)->toContain('Title')->toContain('Content')
            ->and($styles)->not->toContain('<b/>');
    });
});

describe('`getModel()` logic', function (): void {
    it('auto-generates model class from exporter class name', function (): void {
        // TestPostExporter → removes "Exporter" → "TestPost" → App\Models\TestPost
        $model = TestPostExporter::getModel();

        expect($model)->toBeString();
        expect($model)->toContain('Models');
        expect($model)->toContain('TestPost');
    });
});

describe('`getFileDisk()` logic', function (): void {
    it('returns `local` when default disk is `public` and `local` disk exists', function (): void {
        Config::set('filament.default_filesystem_disk', 'public');

        $export = Mockery::mock(Export::class);
        $exporter = new TestPostExporter($export, [], []);

        expect($exporter->getFileDisk())->toBe('local');
    });

    it('returns config default when not `public`', function (): void {
        Config::set('filament.default_filesystem_disk', 's3');

        $export = Mockery::mock(Export::class);
        $exporter = new TestPostExporter($export, [], []);

        expect($exporter->getFileDisk())->toBe('s3');
    });
});

describe('`getCsvDelimiter()`', function (): void {
    it('returns `,` by default', function (): void {
        expect(TestPostExporter::getCsvDelimiter())->toBe(',');
    });
});

describe('`getFormats()`', function (): void {
    it('returns CSV and XLSX by default', function (): void {
        $export = Mockery::mock(Export::class);
        $exporter = new TestPostExporter($export, [], []);

        $formats = $exporter->getFormats();

        expect($formats)->toHaveCount(2);
        expect($formats[0])->toBe(ExportFormat::Csv);
        expect($formats[1])->toBe(ExportFormat::Xlsx);
    });
});

describe('`getOptionsFormComponents()`', function (): void {
    it('returns empty array by default', function (): void {
        expect(TestPostExporter::getOptionsFormComponents())->toBe([]);
    });
});

it('evaluates header conditions with a null record and value conditions with the current record', function (bool $shouldProtectHeader): void {
    $post = Post::factory()->make(['title' => '=2+3', 'is_published' => ! $shouldProtectHeader]);
    $exporter = new TestPostExporter(app(Export::class), ['title' => '=Title'], []);
    $column = $exporter->getCachedColumns()['title']->preventFormulaInjection(
        static function (?Model $record) use ($post, $shouldProtectHeader): bool {
            if (! $record instanceof Model) {
                return $shouldProtectHeader;
            }

            expect($record)->toBe($post);

            return $record->is_published;
        },
    );

    expect($column->formatLabel('=Title'))->toBe($shouldProtectHeader ? "'=Title" : '=Title')
        ->and($exporter($post))->toBe([$shouldProtectHeader ? '=2+3' : "'=2+3"]);
})->with([true, false]);

describe('`getOptions()`', function (): void {
    it('returns the options passed to constructor', function (): void {
        $export = Mockery::mock(Export::class);
        $exporter = new TestPostExporter($export, [], ['key' => 'value']);

        expect($exporter->getOptions())->toBe(['key' => 'value']);
    });
});

describe('job configuration', function (): void {
    it('returns backoff array from `getJobBackoff()`', function (): void {
        $export = Mockery::mock(Export::class);
        $exporter = new TestPostExporter($export, [], []);

        expect($exporter->getJobBackoff())->toBe([60, 120, 300, 600]);
    });

    it('returns `null` from `getJobQueue()` by default', function (): void {
        $export = Mockery::mock(Export::class);
        $exporter = new TestPostExporter($export, [], []);

        expect($exporter->getJobQueue())->toBeNull();
    });

    it('returns `null` from `getJobConnection()` by default', function (): void {
        $export = Mockery::mock(Export::class);
        $exporter = new TestPostExporter($export, [], []);

        expect($exporter->getJobConnection())->toBeNull();
    });

    it('returns `null` from `getJobBatchName()` by default', function (): void {
        $export = Mockery::mock(Export::class);
        $exporter = new TestPostExporter($export, [], []);

        expect($exporter->getJobBatchName())->toBeNull();
    });
});

describe('`getVisibleColumns()`', function (): void {
    it('returns all columns when none are hidden', function (): void {
        $columns = TestPostExporter::getVisibleColumns();

        expect($columns)->toHaveCount(2);
    });

    it('excludes columns marked with `hidden()`', function (): void {
        $columns = TestPostWithHiddenColumnExporter::getVisibleColumns();

        expect($columns)->toHaveCount(2);
        expect(array_values($columns)[0]->getName())->toBe('title');
        expect(array_values($columns)[1]->getName())->toBe('status');
    });
});
