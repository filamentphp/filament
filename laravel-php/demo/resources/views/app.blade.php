<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ __('filament-panels::layout.direction') === 'rtl' ? 'rtl' : 'ltr' }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <script>
            (() => {
                const query = matchMedia('(prefers-color-scheme: dark)')
                const apply = () => document.documentElement.classList.toggle('dark', query.matches)

                apply()
                query.addEventListener('change', apply)
            })()
        </script>
        @filamentVite('resources/js/app.tsx', appStyles: ['resources/css/app.css'])
        @inertiaHead
    </head>
    <body>
        @inertia
    </body>
</html>
