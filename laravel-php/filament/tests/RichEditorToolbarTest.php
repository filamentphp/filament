<?php

use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\Plugins\Contracts\HasToolbarButtons;
use Filament\Forms\Components\RichEditor\Plugins\Contracts\RichContentPlugin;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Filament\Forms\Components\RichEditor\RichEditorTool;
use Filament\Forms\Components\RichEditor\TextColor;
use Filament\Forms\Components\RichEditor\ToolbarButtonGroup;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Modal;
use Filament\Upload;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Validator;

class CitationToolbarPlugin implements HasToolbarButtons, RichContentPlugin
{
    public function getTipTapPhpExtensions(): array
    {
        return [];
    }

    public function getTipTapJsExtensions(): array
    {
        return ['citation'];
    }

    public function getEditorTools(): array
    {
        return [RichEditorTool::make('insertCitation')->action('citation')];
    }

    public function getEditorActions(): array
    {
        return ['citation' => Modal::make()->heading('Citation')->schema([
            Form::make('source')->schema([TextInput::make('author')->required()]),
        ])->applyUsing('source', static fn (array $data): array => $data)];
    }

    public function getEnabledToolbarButtons(): array
    {
        return [['insertCitation', 'h1', 'h3']];
    }

    public function getDisabledToolbarButtons(): array
    {
        return ['bold'];
    }
}

function registerToolbarEditor(RichEditor $editor): void
{
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('post')->schema([TextInput::make('format')->default('essay'), $editor]),
    ])])->register();
}

function toolbarActionRequest(string $name, array $state, ?string $form = null): array
{
    return [
        'component' => 'post.body', 'method' => 'applySurface', 'state' => ['format' => 'essay', 'body' => null],
        'arguments' => ['surface' => $name, 'key' => $name, 'request' => [
            'component' => $form ?? $name, 'method' => 'submit', 'state' => $state, 'arguments' => (object) [],
        ]],
    ];
}

it('translates editor controls, dialogs and validation in the request locale', function (): void {
    registerToolbarEditor(RichEditor::make('body')
        ->loadingPlaceholder(Expression::when(Expression::state('format')->is('essay'), then: '', otherwise: 'Please wait'))
        ->customTextColors());
    app()->setLocale('ar');

    $page = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.props.loadingPlaceholder', 'جارٍ التحميل…')
        ->assertJsonPath('props.page.schema.0.schema.1.surfaces.grid.props.heading', 'شبكة')
        ->assertJsonPath('props.page.schema.0.schema.1.surfaces.link.props.heading', 'رابط')
        ->assertJsonPath('props.page.schema.0.schema.1.surfaces.textColor.props.heading', 'لون النص')
        ->assertJsonPath('props.page.schema.0.schema.1.surfaces.textColor.props.submitActionLabel', 'تطبيق');
    expect($page->json('props.localization.translations'))->toMatchArray([
        'filament-forms::components.rich_editor.tools.bold' => 'عريض',
        'filament-forms::components.rich_editor.tools.grid_add_column_before' => 'إضافة عمود قبل',
        'filament-forms::components.rich_editor.details.collapse' => 'طي محتوى التفاصيل',
    ])->not->toHaveKey('filament-forms::components.rich_editor.actions.link.modal.heading');

    $prepare = fn (string $surface) => $this->postJson('/admin/dashboard', [
        'component' => 'post.body', 'method' => 'prepareSurface', 'state' => ['body' => null], 'arguments' => ['surface' => $surface],
    ])->assertOk();

    $prepare('grid')->assertJsonPath('result.schema.0.schema.0.props.placeholder', 'بدون')
        ->assertJsonPath('result.schema.0.schema.0.props.options.0.value', 'two')
        ->assertJsonPath('result.schema.0.schema.0.props.options.0.label', 'عمودان')
        ->assertJsonPath('result.schema.0.schema.1.props.optionLabels.lg', 'كبير')
        ->assertJsonPath('result.schema.0.schema.3.props.label', 'الأعمدة')
        ->assertJsonPath('result.schema.0.schema.4.props.label', 'امتداد البداية')
        ->assertJsonPath('result.schema.0.schema.5.props.label', 'امتداد النهاية');
    $prepare('link')->assertJsonPath('result.schema.0.schema.0.props.label', 'الرابط')
        ->assertJsonPath('result.schema.0.schema.1.props.label', 'فتح في تبويب جديد');
    $prepare('textColor')->assertJsonPath('result.schema.0.schema.0.props.label', 'اللون')
        ->assertJsonPath('result.schema.0.schema.1.props.label', 'لون مخصص');

    $this->postJson('/admin/dashboard', toolbarActionRequest('link', ['url' => 'not a link']))
        ->assertOk()->assertJsonPath('result.errors.url', 'أدخل رابطًا صالحًا.');
    $this->postJson('/admin/dashboard', [
        'component' => 'post.body', 'method' => 'prepareSurface', 'state' => ['body' => 'invalid'], 'arguments' => ['surface' => 'link'],
    ])->assertUnprocessable()->assertJsonPath('errors.body.0', 'يجب أن تكون قيمة المحرر مستندًا.');

    app()->setLocale('en');
    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.props.loadingPlaceholder', 'Loading…')
        ->assertJsonPath('props.page.schema.0.schema.1.surfaces.link.props.heading', 'Link');
    $prepare('link')->assertJsonPath('result.schema.0.schema.1.props.label', 'Open in a new tab');
});

it('resolves preconfigured default color labels per request without translating application colors', function (): void {
    $colors = TextColor::getDefaults();
    registerToolbarEditor(RichEditor::make('body')->textColors(['red' => $colors['red'], 'blue' => 'Brand']));
    $request = [
        'component' => 'post.body', 'method' => 'prepareSurface', 'state' => ['body' => null], 'arguments' => ['surface' => 'textColor'],
    ];

    app()->setLocale('ar');
    $this->postJson('/admin/dashboard', $request)->assertOk()
        ->assertJsonPath('result.schema.0.schema.0.props.options.0.value', 'red')
        ->assertJsonPath('result.schema.0.schema.0.props.options.0.label.plain', 'أحمر')
        ->assertJsonPath('result.schema.0.schema.0.props.options.1.label.plain', 'Brand');

    Lang::addLines(['components.rich_editor.actions.text_color.modal.form.color.options.red' => 'قرمزي'], 'ar', 'filament-forms');
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonPath('result.schema.0.schema.0.props.options.0.label.plain', 'قرمزي');

    app()->setLocale('en');
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonPath('result.schema.0.schema.0.props.options.0.label.plain', 'Red');
});

it('applies plugin changes before ordered editor changes without mutating shared dropdowns', function (): void {
    $context = app(Context::class);
    $context->set('format', 'essay');
    $headings = ToolbarButtonGroup::make('Heading', static fn (Get $get): array => $get('format') === 'essay' ? ['h1', 'h2'] : ['h2'])
        ->icon(static fn (RichEditor $component): string => $component->getName() . '-heading')
        ->textualButtons(static fn (ToolbarButtonGroup $toolbarButtonGroup): bool => $toolbarButtonGroup->getName() === 'Heading');
    $editor = RichEditor::make('body')
        ->richContent(RichContent::make()->plugins([new CitationToolbarPlugin]))
        ->disableAllToolbarButtons()
        ->toolbarButtons(['bold', 'italic', [], 'link', [$headings], ['underline']])
        ->floatingToolbars(static fn (): array => ['heading' => [$headings]])
        ->disableToolbarButtons(static fn (): array => ['h2', 'h3', 'underline'])
        ->enableToolbarButtons(['bold', ['h1', 'bold', 'strike', 'strike']]);

    $props = $editor->getProps($context);
    expect($props['toolbarButtons'])->toBe([
        ['italic', 'link'],
        [['label' => 'Heading', 'buttons' => ['h1'], 'icon' => 'body-heading', 'textualButtons' => true]],
        ['insertCitation'], ['bold'], ['strike'],
    ])->and($props['floatingToolbars'][0]['buttons'][0]['buttons'])->toBe(['h1', 'h2'])
        ->and($editor->hasToolbarButton(['h2', 'h1'], $context))->toBeTrue()
        ->and($editor->hasToolbarButton('h2', $context))->toBeFalse();

    $context->set('format', 'note');
    expect($editor->getToolbarButtons($context))->toBe([['italic', 'link'], ['insertCitation', 'h1'], ['bold'], ['strike']]);

    $editor->disableAllToolbarButtons()->enableToolbarButtons(['undo', 'redo'])->disableAllToolbarButtons(false);
    expect($editor->getToolbarButtons($context))->toBe([['undo', 'redo']]);
});

it('resets settings to shared colors and default toolbars and resolves field callbacks in their context', function (): void {
    $context = app(Context::class);
    $context->set('format', 'essay');
    $shared = RichContent::make()->textColors(['brand' => TextColor::make('Brand', '#123456', '#abcdef')])->customTextColors();
    $editor = RichEditor::make('body')->richContent($shared)
        ->textColors(static fn (): array => ['#0ea5e9' => 'Sky'])->customTextColors(false)
        ->minHeight(null)->maxHeight(static fn (Get $get): string => $get('format') === 'essay' ? '32rem' : '14rem')
        ->stickyToolbar(Expression::state('format')->is('essay'))
        ->toolbarButtons(static fn (): array => ['textColor'])->floatingToolbars([]);

    $props = $editor->getProps($context);
    expect($props['minHeight'])->toBeNull()
        ->and($props['maxHeight'])->toBe('32rem')
        ->and($props['stickyToolbar'])->toBeTrue()
        ->and($props['toolbarButtons'])->toBe([['textColor']])
        ->and($props['floatingToolbars'])->toBe([])
        ->and((array) $props['textColors'])->toBe(['#0ea5e9' => ['color' => '#0ea5e9', 'darkColor' => '#0ea5e9']])
        ->and($editor->getRichContent($context)->hasCustomTextColors())->toBeFalse();

    $editor->toolbarButtons(null)->floatingToolbars(null)->textColors(null)->customTextColors(static fn (): ?bool => null);
    expect($editor->hasCustomToolbarButtons($context))->toBeFalse()
        ->and($editor->getToolbarButtons($context))->toBe($editor->getDefaultToolbarButtons())
        ->and($editor->getFloatingToolbars($context))->toBe($editor->getDefaultFloatingToolbars())
        ->and($editor->getTextColorsForJs($context))->toBe(['brand' => ['color' => '#123456', 'darkColor' => '#abcdef']])
        ->and($editor->hasCustomTextColors($context))->toBeTrue();
});

it('uses the configured renderer to count text for length validation', function (): void {
    $content = new class extends RichContent
    {
        public function getRenderer(array | string | null $content): RichContentRenderer
        {
            return new class($content) extends RichContentRenderer
            {
                public function toText(): string
                {
                    return str_replace('{{name}}', 'Ada', parent::toText());
                }
            };
        }
    };
    $editor = RichEditor::make('body')->richContent($content)->length(3);
    $rules = ['body' => $editor->getRules(app(Context::class))];

    expect(Validator::make(['body' => '<p>{{name}}</p>'], $rules)->passes())->toBeTrue()
        ->and(Validator::make(['body' => '<p>{{name}}!</p>'], $rules)->passes())->toBeFalse();
});

it('binds named tools and plugin modals to the current editor and rechecks dynamic plugins on apply', function (): void {
    registerToolbarEditor(RichEditor::make('body')
        ->tools([RichEditorTool::make('insertCitation')->label('Overridden')])
        ->tools(static fn (): RichEditorTool => RichEditorTool::make('formatQuote')
            ->action()->icon('quote')->iconAlias('quote-alias')->hiddenLabel(false)->toggle()
            ->label(static fn (RichEditorTool $tool): string => 'Quote ' . $tool->getEditor()->getName())
            ->activeKey('blockquote')->activeOptions(static fn (Get $get): array => ['format' => $get('format')])
            ->disabledWhenNotActive()->activeStyling(false)->extraAttributes(['class' => 'quote'])->extraAttributes(['class' => 'custom'], merge: true))
        ->plugins(static fn (Get $get): array => $get('format') === 'essay' ? [new CitationToolbarPlugin] : [])
        ->surface('formatQuote', Modal::make()->heading('Quote')));

    $node = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.schema.1');
    expect($node['props']['tools'])->toEqual([
        ['name' => 'insertCitation', 'label' => 'Insert citation', 'action' => 'citation'],
        [
            'name' => 'formatQuote', 'label' => 'Quote body', 'action' => 'formatQuote', 'icon' => 'quote', 'iconAlias' => 'quote-alias',
            'activeKey' => 'blockquote', 'activeOptions' => ['format' => 'essay'], 'toggle' => true, 'disabledWhenNotActive' => true,
            'activeStyling' => false, 'hiddenLabel' => false, 'extraAttributes' => ['class' => 'quote custom'],
        ],
    ])->and($node['props']['extensions'])->toBe(['citation'])
        ->and($node['surfaces'])->toHaveKeys(['citation', 'formatQuote', 'link', 'grid', 'textColor']);

    $request = toolbarActionRequest('citation', ['author' => 'Ada', 'extra' => 'Ignored'], 'source');
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonPath('result.result', ['author' => 'Ada']);
    $request['state']['format'] = 'note';
    $this->postJson('/admin/dashboard', $request)->assertNotFound();
});

it('only accepts pixel widths when `resizableImages()` resolves true on the parent form', function (): void {
    registerToolbarEditor(RichEditor::make('body')->upload(Upload::make('pictures'))
        ->resizableImages(static fn (Get $get): bool => $get('format') === 'essay'));

    $apply = toolbarActionRequest('attachFiles', ['alt' => 'Ridge', 'width' => 10_001]);
    $this->postJson('/admin/dashboard', $apply)->assertOk()->assertJsonStructure(['result' => ['errors' => ['width']]]);
    $apply['arguments']['request']['state']['width'] = null;
    $this->postJson('/admin/dashboard', $apply)->assertOk()->assertJsonPath('result.result', ['alt' => 'Ridge', 'width' => null]);
    $apply['state']['format'] = 'note';
    $apply['arguments']['request']['state']['width'] = 350;
    $this->postJson('/admin/dashboard', $apply)->assertOk()->assertJsonPath('result.result', ['alt' => 'Ridge']);
});

it('applies grid presets to editable spans and validates symmetric and asymmetric grids', function (): void {
    registerToolbarEditor(RichEditor::make('body'));
    $state = $this->postJson('/admin/dashboard', [
        'component' => 'post.body', 'method' => 'prepareSurface', 'state' => ['body' => null], 'arguments' => ['surface' => 'grid'],
    ])->assertOk()->json('result.schema.0.props.state');
    expect($state['columns'])->toBe(2)->and($state['fromBreakpoint'])->toBe('lg');

    $preset = toolbarActionRequest('grid', [...$state, 'preset' => 'two_end_fourth']);
    $preset['method'] = 'surface';
    $preset['arguments']['request']['method'] = 'afterStateUpdated';
    $preset['arguments']['request']['updated'] = ['preset'];
    $preset['arguments']['request']['old'] = $state;
    $draft = $this->postJson('/admin/dashboard', $preset)->assertOk()->json('result.state');
    expect($draft['isAsymmetric'])->toBeTrue()->and($draft['startSpan'])->toBe(3)->and($draft['endSpan'])->toBe(1);

    $this->postJson('/admin/dashboard', toolbarActionRequest('grid', [...$draft, 'endSpan' => 2]))->assertOk()
        ->assertJsonPath('result.result', ['columns' => [3, 2], 'fromBreakpoint' => 'lg']);
    $this->postJson('/admin/dashboard', toolbarActionRequest('grid', [...$draft, 'startSpan' => 13]))->assertOk()
        ->assertJsonStructure(['result' => ['errors' => ['startSpan']]]);
    $this->postJson('/admin/dashboard', toolbarActionRequest('grid', ['columns' => 4, 'fromBreakpoint' => 'sm']))->assertOk()
        ->assertJsonPath('result.result', ['columns' => [1, 1, 1, 1], 'fromBreakpoint' => 'sm']);
    $this->postJson('/admin/dashboard', toolbarActionRequest('grid', ['columns' => 1000, 'fromBreakpoint' => 'bogus']))->assertOk()
        ->assertJsonStructure(['result' => ['errors' => ['columns', 'fromBreakpoint']]]);
});

it('mounts the selected color and accepts only the allowed palette or a validated custom color', function (): void {
    registerToolbarEditor(RichEditor::make('body')->textColors(['brand' => TextColor::make('Brand', '#123456')])
        ->customTextColors(static fn (Get $get): bool => $get('format') === 'essay'));

    foreach (['brand' => 'color', '#abc' => 'customColor'] as $color => $field) {
        $state = $this->postJson('/admin/dashboard', [
            'component' => 'post.body', 'method' => 'prepareSurface', 'state' => ['format' => 'essay', 'body' => null],
            'arguments' => ['surface' => 'textColor', 'mount' => ['color' => $color]],
        ])->assertOk()->assertJsonPath("result.schema.0.props.state.{$field}", $color)->json('result.schema.0.props.state');
        $this->postJson('/admin/dashboard', toolbarActionRequest('textColor', $state))->assertOk()->assertJsonPath('result.result', ['color' => $color]);
    }

    foreach (['color' => 'unknown', 'customColor' => 'not-a-color'] as $field => $invalid) {
        $this->postJson('/admin/dashboard', toolbarActionRequest('textColor', [$field => $invalid]))->assertOk()
            ->assertJsonStructure(['result' => ['errors' => [$field]]]);
    }

    $request = toolbarActionRequest('textColor', ['color' => null, 'customColor' => '#abc']);
    $request['state']['format'] = 'note';
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertJsonPath('result.result', ['color' => null]);
});
