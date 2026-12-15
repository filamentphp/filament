<?php

namespace Filament;

use Filament\Http\MethodController;
use Filament\Http\PageController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;

class Panel
{
    protected string $path;

    protected string $brandName;

    protected string $viteTheme = 'node_modules/@filament-hq/ui/core/theme.css';

    protected string $middlewareGroup = 'web';

    /** @var list<string> */
    protected array $middleware = [];

    /** @var list<Page> */
    protected array $pages;

    public function __construct(protected string $id)
    {
        $this->path = '/' . trim($id, '/');
        $this->brandName = $id;
        $this->pages = [Page::make('dashboard')->title('Dashboard')];
    }

    public static function make(string $id): static
    {
        return app(static::class, ['id' => $id]);
    }

    public function path(string $path): static
    {
        $this->path = '/' . trim($path, '/');

        return $this;
    }

    public function brandName(string $brandName): static
    {
        $this->brandName = $brandName;

        return $this;
    }

    public function viteTheme(string $path): static
    {
        $this->viteTheme = $path;

        return $this;
    }

    public function middlewareGroup(string $middlewareGroup): static
    {
        $this->middlewareGroup = $middlewareGroup;

        return $this;
    }

    /** @param list<string> $middleware */
    public function middleware(array $middleware): static
    {
        $this->middleware = [...$this->middleware, ...$middleware];

        return $this;
    }

    /** @param list<Page | class-string<Page>> $pages */
    public function pages(array $pages): static
    {
        $this->pages = array_map(static fn (Page | string $page): Page => is_string($page) ? app($page) : $page, $pages);

        return $this;
    }

    public function register(): void
    {
        if (app()->bound('filament.panels.' . $this->id)) {
            throw new LogicException("More than one panel has the ID [{$this->id}]. Give one of them another ID.");
        }

        $slugs = [];

        foreach ($this->pages as $page) {
            if (isset($slugs[$page->getSlug()])) {
                throw new LogicException("Panel [{$this->id}] has more than one page with the slug [{$page->getSlug()}].");
            }

            $slugs[$page->getSlug()] = true;
            $page->validate();
        }

        app()->instance('filament.panels.' . $this->id, $this);

        if (app()->routesAreCached()) {
            return;
        }

        Route::middleware([$this->middlewareGroup, ...$this->middleware])
            ->name('filament.' . $this->id)
            ->group(function (): void {
                if ($this->pages !== []) {
                    $first = $this->url($this->pages[0]);
                    Route::get($this->path, static fn (): RedirectResponse => app(RedirectResponse::class, ['url' => $first]))->name('');
                }

                foreach ($this->pages as $page) {
                    Route::get($this->url($page), PageController::class)
                        ->defaults('filamentPanel', $this->id)
                        ->defaults('filamentPage', $page->getSlug())
                        ->name('.pages.' . $page->getSlug());

                    Route::post($this->url($page), MethodController::class)
                        ->defaults('filamentPanel', $this->id)
                        ->defaults('filamentPage', $page->getSlug())
                        ->name('.pages.' . $page->getSlug() . '.methods');
                }
            });
    }

    public function render(Request $request, string $slug): Response
    {
        foreach ($this->pages as $page) {
            if ($page->getSlug() !== $slug) {
                continue;
            }

            $methodsUrl = $this->url($page);

            if (($queryString = $request->getQueryString()) !== null) {
                $methodsUrl .= '?' . $queryString;
            }

            return Inertia::render('filament/Page', [
                'panel' => $this->getProps($page),
                'page' => $page->getProps(app(Context::class, ['request' => $request]), $methodsUrl),
            ])->withViewData('filament', [
                'theme' => $this->viteTheme,
                'page' => 'node_modules/@filament-hq/ui/react/pages/page.tsx',
            ]);
        }

        abort(404);
    }

    protected function url(Page $page): string
    {
        return rtrim($this->path, '/') . '/' . $page->getSlug();
    }

    public function getPage(string $slug): Page
    {
        foreach ($this->pages as $page) {
            if ($page->getSlug() === $slug) {
                return $page;
            }
        }

        abort(404);
    }

    /** @return array{id: string, path: string, brandName: string, navigation: list<array{label: string, url: string, active: bool}>, icons?: array<string, string>} */
    public function getProps(Page $current): array
    {
        $icons = FilamentIcon::getIcons();

        return [
            'id' => $this->id,
            'path' => $this->path,
            'brandName' => $this->brandName,
            'navigation' => array_map(fn (Page $page): array => [
                'label' => $page->getTitle(),
                'url' => $this->url($page),
                'active' => $page === $current,
            ], $this->pages),
            ...($icons === [] ? [] : ['icons' => $icons]),
        ];
    }
}
