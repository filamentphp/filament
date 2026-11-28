<?php

use Filament\Support\Services\FilesystemPathResolver;
use Filament\Tests\TestCase;

uses(TestCase::class);

it('resolves file names within the configured directory', function (string $directory, string $fileName, string $expectedPath): void {
    expect(app(FilesystemPathResolver::class)->resolveWithinDirectory($directory, $fileName))->toBe($expectedPath);
})->with([
    'ordinary name' => ['photos/2', 'report.txt', 'photos/2/report.txt'],
    'nested path' => ['photos/2', 'nested/report.txt', 'photos/2/nested/report.txt'],
    'backslashes' => ['photos/2', 'nested\\report.txt', 'photos/2/nested/report.txt'],
    'parent segment' => ['photos/2', 'nested/../report.txt', 'photos/2/report.txt'],
    'mixed separators' => ['photos/2', 'nested\\drafts/..\\report.txt', 'photos/2/nested/report.txt'],
    'current and empty segments' => ['photos/2', './nested//report.txt', 'photos/2/nested/report.txt'],
    'normalized directory' => ['photos\\drafts/../2/', 'report.txt', 'photos/2/report.txt'],
    'normalized descendant' => ['photos/2', '../2/report.txt', 'photos/2/report.txt'],
    'disk root' => ['', 'report.txt', 'report.txt'],
    'nested path at disk root' => ['', 'nested\\drafts/../report.txt', 'nested/report.txt'],
    'normalized disk root' => ['.', 'report.txt', 'report.txt'],
    'unicode and spaces' => ['photos/2', 'invoices/été 2026.pdf', 'photos/2/invoices/été 2026.pdf'],
    'zero' => ['photos/2', '0', 'photos/2/0'],
]);

it('rejects file names that do not resolve to a descendant file', function (string $directory, string $fileName): void {
    expect(fn () => app(FilesystemPathResolver::class)->resolveWithinDirectory($directory, $fileName))
        ->toThrow(InvalidArgumentException::class, 'The file name must be a relative path to a file within the configured directory.');
})->with(['configured directory' => 'photos/2', 'disk root' => ''])->with([
    'neighboring directory' => '../1/report.txt',
    'backslash traversal' => '..\\1\\report.txt',
    'nested traversal' => 'nested/../../1/report.txt',
    'shared directory prefix' => '../20/report.txt',
    'above disk root' => '../../../report.txt',
    'absolute Unix path' => '/report.txt',
    'absolute backslash path' => '\\report.txt',
    'Windows drive' => 'C:\\report.txt',
    'drive-relative path' => 'c:report.txt',
    'UNC path' => '\\\\server\\share\\report.txt',
    'empty name' => '',
    'current directory' => '.',
    'parent directory' => '..',
    'normalized directory' => 'nested/..',
    'null byte' => "report\0.txt",
    'newline' => "nested/report\n.txt",
]);

it('reports invalid directories with the same path validation exception', function (string $directory): void {
    expect(fn () => app(FilesystemPathResolver::class)->resolveWithinDirectory($directory, 'report.txt'))
        ->toThrow(InvalidArgumentException::class, 'The file name must be a relative path to a file within the configured directory.');
})->with(["uploads/\0", '../uploads']);
