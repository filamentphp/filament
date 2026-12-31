<?php

namespace Filament;

use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Number;
use stdClass;

/** @internal */
class Localization
{
    /** @param array<string, mixed> $replace */
    public static function get(string $key, array $replace = []): string
    {
        $line = __($key, $replace);

        if (! is_string($line) || $line === $key) {
            $line = __($key, $replace, 'en');
        }

        return is_string($line) ? $line : $key;
    }

    /** @param array<string, mixed> $replace */
    public static function choice(string $key, int $count, array $replace = []): string
    {
        $replace = ['count' => Number::format($count), ...$replace];
        $line = Lang::has($key) ? trans_choice($key, $count, $replace) : trans_choice($key, $count, $replace, 'en');

        return $line === $key ? $key : $line;
    }

    /** @return array<string, string> */
    public static function getBrowserDefaults(): array
    {
        /** @var array<string, string>|null $defaults */
        static $defaults = null;

        if ($defaults !== null) {
            return $defaults;
        }

        // Only cache package defaults, never a request's application overrides.
        $english = [];
        $lines = [];
        /** @var list<string> $keys */
        $keys = require __DIR__ . '/../resources/browser.php';

        foreach ($keys as $key) {
            [$namespace, $path] = explode('::', $key, 2);
            [$group, $item] = explode('.', $path, 2);
            $english[$namespace][$group] ??= require __DIR__ . "/../resources/lang/{$namespace}/en/{$group}.php";
            /** @var string $line */
            $line = data_get($english[$namespace][$group], $item);
            $lines[$key] = $line;
        }

        return $defaults = $lines;
    }

    /** @return array{locale: string, direction: string, translations: stdClass, pluralLocales?: array<string, string>} */
    public static function getProps(): array
    {
        $translations = [];
        $pluralLocales = [];

        foreach (static::getBrowserDefaults() as $key => $default) {
            $line = __($key);

            if (is_string($line) && $line !== $key && $line !== $default) {
                $translations[$key] = $line;

                if (str_contains($line, '|') && ! Lang::hasForLocale($key, app()->getLocale())) {
                    $pluralLocales[$key] = Lang::getFallback();
                }
            }
        }

        return [
            'locale' => app()->getLocale(),
            'direction' => __('filament-panels::layout.direction') === 'rtl' ? 'rtl' : 'ltr',
            'translations' => (object) $translations,
            ...($pluralLocales === [] ? [] : ['pluralLocales' => $pluralLocales]),
        ];
    }
}
