<!DOCTYPE html>
<html lang="en">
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
        @viteReactRefresh
        @if (isset($filament))
            @vite([$filament['theme'], 'resources/js/app.tsx', $filament['page']])
        @else
            @vite(['resources/css/app.css', 'resources/js/app.tsx'])
        @endif
        @inertiaHead
    </head>
    <body>
        @inertia
    </body>
</html>
