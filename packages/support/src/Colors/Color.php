<?php

namespace Filament\Support\Colors;

use Illuminate\Support\Str;

class Color
{
    /**
     * WCAG 2.1 minimum contrast ratio for normal-size text at conformance level AA
     * (success criterion 1.4.3 Contrast (Minimum)).
     *
     * @ref https://www.w3.org/WAI/WCAG21/Understanding/contrast-minimum.html
     */
    public const WCAG_AA_TEXT = 4.5;

    /**
     * WCAG 2.1 minimum contrast ratio for large-scale text at conformance level AA
     * (success criterion 1.4.3 Contrast (Minimum)).
     *
     * @ref https://www.w3.org/WAI/WCAG21/Understanding/contrast-minimum.html
     */
    public const WCAG_AA_LARGE_TEXT = 3.0;

    /**
     * WCAG 2.1 contrast ratio for user interface components and graphical objects
     * (success criterion 1.4.11 Non-text Contrast). Defined only at conformance level AA.
     *
     * @ref https://www.w3.org/WAI/WCAG21/Understanding/non-text-contrast.html
     */
    public const WCAG_AA_NON_TEXT = 3.0;

    /**
     * WCAG 2.1 enhanced contrast ratio for normal-size text at conformance level AAA
     * (success criterion 1.4.6 Contrast (Enhanced)).
     *
     * @ref https://www.w3.org/WAI/WCAG21/Understanding/contrast-enhanced.html
     */
    public const WCAG_AAA_TEXT = 7.0;

    /**
     * WCAG 2.1 enhanced contrast ratio for large-scale text at conformance level AAA
     * (success criterion 1.4.6 Contrast (Enhanced)).
     *
     * @ref https://www.w3.org/WAI/WCAG21/Understanding/contrast-enhanced.html
     */
    public const WCAG_AAA_LARGE_TEXT = 4.5;

    public const Slate = [
        50 => 'oklch(0.984 0.003 247.858)',
        100 => 'oklch(0.968 0.007 247.896)',
        200 => 'oklch(0.929 0.013 255.508)',
        300 => 'oklch(0.869 0.022 252.894)',
        400 => 'oklch(0.704 0.04 256.788)',
        500 => 'oklch(0.554 0.046 257.417)',
        600 => 'oklch(0.446 0.043 257.281)',
        700 => 'oklch(0.372 0.044 257.287)',
        800 => 'oklch(0.279 0.041 260.031)',
        900 => 'oklch(0.208 0.042 265.755)',
        950 => 'oklch(0.129 0.042 264.695)',
    ];

    public const Gray = [
        50 => 'oklch(0.985 0.002 247.839)',
        100 => 'oklch(0.967 0.003 264.542)',
        200 => 'oklch(0.928 0.006 264.531)',
        300 => 'oklch(0.872 0.01 258.338)',
        400 => 'oklch(0.707 0.022 261.325)',
        500 => 'oklch(0.551 0.027 264.364)',
        600 => 'oklch(0.446 0.03 256.802)',
        700 => 'oklch(0.373 0.034 259.733)',
        800 => 'oklch(0.278 0.033 256.848)',
        900 => 'oklch(0.21 0.034 264.665)',
        950 => 'oklch(0.13 0.028 261.692)',
    ];

    public const Zinc = [
        50 => 'oklch(0.985 0 0)',
        100 => 'oklch(0.967 0.001 286.375)',
        200 => 'oklch(0.92 0.004 286.32)',
        300 => 'oklch(0.871 0.006 286.286)',
        400 => 'oklch(0.705 0.015 286.067)',
        500 => 'oklch(0.552 0.016 285.938)',
        600 => 'oklch(0.442 0.017 285.786)',
        700 => 'oklch(0.37 0.013 285.805)',
        800 => 'oklch(0.274 0.006 286.033)',
        900 => 'oklch(0.21 0.006 285.885)',
        950 => 'oklch(0.141 0.005 285.823)',
    ];

    public const Neutral = [
        50 => 'oklch(0.985 0 0)',
        100 => 'oklch(0.97 0 0)',
        200 => 'oklch(0.922 0 0)',
        300 => 'oklch(0.87 0 0)',
        400 => 'oklch(0.708 0 0)',
        500 => 'oklch(0.556 0 0)',
        600 => 'oklch(0.439 0 0)',
        700 => 'oklch(0.371 0 0)',
        800 => 'oklch(0.269 0 0)',
        900 => 'oklch(0.205 0 0)',
        950 => 'oklch(0.145 0 0)',
    ];

    public const Stone = [
        50 => 'oklch(0.985 0.001 106.423)',
        100 => 'oklch(0.97 0.001 106.424)',
        200 => 'oklch(0.923 0.003 48.717)',
        300 => 'oklch(0.869 0.005 56.366)',
        400 => 'oklch(0.709 0.01 56.259)',
        500 => 'oklch(0.553 0.013 58.071)',
        600 => 'oklch(0.444 0.011 73.639)',
        700 => 'oklch(0.374 0.01 67.558)',
        800 => 'oklch(0.268 0.007 34.298)',
        900 => 'oklch(0.216 0.006 56.043)',
        950 => 'oklch(0.147 0.004 49.25)',
    ];

    public const Mauve = [
        50 => 'oklch(0.985 0 0)',
        100 => 'oklch(0.96 0.003 325.6)',
        200 => 'oklch(0.922 0.005 325.62)',
        300 => 'oklch(0.865 0.012 325.68)',
        400 => 'oklch(0.711 0.019 323.02)',
        500 => 'oklch(0.542 0.034 322.5)',
        600 => 'oklch(0.435 0.029 321.78)',
        700 => 'oklch(0.364 0.029 323.89)',
        800 => 'oklch(0.263 0.024 320.12)',
        900 => 'oklch(0.212 0.019 322.12)',
        950 => 'oklch(0.145 0.008 326)',
    ];

    public const Olive = [
        50 => 'oklch(0.988 0.003 106.5)',
        100 => 'oklch(0.966 0.005 106.5)',
        200 => 'oklch(0.93 0.007 106.5)',
        300 => 'oklch(0.88 0.011 106.6)',
        400 => 'oklch(0.737 0.021 106.9)',
        500 => 'oklch(0.58 0.031 107.3)',
        600 => 'oklch(0.466 0.025 107.3)',
        700 => 'oklch(0.394 0.023 107.4)',
        800 => 'oklch(0.286 0.016 107.4)',
        900 => 'oklch(0.228 0.013 107.4)',
        950 => 'oklch(0.153 0.006 107.1)',
    ];

    public const Mist = [
        50 => 'oklch(0.987 0.002 197.1)',
        100 => 'oklch(0.963 0.002 197.1)',
        200 => 'oklch(0.925 0.005 214.3)',
        300 => 'oklch(0.872 0.007 219.6)',
        400 => 'oklch(0.723 0.014 214.4)',
        500 => 'oklch(0.56 0.021 213.5)',
        600 => 'oklch(0.45 0.017 213.2)',
        700 => 'oklch(0.378 0.015 216)',
        800 => 'oklch(0.275 0.011 216.9)',
        900 => 'oklch(0.218 0.008 223.9)',
        950 => 'oklch(0.148 0.004 228.8)',
    ];

    public const Taupe = [
        50 => 'oklch(0.986 0.002 67.8)',
        100 => 'oklch(0.96 0.002 17.2)',
        200 => 'oklch(0.922 0.005 34.3)',
        300 => 'oklch(0.868 0.007 39.5)',
        400 => 'oklch(0.714 0.014 41.2)',
        500 => 'oklch(0.547 0.021 43.1)',
        600 => 'oklch(0.438 0.017 39.3)',
        700 => 'oklch(0.367 0.016 35.7)',
        800 => 'oklch(0.268 0.011 36.5)',
        900 => 'oklch(0.214 0.009 43.1)',
        950 => 'oklch(0.147 0.004 49.3)',
    ];

    public const Red = [
        50 => 'oklch(0.971 0.013 17.38)',
        100 => 'oklch(0.936 0.032 17.717)',
        200 => 'oklch(0.885 0.062 18.334)',
        300 => 'oklch(0.808 0.114 19.571)',
        400 => 'oklch(0.704 0.191 22.216)',
        500 => 'oklch(0.637 0.237 25.331)',
        600 => 'oklch(0.577 0.245 27.325)',
        700 => 'oklch(0.505 0.213 27.518)',
        800 => 'oklch(0.444 0.177 26.899)',
        900 => 'oklch(0.396 0.141 25.723)',
        950 => 'oklch(0.258 0.092 26.042)',
    ];

    public const Orange = [
        50 => 'oklch(0.98 0.016 73.684)',
        100 => 'oklch(0.954 0.038 75.164)',
        200 => 'oklch(0.901 0.076 70.697)',
        300 => 'oklch(0.837 0.128 66.29)',
        400 => 'oklch(0.75 0.183 55.934)',
        500 => 'oklch(0.705 0.213 47.604)',
        600 => 'oklch(0.646 0.222 41.116)',
        700 => 'oklch(0.553 0.195 38.402)',
        800 => 'oklch(0.47 0.157 37.304)',
        900 => 'oklch(0.408 0.123 38.172)',
        950 => 'oklch(0.266 0.079 36.259)',
    ];

    public const Amber = [
        50 => 'oklch(0.987 0.022 95.277)',
        100 => 'oklch(0.962 0.059 95.617)',
        200 => 'oklch(0.924 0.12 95.746)',
        300 => 'oklch(0.879 0.169 91.605)',
        400 => 'oklch(0.828 0.189 84.429)',
        500 => 'oklch(0.769 0.188 70.08)',
        600 => 'oklch(0.666 0.179 58.318)',
        700 => 'oklch(0.555 0.163 48.998)',
        800 => 'oklch(0.473 0.137 46.201)',
        900 => 'oklch(0.414 0.112 45.904)',
        950 => 'oklch(0.279 0.077 45.635)',
    ];

    public const Yellow = [
        50 => 'oklch(0.987 0.026 102.212)',
        100 => 'oklch(0.973 0.071 103.193)',
        200 => 'oklch(0.945 0.129 101.54)',
        300 => 'oklch(0.905 0.182 98.111)',
        400 => 'oklch(0.852 0.199 91.936)',
        500 => 'oklch(0.795 0.184 86.047)',
        600 => 'oklch(0.681 0.162 75.834)',
        700 => 'oklch(0.554 0.135 66.442)',
        800 => 'oklch(0.476 0.114 61.907)',
        900 => 'oklch(0.421 0.095 57.708)',
        950 => 'oklch(0.286 0.066 53.813)',
    ];

    public const Lime = [
        50 => 'oklch(0.986 0.031 120.757)',
        100 => 'oklch(0.967 0.067 122.328)',
        200 => 'oklch(0.938 0.127 124.321)',
        300 => 'oklch(0.897 0.196 126.665)',
        400 => 'oklch(0.841 0.238 128.85)',
        500 => 'oklch(0.768 0.233 130.85)',
        600 => 'oklch(0.648 0.2 131.684)',
        700 => 'oklch(0.532 0.157 131.589)',
        800 => 'oklch(0.453 0.124 130.933)',
        900 => 'oklch(0.405 0.101 131.063)',
        950 => 'oklch(0.274 0.072 132.109)',
    ];

    public const Green = [
        50 => 'oklch(0.982 0.018 155.826)',
        100 => 'oklch(0.962 0.044 156.743)',
        200 => 'oklch(0.925 0.084 155.995)',
        300 => 'oklch(0.871 0.15 154.449)',
        400 => 'oklch(0.792 0.209 151.711)',
        500 => 'oklch(0.723 0.219 149.579)',
        600 => 'oklch(0.627 0.194 149.214)',
        700 => 'oklch(0.527 0.154 150.069)',
        800 => 'oklch(0.448 0.119 151.328)',
        900 => 'oklch(0.393 0.095 152.535)',
        950 => 'oklch(0.266 0.065 152.934)',
    ];

    public const Emerald = [
        50 => 'oklch(0.979 0.021 166.113)',
        100 => 'oklch(0.95 0.052 163.051)',
        200 => 'oklch(0.905 0.093 164.15)',
        300 => 'oklch(0.845 0.143 164.978)',
        400 => 'oklch(0.765 0.177 163.223)',
        500 => 'oklch(0.696 0.17 162.48)',
        600 => 'oklch(0.596 0.145 163.225)',
        700 => 'oklch(0.508 0.118 165.612)',
        800 => 'oklch(0.432 0.095 166.913)',
        900 => 'oklch(0.378 0.077 168.94)',
        950 => 'oklch(0.262 0.051 172.552)',
    ];

    public const Teal = [
        50 => 'oklch(0.984 0.014 180.72)',
        100 => 'oklch(0.953 0.051 180.801)',
        200 => 'oklch(0.91 0.096 180.426)',
        300 => 'oklch(0.855 0.138 181.071)',
        400 => 'oklch(0.777 0.152 181.912)',
        500 => 'oklch(0.704 0.14 182.503)',
        600 => 'oklch(0.6 0.118 184.704)',
        700 => 'oklch(0.511 0.096 186.391)',
        800 => 'oklch(0.437 0.078 188.216)',
        900 => 'oklch(0.386 0.063 188.416)',
        950 => 'oklch(0.277 0.046 192.524)',
    ];

    public const Cyan = [
        50 => 'oklch(0.984 0.019 200.873)',
        100 => 'oklch(0.956 0.045 203.388)',
        200 => 'oklch(0.917 0.08 205.041)',
        300 => 'oklch(0.865 0.127 207.078)',
        400 => 'oklch(0.789 0.154 211.53)',
        500 => 'oklch(0.715 0.143 215.221)',
        600 => 'oklch(0.609 0.126 221.723)',
        700 => 'oklch(0.52 0.105 223.128)',
        800 => 'oklch(0.45 0.085 224.283)',
        900 => 'oklch(0.398 0.07 227.392)',
        950 => 'oklch(0.302 0.056 229.695)',
    ];

    public const Sky = [
        50 => 'oklch(0.977 0.013 236.62)',
        100 => 'oklch(0.951 0.026 236.824)',
        200 => 'oklch(0.901 0.058 230.902)',
        300 => 'oklch(0.828 0.111 230.318)',
        400 => 'oklch(0.746 0.16 232.661)',
        500 => 'oklch(0.685 0.169 237.323)',
        600 => 'oklch(0.588 0.158 241.966)',
        700 => 'oklch(0.5 0.134 242.749)',
        800 => 'oklch(0.443 0.11 240.79)',
        900 => 'oklch(0.391 0.09 240.876)',
        950 => 'oklch(0.293 0.066 243.157)',
    ];

    public const Blue = [
        50 => 'oklch(0.97 0.014 254.604)',
        100 => 'oklch(0.932 0.032 255.585)',
        200 => 'oklch(0.882 0.059 254.128)',
        300 => 'oklch(0.809 0.105 251.813)',
        400 => 'oklch(0.707 0.165 254.624)',
        500 => 'oklch(0.623 0.214 259.815)',
        600 => 'oklch(0.546 0.245 262.881)',
        700 => 'oklch(0.488 0.243 264.376)',
        800 => 'oklch(0.424 0.199 265.638)',
        900 => 'oklch(0.379 0.146 265.522)',
        950 => 'oklch(0.282 0.091 267.935)',
    ];

    public const Indigo = [
        50 => 'oklch(0.962 0.018 272.314)',
        100 => 'oklch(0.93 0.034 272.788)',
        200 => 'oklch(0.87 0.065 274.039)',
        300 => 'oklch(0.785 0.115 274.713)',
        400 => 'oklch(0.673 0.182 276.935)',
        500 => 'oklch(0.585 0.233 277.117)',
        600 => 'oklch(0.511 0.262 276.966)',
        700 => 'oklch(0.457 0.24 277.023)',
        800 => 'oklch(0.398 0.195 277.366)',
        900 => 'oklch(0.359 0.144 278.697)',
        950 => 'oklch(0.257 0.09 281.288)',
    ];

    public const Violet = [
        50 => 'oklch(0.969 0.016 293.756)',
        100 => 'oklch(0.943 0.029 294.588)',
        200 => 'oklch(0.894 0.057 293.283)',
        300 => 'oklch(0.811 0.111 293.571)',
        400 => 'oklch(0.702 0.183 293.541)',
        500 => 'oklch(0.606 0.25 292.717)',
        600 => 'oklch(0.541 0.281 293.009)',
        700 => 'oklch(0.491 0.27 292.581)',
        800 => 'oklch(0.432 0.232 292.759)',
        900 => 'oklch(0.38 0.189 293.745)',
        950 => 'oklch(0.283 0.141 291.089)',
    ];

    public const Purple = [
        50 => 'oklch(0.977 0.014 308.299)',
        100 => 'oklch(0.946 0.033 307.174)',
        200 => 'oklch(0.902 0.063 306.703)',
        300 => 'oklch(0.827 0.119 306.383)',
        400 => 'oklch(0.714 0.203 305.504)',
        500 => 'oklch(0.627 0.265 303.9)',
        600 => 'oklch(0.558 0.288 302.321)',
        700 => 'oklch(0.496 0.265 301.924)',
        800 => 'oklch(0.438 0.218 303.724)',
        900 => 'oklch(0.381 0.176 304.987)',
        950 => 'oklch(0.291 0.149 302.717)',
    ];

    public const Fuchsia = [
        50 => 'oklch(0.977 0.017 320.058)',
        100 => 'oklch(0.952 0.037 318.852)',
        200 => 'oklch(0.903 0.076 319.62)',
        300 => 'oklch(0.833 0.145 321.434)',
        400 => 'oklch(0.74 0.238 322.16)',
        500 => 'oklch(0.667 0.295 322.15)',
        600 => 'oklch(0.591 0.293 322.896)',
        700 => 'oklch(0.518 0.253 323.949)',
        800 => 'oklch(0.452 0.211 324.591)',
        900 => 'oklch(0.401 0.17 325.612)',
        950 => 'oklch(0.293 0.136 325.661)',
    ];

    public const Pink = [
        50 => 'oklch(0.971 0.014 343.198)',
        100 => 'oklch(0.948 0.028 342.258)',
        200 => 'oklch(0.899 0.061 343.231)',
        300 => 'oklch(0.823 0.12 346.018)',
        400 => 'oklch(0.718 0.202 349.761)',
        500 => 'oklch(0.656 0.241 354.308)',
        600 => 'oklch(0.592 0.249 0.584)',
        700 => 'oklch(0.525 0.223 3.958)',
        800 => 'oklch(0.459 0.187 3.815)',
        900 => 'oklch(0.408 0.153 2.432)',
        950 => 'oklch(0.284 0.109 3.907)',
    ];

    public const Rose = [
        50 => 'oklch(0.969 0.015 12.422)',
        100 => 'oklch(0.941 0.03 12.58)',
        200 => 'oklch(0.892 0.058 10.001)',
        300 => 'oklch(0.81 0.117 11.638)',
        400 => 'oklch(0.712 0.194 13.428)',
        500 => 'oklch(0.645 0.246 16.439)',
        600 => 'oklch(0.586 0.253 17.585)',
        700 => 'oklch(0.514 0.222 16.935)',
        800 => 'oklch(0.455 0.188 13.697)',
        900 => 'oklch(0.41 0.159 10.272)',
        950 => 'oklch(0.271 0.105 12.094)',
    ];

    public static function convertToOklch(string $color): string
    {
        if (stripos($color, 'oklch(') === 0) {
            // CSS allows the lightness as a percentage, as in `oklch(63.7% 0.237 25.331)`.
            if (preg_match('/^oklch\(\s*([\d.]+)%\s+([\d.]+)\s+([\d.]+)/i', $color, $matches)) {
                return 'oklch(' . ($matches[1] / 100) . " {$matches[2]} {$matches[3]})";
            }

            return 'oklch(' . substr($color, 6);
        }

        if (stripos($color, 'rgb(') === 0 || stripos($color, 'rgba(') === 0 || str_starts_with($color, '#')) {
            [$red, $green, $blue] = sscanf(static::convertToRgb($color), 'rgb(%d, %d, %d)');
        } else {
            [$red, $green, $blue] = sscanf(str_replace(' ', '', $color), '%d,%d,%d');
        }

        // Normalize RGB values to between 0 and 1
        $red /= 255;
        $green /= 255;
        $blue /= 255;

        // Linearize RGB values
        $red = $red <= 0.04045 ? $red / 12.92 : (($red + 0.055) / 1.055) ** 2.4;
        $green = $green <= 0.04045 ? $green / 12.92 : (($green + 0.055) / 1.055) ** 2.4;
        $blue = $blue <= 0.04045 ? $blue / 12.92 : (($blue + 0.055) / 1.055) ** 2.4;

        // Convert to linear light values
        $long = 0.4122214708 * $red + 0.5363325363 * $green + 0.0514459929 * $blue;
        $medium = 0.2119034982 * $red + 0.6806995451 * $green + 0.1073969566 * $blue;
        $short = 0.0883024619 * $red + 0.2817188376 * $green + 0.6299787005 * $blue;

        // Apply the OKLab transformation
        $longCubeRoot = $long ** (1 / 3);
        $mediumCubeRoot = $medium ** (1 / 3);
        $shortCubeRoot = $short ** (1 / 3);

        $lightness = 0.2104542553 * $longCubeRoot + 0.793617785 * $mediumCubeRoot - 0.0040720468 * $shortCubeRoot;

        $colorOpponentA = 1.9779984951 * $longCubeRoot - 2.428592205 * $mediumCubeRoot + 0.4505937099 * $shortCubeRoot;
        $colorOpponentB = 0.0259040371 * $longCubeRoot + 0.7827717662 * $mediumCubeRoot - 0.808675766 * $shortCubeRoot;

        $chroma = sqrt($colorOpponentA * $colorOpponentA + $colorOpponentB * $colorOpponentB);
        $hue = atan2($colorOpponentB, $colorOpponentA); // In radians

        // Convert hue to degrees and ensure it's between 0 and 360
        $hue = rad2deg($hue);

        if ($hue < 0) {
            $hue += 360;
        }

        return 'oklch(' . round($lightness, 3) . ' ' . round($chroma, 3) . ' ' . round($hue, 3) . ')';
    }

    public static function convertToRgb(string $color): string
    {
        if (preg_match('/^rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)(?:\s*[,\/]\s*[\d.]+%?)?\s*\)$/i', $color, $matches)) {
            return "rgb({$matches[1]}, {$matches[2]}, {$matches[3]})";
        }

        if (str_starts_with($color, '#')) {
            if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])\z/i', $color, $matches)) {
                $color = "#{$matches[1]}{$matches[1]}{$matches[2]}{$matches[2]}{$matches[3]}{$matches[3]}";
            }

            [$red, $green, $blue] = sscanf($color, '#%02x%02x%02x');

            return "rgb({$red}, {$green}, {$blue})";
        }

        if (stripos($color, 'oklch(') !== 0) {
            return "rgb({$color})";
        }

        // Parse the OKLCH values, normalizing a percentage lightness and the function name's case
        [$lightness, $chroma, $hue] = sscanf(static::convertToOklch($color), 'oklch(%f %f %f)');

        // Convert hue to radians
        $hue = deg2rad($hue ?? 0);

        // Convert chroma to linear RGB
        $colorOpponentA = $chroma * cos($hue);
        $colorOpponentB = $chroma * sin($hue);

        $long = $lightness + 0.3963377774 * $colorOpponentA + 0.2158037573 * $colorOpponentB;
        $medium = $lightness - 0.1055613458 * $colorOpponentA - 0.0638541728 * $colorOpponentB;
        $short = $lightness - 0.0894841775 * $colorOpponentA - 1.2914855480 * $colorOpponentB;

        $long **= 3;
        $medium **= 3;
        $short **= 3;

        $red = 4.0767416621 * $long - 3.3077115913 * $medium + 0.2309699292 * $short;
        $green = -1.2684380046 * $long + 2.6097574011 * $medium - 0.3413193965 * $short;
        $blue = -0.0041960863 * $long - 0.7034186147 * $medium + 1.7076147010 * $short;

        // Convert linear RGB to sRGB
        $red = $red <= 0.0031308 ? 12.92 * $red : 1.055 * $red ** (1 / 2.4) - 0.055;
        $green = $green <= 0.0031308 ? 12.92 * $green : 1.055 * $green ** (1 / 2.4) - 0.055;
        $blue = $blue <= 0.0031308 ? 12.92 * $blue : 1.055 * $blue ** (1 / 2.4) - 0.055;

        // Convert to range between 0 and 255
        $red = round($red * 255);
        $green = round($green * 255);
        $blue = round($blue * 255);

        // Ensure values are in range between 0 and 255
        $red = max(0, min(255, $red));
        $green = max(0, min(255, $green));
        $blue = max(0, min(255, $blue));

        return "rgb({$red}, {$green}, {$blue})";
    }

    public static function convertToHex(string $color): string
    {
        if (str_starts_with($color, '#')) {
            return Str::lower($color);
        }

        $color = static::convertToRgb($color);

        [$red, $green, $blue] = sscanf($color, 'rgb(%d, %d, %d)');

        return sprintf('#%02x%02x%02x', $red, $green, $blue);
    }

    public static function calculateContrastRatio(string $color1, string $color2): float
    {
        $color1 = str_replace(' ', '', static::convertToRgb($color1));
        $color2 = str_replace(' ', '', static::convertToRgb($color2));

        [$red1, $green1, $blue1] = sscanf($color1, 'rgb(%d,%d,%d)');
        [$red2, $green2, $blue2] = sscanf($color2, 'rgb(%d,%d,%d)');

        $luminosity1 = 0.2126 * ($red1 / 255) ** 2.2 +
            0.7152 * ($green1 / 255) ** 2.2 +
            0.0722 * ($blue1 / 255) ** 2.2;

        $luminosity2 = 0.2126 * ($red2 / 255) ** 2.2 +
            0.7152 * ($green2 / 255) ** 2.2 +
            0.0722 * ($blue2 / 255) ** 2.2;

        $lighter = max($luminosity1, $luminosity2);
        $darker = min($luminosity1, $luminosity2);

        return ($lighter + 0.05) / ($darker + 0.05);
    }

    public static function isTextContrastRatioAccessible(string $color1, string $color2): bool
    {
        return static::calculateContrastRatio($color1, $color2) >= static::WCAG_AA_TEXT;
    }

    public static function isNonTextContrastRatioAccessible(string $color1, string $color2): bool
    {
        return static::calculateContrastRatio($color1, $color2) >= static::WCAG_AA_NON_TEXT;
    }

    /**
     * Find the first shade in `$palette` whose color has at least `$minRatio` contrast against
     * `$surface`. Iterates from the lightest shade to the darkest by default, or darkest-first if
     * `$shouldStartFromDarkest` is `true`. Shades outside `[$minShade, $maxShade]` are skipped. Returns `null`
     * if no shade satisfies the constraints.
     *
     * @param  array<int, string>  $palette
     */
    public static function findShade(
        array $palette,
        string $surface,
        float $minRatio = self::WCAG_AA_TEXT,
        ?int $maxShade = null,
        ?int $minShade = null,
        bool $shouldStartFromDarkest = false,
    ): ?int {
        $shouldStartFromDarkest ? krsort($palette) : ksort($palette);

        foreach ($palette as $shade => $value) {
            if (($maxShade !== null) && ($shade > $maxShade)) {
                continue;
            }

            if (($minShade !== null) && ($shade < $minShade)) {
                continue;
            }

            if (static::calculateContrastRatio($surface, $value) >= $minRatio) {
                return $shade;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    public static function generateV3Palette(string $color): array
    {
        $color = str_replace(' ', '', static::convertToRgb($color));
        [$baseRed, $baseGreen, $baseBlue] = sscanf($color, 'rgb(%d,%d,%d)');

        $colors = [];

        $intensityMap = [
            50 => 0.95,
            100 => 0.9,
            200 => 0.75,
            300 => 0.6,
            400 => 0.3,
            500 => 1.0,
            600 => 0.9,
            700 => 0.75,
            800 => 0.6,
            900 => 0.49,
            950 => 0.3,
        ];

        foreach ($intensityMap as $shade => $intensity) {
            if ($shade < 500) {
                $red = ((255 - $baseRed) * $intensity) + $baseRed;
                $green = ((255 - $baseGreen) * $intensity) + $baseGreen;
                $blue = ((255 - $baseBlue) * $intensity) + $baseBlue;
            } else {
                $red = $baseRed * $intensity;
                $green = $baseGreen * $intensity;
                $blue = $baseBlue * $intensity;
            }

            $colors[$shade] = static::convertToOklch(sprintf('%s, %s, %s', round($red), round($green), round($blue)));
        }

        return $colors;
    }

    /**
     * @return array<int, string>
     */
    public static function hex(string $color): array
    {
        return static::generatePalette($color);
    }

    /**
     * @return array<int, string>
     */
    public static function rgb(string $color): array
    {
        return static::generatePalette($color);
    }

    /**
     * @return array<int, string>
     */
    public static function generatePalette(string $color): array
    {
        $color = static::convertToOklch($color);

        [, $chroma, $hue] = sscanf($color, 'oklch(%f %f %f)');

        $isAchromatic = $chroma < 0.03;

        return array_map(
            fn (array $constants): string => "oklch({$constants[0]} " . ($isAchromatic ? '0' : $constants[1]) . " {$hue})",
            [
                50 => [0.97717647058824, 0.01395454545455],
                100 => [0.95035294117647, 0.03272727272727],
                200 => [0.90547058823529, 0.06318181818182],
                300 => [0.84047058823529, 0.10604545454546],
                400 => [0.75352941176471, 0.15027272727273],
                500 => [0.68270588235294, 0.17009090909091],
                600 => [0.59782352941176, 0.16913636363636],
                700 => [0.51494117647059, 0.14940909090909],
                800 => [0.44611764705882, 0.12331818181818],
                900 => [0.39458823529412, 0.09963636363636],
                950 => [0.27788235294118, 0.07136363636364],
            ],
        );
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function all(): array
    {
        return [
            'slate' => static::Slate,
            'gray' => static::Gray,
            'zinc' => static::Zinc,
            'neutral' => static::Neutral,
            'stone' => static::Stone,
            'mauve' => static::Mauve,
            'olive' => static::Olive,
            'mist' => static::Mist,
            'taupe' => static::Taupe,
            'red' => static::Red,
            'orange' => static::Orange,
            'amber' => static::Amber,
            'yellow' => static::Yellow,
            'lime' => static::Lime,
            'green' => static::Green,
            'emerald' => static::Emerald,
            'teal' => static::Teal,
            'cyan' => static::Cyan,
            'sky' => static::Sky,
            'blue' => static::Blue,
            'indigo' => static::Indigo,
            'violet' => static::Violet,
            'purple' => static::Purple,
            'fuchsia' => static::Fuchsia,
            'pink' => static::Pink,
            'rose' => static::Rose,
        ];
    }

    public static function isLight(string $color): bool
    {
        $color = static::convertToOklch($color);

        [$lightness] = sscanf($color, 'oklch(%f %f %f)');

        return $lightness >= 0.65;
    }
}
