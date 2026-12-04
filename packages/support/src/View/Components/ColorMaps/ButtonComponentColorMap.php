<?php

namespace Filament\Support\View\Components\ColorMaps;

use Filament\Support\Colors\Color;
use LogicException;

class ButtonComponentColorMap
{
    /**
     * @var array<int, string>
     */
    protected array $palette;

    protected float $minContrastRatio = Color::WCAG_AA_TEXT;

    /**
     * @var list<array{bg: int, hover: int, alternateHover: int|null}>
     */
    protected array $lightBackgrounds = [];

    /**
     * @var list<array{bg: int, hover: int, alternateHover: int|null}>
     */
    protected array $darkBackgrounds = [];

    /**
     * @param  array<int, string>  $palette
     */
    final public function __construct(array $palette)
    {
        ksort($palette);

        $this->palette = $palette;
    }

    /**
     * @param  array<int, string>  $palette
     */
    public static function make(array $palette): static
    {
        return new static($palette);
    }

    public function minContrastRatio(float $ratio): static
    {
        $this->minContrastRatio = $ratio;

        return $this;
    }

    /**
     * Add a candidate `(background, hover, alternateHover?)` triplet for light mode. Each call appends
     * a candidate; the resolver evaluates them in the order added.
     *
     * `$alternateHover` is consulted whenever the main `$hover` isn't a good match — either
     * because it doesn't produce light text alongside a vibrant `$background`, or because its
     * lightness disagrees with `$background`'s in the fallback case.
     *
     * The last candidate added serves as the guaranteed fallback for palettes where no
     * candidate produces light text on its `$background` — pale colors like yellow.
     */
    public function lightBackground(int $background, int $hover, ?int $alternateHover = null): static
    {
        $this->lightBackgrounds[] = ['bg' => $background, 'hover' => $hover, 'alternateHover' => $alternateHover];

        return $this;
    }

    /**
     * Add a candidate `(background, hover, alternateHover?)` triplet for dark mode. Each call appends
     * a candidate; the resolver evaluates them in the order added using the same two-pass
     * algorithm as `lightBackground()`.
     */
    public function darkBackground(int $background, int $hover, ?int $alternateHover = null): static
    {
        $this->darkBackgrounds[] = ['bg' => $background, 'hover' => $hover, 'alternateHover' => $alternateHover];

        return $this;
    }

    /**
     * @return array<string, int>
     */
    public function get(): array
    {
        if (empty($this->lightBackgrounds)) {
            throw new LogicException('At least one `lightBackground()` candidate must be configured before calling `get()`.');
        }

        if (empty($this->darkBackgrounds)) {
            throw new LogicException('At least one `darkBackground()` candidate must be configured before calling `get()`.');
        }

        $textForBackground = $this->resolveTextForEachBackground();

        $textLightness = $this->probeTextLightness($textForBackground);

        [$background, $hoverBackground] = $this->pickBackgroundShades($textLightness, $this->lightBackgrounds);
        [$darkBackground, $darkHoverBackground] = $this->pickBackgroundShades($textLightness, $this->darkBackgrounds);

        return [
            'bg' => $background,
            'hover:bg' => $hoverBackground,
            'dark:bg' => $darkBackground,
            'dark:hover:bg' => $darkHoverBackground,
            'text' => $textForBackground[$background] ?? 0,
            'hover:text' => $textForBackground[$hoverBackground] ?? 0,
            'dark:text' => $textForBackground[$darkBackground] ?? 0,
            'dark:hover:text' => $textForBackground[$darkHoverBackground] ?? 0,
        ];
    }

    /**
     * For each background shade in the palette, find the best text shade. Walks dark→light
     * looking for a dark text first (>= 800), then tries shade 50 as a light fallback. Returns
     * 0 (white) when nothing else qualifies.
     *
     * @return array<int, int>
     */
    protected function resolveTextForEachBackground(): array
    {
        $textForBackground = [];

        $shades = array_keys($this->palette);

        // The lightest shade is never a dark text candidate. A candidate rejected for one background is
        // not tried again for the darker ones, so the index only moves forward and the loop stays linear.
        $darkTextShadeIndex = 1;

        $isFallbackAccessibleOnDarkerShades = true;

        foreach ($shades as $backgroundShade) {
            while (array_key_exists($darkTextShadeIndex, $shades)) {
                $darkTextShade = $shades[$darkTextShadeIndex];

                if (
                    ($darkTextShade >= 800) &&
                    (Color::calculateContrastRatio($this->palette[$backgroundShade], $this->palette[$darkTextShade]) >= $this->minContrastRatio)
                ) {
                    $textForBackground[$backgroundShade] = $darkTextShade;

                    continue 2;
                }

                $darkTextShadeIndex++;
            }

            if (
                $isFallbackAccessibleOnDarkerShades &&
                array_key_exists(50, $this->palette)
            ) {
                if (Color::calculateContrastRatio($this->palette[$backgroundShade], $this->palette[50]) >= $this->minContrastRatio) {
                    $textForBackground[$backgroundShade] = 50;

                    continue;
                }

                $isFallbackAccessibleOnDarkerShades = false;
            }

            $textForBackground[$backgroundShade] = 0;
        }

        return $textForBackground;
    }

    /**
     * @param  array<int, int>  $textForBackground
     * @return array<int, bool>
     */
    protected function probeTextLightness(array $textForBackground): array
    {
        $shades = [];

        foreach ([...$this->lightBackgrounds, ...$this->darkBackgrounds] as $candidate) {
            $shades[] = $candidate['bg'];
            $shades[] = $candidate['hover'];

            if ($candidate['alternateHover'] !== null) {
                $shades[] = $candidate['alternateHover'];
            }
        }

        $lightness = [];

        foreach (array_unique($shades) as $shade) {
            $textShade = $textForBackground[$shade] ?? 0;

            $lightness[$shade] = ($textShade === 0) || Color::isLight($this->palette[$textShade] ?? 'oklch(1 0 0)');
        }

        return $lightness;
    }

    /**
     * Two-pass selection over an ordered list of background candidates. Pass 1 prefers
     * candidates whose `bg` produces light text and tries `hover` then `alternateHover`.
     * Pass 2 takes the last candidate as guaranteed fallback with smart-hover selection
     * (consistency-based pick between `hover` and `alternateHover`).
     *
     * @param  array<int, bool>  $textLightness
     * @param  list<array{bg: int, hover: int, alternateHover: int|null}>  $candidates
     * @return array{int, int}
     */
    protected function pickBackgroundShades(array $textLightness, array $candidates): array
    {
        foreach ($candidates as $candidate) {
            if (! ($textLightness[$candidate['bg']] ?? false)) {
                continue;
            }

            if ($textLightness[$candidate['hover']] ?? false) {
                return [$candidate['bg'], $candidate['hover']];
            }

            if (($candidate['alternateHover'] !== null) && ($textLightness[$candidate['alternateHover']] ?? false)) {
                return [$candidate['bg'], $candidate['alternateHover']];
            }
        }

        $fallback = end($candidates);

        $hover = (($textLightness[$fallback['bg']] ?? false) === ($textLightness[$fallback['hover']] ?? false))
            ? $fallback['hover']
            : ($fallback['alternateHover'] ?? $fallback['hover']);

        return [$fallback['bg'], $hover];
    }
}
