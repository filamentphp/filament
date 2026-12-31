<?php

use Filament\Forms\Components\RichEditor\FileAttachmentProviders\Contracts\FileAttachmentProvider;
use Filament\Forms\Components\RichEditor\MentionProvider;
use Filament\Forms\Components\RichEditor\Plugins\Contracts\HasFileAttachmentProvider;
use Filament\Forms\Components\RichEditor\Plugins\Contracts\RichContentPlugin;
use Filament\Forms\Components\RichEditor\RichContentAttribute;
use Filament\Forms\Components\RichEditor\RichContentCustomBlock;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Filament\Forms\Components\RichEditor\TextColor;
use Filament\Tests\Fixtures\RichEditor\TestRichContentPlugin;
use Filament\Tests\TestCase;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;
use Tiptap\Nodes\Paragraph;

uses(TestCase::class);

describe('merge tags', function (): void {
    it('processes merge tags with string values as text nodes', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mergeTag',
                            'attrs' => [
                                'id' => 'name',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $renderer->mergeTags([
            'name' => 'John Doe',
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('John Doe');
    });

    it('processes merge tags with `Htmlable` values as raw HTML nodes', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mergeTag',
                            'attrs' => [
                                'id' => 'formatted_name',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $renderer->mergeTags([
            'formatted_name' => new HtmlString('<strong>John Doe</strong>'),
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('<strong>John Doe</strong>');
    });

    it('handles mixed `Htmlable` and non-`Htmlable` values in the same merge tags array', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mergeTag',
                            'attrs' => [
                                'id' => 'plain_text',
                            ],
                        ],
                        [
                            'type' => 'text',
                            'text' => ' and ',
                        ],
                        [
                            'type' => 'mergeTag',
                            'attrs' => [
                                'id' => 'html_content',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $renderer->mergeTags([
            'plain_text' => 'Regular text',
            'html_content' => new HtmlString('<em>emphasized text</em>'),
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('Regular text');
        expect($html)->toContain('<em>emphasized text</em>');
    });

    it('calls `toHtml()` on `Htmlable` instances for merge tag values', function (): void {
        $htmlable = new class implements Htmlable
        {
            public function toHtml(): string
            {
                return '<div class="custom">Custom HTML content</div>';
            }
        };

        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mergeTag',
                            'attrs' => [
                                'id' => 'custom',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $renderer->mergeTags([
            'custom' => $htmlable,
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('<div class="custom">Custom HTML content</div>');
    });

    it('handles complex HTML structures from `Htmlable` instances for merge tag values', function (): void {
        $complexHtml = new HtmlString('
        <div class="card">
            <h3>Title</h3>
            <p>Description with <a href="https://example.com">link</a></p>
            <ul>
                <li>Item 1</li>
                <li>Item 2</li>
            </ul>
        </div>
    ');

        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mergeTag',
                            'attrs' => [
                                'id' => 'complex',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $renderer->mergeTags([
            'complex' => $complexHtml,
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('<div class="card">');
        expect($html)->toContain('<h3>Title</h3>');
        expect($html)->toContain('<a href="https://example.com">link</a>');
        expect($html)->toContain('<ul>');
    });

    it('handles `null` and empty merge tag values correctly', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mergeTag',
                            'attrs' => [
                                'id' => 'null_value',
                            ],
                        ],
                        [
                            'type' => 'text',
                            'text' => ' | ',
                        ],
                        [
                            'type' => 'mergeTag',
                            'attrs' => [
                                'id' => 'empty_string',
                            ],
                        ],
                        [
                            'type' => 'text',
                            'text' => ' | ',
                        ],
                        [
                            'type' => 'mergeTag',
                            'attrs' => [
                                'id' => 'empty_html',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $renderer->mergeTags([
            'null_value' => null,
            'empty_string' => '',
            'empty_html' => new HtmlString(''),
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain(' | ');
    });

    it('renders complete document with mixed merge tag content types', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'heading',
                    'attrs' => ['level' => 1],
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => 'Welcome ',
                        ],
                        [
                            'type' => 'mergeTag',
                            'attrs' => [
                                'id' => 'user_name',
                            ],
                        ],
                    ],
                ],
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => 'Your profile: ',
                        ],
                        [
                            'type' => 'mergeTag',
                            'attrs' => [
                                'id' => 'profile_card',
                            ],
                        ],
                    ],
                ],
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => 'Status: ',
                        ],
                        [
                            'type' => 'mergeTag',
                            'attrs' => [
                                'id' => 'status',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $renderer->mergeTags([
            'user_name' => 'John Doe',
            'profile_card' => new HtmlString('<div class="profile"><img src="avatar.jpg" alt="Avatar"><span>Premium User</span></div>'),
            'status' => 'Active',
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('Welcome <span data-type="mergeTag" data-id="user_name">John Doe</span>');
        expect($html)->toContain('<div class="profile"><img src="avatar.jpg" alt="Avatar"><span>Premium User</span></div>');
        expect($html)->toContain('Status: <span data-type="mergeTag" data-id="status">Active</span>');
    });

    it('handles nested HTML structures in merge tags', function (): void {
        $nestedHtml = new HtmlString('
        <div class="notification">
            <div class="header">
                <strong>Alert</strong>
                <span class="badge">New</span>
            </div>
            <div class="body">
                <p>You have <a href="/messages">3 new messages</a></p>
                <ul class="actions">
                    <li><button type="button">Mark as Read</button></li>
                    <li><button type="button">Dismiss</button></li>
                </ul>
            </div>
        </div>
    ');

        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mergeTag',
                            'attrs' => [
                                'id' => 'notification',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $renderer->mergeTags([
            'notification' => $nestedHtml,
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('<div class="notification">');
        expect($html)->toContain('<strong>Alert</strong>');
        expect($html)->toContain('<a href="/messages">3 new messages</a>');
        expect($html)->toContain('<button type="button">Mark as Read</button>');
    });

    it('processes multiple HTML merge tags in same document', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mergeTag',
                            'attrs' => [
                                'id' => 'header',
                            ],
                        ],
                    ],
                ],
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mergeTag',
                            'attrs' => [
                                'id' => 'content',
                            ],
                        ],
                    ],
                ],
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mergeTag',
                            'attrs' => [
                                'id' => 'footer',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $renderer->mergeTags([
            'header' => new HtmlString('<header><h1>Page Title</h1></header>'),
            'content' => new HtmlString('<main><p>Main content goes here</p></main>'),
            'footer' => new HtmlString('<footer><p>&copy; 2024 Company</p></footer>'),
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('<header><h1>Page Title</h1></header>');
        expect($html)->toContain('<main><p>Main content goes here</p></main>');
        expect($html)->toContain('<footer><p>&copy; 2024 Company</p></footer>');
    });

    it('handles HTML merge tags with special characters and entities', function (): void {
        $specialHtml = new HtmlString('<p>Price: $100 &amp; up • Available in &lt;24hrs&gt;</p>');

        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mergeTag',
                            'attrs' => [
                                'id' => 'price_info',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $renderer->mergeTags([
            'price_info' => $specialHtml,
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('Price: $100 &amp; up • Available in &lt;24hrs&gt;');
    });

    it('handles dynamic merge tag values', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mergeTag',
                            'attrs' => [
                                'id' => 'dynamic_value',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $renderer->mergeTags([
            'dynamic_value' => fn (): string => 'computed value',
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('computed value');
    });
});

describe('merge tag output', function (): void {
    it('wraps a string merge tag in a `<span>` with `data-type` and `data-id` via `toUnsafeHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                ]],
            ],
        ])->mergeTags(['name' => 'John']);

        expect($renderer->toUnsafeHtml())
            ->toBe('<p><span data-type="mergeTag" data-id="name">John</span></p>');
    });

    it('preserves `data-id` on the merge tag `<span>` via `toHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                ]],
            ],
        ])->mergeTags(['name' => 'John']);

        expect($renderer->toHtml())
            ->toBe('<p><span data-type="mergeTag" data-id="name">John</span></p>');
    });

    it('renders only the text value via `toText()` for a string merge tag', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                ]],
            ],
        ])->mergeTags(['name' => 'John']);

        expect($renderer->toText())->toBe('John');
    });

    it('nests a text node inside the merge tag node via `toArray()` for a string merge tag', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Hello '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                ]],
            ],
        ])->mergeTags(['name' => 'John']);

        expect($renderer->toArray())->toBe([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        ['type' => 'text', 'text' => 'Hello '],
                        [
                            'type' => 'mergeTag',
                            'attrs' => ['id' => 'name'],
                            'content' => [
                                ['type' => 'text', 'text' => 'John'],
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    });

    it('renders a string merge tag inline with surrounding text via `toUnsafeHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Hello '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                    ['type' => 'text', 'text' => ', welcome!'],
                ]],
            ],
        ])->mergeTags(['name' => 'John']);

        expect($renderer->toUnsafeHtml())
            ->toBe('<p>Hello <span data-type="mergeTag" data-id="name">John</span>, welcome!</p>');
    });

    it('renders a string merge tag inline with surrounding text via `toHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Hello '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                    ['type' => 'text', 'text' => ', welcome!'],
                ]],
            ],
        ])->mergeTags(['name' => 'John']);

        expect($renderer->toHtml())
            ->toBe('<p>Hello <span data-type="mergeTag" data-id="name">John</span>, welcome!</p>');
    });

    it('renders a string merge tag inline with surrounding text via `toText()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Hello '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                    ['type' => 'text', 'text' => ', welcome!'],
                ]],
            ],
        ])->mergeTags(['name' => 'John']);

        expect($renderer->toText())->toBe('Hello John, welcome!');
    });

    it('renders an `Htmlable` merge tag as raw HTML without a wrapping `<span>` via `toUnsafeHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'badge']],
                ]],
            ],
        ])->mergeTags(['badge' => new HtmlString('<strong>Admin</strong>')]);

        expect($renderer->toUnsafeHtml())
            ->toBe('<p><strong>Admin</strong></p>');
    });

    it('renders an `Htmlable` merge tag as raw HTML without a wrapping `<span>` via `toHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'badge']],
                ]],
            ],
        ])->mergeTags(['badge' => new HtmlString('<strong>Admin</strong>')]);

        expect($renderer->toHtml())
            ->toBe('<p><strong>Admin</strong></p>');
    });

    it('extracts text from an `Htmlable` merge tag by stripping HTML via `toText()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'badge']],
                ]],
            ],
        ])->mergeTags(['badge' => new HtmlString('<strong>Admin</strong>')]);

        expect($renderer->toText())->toBe('Admin');
    });

    it('converts an `Htmlable` merge tag to a `rawHtmlMergeTag` node via `toArray()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Hello '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                ]],
            ],
        ])->mergeTags(['name' => new HtmlString('<b>John</b>')]);

        expect($renderer->toArray())->toBe([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        ['type' => 'text', 'text' => 'Hello '],
                        [
                            'type' => 'rawHtmlMergeTag',
                            'attrs' => ['id' => 'name'],
                            'html' => '<b>John</b>',
                        ],
                    ],
                ],
            ],
        ]);
    });

    it('renders an `Htmlable` merge tag inline with surrounding text via `toUnsafeHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Role: '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'badge']],
                    ['type' => 'text', 'text' => ' assigned'],
                ]],
            ],
        ])->mergeTags(['badge' => new HtmlString('<strong>Admin</strong>')]);

        expect($renderer->toUnsafeHtml())
            ->toBe('<p>Role: <strong>Admin</strong> assigned</p>');
    });

    it('renders an `Htmlable` merge tag inline with surrounding text via `toText()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Role: '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'badge']],
                    ['type' => 'text', 'text' => ' assigned'],
                ]],
            ],
        ])->mergeTags(['badge' => new HtmlString('<strong>Admin</strong>')]);

        expect($renderer->toText())->toBe('Role: Admin assigned');
    });

    it('renders mixed string and `Htmlable` merge tags inline via `toUnsafeHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'greeting']],
                    ['type' => 'text', 'text' => ' '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'badge']],
                ]],
            ],
        ])->mergeTags([
            'greeting' => 'Hello',
            'badge' => new HtmlString('<strong>Admin</strong>'),
        ]);

        expect($renderer->toUnsafeHtml())
            ->toBe('<p><span data-type="mergeTag" data-id="greeting">Hello</span> <strong>Admin</strong></p>');
    });

    it('renders mixed string and `Htmlable` merge tags via `toHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'greeting']],
                    ['type' => 'text', 'text' => ' '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'badge']],
                ]],
            ],
        ])->mergeTags([
            'greeting' => 'Hello',
            'badge' => new HtmlString('<strong>Admin</strong>'),
        ]);

        expect($renderer->toHtml())
            ->toBe('<p><span data-type="mergeTag" data-id="greeting">Hello</span> <strong>Admin</strong></p>');
    });

    it('renders mixed string and `Htmlable` merge tags inline via `toText()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'greeting']],
                    ['type' => 'text', 'text' => ' '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'badge']],
                ]],
            ],
        ])->mergeTags([
            'greeting' => 'Hello',
            'badge' => new HtmlString('<strong>Admin</strong>'),
        ]);

        expect($renderer->toText())->toBe('Hello Admin');
    });

    it('renders `null`, empty string, and missing merge tags as empty `<span>` elements via `toUnsafeHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'A'],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'null_val']],
                    ['type' => 'text', 'text' => 'B'],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'empty_str']],
                    ['type' => 'text', 'text' => 'C'],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'missing']],
                    ['type' => 'text', 'text' => 'D'],
                ]],
            ],
        ])->mergeTags(['null_val' => null, 'empty_str' => '']);

        expect($renderer->toUnsafeHtml())
            ->toBe('<p>A<span data-type="mergeTag" data-id="null_val"></span>B<span data-type="mergeTag" data-id="empty_str"></span>C<span data-type="mergeTag" data-id="missing"></span>D</p>');
    });

    it('renders `null`, empty string, and missing merge tags as empty `<span>` elements via `toHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'A'],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'null_val']],
                    ['type' => 'text', 'text' => 'B'],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'empty_str']],
                    ['type' => 'text', 'text' => 'C'],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'missing']],
                    ['type' => 'text', 'text' => 'D'],
                ]],
            ],
        ])->mergeTags(['null_val' => null, 'empty_str' => '']);

        expect($renderer->toHtml())
            ->toBe('<p>A<span data-type="mergeTag" data-id="null_val"></span>B<span data-type="mergeTag" data-id="empty_str"></span>C<span data-type="mergeTag" data-id="missing"></span>D</p>');
    });

    it('renders `null`, empty string, and missing merge tags as empty inline content via `toText()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'A'],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'null_val']],
                    ['type' => 'text', 'text' => 'B'],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'empty_str']],
                    ['type' => 'text', 'text' => 'C'],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'missing']],
                    ['type' => 'text', 'text' => 'D'],
                ]],
            ],
        ])->mergeTags(['null_val' => null, 'empty_str' => '']);

        expect($renderer->toText())->toBe('ABCD');
    });

    it('renders an unresolved merge tag as an empty `<span>` when no `mergeTags()` is called via `toUnsafeHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                ]],
            ],
        ]);

        expect($renderer->toUnsafeHtml())
            ->toBe('<p><span data-type="mergeTag" data-id="name"></span></p>');
    });

    it('renders an unresolved merge tag as an empty `<span>` when no `mergeTags()` is called via `toHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                ]],
            ],
        ]);

        expect($renderer->toHtml())
            ->toBe('<p><span data-type="mergeTag" data-id="name"></span></p>');
    });

    it('renders an unresolved merge tag as empty text via `toText()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                ]],
            ],
        ]);

        expect($renderer->toText())->toBe('');
    });

    it('renders merge tags across multiple paragraphs via `toUnsafeHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Hello '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                ]],
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Your role is '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'role']],
                    ['type' => 'text', 'text' => '.'],
                ]],
            ],
        ])->mergeTags(['name' => 'John', 'role' => new HtmlString('<em>admin</em>')]);

        expect($renderer->toUnsafeHtml())
            ->toBe('<p>Hello <span data-type="mergeTag" data-id="name">John</span></p><p>Your role is <em>admin</em>.</p>');
    });

    it('renders merge tags across multiple paragraphs via `toHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Hello '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                ]],
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Your role is '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'role']],
                    ['type' => 'text', 'text' => '.'],
                ]],
            ],
        ])->mergeTags(['name' => 'John', 'role' => new HtmlString('<em>admin</em>')]);

        expect($renderer->toHtml())
            ->toBe('<p>Hello <span data-type="mergeTag" data-id="name">John</span></p><p>Your role is <em>admin</em>.</p>');
    });

    it('renders merge tags inline within each paragraph, with paragraph separators preserved via `toText()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Hello '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                ]],
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Your role is '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'role']],
                    ['type' => 'text', 'text' => '.'],
                ]],
            ],
        ])->mergeTags(['name' => 'John', 'role' => new HtmlString('<em>admin</em>')]);

        expect($renderer->toText())->toBe("Hello John\n\nYour role is admin.");
    });

    it('renders a string merge tag inside a heading via `toUnsafeHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [
                    ['type' => 'text', 'text' => 'Welcome '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                ]],
            ],
        ])->mergeTags(['name' => 'John']);

        expect($renderer->toUnsafeHtml())
            ->toBe('<h2>Welcome <span data-type="mergeTag" data-id="name">John</span></h2>');
    });

    it('renders a string merge tag inline inside a heading via `toText()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [
                    ['type' => 'text', 'text' => 'Welcome '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                ]],
            ],
        ])->mergeTags(['name' => 'John']);

        expect($renderer->toText())->toBe('Welcome John');
    });

    it('normalizes a stored `rawHtmlMergeTag` back to a `mergeTag` and re-resolves the value via `toUnsafeHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'rawHtmlMergeTag', 'attrs' => ['id' => 'name'], 'html' => '<b>stale</b>'],
                ]],
            ],
        ])->mergeTags(['name' => 'Fresh']);

        expect($renderer->toUnsafeHtml())
            ->toBe('<p><span data-type="mergeTag" data-id="name">Fresh</span></p>');
    });

    it('normalizes a stored `rawHtmlMergeTag` back to a `mergeTag` and re-resolves the value via `toText()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'rawHtmlMergeTag', 'attrs' => ['id' => 'name'], 'html' => '<b>stale</b>'],
                ]],
            ],
        ])->mergeTags(['name' => 'Fresh']);

        expect($renderer->toText())->toBe('Fresh');
    });

    it('resolves a `Closure` returning a string via `toUnsafeHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'lazy']],
                ]],
            ],
        ])->mergeTags(['lazy' => fn (): string => 'resolved']);

        expect($renderer->toUnsafeHtml())
            ->toBe('<p><span data-type="mergeTag" data-id="lazy">resolved</span></p>');
    });

    it('resolves a `Closure` returning an `Htmlable` via `toUnsafeHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'lazy_html']],
                ]],
            ],
        ])->mergeTags(['lazy_html' => fn (): HtmlString => new HtmlString('<b>bold</b>')]);

        expect($renderer->toUnsafeHtml())
            ->toBe('<p><b>bold</b></p>');
    });

    it('resolves a `Closure` returning an `Htmlable` and extracts text via `toText()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'lazy_html']],
                ]],
            ],
        ])->mergeTags(['lazy_html' => fn (): HtmlString => new HtmlString('<b>bold</b>')]);

        expect($renderer->toText())->toBe('bold');
    });

    it('renders an empty `Htmlable` merge tag as nothing between surrounding text via `toUnsafeHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'before'],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'empty_html']],
                    ['type' => 'text', 'text' => 'after'],
                ]],
            ],
        ])->mergeTags(['empty_html' => new HtmlString('')]);

        expect($renderer->toUnsafeHtml())
            ->toBe('<p>beforeafter</p>');
    });

    it('renders an empty `Htmlable` merge tag as nothing between surrounding text via `toText()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'before'],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'empty_html']],
                    ['type' => 'text', 'text' => 'after'],
                ]],
            ],
        ])->mergeTags(['empty_html' => new HtmlString('')]);

        expect($renderer->toText())->toBe('beforeafter');
    });

    it('renders two adjacent string merge tags without spacing between them via `toUnsafeHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'first']],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'second']],
                ]],
            ],
        ])->mergeTags(['first' => 'Hello', 'second' => 'World']);

        expect($renderer->toUnsafeHtml())
            ->toBe('<p><span data-type="mergeTag" data-id="first">Hello</span><span data-type="mergeTag" data-id="second">World</span></p>');
    });

    it('renders two adjacent string merge tags without spacing between them via `toText()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'first']],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'second']],
                ]],
            ],
        ])->mergeTags(['first' => 'Hello', 'second' => 'World']);

        expect($renderer->toText())->toBe('HelloWorld');
    });

    it('renders two adjacent `Htmlable` merge tags without spacing between them via `toUnsafeHtml()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'first']],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'second']],
                ]],
            ],
        ])->mergeTags([
            'first' => new HtmlString('<b>Hello</b>'),
            'second' => new HtmlString('<em>World</em>'),
        ]);

        expect($renderer->toUnsafeHtml())
            ->toBe('<p><b>Hello</b><em>World</em></p>');
    });

    it('renders a string merge tag touching parentheses without whitespace via `toText()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => '('],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                    ['type' => 'text', 'text' => ')'],
                ]],
            ],
        ])->mergeTags(['name' => 'John']);

        expect($renderer->toText())->toBe('(John)');
    });

    it('renders an `Htmlable` merge tag touching parentheses without whitespace via `toText()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => '('],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                    ['type' => 'text', 'text' => ')'],
                ]],
            ],
        ])->mergeTags(['name' => new HtmlString('<strong>John</strong>')]);

        expect($renderer->toText())->toBe('(John)');
    });

    it('renders a merge tag inline with differently-marked adjacent text via `toText()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Hello ', 'marks' => [['type' => 'bold']]],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'name']],
                    ['type' => 'text', 'text' => '!'],
                ]],
            ],
        ])->mergeTags(['name' => 'John']);

        expect($renderer->toText())->toBe('Hello John!');
    });

    it('normalizes whitespace from multi-line `Htmlable` merge tags via `toText()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Info: '],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'card']],
                ]],
            ],
        ])->mergeTags(['card' => new HtmlString('
            <div class="card">
                <h3>Title</h3>
                <p>Description</p>
            </div>
        ')]);

        expect($renderer->toText())->toBe('Info: Title Description');
    });

    it('normalizes whitespace from block-level `Htmlable` merge tags via `toText()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => '('],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'items']],
                    ['type' => 'text', 'text' => ')'],
                ]],
            ],
        ])->mergeTags(['items' => new HtmlString('<ul><li>Item 1</li><li>Item 2</li></ul>')]);

        expect($renderer->toText())->toBe('(Item 1Item 2)');
    });

    it('renders two adjacent `Htmlable` merge tags without spacing between them via `toText()`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'first']],
                    ['type' => 'mergeTag', 'attrs' => ['id' => 'second']],
                ]],
            ],
        ])->mergeTags([
            'first' => new HtmlString('<b>Hello</b>'),
            'second' => new HtmlString('<em>World</em>'),
        ]);

        expect($renderer->toText())->toBe('HelloWorld');
    });
});

describe('inline content in `toText()`', function (): void {
    it('keeps inline content on the same line', function (string $html, string $text): void {
        expect(RichContentRenderer::make($html)->toText())->toBe($text);
    })->with([
        'bold' => ['<p>Hello <strong>world</strong>!</p>', 'Hello world!'],
        'link' => ['<p>Read <a href="https://example.com">the docs</a> first.</p>', 'Read the docs first.'],
        'heading' => ['<h2>Hello <em>world</em></h2>', 'Hello world'],
        'image' => ['<p>Before<img src="https://example.com/image.png"> after</p>', 'Before after'],
    ]);

    it('renders a hard break as a single line break', function (): void {
        expect(RichContentRenderer::make('<p>First line<br>Second line</p>')->toText())
            ->toBe("First line\nSecond line");
    });

    it('still separates blocks', function (): void {
        $html = '<p>Hello <strong>world</strong></p><ul><li><p>First <em>item</em></p></li><li><p>Second</p></li></ul>';

        expect(RichContentRenderer::make($html)->toText())
            ->toBe("Hello world\n\nFirst item\n\nSecond");
    });

    it('renders mentions inline', function (array $attributes, string $text): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Hello '],
                    ['type' => 'mention', 'attrs' => $attributes],
                    ['type' => 'text', 'text' => '!'],
                ]],
            ],
        ])->mentions([
            MentionProvider::make('@')->items(['1' => 'Jane Doe']),
        ]);

        expect($renderer->toText())->toBe($text);
    })->with([
        'label from the provider' => [['id' => '1', 'char' => '@'], 'Hello @Jane Doe!'],
        'stored label' => [['id' => '2', 'label' => 'design', 'char' => '#'], 'Hello #design!'],
        'no label' => [['id' => '3', 'char' => '@'], 'Hello @3!'],
    ]);

    it('renders mentions inline without mention providers', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mention', 'attrs' => ['id' => '1', 'label' => 'Jane Doe', 'char' => '@']],
                    ['type' => 'text', 'text' => ' and '],
                    ['type' => 'mention', 'attrs' => ['id' => '2', 'char' => '@']],
                    ['type' => 'text', 'text' => '!'],
                ]],
            ],
        ]);

        expect($renderer->toText())->toBe('@Jane Doe and !');
    });

    it('does not resolve mention URLs', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mention', 'attrs' => ['id' => '1', 'char' => '@']],
                ]],
            ],
        ])->mentions([
            MentionProvider::make('@')
                ->items(['1' => 'Jane Doe'])
                ->url(static fn () => throw new RuntimeException('The URL should not be resolved.')),
        ]);

        expect($renderer->toText())->toBe('@Jane Doe');
    });

    it('ignores text nodes without text', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'Hello '],
                    ['type' => 'text'],
                    ['type' => 'text', 'text' => 'world'],
                ]],
            ],
        ]);

        expect($renderer->toText())->toBe('Hello world');
    });
});

describe('mentions', function (): void {
    it('renders mentions as `<span>` elements with `data-type="mention"`', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mention',
                            'attrs' => [
                                'id' => '1',
                                'label' => 'John Doe',
                                'char' => '@',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('<span');
        expect($html)->toContain('data-type="mention"');
        expect($html)->toContain('@John Doe');

        $document = RichContentRenderer::make($html)->getEditor()->getDocument();
        $mention = $document['content'][0]['content'][0];

        expect($mention['type'])->toBe('mention')
            ->and($mention['attrs']['id'])->toBe('1')
            ->and($mention['attrs']['label'])->toBe('John Doe')
            ->and($mention)->not->toHaveKey('content');
    });

    it('hydrates mention labels from `MentionProvider` when label is missing', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mention',
                            'attrs' => [
                                'id' => '1',
                                'char' => '@',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $renderer->mentions([
            MentionProvider::make('@')
                ->getLabelsUsing(fn (array $ids): array => ['1' => 'John Doe']),
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('@John Doe');
    });

    it('does not render a stored mention `href` without a provider URL', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mention',
                            'attrs' => [
                                'id' => '1',
                                'label' => 'John Doe',
                                'char' => '@',
                                'href' => 'javascript:alert(document.domain)',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        expect($renderer->toUnsafeHtml())
            ->toContain('<span')
            ->not->toContain('href=')
            ->not->toContain('javascript:');
    });

    it('renders mentions as `<a>` elements when `MentionProvider` has a `url()` configured', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mention',
                            'attrs' => [
                                'id' => '1',
                                'char' => '@',
                                'href' => 'javascript:alert(document.domain)',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $renderer->mentions([
            MentionProvider::make('@')
                ->getLabelsUsing(fn (array $ids): array => ['1' => 'John Doe'])
                ->url(fn (string $id, string $label): string => "/users/{$id}"),
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('<a');
        expect($html)->toContain('href="/users/1"');
        expect($html)->toContain('data-type="mention"');
        expect($html)->toContain('@John Doe');

        $document = RichContentRenderer::make($html)->getEditor()->getDocument();
        $mention = $document['content'][0]['content'][0];

        expect($mention['type'])->toBe('mention')
            ->and($mention['attrs']['href'])->toBe('/users/1')
            ->and($mention['attrs']['char'])->toBe('@')
            ->and($mention)->not->toHaveKey('content');
    });

    it('batch fetches labels for multiple mentions with the same char', function (): void {
        $fetchedIds = [];

        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mention',
                            'attrs' => [
                                'id' => '1',
                                'char' => '@',
                            ],
                        ],
                        [
                            'type' => 'text',
                            'text' => ' and ',
                        ],
                        [
                            'type' => 'mention',
                            'attrs' => [
                                'id' => '2',
                                'char' => '@',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $renderer->mentions([
            MentionProvider::make('@')
                ->getLabelsUsing(function (array $ids) use (&$fetchedIds): array {
                    $fetchedIds = $ids;

                    return [
                        '1' => 'John',
                        '2' => 'Jane',
                    ];
                }),
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($fetchedIds)->toBe(['1', '2']);
        expect($html)->toContain('@John');
        expect($html)->toContain('@Jane');
    });

    it('handles multiple mention providers with different chars', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mention',
                            'attrs' => [
                                'id' => '1',
                                'char' => '@',
                            ],
                        ],
                        [
                            'type' => 'text',
                            'text' => ' mentioned ',
                        ],
                        [
                            'type' => 'mention',
                            'attrs' => [
                                'id' => '100',
                                'char' => '#',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $renderer->mentions([
            MentionProvider::make('@')
                ->getLabelsUsing(fn (array $ids): array => ['1' => 'John']),
            MentionProvider::make('#')
                ->getLabelsUsing(fn (array $ids): array => ['100' => 'issue-123']),
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('@John');
        expect($html)->toContain('#issue-123');
    });

    it('falls back to existing label when provider returns no label', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mention',
                            'attrs' => [
                                'id' => '999',
                                'char' => '@',
                                'label' => 'Existing Label',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $renderer->mentions([
            MentionProvider::make('@')
                ->getLabelsUsing(fn (array $ids): array => []),
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('@Existing Label');
    });

    it('falls back to id as label when provider returns no label and no label is set', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mention',
                            'attrs' => [
                                'id' => '999',
                                'char' => '@',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $renderer->mentions([
            MentionProvider::make('@')
                ->getLabelsUsing(fn (array $ids): array => []),
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('@999');
    });

    it('renders mentions without provider configured', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mention',
                            'attrs' => [
                                'id' => '1',
                                'label' => 'John',
                                'char' => '@',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('@John');
    });

    it('defaults malformed mention trigger characters before looking up providers', function (bool $hasProvider): void {
        $providers = $hasProvider ? [MentionProvider::make('@')->items(['1' => 'Alice'])] : [];
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [['type' => 'paragraph', 'content' => [
                ['type' => 'mention', 'attrs' => ['id' => '1', 'char' => ['invalid' => '@'], 'label' => 'Alice']],
                ['type' => 'text', 'text' => 'Kept sibling'],
            ]]],
        ])->mentions($providers);

        expect(html_entity_decode(strip_tags($renderer->toHtml())))->toBe('@AliceKept sibling');
    })->with([false, true]);

    it('uses static `items()` for label lookup when `getLabelsUsing()` is not configured', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mention',
                            'attrs' => [
                                'id' => 'admin',
                                'char' => '@',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $renderer->mentions([
            MentionProvider::make('@')
                ->items([
                    'admin' => 'Administrator',
                    'user' => 'Regular User',
                ]),
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('@Administrator');
    });

    it('renders mentions without labels as empty spans', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'mention',
                            'attrs' => [
                                'id' => '1',
                                'char' => '@',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('<span data-type="mention" data-id="1" data-char="@"></span>');
    });
});

describe('link protocols', function (): void {
    it('preserves links with default protocols', function (): void {
        $renderer = RichContentRenderer::make(
            '<p><a href="https://example.com">Link</a></p>',
        );

        $html = $renderer->toUnsafeHtml();

        expect($html)
            ->toContain('href="https://example.com"')
            ->not->toContain('target=')
            ->not->toContain('rel=');
    });

    it('strips links with unknown protocols by default', function (): void {
        $renderer = RichContentRenderer::make(
            '<p><a href="myapp:///path"><strong>Link</strong></a></p>',
        );

        $html = $renderer->toUnsafeHtml();

        expect($html)->not->toContain('myapp:///path');
    });

    it('preserves links with custom protocols when `linkProtocols()` includes them', function (): void {
        $renderer = RichContentRenderer::make(
            '<p><a href="myapp:///cards?id=123"><strong>Open App</strong></a></p>',
        );

        $renderer->linkProtocols([
            ...RichContentRenderer::make()->getLinkProtocols(),
            'myapp',
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('href="myapp:///cards?id=123"');
    });

    it('uses default protocols from `Link` when `linkProtocols()` is not set', function (): void {
        $renderer = RichContentRenderer::make();

        $protocols = $renderer->getLinkProtocols();

        expect($protocols)
            ->toContain('http')
            ->toContain('https')
            ->toContain('mailto')
            ->toContain('tel');
    });

    it('preserves explicit link attributes during HTML round-trip', function (): void {
        $renderer = RichContentRenderer::make(
            '<p><a href="https://example.com" target="_blank" rel="noopener noreferrer">Link</a></p>',
        );

        $html = $renderer->toUnsafeHtml();

        expect($html)
            ->toContain('href="https://example.com"')
            ->toContain('target="_blank"')
            ->toContain('rel="noopener noreferrer"');
    });
});

describe('CSS injection', function (): void {
    it('safely serializes JSON `textAlign` values', function (mixed $alignment, ?string $expectedAlignment): void {
        $content = [
            'type' => 'doc',
            'content' => array_map(static fn (string $type): array => [
                'type' => $type,
                'attrs' => ['textAlign' => $alignment, 'level' => 2],
                'content' => [['type' => 'text', 'text' => 'Aligned content']],
            ], ['paragraph', 'heading']),
        ];

        $renderer = RichContentRenderer::make($content);
        $expectedStyle = $expectedAlignment === null ? '' : ' style="text-align: ' . $expectedAlignment . ';"';

        expect($renderer->toUnsafeHtml())->toBe("<p{$expectedStyle}>Aligned content</p><h2{$expectedStyle}>Aligned content</h2>")
            ->and($renderer->toHtml())->not->toContain('--alignment-injected');
    })->with([
        'injected declaration' => ['center; --alignment-injected: 1', null],
        'inherited alignment' => ['inherit', 'inherit'],
        'empty' => ['', null],
        'null' => [null, null],
        'number' => [1, null],
        'boolean' => [true, null],
        'array' => [['center'], null],
        'object' => [(object) ['alignment' => 'center'], null],
        'default' => ['start', null],
        'center' => ['center', 'center'],
        'end' => ['end', 'end'],
        'justify' => ['justify', 'justify'],
        'legacy left' => ['left', 'left'],
        'legacy right' => ['right', 'right'],
    ]);

    it('fails closed when stored grid attributes cannot be rendered', function (string $method, string $attribute): void {
        $document = [
            'type' => 'doc',
            'content' => [[
                'type' => 'grid',
                'attrs' => ['data-cols' => ($attribute === 'data-cols') ? ['invalid' => 2] : 2],
                'content' => [[
                    'type' => 'gridColumn',
                    'attrs' => ['data-col-span' => ($attribute === 'data-col-span') ? ['invalid' => 1] : 1],
                    'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Grid content']]]],
                ]],
            ]],
        ];

        expect(RichContentRenderer::make($document)->{$method}())->toBe('');
    })->with(['toHtml', 'toUnsafeHtml'])->with(['data-col-span', 'data-cols']);

    it('casts a malicious `data-cols` to an integer so it cannot inject CSS declarations', function (): void {
        $html = RichContentRenderer::make(
            '<div class="grid-layout" data-cols="1, minmax(0,1fr)); position:fixed; inset:0; background-image:url(//attacker" data-from-breakpoint="lg"><div class="grid-layout-col" data-col-span="1">x</div></div>',
        )->toHtml();

        expect($html)
            ->not->toContain('position:fixed')
            ->not->toContain('url(//attacker')
            ->toContain('style="--cols: repeat(1, minmax(0, 1fr));"');
    });

    it('casts a malicious `data-col-span` to an integer so it cannot inject CSS declarations', function (): void {
        $html = RichContentRenderer::make(
            '<div class="grid-layout" data-cols="2"><div class="grid-layout-col" data-col-span="1); position:fixed; inset:0; background-image:url(//attacker">x</div></div>',
        )->toHtml();

        expect($html)
            ->not->toContain('position:fixed')
            ->not->toContain('url(//attacker')
            ->toContain('style="--col-span: span 1 / span 1;"');
    });

    it('renders a legitimate `data-cols` value into the grid `style`', function (): void {
        $html = RichContentRenderer::make(
            '<div class="grid-layout" data-cols="3" data-from-breakpoint="lg"><div class="grid-layout-col" data-col-span="2">x</div></div>',
        )->toHtml();

        expect($html)
            ->toContain('style="--cols: repeat(3, minmax(0, 1fr));"')
            ->toContain('style="--col-span: span 2 / span 2;"');
    });

    it('rejects a `data-color` that tries to break out of the declaration', function (): void {
        $html = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'hi', 'marks' => [
                        ['type' => 'textColor', 'attrs' => ['data-color' => 'red;position:fixed;inset:0;background-image:url(//attacker)']],
                    ]],
                ]],
            ],
        ])->toHtml();

        // The raw payload echoes harmlessly inside the `data-color` attribute, but it must never
        // reach a `style` attribute, where the `;` would inject additional CSS declarations.
        expect($html)
            ->not->toContain('style=')
            ->not->toContain('--color:');
    });

    it('rejects a `data-color` containing `url()` that the previous looser guard would have allowed', function (): void {
        $html = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'hi', 'marks' => [
                        ['type' => 'textColor', 'attrs' => ['data-color' => 'url(//attacker)']],
                    ]],
                ]],
            ],
        ])->toHtml();

        expect($html)->not->toContain('--color:');
    });

    it('renders a legitimate unregistered `data-color` into the text color `style`', function (): void {
        $html = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'text' => 'hi', 'marks' => [
                        ['type' => 'textColor', 'attrs' => ['data-color' => '#00ff00']],
                    ]],
                ]],
            ],
        ])->toHtml();

        expect($html)->toContain('--color: #00ff00; --dark-color: #00ff00');
    });

    it('rejects a malicious image `width` so it cannot inject CSS declarations', function (): void {
        $html = RichContentRenderer::make(
            '<img src="https://example.com/a.jpg" width="100;position:fixed;inset:0;background-image:url(//attacker)">',
        )->toHtml();

        expect($html)
            ->not->toContain('position:fixed')
            ->not->toContain('url(//attacker')
            ->not->toContain('style=');
    });

    it('renders legitimate image `width` and `height` into the `style`', function (): void {
        $html = RichContentRenderer::make(
            '<img src="https://example.com/a.jpg" width="200" height="150">',
        )->toHtml();

        expect($html)
            ->toContain('width: 200px')
            ->toContain('height: 150px');
    });

    it('appends `px` to a unitless image `width` in the `style` but keeps the attribute unitless', function (): void {
        $html = RichContentRenderer::make(
            '<img src="https://example.com/a.jpg" width="200">',
        )->toHtml();

        expect($html)
            ->toContain('width="200"')
            ->toContain('width: 200px');
    });

    it('does not append `px` to an image `width` that carries a CSS unit', function (): void {
        $html = RichContentRenderer::make(
            '<img src="https://example.com/a.jpg" style="width: 50%">',
        )->toHtml();

        expect($html)
            ->toContain('width: 50%')
            ->not->toContain('width: 50%px');
    });

    it('preserves a legitimate image `width` that carries a CSS unit', function (): void {
        $html = RichContentRenderer::make(
            '<img src="https://example.com/a.jpg" style="width: 100px">',
        )->toHtml();

        expect($html)->toContain('width: 100px');
    });
});

describe('`getMergeTagValue()` logic', function (): void {
    it('resolves a merge tag value', function (): void {
        $renderer = RichContentRenderer::make('')
            ->mergeTags(['name' => 'John Doe']);

        expect($renderer->getMergeTagValue('name'))->toBe('John Doe');
    });

    it('resolves a `Closure` merge tag value and caches it', function (): void {
        $callCount = 0;
        $renderer = RichContentRenderer::make('')
            ->mergeTags(['name' => static function () use (&$callCount): string {
                $callCount++;

                return 'Computed';
            }]);

        expect($renderer->getMergeTagValue('name'))->toBe('Computed');
        expect($renderer->getMergeTagValue('name'))->toBe('Computed');
        expect($callCount)->toBe(1);
    });

    it('returns `null` for missing merge tag', function (): void {
        $renderer = RichContentRenderer::make('')
            ->mergeTags(['name' => 'John']);

        expect($renderer->getMergeTagValue('missing'))->toBeNull();
    });
});

describe('`getCustomBlockHtml()` logic', function (): void {
    it('finds block by string value (class name)', function (): void {
        $renderer = RichContentRenderer::make('')
            ->customBlocks([RendererTestAlertBlock::class]);

        expect($renderer->getCustomBlockHtml('alert', ['type' => 'warning']))->toBe('<div class="alert-warning"></div>');
    });

    it('finds block by string key with config data', function (): void {
        $renderer = RichContentRenderer::make('')
            ->customBlocks([RendererTestAlertBlock::class => ['message' => 'Hello']]);

        expect($renderer->getCustomBlockHtml('alert', ['type' => 'info']))->toBe('<div class="alert-info">Hello</div>');
    });

    it('returns `null` for non-existent block ID', function (): void {
        $renderer = RichContentRenderer::make('')
            ->customBlocks([RendererTestAlertBlock::class]);

        expect($renderer->getCustomBlockHtml('nonexistent', []))->toBeNull();
    });

    it('finds correct block among multiple blocks', function (): void {
        $renderer = RichContentRenderer::make('')
            ->customBlocks([RendererTestAlertBlock::class, RendererTestBannerBlock::class]);

        expect($renderer->getCustomBlockHtml('banner', ['text' => 'Hi']))->toBe('<div class="banner">Hi</div>');
        expect($renderer->getCustomBlockHtml('alert', ['type' => 'error']))->toBe('<div class="alert-error"></div>');
    });

    it('flattens grouped blocks and finds them by ID', function (): void {
        $renderer = RichContentRenderer::make('')
            ->customBlocks([
                'Alerts' => [RendererTestAlertBlock::class],
                RendererTestBannerBlock::class,
            ]);

        expect($renderer->getCustomBlockHtml('alert', ['type' => 'info']))->toBe('<div class="alert-info"></div>');
        expect($renderer->getCustomBlockHtml('banner', ['text' => 'Hi']))->toBe('<div class="banner">Hi</div>');
    });

    it('preserves data associations alongside groups', function (): void {
        $renderer = RichContentRenderer::make('')
            ->customBlocks([
                RendererTestAlertBlock::class => ['message' => 'With data'],
                'Banners' => [
                    RendererTestBannerBlock::class,
                ],
            ]);

        expect($renderer->getCustomBlockHtml('alert', ['type' => 'warning']))->toBe('<div class="alert-warning">With data</div>');
        expect($renderer->getCustomBlockHtml('banner', ['text' => 'Hi']))->toBe('<div class="banner">Hi</div>');
    });

    it('preserves data associations within groups', function (): void {
        $renderer = RichContentRenderer::make('')
            ->customBlocks([
                'Alerts' => [
                    RendererTestAlertBlock::class => ['message' => 'From group'],
                ],
            ]);

        expect($renderer->getCustomBlockHtml('alert', ['type' => 'warning']))->toBe('<div class="alert-warning">From group</div>');
    });
});

describe('custom block rendering', function (): void {
    it('renders content whose custom block, merge tag and mention identifiers are not strings', function (string $method): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'customBlock', 'attrs' => ['id' => ['alert']]],
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'mergeTag', 'attrs' => ['id' => ['name']]],
                    ['type' => 'mention', 'attrs' => ['id' => ['1']]],
                    ['type' => 'mention', 'attrs' => ['id' => '2', 'label' => ['Bob']]],
                    ['type' => 'text', 'text' => 'Kept text'],
                ]],
            ],
        ])
            ->customBlocks([RendererTestAlertBlock::class])
            ->mergeTags(['name' => 'Alice'])
            ->mentions([MentionProvider::make('@')->items(['1' => 'Alice'])->url(static fn (string $id, string $label): string => "/users/{$id}")]);

        expect($renderer->{$method}())->toContain('Kept text')
            ->not->toContain('Alice');
    })->with(['toHtml', 'toUnsafeHtml', 'toText']);

    it('renders custom block HTML in output', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'customBlock',
                    'attrs' => [
                        'id' => 'alert',
                        'config' => ['type' => 'warning'],
                        'label' => 'Alert',
                        'preview' => '',
                    ],
                ],
            ],
        ]);

        $renderer->customBlocks([RendererTestAlertBlock::class]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('<div class="alert-warning"></div>');
    });

    it('renders custom block with keyed data in output', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'customBlock',
                    'attrs' => [
                        'id' => 'alert',
                        'config' => ['type' => 'info'],
                        'label' => 'Alert',
                        'preview' => '',
                    ],
                ],
            ],
        ]);

        $renderer->customBlocks([RendererTestAlertBlock::class => ['message' => 'Hello World']]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toContain('<div class="alert-info">Hello World</div>');
    });

    it('passes array configuration to custom block renderers from every stored format', function (string $format, mixed $config, array $expectedConfig): void {
        $document = [
            'type' => 'doc',
            'content' => [['type' => 'customBlock', 'attrs' => ['id' => 'config-block', 'config' => $config]]],
        ];
        $content = match ($format) {
            'HTML' => '<div data-type="customBlock" data-id="config-block" data-config="' . e(json_encode($config)) . '"></div>',
            'JSON' => json_encode($document),
            default => $document,
        };
        $renderer = RichContentRenderer::make($content)->customBlocks([RendererTestConfigBlock::class => ['message' => 'Extra data']]);

        expect($renderer->toHtml())->toBe('<p>' . e(json_encode($expectedConfig)) . ' Extra data</p>')
            ->and($renderer->toUnsafeHtml())->toBe('<p>' . e(json_encode($expectedConfig)) . ' Extra data</p>');
    })->with(['HTML', 'JSON', 'array'])->with([
        'string' => ['invalid', []],
        'true' => [true, []],
        'false' => [false, []],
        'integer' => [42, []],
        'float' => [1.5, []],
        'null' => [null, []],
        'object' => [(object) ['nested' => (object) ['enabled' => false]], ['nested' => ['enabled' => false]]],
        'list' => [['first', ['second' => false]], ['first', ['second' => false]]],
        'nested configuration' => [
            ['heading' => 'Café <hero>', 'extension' => ['type' => 'custom', 'content' => [0, false, null]]],
            ['heading' => 'Café <hero>', 'extension' => ['type' => 'custom', 'content' => [0, false, null]]],
        ],
    ]);

    it('uses empty configuration for malformed HTML custom block JSON', function (string $config): void {
        $renderer = RichContentRenderer::make('<div data-type="customBlock" data-id="config-block" data-config="' . e($config) . '"></div>')
            ->customBlocks([RendererTestConfigBlock::class => ['message' => 'Extra data']]);

        expect($renderer->toHtml())->toBe('<p>[] Extra data</p>');
    })->with(['{broken', '{"text":"\uD800"}', '1e400', '{"limit":1e400}']);

    it('preserves valid extension data while checking custom block configuration', function (): void {
        $plugin = new class extends TestRichContentPlugin
        {
            public function getTipTapPhpExtensions(): array
            {
                return [new class extends Paragraph
                {
                    public static $name = 'pluginParagraph';
                }];
            }
        };
        $document = [
            'type' => 'doc',
            'content' => [
                ['type' => 'pluginParagraph', 'attrs' => ['metadata' => ['type' => 'extension', 'content' => [0, false, null]]], 'content' => [['type' => 'text', 'text' => 'Plugin content']]],
                ['type' => 'customBlock', 'attrs' => ['id' => 'config-block', 'config' => ['heading' => 'Café', 'extension' => ['enabled' => false]]]],
            ],
        ];
        $renderer = RichContentRenderer::make($document)
            ->plugins([$plugin])
            ->customBlocks([RendererTestConfigBlock::class => ['message' => 'Extra data']]);

        expect($renderer->toArray())->toBe($document)
            ->and($renderer->toHtml())->toBe('<p>Plugin content</p><p>{&quot;heading&quot;:&quot;Caf\u00e9&quot;,&quot;extension&quot;:{&quot;enabled&quot;:false}} Extra data</p>');
    });

    it('discards unencodable custom block configuration without losing siblings', function (string $config, bool $isJson): void {
        $document = '{"type":"doc","content":[{"type":"customBlock","attrs":{"id":"config-block","config":' . $config . '}},{"type":"paragraph","content":[{"type":"text","text":"Preserved sibling"}]}]}';
        $renderer = RichContentRenderer::make($isJson ? $document : json_decode($document, associative: true))
            ->customBlocks([RendererTestConfigBlock::class => ['message' => 'Extra data']]);

        expect($renderer->toArray()['content'][0]['attrs']['config'])->toBeNull()
            ->and($renderer->toHtml())->toBe('<p>[] Extra data</p><p>Preserved sibling</p>')
            ->and($renderer->toUnsafeHtml())->toBe('<p>[] Extra data</p><p>Preserved sibling</p>')
            ->and($renderer->toText())->toContain('Preserved sibling');
    })->with(['1e400', '{"limit":1e400}'])->with([true, false]);

    it('ignores stored HTML previews without losing serializable content', function (string $preview, bool $registerBlock): void {
        $renderer = RichContentRenderer::make('<div data-type="customBlock" data-id="alert" data-config=\'{"type":"warning"}\' data-preview="' . e($preview) . '"></div><p>Preserved sibling</p>');

        if ($registerBlock) {
            $renderer->customBlocks([RendererTestAlertBlock::class]);
        }

        expect(json_encode($renderer->toArray(), JSON_THROW_ON_ERROR))->toContain('Preserved sibling');

        $html = $renderer->toHtml();

        expect($html)->toContain('<p>Preserved sibling</p>')->not->toContain('Obsolete preview');

        if ($registerBlock) {
            expect($html)->toContain('<div class="alert-warning"></div>');
        }

        expect($renderer->toUnsafeHtml())->toContain('<p>Preserved sibling</p>')
            ->and($renderer->toText())->toContain('Preserved sibling');
    })->with([
        'invalid UTF-8' => base64_encode("\xB1\x31"),
        'malformed base64' => '%%%/w==',
        'obsolete HTML' => base64_encode('<p>Obsolete preview</p>'),
    ])->with([true, false]);

    it('does not crash when content contains an unknown custom block ID', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'customBlock',
                    'attrs' => [
                        'id' => 'nonexistent',
                        'config' => [],
                        'label' => 'Missing',
                        'preview' => '',
                    ],
                ],
            ],
        ]);

        $renderer->customBlocks([RendererTestAlertBlock::class]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toBeString();
    });

    it('renders multiple custom blocks in content', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'customBlock',
                    'attrs' => [
                        'id' => 'alert',
                        'config' => ['type' => 'error'],
                        'label' => 'Alert',
                        'preview' => '',
                    ],
                ],
                [
                    'type' => 'paragraph',
                    'content' => [
                        ['type' => 'text', 'text' => 'Between blocks'],
                    ],
                ],
                [
                    'type' => 'customBlock',
                    'attrs' => [
                        'id' => 'banner',
                        'config' => ['text' => 'Welcome'],
                        'label' => 'Banner',
                        'preview' => '',
                    ],
                ],
            ],
        ]);

        $renderer->customBlocks([RendererTestAlertBlock::class, RendererTestBannerBlock::class]);

        $html = $renderer->toUnsafeHtml();

        expect($html)
            ->toContain('<div class="alert-error"></div>')
            ->toContain('Between blocks')
            ->toContain('<div class="banner">Welcome</div>');
    });

    it('preserves registered custom block HTML while sanitizing other content via `toHtml()`', function (string | array $content): void {
        $renderer = RichContentRenderer::make($content)
            ->customBlocks([RendererTestInteractiveBlock::class])
            ->mergeTags([
                'untrusted' => new HtmlString('<p onclick="doSomething()">Outside block</p><iframe src="https://example.com/untrusted"></iframe>'),
            ]);

        $expected = '<section x-data="{ open: false }"><button x-on:click="open = ! open">&lt;First&gt;</button><iframe src="https://example.com/embed"></iframe></section>';

        expect($renderer->toHtml())
            ->toContain($expected)
            ->toContain('<p>Outside block</p>')
            ->not->toContain('onclick=')
            ->not->toContain('https://example.com/untrusted');

        expect($renderer->toHtml())->toContain($expected);
        expect($renderer->toUnsafeHtml())->toContain('onclick=');
    })->with([
        'HTML' => '<div data-type="customBlock" data-id="interactive" data-config=\'{"label":"<First>"}\'></div><p><span data-type="mergeTag" data-id="untrusted"></span></p>',
        'JSON' => [[
            'type' => 'doc',
            'content' => [
                ['type' => 'customBlock', 'attrs' => ['id' => 'interactive', 'config' => ['label' => '<First>']]],
                ['type' => 'paragraph', 'content' => [['type' => 'mergeTag', 'attrs' => ['id' => 'untrusted']]]],
            ],
        ]],
    ]);

    it('preserves the order of nested and adjacent custom blocks via `toHtml()`', function (): void {
        $html = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'blockquote', 'content' => [
                    ['type' => 'customBlock', 'attrs' => ['id' => 'interactive', 'config' => ['label' => 'First']]],
                ]],
                ['type' => 'customBlock', 'attrs' => ['id' => 'interactive', 'config' => ['label' => 'Second']]],
                ['type' => 'customBlock', 'attrs' => ['id' => 'unknown', 'config' => []]],
                ['type' => 'blockquote', 'content' => [
                    ['type' => 'customBlock', 'attrs' => ['id' => 'interactive', 'config' => ['label' => 'Third']]],
                ]],
            ],
        ])->customBlocks([RendererTestInteractiveBlock::class])->toHtml();

        expect($html)->toBe('<blockquote><section x-data="{ open: false }"><button x-on:click="open = ! open">First</button><iframe src="https://example.com/embed"></iframe></section></blockquote><section x-data="{ open: false }"><button x-on:click="open = ! open">Second</button><iframe src="https://example.com/embed"></iframe></section><blockquote><section x-data="{ open: false }"><button x-on:click="open = ! open">Third</button><iframe src="https://example.com/embed"></iframe></section></blockquote>');
    });

    it('honors application sanitizer policies when rendering custom blocks', function (Closure $configure, bool $shouldRenderBlock): void {
        $this->app->extend(HtmlSanitizerConfig::class, $configure);

        $html = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Before']]],
                ['type' => 'customBlock', 'attrs' => ['id' => 'interactive', 'config' => ['label' => 'First']]],
            ],
        ])->customBlocks([RendererTestInteractiveBlock::class])->toHtml();

        expect($html)->toContain('<p>Before</p>');

        if ($shouldRenderBlock) {
            expect($html)->toContain('<button x-on:click="open = ! open">First</button>');
        } else {
            expect($html)->not->toContain('First')->not->toContain('<iframe');
        }
    })->with([
        'changed carrier elements' => [static fn (HtmlSanitizerConfig $config): HtmlSanitizerConfig => $config->forceAttribute('div', 'class', 'content'), false],
        'blocked carrier elements' => [static fn (HtmlSanitizerConfig $config): HtmlSanitizerConfig => $config->blockElement('div'), false],
        'dropped carrier elements' => [static fn (HtmlSanitizerConfig $config): HtmlSanitizerConfig => $config->dropElement('div'), false],
        'dropped identifying attributes' => [static fn (HtmlSanitizerConfig $config): HtmlSanitizerConfig => $config->dropAttribute('data-id', '*'), false],
    ]);

    it('honors sanitizer input limits when rendering custom blocks', function (int $limit, bool $shouldRenderBefore, bool $shouldRenderBlock, bool $shouldRenderAfter): void {
        $this->app->extend(HtmlSanitizerConfig::class, static fn (HtmlSanitizerConfig $config): HtmlSanitizerConfig => $config->withMaxInputLength($limit));

        $html = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Before']]],
                ['type' => 'customBlock', 'attrs' => ['id' => 'interactive', 'config' => ['label' => 'First']]],
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'After']]],
            ],
        ])->customBlocks([RendererTestInteractiveBlock::class])->toHtml();

        expect(str_contains($html, 'Before'))->toBe($shouldRenderBefore)
            ->and(str_contains($html, '<button x-on:click="open = ! open">First</button>'))->toBe($shouldRenderBlock)
            ->and(str_contains($html, 'After'))->toBe($shouldRenderAfter);

        if (! $shouldRenderBlock) {
            expect($html)->not->toContain('First')->not->toContain('<iframe');
        }
    })->with([
        'before the block' => [13, true, false, false],
        'within the block placeholder' => [35, true, false, false],
        'after all content' => [1000, true, true, true],
        'empty allowance' => [0, false, false, false],
        'unlimited' => [-1, true, true, true],
    ]);

    it('honors a replacement application sanitizer when rendering custom blocks', function (): void {
        $this->app->instance(HtmlSanitizerInterface::class, new class implements HtmlSanitizerInterface
        {
            public function sanitize(string $input): string
            {
                return '<p>Withheld by the application sanitizer</p>';
            }

            public function sanitizeFor(string $element, string $input): string
            {
                return $this->sanitize($input);
            }
        });

        $html = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'customBlock', 'attrs' => ['id' => 'interactive', 'config' => ['label' => 'First']]],
            ],
        ])->customBlocks([RendererTestInteractiveBlock::class])->toHtml();

        expect($html)->toBe('<p>Withheld by the application sanitizer</p>');
    });

    it('does not insert custom block HTML into an attribute from surrounding content', function (string $quote): void {
        $html = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'mergeTag', 'attrs' => ['id' => 'opening']]]],
                ['type' => 'customBlock', 'attrs' => ['id' => 'interactive', 'config' => ['label' => 'First']]],
                ['type' => 'paragraph', 'content' => [['type' => 'mergeTag', 'attrs' => ['id' => 'closing']]]],
            ],
        ])
            ->customBlocks([RendererTestInteractiveBlock::class])
            ->mergeTags([
                'opening' => new HtmlString('<div title=' . $quote),
                'closing' => new HtmlString($quote . '>After</div>'),
            ])
            ->toHtml();

        expect($html)
            ->toContain('After')
            ->not->toContain('<section')
            ->not->toContain('<iframe');
    })->with([
        'double-quoted attribute' => '"',
        'single-quoted attribute' => "'",
    ]);

    it('does not trust stored `renderedCustomBlock` HTML via `toHtml()`', function (array $blocks, string $id): void {
        $html = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                ['type' => 'renderedCustomBlock', 'attrs' => ['id' => $id, 'config' => ['label' => 'Registered']], 'html' => '<iframe src="https://example.com/forged"></iframe>'],
            ],
        ])->customBlocks($blocks)->toHtml();

        expect($html)->not->toContain('https://example.com/forged');

        if ($blocks && ($id === 'interactive')) {
            expect($html)->toContain('<button x-on:click="open = ! open">Registered</button>');
        }
    })->with([
        'registered ID' => [[RendererTestInteractiveBlock::class], 'interactive'],
        'unknown ID' => [[RendererTestInteractiveBlock::class], 'unknown'],
        'no registered blocks' => [[], 'interactive'],
    ]);

    it('skips custom blocks when no blocks are registered', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'customBlock',
                    'attrs' => [
                        'id' => 'alert',
                        'config' => ['type' => 'info'],
                        'label' => 'Alert',
                        'preview' => '',
                    ],
                ],
            ],
        ]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toBeString();
    });

    it('skips custom block nodes without an ID', function (): void {
        $renderer = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'customBlock',
                    'attrs' => [
                        'config' => [],
                        'label' => 'No ID',
                        'preview' => '',
                    ],
                ],
            ],
        ]);

        $renderer->customBlocks([RendererTestAlertBlock::class]);

        $html = $renderer->toUnsafeHtml();

        expect($html)->toBeString();
    });
});

describe('`getMentionProvider()` logic', function (): void {
    it('returns `null` when no providers are set', function (): void {
        $renderer = RichContentRenderer::make('');

        expect($renderer->getMentionProvider('@'))->toBeNull();
    });

    it('finds provider by matching character', function (): void {
        $atProvider = MentionProvider::make('@');
        $hashProvider = MentionProvider::make('#');

        $renderer = RichContentRenderer::make('')
            ->mentions([$atProvider, $hashProvider]);

        expect($renderer->getMentionProvider('#'))->toBe($hashProvider);
    });

    it('falls back to first provider when no character matches', function (): void {
        $atProvider = MentionProvider::make('@');

        $renderer = RichContentRenderer::make('')
            ->mentions([$atProvider]);

        expect($renderer->getMentionProvider('!'))->toBe($atProvider);
    });
});

describe('`getTextColors()` logic', function (): void {
    it('returns defaults when no colors are set', function (): void {
        $renderer = RichContentRenderer::make('');

        $colors = $renderer->getTextColors();

        expect($colors)->toBeArray()->not->toBeEmpty();
        expect(array_values($colors)[0])->toBeInstanceOf(TextColor::class);
    });

    it('transforms string colors to `TextColor` objects', function (): void {
        $renderer = RichContentRenderer::make('')
            ->textColors(['red' => '#ff0000']);

        expect($renderer->getTextColors()['red'])->toBeInstanceOf(TextColor::class);
    });

    it('passes through `TextColor` objects unchanged', function (): void {
        $textColor = TextColor::make('#ff0000', 'red');
        $renderer = RichContentRenderer::make('')
            ->textColors(['red' => $textColor]);

        expect($renderer->getTextColors()['red'])->toBe($textColor);
    });
});

describe('`toArray()` logic', function (): void {
    it('returns empty array when content is empty', function (): void {
        expect(RichContentRenderer::make('')->toArray())->toBe([]);
    });

    it('returns empty array when content is `null`', function (): void {
        expect(RichContentRenderer::make(null)->toArray())->toBe([]);
    });

    it('returns empty array when content is whitespace', function (): void {
        expect(RichContentRenderer::make(' ')->toArray())->toBe([]);
    });
});

describe('blank content', function (): void {
    it('renders an empty string', function (string | array | null $content, string $method): void {
        expect(RichContentRenderer::make($content)->{$method}())->toBe('');
    })->with([
        '`null`' => [null],
        'empty string' => [''],
        'whitespace' => [' '],
        'empty array' => [[]],
    ])->with(['toHtml', 'toUnsafeHtml', 'toText']);
});

describe('fluent API', function (): void {
    it('returns fluent `$this` from setters', function (): void {
        $renderer = RichContentRenderer::make('');

        expect($renderer->content(''))->toBe($renderer);
        expect($renderer->fileAttachmentsDisk('public'))->toBe($renderer);
        expect($renderer->fileAttachmentsVisibility('public'))->toBe($renderer);
        expect($renderer->plugins([]))->toBe($renderer);
        expect($renderer->mergeTags(null))->toBe($renderer);
        expect($renderer->customBlocks(null))->toBe($renderer);
        expect($renderer->mentions(null))->toBe($renderer);
        expect($renderer->textColors(null))->toBe($renderer);
        expect($renderer->linkProtocols(null))->toBe($renderer);
    });
});

describe('file attachment URLs', function (): void {
    it('generates a temporary URL for a private file on disk', function (): void {
        Storage::fake('attachments');
        Storage::disk('attachments')->put('photos/avatar.jpg', 'binary');

        $renderer = RichContentRenderer::make('')
            ->fileAttachmentsDisk('attachments')
            ->fileAttachmentsVisibility('private');

        $url = $renderer->getFileAttachmentUrl('photos/avatar.jpg');

        expect($url)->toBeString();
        expect($url)->toContain('photos/avatar.jpg');
    });

    it('generates a public URL for a file on a public disk', function (): void {
        Storage::fake('public-attachments');
        Storage::disk('public-attachments')->put('photos/logo.jpg', 'binary');

        $renderer = RichContentRenderer::make('')
            ->fileAttachmentsDisk('public-attachments')
            ->fileAttachmentsVisibility('public');

        $url = $renderer->getFileAttachmentUrl('photos/logo.jpg');

        expect($url)->toBeString();
        expect($url)->toContain('photos/logo.jpg');
    });

    it('uses the same default disk and visibility as the editor when none are configured', function (): void {
        config(['filament.default_filesystem_disk' => 'local']);
        Storage::fake('local');
        Storage::fake('public');
        Storage::disk('local')->put('exports/report.csv', 'Private');
        Storage::disk('public')->put('attachments/image.png', 'Public');

        $renderer = RichContentRenderer::make('');

        expect($renderer->getFileAttachmentUrl('attachments/image.png'))->toBe(Storage::disk('public')->url('attachments/image.png'))
            ->and($renderer->getFileAttachmentUrl('exports/report.csv'))->toBeNull();

        $renderer->fileAttachmentsVisibility('private');

        expect($renderer->getFileAttachmentUrl('exports/report.csv'))->toBe(Storage::disk('local')->temporaryUrl(
            'exports/report.csv',
            now()->addMinutes(config('filament.temporary_file_url_expiry_minutes', 30))->endOfHour(),
        ));
    });

    it('returns `null` when the file does not exist on the configured disk', function (): void {
        Storage::fake('attachments');

        $renderer = RichContentRenderer::make('')
            ->fileAttachmentsDisk('attachments')
            ->fileAttachmentsVisibility('public');

        expect($renderer->getFileAttachmentUrl('does-not-exist.jpg'))->toBeNull()
            ->and($renderer->getFileAttachmentUrl('../../outside-the-disk.jpg'))->toBeNull()
            ->and($renderer->getFileAttachmentUrl("photos/a\x01b.jpg"))->toBeNull();
    });

    it('delegates URL generation to a configured `FileAttachmentProvider`', function (): void {
        $provider = new class implements FileAttachmentProvider
        {
            public function getFileAttachmentUrl(mixed $file): ?string
            {
                return "provider://{$file}";
            }

            public function saveUploadedFileAttachment(TemporaryUploadedFile $file): mixed
            {
                return null;
            }

            public function getDefaultFileAttachmentVisibility(): ?string
            {
                return 'private';
            }

            public function isExistingRecordRequiredToSaveNewFileAttachments(): bool
            {
                return false;
            }

            public function cleanUpFileAttachments(array $exceptIds): void {}

            public function attribute(RichContentAttribute $attribute): static
            {
                return $this;
            }
        };

        $renderer = RichContentRenderer::make('')
            ->fileAttachmentProvider($provider);

        expect($renderer->getFileAttachmentUrl('any-id'))->toBe('provider://any-id');
    });

    it('prefers a `FileAttachmentProvider` from a plugin over the default disk lookup', function (): void {
        $plugin = new class implements HasFileAttachmentProvider, RichContentPlugin
        {
            public function getFileAttachmentProvider(): ?FileAttachmentProvider
            {
                return new class implements FileAttachmentProvider
                {
                    public function getFileAttachmentUrl(mixed $file): ?string
                    {
                        return "plugin://{$file}";
                    }

                    public function saveUploadedFileAttachment(TemporaryUploadedFile $file): mixed
                    {
                        return null;
                    }

                    public function getDefaultFileAttachmentVisibility(): ?string
                    {
                        return null;
                    }

                    public function isExistingRecordRequiredToSaveNewFileAttachments(): bool
                    {
                        return false;
                    }

                    public function cleanUpFileAttachments(array $exceptIds): void {}

                    public function attribute(RichContentAttribute $attribute): static
                    {
                        return $this;
                    }
                };
            }

            public function getTipTapPhpExtensions(): array
            {
                return [];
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

        $renderer = RichContentRenderer::make('')->plugins([$plugin]);

        expect($renderer->getFileAttachmentUrl('x'))->toBe('plugin://x');
    });

    it('replaces image `src` with the resolved file attachment URL during `toHtml()`', function (): void {
        Storage::fake('attachments');
        Storage::disk('attachments')->put('photos/a.jpg', 'binary');

        $html = RichContentRenderer::make([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'image',
                            'attrs' => [
                                'id' => 'photos/a.jpg',
                                'src' => 'placeholder',
                            ],
                        ],
                    ],
                ],
            ],
        ])
            ->fileAttachmentsDisk('attachments')
            ->fileAttachmentsVisibility('public')
            ->toHtml();

        expect($html)->toContain('photos/a.jpg');
        expect($html)->not->toContain('src="placeholder"');
    });
});

describe('output sanitization', function (): void {
    it('bounds document depth before TipTap traverses stored content', function (int $depth): void {
        $document = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Deep text']]];

        for ($level = 0; $level < $depth; $level++) {
            $document = ['type' => 'blockquote', 'content' => [$document]];
        }

        $document = ['type' => 'doc', 'content' => [$document]];
        $text = RichContentRenderer::make($document)->toText();

        expect($text)->toBe($depth > 47 ? '' : 'Deep text');
    })->with([47, 48, 240]);

    it('strips `<script>` tags from the rendered HTML via `toHtml()`', function (): void {
        $html = RichContentRenderer::make('<p>Hello</p><script>alert(1)</script>')->toHtml();

        expect($html)->toContain('Hello');
        expect($html)->not->toContain('<script');
    });

    it('keeps safe inline formatting marks through the sanitizer', function (): void {
        $html = RichContentRenderer::make('<p><strong>bold</strong> <em>italic</em></p>')->toHtml();

        expect($html)->toContain('<strong>bold</strong>');
        expect($html)->toContain('<em>italic</em>');
    });
});

class RendererTestAlertBlock extends RichContentCustomBlock
{
    public static function getId(): string
    {
        return 'alert';
    }

    public static function toHtml(array $config, array $data): ?string
    {
        return '<div class="alert-' . ($config['type'] ?? 'info') . '">' . ($data['message'] ?? '') . '</div>';
    }
}

class RendererTestConfigBlock extends RichContentCustomBlock
{
    public static function getId(): string
    {
        return 'config-block';
    }

    public static function toHtml(array $config, array $data): string
    {
        return '<p>' . e(json_encode($config, JSON_THROW_ON_ERROR)) . ' ' . e($data['message']) . '</p>';
    }
}

class RendererTestBannerBlock extends RichContentCustomBlock
{
    public static function getId(): string
    {
        return 'banner';
    }

    public static function toHtml(array $config, array $data): ?string
    {
        return '<div class="banner">' . ($config['text'] ?? '') . '</div>';
    }
}

class RendererTestInteractiveBlock extends RichContentCustomBlock
{
    public static function getId(): string
    {
        return 'interactive';
    }

    public static function toHtml(array $config, array $data): string
    {
        return '<section x-data="{ open: false }"><button x-on:click="open = ! open">' . e($config['label']) . '</button><iframe src="https://example.com/embed"></iframe></section>';
    }
}
