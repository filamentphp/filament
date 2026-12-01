<?php

namespace Filament\Tests\Forms\Components;

use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Schema;
use Filament\Tests\Fixtures\Enums\IntegerBackedEnum;
use Filament\Tests\Fixtures\Livewire\Livewire;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

use function Filament\Tests\livewire;

uses(TestCase::class);

beforeEach(function (): void {
    Artisan::call('filament:assets');
});

it('can `trim()` whitespace from `Textarea`', function (mixed $input, mixed $expected): void {
    livewire(TestComponentWithTextareaTrim::class)
        ->fillForm(['description' => $input])
        ->call('save')
        ->assertSet('data.description', $expected);
})->with([
    ["  multiline\ntext content  ", "multiline\ntext content"],
    ['test content', 'test content'],
    [null, null],
    ['', ''],
    [123, 123],
    ["\t test content \n", 'test content'],
    ['　test content　', 'test content'],
    [" \t　test content　\n ", 'test content'],
    ['   ', ''],
    ["\t\n　", ''],
]);

it('trims `Textarea` input without re-trimming dehydration callback output', function (): void {
    $schema = Schema::make(Livewire::make())
        ->statePath('data')
        ->components([
            $textarea = Textarea::make('content')
                ->trim()
                ->stripCharacters('#')
                ->dehydrateStateUsing(static fn (string $state): string => "  {$state}  "),
        ])
        ->fill(['content' => "#　first\nsecond　#"]);

    expect($textarea->getState())->toBe("first\nsecond")
        ->and($textarea->getGetCallback()('content'))->toBe("first\nsecond")
        ->and($schema->getRawState()['content'])->toBe("　first\nsecond　")
        ->and($schema->getState()['content'])->toBe("  first\nsecond  ");
});

describe('autosizing', function (): void {
    it('can set `autosize()`', function (): void {
        $textarea = Textarea::make('content');

        expect($textarea->shouldAutosize())->toBeFalse();

        $textarea->autosize();

        expect($textarea->shouldAutosize())->toBeTrue();
    });

    it('can set `autosize()` with a `Closure`', function (): void {
        $textarea = Textarea::make('content')
            ->autosize(static fn (): bool => true);

        expect($textarea->shouldAutosize())->toBeTrue();
    });

    it('can undo `autosize()` with `false`', function (): void {
        $textarea = Textarea::make('content')
            ->autosize()
            ->autosize(false);

        expect($textarea->shouldAutosize())->toBeFalse();
    });
});

describe('columns', function (): void {
    it('can set `cols()`', function (): void {
        $textarea = Textarea::make('content');

        expect($textarea->getCols())->toBeNull();

        $textarea->cols(40);

        expect($textarea->getCols())->toBe(40);
    });

    it('can set `cols()` with a `Closure`', function (): void {
        $textarea = Textarea::make('content')
            ->cols(static fn (): int => 60);

        expect($textarea->getCols())->toBe(60);
    });

    it('can clear `cols()` with `null`', function (): void {
        $textarea = Textarea::make('content')
            ->cols(40)
            ->cols(null);

        expect($textarea->getCols())->toBeNull();
    });
});

describe('rows', function (): void {
    it('can set `rows()`', function (): void {
        $textarea = Textarea::make('content');

        expect($textarea->getRows())->toBeNull();

        $textarea->rows(10);

        expect($textarea->getRows())->toBe(10);
    });

    it('can set `rows()` with a `Closure`', function (): void {
        $textarea = Textarea::make('content')
            ->rows(static fn (): int => 15);

        expect($textarea->getRows())->toBe(15);
    });

    it('can clear `rows()` with `null`', function (): void {
        $textarea = Textarea::make('content')
            ->rows(10)
            ->rows(null);

        expect($textarea->getRows())->toBeNull();
    });
});

describe('autocomplete', function (): void {
    it('returns `null` for `getAutocomplete()` by default', function (): void {
        $textarea = Textarea::make('content');

        expect($textarea->getAutocomplete())->toBeNull();
    });

    it('returns `on` for `getAutocomplete()` when set to `true`', function (): void {
        $textarea = Textarea::make('content')->autocomplete(true);

        expect($textarea->getAutocomplete())->toBe('on');
    });

    it('returns `off` for `getAutocomplete()` when set to `false`', function (): void {
        $textarea = Textarea::make('content')->autocomplete(false);

        expect($textarea->getAutocomplete())->toBe('off');
    });

    it('returns custom string for `getAutocomplete()` when set to string', function (): void {
        $textarea = Textarea::make('content')->autocomplete('name');

        expect($textarea->getAutocomplete())->toBe('name');
    });

    it('can set `autocomplete()` with a `Closure`', function (): void {
        $textarea = Textarea::make('content')
            ->autocomplete(static fn (): string => 'email');

        expect($textarea->getAutocomplete())->toBe('email');
    });
});

describe('grammarly', function (): void {
    it('defaults `isGrammarlyDisabled()` to `false`', function (): void {
        $textarea = Textarea::make('content');

        expect($textarea->isGrammarlyDisabled())->toBeFalse();
    });

    it('can set `disableGrammarly()`', function (): void {
        $textarea = Textarea::make('content')->disableGrammarly();

        expect($textarea->isGrammarlyDisabled())->toBeTrue();
    });

    it('can set `disableGrammarly()` with a `Closure`', function (): void {
        $textarea = Textarea::make('content')
            ->disableGrammarly(static fn (): bool => true);

        expect($textarea->isGrammarlyDisabled())->toBeTrue();
    });
});

describe('read only', function (): void {
    it('defaults `isReadOnly()` to `false`', function (): void {
        $textarea = Textarea::make('content');

        expect($textarea->isReadOnly())->toBeFalse();
    });

    it('can set `readOnly()`', function (): void {
        $textarea = Textarea::make('content')->readOnly();

        expect($textarea->isReadOnly())->toBeTrue();
    });
});

describe('placeholder', function (): void {
    it('returns `null` for `getPlaceholder()` by default', function (): void {
        $textarea = Textarea::make('content');

        expect($textarea->getPlaceholder())->toBeNull();
    });

    it('can set `placeholder()`', function (): void {
        $textarea = Textarea::make('content')
            ->placeholder('Enter your text...');

        expect($textarea->getPlaceholder())->toBe('Enter your text...');
    });

    it('can set `placeholder()` with a `Closure`', function (): void {
        $textarea = Textarea::make('content')
            ->placeholder(static fn (): string => 'Dynamic');

        expect($textarea->getPlaceholder())->toBe('Dynamic');
    });
});

describe('validation', function (): void {
    it('validates numeric state as text without changing the saved type', function (mixed $state, string $expected, bool $isTrimmed): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([Textarea::make('value')->trim($isTrimmed)->default($state)])
            ->fill();

        expect($schema->validate()['data']['value'])->toBe($expected)
            ->and($schema->getState()['value'])->toBe($state);
    })->with([
        [123456, '123456'],
        [1234.5, '1234.5'],
        ['012345', '012345'],
    ])->with([true, false]);

    it('validates integer-backed enum state as text without changing the saved type', function (string $source): void {
        $field = Textarea::make('value');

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
                Textarea::make('value')
                    ->mutateStateForValidationUsing(static fn (IntegerBackedEnum $state): string => (string) ($state->value + 1)),
            ])
            ->fill(['value' => IntegerBackedEnum::Two]);

        expect($schema->validate()['data']['value'])->toBe('3')
            ->and($schema->getState()['value'])->toBe(IntegerBackedEnum::Two);
    });

    it('rejects non-textual state through schema validation', function (mixed $state): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([Textarea::make('value')->default($state)])
            ->fill();

        expect(fn (): array => $schema->getState())->toThrow(ValidationException::class);
    })->with([
        'array' => [['unexpected']],
        'true' => [true],
        'false' => [false],
    ]);

    it('rejects array state by default', function (): void {
        $field = Textarea::make('value')->container(Schema::make(Livewire::make()));
        $validator = Validator::make(['value' => ['unexpected']], ['value' => $field->getValidationRules()]);

        expect($validator->fails())->toBeTrue()
            ->and($validator->failed()['value'])->toHaveKey('String');
    });

    it('accepts string and nullable state by default', function (): void {
        $field = Textarea::make('value')->container(Schema::make(Livewire::make()));

        foreach (['012345', '', null] as $state) {
            expect(Validator::make(['value' => $state], ['value' => $field->getValidationRules()])->passes())->toBeTrue();
        }
    });
});

describe('rendering', function (): void {
    it('can render with `autosize()`', function (): void {
        livewire(RenderTextareaWithAutosize::class)->assertSuccessful();
    });

    it('can render with `autosize()` set via `Closure`', function (): void {
        livewire(RenderTextareaWithClosureAutosize::class)->assertSuccessful();
    });

    it('can render with `autosize(false)`', function (): void {
        livewire(RenderTextareaWithAutosizeFalse::class)->assertSuccessful();
    });

    it('can render with `cols()`', function (): void {
        livewire(RenderTextareaWithCols::class)->assertSuccessful();
    });

    it('can render with `cols()` set via `Closure`', function (): void {
        livewire(RenderTextareaWithClosureCols::class)->assertSuccessful();
    });

    it('can render with `cols(null)`', function (): void {
        livewire(RenderTextareaWithNullCols::class)->assertSuccessful();
    });

    it('can render with `rows()`', function (): void {
        livewire(RenderTextareaWithRows::class)->assertSuccessful();
    });

    it('can render with `rows()` set via `Closure`', function (): void {
        livewire(RenderTextareaWithClosureRows::class)->assertSuccessful();
    });

    it('can render with `rows(null)`', function (): void {
        livewire(RenderTextareaWithNullRows::class)->assertSuccessful();
    });

    it('can render with `autocomplete(true)`', function (): void {
        livewire(RenderTextareaWithAutocompleteTrue::class)->assertSuccessful();
    });

    it('can render with `autocomplete(false)`', function (): void {
        livewire(RenderTextareaWithAutocompleteFalse::class)->assertSuccessful();
    });

    it('can render with `autocomplete()` string', function (): void {
        livewire(RenderTextareaWithAutocompleteString::class)->assertSuccessful();
    });

    it('can render with `autocomplete()` set via `Closure`', function (): void {
        livewire(RenderTextareaWithClosureAutocomplete::class)->assertSuccessful();
    });

    it('can render with `disableGrammarly()`', function (): void {
        livewire(RenderTextareaWithDisableGrammarly::class)->assertSuccessful();
    });

    it('can render with `disableGrammarly()` set via `Closure`', function (): void {
        livewire(RenderTextareaWithClosureDisableGrammarly::class)->assertSuccessful();
    });

    it('can render with `readOnly()`', function (): void {
        livewire(RenderTextareaWithReadOnly::class)->assertSuccessful();
    });

    it('can render with `placeholder()`', function (): void {
        livewire(RenderTextareaWithPlaceholder::class)->assertSuccessful();
    });

    it('can render with `placeholder()` set via `Closure`', function (): void {
        livewire(RenderTextareaWithClosurePlaceholder::class)->assertSuccessful();
    });
});

it('can render `Textarea` in the browser', function (): void {
    $this->actingAs(User::factory()->create());

    $page = visit('/textarea-browser-test');

    $page
        ->assertNoSmoke()
        ->assertNoAccessibilityIssues();

    $page->inDarkMode()
        ->assertNoAccessibilityIssues();
});

class RenderTextareaWithAutosize extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Textarea::make('content')->autosize()])->statePath('data');
    }
}

class RenderTextareaWithClosureAutosize extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Textarea::make('content')->autosize(static fn (): bool => true)])->statePath('data');
    }
}

class RenderTextareaWithAutosizeFalse extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Textarea::make('content')->autosize()->autosize(false)])->statePath('data');
    }
}

class RenderTextareaWithCols extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Textarea::make('content')->cols(40)])->statePath('data');
    }
}

class RenderTextareaWithClosureCols extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Textarea::make('content')->cols(static fn (): int => 60)])->statePath('data');
    }
}

class RenderTextareaWithNullCols extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Textarea::make('content')->cols(40)->cols(null)])->statePath('data');
    }
}

class RenderTextareaWithRows extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Textarea::make('content')->rows(10)])->statePath('data');
    }
}

class RenderTextareaWithClosureRows extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Textarea::make('content')->rows(static fn (): int => 15)])->statePath('data');
    }
}

class RenderTextareaWithNullRows extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Textarea::make('content')->rows(10)->rows(null)])->statePath('data');
    }
}

class RenderTextareaWithAutocompleteTrue extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Textarea::make('content')->autocomplete(true)])->statePath('data');
    }
}

class RenderTextareaWithAutocompleteFalse extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Textarea::make('content')->autocomplete(false)])->statePath('data');
    }
}

class RenderTextareaWithAutocompleteString extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Textarea::make('content')->autocomplete('name')])->statePath('data');
    }
}

class RenderTextareaWithClosureAutocomplete extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Textarea::make('content')->autocomplete(static fn (): string => 'email')])->statePath('data');
    }
}

class RenderTextareaWithDisableGrammarly extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Textarea::make('content')->disableGrammarly()])->statePath('data');
    }
}

class RenderTextareaWithClosureDisableGrammarly extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Textarea::make('content')->disableGrammarly(static fn (): bool => true)])->statePath('data');
    }
}

class RenderTextareaWithReadOnly extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Textarea::make('content')->readOnly()])->statePath('data');
    }
}

class RenderTextareaWithPlaceholder extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Textarea::make('content')->placeholder('Enter your text...')])->statePath('data');
    }
}

class RenderTextareaWithClosurePlaceholder extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([Textarea::make('content')->placeholder(static fn (): string => 'Dynamic')])->statePath('data');
    }
}

class TestComponentWithTextareaTrim extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Textarea::make('description')
                    ->trim(),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->data = $this->form->getState();
    }
}
