<?php

namespace Filament\Tests\Forms\Components;

use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\CodeEditor\Enums\Language;
use Filament\Forms\Components\Repeater;
use Filament\Schemas\Schema;
use Filament\Tests\Fixtures\Enums\IntegerBackedEnum;
use Filament\Tests\Fixtures\Livewire\Livewire;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\ComponentAttributeBag;

use function Filament\Tests\livewire;

uses(TestCase::class);

beforeEach(function (): void {
    Artisan::call('filament:assets');

    Route::get('/code-editor-language.js', static fn () => response(
        file_get_contents(__DIR__ . '/../../../resources/js/code-editor-language.js'),
        headers: ['Content-Type' => 'text/javascript'],
    ));
});

it('can render', function (): void {
    livewire(TestComponentWithCodeEditor::class)
        ->assertSuccessful();
});

it('can set and get state', function (): void {
    livewire(TestComponentWithCodeEditor::class)
        ->fillForm(['code' => '<?php echo "Hello";'])
        ->assertSchemaStateSet(['code' => '<?php echo "Hello";']);
});

it('can render with PHP language', function (): void {
    livewire(TestComponentWithPhpCodeEditor::class)
        ->assertSuccessful();
});

it('can render with JavaScript language', function (): void {
    livewire(TestComponentWithJsCodeEditor::class)
        ->assertSuccessful();
});

describe('language', function (): void {
    it('returns `null` for `getLanguage()` by default', function (): void {
        $editor = CodeEditor::make('code');

        expect($editor->getLanguage())->toBeNull();
    });

    it('can set `language()` with an enum', function (): void {
        $editor = CodeEditor::make('code')
            ->language(Language::Php);

        expect($editor->getLanguage())->toBe(Language::Php);
    });

    it('can set `language()` with a `Closure`', function (): void {
        $editor = CodeEditor::make('code')
            ->language(static fn (): Language => Language::Json);

        expect($editor->getLanguage())->toBe(Language::Json);
    });

    it('can set `language()` to a module URL', function (bool $useClosure): void {
        $url = '/js/code-editor-language.js';
        $editor = CodeEditor::make('code')
            ->language($useClosure ? static fn (): string => $url : $url);

        expect($editor->getLanguage())->toBe($url);

        $editor->language(null);

        expect($editor->getLanguage())->toBeNull();
    })->with([false, true]);

    it('can clear `language()` with `null`', function (): void {
        $editor = CodeEditor::make('code')
            ->language(Language::Css)
            ->language(null);

        expect($editor->getLanguage())->toBeNull();
    });
});

describe('wrapping', function (): void {
    it('defaults `canWrap()` to `false`', function (): void {
        $editor = CodeEditor::make('code');

        expect($editor->canWrap())->toBeFalse();
    });

    it('can set `wrap()`', function (): void {
        $editor = CodeEditor::make('code')->wrap();

        expect($editor->canWrap())->toBeTrue();
    });

    it('can set `wrap()` with a `Closure`', function (): void {
        $editor = CodeEditor::make('code')
            ->wrap(static fn (): bool => true);

        expect($editor->canWrap())->toBeTrue();
    });

    it('falls back to `canWrapByDefault()` when `wrap()` is set to `null`', function (): void {
        $editor = CodeEditor::make('code')
            ->wrap()
            ->wrap(null);

        expect($editor->canWrap())->toBeFalse();
    });
});

describe('extra Alpine attributes', function (): void {
    it('can set `extraAlpineAttributes()`', function (): void {
        $editor = CodeEditor::make('code')
            ->extraAlpineAttributes(['x-data' => '{}']);

        expect($editor->getExtraAlpineAttributes())->toBe(['x-data' => '{}']);
    });

    it('can merge `extraAlpineAttributes()`', function (): void {
        $editor = CodeEditor::make('code')
            ->extraAlpineAttributes(['x-data' => '{}'])
            ->extraAlpineAttributes(['x-init' => 'init()'], merge: true);

        $attributes = $editor->getExtraAlpineAttributes();

        expect($attributes)->toHaveKey('x-data', '{}');
        expect($attributes)->toHaveKey('x-init', 'init()');
    });

    it('replaces `extraAlpineAttributes()` without merge', function (): void {
        $editor = CodeEditor::make('code')
            ->extraAlpineAttributes(['x-data' => '{}'])
            ->extraAlpineAttributes(['x-init' => 'init()']);

        $attributes = $editor->getExtraAlpineAttributes();

        expect($attributes)->not->toHaveKey('x-data');
        expect($attributes)->toHaveKey('x-init', 'init()');
    });

    it('can set `extraAlpineAttributes()` with a `Closure`', function (): void {
        $editor = CodeEditor::make('code')
            ->extraAlpineAttributes(static fn (): array => ['x-ref' => 'editor']);

        expect($editor->getExtraAlpineAttributes())->toBe(['x-ref' => 'editor']);
    });

    it('returns `ComponentAttributeBag` from `getExtraAlpineAttributeBag()`', function (): void {
        $editor = CodeEditor::make('code')
            ->extraAlpineAttributes(['x-data' => '{}']);

        $bag = $editor->getExtraAlpineAttributeBag();

        expect($bag)->toBeInstanceOf(ComponentAttributeBag::class);
        expect($bag->get('x-data'))->toBe('{}');
    });
});

describe('validation', function (): void {
    it('validates numeric state as text without changing the saved type', function (mixed $state, string $expected): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([CodeEditor::make('value')->default($state)])
            ->fill();

        expect($schema->validate()['data']['value'])->toBe($expected)
            ->and($schema->getState()['value'])->toBe($state);
    })->with([
        [123456, '123456'],
        [1234.5, '1234.5'],
        ['012345', '012345'],
    ]);

    it('validates integer-backed enum state as text without changing the saved type', function (string $source): void {
        $field = CodeEditor::make('value');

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

        expect($validatedState['value'])->toBe('2')
            ->and($state['value'])->toBe(IntegerBackedEnum::Two);
    })->with(['default', 'fill', 'repeater']);

    it('preserves integer-backed enum state passed to `mutateStateForValidationUsing()`', function (): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                CodeEditor::make('value')
                    ->mutateStateForValidationUsing(static fn (IntegerBackedEnum $state): string => (string) ($state->value + 1)),
            ])
            ->fill(['value' => IntegerBackedEnum::Two]);

        expect($schema->validate()['data']['value'])->toBe('3')
            ->and($schema->getState()['value'])->toBe(IntegerBackedEnum::Two);
    });

    it('rejects non-textual state through schema validation', function (mixed $state): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([CodeEditor::make('value')->default($state)])
            ->fill();

        expect(fn (): array => $schema->getState())->toThrow(ValidationException::class);
    })->with([
        'array' => [['unexpected']],
        'true' => [true],
        'false' => [false],
    ]);

    it('rejects array state by default', function (): void {
        $field = CodeEditor::make('value')->container(Schema::make(Livewire::make()));
        $validator = Validator::make(['value' => ['unexpected']], ['value' => $field->getValidationRules()]);

        expect($validator->fails())->toBeTrue()
            ->and($validator->failed()['value'])->toHaveKey('String');
    });

    it('accepts string and nullable state by default', function (): void {
        $field = CodeEditor::make('value')->container(Schema::make(Livewire::make()));

        foreach (['012345', '', null] as $state) {
            expect(Validator::make(['value' => $state], ['value' => $field->getValidationRules()])->passes())->toBeTrue();
        }
    });
});

describe('rendering', function (): void {
    it('can render with `language()` set via `Closure`', function (): void {
        livewire(TestComponentWithClosureLanguageCodeEditor::class)
            ->assertSuccessful();
    });

    it('can render with `language()` cleared to `null`', function (): void {
        livewire(TestComponentWithNullLanguageCodeEditor::class)
            ->assertSuccessful();
    });

    it('can render with `wrap()`', function (): void {
        livewire(TestComponentWithWrapCodeEditor::class)
            ->assertSuccessful();
    });

    it('can render with `wrap()` set via `Closure`', function (): void {
        livewire(TestComponentWithClosureWrapCodeEditor::class)
            ->assertSuccessful();
    });

    it('can render with `wrap(null)` fallback', function (): void {
        livewire(TestComponentWithNullWrapCodeEditor::class)
            ->assertSuccessful();
    });

    it('can render with `extraAlpineAttributes()`', function (): void {
        livewire(TestComponentWithExtraAlpineAttributesCodeEditor::class)
            ->assertSuccessful();
    });

    it('can render with merged `extraAlpineAttributes()`', function (): void {
        livewire(TestComponentWithMergedExtraAlpineAttributesCodeEditor::class)
            ->assertSuccessful();
    });

    it('can render with replaced `extraAlpineAttributes()`', function (): void {
        livewire(TestComponentWithReplacedExtraAlpineAttributesCodeEditor::class)
            ->assertSuccessful();
    });

    it('can render with `extraAlpineAttributes()` set via `Closure`', function (): void {
        livewire(TestComponentWithClosureExtraAlpineAttributesCodeEditor::class)
            ->assertSuccessful();
    });
});

it('can render `CodeEditor` in the browser', function (): void {
    $this->actingAs(User::factory()->create());

    $page = visit('/code-editor-browser-test');

    $page
        ->assertNoSmoke()
        ->assertNoAccessibilityIssues();

    $page->inDarkMode()
        ->assertNoAccessibilityIssues();
});

it('can load a custom `language()` module and save edits', function (): void {
    $this->actingAs(User::factory()->create());

    $page = visit('/code-editor-browser-test?customLanguage=1');

    $page
        ->assertAttribute('[role="textbox"]', 'data-custom-language', 'loaded')
        ->type('[role="textbox"]', 'server {')
        ->keys('[role="textbox"]', ['End', 'Tab'])
        ->click('Save')
        ->assertScript('document.querySelector(\'[data-testid="saved-code"]\').textContent', '    server {')
        ->assertNoSmoke()
        ->assertNoAccessibilityIssues();

    $page->inDarkMode()->assertNoAccessibilityIssues();
});

it('preserves disabled behavior with a custom `language()` module', function (): void {
    $this->actingAs(User::factory()->create());

    visit('/code-editor-browser-test?customLanguage=1&disabled=1')
        ->assertAttribute('[role="textbox"]', 'data-custom-language', 'loaded')
        ->assertAttribute('[role="textbox"]', 'contenteditable', 'false')
        ->assertNoSmoke()
        ->assertNoAccessibilityIssues();
});

it('preserves edits when Livewire replaces a reconfigured async control', function (): void {
    $this->actingAs(User::factory()->create());

    visit('/code-editor-browser-test')
        ->assertAttribute('[role="textbox"]', 'contenteditable', 'true')
        ->type('[role="textbox"]', 'Existing code')
        ->click('Toggle disabled')
        ->assertAttribute('[role="textbox"]', 'contenteditable', 'false')
        ->assertSeeIn('[role="textbox"]', 'Existing code')
        ->click('Toggle disabled')
        ->assertAttribute('[role="textbox"]', 'contenteditable', 'true')
        ->keys('[role="textbox"]', 'End')
        ->typeSlowly('[role="textbox"]', ' edited', 0)
        ->click('Save')
        ->assertSeeIn('[data-testid="saved-code"]', 'Existing code edited')
        ->assertNoSmoke();
});

class TestComponentWithCodeEditor extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CodeEditor::make('code'),
            ])
            ->statePath('data');
    }
}

class TestComponentWithPhpCodeEditor extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CodeEditor::make('code')->language(Language::Php),
            ])
            ->statePath('data');
    }
}

class TestComponentWithJsCodeEditor extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CodeEditor::make('code')->language(Language::JavaScript),
            ])
            ->statePath('data');
    }
}

class TestComponentWithClosureLanguageCodeEditor extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CodeEditor::make('code')
                    ->language(static fn (): Language => Language::Json),
            ])
            ->statePath('data');
    }
}

class TestComponentWithNullLanguageCodeEditor extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CodeEditor::make('code')
                    ->language(Language::Css)
                    ->language(null),
            ])
            ->statePath('data');
    }
}

class TestComponentWithWrapCodeEditor extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CodeEditor::make('code')->wrap(),
            ])
            ->statePath('data');
    }
}

class TestComponentWithClosureWrapCodeEditor extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CodeEditor::make('code')
                    ->wrap(static fn (): bool => true),
            ])
            ->statePath('data');
    }
}

class TestComponentWithNullWrapCodeEditor extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CodeEditor::make('code')
                    ->wrap()
                    ->wrap(null),
            ])
            ->statePath('data');
    }
}

class TestComponentWithExtraAlpineAttributesCodeEditor extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CodeEditor::make('code')
                    ->extraAlpineAttributes(['x-data' => '{}']),
            ])
            ->statePath('data');
    }
}

class TestComponentWithMergedExtraAlpineAttributesCodeEditor extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CodeEditor::make('code')
                    ->extraAlpineAttributes(['x-data' => '{}'])
                    ->extraAlpineAttributes(['x-init' => 'init()'], merge: true),
            ])
            ->statePath('data');
    }
}

class TestComponentWithReplacedExtraAlpineAttributesCodeEditor extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CodeEditor::make('code')
                    ->extraAlpineAttributes(['x-data' => '{}'])
                    ->extraAlpineAttributes(['x-init' => 'init()']),
            ])
            ->statePath('data');
    }
}

class TestComponentWithClosureExtraAlpineAttributesCodeEditor extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                CodeEditor::make('code')
                    ->extraAlpineAttributes(static fn (): array => ['x-ref' => 'editor']),
            ])
            ->statePath('data');
    }
}
