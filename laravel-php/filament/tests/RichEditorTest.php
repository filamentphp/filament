<?php

use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Html;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Section;

it('imports stored HTML with browser-style recovery and safe links', function (): void {
    $cases = json_decode(file_get_contents(__DIR__ . '/../../../conformance/rich-editor.json'), flags: JSON_THROW_ON_ERROR);

    foreach ($cases as $case) {
        expect(RichContentRenderer::make($case->html)->toHtml())->toBe($case->expected);
    }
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
