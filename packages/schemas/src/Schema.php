<?php

namespace Filament\Schemas;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Enums\LazyLoadTrigger;
use Filament\Support\Components\Contracts\HasEmbeddedView;
use Filament\Support\Components\ViewComponent;
use Filament\Support\Concerns\HasAlignment;
use Filament\Support\Concerns\HasDefaultDataFormattingSettings;
use Filament\Support\Concerns\HasExtraAttributes;
use Filament\Support\Concerns\HasLoadingPlaceholder;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\IconSize;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Js;
use Illuminate\View\ComponentAttributeBag;
use Livewire\Component as LivewireComponent;
use LogicException;

use function Filament\Support\generate_icon_html;

class Schema extends ViewComponent implements HasEmbeddedView
{
    use Concerns\BelongsToLivewire;
    use Concerns\BelongsToModel;
    use Concerns\BelongsToParentComponent;
    use Concerns\CanBeDisabled;
    use Concerns\CanBeEmbeddedInParentComponent;
    use Concerns\CanBeHidden;
    use Concerns\CanBeInline;
    use Concerns\CanBeValidated;
    use Concerns\CanModifyActions;
    use Concerns\Cloneable;
    use Concerns\HasColumns;
    use Concerns\HasComponents;
    use Concerns\HasEntryWrapper;
    use Concerns\HasFieldWrapper;
    use Concerns\HasGap;
    use Concerns\HasHeadings;
    use Concerns\HasInlineLabels;
    use Concerns\HasKey;
    use Concerns\HasOperation;
    use Concerns\HasState;
    use Concerns\HasStateBindingModifiers;
    use HasAlignment;
    use HasDefaultDataFormattingSettings;
    use HasExtraAttributes;
    use HasLoadingPlaceholder;

    protected string $evaluationIdentifier = 'schema';

    protected string $viewIdentifier = 'schema';

    protected bool | Closure $isLazyLoaded = false;

    protected LazyLoadTrigger | Closure | null $lazyLoadTrigger = null;

    /**
     * @param  (LivewireComponent & HasSchemas) | null  $livewire
     */
    final public function __construct(?HasSchemas $livewire = null)
    {
        $this->livewire($livewire);
    }

    /**
     * @param  (LivewireComponent & HasSchemas) | null  $livewire
     */
    public static function make(?HasSchemas $livewire = null): static
    {
        $static = app(static::class, ['livewire' => $livewire]);
        $static->configure();

        return $static;
    }

    /**
     * @return array<mixed>
     */
    protected function resolveDefaultClosureDependencyForEvaluationByName(string $parameterName): array
    {
        return match ($parameterName) {
            'container' => [$this],
            'livewire' => [$this->getLivewire()],
            'model' => [$this->getModel()],
            'record' => [$this->getRecord()],
            default => parent::resolveDefaultClosureDependencyForEvaluationByName($parameterName),
        };
    }

    /**
     * @return array<mixed>
     */
    protected function resolveDefaultClosureDependencyForEvaluationByType(string $parameterType): array
    {
        $record = is_a($parameterType, Model::class, allow_string: true) ? $this->getRecord() : null;

        if (! ($record instanceof Model)) {
            return match ($parameterType) {
                static::class, self::class => [$this],
                default => parent::resolveDefaultClosureDependencyForEvaluationByType($parameterType),
            };
        }

        return match ($parameterType) {
            Model::class, $record::class => [$record],
            default => parent::resolveDefaultClosureDependencyForEvaluationByType($parameterType),
        };
    }

    /**
     * @param  array<Component | Action | ActionGroup | string | Htmlable> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure  $components
     */
    public static function start(array | self | Component | Action | ActionGroup | string | Htmlable | Closure $components): static
    {
        return static::make()
            ->components($components)
            ->alignStart();
    }

    /**
     * @param  array<Component | Action | ActionGroup | string | Htmlable> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure  $components
     */
    public static function end(array | self | Component | Action | ActionGroup | string | Htmlable | Closure $components): static
    {
        return static::make()
            ->components($components)
            ->alignEnd();
    }

    /**
     * @param  array<Component | Action | ActionGroup | string | Htmlable> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure  $components
     */
    public static function center(array | self | Component | Action | ActionGroup | string | Htmlable | Closure $components): static
    {
        return static::make()
            ->components($components)
            ->alignCenter();
    }

    /**
     * @param  array<Component | Action | ActionGroup | string | Htmlable> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure  $components
     */
    public static function between(array | self | Component | Action | ActionGroup | string | Htmlable | Closure $components): static
    {
        return static::make()
            ->components($components)
            ->alignBetween();
    }

    public function lazyLoaded(bool | Closure $condition = true): static
    {
        $this->isLazyLoaded = $condition;

        return $this;
    }

    /**
     * @deprecated Use `lazyLoaded()` instead.
     */
    public function deferLoading(bool | Closure $condition = true): static
    {
        return $this->lazyLoaded($condition);
    }

    public function isLazyLoaded(): bool
    {
        return (bool) $this->evaluate($this->isLazyLoaded);
    }

    /**
     * @deprecated Use `isLazyLoaded()` instead.
     */
    public function isLoadingDeferred(): bool
    {
        return $this->isLazyLoaded();
    }

    public function lazyLoadTrigger(LazyLoadTrigger | Closure | null $trigger): static
    {
        $this->lazyLoadTrigger = $trigger;

        return $this;
    }

    public function getLazyLoadTrigger(): LazyLoadTrigger
    {
        return $this->evaluate($this->lazyLoadTrigger) ?? LazyLoadTrigger::OnViewportEnter;
    }

    public function toEmbeddedHtml(): string
    {
        return Component::withVisibilityCache(fn (): string => $this->renderEmbeddedHtml());
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    protected function renderEmbeddedHtml(): string
    {
        if ($this->isDirectlyHidden()) {
            return '';
        }

        $isLazyLoaded = $this->isLazyLoaded();

        if ($isLazyLoaded && (! $this->isLazySchemaLoaded())) {
            return $this->generateLazyLoadingHtml();
        }

        $hasVisibleComponents = false;

        $componentsWithVisibility = array_map(
            function (Component | Action | ActionGroup $component) use (&$hasVisibleComponents): array {
                $isComponentVisible = $component->isVisible();

                if ($isComponentVisible) {
                    $hasVisibleComponents = true;
                }

                return [$component, $isComponentVisible];
            },
            $this->getComponents(withHidden: true),
        );

        if (! $hasVisibleComponents) {
            return '';
        }

        $alignment = $this->getAlignment();
        $isInline = $this->isInline();
        $isRoot = $this->isRoot();

        $attributes = $this->getExtraAttributeBag()
            ->when(
                ! $isInline,
                fn (ComponentAttributeBag $attributes) => $attributes->grid($this->getColumns()),
            )
            ->merge([
                'wire:partial' => ($this->shouldPartiallyRender() || $isLazyLoaded) ? ('schema.' . $this->getKey()) : null,
                'x-data' => $isRoot ? 'filamentSchema({ livewireId: ' . Js::from($this->getLivewire()->getId()) . ', schemaKey: ' . Js::from($this->getKey()) . ' })' : null,
                'x-on:form-validation-error.window' => $isRoot ? 'handleFormValidationError' : null,
                'x-on:reset-schema-component-state.window' => $isRoot ? 'handleClientSideStateReset' : null,
            ], escape: false)
            ->class([
                'fi-sc',
                'fi-inline' => $isInline,
                'fi-sc-has-alignment' => $isInline && filled($alignment),
                ($alignment instanceof Alignment) ? "fi-align-{$alignment->value}" : $alignment,
                'fi-sc-has-gap' => $this->hasGap(),
                'fi-sc-dense' => $this->isDense(),
            ]);

        ob_start(); ?>

        <div <?= $attributes->toHtml() ?>>
            <?php foreach ($componentsWithVisibility as [$schemaComponent, $isSchemaComponentVisible]) { ?>
                <?php if (($schemaComponent instanceof Action) || ($schemaComponent instanceof ActionGroup)) { ?>
                    <div class="fi-sc-action<?php if (! $isSchemaComponentVisible) { ?> fi-hidden<?php } ?>">
                        <?php if ($isSchemaComponentVisible) { ?>
                            <?= $schemaComponent->toHtml() ?>
                        <?php } ?>
                    </div>
                <?php } elseif (! $schemaComponent->isLiberatedFromContainerGrid()) { ?>
                    <?= $schemaComponent->toSchemaHtml(isVisible: $isSchemaComponentVisible) ?>
                <?php } elseif ($isSchemaComponentVisible) { ?>
                    <div
                        class="fi-sc-liberated"
                        wire:key="<?= e($schemaComponent->getLivewireKey()) ?>"
                        x-data="filamentSchemaComponent(<?= Js::from($schemaComponent->getAlpineScopeConfiguration()) ?>)"
                    >
                        <?= $schemaComponent->toHtml() ?>
                    </div>
                <?php } ?>
            <?php } ?>
        </div>

        <?php return ob_get_clean();
    }

    /**
     * @internal This method is not part of the public API and should not be used. Its parameters may change at any time without notice.
     */
    protected function isLazySchemaLoaded(): bool
    {
        $livewire = $this->getLivewire();

        if (! method_exists($livewire, 'isLazySchemaLoaded')) {
            throw new LogicException('Lazy schema loading requires the Livewire component to use the [InteractsWithSchemas] trait.');
        }

        return $livewire->isLazySchemaLoaded($this);
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    protected function generateLazyLoadingHtml(): string
    {
        $schemaKey = $this->getKey();

        $attributes = $this->getExtraAttributeBag()
            ->merge([
                'wire:partial' => "schema.{$schemaKey}",
                'x-data' => 'filamentSchema({ livewireId: ' . Js::from($this->getLivewire()->getId()) . ', schemaKey: ' . Js::from($schemaKey) . ', isLazyLoaded: true, shouldLoadAfterRender: ' . Js::from($this->getLazyLoadTrigger() === LazyLoadTrigger::AfterRender) . ' })',
                'role' => 'status',
                'x-bind:role' => "hasSchemaLoadingFailed ? 'alert' : 'status'",
                'aria-busy' => 'true',
                'x-bind:aria-busy' => "hasSchemaLoadingFailed ? 'false' : 'true'",
            ], escape: false)
            ->class([
                'fi-sc',
                'fi-sc-loading',
            ]);

        ob_start(); ?>

        <div <?= $attributes->toHtml() ?>>
            <div x-show="! hasSchemaLoadingFailed" class="fi-sc-loading-indicator">
                <span class="fi-sr-only"><?= e(__('filament::loading.label')) ?></span>

                <div aria-hidden="true" class="fi-loading-placeholder-content">
                    <?= e($this->getLoadingPlaceholder() ?? view('filament::components.loading-placeholder')) ?>
                </div>
            </div>

            <span x-cloak x-show="hasSchemaLoadingFailed" class="fi-sc-loading-error">
                <?= generate_icon_html(Heroicon::ExclamationCircle, size: IconSize::Small)->toHtml() ?>
                <span><?= e(__('filament::loading.error')) ?></span>
            </span>
        </div>

        <?php return ob_get_clean();
    }

    public function dispatchClientSideStateReset(): void
    {
        $livewire = $this->getLivewire();

        $livewire->dispatch(
            'reset-schema-component-state',
            livewireId: $livewire->getId(),
            schemaKey: $this->getKey(),
        );
    }
}
