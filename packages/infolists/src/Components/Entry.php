<?php

namespace Filament\Infolists\Components;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Concerns\CanOpenUrl;
use Filament\Schemas\Components\Concerns\HasLabel;
use Filament\Schemas\Components\Concerns\HasName;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Concerns\CanLazyLoadState;
use Filament\Support\Concerns\HasAlignment;
use Filament\Support\Concerns\HasPlaceholder;
use Filament\Support\Concerns\HasRelatedRecord;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Size;
use Filament\Support\State\LazyLoadedState;
use Filament\Support\View\ComponentAttributeBag as FilamentComponentAttributeBag;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\View\ComponentSlot;
use Livewire\Attributes\Renderless;
use LogicException;

use function Filament\Support\generate_href_html;

class Entry extends Component
{
    use CanLazyLoadState;
    use CanOpenUrl;
    use Concerns\HasExtraEntryWrapperAttributes;
    use Concerns\HasHelperText;
    use Concerns\HasHint;
    use Concerns\HasTooltip;
    use HasAlignment;
    use HasLabel {
        getLabel as getBaseLabel;
    }
    use HasName;
    use HasPlaceholder;
    use HasRelatedRecord;

    protected string $viewIdentifier = 'entry';

    public const ABOVE_LABEL_SCHEMA_KEY = 'above_label';

    public const BELOW_LABEL_SCHEMA_KEY = 'below_label';

    public const BEFORE_LABEL_SCHEMA_KEY = 'before_label';

    public const AFTER_LABEL_SCHEMA_KEY = 'after_label';

    public const ABOVE_CONTENT_SCHEMA_KEY = 'above_content';

    public const BELOW_CONTENT_SCHEMA_KEY = 'below_content';

    public const BEFORE_CONTENT_SCHEMA_KEY = 'before_content';

    public const AFTER_CONTENT_SCHEMA_KEY = 'after_content';

    final public function __construct(string $name)
    {
        $this->name($name);
        $this->statePath($name);
    }

    public static function make(?string $name = null): static
    {
        $entryClass = static::class;

        $name ??= static::getDefaultName();

        if (blank($name)) {
            throw new LogicException("Entry of class [{$entryClass}] must have a unique name, passed to the [make()] method.");
        }

        $static = app($entryClass, ['name' => $name]);
        $static->configure();

        return $static;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpHint();
    }

    public static function getDefaultName(): ?string
    {
        return null;
    }

    public function getState(): mixed
    {
        if ((! $this->isRenderingLazyLoadedState) && $this->isStateLazyLoaded()) {
            return null;
        }

        return $this->getConstantState();
    }

    public function toHtml(): string
    {
        if ((! $this->isRenderingLazyLoadedState) && $this->isStateLazyLoaded()) {
            return $this->generateLazyLoadedStatePlaceholderHtml('callSchemaComponentMethod', [
                'entry' => $this->getKey(),
            ], arguments: [$this->getKey(), 'loadState']);
        }

        return parent::toHtml();
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    protected function wrapLazyLoadedStatePlaceholderHtml(string $html): string
    {
        return $this->wrapEmbeddedHtml($html);
    }

    /**
     * @param  array<string, array{entry: string}>  $targets
     * @return array<string, string>
     */
    #[Exposed]
    #[Renderless]
    public function loadState(array $targets): array
    {
        $components = [];

        foreach ($targets as $identifier => $target) {
            $entry = $this->getLivewire()->getSchemaComponent($target['entry']);

            abort_unless(($entry instanceof Entry) && $entry->isStateLazyLoaded(), 403);

            $schema = $entry->getContainer();

            while ($schema instanceof Schema) {
                abort_if($schema->isHidden(), 403);

                $schema = $schema->getParentComponent()?->getContainer();
            }

            $components[$identifier] = $entry;
        }

        return app(LazyLoadedState::class)->render($components);
    }

    /**
     * @return array<Model>
     */
    protected function getRelatedRecords(): array
    {
        return $this->relatedRecords;
    }

    public function getLabel(): string | Htmlable | null
    {
        if (filled($label = $this->getBaseLabel())) {
            return $label;
        }

        $label = (string) str($this->getName())
            ->afterLast('.')
            ->kebab()
            ->replace(['-', '_'], ' ')
            ->ucfirst();

        return $this->shouldTranslateLabel ? __($label) : $label;
    }

    public function state(mixed $state): static
    {
        $this->constantState($state);

        return $this;
    }

    public function getStateUsing(mixed $callback): static
    {
        $this->state($callback);

        return $this;
    }

    /**
     * @param  array<Component | Action | ActionGroup | string | Htmlable> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null  $components
     */
    public function aboveLabel(array | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null $components): static
    {
        $this->childComponents($components, static::ABOVE_LABEL_SCHEMA_KEY);

        return $this;
    }

    /**
     * @param  array<Component | Action | ActionGroup | string | Htmlable> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null  $components
     */
    public function belowLabel(array | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null $components): static
    {
        $this->childComponents($components, static::BELOW_LABEL_SCHEMA_KEY);

        return $this;
    }

    /**
     * @param  array<Component | Action | ActionGroup | string | Htmlable> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null  $components
     */
    public function beforeLabel(array | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null $components): static
    {
        $this->childComponents($components, static::BEFORE_LABEL_SCHEMA_KEY);

        return $this;
    }

    /**
     * @param  array<Component | Action | ActionGroup | string | Htmlable> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null  $components
     */
    public function afterLabel(array | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null $components): static
    {
        $this->childComponents($components, static::AFTER_LABEL_SCHEMA_KEY);

        return $this;
    }

    /**
     * @param  array<Component | Action | ActionGroup | string | Htmlable> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null  $components
     */
    public function aboveContent(array | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null $components): static
    {
        $this->childComponents($components, static::ABOVE_CONTENT_SCHEMA_KEY);

        return $this;
    }

    /**
     * @param  array<Component | Action | ActionGroup | string | Htmlable> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null  $components
     */
    public function belowContent(array | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null $components): static
    {
        $this->childComponents($components, static::BELOW_CONTENT_SCHEMA_KEY);

        return $this;
    }

    /**
     * @param  array<Component | Action | ActionGroup | string | Htmlable> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null  $components
     */
    public function beforeContent(array | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null $components): static
    {
        $this->childComponents($components, static::BEFORE_CONTENT_SCHEMA_KEY);

        return $this;
    }

    /**
     * @param  array<Component | Action | ActionGroup | string | Htmlable> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null  $components
     */
    public function afterContent(array | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null $components): static
    {
        $this->childComponents($components, static::AFTER_CONTENT_SCHEMA_KEY);

        return $this;
    }

    protected function makeChildSchema(string $key): Schema
    {
        $schema = parent::makeChildSchema($key);

        if (in_array($key, [static::AFTER_LABEL_SCHEMA_KEY, static::AFTER_CONTENT_SCHEMA_KEY])) {
            $schema->alignEnd();
        }

        return $schema;
    }

    protected function configureChildSchema(Schema $schema, string $key): Schema
    {
        $schema = parent::configureChildSchema($schema, $key);

        if (in_array($key, [
            static::ABOVE_LABEL_SCHEMA_KEY,
            static::BELOW_LABEL_SCHEMA_KEY,
            static::BEFORE_LABEL_SCHEMA_KEY,
            static::AFTER_LABEL_SCHEMA_KEY,
            static::ABOVE_CONTENT_SCHEMA_KEY,
            static::BELOW_CONTENT_SCHEMA_KEY,
            static::BEFORE_CONTENT_SCHEMA_KEY,
            static::AFTER_CONTENT_SCHEMA_KEY,
        ])) {
            $schema
                ->inline()
                ->embeddedInParentComponent()
                ->modifyActionsUsing(static fn (Action $action) => $action
                    ->defaultSize(Size::Small)
                    ->defaultView(Action::LINK_VIEW))
                ->modifyActionGroupsUsing(static fn (ActionGroup $actionGroup) => $actionGroup->defaultSize(Size::Small));
        }

        return $schema;
    }

    public function wrapEmbeddedHtml(string $html): string
    {
        $view = $this->getEntryWrapperAbsoluteView();

        if ($view !== 'filament-infolists::components.entry-wrapper') {
            if (view()->exists($view)) {
                return view($view, [
                    'entry' => $this,
                    'slot' => new ComponentSlot($html),
                ])->toHtml();
            }

            return $this->renderWrapperBladeComponent(
                $this->getEntryWrapperView(),
                new ComponentSlot($html),
                new FilamentComponentAttributeBag([
                    'entry' => $this,
                ]),
            );
        }

        $hasInlineLabel = $this->hasInlineLabel();
        $alignment = $this->getAlignment();
        $label = $this->getLabel();
        $isLabelHidden = $this->isLabelHidden();
        $action = $this->getAction();
        $url = $this->getUrl();

        $wrapperTag = match (true) {
            filled($url) => 'a',
            filled($action) => 'button',
            default => 'div',
        };

        if (! $alignment instanceof Alignment) {
            $alignment = filled($alignment) ? (Alignment::tryFrom($alignment) ?? $alignment) : null;
        }

        $aboveLabelSchema = $this->getChildSchema($this::ABOVE_LABEL_SCHEMA_KEY)?->toHtmlString();
        $belowLabelSchema = $this->getChildSchema($this::BELOW_LABEL_SCHEMA_KEY)?->toHtmlString();
        $beforeLabelSchema = $this->getChildSchema($this::BEFORE_LABEL_SCHEMA_KEY)?->toHtmlString();
        $afterLabelSchema = $this->getChildSchema($this::AFTER_LABEL_SCHEMA_KEY)?->toHtmlString();

        $aboveContentSchema = $this->getChildSchema($this::ABOVE_CONTENT_SCHEMA_KEY);
        $hasAboveContentSchema = $this->hasChildSchemaConfiguration($this::ABOVE_CONTENT_SCHEMA_KEY) || $aboveContentSchema instanceof Schema;

        $beforeContentSchema = $this->getChildSchema($this::BEFORE_CONTENT_SCHEMA_KEY);
        $hasBeforeContentSchema = $this->hasChildSchemaConfiguration($this::BEFORE_CONTENT_SCHEMA_KEY) || $beforeContentSchema instanceof Schema;
        $beforeContentSchema = $beforeContentSchema?->toHtmlString();

        $afterContentSchema = $this->getChildSchema($this::AFTER_CONTENT_SCHEMA_KEY)?->toHtmlString();

        $attributes = $this->getExtraEntryWrapperAttributeBag()
            ->class([
                'fi-in-entry',
                'fi-in-entry-has-inline-label' => $hasInlineLabel,
            ]);

        $contentAttributes = (new FilamentComponentAttributeBag)
            ->merge([
                'type' => ($wrapperTag === 'button') ? 'button' : null,
                'wire:click' => $wireClickAction = $action?->getLivewireClickHandler(),
                'wire:loading.attr' => ($wrapperTag === 'button') ? 'disabled' : null,
                'wire:target' => $wireClickAction,
            ], escape: false)
            ->class([
                'fi-in-entry-content',
                (($alignment instanceof Alignment) ? "fi-align-{$alignment->value}" : (is_string($alignment) ? $alignment : '')),
            ]);

        ob_start(); ?>

        <div <?= $attributes->toHtml() ?>>
            <?php if (filled($label) && $isLabelHidden) { ?>
                <div class="fi-in-entry-label fi-sr-only" role="term">
                    <?= e($label) ?>
                </div>
            <?php } ?>

            <?php if ((filled($label) && (! $isLabelHidden)) || $hasInlineLabel || $aboveLabelSchema instanceof HtmlString || $belowLabelSchema instanceof HtmlString || $beforeLabelSchema instanceof HtmlString || $afterLabelSchema instanceof HtmlString) { ?>
                <div class="fi-in-entry-label-col">
                    <?= $aboveLabelSchema?->toHtml() ?>

                    <?php if ((filled($label) && (! $isLabelHidden)) || $beforeLabelSchema instanceof HtmlString || $afterLabelSchema instanceof HtmlString) { ?>
                        <div class="fi-in-entry-label-ctn">
                            <?= $beforeLabelSchema?->toHtml() ?>

                            <?php if (filled($label) && (! $isLabelHidden)) { ?>
                                <div class="fi-in-entry-label" role="term">
                                    <?= e($label) ?>
                                </div>
                            <?php } ?>

                            <?= $afterLabelSchema?->toHtml() ?>
                        </div>
                    <?php } ?>

                    <?= $belowLabelSchema?->toHtml() ?>
                </div>
            <?php } ?>

            <div class="fi-in-entry-content-col">
                <?php if ($hasAboveContentSchema) { ?>
                    <div class="fi-in-entry-content-slot">
                        <?= $aboveContentSchema?->toHtml() ?>
                    </div>
                <?php } ?>

                <div class="fi-in-entry-content-ctn" role="definition">
                    <?php if ($hasBeforeContentSchema) { ?>
                        <div class="fi-in-entry-content-slot">
                            <?= $beforeContentSchema?->toHtml() ?>
                        </div>
                    <?php } ?>

                    <<?= $wrapperTag ?> <?php if ($wrapperTag === 'a') {
                        echo generate_href_html($url, $this->shouldOpenUrlInNewTab())->toHtml();
                    } ?> <?= $contentAttributes->toHtml() ?>>
                        <?= $html ?>
                    </<?= $wrapperTag ?>>

                    <?= $afterContentSchema?->toHtml() ?>
                </div>

                <?= $this->getChildSchema($this::BELOW_CONTENT_SCHEMA_KEY)?->toHtml() ?>
            </div>
        </div>

        <?php return ob_get_clean();
    }

    public function isDehydrated(): bool
    {
        return false;
    }
}
