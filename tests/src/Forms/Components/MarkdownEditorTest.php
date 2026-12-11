<?php

use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Repeater;
use Filament\Schemas\Schema;
use Filament\Tests\Fixtures\Enums\IntegerBackedEnum;
use Filament\Tests\Fixtures\Livewire\Livewire;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Fixtures\Resources\Posts\PostResource;
use Filament\Tests\TestCase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

use function Filament\Tests\livewire;

uses(TestCase::class);

beforeEach(function (): void {
    Artisan::call('filament:assets');
});

describe('toolbar buttons', function (): void {
    it('can get default toolbar buttons using `getDefaultToolbarButtons()`', function (): void {
        $markdownEditor = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('content'),
            ])
            ->getComponents()[0];

        $defaultButtons = $markdownEditor->getDefaultToolbarButtons();

        expect($defaultButtons)
            ->toBeArray()
            ->toHaveCount(5)
            ->and($defaultButtons[0])->toEqual(['bold', 'italic', 'strike', 'link'])
            ->and($defaultButtons[1])->toEqual(['heading'])
            ->and($defaultButtons[2])->toEqual(['blockquote', 'codeBlock', 'bulletList', 'orderedList'])
            ->and($defaultButtons[3])->toEqual(['table', 'attachFiles'])
            ->and($defaultButtons[4])->toEqual(['undo', 'redo']);
    });

    it('can replace toolbar buttons using `toolbarButtons()`', function (): void {
        $markdownEditor = MarkdownEditor::make('content')
            ->toolbarButtons([
                ['bold', 'italic'],
                ['undo', 'redo'],
            ]);

        $buttons = $markdownEditor->getToolbarButtons();

        expect($buttons)
            ->toBeArray()
            ->toHaveCount(2)
            ->and($buttons[0])->toEqual(['bold', 'italic'])
            ->and($buttons[1])->toEqual(['undo', 'redo']);
    });

    it('can disable specific toolbar buttons using `disableToolbarButtons()`', function (): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('content'),
            ]);

        $markdownEditor = $schema->getComponents()[0];
        $markdownEditor->disableToolbarButtons(['bold', 'italic', 'attachFiles']);

        $buttons = $markdownEditor->getToolbarButtons();

        $flatButtons = array_merge(...$buttons);

        expect($flatButtons)
            ->not->toContain('bold')
            ->not->toContain('italic')
            ->not->toContain('attachFiles')
            ->toContain('strike')
            ->toContain('link')
            ->toContain('undo');
    });

    it('can enable additional toolbar buttons using `enableToolbarButtons()`', function (): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('content'),
            ]);

        $markdownEditor = $schema->getComponents()[0];
        $markdownEditor->enableToolbarButtons(['underline', 'subscript']);

        $buttons = $markdownEditor->getToolbarButtons();

        $flatButtons = array_merge(...$buttons);

        expect($flatButtons)
            ->toContain('bold')
            ->toContain('italic')
            ->toContain('underline')
            ->toContain('subscript');
    });

    it('can disable all toolbar buttons using `disableAllToolbarButtons()`', function (): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('content'),
            ]);

        $markdownEditor = $schema->getComponents()[0];
        $markdownEditor->disableAllToolbarButtons();

        $buttons = $markdownEditor->getToolbarButtons();

        expect($buttons)->toBeArray()->toBeEmpty();
    });

    it('can conditionally disable all toolbar buttons using `disableAllToolbarButtons()`', function (): void {
        $markdownEditor = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('content')
                    ->disableAllToolbarButtons(false),
            ])
            ->getComponents()[0];

        $buttons = $markdownEditor->getToolbarButtons();

        expect($buttons)->toBeArray()->not->toBeEmpty();
    });

    it('can check if a toolbar button exists using `hasToolbarButton()`', function (): void {
        $markdownEditor = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('content'),
            ])
            ->getComponents()[0];

        expect($markdownEditor->hasToolbarButton('bold'))->toBeTrue()
            ->and($markdownEditor->hasToolbarButton('italic'))->toBeTrue()
            ->and($markdownEditor->hasToolbarButton('attachFiles'))->toBeTrue()
            ->and($markdownEditor->hasToolbarButton('nonexistent'))->toBeFalse();
    });

    it('can check if any toolbar button in an array exists using `hasToolbarButton()`', function (): void {
        $markdownEditor = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('content'),
            ])
            ->getComponents()[0];

        expect($markdownEditor->hasToolbarButton(['bold', 'italic']))->toBeTrue()
            ->and($markdownEditor->hasToolbarButton(['nonexistent1', 'nonexistent2']))->toBeFalse()
            ->and($markdownEditor->hasToolbarButton(['bold', 'nonexistent']))->toBeTrue();
    });

    it('can check if custom toolbar buttons are set using `hasCustomToolbarButtons()`', function (): void {
        $markdownEditor = MarkdownEditor::make('content');

        expect($markdownEditor->hasCustomToolbarButtons())->toBeFalse();

        $markdownEditor->toolbarButtons([['bold', 'italic']]);

        expect($markdownEditor->hasCustomToolbarButtons())->toBeTrue();
    });

    test('toolbar buttons are properly grouped by `getToolbarButtons()`', function (): void {
        $markdownEditor = MarkdownEditor::make('content')
            ->toolbarButtons([
                ['bold', 'italic'],
                'strike',
                'link',
            ]);

        $buttons = $markdownEditor->getToolbarButtons();

        expect($buttons)
            ->toBeArray()
            ->toHaveCount(2)
            ->and($buttons[0])->toEqual(['bold', 'italic'])
            ->and($buttons[1])->toEqual(['strike', 'link']);
    });

    test('blank button groups are filtered out by `getToolbarButtons()`', function (): void {
        $markdownEditor = MarkdownEditor::make('content')
            ->toolbarButtons([
                ['bold', 'italic'],
                [],
                ['undo', 'redo'],
            ]);

        $buttons = $markdownEditor->getToolbarButtons();

        expect($buttons)
            ->toBeArray()
            ->toHaveCount(2)
            ->and($buttons[0])->toEqual(['bold', 'italic'])
            ->and($buttons[1])->toEqual(['undo', 'redo']);
    });

    it('cannot use `disableToolbarButtons()` when using a `Closure`', function (): void {
        $markdownEditor = MarkdownEditor::make('content')
            ->toolbarButtons(fn (): array => [['bold', 'italic']]);

        expect(fn () => $markdownEditor->disableToolbarButtons(['bold']))
            ->toThrow(LogicException::class, 'You cannot use the `disableToolbarButtons()` method when the toolbar buttons are dynamically returned from a function.');
    });

    it('cannot use `enableToolbarButtons()` when using a `Closure`', function (): void {
        $markdownEditor = MarkdownEditor::make('content')
            ->toolbarButtons(fn (): array => [['bold', 'italic']]);

        expect(fn () => $markdownEditor->enableToolbarButtons(['strike']))
            ->toThrow(LogicException::class, 'You cannot use the `enableToolbarButtons()` method when the toolbar buttons are dynamically returned from a function.');
    });

    it('can set toolbar buttons with a `Closure` using `toolbarButtons()`', function (): void {
        $markdownEditor = MarkdownEditor::make('content')
            ->toolbarButtons(fn (): array => [
                ['bold', 'italic'],
            ]);

        $buttons = $markdownEditor->getToolbarButtons();

        expect($buttons)
            ->toBeArray()
            ->toHaveCount(1)
            ->and($buttons[0])->toEqual(['bold', 'italic']);
    });
});

describe('file attachments', function (): void {
    it('resolves raw disk paths and honors custom resolver refusals', function (): void {
        $storage = Storage::fake('public');
        $path = 'attachments/harmless.txt';
        $storage->put($path, 'Disk attachment');
        $editor = MarkdownEditor::make('content')->fileAttachmentsDisk('public');

        expect($editor->getFileAttachmentUrl($path))->toBe($storage->url($path))
            ->and($editor->getFileAttachmentUrl('missing.txt'))->toBeNull();

        $editor->getFileAttachmentUrlUsing(static fn (): ?string => null);

        expect($editor->getFileAttachmentUrl($path))->toBeNull();

        $editor->getFileAttachmentUrlUsing(null);

        expect($editor->getFileAttachmentUrl($path))->toBe($storage->url($path));
    });

    test('`hasFileAttachments()` returns `true` by default', function (): void {
        $markdownEditor = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('content'),
            ])
            ->getComponents()[0];

        expect($markdownEditor->hasFileAttachments())->toBeTrue()
            ->and($markdownEditor->hasToolbarButton('attachFiles'))->toBeTrue();
    });

    test('`hasFileAttachments()` returns `false` when `attachFiles` button is removed using `disableToolbarButtons()`', function (): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('content'),
            ]);

        $markdownEditor = $schema->getComponents()[0];
        $markdownEditor->disableToolbarButtons(['attachFiles']);

        expect($markdownEditor->hasFileAttachments())->toBeFalse()
            ->and($markdownEditor->hasToolbarButton('attachFiles'))->toBeFalse();
    });

    test('`hasFileAttachments()` returns `true` when `attachFiles` is in custom toolbar buttons', function (): void {
        $markdownEditor = MarkdownEditor::make('content')
            ->toolbarButtons([
                ['bold', 'italic'],
                ['attachFiles'],
            ]);

        expect($markdownEditor->hasFileAttachments())->toBeTrue()
            ->and($markdownEditor->hasToolbarButton('attachFiles'))->toBeTrue();
    });

    test('`hasFileAttachments()` returns `false` with custom toolbar buttons without `attachFiles`', function (): void {
        $markdownEditor = MarkdownEditor::make('content')
            ->toolbarButtons([
                ['bold', 'italic'],
                ['undo', 'redo'],
            ]);

        expect($markdownEditor->hasFileAttachments())->toBeFalse()
            ->and($markdownEditor->hasToolbarButton('attachFiles'))->toBeFalse();
    });

    test('`fileAttachments()` method takes precedence over `disableToolbarButtons()`', function (): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('content'),
            ]);

        $markdownEditor = $schema->getComponents()[0];
        $markdownEditor->disableToolbarButtons(['bold']);
        $markdownEditor->fileAttachments(false);

        expect($markdownEditor->hasFileAttachments())->toBeFalse()
            ->and($markdownEditor->hasToolbarButton('attachFiles'))->toBeFalse();

        $buttons = $markdownEditor->getToolbarButtons();
        $flatButtons = array_merge(...$buttons);

        expect($flatButtons)->not->toContain('attachFiles');
    });

    test('`fileAttachments(false)` works when called before `disableToolbarButtons()`', function (): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('content'),
            ]);

        $markdownEditor = $schema->getComponents()[0];
        $markdownEditor->fileAttachments(false);
        $markdownEditor->disableToolbarButtons(['bold']);

        expect($markdownEditor->hasFileAttachments())->toBeFalse()
            ->and($markdownEditor->hasToolbarButton('attachFiles'))->toBeFalse();

        $buttons = $markdownEditor->getToolbarButtons();
        $flatButtons = array_merge(...$buttons);

        expect($flatButtons)->not->toContain('attachFiles');
    });

    test('`disableToolbarButtons()` with `attachFiles` also makes `hasFileAttachments()` return false', function (): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('content'),
            ]);

        $markdownEditor = $schema->getComponents()[0];
        $markdownEditor->disableToolbarButtons(['attachFiles']);

        expect($markdownEditor->hasFileAttachments())->toBeFalse()
            ->and($markdownEditor->hasToolbarButton('attachFiles'))->toBeFalse();
    });

    test('`fileAttachments(true)` does not force `attachFiles` button to appear when using `disableToolbarButtons()`', function (): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('content'),
            ]);

        $markdownEditor = $schema->getComponents()[0];
        $markdownEditor->disableToolbarButtons(['attachFiles']);
        $markdownEditor->fileAttachments(true);

        expect($markdownEditor->hasFileAttachments())->toBeTrue()
            ->and($markdownEditor->hasToolbarButton('attachFiles'))->toBeFalse();
    });
});

describe('file attachment disk', function (): void {
    it('returns `public` for `getFileAttachmentsDiskName()` when config default is `local`', function (): void {
        Config::set('filament.default_filesystem_disk', 'local');

        $editor = MarkdownEditor::make('content');

        expect($editor->getFileAttachmentsDiskName())->toBe('public');
    });

    it('returns config default for `getFileAttachmentsDiskName()` when not `local`', function (): void {
        Config::set('filament.default_filesystem_disk', 's3');

        $editor = MarkdownEditor::make('content');

        expect($editor->getFileAttachmentsDiskName())->toBe('s3');
    });

    it('prioritizes explicit disk over config default', function (): void {
        Config::set('filament.default_filesystem_disk', 'local');

        $editor = MarkdownEditor::make('content')
            ->fileAttachmentsDisk('custom-disk');

        expect($editor->getFileAttachmentsDiskName())->toBe('custom-disk');
    });
});

describe('file attachment visibility', function (): void {
    it('always returns `public` for `getFileAttachmentsVisibility()`', function (): void {
        $editor = MarkdownEditor::make('content');

        expect($editor->getFileAttachmentsVisibility())->toBe('public');
    });

    it('throws `LogicException` when calling `fileAttachmentsVisibility()`', function (): void {
        $editor = MarkdownEditor::make('content');

        $editor->fileAttachmentsVisibility('private');
    })->throws(LogicException::class);
});

describe('height constraints', function (): void {
    it('defaults `getMinHeight()` to `10rem`', function (): void {
        $editor = MarkdownEditor::make('content');

        expect($editor->getMinHeight())->toBe('10rem');
    });

    it('can set `minHeight()`', function (): void {
        $editor = MarkdownEditor::make('content')
            ->minHeight('20rem');

        expect($editor->getMinHeight())->toBe('20rem');
    });

    it('can set `minHeight()` with a `Closure`', function (): void {
        $editor = MarkdownEditor::make('content')
            ->minHeight(static fn (): string => '15rem');

        expect($editor->getMinHeight())->toBe('15rem');
    });

    it('can clear `minHeight()` and `maxHeight()` with `null`', function (): void {
        $editor = MarkdownEditor::make('content')
            ->minHeight('20rem')
            ->maxHeight('40rem')
            ->minHeight(null)
            ->maxHeight(null);

        expect($editor->getMinHeight())->toBeNull()
            ->and($editor->getMaxHeight())->toBeNull();
    });

    it('returns `null` for `getMaxHeight()` by default', function (): void {
        $editor = MarkdownEditor::make('content');

        expect($editor->getMaxHeight())->toBeNull();
    });

    it('can set `maxHeight()`', function (): void {
        $editor = MarkdownEditor::make('content')
            ->maxHeight('40rem');

        expect($editor->getMaxHeight())->toBe('40rem');
    });

    it('can set `maxHeight()` with a `Closure`', function (): void {
        $editor = MarkdownEditor::make('content')
            ->maxHeight(static fn (): string => '50rem');

        expect($editor->getMaxHeight())->toBe('50rem');
    });
});

describe('length constraints', function (): void {
    it('returns `null` for `getMaxLength()` by default', function (): void {
        $editor = MarkdownEditor::make('content');

        expect($editor->getMaxLength())->toBeNull();
    });

    it('can set `maxLength()`', function (): void {
        $editor = MarkdownEditor::make('content')
            ->maxLength(1000);

        expect($editor->getMaxLength())->toBe(1000);
    });

    it('generates `max` rule from `maxLength()`', function (): void {
        $editor = MarkdownEditor::make('content')
            ->maxLength(1000);

        $rules = $editor->getLengthValidationRules();

        expect($rules)->toContain('max:1000');
    });

    it('can set `maxLength()` with a `Closure`', function (): void {
        $editor = MarkdownEditor::make('content')
            ->maxLength(static fn (): int => 500);

        expect($editor->getMaxLength())->toBe(500);
    });

    it('returns `null` for `getMinLength()` by default', function (): void {
        $editor = MarkdownEditor::make('content');

        expect($editor->getMinLength())->toBeNull();
    });

    it('can set `minLength()`', function (): void {
        $editor = MarkdownEditor::make('content')
            ->minLength(10);

        expect($editor->getMinLength())->toBe(10);
    });

    it('generates `min` rule from `minLength()`', function (): void {
        $editor = MarkdownEditor::make('content')
            ->minLength(10);

        $rules = $editor->getLengthValidationRules();

        expect($rules)->toContain('min:10');
    });

    it('can set `minLength()` with a `Closure`', function (): void {
        $editor = MarkdownEditor::make('content')
            ->minLength(static fn (): int => 5);

        expect($editor->getMinLength())->toBe(5);
    });

    it('can set `length()` which sets both min and max', function (): void {
        $editor = MarkdownEditor::make('content')
            ->length(100);

        expect($editor->getLength())->toBe(100);
        expect($editor->getMinLength())->toBe(100);
        expect($editor->getMaxLength())->toBe(100);
    });

    it('generates `size` rule from `length()`', function (): void {
        $editor = MarkdownEditor::make('content')
            ->length(50);

        $rules = $editor->getLengthValidationRules();

        expect($rules)->toContain('size:50');
    });
});

describe('placeholder', function (): void {
    it('returns `null` for `getPlaceholder()` by default', function (): void {
        $editor = MarkdownEditor::make('content');

        expect($editor->getPlaceholder())->toBeNull();
    });

    it('can set `placeholder()`', function (): void {
        $editor = MarkdownEditor::make('content')
            ->placeholder('Write your content...');

        expect($editor->getPlaceholder())->toBe('Write your content...');
    });

    it('can set `placeholder()` with a `Closure`', function (): void {
        $editor = MarkdownEditor::make('content')
            ->placeholder(static fn (): string => 'Dynamic placeholder');

        expect($editor->getPlaceholder())->toBe('Dynamic placeholder');
    });
});

describe('validation', function (): void {
    it('validates numeric state without changing its type', function (mixed $state): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([MarkdownEditor::make('value')->default($state)])
            ->fill();

        expect($schema->validate()['data']['value'])->toBe($state)
            ->and($schema->getState()['value'])->toBe($state);
    })->with([
        [123456],
        [1234.5],
        ['012345'],
    ]);

    it('validates integer-backed enum state without changing the saved type', function (string $source): void {
        $field = MarkdownEditor::make('value');

        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                ($source === 'repeater')
                    ? Repeater::make('items')->schema([$field])->default([['value' => IntegerBackedEnum::Two]])
                    : $field->default(($source === 'default') ? IntegerBackedEnum::Two : null),
            ])
            ->fill(($source === 'fill') ? ['value' => IntegerBackedEnum::Two] : null);

        $validatedState = $schema->validate()['data'];
        $state = $schema->getState();

        if ($source === 'repeater') {
            $validatedState = Arr::first($validatedState['items']);
            $state = Arr::first($state['items']);
        }

        expect($validatedState['value'])->toBe(2)
            ->and($state['value'])->toBe(IntegerBackedEnum::Two);
    })->with(['default', 'fill', 'repeater']);

    it('preserves integer-backed enum state passed to `mutateStateForValidationUsing()`', function (): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('value')
                    ->mutateStateForValidationUsing(static fn (IntegerBackedEnum $state): string => (string) ($state->value + 1)),
            ])
            ->fill(['value' => IntegerBackedEnum::Two]);

        expect($schema->validate()['data']['value'])->toBe('3')
            ->and($schema->getState()['value'])->toBe(IntegerBackedEnum::Two);
    });

    it('rejects non-textual state through schema validation', function (mixed $state): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([MarkdownEditor::make('value')->default($state)])
            ->fill();

        expect(fn (): array => $schema->getState())->toThrow(ValidationException::class);
    })->with([
        'array' => [['unexpected']],
        'true' => [true],
        'false' => [false],
    ]);

    it('rejects array state by default', function (): void {
        $field = MarkdownEditor::make('value')->container(Schema::make(Livewire::make()));
        $validator = Validator::make(['value' => ['unexpected']], ['value' => $field->getValidationRules()]);

        expect($validator->fails())->toBeTrue()
            ->and($validator->errors()->first('value'))->toBe('The value field must be a string.');
    });

    it('accepts string and nullable state by default', function (): void {
        $field = MarkdownEditor::make('value')->container(Schema::make(Livewire::make()));

        foreach (['012345', '', null] as $state) {
            expect(Validator::make(['value' => $state], ['value' => $field->getValidationRules()])->passes())->toBeTrue();
        }
    });

    test('fields can be required', function (): void {
        $errors = [];

        try {
            Schema::make(Livewire::make())
                ->statePath('data')
                ->components([
                    $field = (new MarkdownEditor('content'))
                        ->required(),
                ])
                ->fill([
                    'content' => '',
                ])
                ->validate();
        } catch (ValidationException $validationException) {
            $errors = $validationException->validator->errors()->get($field->getStatePath());
        }

        expect($errors)
            ->toContain('The content field is required.');
    });
});

describe('rendering', function (): void {
    it('applies `minHeight()` and `maxHeight()` to disabled content', function (): void {
        $html = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('content')
                    ->disabled()
                    ->minHeight('8rem')
                    ->maxHeight('12rem'),
            ])
            ->getComponents()[0]
            ->toHtml();

        expect($html)->toContain('--min-height: 8rem')
            ->and($html)->toContain('--max-height: 12rem')
            ->and($html)->toContain('tabindex="0"');
    });

    it('escapes `minHeight()` and `maxHeight()` in disabled content styles', function (): void {
        $minHeight = '8rem" data-audit-injected="<min>&value';
        $maxHeight = '12rem" data-audit-injected="<max>&value';
        $html = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('content')
                    ->disabled()
                    ->minHeight($minHeight)
                    ->maxHeight($maxHeight),
            ])
            ->getComponents()[0]
            ->toHtml();
        $document = new DOMDocument;
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        $xpath = new DOMXPath($document);

        expect($xpath->query('//*[@data-audit-injected]')->length)->toBe(0)
            ->and($xpath->query('//*[@style]')->item(0)->getAttribute('style'))
            ->toBe("--min-height: {$minHeight}; --max-height: {$maxHeight};");
    });

    it('injects the implicit `$state` into CommonMark configuration for disabled content', function (): void {
        $html = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('content')
                    ->disabled()
                    ->commonMarkOptions(static fn (string $state): array => [
                        'html_input' => $state === '<strong>Allowed</strong>' ? 'allow' : 'strip',
                    ]),
            ])
            ->fill(['content' => '<strong>Allowed</strong>'])
            ->getComponents()[0]
            ->toHtml();

        expect($html)->toContain('<strong>Allowed</strong>');
    });

    it('bounds block nesting when rendering disabled Markdown content', function (int $depth, ?array $options, int $expectedDepth): void {
        $html = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('content')
                    ->disabled()
                    ->commonMarkOptions($options),
            ])
            ->fill(['content' => str_repeat('> ', $depth) . '**Preserved content**'])
            ->getComponents()[0]
            ->toHtml();

        expect(substr_count($html, '<blockquote>'))->toBe($expectedDepth)
            ->and(substr_count($html, '&gt;'))->toBe($depth - $expectedDepth)
            ->and($html)->toContain('<strong>Preserved content</strong>');
    })->with([
        'below the default' => [99, null, 99],
        'at the default' => [100, null, 100],
        'above the default' => [120, null, 100],
        'unrelated options' => [120, ['html_input' => 'strip'], 100],
        'lower override' => [120, ['max_nesting_level' => 3], 3],
        'higher override' => [120, ['max_nesting_level' => 150], 120],
    ]);

    it('does not constrain disabled content after clearing `minHeight()` and `maxHeight()`', function (): void {
        $html = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                MarkdownEditor::make('content')
                    ->disabled()
                    ->minHeight(null)
                    ->maxHeight(null),
            ])
            ->getComponents()[0]
            ->toHtml();

        expect($html)->not->toContain('--min-height')
            ->and($html)->not->toContain('--max-height')
            ->and($html)->not->toContain('tabindex="0"');
    });

    it('can render', function (): void {
        livewire(RenderMarkdownEditor::class)
            ->assertSuccessful();
    });

    it('can render with custom `toolbarButtons()`', function (): void {
        livewire(RenderMarkdownEditorWithToolbarButtons::class)
            ->assertSuccessful();
    });

    it('can render with `toolbarButtons()` set via `Closure`', function (): void {
        livewire(RenderMarkdownEditorWithClosureToolbarButtons::class)
            ->assertSuccessful();
    });

    it('can render with `disableToolbarButtons()`', function (): void {
        livewire(RenderMarkdownEditorWithDisabledToolbarButtons::class)
            ->assertSuccessful();
    });

    it('can render with `enableToolbarButtons()`', function (): void {
        livewire(RenderMarkdownEditorWithEnabledToolbarButtons::class)
            ->assertSuccessful();
    });

    it('can render with `disableAllToolbarButtons()`', function (): void {
        livewire(RenderMarkdownEditorWithNoToolbarButtons::class)
            ->assertSuccessful();
    });

    it('can render with `disableAllToolbarButtons(false)`', function (): void {
        livewire(RenderMarkdownEditorWithAllToolbarButtons::class)
            ->assertSuccessful();
    });

    it('can render with `maxHeight()`', function (): void {
        livewire(RenderMarkdownEditorWithMaxHeight::class)
            ->assertSuccessful();
    });

    it('can render with `maxHeight()` set via `Closure`', function (): void {
        livewire(RenderMarkdownEditorWithClosureMaxHeight::class)
            ->assertSuccessful();
    });

    it('can render with `minHeight()`', function (): void {
        livewire(RenderMarkdownEditorWithMinHeight::class)
            ->assertSuccessful();
    });

    it('can render with `minHeight()` set via `Closure`', function (): void {
        livewire(RenderMarkdownEditorWithClosureMinHeight::class)
            ->assertSuccessful();
    });

    it('can render with `minHeight(null)`', function (): void {
        livewire(RenderMarkdownEditorWithNullMinHeight::class)
            ->assertSuccessful();
    });

    it('can render with `placeholder()`', function (): void {
        livewire(RenderMarkdownEditorWithPlaceholder::class)
            ->assertSuccessful();
    });

    it('can render with `placeholder()` set via `Closure`', function (): void {
        livewire(RenderMarkdownEditorWithClosurePlaceholder::class)
            ->assertSuccessful();
    });

    it('can render with `fileAttachments(false)`', function (): void {
        livewire(RenderMarkdownEditorWithNoFileAttachments::class)
            ->assertSuccessful();
    });
});

describe('browser interactions', function (): void {
    it('can render `MarkdownEditor` in the browser', function (): void {
        $this->actingAs(User::factory()->create());

        visit('/markdown-editor-browser-test')
            ->assertAttribute(
                '[data-testid="null-min-height-with-max-height-markdown-editor"] .CodeMirror-scroll',
                'tabindex',
                '0',
            )
            ->assertNoSmoke()
            ->assertNoAccessibilityIssues();

        visit('/markdown-editor-browser-test')
            ->inDarkMode()
            ->assertNoSmoke()
            ->assertNoAccessibilityIssues();
    });

    it('opens content with many image markers on one line without blocking the page', function (): void {
        $this->actingAs(User::factory()->create());

        $image = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

        // Only an image on its own line is previewed. Each marker on the last line used to test the whole
        // line against a backtracking pattern.
        $post = Post::factory()->create([
            'content' => "![]({$image}#preview)\n\nText ![Inline]({$image}#inline)\n\nPlease review.\n\n" . str_repeat('![][]', 1000) . str_repeat('](', 10000),
        ]);

        $startedAt = microtime(true);

        visit(PostResource::getUrl('edit', ['record' => $post]))
            ->assertSee('Please review.')
            ->assertPresent('.CodeMirror [data-img-src$="#preview"]')
            ->assertNotPresent('.CodeMirror [data-img-src$="#inline"]')
            ->assertNoSmoke();

        // The assertions wait for the page, so without linear matching they pass once it stops blocking, after minutes.
        expect(microtime(true) - $startedAt)->toBeLessThan(15);
    });
});

class RenderMarkdownEditor extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([MarkdownEditor::make('content')])->statePath('data');
    }
}

class RenderMarkdownEditorWithToolbarButtons extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            MarkdownEditor::make('content')
                ->toolbarButtons([['bold', 'italic'], ['undo', 'redo']]),
        ])->statePath('data');
    }
}

class RenderMarkdownEditorWithClosureToolbarButtons extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            MarkdownEditor::make('content')
                ->toolbarButtons(static fn (): array => [['bold', 'italic']]),
        ])->statePath('data');
    }
}

class RenderMarkdownEditorWithDisabledToolbarButtons extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            MarkdownEditor::make('content')
                ->disableToolbarButtons(['bold', 'italic', 'attachFiles']),
        ])->statePath('data');
    }
}

class RenderMarkdownEditorWithEnabledToolbarButtons extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            MarkdownEditor::make('content')
                ->enableToolbarButtons(['underline', 'subscript']),
        ])->statePath('data');
    }
}

class RenderMarkdownEditorWithNoToolbarButtons extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            MarkdownEditor::make('content')
                ->disableAllToolbarButtons(),
        ])->statePath('data');
    }
}

class RenderMarkdownEditorWithAllToolbarButtons extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            MarkdownEditor::make('content')
                ->disableAllToolbarButtons(false),
        ])->statePath('data');
    }
}

class RenderMarkdownEditorWithMaxHeight extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([MarkdownEditor::make('content')->maxHeight('40rem')])->statePath('data');
    }
}

class RenderMarkdownEditorWithClosureMaxHeight extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            MarkdownEditor::make('content')->maxHeight(static fn (): string => '50rem'),
        ])->statePath('data');
    }
}

class RenderMarkdownEditorWithMinHeight extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([MarkdownEditor::make('content')->minHeight('20rem')])->statePath('data');
    }
}

class RenderMarkdownEditorWithClosureMinHeight extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            MarkdownEditor::make('content')->minHeight(static fn (): string => '15rem'),
        ])->statePath('data');
    }
}

class RenderMarkdownEditorWithNullMinHeight extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([MarkdownEditor::make('content')->minHeight(null)])->statePath('data');
    }
}

class RenderMarkdownEditorWithPlaceholder extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            MarkdownEditor::make('content')->placeholder('Write your content...'),
        ])->statePath('data');
    }
}

class RenderMarkdownEditorWithClosurePlaceholder extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([
            MarkdownEditor::make('content')->placeholder(static fn (): string => 'Dynamic placeholder'),
        ])->statePath('data');
    }
}

class RenderMarkdownEditorWithNoFileAttachments extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([MarkdownEditor::make('content')->fileAttachments(false)])->statePath('data');
    }
}
