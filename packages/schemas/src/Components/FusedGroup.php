<?php

namespace Filament\Schemas\Components;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Concerns\CanBeMarkedAsRequired;
use Filament\Forms\Components\Concerns\HasExtraFieldWrapperAttributes;
use Filament\Forms\Components\Concerns\HasHelperText;
use Filament\Forms\Components\Contracts\HasNestedRecursiveValidationRules;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Concerns\EntanglesStateWithSingularRelationship;
use Filament\Schemas\Components\Concerns\HasLabel;
use Filament\Schemas\Components\Contracts\CanEntangleWithSingularRelationships;
use Filament\Schemas\Schema;
use Filament\Support\Components\Contracts\HasEmbeddedView;
use Filament\Support\Components\ViewComponent;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\VerticalAlignment;
use Filament\Support\View\ComponentAttributeBag as FilamentComponentAttributeBag;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\View\ComponentSlot;

class FusedGroup extends Component implements CanEntangleWithSingularRelationships, HasEmbeddedView
{
    use CanBeMarkedAsRequired;
    use EntanglesStateWithSingularRelationship;
    use HasExtraFieldWrapperAttributes;
    use HasHelperText;
    use HasLabel;

    protected ?string $publishedViewOverrideCheckPath = 'filament-schemas::components.fused-group';

    public const ABOVE_LABEL_SCHEMA_KEY = 'above_label';

    public const BELOW_LABEL_SCHEMA_KEY = 'below_label';

    public const BEFORE_LABEL_SCHEMA_KEY = 'before_label';

    public const AFTER_LABEL_SCHEMA_KEY = 'after_label';

    public const BEFORE_CONTENT_SCHEMA_KEY = 'before_content';

    public const AFTER_CONTENT_SCHEMA_KEY = 'after_content';

    public const ABOVE_CONTENT_SCHEMA_KEY = 'above_content';

    public const BELOW_CONTENT_SCHEMA_KEY = 'below_content';

    public const ABOVE_ERROR_MESSAGE_SCHEMA_KEY = 'above_error_message';

    public const BELOW_ERROR_MESSAGE_SCHEMA_KEY = 'below_error_message';

    /**
     * @param  array<Component | Action | ActionGroup | string | Htmlable> | Closure  $schema
     */
    final public function __construct(array | Closure $schema = [])
    {
        $this->schema($schema);
    }

    /**
     * @param  array<Component | Action | ActionGroup | string | Htmlable> | Closure  $schema
     */
    public static function make(array | Closure $schema = []): static
    {
        $static = app(static::class, ['schema' => $schema]);
        $static->configure();

        return $static;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->gap(false);
    }

    public function shouldRenderRequiredMarkDescription(): bool
    {
        return true;
    }

    /**
     * @param  array<Component | Action | ActionGroup> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null  $components
     */
    public function aboveLabel(array | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null $components): static
    {
        $this->childComponents($components, static::ABOVE_LABEL_SCHEMA_KEY);

        return $this;
    }

    /**
     * @param  array<Component | Action | ActionGroup> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null  $components
     */
    public function belowLabel(array | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null $components): static
    {
        $this->childComponents($components, static::BELOW_LABEL_SCHEMA_KEY);

        return $this;
    }

    /**
     * @param  array<Component | Action | ActionGroup> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null  $components
     */
    public function beforeLabel(array | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null $components): static
    {
        $this->childComponents($components, static::BEFORE_LABEL_SCHEMA_KEY);

        return $this;
    }

    /**
     * @param  array<Component | Action | ActionGroup> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null  $components
     */
    public function afterLabel(array | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null $components): static
    {
        $this->childComponents($components, static::AFTER_LABEL_SCHEMA_KEY);

        return $this;
    }

    /**
     * @param  array<Component | Action | ActionGroup> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null  $components
     */
    public function beforeContent(array | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null $components): static
    {
        $this->childComponents($components, static::BEFORE_CONTENT_SCHEMA_KEY);

        return $this;
    }

    /**
     * @param  array<Component | Action | ActionGroup> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null  $components
     */
    public function afterContent(array | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null $components): static
    {
        $this->childComponents($components, static::AFTER_CONTENT_SCHEMA_KEY);

        return $this;
    }

    /**
     * @param  array<Component | Action | ActionGroup> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null  $components
     */
    public function aboveContent(array | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null $components): static
    {
        $this->childComponents($components, static::ABOVE_CONTENT_SCHEMA_KEY);

        return $this;
    }

    /**
     * @param  array<Component | Action | ActionGroup> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null  $components
     */
    public function belowContent(array | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null $components): static
    {
        $this->childComponents($components, static::BELOW_CONTENT_SCHEMA_KEY);

        return $this;
    }

    /**
     * @param  array<Component | Action | ActionGroup> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null  $components
     */
    public function aboveErrorMessage(array | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null $components): static
    {
        $this->childComponents($components, static::ABOVE_ERROR_MESSAGE_SCHEMA_KEY);

        return $this;
    }

    /**
     * @param  array<Component | Action | ActionGroup> | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null  $components
     */
    public function belowErrorMessage(array | Schema | Component | Action | ActionGroup | string | Htmlable | Closure | null $components): static
    {
        $this->childComponents($components, static::BELOW_ERROR_MESSAGE_SCHEMA_KEY);

        return $this;
    }

    protected function makeChildSchema(string $key): Schema
    {
        $schema = parent::makeChildSchema($key);

        if ($key === static::AFTER_LABEL_SCHEMA_KEY) {
            $schema->alignEnd();
        }

        return $schema;
    }

    protected function configureChildSchema(Schema $schema, string $key): Schema
    {
        $schema = parent::configureChildSchema($schema, $key);

        $schema->fieldWrapperView('filament-forms::plain-field-wrapper');

        if (in_array($key, [
            static::BEFORE_LABEL_SCHEMA_KEY,
            static::AFTER_LABEL_SCHEMA_KEY,
            static::ABOVE_CONTENT_SCHEMA_KEY,
            static::BELOW_CONTENT_SCHEMA_KEY,
            static::ABOVE_ERROR_MESSAGE_SCHEMA_KEY,
            static::BELOW_ERROR_MESSAGE_SCHEMA_KEY,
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

    public function toEmbeddedHtml(): string
    {
        // Custom error collection from child fields
        /** @var MessageBag $errors */
        $errors = view()->shared('errors') instanceof ViewErrorBag
            ? view()->shared('errors')->getBag('default')
            : new MessageBag;

        $errorMessage = null;
        $errorMessages = [];
        $areHtmlErrorMessagesAllowed = false;

        foreach ($this->getChildSchema()->getComponents() as $childComponent) {
            if (! ($childComponent instanceof Field)) {
                continue;
            }

            $statePath = $childComponent->getStatePath();

            if (blank($statePath)) {
                continue;
            }

            if ($errors->has($statePath)) {
                if ($childComponent->shouldShowAllValidationMessages()) {
                    $errorMessages = $errors->get($statePath);
                } else {
                    $errorMessage = $errors->first($statePath);
                }

                $areHtmlErrorMessagesAllowed = $childComponent->areHtmlValidationMessagesAllowed();

                break;
            }

            if (! ($childComponent instanceof HasNestedRecursiveValidationRules)) {
                continue;
            }

            if ($errors->has("{$statePath}.*")) {
                if ($childComponent->shouldShowAllValidationMessages()) {
                    $errorMessages = Arr::flatten($errors->get("{$statePath}.*"));
                } else {
                    $errorMessage = $errors->first("{$statePath}.*");
                }

                $areHtmlErrorMessagesAllowed = $childComponent->areHtmlValidationMessagesAllowed();

                break;
            }
        }

        // A single message renders as `<p>`; only multiple messages render as
        // `<ul><li>`, so collapse a one-element list into the scalar form.
        if (count($errorMessages) === 1) {
            $errorMessage = Arr::first($errorMessages);
            $errorMessages = [];
        }

        $hasError = filled($errorMessage) || filled($errorMessages);

        // Inner content
        $groupId = $this->getId();
        $groupLabelId = (filled($groupId) && filled($this->getLabel())) ? "{$groupId}-label" : null;
        $groupErrorId = (filled($groupId) && $hasError) ? "{$groupId}-error" : null;
        $descriptionIds = array_filter([$this->getHelperTextId(), $groupErrorId]);

        $innerAttributes = (new FilamentComponentAttributeBag)
            ->merge([
                'id' => $groupId,
                'role' => 'group',
                'aria-labelledby' => $groupLabelId,
            ], escape: false)
            ->merge($this->getExtraAttributes(), escape: false)
            ->merge(['aria-describedby' => $descriptionIds !== [] ? e(implode(' ', $descriptionIds)) : null], escape: false)
            ->class(['fi-sc-fused-group']);

        $innerHtml = '<div ' . $innerAttributes->toHtml() . '>' . $this->getChildSchema()->toHtml() . '</div>';

        $fieldWrapperView = $this->getFieldWrapperView();
        $isDefaultFieldWrapperView = $fieldWrapperView === 'filament-forms::field-wrapper';

        if (
            (! $isDefaultFieldWrapperView)
            || ViewComponent::hasPublishedEmbeddedViewOverride('filament-forms::components.field-wrapper')
        ) {
            $absoluteView = $isDefaultFieldWrapperView
                ? 'filament-forms::components.field-wrapper'
                : (string) (str($fieldWrapperView)->contains('::')
                    ? str($fieldWrapperView)->replaceFirst('::', '::components.')
                    : str("components.{$fieldWrapperView}"));

            if (view()->exists($absoluteView)) {
                return view($absoluteView, [
                    'field' => $this,
                    'slot' => new ComponentSlot($innerHtml),
                    'labelTag' => 'div',
                    'errorMessage' => $errorMessage,
                    'errorMessages' => $errorMessages,
                    'areHtmlErrorMessagesAllowed' => $areHtmlErrorMessagesAllowed,
                    'shouldShowAllValidationMessages' => filled($errorMessages),
                ])->toHtml();
            }

            return $this->renderWrapperBladeComponent(
                $fieldWrapperView,
                new ComponentSlot($innerHtml),
                new FilamentComponentAttributeBag([
                    'field' => $this,
                    'label-tag' => 'div',
                    'error-message' => $errorMessage,
                    'error-messages' => $errorMessages,
                    'are-html-error-messages-allowed' => $areHtmlErrorMessagesAllowed,
                    'should-show-all-validation-messages' => filled($errorMessages),
                ]),
            );
        }

        // Field wrapper rendering (inline, same as `Field::wrapEmbeddedHtml()` but with custom errors)
        $hasInlineLabel = $this->hasInlineLabel();
        $id = $this->getId();
        $isDisabled = $this->isDisabled();
        $label = $this->getLabel();
        $labelSrOnly = $this->isLabelHidden();
        $required = $this->isMarkedAsRequired();

        $aboveLabelSchema = $this->getChildSchema(static::ABOVE_LABEL_SCHEMA_KEY)?->toHtmlString();
        $belowLabelSchema = $this->getChildSchema(static::BELOW_LABEL_SCHEMA_KEY)?->toHtmlString();
        $beforeLabelSchema = $this->getChildSchema(static::BEFORE_LABEL_SCHEMA_KEY)?->toHtmlString();
        $afterLabelSchema = $this->getChildSchema(static::AFTER_LABEL_SCHEMA_KEY)?->toHtmlString();

        $aboveContentSchema = $this->getChildSchema(static::ABOVE_CONTENT_SCHEMA_KEY);
        $hasAboveContentSchema = $this->hasChildSchemaConfiguration(static::ABOVE_CONTENT_SCHEMA_KEY) || $aboveContentSchema instanceof Schema;
        $aboveContentSchema = $aboveContentSchema?->toHtmlString();

        $belowContentSchema = $this->getChildSchema(static::BELOW_CONTENT_SCHEMA_KEY)?->toHtmlString();

        $beforeContentSchema = $this->getChildSchema(static::BEFORE_CONTENT_SCHEMA_KEY);
        $hasBeforeContentSchema = $this->hasChildSchemaConfiguration(static::BEFORE_CONTENT_SCHEMA_KEY) || $beforeContentSchema instanceof Schema;
        $beforeContentSchema = $beforeContentSchema?->toHtmlString();

        $afterContentSchema = $this->getChildSchema(static::AFTER_CONTENT_SCHEMA_KEY);
        $hasAfterContentSchema = $this->hasChildSchemaConfiguration(static::AFTER_CONTENT_SCHEMA_KEY) || $afterContentSchema instanceof Schema;
        $afterContentSchema = $afterContentSchema?->toHtmlString();

        $aboveErrorMessageSchema = $this->getChildSchema(static::ABOVE_ERROR_MESSAGE_SCHEMA_KEY)?->toHtmlString();
        $belowErrorMessageSchema = $this->getChildSchema(static::BELOW_ERROR_MESSAGE_SCHEMA_KEY)?->toHtmlString();

        $wrapperAttributes = (new FilamentComponentAttributeBag)
            ->merge($this->getExtraFieldWrapperAttributes(), escape: false)
            ->class([
                'fi-fo-field',
                'fi-fo-field-has-inline-label' => $hasInlineLabel,
            ]);

        $inlineLabelVerticalAlignment = VerticalAlignment::Start;

        ob_start(); ?>

        <div data-field-wrapper <?= $wrapperAttributes->toHtml() ?>>
            <?php if (filled($label) && $labelSrOnly) { ?>
                <label <?php if (filled($id)) { ?>id="<?= e($id) ?>-label" <?php } ?>class="fi-fo-field-label fi-sr-only"><?= e($label) ?></label>
            <?php } ?>

            <?php if ((filled($label) && (! $labelSrOnly)) || $hasInlineLabel || $aboveLabelSchema instanceof HtmlString || $belowLabelSchema instanceof HtmlString || $beforeLabelSchema instanceof HtmlString || $afterLabelSchema instanceof HtmlString) { ?>
                <div
                    <?= (new FilamentComponentAttributeBag)->class([
                        'fi-fo-field-label-col',
                        "fi-vertical-align-{$inlineLabelVerticalAlignment->value}" => $hasInlineLabel,
                    ])->toHtml() ?>
                >
                    <?= $aboveLabelSchema?->toHtml() ?>
                    <div
                        <?= (new FilamentComponentAttributeBag)->class([
                            'fi-fo-field-label-ctn',
                            ($label instanceof ComponentSlot) ? $label->attributes->get('class') : null,
                        ])->toHtml() ?>
                    >
                        <?= $beforeLabelSchema?->toHtml() ?>
                        <?php if (filled($label) && (! $labelSrOnly)) { ?>
                            <label <?php if (filled($id)) { ?>id="<?= e($id) ?>-label" <?php } ?>class="fi-fo-field-label">
                                <span class="fi-fo-field-label-content">
                                    <?= e($label) ?><?php if ($required && (! $isDisabled)) { ?><sup aria-hidden="true" class="fi-fo-field-label-required-mark">*</sup><?php if ($this->shouldRenderRequiredMarkDescription()) { ?><span class="fi-sr-only"> <?= e(__('filament::components/required-mark.label')) ?></span><?php } ?><?php } ?>
                                </span>
                            </label>
                        <?php } ?>
                        <?= $afterLabelSchema?->toHtml() ?>
                    </div>
                    <?= $belowLabelSchema?->toHtml() ?>
                </div>
            <?php } ?>

            <div class="fi-fo-field-content-col">
                <?php if ($hasAboveContentSchema) { ?>
                    <div class="fi-fo-field-content-slot">
                        <?= $aboveContentSchema?->toHtml() ?>
                    </div>
                <?php } ?>

                <?php if ($hasBeforeContentSchema || $hasAfterContentSchema) { ?>
                    <div
                        <?= (new FilamentComponentAttributeBag)->class([
                            'fi-fo-field-content-ctn',
                            'fi-empty' => ! $beforeContentSchema instanceof HtmlString && ! $afterContentSchema instanceof HtmlString,
                        ])->toHtml() ?>
                    >
                        <?php if ($hasBeforeContentSchema) { ?>
                            <div class="fi-fo-field-content-slot">
                                <?= $beforeContentSchema?->toHtml() ?>
                            </div>
                        <?php } ?>
                        <div class="fi-fo-field-content"><?= $innerHtml ?></div>
                        <?= $afterContentSchema?->toHtml() ?>
                    </div>
                <?php } else { ?>
                    <?= $innerHtml ?>
                <?php } ?>

                <?= $belowContentSchema?->toHtml() ?>

                <?php if ($hasError) { ?>
                    <?= $aboveErrorMessageSchema?->toHtml() ?>

                    <?php if (filled($errorMessages)) { ?>
                        <ul data-validation-error <?php if (filled($id)) { ?>id="<?= e($id) ?>-error" <?php } ?>class="fi-fo-field-wrp-error-list">
                            <?php foreach ($errorMessages as $errorMsg) { ?>
                                <li class="fi-fo-field-wrp-error-message">
                                    <?php if ($areHtmlErrorMessagesAllowed) { ?>
                                        <?= $errorMsg ?>
                                    <?php } else { ?>
                                        <?= e($errorMsg) ?>
                                    <?php } ?>
                                </li>
                            <?php } ?>
                        </ul>
                    <?php } elseif ($areHtmlErrorMessagesAllowed) { ?>
                        <div data-validation-error <?php if (filled($id)) { ?>id="<?= e($id) ?>-error" <?php } ?>class="fi-fo-field-wrp-error-message"><?= $errorMessage ?></div>
                    <?php } else { ?>
                        <p data-validation-error <?php if (filled($id)) { ?>id="<?= e($id) ?>-error" <?php } ?>class="fi-fo-field-wrp-error-message"><?= e($errorMessage) ?></p>
                    <?php } ?>

                    <?= $belowErrorMessageSchema?->toHtml() ?>
                <?php } ?>
            </div>
        </div>

        <?php return ob_get_clean();
    }

    public function isRequired(): bool
    {
        foreach ($this->getDefaultChildComponents() as $component) {
            if (! ($component instanceof Field)) {
                continue;
            }

            if ($component->isMarkedAsRequired()) {
                return true;
            }
        }

        return false;
    }
}
