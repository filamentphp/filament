<?php

namespace Filament;

use Illuminate\Foundation\Vite as LaravelVite;
use Illuminate\Support\HtmlString;

class Vite
{
    /**
     * @param  array{theme: string, page: string, themeMode?: array{panel: string, mode: string, switcher: bool}} | null  $filament
     * @param  list<string>  $appStyles
     */
    public function render(?array $filament, string $entryPoint, array $appStyles = []): HtmlString
    {
        $entryPoints = $filament === null
            ? [...$appStyles, $entryPoint]
            : [$filament['theme'], $entryPoint, $filament['page']];

        $vite = app(LaravelVite::class);
        $themeMode = isset($filament['themeMode']) ? $this->renderThemeModeScript($filament['themeMode'], $vite->cspNonce()) : '';

        return new HtmlString($themeMode . $vite->reactRefresh() . $vite(array_values(array_unique($entryPoints))));
    }

    /**
     * Applies the panel's appearance before the first paint, and again when the operating system's appearance changes.
     *
     * @param  array{panel: string, mode: string, switcher: bool}  $themeMode
     */
    protected function renderThemeModeScript(array $themeMode, ?string $nonce): string
    {
        $nonce = $nonce === null ? '' : ' nonce="' . e($nonce) . '"';
        $configuration = json_encode($themeMode, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);

        return <<<HTML
            <script{$nonce}>
                (({ panel, mode, switcher }) => {
                    const key = 'filament:theme:' + JSON.stringify([panel])
                    const query = matchMedia('(prefers-color-scheme: dark)')
                    const apply = () => {
                        let current = mode
                        if (switcher) {
                            try {
                                const stored = localStorage.getItem(key)
                                if (['light', 'dark', 'system'].includes(stored)) current = stored
                            } catch {}
                        }
                        document.documentElement.classList.toggle('dark', current === 'dark' || (current === 'system' && query.matches))
                    }
                    apply()
                    query.addEventListener('change', apply)
                })({$configuration})
            </script>

            HTML;
    }
}
