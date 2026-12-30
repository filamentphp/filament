<?php

namespace Filament\Forms\Components;

use Closure;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Concerns\CanBeLengthConstrained;
use Filament\Forms\Components\Concerns\HasPlaceholder;
use Filament\Forms\Components\RichEditor\Actions\GridAction;
use Filament\Forms\Components\RichEditor\Actions\TextColorAction;
use Filament\Forms\Components\RichEditor\Concerns\HasCustomBlocks;
use Filament\Forms\Components\RichEditor\Concerns\HasFileAttachments;
use Filament\Forms\Components\RichEditor\Concerns\HasMentions;
use Filament\Forms\Components\RichEditor\Concerns\HasMergeTags;
use Filament\Forms\Components\RichEditor\Concerns\InteractsWithToolbarButtons;
use Filament\Forms\Components\RichEditor\Plugins\Contracts\RichContentPlugin;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\RichEditor\RichEditorTool;
use Filament\Forms\Components\RichEditor\TextColor;
use Filament\Forms\Components\RichEditor\ToolbarButtonGroup;
use Filament\Html;
use Filament\Localization;
use Filament\Schemas\Components\Modal;
use Filament\Schemas\Contracts\HasDefaultActions;
use Filament\Schemas\Method;
use Filament\Width;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RichEditor extends Field implements HasDefaultActions
{
    use CanBeLengthConstrained;
    use HasCustomBlocks;
    use HasFileAttachments;
    use HasMentions;
    use HasMergeTags;
    use HasPlaceholder;
    use InteractsWithToolbarButtons;

    protected const bool CAN_CONTAIN_CHILDREN = false;

    protected ?RichContent $richContent = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): ?bool | null */
    protected bool | Expression | Closure | null $isJson = null;

    /** @var list<string> | Closure(mixed ...): list<string> | null */
    protected array | Closure | null $linkProtocols = null;

    /** @var string | Expression<string> | Closure | null */
    protected string | Expression | Closure | null $loadingPlaceholder = null;

    /** @var string | Expression<string | null> | Closure(mixed ...): ?string | null */
    protected string | Expression | Closure | null $minHeight = '10rem';

    /** @var string | Expression<string | null> | Closure(mixed ...): ?string | null */
    protected string | Expression | Closure | null $maxHeight = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $hasStickyToolbar = false;

    /** @var bool | Expression<bool> | Closure(mixed ...): bool */
    protected bool | Expression | Closure $hasStickyPanels = false;

    /** @var string | Expression<string | null> | Closure(mixed ...): ?string | null */
    protected string | Expression | Closure | null $activePanel = null;

    /** @var array<string, string | TextColor> | Closure(mixed ...): (array<string, string | TextColor> | null) | null */
    protected array | Closure | null $textColors = null;

    /** @var bool | Expression<bool> | Closure(mixed ...): ?bool | null */
    protected bool | Expression | Closure | null $hasCustomTextColors = null;

    /** @var list<RichContentPlugin | Closure(mixed ...): (RichContentPlugin | list<RichContentPlugin> | null)> */
    protected array $plugins = [];

    /** @var list<RichEditorTool | Closure(mixed ...): (RichEditorTool | list<RichEditorTool> | null)> */
    protected array $tools = [];

    public function getType(): string
    {
        return 'rich-editor';
    }

    public function richContent(?RichContent $content): static
    {
        $this->richContent = $content;

        return $this;
    }

    /** @param bool | Expression<bool> | Closure(mixed ...): ?bool | null $condition */
    public function json(bool | Expression | Closure | null $condition = true): static
    {
        $this->isJson = $condition;

        return $this;
    }

    public function isJson(Context $context): bool
    {
        if ($this->isJson instanceof Expression) {
            return $this->evaluateBoolean($this->isJson, $context);
        }

        return $this->evaluate($this->isJson, $context->inside('')) ?? $this->richContent?->isJson() ?? false;
    }

    /** @param list<string> | Closure | null $protocols */
    public function linkProtocols(array | Closure | null $protocols): static
    {
        $this->linkProtocols = $protocols;

        return $this;
    }

    public function getRichContent(Context $context): RichContent
    {
        $content = $this->richContent === null ? RichContent::make() : clone $this->richContent;
        $protocols = $this->evaluate($this->linkProtocols, $context->inside(''));
        $colors = $this->evaluate($this->textColors, $context->inside(''));
        $blocks = $this->evaluate($this->customBlocks, $context->inside(''));
        $providers = $this->getLocalMentionProviders($context);

        if ($blocks !== null) {
            $content->customBlocks($blocks);
        }

        if ($providers !== null) {
            $content->mentions($providers);
        }

        if ($protocols !== null) {
            $content->linkProtocols($protocols);
        }

        if ($colors !== null) {
            $content->textColors($colors);
        }

        return $content
            ->upload(parent::getUpload() ?? $content->getUpload())
            ->json($this->isJson($context))
            ->plugins($this->getLocalPlugins($context))
            ->customTextColors($this->hasCustomTextColors($context));
    }

    /** @return list<string> */
    public function getLinkProtocols(Context $context): array
    {
        return $this->getRichContent($context)->getLinkProtocols();
    }

    /** @param array<string, string | TextColor> | Closure | null $colors */
    public function textColors(array | Closure | null $colors): static
    {
        $this->textColors = $colors;

        return $this;
    }

    /** @return array<string, TextColor> */
    public function getTextColors(Context $context): array
    {
        return $this->getRichContent($context)->getTextColors();
    }

    /** @return array<string, array{color: string, darkColor: string}> */
    public function getTextColorsForJs(Context $context): array
    {
        return array_map(static fn (TextColor $color): array => [
            'color' => (string) $color->getColor(),
            'darkColor' => (string) $color->getDarkColor(),
        ], $this->getTextColors($context));
    }

    /** @param bool | Expression<bool> | Closure | null $condition */
    public function customTextColors(bool | Expression | Closure | null $condition = true): static
    {
        $this->hasCustomTextColors = $condition;

        return $this;
    }

    public function hasCustomTextColors(Context $context): bool
    {
        if ($this->hasCustomTextColors instanceof Expression) {
            return $this->evaluateBoolean($this->hasCustomTextColors, $context);
        }

        return $this->evaluate($this->hasCustomTextColors, $context->inside('')) ?? $this->richContent?->hasCustomTextColors() ?? false;
    }

    /** @param array<RichContentPlugin | Closure> | Closure $extensions */
    public function plugins(array | Closure $extensions): static
    {
        $this->plugins = [...$this->plugins, ...array_values(Arr::wrap($extensions))];

        return $this;
    }

    /** @return list<RichContentPlugin> */
    protected function getLocalPlugins(?Context $context): array
    {
        $plugins = [];

        foreach ($this->plugins as $plugin) {
            if ($plugin instanceof Closure) {
                if ($context !== null) {
                    array_push($plugins, ...Arr::wrap($this->evaluate($plugin, $context->inside(''))));
                }
            } else {
                $plugins[] = $plugin;
            }
        }

        return $plugins;
    }

    /** @return list<RichContentPlugin> */
    public function getPlugins(?Context $context = null): array
    {
        return [...$this->richContent?->getPlugins() ?? [], ...$this->getLocalPlugins($context)];
    }

    /** @return list<string> */
    public function getTipTapJsExtensions(Context $context): array
    {
        $extensions = [];

        foreach ($this->getPlugins($context) as $plugin) {
            array_push($extensions, ...$plugin->getTipTapJsExtensions());
        }

        return $extensions;
    }

    /** @param array<RichEditorTool | Closure> | Closure $tools */
    public function tools(array | Closure $tools): static
    {
        $this->tools = [...$this->tools, ...array_values(Arr::wrap($tools))];

        return $this;
    }

    /** @return array<string, RichEditorTool> */
    public function getTools(Context $context): array
    {
        $tools = [];

        foreach ($this->tools as $tool) {
            array_push($tools, ...Arr::wrap($this->evaluate($tool, $context->inside(''))));
        }

        foreach ($this->getPlugins($context) as $plugin) {
            array_push($tools, ...$plugin->getEditorTools());
        }

        $resolved = [];

        foreach ($tools as $tool) {
            $resolved[$tool->getName()] = (clone $tool)->editor($this);
        }

        return $resolved;
    }

    /** @param string | Expression<string | null> | Closure | null $height */
    public function minHeight(string | Expression | Closure | null $height): static
    {
        $this->minHeight = $height;

        return $this;
    }

    public function getMinHeight(Context $context): ?string
    {
        return $context->prop('minHeight', $this->minHeight, $this);
    }

    /** @param string | Expression<string | null> | Closure | null $height */
    public function maxHeight(string | Expression | Closure | null $height): static
    {
        $this->maxHeight = $height;

        return $this;
    }

    public function getMaxHeight(Context $context): ?string
    {
        return $context->prop('maxHeight', $this->maxHeight, $this);
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function stickyToolbar(bool | Expression | Closure $condition = true): static
    {
        $this->hasStickyToolbar = $condition;

        return $this;
    }

    public function hasStickyToolbar(Context $context): bool
    {
        return $this->evaluateBoolean($this->hasStickyToolbar, $context, 'stickyToolbar');
    }

    /** @param bool | Expression<bool> | Closure $condition */
    public function stickyPanels(bool | Expression | Closure $condition = true): static
    {
        $this->hasStickyPanels = $condition;

        return $this;
    }

    public function hasStickyPanels(Context $context): bool
    {
        return $this->evaluateBoolean($this->hasStickyPanels, $context, 'stickyPanels');
    }

    /** @param string | Expression<string | null> | Closure | null $panel */
    public function activePanel(string | Expression | Closure | null $panel): static
    {
        $this->activePanel = $panel;

        return $this;
    }

    public function getActivePanel(Context $context): ?string
    {
        return $context->prop('activePanel', $this->activePanel, $this);
    }

    /** @param string | Expression<string> | Closure | null $loadingPlaceholder */
    public function loadingPlaceholder(string | Expression | Closure | null $loadingPlaceholder): static
    {
        $this->loadingPlaceholder = $loadingPlaceholder;

        return $this;
    }

    public function getLoadingPlaceholder(Context $context): string
    {
        $default = Localization::get('filament::loading.label');
        $placeholder = $this->loadingPlaceholder;
        $text = $this->evaluateText($placeholder instanceof Expression ? $placeholder->orIfBlank($default) : $placeholder, $context, 'loadingPlaceholder');

        return blank($text) ? $default : $text;
    }

    public function getBrowserStateFormat(): string
    {
        return 'tiptap';
    }

    public function validateBrowserState(string $path, mixed $value): void
    {
        if ($value === null) {
            return;
        }

        if (is_array($value) && count($value) === 1 && is_string($value['document'] ?? null)) {
            $document = json_decode($value['document'], depth: 210);

            if (is_object($document) && ($document->type ?? null) === 'doc' && is_array($document->content ?? null)) {
                return;
            }
        }

        throw ValidationException::withMessages([$path => Localization::get('filament-forms::validation.rich_editor.document')]);
    }

    public function toBrowser(Context $context, mixed $value): mixed
    {
        $document = $this->getRichContent($context)->getRenderer(is_array($value) || is_string($value) ? $value : null)->toStorageArray();

        // A document is one field value, regardless of how many paragraphs it contains.
        return $document['content'] === [] ? null : ['document' => json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
    }

    public function toSubmitted(Context $context, mixed $value): mixed
    {
        $content = $this->getRichContent($context);
        $renderer = $content->getRenderer(is_array($value) || is_string($value) ? $value : null);
        $document = $renderer->toStorageArray();

        if (! $this->hasContent($document)) {
            return null;
        }

        return $content->isJson() ? $document : $renderer->toStorageHtml();
    }

    /** @param array<mixed> $node */
    private function hasContent(array $node): bool
    {
        return match ($node['type'] ?? null) {
            'text' => is_string($node['text'] ?? null) && (bool) preg_match('/\S/u', $node['text']),
            'hardBreak' => false,
            'doc', 'paragraph', 'heading', 'codeBlock', 'lead', 'blockquote', 'bulletList', 'orderedList', 'listItem' => is_array($node['content'] ?? null) && array_any($node['content'], fn (mixed $child): bool => is_array($child) && $this->hasContent($child)),
            // Layouts and registered nodes may render entirely from attributes.
            default => true,
        };
    }

    public function getSubmissionRules(Context $context, mixed $wireValue): array
    {
        return [
            $this->getCustomBlockRule($context),
            $this->getMentionRule($context),
            ...$this->getFileAttachmentRules($context),
        ];
    }

    protected function getTypeRules(Context $context): array
    {
        $rules = $this->getLengthValidationRules($context);

        if ($rules === []) {
            return [];
        }

        return [function (string $attribute, mixed $value, Closure $fail) use ($context, $rules): void {
            $text = $this->getRichContent($context)->getRenderer(is_array($value) || is_string($value) ? $value : null)
                ->mergeTags([])->mentions([])->toText();
            // Laravel skips length rules on blank strings. A layout can be present with no text.
            $validator = Validator::make(['text' => str($text)], ['text' => $rules], $this->getValidationMessages($context), ['text' => $this->getValidationAttribute($context)]);

            foreach ($validator->errors()->all() as $message) {
                $fail($message);
            }
        }];
    }

    public function getMethods(): array
    {
        $methods = [...parent::getMethods(), ...$this->getMentionMethods()];

        if ($this->customBlocks === null && ! $this->richContent?->getCustomBlocks()) {
            return $methods;
        }

        return [...$methods, 'getCustomBlockPreviewsForJs' => Method::make(function (Context $context, array $arguments): array {
            $blocks = $arguments['customBlocks'] ?? null;

            if (! is_array($blocks)) {
                abort(422);
            }

            return $this->getCustomBlockPreviewsForJs($context, $blocks);
        })];
    }

    public function validate(): void
    {
        $this->getMentionProviders();
    }

    public function getProps(Context $context): array
    {
        $editor = $this->withResolvedToolbarSettings($context);
        $tools = $editor->getTools($context);
        $extensions = $editor->getTipTapJsExtensions($context);
        $blocks = $editor->getCustomBlockProps($context);
        $mergeTags = $editor->getMergeTags($context);
        $mentions = $editor->getMentionsForJs($context);
        $buttons = $editor->getToolbarButtons($context);
        $serialize = static fn (array $buttons): array => array_map(
            static fn (mixed $button): mixed => $button instanceof ToolbarButtonGroup ? $button->getProps($context) : $button,
            $buttons,
        );
        $floatingToolbars = [];

        foreach ($editor->getFloatingToolbars($context) as $node => $floatingButtons) {
            $floatingToolbars[] = ['node' => $node, 'buttons' => $serialize($floatingButtons)];
        }

        return [
            ...parent::getProps($context),
            'placeholder' => $this->getPlaceholder($context),
            'loadingPlaceholder' => $this->getLoadingPlaceholder($context),
            'linkProtocols' => $editor->getLinkProtocols($context),
            'minHeight' => $this->getMinHeight($context),
            'maxHeight' => $this->getMaxHeight($context),
            'stickyToolbar' => $this->hasStickyToolbar($context),
            'toolbarButtons' => array_map($serialize, $buttons),
            'floatingToolbars' => $floatingToolbars,
            'textColors' => (object) $editor->getTextColorsForJs($context),
            ...$blocks,
            ...($mergeTags === [] ? [] : [
                'mergeTags' => $this->transformMentionItemsForJs($mergeTags),
                'noMergeTagSearchResultsMessage' => Html::content($this->getNoMergeTagSearchResultsMessage($context)),
            ]),
            ...($mentions === [] ? [] : ['mentions' => $mentions]),
            ...($blocks === [] && $mergeTags === [] ? [] : ['activePanel' => $this->getActivePanel($context), 'stickyPanels' => $this->hasStickyPanels($context)]),
            ...$editor->getFileAttachmentProps($context, $buttons),
            ...($tools === [] ? [] : ['tools' => array_map(static fn (RichEditorTool $tool): array => $tool->getProps($context), array_values($tools))]),
            ...($extensions === [] ? [] : ['extensions' => $extensions]),
        ];
    }

    protected function hasDynamicPlugins(): bool
    {
        return array_any($this->plugins, static fn (RichContentPlugin | Closure $plugin): bool => $plugin instanceof Closure);
    }

    protected function withResolvedToolbarSettings(Context $context): static
    {
        if (! $this->hasDynamicPlugins() && ! ($this->hasFileAttachments instanceof Closure) && ! ($this->customBlocks instanceof Closure)
            && ! ($this->mergeTags instanceof Closure) && ! ($this->mentions instanceof Closure)) {
            return $this;
        }

        $editor = clone $this;
        $editor->plugins = $this->getLocalPlugins($context);
        $editor->customBlocks = $this->evaluate($this->customBlocks, $context->inside(''));
        $editor->mergeTags = $this->evaluate($this->mergeTags, $context->inside(''));
        $editor->mentions = $this->getLocalMentionProviders($context);

        if ($this->getUpload() !== null && $context->getAncestorDrafts() === []) {
            $editor->hasFileAttachments = $this->evaluate($this->hasFileAttachments, $context->inside(''));
        }

        return $editor;
    }

    /** @return array<string, Modal> */
    public function getDefaultActions(?Context $context = null): array
    {
        $actions = [
            'grid' => GridAction::make(),
            'textColor' => TextColorAction::make(),
            'link' => Modal::make()
                ->heading(static fn (): string => Localization::get('filament-forms::components.rich_editor.actions.link.modal.heading'))
                ->width(Width::Large)
                ->submitActionLabel(static fn (): string => Localization::get('filament-forms::components.rich_editor.actions.apply.label'))
                ->lazy()
                ->schema(function (Context $context): array {
                    $content = $this->getRichContent($context);

                    return [Form::make('link')->submitActionLabel(null)
                        ->fillUsing(static fn (array $arguments): array => [
                            'url' => is_string($arguments['url'] ?? null) ? $arguments['url'] : '',
                            'shouldOpenInNewTab' => ($arguments['shouldOpenInNewTab'] ?? false) === true,
                        ])
                        ->schema([
                            TextInput::make('url')->label(Localization::get('filament-forms::components.rich_editor.actions.link.modal.form.url.label'))->inputMode('url')->autofocus()->trim()
                                ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($content): void {
                                    if (! is_string($value) || ! $content->allowsLink($value)) {
                                        $fail(Localization::get('filament-forms::validation.rich_editor.link'));
                                    }
                                }),
                            Checkbox::make('shouldOpenInNewTab')->label(Localization::get('filament-forms::components.rich_editor.actions.link.modal.form.should_open_in_new_tab.label')),
                        ])];
                })
                ->applyUsing('link', static fn (array $data): array => $data),
        ];

        if ($this->getUpload() !== null) {
            $actions['attachFiles'] = Modal::make()
                ->heading(static fn (): string => Localization::get('filament-forms::components.rich_editor.actions.attach_files.modal.heading'))
                ->width(Width::Large)
                ->submitActionLabel(static fn (): string => Localization::get('filament-forms::components.rich_editor.actions.apply.label'))
                ->lazy()
                ->schema(static fn (Context $context, RichEditor $component): array => [Form::make('attachFiles')->submitActionLabel(null)
                    ->fillUsing(static fn (array $arguments): array => [
                        'alt' => is_string($arguments['alt'] ?? null) ? $arguments['alt'] : '',
                        'width' => is_int($arguments['width'] ?? null) ? $arguments['width'] : null,
                    ])
                    ->schema([
                        TextInput::make('alt')->label(Localization::get('filament-forms::components.rich_editor.actions.attach_files.modal.form.alt.label'))->maxLength(1000)->autofocus(),
                        TextInput::make('width')->label(Localization::get('filament-forms::components.rich_editor.actions.attach_files.modal.form.width.label'))
                            ->integer()->minValue(1)->maxValue(10_000)->visible($component->hasResizableImages($context)),
                    ])])
                ->applyUsing('attachFiles', static fn (array $data): array => $data);
        }

        foreach ($this->getPlugins($context) as $plugin) {
            $actions = [...$actions, ...$plugin->getEditorActions()];
        }

        foreach ($this->getCustomBlocks($context) as $block) {
            $action = $this->getCustomBlockAction($block);
            $modal = $action->getActionFormModal($context);

            if ($modal instanceof Modal) {
                $actions[$action->getKey()] = $modal;
            }
        }

        return $actions;
    }
}
