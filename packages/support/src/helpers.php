<?php

namespace Filament\Support;

use BackedEnum;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Closure;
use Composer\Autoload\ClassLoader;
use Composer\ClassMapGenerator\ClassMapGenerator;
use Composer\InstalledVersions;
use Filament\Support\Contracts\LoadingIndicator;
use Filament\Support\Contracts\ScalableIcon;
use Filament\Support\Enums\IconSize;
use Filament\Support\Facades\FilamentColor;
use Filament\Support\Facades\FilamentIcon;
use Filament\Support\Facades\FilamentView;
use Filament\Support\View\ComponentAttributeBag as FilamentComponentAttributeBag;
use Filament\Support\View\Components\Contracts\HasColor;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Expression;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Translation\MessageSelector;
use Illuminate\View\ComponentAttributeBag;
use Illuminate\View\ComponentSlot;
use ReflectionClass;
use Throwable;

if (! function_exists('Filament\Support\encode_key_segments')) {
    function encode_key_segments(string ...$segments): string
    {
        return implode('', array_map(static fn (string $segment): string => strlen($segment) . ':' . $segment, $segments));
    }
}

if (! function_exists('Filament\Support\parse_integer')) {
    /**
     * @internal
     */
    function parse_integer(string | int | float $value, bool $round = false): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            if ($round) {
                $value = round($value);
            }

            return (($value >= PHP_INT_MIN) && ($value < (PHP_INT_MAX + 1)) && (floor($value) === $value)) ? (int) $value : null;
        }

        if (! is_numeric($value)) {
            return null;
        }

        $value = trim($value, " \t\n\r\v\f");

        if (($integer = filter_var($value, FILTER_VALIDATE_INT)) !== false) {
            return $integer;
        }

        // Avoid expanding extreme exponents in `BigDecimal`.
        if (strpbrk($value, 'eE') !== false) {
            [$mantissa, $exponent] = preg_split('/[eE]/', $value);

            if (trim($mantissa, '+-0.') === '') {
                return 0;
            }

            if ((int) $exponent < -strlen($mantissa)) {
                return $round ? 0 : null;
            }

            if ((int) $exponent > strlen($mantissa) + strlen((string) PHP_INT_MAX)) {
                return null;
            }
        }

        try {
            $decimal = BigDecimal::of($value);

            if ($round) {
                // `brick/math` renamed `HALF_UP` in 0.14.2.
                $decimal = $decimal->toScale(0, defined(RoundingMode::class . '::HalfUp') ? RoundingMode::HalfUp : constant(RoundingMode::class . '::HALF_UP'));
            }

            return $decimal->toInt();
        } catch (MathException) {
            return null;
        }
    }
}

if (! function_exists('Filament\Support\format_money')) {
    /**
     * @deprecated Use `Illuminate\Support\Number::currency()` instead.
     */
    function format_money(float | int $money, string $currency, int $divideBy = 0): string
    {
        if ($divideBy) {
            $money /= $divideBy;
        }

        return Number::currency($money, $currency);
    }
}

if (! function_exists('Filament\Support\format_number')) {
    /**
     * @deprecated Use `Illuminate\Support\Number::format()` instead.
     */
    function format_number(float | int $number): string
    {
        return Number::format($number);
    }
}

if (! function_exists('Filament\Support\get_model_label')) {
    /**
     * @param  class-string<Model>  $model
     */
    function get_model_label(string $model): string
    {
        static $modelLabels = [];

        return $modelLabels[$model] ??= (string) str($model)
            ->classBasename()
            ->kebab()
            ->replace('-', ' ');
    }
}

if (! function_exists('Filament\Support\locale_has_pluralization')) {
    function locale_has_pluralization(): bool
    {
        $locale = app()->getLocale();

        return (new MessageSelector)->getPluralIndex($locale, 10) > 0;
    }
}

if (! function_exists('Filament\Support\ucwords_for_locale')) {
    /**
     * @internal This function is only to be used internally by Filament and is subject to change at any time. Please do not use this function in your own code.
     */
    function ucwords_for_locale(string $value, ?string $locale = null): string
    {
        $language = strtolower(Str::before(str_replace('-', '_', $locale ?? app()->getLocale()), '_'));

        // Turkish and Azerbaijani capitalize `i` as `İ`, which `mb_strtoupper()` does not do.
        if (in_array($language, ['az', 'tr'])) {
            // The `Str::ucwords()` macro on older Laravel versions only separates words at spaces.
            $wordSeparators = (new ReflectionClass(Str::class))->hasMethod('ucwords') ? " \t\r\n\f\v" : ' ';

            $value = preg_replace('/(^|[' . $wordSeparators . '])i/u', '$1İ', $value) ?? $value;
        }

        return Str::ucwords($value);
    }
}

if (! function_exists('Filament\Support\get_component_color_classes')) {
    /**
     * @param  class-string<HasColor>  $component
     * @return array<string>
     */
    function get_component_color_classes(string | HasColor $component, ?string $color): array
    {
        if (blank($color)) {
            return [];
        }

        return FilamentColor::getComponentClasses($component, $color);
    }
}

if (! function_exists('Filament\Support\prepare_inherited_attributes')) {
    function prepare_inherited_attributes(ComponentAttributeBag $attributes): ComponentAttributeBag
    {
        $originalAttributes = $attributes->getAttributes();

        $preparedAttributes = [];

        foreach ($originalAttributes as $name => $value) {
            $name = (string) $name;

            if (str_starts_with($name, 'x-') || str_starts_with($name, 'data-')) {
                continue;
            }

            $preparedAttributes[Str::camel($name)] = $value;
        }

        $preparedAttributes = array_merge($preparedAttributes, $originalAttributes);

        $attributes->setAttributes($preparedAttributes);

        return $attributes;
    }
}

if (! function_exists('Filament\Support\is_slot_empty')) {
    function is_slot_empty(?Htmlable $slot): bool
    {
        if (! $slot instanceof Htmlable) {
            return true;
        }

        if (! $slot instanceof ComponentSlot) {
            $slot = new ComponentSlot($slot->toHtml());
        }

        return ! $slot->hasActualContent();
    }
}

if (! function_exists('Filament\Support\htmlable_to_text')) {
    /**
     * @internal This function is only to be used internally by Filament and is subject to change at any time. Please do not use this function in your own code.
     */
    function htmlable_to_text(string | Htmlable | null $text): ?string
    {
        if (! ($text instanceof Htmlable)) {
            return $text;
        }

        // `e()` does not escape an `Htmlable`, so it is reduced to its text before being used in an HTML attribute.
        return html_entity_decode(strip_tags($text->toHtml()), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}

if (! function_exists('Filament\Support\is_app_url')) {
    function is_app_url(string $url): bool
    {
        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return true;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);

        if ($scheme && (! in_array($scheme, ['http', 'https'], strict: true))) {
            return false;
        }

        $urlHost = parse_url($url, PHP_URL_HOST);

        return (! $urlHost) || $urlHost === request()->getHost();
    }
}

if (! function_exists('Filament\Support\generate_href_html')) {
    function generate_href_html(?string $url, bool $shouldOpenInNewTab = false, ?bool $shouldOpenInSpaMode = null, bool $hasNestedClickEventHandler = false): Htmlable
    {
        if (blank($url)) {
            return new HtmlString('');
        }

        $html = 'href="' . e($url) . '"';

        if ($shouldOpenInNewTab) {
            $html .= ' target="_blank"';
        } elseif ($shouldOpenInSpaMode ?? (FilamentView::hasSpaMode($url))) {
            if (FilamentView::hasSpaPrefetching()) {
                $html .= ' wire:navigate.hover';
            } elseif ($hasNestedClickEventHandler) {
                $html .= ' x-on:click="if (! ($event.altKey || $event.ctrlKey || $event.metaKey || $event.shiftKey)) { $event.preventDefault(); Alpine.navigate($el.getAttribute(\'href\')) }"';
            } else {
                $html .= ' wire:navigate';
            }
        }

        return new HtmlString($html);
    }
}

if (! function_exists('Filament\Support\generate_icon_html')) {
    /**
     * @param  string | array<string> | null  $alias
     */
    function generate_icon_html(string | BackedEnum | Htmlable | null $icon, string | array | null $alias = null, ?ComponentAttributeBag $attributes = null, ?IconSize $size = null): ?Htmlable
    {
        if (filled($alias)) {
            $icon = FilamentIcon::resolve($alias) ?: $icon;
        }

        if (blank($icon)) {
            return null;
        }

        $size ??= IconSize::Medium;

        $attributes = ($attributes ?? new FilamentComponentAttributeBag)->class([
            'fi-icon',
            "fi-size-{$size->value}",
        ]);

        if ($icon instanceof Htmlable) {
            return new HtmlString(<<<HTML
                <span {$attributes->toHtml()}>
                    {$icon->toHtml()}
                </span>
                HTML);
        }

        if (is_string($icon) && str_contains($icon, '/')) {
            // A custom image-path icon carries no intrinsic accessible name, so it would be announced by
            // its filename. Default it to decorative (`alt=""`) unless the caller named it, matching the
            // baked-in `aria-hidden` that the shipped SVG icon sets already carry.
            if (
                blank($attributes->get('alt')) &&
                blank($attributes->get('aria-label')) &&
                blank($attributes->get('aria-labelledby'))
            ) {
                $attributes = $attributes->merge(['alt' => ''], escape: false);
            }

            $icon = e($icon);

            return new HtmlString(<<<HTML
                <img src="{$icon}" {$attributes->toHtml()} />
                HTML);
        }

        if ($icon instanceof ScalableIcon) {
            $icon = $icon->getIconForSize($size);
        } elseif ($icon instanceof BackedEnum) {
            $icon = $icon->value;
        }

        return svg($icon, $attributes->get('class'), array_filter($attributes->except('class')->getAttributes(), static fn ($value): bool => $value !== false && $value !== null));
    }
}

if (! function_exists('Filament\Support\generate_loading_indicator_html')) {
    function generate_loading_indicator_html(?ComponentAttributeBag $attributes = null, ?IconSize $size = null): Htmlable
    {
        $size ??= IconSize::Medium;

        $attributes = ($attributes ?? new FilamentComponentAttributeBag)->class([
            'fi-icon fi-loading-indicator',
            "fi-size-{$size->value}",
        ]);

        static $loadingIndicator = null;

        $loadingIndicator ??= app(LoadingIndicator::class);

        return new HtmlString($loadingIndicator->toHtml($attributes));
    }
}

if (! function_exists('Filament\Support\generate_search_column_expression')) {
    /**
     * @internal This function is only to be used internally by Filament and is subject to change at any time. Please do not use this function in your own code.
     */
    function generate_search_column_expression(string | Expression $column, ?bool $isSearchForcedCaseInsensitive, Connection $databaseConnection, bool $shouldApplySearchCollation = true): string | Expression
    {
        if (! is_database_driver_supported($databaseConnection)) {
            return $column;
        }

        $driverName = $databaseConnection->getDriverName();
        $isColumnExpression = $column instanceof Expression;

        $column = $isColumnExpression ? $column->getValue($databaseConnection->getQueryGrammar()) : match ($driverName) {
            'pgsql' => '(' . (
                str($column)->contains('->')
                            ? $databaseConnection->getQueryGrammar()->wrap((string) str($column)->before('->')) . collect(str($column)->after('->')->explode('->')) // Handle JSON path parts
                                ->map(function ($segment, $index) use ($column, $databaseConnection): string {
                                    // If segment already starts with `>` (from `->>` operator), preserve it
                                    $isExplicitOperatorPrefixed = str($segment)->startsWith('>');
                                    $segment = $isExplicitOperatorPrefixed ? (string) str($segment)->after('>') : $segment;

                                    // Preserve explicitly quoted object keys while letting the grammar parse array indices.
                                    $isWrappedWithSingleQuotes = str($segment)->startsWith("'") && str($segment)->endsWith("'");
                                    $pathParts = $isWrappedWithSingleQuotes
                                        ? [$segment]
                                        : array_map(
                                            static fn (string $pathPart): string => (filter_var($pathPart, FILTER_VALIDATE_INT) !== false)
                                                ? $pathPart
                                                : "'" . str_replace("'", "''", $pathPart) . "'",
                                            invade($databaseConnection->getQueryGrammar())->parseJsonPathArrayKeys($segment), /** @phpstan-ignore-line */
                                        );
                                    $lastPathPart = array_pop($pathParts);
                                    $totalParts = substr_count($column, '->');

                                    return implode('', array_map(static fn (string $pathPart): string => "->{$pathPart}", $pathParts))
                                        . (($isExplicitOperatorPrefixed || ($index === ($totalParts - 1))) ? '->>' : '->')
                                        . $lastPathPart;
                                })
                                ->implode('')
                            : $databaseConnection->getQueryGrammar()->wrap($column)
            ) . ')::text',
            default => $column,
        };

        $isSearchForcedCaseInsensitive ??= match ($driverName) {
            'pgsql' => true,
            default => str($column)->contains('json_extract('),
        };

        if (
            (! $isColumnExpression) &&
            ($driverName !== 'pgsql') &&
            str($column)->contains('->') &&
            (! str($column)->before('->')->contains('('))
        ) {
            if ($isSearchForcedCaseInsensitive && in_array($driverName, ['mysql', 'mariadb'], true)) {
                [$field, $path] = invade($databaseConnection->getQueryGrammar())->wrapJsonFieldAndPath($column); /** @phpstan-ignore-line */
                $column = "json_unquote(json_extract({$field}{$path}))";
            } else {
                $column = $databaseConnection->getQueryGrammar()->wrap($column);
            }
        }

        if ($isSearchForcedCaseInsensitive) {
            $column = "lower({$column})";
        }

        $collation = $shouldApplySearchCollation ? $databaseConnection->getConfig('search_collation') : null;

        if (filled($collation)) {
            $column = "{$column} collate {$collation}";
        }

        if (
            $isColumnExpression ||
            ($driverName === 'pgsql') ||
            str($column)->contains('(') || // This checks if the column name probably contains a raw expression like `lower()` or `json_extract()`.
            filled($collation)
        ) {
            return new Expression($column);
        }

        return $column;
    }
}

if (! function_exists('Filament\Support\generate_search_term_expression')) {
    /**
     * Expressions contain one placeholder, bound to `$search` by `apply_search_constraint()`.
     *
     * @internal This function is only to be used internally by Filament and is subject to change at any time. Please do not use this function in your own code.
     */
    function generate_search_term_expression(string $search, ?bool $isSearchForcedCaseInsensitive, Connection $databaseConnection, string | Expression $column): string | Expression
    {
        if (! is_database_driver_supported($databaseConnection)) {
            return $search;
        }

        $driverName = $databaseConnection->getDriverName();
        $grammar = $databaseConnection->getQueryGrammar();
        $isSearchForcedCaseInsensitive ??= ($driverName === 'pgsql') || str(($column instanceof Expression) ? $column->getValue($grammar) : $column)->contains('json_extract(');

        if (! $isSearchForcedCaseInsensitive) {
            return $search;
        }

        if ($driverName === 'sqlite') {
            return new Expression('lower(?)');
        }

        $column = $grammar->wrap(generate_search_column_expression($column, true, $databaseConnection, shouldApplySearchCollation: false));

        // The unreachable branch supplies the column's type and collation, before any comparison override.
        return new Expression("lower(case when 1 = 1 then ? else {$column} end)");
    }
}

if (! function_exists('Filament\Support\generate_search_pattern')) {
    /**
     * @internal This function is only to be used internally by Filament and is subject to change at any time. Please do not use this function in your own code.
     */
    function generate_search_pattern(string $search, bool $hasLeadingWildcard, bool $hasTrailingWildcard, ConnectionInterface $databaseConnection): string
    {
        $search = is_database_driver_supported($databaseConnection)
            ? str_replace(
                ['!', '[', '%', '_'],
                ['!!', '![', '!%', '!_'],
                $search,
            )
            : str_replace(
                ['\\', '%', '_'],
                ['\\\\', '\\%', '\\_'],
                $search,
            );

        return ($hasLeadingWildcard ? '%' : '') . $search . ($hasTrailingWildcard ? '%' : '');
    }
}

if (! function_exists('Filament\Support\get_query_orders')) {
    /**
     * @internal This function is only to be used internally by Filament and is subject to change at any time. Please do not use this function in your own code.
     *
     * @return array<array<string, mixed>>
     */
    function get_query_orders(Builder $query): array
    {
        $getOrdersMethod = 'getOrders';

        if (
            (! is_database_driver_supported($query->getConnection())) &&
            method_exists($query, $getOrdersMethod)
        ) {
            return $query->{$getOrdersMethod}();
        }

        return $query->getQuery()->orders ?? [];
    }
}

if (! function_exists('Filament\Support\is_database_driver_supported')) {
    /**
     * @internal This function is only to be used internally by Filament and is subject to change at any time. Please do not use this function in your own code.
     */
    function is_database_driver_supported(ConnectionInterface $databaseConnection): bool
    {
        return method_exists($databaseConnection, 'getDriverName') && in_array($databaseConnection->getDriverName(), ['mariadb', 'mysql', 'pgsql', 'sqlite', 'sqlsrv'], true);
    }
}

if (! function_exists('Filament\Support\apply_search_constraint')) {
    /**
     * @internal This function is only to be used internally by Filament and is subject to change at any time. Please do not use this function in your own code.
     */
    function apply_search_constraint(Builder $query, string | Expression $column, string $pattern, string $boolean = 'and', bool $isInverse = false, ?bool $isSearchForcedCaseInsensitive = false, bool $shouldApplySearchCollation = true): Builder
    {
        if (! is_database_driver_supported($query->getConnection())) {
            return $query->whereLike($column, $pattern, false, $boolean, $isInverse);
        }

        /** @var Connection $databaseConnection */
        $databaseConnection = $query->getConnection();
        $grammar = $query->getQuery()->getGrammar();
        $patternExpression = generate_search_term_expression($pattern, $isSearchForcedCaseInsensitive, $databaseConnection, $column);
        $patternExpression = ($patternExpression instanceof Expression) ? $patternExpression->getValue($grammar) : '?';
        $column = $grammar->wrap(generate_search_column_expression($column, $isSearchForcedCaseInsensitive, $databaseConnection, $shouldApplySearchCollation));
        $operator = $isInverse ? 'not like' : 'like';

        return $query->whereRaw("{$column} {$operator} {$patternExpression} escape '!'", [$pattern], $boolean);
    }
}

if (! function_exists('Filament\Support\original_request')) {
    function original_request(): Request
    {
        return app('originalRequest');
    }
}

if (! function_exists('Filament\Support\get_composer_vendor_directory')) {
    /** @internal */
    function get_composer_vendor_directory(): string
    {
        static $directory;

        return $directory ??= dirname((new ReflectionClass(InstalledVersions::class))->getFileName(), 2);
    }
}

if (! function_exists('Filament\Support\is_path_within_directory')) {
    /** @internal */
    function is_path_within_directory(string $path, string $directory): bool
    {
        /** @var array<string, array{string, string, bool}> $directoryConfigurations */
        static $directoryConfigurations = [];

        $path = str_replace('\\', '/', $path);

        if (! isset($directoryConfigurations[$directory])) {
            $normalizedDirectory = rtrim(str_replace('\\', '/', $directory), '/');
            $directoryPrefix = $normalizedDirectory . '/';

            $directoryConfigurations[$directory] = [
                $normalizedDirectory,
                $directoryPrefix,
                preg_match('/^(?:[a-z]:\/|\/\/)/i', $directoryPrefix) === 1,
            ];
        }

        [$directory, $directoryPrefix, $isCaseInsensitive] = $directoryConfigurations[$directory];

        if ($isCaseInsensitive) {
            return (strcasecmp($path, $directory) === 0) || (strncasecmp($path, $directoryPrefix, strlen($directoryPrefix)) === 0);
        }

        return ($path === $directory) || str_starts_with($path, $directoryPrefix);
    }
}

if (! function_exists('Filament\Support\is_path_within_vendor_directory')) {
    /** @internal */
    function is_path_within_vendor_directory(string $path, string $applicationDirectory): bool
    {
        $composerVendorDirectory = get_composer_vendor_directory();

        if (
            (! is_path_within_directory($applicationDirectory, $composerVendorDirectory)) &&
            is_path_within_directory($path, $composerVendorDirectory)
        ) {
            return true;
        }

        if (! is_path_within_directory($path, $applicationDirectory)) {
            return false;
        }

        $path = str_replace('\\', '/', $path);
        $applicationDirectory = rtrim(str_replace('\\', '/', $applicationDirectory), '/');
        $relativePath = ltrim(substr($path, strlen($applicationDirectory)), '/');
        $isCaseInsensitive = preg_match('/^(?:[a-z]:\/|\/\/)/i', $applicationDirectory . '/') === 1;
        $vendorDirectoryPattern = $isCaseInsensitive
            ? '~(?:^|/)vendor(?:/|$)~i'
            : '~(?:^|/)vendor(?:/|$)~';

        return preg_match($vendorDirectoryPattern, $relativePath) === 1;
    }
}

if (! function_exists('Filament\Support\discover_app_classes')) {
    /**
     * @return array<class-string>
     */
    function discover_app_classes(?string $parentClass = null, ?Closure $onIndexingFailure = null): array
    {
        $vendorDirectory = get_composer_vendor_directory();
        $classLoader = ClassLoader::getRegisteredLoaders()[$vendorDirectory];
        $applicationPath = (string) InstalledVersions::getRootPackage()['install_path'];

        try {
            $classMapGenerator = (new ClassMapGenerator)->avoidDuplicateScans();

            foreach ([...$classLoader->getPrefixesPsr4(), '' => $classLoader->getFallbackDirsPsr4()] as $namespace => $directories) {
                foreach ($directories as $directory) {
                    if (
                        (! is_path_within_directory($directory, $applicationPath)) ||
                        is_path_within_vendor_directory($directory, $applicationPath)
                    ) {
                        continue;
                    }

                    $classMapGenerator->scanPaths(
                        path: $directory,
                        autoloadType: 'psr-4',
                        namespace: $namespace,
                        excludedDirs: ['vendor'],
                    );
                }
            }

            $classLoader->addClassMap($classMapGenerator->getClassMap()->getMap());
        } catch (Throwable $exception) {
            $onIndexingFailure?->__invoke($exception);
        }

        return collect($classLoader->getClassMap())
            ->filter(function (string $file, string $class) use ($applicationPath, $parentClass): bool {
                if (
                    (! is_path_within_directory($file, $applicationPath)) ||
                    is_path_within_vendor_directory($file, $applicationPath)
                ) {
                    return false;
                }

                if (blank($parentClass)) {
                    return true;
                }

                try {
                    return is_subclass_of($class, $parentClass);
                } catch (Throwable) {
                    return false;
                }
            })
            ->keys()
            ->all();
    }
}

if (! function_exists('Filament\Support\get_color_css_variables')) {
    /**
     * @param  string | array{50: string, 100: string, 200: string, 300: string, 400: string, 500: string, 600: string, 700: string, 800: string, 900: string, 950: string} | null  $color
     * @param  array<int>  $shades
     */
    function get_color_css_variables(string | array | null $color, array $shades, ?string $alias = null): ?string
    {
        if ($color === null) {
            return null;
        }

        if ($alias !== null) {
            if (($overridingShades = FilamentColor::getOverridingShades($alias)) !== null) {
                $shades = $overridingShades;
            }

            if ($addedShades = FilamentColor::getAddedShades($alias)) {
                $shades = [...$shades, ...$addedShades];
            }

            if ($removedShades = FilamentColor::getRemovedShades($alias)) {
                $shades = array_diff($shades, $removedShades);
            }
        }

        $variables = [];

        if (is_string($color)) {
            foreach ($shades as $shade) {
                $variables[] = "--color-{$shade}:var(--{$color}-{$shade})";
            }
        }

        if (is_array($color)) {
            foreach ($shades as $shade) {
                $variables[] = "--color-{$shade}:{$color[$shade]}";
            }
        }

        return implode(';', $variables);
    }
}
