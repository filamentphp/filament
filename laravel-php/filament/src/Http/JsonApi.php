<?php

namespace Filament\Http;

/** @internal */
class JsonApi
{
    public const MEDIA_TYPE = 'application/vnd.api+json';

    public const MAX_PAGE_VALUE = 4294967295;

    public static function isMember(string $name): bool
    {
        // Spaces, hyphens and underscores may only appear between globally allowed characters.
        return (bool) preg_match('/\A[a-zA-Z0-9\x{80}-\x{10ffff}](?:[a-zA-Z0-9\x{80}-\x{10ffff} _-]*[a-zA-Z0-9\x{80}-\x{10ffff}])?\z/u', $name);
    }

    public static function isAttribute(string $name): bool
    {
        return ! in_array($name, ['id', 'type'], true) && self::isMember($name);
    }
}
