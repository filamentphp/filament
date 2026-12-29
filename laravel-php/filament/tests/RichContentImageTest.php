<?php

use Filament\Context;
use Filament\Forms\Components\RichEditor\Plugins\Contracts\RichContentPlugin;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Tiptap\Core\Node;
use Tiptap\Nodes\Image;

class RichContentImagePolicy extends RichContent
{
    /** @var array<string, string> */
    public array $urls = [];

    /** @var list<array{Context, string}> */
    public array $requests = [];

    public function getFileAttachmentUrl(Context $context, string $id): ?string
    {
        $this->requests[] = [$context, $id];

        return $this->urls[$id] ?? null;
    }
}

it('round trips only image IDs, alternative text and integer widths through both storage formats', function (): void {
    $html = '<div><img data-id="0" src="/untrusted" style="width: 90px"><blockquote><img data-id="a&amp;b" alt="&lt;Map&gt; &amp; &quot;key&quot;" width="640" height="480" onerror="attack()"></blockquote></div>';
    $document = ['type' => 'doc', 'content' => [
        ['type' => 'paragraph', 'content' => [['type' => 'image', 'attrs' => ['id' => '0', 'alt' => '']]]],
        ['type' => 'blockquote', 'content' => [['type' => 'paragraph', 'content' => [[
            'type' => 'image', 'attrs' => ['id' => 'a&b', 'alt' => '<Map> & "key"', 'width' => 640],
        ]]]]],
    ]];
    $stored = '<p><img data-id="0" alt=""></p><blockquote><p><img data-id="a&amp;b" alt="&lt;Map&gt; &amp; &quot;key&quot;" width="640"></p></blockquote>';
    $input = $document;
    $input['content'][0]['content'][0]['attrs'] += ['src' => '/untrusted', 'path' => 'private.png', 'height' => 100, 'style' => 'width: 90px'];
    $input['content'][0]['content'][0]['content'] = [['type' => 'text', 'text' => 'hidden']];

    foreach ([$html, $stored, $input, ['document' => json_encode($input, JSON_THROW_ON_ERROR)]] as $value) {
        $renderer = RichContentRenderer::make($value);

        expect($renderer->toArray())->toBe($document)
            ->and($renderer->toStorageHtml())->toBe($stored)
            ->and($renderer->toText())->toBe("\n<Map> & \"key\"")
            ->and($renderer->toHtml())->toBe('<p></p><blockquote><p>&lt;Map&gt; &amp; &quot;key&quot;</p></blockquote>');
    }
});

it('never repairs malformed image IDs or substitutes paths and URLs', function (): void {
    $policy = RichContentImagePolicy::make();
    $context = app(Context::class);
    $images = [['type' => 'image', 'attrs' => ['src' => '/photo', 'path' => 'photo', 'alt' => 'untrusted']]];

    foreach ([null, [], 1, false, '', ' ', ' photo', 'photo ', "photo\n", "ph\0oto", "ph\xffoto"] as $id) {
        $images[] = ['type' => 'image', 'attrs' => ['id' => $id, 'alt' => 'untrusted']];
    }

    foreach ([
        ['type' => 'doc', 'content' => $images],
        '<img src="/photo"><img id="photo"><img data-id=""><img data-id=" photo"><img data-id="photo&#10;"><img data-id="ph&#0;oto">',
    ] as $input) {
        $renderer = $policy->getRenderer($input);

        expect($renderer->toArray()['content'])->toBe([])
            ->and($renderer->toStorageHtml())->toBe('')
            ->and($renderer->toHtml($context))->toBe('');
    }

    expect($policy->getRenderer('A<img src="/photo">B<ul><img data-id=""></ul>')->toStorageHtml())->toBe('<p>AB</p>')
        ->and($policy->requests)->toBe([]);
});

it('limits image dimensions and counts alternative text in characters', function (): void {
    $alt = str_repeat('🌼', 1000);
    $renderer = RichContentRenderer::make('<img data-id="a" alt="' . $alt . 'extra" width="1"><img data-id="b" width="10000"><img data-id="c" width="10px">');

    expect($renderer->toStorageHtml())->toBe('<p><img data-id="a" alt="' . $alt . '" width="1"><img data-id="b" alt="" width="10000"><img data-id="c" alt=""></p>');

    foreach ([0, -1, 10_001, 1.5, '20', ['100'], '100;position:fixed'] as $width) {
        $renderer->content(['type' => 'doc', 'content' => [[
            'type' => 'image', 'attrs' => ['id' => 'a', 'alt' => ['bad'], 'width' => $width],
        ]]]);

        expect($renderer->toStorageHtml())->toBe('<p><img data-id="a" alt=""></p>');
    }
});

it('only displays safe URLs resolved for the current context and falls back to escaped alternative text', function (): void {
    $policy = RichContentImagePolicy::make()->linkProtocols(['mailto']);
    $context = app(Context::class);
    $renderer = $policy->getRenderer('<img data-id="photo" src="/untrusted" alt="&lt;b&gt;" width="40">');

    expect($renderer->toHtml())->toBe('<p>&lt;b&gt;</p>')
        ->and($renderer->toStorageHtml())->toBe('<p><img data-id="photo" alt="&lt;b&gt;" width="40"></p>')
        ->and($policy->requests)->toBe([])
        ->and($renderer->toHtml($context))->toBe('<p>&lt;b&gt;</p>')
        ->and($policy->requests)->toBe([[$context, 'photo']]);

    foreach (['', '//example.test', '/\\example.test', 'javascript:attack()', "java\tscript:x", 'data:image/png;base64,A', 'mailto:me', 'https:///bad'] as $url) {
        $policy->urls['photo'] = $url;
        expect($renderer->toHtml($context))->toBe('<p>&lt;b&gt;</p>');
    }

    foreach (['/private?x=1&y=2', 'photos/1', 'https://example.test/photo', 'http://example.test/photo'] as $url) {
        $policy->urls['photo'] = $url;
        expect($renderer->toHtml($context))->toBe('<p><img src="' . e($url) . '" alt="&lt;b&gt;" width="40"></p>');
    }
});

it('authorizes after processors without allowing raw plugin images or processor-supplied sources', function (): void {
    $plugin = new class implements RichContentPlugin
    {
        public function getTipTapPhpExtensions(): array
        {
            return [
                app(Image::class),
                new class extends Node
                {
                    /** @var string */
                    public static $name = 'raw';

                    /** @return array{content: string} */
                    public function renderHTML(mixed $node): array
                    {
                        return ['content' => '<img data-id="photo" src="/untrusted"><a href="javascript:attack()">Kept</a>'];
                    }
                },
            ];
        }

        public function getTipTapJsExtensions(): array
        {
            return [];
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
    $context = app(Context::class);
    $policy = RichContentImagePolicy::make()->plugins([$plugin]);
    $policy->urls = ['photo' => '/authorized'];
    $renderer = $policy->getRenderer(['type' => 'doc', 'content' => [
        ['type' => 'raw'],
        ['type' => 'image', 'attrs' => ['id' => 'original', 'alt' => '<photo>']],
    ]])->processNodesUsing(static function (stdClass $node): void {
        if ($node->type === 'image') {
            $node->attrs = ['id' => 'photo', 'src' => '/untrusted', 'alt' => '<photo>', 'width' => 'bad'];
        }
    });

    expect($renderer->toHtml())->toBe('Kept<p>&lt;photo&gt;</p>')
        ->and($renderer->toStorageHtml())->toBe('Kept<p><img data-id="photo" alt="&lt;photo&gt;"></p>')
        ->and($renderer->toHtml($context))->toBe('Kept<p><img src="/authorized" alt="&lt;photo&gt;"></p>')
        ->and($policy->requests)->toBe([[$context, 'photo']]);
});
