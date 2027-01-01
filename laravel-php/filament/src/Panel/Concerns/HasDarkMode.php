<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Context;
use Filament\ThemeMode;
use LogicException;

trait HasDarkMode
{
    protected bool | Closure $hasDarkMode = true;

    protected bool | Closure $isDarkModeForced = false;

    protected bool | Closure $hasThemeSwitcher = true;

    protected ThemeMode | Closure $defaultThemeMode = ThemeMode::System;

    public function darkMode(bool | Closure $condition = true, bool | Closure $isForced = false): static
    {
        $this->hasDarkMode = $condition;
        $this->isDarkModeForced = $isForced;

        return $this;
    }

    public function themeSwitcher(bool | Closure $condition = true): static
    {
        $this->hasThemeSwitcher = $condition;

        return $this;
    }

    public function defaultThemeMode(ThemeMode | Closure $mode): static
    {
        $this->defaultThemeMode = $mode;

        return $this;
    }

    public function hasDarkMode(): bool
    {
        return app(Context::class)->evaluateBoolean($this->hasDarkMode);
    }

    public function isDarkModeForced(): bool
    {
        return app(Context::class)->evaluateBoolean($this->isDarkModeForced);
    }

    public function hasThemeSwitcher(): bool
    {
        return app(Context::class)->evaluateBoolean($this->hasThemeSwitcher);
    }

    public function getDefaultThemeMode(): ThemeMode
    {
        $mode = app(Context::class)->evaluate($this->defaultThemeMode);

        return $mode instanceof ThemeMode ? $mode : throw new LogicException('The default theme mode must be a `ThemeMode`.');
    }

    /**
     * The appearance the browser applies before the first paint, and whether people may change it.
     *
     * @return array{mode: ThemeMode, switcher: bool}
     */
    protected function resolveThemeMode(): array
    {
        if (! $this->hasDarkMode()) {
            return ['mode' => ThemeMode::Light, 'switcher' => false];
        }

        if ($this->isDarkModeForced()) {
            return ['mode' => ThemeMode::Dark, 'switcher' => false];
        }

        // The switcher lives in the user menu, so a panel without one leaves only the default.
        return ['mode' => $this->getDefaultThemeMode(), 'switcher' => $this->hasThemeSwitcher() && $this->hasUserMenu()];
    }
}
