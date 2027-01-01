<?php

use Filament\Actions\Action;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\MentionProvider;
use Filament\Forms\Components\RichEditor\Plugins\Contracts\RichContentPlugin;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\RichEditor\RichContentCustomBlock;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Filament\Forms\Components\RichEditor\TextColor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Html;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Section;
use Illuminate\Support\HtmlString;
use Tiptap\Core\Mark;
use Tiptap\Core\Node;
use Tiptap\Marks\Bold;
use Tiptap\Marks\Highlight;

it('round trips stored HTML and documents with browser-style recovery', function (): void {
    $cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/rich-editor.json'), flags: JSON_THROW_ON_ERROR);

    foreach ($cases as $case) {
        $renderer = RichContentRenderer::make($case->html);
        expect($renderer->toHtml())->toBe($case->expected)
            ->and(RichContentRenderer::make($renderer->toArray())->toHtml())->toBe($case->expected)
            ->and(RichContentRenderer::make($case->expected)->toHtml())->toBe($case->expected);
    }
});

it('uses the configured palette for both modes and can restore the shared colors', function (): void {
    $brand = TextColor::make('Brand', '#123456', darkColor: '#abcdef');
    $content = RichContent::make()->textColors(['brand' => $brand, '#fff' => 'White'])->customTextColors();
    $renderer = $content->getRenderer('<span class="color" data-color="brand" style="position:fixed">Logo</span>');

    expect($content->getTextColors()['brand'])->toBe($brand)
        ->and($content->getTextColors()['#fff']->getLabel())->toBe('White')
        ->and($content->getTextColors()['#fff']->getDarkColor())->toBe('#fff')
        ->and($content->hasCustomTextColors())->toBeTrue()
        ->and($content->customTextColors(false)->hasCustomTextColors())->toBeFalse()
        ->and($renderer->textColors(['brand' => TextColor::make('New', '#fee')])->toHtml())->toContain('--color: #fee; --dark-color: #fee')
        ->and($renderer->textColors(null)->toHtml())->toBe('<p><span data-color="brand" class="color" style="--color: #123456; --dark-color: #abcdef">Logo</span></p>')
        ->and($renderer->toArray()['content'][0]['content'][0]['marks'])->toBe([['type' => 'textColor', 'attrs' => ['data-color' => 'brand']]])
        ->and($content->textColors(null)->getTextColors()['red']->getColor())->toBe('oklch(0.577 0.245 27.325)');
});

it('only emits an explicit non-default `textAlign` style', function (string $alignment): void {
    $renderer = RichContentRenderer::make("<p style=\"text-align: {$alignment}\">Title</p>");

    expect($renderer->toArray()['content'][0]['attrs']['textAlign'])->toBe($alignment)
        ->and($renderer->toHtml())->toBe($alignment === 'start' ? '<p>Title</p>' : "<p style=\"text-align: {$alignment};\">Title</p>");
})->with(['start', 'center', 'end', 'justify', 'left', 'right']);

it('normalizes grid attributes and rejects injected CSS before the document reaches the editor', function (): void {
    $renderer = RichContentRenderer::make(['type' => 'doc', 'content' => [[
        'type' => 'grid', 'attrs' => ['data-cols' => '2); position:fixed', 'data-from-breakpoint' => 'bad'],
        'content' => [[
            'type' => 'gridColumn', 'attrs' => ['data-col-span' => ['bad'], 'style' => 'position:fixed'],
            'content' => [[
                'type' => 'paragraph', 'attrs' => ['textAlign' => 'left; position:fixed'],
                'content' => [['type' => 'text', 'text' => 'Kept', 'marks' => [['type' => 'textColor', 'attrs' => ['data-color' => 'rgb(1 2 3); position:fixed']]]]],
            ]],
        ]],
    ]]]);
    $grid = $renderer->toArray()['content'][0];

    expect($grid['attrs'])->toBe(['data-cols' => 2, 'data-from-breakpoint' => 'md'])
        ->and($grid['content'][0]['attrs'])->toBe(['data-col-span' => 1])
        ->and(json_encode($grid))->not->toContain('fixed', 'bad')
        ->and($renderer->toHtml())->toContain('<p>Kept</p>')->not->toContain('fixed', 'bad');
});

it('bounds resized cell widths and the expanded table without losing the text', function (): void {
    $renderer = RichContentRenderer::make('<table><tr><th colspan="2" colwidth="0,10000">A<td colwidth="10001">B</table>');
    $cells = $renderer->toArray()['content'][0]['content'][0]['content'];

    expect($cells[0]['attrs'])->toBe(['colspan' => 2, 'colwidth' => [0, 10_000]])
        ->and($cells[1])->not->toHaveKey('attrs');

    $cells[0]['attrs'] = ['colwidth' => [['bad']], 'rowspan' => 1_000_000, 'colspan' => 1_000_000];
    $renderer->content(['type' => 'doc', 'content' => [['type' => 'table', 'content' => [['type' => 'tableRow', 'content' => $cells]]]]]);
    expect($renderer->toHtml())->toBe('<table><tbody><tr><th><p>A</p></th><td><p>B</p></td></tr></tbody></table>');

    foreach ([
        '<table><tr><td colspan="100" rowspan="2">A<tr><td>B</table>',
        '<table><tr><td colspan="100">A' . str_repeat('<tr><td>B', 100) . '</table>',
    ] as $html) {
        expect($renderer->content($html)->toArray()['content'][0]['type'])->toBe('paragraph')
            ->and($renderer->toText())->toBe(strip_tags($html));
    }
});

function richEditorTestPlugin(): RichContentPlugin
{
    return new class implements RichContentPlugin
    {
        public function getTipTapPhpExtensions(): array
        {
            return [
                app(Highlight::class, ['options' => ['multicolor' => true]]),
                new class extends Bold
                {
                    public function addAttributes(): array
                    {
                        return ['data-kind' => []];
                    }
                },
                new class extends Mark
                {
                    public static $name = 'keyboard';

                    public function parseHTML(): array
                    {
                        return [['tag' => 'kbd', 'getAttrs' => static fn (DOMElement $element): array | false => trim($element->textContent) === '' ? false : []]];
                    }

                    public function renderHTML($mark): array
                    {
                        return ['kbd', ['onclick' => 'attack()', 'style' => 'display:none'], 0];
                    }
                },
                new class extends Mark
                {
                    public static $name = 'citation';

                    public function addAttributes(): array
                    {
                        return ['data-ref' => []];
                    }

                    public function parseHTML(): array
                    {
                        return [['tag' => 'cite[data-ref]']];
                    }

                    public function renderHTML($mark, $HTMLAttributes = []): array
                    {
                        return ['cite', ['class' => 'reference'] + $HTMLAttributes, 0];
                    }
                },
                new class extends Node
                {
                    public static $name = 'note';

                    public function parseHTML(): array
                    {
                        return [['tag' => 'aside[data-kind]']];
                    }

                    public function addAttributes(): array
                    {
                        return [
                            'data-kind' => [], 'title' => [], 'source' => [], 'data-color' => [],
                            'onclick' => [], 'style' => [], 'href' => [], 'class' => [], 'constructor' => [],
                        ];
                    }

                    public function renderHTML($node, $HTMLAttributes = []): array
                    {
                        return ['aside', $HTMLAttributes, 0];
                    }
                },
                new class extends Node
                {
                    public static $name = 'raw';

                    public function renderHTML($node): array
                    {
                        return ['content' => '<script>attack()</script><a href="javascript:attack()">Keep</a><img src=x onerror=attack()>'];
                    }
                },
            ];
        }

        public function getTipTapJsExtensions(): array
        {
            return ['citation'];
        }

        public function getEditorTools(): array
        {
            return [];
        }

        public function getEditorActions(): array
        {
            return [];
        }
    };
}

class RichEditorHeroBlock extends RichContentCustomBlock
{
    public static function getId(): string
    {
        return 'hero';
    }

    public static function configureEditorAction(Action $action): Action
    {
        return $action->authorize(static fn (Get $get): bool => $get('format') !== 'restricted')
            ->schema([TextInput::make('heading')->required()]);
    }

    public static function toPreviewHtml(array $config): string
    {
        return static::toHtml($config, []);
    }

    public static function toHtml(array $config, array $data): string
    {
        $heading = is_string($config['heading'] ?? null) ? $config['heading'] : '';

        return '<section class="hero"><h2>' . e($data['prefix'] ?? '') . e($heading) . '</h2></section>';
    }
}

it('reads block previews only from current registrations without exposing render data', function (): void {
    $content = RichContent::make()->customBlocks(['Layout' => [RichEditorHeroBlock::class => ['prefix' => 'server only']]]);
    $editor = RichEditor::make('body')->richContent($content)
        ->customBlocks(static fn (Get $get): ?array => $get('format') === 'landing' ? null : [])
        ->activePanel('customBlocks')->searchableCustomBlocks()->stickyPanels();
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('post')->schema([TextInput::make('format')->default('landing'), $editor]),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.props.customBlocks.0.label', 'Layout')
        ->assertJsonPath('props.page.schema.0.schema.1.props.customBlocks.0.blocks.0.label', 'Hero')
        ->assertJsonPath('props.page.schema.0.schema.1.props.toolbarButtons.4', ['table', 'customBlocks'])
        ->assertDontSee('server only');

    $request = [
        'component' => 'post.body', 'method' => 'getCustomBlockPreviewsForJs', 'state' => ['format' => 'landing', 'body' => null],
        'arguments' => ['customBlocks' => [
            ['id' => 'missing', 'key' => 1],
            ['id' => 'hero', 'key' => 2, 'config' => ['heading' => '<b>Title</b>'], 'preview' => 'forged'],
        ]],
    ];
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertExactJson(['result' => [[
        'key' => 2, 'label' => 'Hero', 'preview' => '<section class="hero"><h2>&lt;b&gt;Title&lt;/b&gt;</h2></section>', 'shouldApplyProseStylingToPreview' => false,
    ]]]);
    $request['state']['format'] = 'essay';
    $this->postJson('/admin/dashboard', $request)->assertOk()->assertExactJson(['result' => []]);
    $request['arguments']['customBlocks'] = array_fill(0, 101, ['id' => 'hero', 'key' => 1]);
    $this->postJson('/admin/dashboard', $request)->assertUnprocessable();
});

it('rechecks a custom block action before showing, previewing and applying it', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('post')->schema([
            TextInput::make('format')->default('restricted'),
            RichEditor::make('body')->customBlocks([RichEditorHeroBlock::class]),
        ]),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->assertJsonMissingPath('props.page.schema.0.schema.1.props.customBlocks');
    $request = ['component' => 'post.body', 'state' => ['format' => 'restricted', 'body' => null]];
    $this->postJson('/admin/dashboard', $request + ['method' => 'getCustomBlockPreviewsForJs', 'arguments' => ['customBlocks' => [['key' => 1, 'id' => 'hero']]]])
        ->assertOk()->assertExactJson(['result' => []]);
    $request['arguments'] = ['surface' => 'customBlock_6865726f', 'key' => 'customBlock_6865726f', 'mount' => ['mode' => 'edit', 'config' => ['heading' => 'Old']]];
    $this->postJson('/admin/dashboard', $request + ['method' => 'prepareSurface'])->assertNotFound();
    $request['state']['format'] = 'landing';
    $this->postJson('/admin/dashboard', $request + ['method' => 'prepareSurface'])->assertOk()->assertJsonPath('result.schema.0.props.state.heading', 'Old');
    $request['arguments']['request'] = ['component' => 'form', 'method' => 'submit', 'arguments' => (object) [], 'state' => ['heading' => 'New']];
    $request['state']['format'] = 'restricted';
    $this->postJson('/admin/dashboard', $request + ['method' => 'applySurface'])->assertNotFound();
});

it('allows moving and removing unavailable blocks but refuses edits and extra copies', function (bool $json): void {
    $block = ['type' => 'customBlock', 'attrs' => ['id' => 'hero', 'config' => ['options' => ['colors' => ['red', 'blue'], 'size' => 2]]]];
    $stored = ['type' => 'doc', 'content' => [$block]];
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('post')->schema([
            TextInput::make('format'),
            RichEditor::make('body')->json($json)->customBlocks([RichEditorHeroBlock::class])
                ->validationMessages(['custom_block' => 'Use an available block.'])
                ->default($json ? $stored : RichContentRenderer::make($stored)->toStorageHtml()),
        ])->submitUsing(static fn (): null => null),
    ])])->register();

    $submit = fn (array $content, string $format = 'restricted') => $this->postJson('/admin/dashboard', [
        'component' => 'post', 'method' => 'submit',
        'state' => ['format' => $format, 'body' => ['document' => json_encode(['type' => 'doc', 'content' => $content], JSON_PRESERVE_ZERO_FRACTION)]],
    ])->assertOk();

    $block['attrs']['config']['options'] = ['size' => 2.0, 'colors' => ['red', 'blue']];
    $moved = ['type' => 'blockquote', 'content' => [$block]];
    $submit([$moved])->assertJsonStructure(['submitted']);
    $submit([])->assertJsonStructure(['submitted']);
    $submit([$moved, $block])->assertJsonPath('errors.body', 'Use an available block.')->assertJsonMissingPath('submitted');
    $block['attrs']['config']['options']['colors'] = ['blue', 'red'];
    $submit([$block])->assertJsonStructure(['errors' => ['body']]);
    $submit([$block], 'landing')->assertJsonStructure(['submitted']);
})->with([false, true]);

it('only accepts fixed defaults for unavailable blocks in new repeater items', function (): void {
    $stored = '<div data-type="customBlock" data-id="archived" data-config="{&quot;size&quot;:2.0}"></div>';
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('post')->schema([
            Repeater::make('items')->defaultItems(0)->schema([
                TextInput::make('mode'),
                RichEditor::make('fixed')->default($stored),
                RichEditor::make('dynamic')->default(Expression::when(Expression::state('mode')->is('legacy'), $stored, otherwise: null)),
                Section::make('Template')->schema(static fn (Get $get): array => [
                    RichEditor::make('template')->default($get('mode') === 'legacy' ? $stored : null),
                ]),
            ]),
        ])->submitUsing(static fn (): null => null),
    ])])->register();

    $value = ['document' => json_encode(RichContentRenderer::make($stored)->toArray())];
    $this->postJson('/admin/dashboard', [
        'component' => 'post', 'method' => 'submit',
        'state' => ['items' => ['new'], 'items.new.mode' => 'legacy', 'items.new.fixed' => $value, 'items.new.dynamic' => $value, 'items.new.template' => $value],
    ])->assertOk()->assertJsonPath('errors', [
        'items.new.dynamic' => "You can't add or change this block.",
        'items.new.template' => "You can't add or change this block.",
    ]);
});

it('only retains unavailable blocks in a dialog when the server supplied them', function (): void {
    $stored = ['body' => '<div data-type="customBlock" data-id="archived" data-config="{}"></div>'];
    $fills = 0;
    $edit = static fn (string $name): Action => Action::make($name)->schema([TextInput::make('title')->disabled(), RichEditor::make('body')])->action(static fn (array $data): array => $data);
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        $edit('trusted')->fillForm(static function () use (&$fills, $stored): array {
            $fills++;

            return $stored;
        }),
        $edit('draft')->fillFormFromArgument('config'),
    ])])->register();

    $arguments = ['surface' => 'modal', 'key' => 'modal', 'mount' => ['config' => $stored]];
    $state = $this->postJson('/admin/dashboard', ['component' => 'draft', 'method' => 'prepareSurface', 'arguments' => $arguments])
        ->assertOk()->json('result.schema.0.props.state');
    $arguments['request'] = ['component' => 'form', 'method' => 'submit', 'arguments' => (object) [], 'state' => $state];
    $this->postJson('/admin/dashboard', ['component' => 'draft', 'method' => 'applySurface', 'arguments' => $arguments])
        ->assertOk()->assertJsonStructure(['result' => ['errors' => ['body']]]);
    $this->postJson('/admin/dashboard', ['component' => 'trusted', 'method' => 'applySurface', 'arguments' => $arguments])
        ->assertOk()->assertJsonPath('result.result.body', $stored['body']);
    expect($fills)->toBe(1);
});

it('does not count action defaults selected by opening arguments as existing content', function (): void {
    $stored = '<div data-type="customBlock" data-id="archived" data-config="{}"></div>';
    $default = static fn (array $arguments): ?string => ($arguments['mode'] ?? null) === 'legacy' ? $stored : null;
    $schema = static fn (array $arguments): array => [
        RichEditor::make('body')->default($default($arguments)),
        Repeater::make('items')->defaultItems(0)->schema([RichEditor::make('body')->default($default($arguments))]),
    ];
    $save = static fn (array $data): array => $data;
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('dynamic')->schema($schema)->action($save),
        Action::make('fixed')->schema($schema(['mode' => 'legacy']))->action($save),
        Action::make('filled')->schema($schema)->fillForm(static fn (): array => ['body' => $stored])->action($save),
        Action::make('transformed')->schema([RichEditor::make('body')->fillUsing($default)])
            ->fillForm(static fn (): array => ['body' => null])->action($save),
        Action::make('dotted')->schema([
            Repeater::make('items')->default(static fn (): array => [[]])->schema([RichEditor::make('body')]),
        ])->fillForm(static fn (): array => ['items.0.body' => $stored])->action($save),
        Action::make('newRow')->schema([
            Repeater::make('items')->default(static fn (): array => [])->schema([RichEditor::make('body')->default($stored)]),
        ])->action($save),
        Action::make('callbacks')->schema([
            RichEditor::make('body')->default($default),
            Repeater::make('items')->default(static fn (array $arguments): array => [['body' => $default($arguments)]])
                ->schema([RichEditor::make('body')]),
        ])->action($save),
    ])])->register();

    $value = ['document' => json_encode(RichContentRenderer::make($stored)->toArray())];
    $submit = fn (string $action, string $key = 'new') => $this->postJson('/admin/dashboard', [
        'component' => $action, 'method' => 'applySurface', 'arguments' => [
            'surface' => 'modal', 'key' => 'modal', 'mount' => ['mode' => 'legacy'],
            'request' => ['component' => 'form', 'method' => 'submit', 'arguments' => (object) [], 'state' => [
                'body' => $value, 'items' => [$key], "items.{$key}.body" => $value,
            ]],
        ],
    ])->assertOk();

    $submit('fixed')->assertJsonPath('result.result.body', $stored)->assertJsonPath('result.result.items.0.body', $stored);
    $submit('dynamic')->assertJsonStructure(['result' => ['errors' => ['body', 'items.new.body']]]);
    $submit('filled')->assertJsonStructure(['result' => ['errors' => ['items.new.body']]])->assertJsonMissingPath('result.errors.body');
    $submit('transformed')->assertJsonStructure(['result' => ['errors' => ['body']]]);
    $submit('callbacks', '0')->assertJsonStructure(['result' => ['errors' => ['body', 'items.0.body']]]);
    $submit('dotted', '0')->assertJsonPath('result.result.items.0.body', $stored);
    $submit('newRow')->assertJsonPath('result.result.items.0.body', $stored);
});

it('does not inherit an opening argument when a dynamic dialog reveals a nested editor', function (): void {
    $block = '<div data-type="customBlock" data-id="archived" data-config="{}"></div>';
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('edit')->schema([
            TextInput::make('mode'),
            Section::make('Content')->schema(static fn (Get $get): array => $get('mode') === 'edit'
                ? [Section::make('Details')->statePath('meta')->schema([RichEditor::make('body')])]
                : [Hidden::make('meta')->default(static fn (array $arguments): array => ['body' => $arguments['body'] ?? null])]),
        ])->action(static fn (array $data): array => $data),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'edit', 'method' => 'applySurface', 'arguments' => [
            'surface' => 'modal', 'key' => 'modal', 'mount' => ['body' => $block],
            'request' => ['component' => 'form', 'method' => 'submit', 'arguments' => (object) [], 'state' => [
                'mode' => 'edit', 'meta.body' => ['document' => json_encode(RichContentRenderer::make($block)->toArray())],
            ]],
        ],
    ])->assertOk()->assertJsonStructure(['result' => ['errors' => ['meta.body']]]);
});

it('checks unavailable blocks in a `Builder` preview against the saved item when the parent submits', function (): void {
    Panel::make('admin')->pages([Page::make('edit')->content([
        Form::make('form')->schema([Builder::make('body')->blockPreviews()->blocks([
            Block::make('article')->preview('article')->schema([TextInput::make('title'), RichEditor::make('content')]),
        ])])->fillUsing(static fn (): array => ['body' => ['first' => ['type' => 'article', 'data' => [
            'title' => 'Before', 'content' => '<div data-type="customBlock" data-id="archived" data-config="{}"></div>',
        ]]]])->submitUsing(static fn (): null => null),
    ])])->register();

    $state = $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.state');
    $this->postJson('/admin/edit', [
        'component' => 'form.body.first.@editButton.button', 'method' => 'applySurface', 'state' => $state,
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => ['identity' => 'article'], 'request' => [
            'component' => 'form', 'method' => 'submit', 'arguments' => (object) [],
            'state' => ['title' => 'After', 'content' => $state['body.first.data.content']],
        ]],
    ])->assertOk()->assertJsonPath('result.result', true);
    $state['body.first.data.title'] = 'After';
    $this->postJson('/admin/edit', ['component' => 'form', 'method' => 'submit', 'state' => $state])->assertOk()->assertJsonStructure(['submitted']);
    $state['body.first.data.content']['document'] = str_replace('archived', 'other', $state['body.first.data.content']['document']);
    $this->postJson('/admin/edit', ['component' => 'form', 'method' => 'submit', 'state' => $state])->assertOk()->assertJsonStructure(['errors' => ['body.first.data.content']]);
});

it('stores only block settings and renders only registered application HTML', function (bool $withPlugin): void {
    $content = RichContent::make()->customBlocks(['Layout' => [RichEditorHeroBlock::class => static fn (): array => ['prefix' => 'Offer: ']]]);

    if ($withPlugin) {
        $content->plugins([richEditorTestPlugin()]);
    }

    $config = ['heading' => '"<em>Sale</em> & 夏', 'links' => [['label' => 'Shop', 'external' => false]]];
    $block = ['type' => 'customBlock', 'attrs' => ['id' => 'hero', 'config' => $config]];
    $document = ['type' => 'doc', 'content' => [$block]];
    $input = $document;
    $input['content'][0]['attrs'] += ['label' => 'Forged', 'preview' => '<script>forged()</script>'];
    $input['content'][] = ['type' => 'renderedCustomBlock', 'html' => '<img src="forged">'];
    $editor = RichEditor::make('body')->richContent($content);
    $context = app(Context::class);
    $browser = $editor->toBrowser($context, $input);
    $stored = $editor->toSubmitted($context, $browser);
    $renderer = $content->getRenderer($stored);

    expect($stored)->toContain('data-type="customBlock"', 'data-id="hero"')->not->toContain('Offer:', '<em>', 'forged', 'Forged')
        ->and($editor->json()->toSubmitted($context, $browser))->toBe($document)
        ->and($renderer->toArray())->toBe($document)
        ->and($renderer->toHtml())->toBe('<section class="hero"><h2>Offer: &quot;&lt;em&gt;Sale&lt;/em&gt; &amp; 夏</h2></section>')
        ->and($renderer->customBlocks([])->toHtml())->toBe('')
        ->and($renderer->customBlocks(null)->toHtml())->toContain('Offer:')
        ->and(RichContentRenderer::make($stored)->toHtml())->toBe('')
        ->and(RichContentRenderer::make($stored)->toArray())->toBe($document);
})->with([false, true]);

it('ignores embedded block previews and malformed settings without losing the surrounding document', function (): void {
    $content = RichContent::make()->customBlocks([RichEditorHeroBlock::class]);
    $html = '<p>First</p><div data-type="customBlock" data-id="hero" data-config="invalid"><h2>Forged</h2></div><div data-type="renderedCustomBlock"><b>Forged</b></div><p>Last</p>';

    expect($content->getRenderer($html)->toHtml())->toBe('<p>First</p><section class="hero"><h2></h2></section><p>Last</p>');
});

it('keeps merge values out of both storage formats and trusts only application HTML when rendering', function (bool $withPlugin): void {
    $calls = 0;
    $content = RichContent::make()->mergeTags([
        'name' => static function () use (&$calls): string {
            $calls++;

            return '<Ada & Co>';
        },
        'badge' => new HtmlString('<strong style="color: teal">A &amp; B</strong><br>Team'),
        'unused' => static fn (): never => throw new LogicException,
    ])->mergeTagLabels(['name' => 'Customer']);

    if ($withPlugin) {
        $content->plugins([richEditorTestPlugin()]);
    }

    $editor = RichEditor::make('body')->richContent($content);
    $context = app(Context::class);
    $tag = ['type' => 'mergeTag', 'attrs' => ['id' => 'name']];
    $badge = ['type' => 'mergeTag', 'attrs' => ['id' => 'badge']];
    $document = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [$tag, $badge, $tag]]]];
    $input = $document;
    $input['content'][0]['content'][1] = ['type' => 'rawHtmlMergeTag', 'attrs' => ['id' => 'badge'], 'html' => '<img src="bad">'];
    $browser = $editor->toBrowser($context, $input);
    $stored = $editor->toSubmitted($context, $browser);
    expect($stored)->toBe('<p><span data-type="mergeTag" data-id="name"></span><span data-type="mergeTag" data-id="badge"></span><span data-type="mergeTag" data-id="name"></span></p>')
        ->and($editor->json()->toSubmitted($context, $browser))->toBe($document)
        ->and($calls)->toBe(0);

    $renderer = $content->getRenderer($stored);
    $name = '<span data-type="mergeTag" data-id="name">&lt;Ada &amp; Co&gt;</span>';
    expect($renderer->toHtml())->toBe('<p>' . $name . '<strong style="color: teal">A &amp; B</strong><br>Team' . $name . '</p>')
        ->and($calls)->toBe(1)
        ->and($renderer->toText())->toBe('<Ada & Co>A & B Team<Ada & Co>')
        ->and($renderer->toArray()['content'][0]['content'][1]['html'])->toBe('<strong style="color: teal">A &amp; B</strong><br>Team')
        ->and($renderer->mergeTags([])->toText())->toBe('')
        ->and($renderer->mergeTags(null)->toText())->toBe('<Ada & Co>A & B Team<Ada & Co>');
})->with([false, true]);

it('batches distinct mention IDs by exact trigger and only links resolved labels', function (): void {
    $batches = [];
    $links = [];
    $people = MentionProvider::make('@')->getLabelsUsing(static function (array $ids) use (&$batches): array {
        $batches[] = $ids;

        return ['0' => '<Ada>', '01' => 'Lin', 'outside' => 'Unused'];
    })->url(static function (string $id, string $label) use (&$links): string {
        $links[] = [$id, $label];

        return $id === '01' ? 'javascript:bad' : "/people/{$id}";
    });
    $content = RichContent::make()->mentions([$people, MentionProvider::make('#')->items(['0' => 'News'])]);
    $mention = static fn (string $id, string $char = '@'): string => '<a href="/forged" data-type="mention" data-label="Forged" data-id="' . $id . '" data-char="' . $char . '">Forged</a>';
    $renderer = $content->getRenderer('<p>' . $mention('0') . $mention('0', '#') . $mention('01') . $mention('0') . $mention('1') . $mention('0', '!') . '</p>');
    expect($renderer->toArray()['content'][0]['content'][0])->toBe(['type' => 'mention', 'attrs' => ['id' => '0', 'char' => '@']])
        ->and($renderer->toText())->toBe('@<Ada>#News@Lin@<Ada>@1!0')
        ->and($batches)->toBe([['0', '01', '1']])
        ->and($links)->toBe([]);

    $html = $renderer->toHtml();
    expect($html)->toContain('href="/people/0">@&lt;Ada&gt;</a>', '>@Lin</span>', '>!0</span>', '>@1</span>')->not->toContain('Forged', 'forged', 'javascript:')
        ->and($links)->toBe([['0', '<Ada>'], ['01', 'Lin']])
        ->and($renderer->mentions([])->toText())->toBe('@0#0@01@0@1!0')
        ->and($renderer->mentions(null)->toText())->toBe('@<Ada>#News@Lin@<Ada>@1!0');
});

it('preserves mention identity when a plugin filters the surrounding markup', function (): void {
    $id = str_repeat('a', 513) . '" & <';
    $trigger = str_repeat('#', 513);
    $content = RichContent::make()->plugins([richEditorTestPlugin()])->mentions([
        MentionProvider::make($trigger)->items([$id => '<Ada>']),
    ]);
    $document = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
        ['type' => 'mention', 'attrs' => ['id' => $id, 'char' => $trigger]],
    ]]]];
    $stored = RichEditor::make('body')->richContent($content)->toSubmitted(app(Context::class), $document);

    expect($content->getRenderer($stored)->toArray())->toBe($document)
        ->and($content->getRenderer($stored)->toHtml())->toContain('>' . $trigger . '&lt;Ada&gt;</span>');
});

it('round trips declared plugin text through browser state, JSON and escaped HTML', function (string $reference): void {
    $shared = RichContent::make()->plugins([richEditorTestPlugin()]);
    $editor = RichEditor::make('body')->richContent($shared);
    $context = app(Context::class);
    $document = ['type' => 'doc', 'content' => [[
        'type' => 'paragraph', 'content' => [[
            'type' => 'text', 'text' => 'Source', 'marks' => [['type' => 'citation', 'attrs' => ['data-ref' => $reference]]],
        ]],
    ]]];
    $html = '<p><cite class="reference" data-ref="' . htmlentities($reference) . '">Source</cite></p>';
    $state = $editor->toBrowser($context, $document);

    expect(json_decode($state['document'], associative: true, flags: JSON_THROW_ON_ERROR))->toBe($document)
        ->and($editor->toSubmitted($context, $state))->toBe($html)
        ->and($editor->toBrowser($context, $html))->toBe($state)
        ->and($editor->json()->toSubmitted($context, $state))->toBe($document)
        ->and($shared->getRenderer($document)->toHtml())->toBe($html)
        ->and($shared->getRenderer($html)->toArray())->toBe($document);
})->with(['ABC/123', "O'Reilly", '2026-12-04T09:30:00Z', 'A & B"><img src=x onerror="attack()">', str_repeat('é', 128)]);

it('distinguishes renderer output from ordinary formatter strings on a rich entry', function (): void {
    $content = RichContent::make()->plugins([richEditorTestPlugin()]);
    $source = '<p><cite data-ref="ABC/123" class="hidden" onclick="attack()">Source</cite></p>';
    $rendered = '<p><cite class="reference" data-ref="ABC/123">Source</cite></p>';
    Panel::make('admin')->pages([Page::make('edit')->content([
        TextEntry::make('preview')->state($source)->richContent($content),
        TextEntry::make('formatted')->state($source)->richContent($content)
            ->formatStateUsing(static fn (): string => $source),
    ])])->register();

    $this->get('/admin/edit', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.items.0.text', ['html' => $rendered, 'plain' => 'Source'])
        ->assertJsonPath('props.page.schema.1.props.items.0.text', $source);
});

it('bounds declared plugin data independently of allowed HTML attributes', function (): void {
    $shared = RichContent::make()->plugins([richEditorTestPlugin()]);
    $renderer = $shared->getRenderer(['type' => 'doc', 'content' => [[
        'type' => 'note', 'attrs' => [
            'data-kind' => 'tip', 'source' => 'book/1:2', 'title' => str_repeat('é', 129), 'data-color' => 'red; position:fixed',
            'onclick' => 'attack()', 'style' => 'position:fixed', 'href' => 'javascript:attack()', 'class' => 'hidden', 'constructor' => 'bad',
        ],
    ], [
        'type' => 'note', 'attrs' => ['data-kind' => 'tip', 'title' => "invalid\u{0085}text"],
    ]]]);

    expect($renderer->toArray()['content'][0]['attrs'])->toBe(['data-kind' => 'tip', 'source' => 'book/1:2'])
        ->and($renderer->toArray()['content'][1]['attrs'])->toBe(['data-kind' => 'tip'])
        ->and($renderer->toHtml())->toBe(str_repeat('<aside data-kind="tip"></aside>', 2));
});

it('imports and renders plugin marks and nodes through TipTap without trusting their attributes or HTML', function (): void {
    $plugin = richEditorTestPlugin();
    $shared = RichContent::make()->plugins([$plugin]);
    $inline = '<aside data-kind="tip"><strong data-kind="city">New</strong> <em>York</em></aside>';
    $inlineRenderer = $shared->getRenderer($inline);
    $editor = RichEditor::make('body')->richContent($shared);
    $node = ['type' => 'doc', 'content' => [['type' => 'raw']]];
    expect($inlineRenderer->toText())->toBe('New York')
        ->and($shared->getRenderer($inlineRenderer->toArray())->toHtml())->toBe($inline)
        ->and($editor->toSubmitted(app(Context::class), $node))->toBe('Keep')
        ->and($editor->json()->toSubmitted(app(Context::class), $node))->toBe($node);

    $renderer = $shared->getRenderer('<aside data-kind="tip" onclick="attack()" style="position:fixed"><p><kbd>Esc</kbd><mark data-color="#abc">Next</mark></p></aside>');
    $document = $renderer->toArray();
    $expected = '<aside data-kind="tip"><p><kbd>Esc</kbd><mark data-color="#abc" style="background-color: #abc;">Next</mark></p></aside>';

    expect($renderer->getPlugins())->toBe([$plugin])
        ->and($document['content'][0]['type'])->toBe('note')
        ->and($document['content'][0]['attrs'])->toBe(['data-kind' => 'tip'])
        ->and($document['content'][0]['content'][0]['content'][0]['marks'])->toBe([['type' => 'keyboard']])
        ->and($renderer->toHtml())->toBe($expected)
        ->and($shared->getRenderer($expected)->toArray())->toBe($document);

    $document['content'][0]['attrs'] += ['onclick' => 'attack()', 'title' => ['script', 'bad'], 'other' => 'undeclared'];
    $document['content'][] = ['type' => 'raw'];
    $renderer = RichContentRenderer::make($document)->plugins([$plugin]);
    expect($renderer->toHtml())->toBe($expected . 'Keep')
        ->and($renderer->toArray()['content'][0]['attrs'])->toBe(['data-kind' => 'tip']);

    $renderer->processNodesUsing(static function (object $node): void {
        if ($node->type === 'note') {
            $node->attrs->{'data-kind'} = 'info';
            $node->attrs->onclick = 'attack()';
        }
    });
    expect($renderer->toHtml())->toBe(str_replace('"tip"', '"info"', $expected) . 'Keep');
});

it('requires separate state paths for plain and rich text even when one field is hidden', function (bool $editorFirst): void {
    $fields = [Textarea::make('body')->key('plain'), RichEditor::make('body')->key('rich')->hidden()];
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('post')->schema($editorFirst ? array_reverse($fields) : $fields),
    ])])->register();

    $this->withoutExceptionHandling()->get('/admin/dashboard', ['X-Inertia' => 'true']);
})->with([false, true])->throws(LogicException::class, 'The fields at [body] use different browser state formats. Give them separate state paths.');

it('rejects browser HTML before a sibling default reads the editor', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('post')->schema([
            RichEditor::make('body'),
            TextInput::make('summary')->default(static function (Context $context): string {
                $body = $context->get('body');
                expect($body)->not->toBeString();

                return RichContentRenderer::make($body)->toText();
            }),
        ])->submitUsing(static function (): void {}),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'post', 'method' => 'submit', 'state' => ['body' => '<p>Draft</p>'],
    ])->assertUnprocessable()->assertJsonValidationErrors('body');
});

it('checks the browser value when a dynamic schema switches from plain text to rich text', function (string $format, array $updated): void {
    $updatedBody = false;
    $editor = RichEditor::make('body')->afterStateUpdated(static function () use (&$updatedBody): void {
        $updatedBody = true;
    });
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('post')->schema([
            TextInput::make('format')->afterStateUpdated(static fn (Context $context) => $context->set('format', 'rich')),
            Section::make('Post')->schema(static fn (Context $context): array => [
                $context->get('format') === 'rich' ? $editor : TextInput::make('body'),
            ]),
        ])->submitUsing(static function (): void {}),
    ])])->register();

    $this->postJson('/admin/dashboard', [
        'component' => 'post', 'method' => 'submit', 'updated' => $updated,
        'state' => ['format' => $format, 'body' => '<p>Draft</p>'],
    ])->assertUnprocessable()->assertJsonValidationErrors('body');

    expect($updatedBody)->toBeFalse();
})->with([['rich', []], ['plain', ['format']], ['plain', ['format', 'body']]]);

it('opens stored block settings using the field selected by the draft', function (): void {
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Action::make('edit')->fillFormFromArgument('config')->schema([
            TextInput::make('format'),
            Section::make('Post')->schema(static fn (Get $get): array => [
                $get('format') === 'rich' ? RichEditor::make('body') : TextInput::make('body'),
                Select::make('tags')->options(['one' => 'One', 'two' => 'Two'])->multiple($get('format') === 'rich'),
            ]),
        ])->action(static fn (array $data): array => $data),
    ])])->register();

    $response = $this->postJson('/admin/dashboard', [
        'component' => 'edit', 'method' => 'prepareSurface',
        'arguments' => ['surface' => 'modal', 'key' => 'modal', 'mount' => ['config' => [
            'format' => 'rich', 'body' => '<p>Draft</p>', 'tags' => ['two', 'one'],
        ]]],
    ])->assertOk()->assertJsonPath('result.schema.0.props.state.tags', ['two', 'one']);

    $body = $response->json('result.schema.0.props.state.body');
    expect($body)->toBeArray()->and(RichContentRenderer::make($body)->toText())->toBe('Draft');
});

it('edits a long post without exhausting the form input limit', function (): void {
    $received = null;
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('post')->schema([
            RichEditor::make('body')->default(str_repeat('<p>A</p>', 84))->required(),
        ])->submitUsing(static function (array $data) use (&$received): void {
            $received = $data['body'];
        }),
    ])])->register();
    $old = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.state');
    $document = json_decode($old['body']['document'], associative: true, flags: JSON_THROW_ON_ERROR);
    $document['content'][83]['content'][0]['text'] = 'B';

    $this->postJson('/admin/dashboard', [
        'component' => 'post', 'method' => 'submit', 'updated' => ['body'], 'old' => $old,
        'state' => ['body' => ['document' => json_encode($document, JSON_THROW_ON_ERROR)]],
    ])->assertOk();
    expect($received)->toBe(str_repeat('<p>A</p>', 83) . '<p>B</p>');
});

it('renders only supported formatting and link attributes from either storage format', function (): void {
    $content = RichContent::make()->linkProtocols(['https', 'javascript']);
    $renderer = $content->getRenderer('<h2>Opening hours</h2><ol start="3"><li><a href="/may?x=1&amp;y=2" target="_blank" onclick="attack()">May</a></li><li><a href="java&#9;script:alert(1)">June</a><svg>hidden</svg></li></ol>');
    $html = '<h2>Opening hours</h2><ol start="3"><li><p><a href="/may?x=1&amp;y=2" target="_blank" rel="noopener noreferrer">May</a></p></li><li><p>June</p></li></ol>';
    expect($renderer->toHtml())->toBe($html)
        ->and($content->getRenderer($renderer->toArray())->toHtml())->toBe($html)
        ->and($renderer->toText())->toBe("Opening hours\nMay\nJune")
        ->and(Html::content($renderer))->toBe(['html' => $html, 'plain' => 'Opening hours May June']);
});

it('preserves zero-based lists and distinct numeric links when rendering with TipTap PHP', function (): void {
    $html = '<ol start="0"><li><p><a href="0">Zero</a><a href="00">Double zero</a></p></li></ol><ol><li><p>One</p></li></ol>';
    $document = RichContentRenderer::make($html)->toArray();

    expect(RichContentRenderer::make($document)->toHtml())->toBe($html);
});

it('rejects excessively nested blocks and reconstructed formatting', function (): void {
    $formatting = implode('', array_map(static fn (int $index): string => "<div><b id=\"{$index}\"></div>x", range(1, 600)));

    expect(RichContentRenderer::make('start' . str_repeat('<div>', 50_000))->toHtml())->toBe('')
        ->and(RichContentRenderer::make($formatting)->toText())->toBe('');
});

it('keeps long shallow articles even when HTML closes the tags implicitly', function (): void {
    $article = str_repeat('<p>Weekend 🙂<br>Open</p>', 5000);
    $section = '<ul><li>a<li>b</ul><div><p>c</div><table><tr><td>d</table><p><b><i>e</b></i></p>';
    $table = '<table>' . str_repeat('<tr><td>a<td>b<td>c', 130) . '</table>';

    expect(RichContentRenderer::make($article)->toHtml())->toBe($article)
        ->and(RichContentRenderer::make($table)->toText())->toBe(str_repeat('abc', 130))
        ->and(RichContentRenderer::make(str_repeat($section, 600))->toText())->toBe(trim(str_repeat("a\nb\nc\nd\ne\n", 600)))
        ->and(RichContentRenderer::make(str_repeat('<p><b>x</p>', 600))->toText())->toBe(trim(str_repeat("x\n", 600)));
});

it('keeps the text when importing a link that would repeat a large URL on every node', function (): void {
    $url = '/' . str_repeat('a', 50_000);
    $renderer = RichContentRenderer::make('<p><a href="' . $url . '">' . str_repeat('May<br>', 50) . '</a></p>');

    expect($renderer->toText())->toBe(str_repeat("May\n", 50))
        ->and($renderer->toHtml())->toContain('<a href="' . $url . '"><br></a>')->toEndWith('May<br></p>');
});

it('drops malformed nodes and escapes text even when the stored document claims to be safe', function (): void {
    $renderer = RichContentRenderer::make(['type' => 'doc', 'content' => [
        ['type' => 'heading', 'attrs' => ['level' => '2 onclick=attack()'], 'content' => [
            ['type' => 'text', 'text' => ['bad']],
            ['type' => 'text', 'text' => '<script>', 'marks' => [['type' => 'link', 'attrs' => ['href' => '//elsewhere.test']], ['type' => 'bold', 'attrs' => ['onclick' => 'attack()']]]],
        ]],
        ['type' => 'script'],
    ]]);
    expect($renderer->toHtml())->toBe('<h1><strong>&lt;script&gt;</strong></h1>')
        ->and(json_encode($renderer->toArray()))->not->toContain('attack', 'elsewhere');
});

it('only decodes a single document wrapped as raw editor state', function (): void {
    $document = json_encode(RichContentRenderer::make('<p>May</p>')->toArray(), JSON_THROW_ON_ERROR);
    $renderer = RichContentRenderer::make(['document' => $document]);

    expect($renderer->toText())->toBe('May');

    foreach ([
        ['document' => $document, 'extra' => true],
        ['document' => json_encode($document, JSON_THROW_ON_ERROR)],
        ['document' => $document . ' null'],
    ] as $malformed) {
        expect($renderer->content($malformed)->toHtml())->toBe('');
    }
});

it('can override shared storage for one field without changing its siblings', function (): void {
    $content = RichContent::make()->json();
    $received = null;
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('post')->schema([
            RichEditor::make('html')->default('One')->json(false)->richContent($content),
            RichEditor::make('html')->key('alternate')->hidden(),
            RichEditor::make('document')->default('Two')->richContent($content)->json(false)->json(null),
            RichEditor::make('inherited')->default('Three')->richContent($content)->json(static fn (): ?bool => null),
        ])->submitUsing(static function (array $data) use (&$received): void {
            $received = $data;
        }),
    ])])->register();
    $state = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.state');
    $this->postJson('/admin/dashboard', ['component' => 'post', 'method' => 'submit', 'state' => $state])->assertOk();
    expect($received['html'])->toBe('<p>One</p>')
        ->and($received['document']['content'][0]['content'][0]['text'])->toBe('Two')
        ->and($received['inherited']['content'][0]['content'][0]['text'])->toBe('Three');
});
