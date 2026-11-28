<?php

namespace Filament\Support\Services;

use InvalidArgumentException;
use League\Flysystem\CorruptedPathDetected;
use League\Flysystem\PathTraversalDetected;
use League\Flysystem\WhitespacePathNormalizer;

class FilesystemPathResolver
{
    public function resolveWithinDirectory(string $directory, string $fileName): string
    {
        $fileName = str_replace('\\', '/', $fileName);
        $message = 'The file name must be a relative path to a file within the configured directory.';

        if (str_starts_with($fileName, '/') || preg_match('/^[a-zA-Z]:/', $fileName)) {
            throw new InvalidArgumentException($message);
        }

        $normalizer = app(WhitespacePathNormalizer::class);

        try {
            $directory = $normalizer->normalizePath($directory);
            $path = $normalizer->normalizePath($directory . '/' . $fileName);
        } catch (CorruptedPathDetected | PathTraversalDetected $exception) {
            throw new InvalidArgumentException($message, previous: $exception);
        }

        if (($path === '') || (($directory !== '') && ! str_starts_with($path, $directory . '/'))) {
            throw new InvalidArgumentException($message);
        }

        return $path;
    }
}
