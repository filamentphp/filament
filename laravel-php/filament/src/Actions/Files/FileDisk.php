<?php

namespace Filament\Actions\Files;

use Illuminate\Support\Str;
use LogicException;

/** @internal */
class FileDisk
{
    /** @param array<string, true> $parents */
    public static function validate(mixed $disk, bool $private = true, bool $direct = false, array $parents = []): void
    {
        if (is_string($disk)) {
            if (! $disk || isset($parents[$disk])) {
                throw new LogicException('Files require a named disk without circular references.');
            }

            if ($private && $disk === 'public') {
                throw new LogicException('A private file cannot use the public disk.');
            }

            $parents[$disk] = true;
            $disk = config("filesystems.disks.{$disk}");
        }

        if (! is_array($disk) || ! is_string($disk['driver'] ?? null) || $disk['driver'] === '') {
            throw new LogicException('Files require configured filesystem disks.');
        }

        if ($private && ($disk['visibility'] ?? 'private') !== 'private') {
            throw new LogicException('A private file requires a private disk.');
        }

        $driver = strtolower(Str::studly($disk['driver']));

        if ($direct && $driver !== 's3') {
            throw new LogicException('Direct uploads require a private S3 temporary disk.');
        }

        if ($private && $driver === 's3' && (
            ! is_string($disk['bucket'] ?? null) || trim($disk['bucket']) === ''
            || ! in_array(data_get($disk, 'options.ACL', 'private'), ['private', 'bucket-owner-full-control'], true)
        )) {
            throw new LogicException('A private file requires a private S3 bucket.');
        }

        if ($driver === 'scoped') {
            self::validate($disk['disk'] ?? null, $private, $direct, $parents);
        } elseif ($driver === 'readthrough') {
            // `readStream()` would copy the fallback before we can inspect its bytes.
            if (($disk['copy'] ?? true) !== false) {
                throw new LogicException('Read-through file disks must set `copy` to false.');
            }

            self::validate($disk['primary'] ?? null, $private, $direct, $parents);
            self::validate($disk['fallback'] ?? null, $private, $direct, $parents);
        }
    }

    public static function validateName(string $name): void
    {
        foreach (explode('/', $name) as $segment) {
            if ($segment === '' || trim($segment, ' .') !== $segment || preg_match('~[\\\\:\p{C}]~u', $segment) !== 0) {
                throw new LogicException('A file name must be a safe relative path.');
            }
        }
    }
}
