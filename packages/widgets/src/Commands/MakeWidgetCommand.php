<?php

namespace Filament\Widgets\Commands;

use Filament\Panel;
use Filament\Support\Commands\Concerns\CanAskForLivewireComponentLocation;
use Filament\Support\Commands\Concerns\CanAskForResource;
use Filament\Support\Commands\Concerns\CanAskForViewLocation;
use Filament\Support\Commands\Concerns\CanConfigureVite;
use Filament\Support\Commands\Concerns\CanManageJavaScriptPackages;
use Filament\Support\Commands\Concerns\CanManipulateFiles;
use Filament\Support\Commands\Concerns\HasCluster;
use Filament\Support\Commands\Concerns\HasPanel;
use Filament\Support\Commands\Concerns\HasResourcesLocation;
use Filament\Support\Commands\Exceptions\FailureCommandOutput;
use Filament\Support\Commands\FileGenerators\Concerns\CanCheckFileGenerationFlags;
use Filament\Support\Facades\FilamentCli;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Commands\FileGenerators\ChartWidgetClassGenerator;
use Filament\Widgets\Commands\FileGenerators\CustomWidgetClassGenerator;
use Filament\Widgets\Commands\FileGenerators\StatsOverviewWidgetClassGenerator;
use Filament\Widgets\Commands\FileGenerators\TableWidgetClassGenerator;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\TableWidget;
use Filament\Widgets\Widget;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use ReflectionClass;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

use function Filament\Support\discover_app_classes;
use function Filament\Support\is_path_within_vendor_directory;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\search;
use function Laravel\Prompts\select;
use function Laravel\Prompts\suggest;
use function Laravel\Prompts\text;

#[AsCommand(name: 'make:filament-widget', aliases: [
    'filament:make-widget',
    'filament:widget',
])]
class MakeWidgetCommand extends Command
{
    use CanAskForLivewireComponentLocation;
    use CanAskForResource;
    use CanAskForViewLocation;
    use CanCheckFileGenerationFlags;
    use CanConfigureVite;
    use CanManageJavaScriptPackages;
    use CanManipulateFiles;
    use HasCluster;
    use HasPanel;
    use HasResourcesLocation;

    protected $description = 'Create a new Filament widget class';

    protected $name = 'make:filament-widget';

    /**
     * @var array<string>
     */
    protected $aliases = [
        'filament:make-widget',
        'filament:widget',
    ];

    /**
     * @var class-string
     */
    protected string $fqn;

    protected string $fqnEnd;

    protected ?string $view = null;

    protected ?string $viewPath = null;

    protected bool $hasResource;

    /**
     * @var ?class-string
     */
    protected ?string $resourceFqn = null;

    /**
     * @var class-string<Widget> | null
     */
    protected ?string $type = null;

    protected string $widgetsNamespace;

    protected string $widgetsDirectory;

    protected ?string $livewireComponentNamespace = null;

    protected ?string $livewireComponentViewNamespace = null;

    protected ?string $framework = null;

    protected bool $isTypeScript = false;

    protected string $renderer;

    /** @var array<string, string> */
    protected array $rendererFiles = [];

    protected Filesystem $filesystem;

    /**
     * @return array<InputArgument>
     */
    protected function getArguments(): array
    {
        return [
            new InputArgument(
                name: 'name',
                mode: InputArgument::OPTIONAL,
                description: 'The name of the widget to generate, optionally prefixed with directories',
            ),
        ];
    }

    /**
     * @return array<InputOption>
     */
    protected function getOptions(): array
    {
        return [
            new InputOption('js', mode: InputOption::VALUE_NONE, description: 'Generate a framework-free JavaScript widget'),
            new InputOption('react', mode: InputOption::VALUE_NONE, description: 'Generate a React widget'),
            new InputOption('vue', mode: InputOption::VALUE_NONE, description: 'Generate a Vue widget'),
            new InputOption('svelte', mode: InputOption::VALUE_NONE, description: 'Generate a Svelte 5 widget'),
            new InputOption('typescript', mode: InputOption::VALUE_NONE, description: 'Generate a typed JavaScript widget'),
            new InputOption('ts', mode: InputOption::VALUE_NONE, description: 'Alias for --typescript'),
            new InputOption('pm', mode: InputOption::VALUE_REQUIRED, description: 'The package manager to use (npm, yarn)'),
            new InputOption('skip-install', mode: InputOption::VALUE_NONE, description: 'Do not install JavaScript dependencies'),
            new InputOption('skip-build', mode: InputOption::VALUE_NONE, description: 'Do not offer to compile assets'),
            new InputOption(
                name: 'chart',
                shortcut: 'C',
                mode: InputOption::VALUE_NONE,
                description: 'Create a chart widget',
            ),
            new InputOption(
                name: 'cluster',
                mode: InputOption::VALUE_OPTIONAL,
                description: 'The cluster that the resource belongs to',
            ),
            new InputOption(
                name: 'panel',
                mode: InputOption::VALUE_REQUIRED,
                description: 'The panel to create the widget in',
            ),
            new InputOption(
                name: 'resource',
                shortcut: 'R',
                mode: InputOption::VALUE_OPTIONAL,
                description: 'The resource to create the widget in',
            ),
            new InputOption(
                name: 'resource-namespace',
                mode: InputOption::VALUE_OPTIONAL,
                description: 'The namespace of the resource class, such as [' . app()->getNamespace() . 'Filament\\Resources]',
            ),
            new InputOption(
                name: 'stats-overview',
                shortcut: 'S',
                mode: InputOption::VALUE_NONE,
                description: 'Create a stats overview widget',
            ),
            new InputOption(
                name: 'table',
                shortcut: 'T',
                mode: InputOption::VALUE_NONE,
                description: 'Create a table widget',
            ),
            new InputOption(
                name: 'force',
                shortcut: 'F',
                mode: InputOption::VALUE_NONE,
                description: 'Overwrite the contents of the files if they already exist',
            ),
        ];
    }

    public function handle(Filesystem $filesystem): int
    {
        $this->filesystem = $filesystem;

        try {
            $frameworks = array_values(array_filter(['js', 'react', 'vue', 'svelte'], fn (string $framework): bool => (bool) $this->option($framework)));

            if (count($frameworks) > 1) {
                $this->components->error('Only one of --js, --react, --vue, or --svelte may be specified.');

                return static::FAILURE;
            }
            $this->framework = $frameworks[0] ?? null;
            $framework = $frameworks[0] ?? null;
            $this->isTypeScript = $this->option('typescript') || $this->option('ts');
            $this->rendererFiles = [];

            if ($this->isTypeScript && ! $framework) {
                $this->components->error('Use --typescript or --ts with --js, --react, --vue, or --svelte.');

                return static::FAILURE;
            }

            if ($framework && ($this->option('chart') || $this->option('stats-overview') || $this->option('table'))) {
                $this->components->error('JavaScript renderer options cannot be combined with --chart, --stats-overview, or --table.');

                return static::FAILURE;
            }

            $this->configureFqnEnd();
            $this->configureType();
            $this->configurePanel(
                question: 'Which panel would you like to create this widget in?',
                initialQuestion: 'Would you like to create this widget in a panel?',
            );
            $this->configureHasResource();
            $this->configureCluster();
            $this->configureResource();
            $this->configureWidgetsLocation();

            $this->configureLocation();

            $this->createCustomWidget();
            $this->createChartWidget();
            $this->createStatsOverviewWidget();
            $this->createTableWidget();
            $this->createView();
        } catch (FailureCommandOutput) {
            return static::FAILURE;
        }

        $this->components->info("Filament widget [{$this->fqn}] created successfully.");

        if (filled($this->resourceFqn)) {
            $this->components->info("Make sure to register the widget in [{$this->resourceFqn}::getWidgets()], and add it to a page in the resource.");
        } elseif ($this->panel instanceof Panel && empty($this->panel->getWidgetNamespaces())) {
            $this->components->info('Make sure to register the widget with [widgets()] or discover it with [discoverWidgets()] in the panel service provider.');
        }

        if ($this->framework) {
            $pendingActions = [];

            if ($this->isTypeScript && ! $this->configureJavaScriptRendererTypeScript(
                '@filament/widgets/js-widget',
                'vendor/filament/widgets/resources/js/types/js-widget.d.ts',
            )) {
                $pendingActions[] = 'Configure the @filament/widgets/js-widget type alias in tsconfig.json: https://filamentphp.com/docs/5.x/widgets/custom-widgets#typing-renderers';
            }

            if (! $this->registerViteInput($this->renderer)) {
                $pendingActions[] = "Add [{$this->renderer}] to the Laravel plugin's input array in your Vite config.";
            }

            if (! $this->configureJavaScriptRendererVite($this->framework)) {
                $pendingActions[] = "Configure Vite to compile {$this->framework} and preserve the renderer's default export: https://filamentphp.com/docs/5.x/advanced/assets#building-lazy-loaded-es-modules";
            }

            if (filled($pendingActions)) {
                $this->components->warn('Action is required to complete the widget setup:');
                $this->components->bulletList($pendingActions);
            }

            if (! glob(base_path('vite.config.*s'))) {
                return static::SUCCESS;
            }

            return $this->buildJavaScriptAssets('widget') ? static::SUCCESS : static::FAILURE;
        }

        return static::SUCCESS;
    }

    protected function configureFqnEnd(): void
    {
        $this->fqnEnd = (string) str($this->argument('name') ?? text(
            label: 'What is the widget name?',
            placeholder: 'BlogPostsChart',
            required: true,
        ))
            ->trim('/')
            ->trim('\\')
            ->trim(' ')
            ->studly()
            ->replace('/', '\\');
    }

    protected function configureType(): void
    {
        $this->type = match (true) {
            filled($this->framework) => Widget::class,
            boolval($this->option('chart')) => ChartWidget::class,
            boolval($this->option('stats-overview')) => StatsOverviewWidget::class,
            boolval($this->option('table')) => TableWidget::class,
            default => null,
        } ?? select(
            label: 'Which type of widget would you like to create?',
            options: [
                Widget::class => 'Custom',
                ChartWidget::class => 'Chart',
                StatsOverviewWidget::class => 'Stats overview',
                TableWidget::class => 'Table',
            ],
            default: $this->input->isInteractive() ? null : Widget::class,
        );
    }

    protected function configureHasResource(): void
    {
        if (! $this->panel instanceof Panel) {
            $this->hasResource = false;

            return;
        }

        $this->hasResource = $this->option('resource') || confirm(
            label: 'Would you like to create this widget in a resource?',
            default: false,
        );
    }

    protected function configureCluster(): void
    {
        if (! $this->hasResource) {
            return;
        }

        $this->configureClusterFqn(
            initialQuestion: 'Is the resource in a cluster?',
            question: 'Which cluster is the resource in?',
        );

        if (blank($this->clusterFqn)) {
            return;
        }

        $this->configureClusterResourcesLocation();
    }

    protected function configureResource(): void
    {
        if (! $this->hasResource) {
            return;
        }

        $this->configureResourcesLocation(question: 'Which namespace would you like to search for resources in?');

        $this->resourceFqn = $this->askForResource(
            question: 'Which resource would you like to create this widget in?',
            initialResource: $this->option('resource'),
        );

        $pluralResourceBasenameBeforeResource = (string) str($this->resourceFqn)
            ->classBasename()
            ->beforeLast('Resource')
            ->plural();

        $resourceNamespacePartBeforeBasename = (string) str($this->resourceFqn)
            ->beforeLast('\\')
            ->classBasename();

        if ($pluralResourceBasenameBeforeResource === $resourceNamespacePartBeforeBasename) {
            $this->widgetsNamespace = (string) str($this->resourceFqn)
                ->beforeLast('\\')
                ->append('\\Widgets');
            $this->widgetsDirectory = (string) str((new ReflectionClass($this->resourceFqn))->getFileName())
                ->beforeLast(DIRECTORY_SEPARATOR)
                ->append('/Widgets');

            return;
        }

        $this->widgetsNamespace = "{$this->resourceFqn}\\Widgets";
        $this->widgetsDirectory = (string) str((new ReflectionClass($this->resourceFqn))->getFileName())
            ->beforeLast('.')
            ->append('/Widgets');
    }

    protected function configureWidgetsLocation(): void
    {
        if (filled($this->resourceFqn)) {
            return;
        }

        if (! $this->panel instanceof Panel) {
            [
                $this->widgetsNamespace,
                $this->widgetsDirectory,
                $this->livewireComponentViewNamespace,
            ] = $this->askForLivewireComponentLocation(
                question: 'Where would you like to create the widget?',
            );
            $this->livewireComponentNamespace = $this->widgetsNamespace;

            return;
        }

        $directories = $this->panel->getWidgetDirectories();
        $namespaces = $this->panel->getWidgetNamespaces();

        foreach ($directories as $index => $directory) {
            if (is_path_within_vendor_directory($directory, base_path())) {
                unset($directories[$index]);
                unset($namespaces[$index]);
            }
        }

        if (count($namespaces) < 2) {
            $this->widgetsNamespace = (Arr::first($namespaces) ?? app()->getNamespace() . 'Filament\\Widgets');
            $this->widgetsDirectory = (Arr::first($directories) ?? app_path('Filament/Widgets/'));

            return;
        }

        $keyedNamespaces = array_combine(
            $namespaces,
            $namespaces,
        );

        $this->widgetsNamespace = search(
            label: 'Which namespace would you like to create this widget in?',
            options: function (?string $search) use ($keyedNamespaces): array {
                if (blank($search)) {
                    return $keyedNamespaces;
                }

                $search = str($search)->trim()->replace(['\\', '/'], '');

                return array_filter($keyedNamespaces, fn (string $namespace): bool => str($namespace)->replace(['\\', '/'], '')->contains($search, ignoreCase: true));
            },
        );
        $this->widgetsDirectory = $directories[array_search($this->widgetsNamespace, $namespaces, true)];
    }

    protected function configureLocation(): void
    {
        $this->fqn = $this->widgetsNamespace . '\\' . $this->fqnEnd;

        if ($this->framework) {
            $this->configureRendererLocation();

            return;
        }

        if ($this->type === Widget::class) {
            $componentLocations = FilamentCli::getLivewireComponentLocations();

            $matchingComponentLocationNamespaces = collect($componentLocations)
                ->keys()
                ->filter(fn (string $namespace): bool => str($this->fqn)->startsWith("{$namespace}\\"));

            if (count($matchingComponentLocationNamespaces) === 1) {
                $this->livewireComponentNamespace = Arr::first($matchingComponentLocationNamespaces);
                $this->livewireComponentViewNamespace = $componentLocations[$this->livewireComponentNamespace]['viewNamespace'] ?? null;
            }

            $view = str($this->fqn);

            if ($view->contains('Filament\\')) {
                $view = $view->after('Filament\\')->prepend('Filament\\');
            } elseif (filled($this->livewireComponentNamespace)) {
                $view = $this->getLivewireComponentViewName(
                    $this->livewireComponentNamespace,
                    (string) $view->after("{$this->livewireComponentNamespace}\\"),
                );
            } else {
                $view = $view
                    ->afterLast('\\Livewire\\')
                    ->prepend('Livewire\\');
            }

            [
                $this->view,
                $this->viewPath,
            ] = $this->askForViewLocation(
                view: str($view)
                    ->replace('\\', '/')
                    ->explode('/')
                    ->map(Str::kebab(...))
                    ->implode('.'),
                question: 'Where would you like to create the Blade view for the widget?',
                defaultNamespace: $this->livewireComponentViewNamespace,
            );
        }
    }

    protected function createCustomWidget(): void
    {
        if ($this->type !== Widget::class) {
            return;
        }

        $path = (string) str("{$this->widgetsDirectory}\\{$this->fqnEnd}.php")
            ->replace('\\', '/')
            ->replace('//', '/');

        if (! $this->option('force') && $this->checkForCollision([$path, ...array_keys($this->rendererFiles)])) {
            throw new FailureCommandOutput;
        }

        if ($this->framework) {
            $this->configurePackageManager();
            $this->installJavaScriptDependencies($this->getJavaScriptRendererDependencies(
                $this->framework,
                $this->isTypeScript,
                $this->getViteVersion(),
            ));
        }

        $this->writeFile($path, app(CustomWidgetClassGenerator::class, [
            'fqn' => $this->fqn,
            'view' => $this->view ?? '',
            ...($this->framework ? ['renderer' => $this->renderer] : []),
        ]));

        if ($this->framework) {
            $this->createRenderer();
        }
    }

    protected function createChartWidget(): void
    {
        if ($this->type !== ChartWidget::class) {
            return;
        }

        $type = select(
            label: 'Which type of chart would you like to create?',
            options: [
                'bar' => 'Bar chart',
                'bubble' => 'Bubble chart',
                'doughnut' => 'Doughnut chart',
                'line' => 'Line chart',
                'pie' => 'Pie chart',
                'polarArea' => 'Polar area chart',
                'radar' => 'Radar chart',
                'scatter' => 'Scatter chart',
            ],
            default: 'line',
        );

        $path = (string) str("{$this->widgetsDirectory}\\{$this->fqnEnd}.php")
            ->replace('\\', '/')
            ->replace('//', '/');

        if (! $this->option('force') && $this->checkForCollision($path)) {
            throw new FailureCommandOutput;
        }

        $this->writeFile($path, app(ChartWidgetClassGenerator::class, [
            'fqn' => $this->fqn,
            'type' => $type,
        ]));
    }

    protected function createStatsOverviewWidget(): void
    {
        if ($this->type !== StatsOverviewWidget::class) {
            return;
        }

        $path = (string) str("{$this->widgetsDirectory}\\{$this->fqnEnd}.php")
            ->replace('\\', '/')
            ->replace('//', '/');

        if (! $this->option('force') && $this->checkForCollision($path)) {
            throw new FailureCommandOutput;
        }

        $this->writeFile($path, app(StatsOverviewWidgetClassGenerator::class, [
            'fqn' => $this->fqn,
        ]));
    }

    protected function createTableWidget(): void
    {
        if ($this->type !== TableWidget::class) {
            return;
        }

        $modelFqns = discover_app_classes(parentClass: Model::class);

        $modelFqn = suggest(
            label: 'What is the model?',
            options: function (string $search) use ($modelFqns): array {
                $search = str($search)->trim()->replace(['\\', '/'], '');

                if (blank($search)) {
                    return $modelFqns;
                }

                return array_filter(
                    $modelFqns,
                    fn (string $class): bool => str($class)->replace(['\\', '/'], '')->contains($search, ignoreCase: true),
                );
            },
            placeholder: app()->getNamespace() . 'Models\\BlogPost',
        );

        $isGenerated = confirm(
            label: 'Should the table columns be generated from the current database columns?',
            default: false,
        );

        $path = (string) str("{$this->widgetsDirectory}\\{$this->fqnEnd}.php")
            ->replace('\\', '/')
            ->replace('//', '/');

        if (! $this->option('force') && $this->checkForCollision($path)) {
            throw new FailureCommandOutput;
        }

        $this->writeFile($path, app(TableWidgetClassGenerator::class, [
            'fqn' => $this->fqn,
            'modelFqn' => $modelFqn ?: Model::class,
            'isGenerated' => $isGenerated,
        ]));
    }

    protected function createView(): void
    {
        if (blank($this->view)) {
            return;
        }

        if (! $this->option('force') && $this->checkForCollision($this->viewPath)) {
            throw new FailureCommandOutput;
        }

        $this->copyStubToApp('WidgetView', $this->viewPath);
    }

    protected function configureRendererLocation(): void
    {
        $directory = 'js';
        $name = str($this->fqn);

        if ($name->startsWith(app()->getNamespace())) {
            $name = $name->after(app()->getNamespace());
        }

        $name = $name->replace('\\', '/');

        if ($name->contains('/')) {
            $directory .= '/' . $name->beforeLast('/')->explode('/')->map(Str::kebab(...))->implode('/');
        }
        $basename = $name->afterLast('/')->toString();
        $extension = match ($this->framework) {
            'react' => $this->isTypeScript ? 'tsx' : 'jsx',
            'svelte' => $this->isTypeScript ? 'svelte.ts' : 'svelte.js',
            default => $this->isTypeScript ? 'ts' : 'js',
        };
        $entry = "{$directory}/" . Str::kebab($basename) . ".{$extension}";
        $this->renderer = 'resources/' . $entry;
        $stubPrefix = ucfirst($this->framework) . ($this->isTypeScript ? 'TypeScript' : '');
        $this->rendererFiles = [resource_path($entry) => $stubPrefix . 'WidgetRenderer'];

        if (in_array($this->framework, ['vue', 'svelte'], true)) {
            $this->rendererFiles[resource_path("{$directory}/{$basename}.{$this->framework}")] = $stubPrefix . 'WidgetComponent';
        }
    }

    protected function createRenderer(): void
    {
        $componentName = class_basename($this->fqn);
        $componentIdentifier = (ctype_lower($componentName[0]) || in_array($componentName, [
            'React', 'JsWidgetProps', 'JsWidgetRenderer', 'Configuration',
        ], strict: true)) ? 'Component' : $componentName;

        foreach ($this->rendererFiles as $path => $stub) {
            $this->copyStubToApp($stub, $path, [
                'componentName' => $componentName,
                'componentIdentifier' => $componentIdentifier,
            ]);
        }
    }
}
