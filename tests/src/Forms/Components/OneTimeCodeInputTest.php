<?php

namespace Filament\Tests\Forms\Components;

use Filament\Forms\Components\OneTimeCodeInput;
use Filament\Forms\Components\Repeater;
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

it('can render', function (): void {
    livewire(TestComponentWithOneTimeCodeInput::class)
        ->assertSuccessful();
});

it('can set and get state', function (): void {
    livewire(TestComponentWithOneTimeCodeInput::class)
        ->fillForm(['code' => '123456'])
        ->assertSchemaStateSet(['code' => '123456']);
});

it('rejects array state by default', function (): void {
    $field = OneTimeCodeInput::make('value')->container(Schema::make(Livewire::make()));
    $validator = Validator::make(['value' => ['unexpected']], ['value' => $field->getValidationRules()]);

    expect($validator->fails())->toBeTrue()
        ->and($validator->failed()['value'])->toHaveKey('String');
});

it('accepts string and nullable state by default', function (): void {
    $field = OneTimeCodeInput::make('value')->container(Schema::make(Livewire::make()));

    foreach (['012345', '', null] as $state) {
        expect(Validator::make(['value' => $state], ['value' => $field->getValidationRules()])->passes())->toBeTrue();
    }
});

it('validates numeric input', function (): void {
    livewire(TestComponentWithOneTimeCodeInputValidation::class)
        ->fillForm(['code' => 'abcdef'])
        ->call('save')
        ->assertHasFormErrors(['code']);
});

it('validates digit length', function (): void {
    livewire(TestComponentWithOneTimeCodeInputValidation::class)
        ->fillForm(['code' => '123'])
        ->call('save')
        ->assertHasFormErrors(['code']);
});

it('passes validation with valid code', function (string $code): void {
    livewire(TestComponentWithOneTimeCodeInputValidation::class)
        ->fillForm(['code' => $code])
        ->call('save')
        ->assertHasNoFormErrors();
})->with(['123456', '012345', '000000']);

it('validates numeric state as text without changing the saved type', function (mixed $state, string $expected): void {
    $schema = Schema::make(Livewire::make())
        ->statePath('data')
        ->components([OneTimeCodeInput::make('value')->default($state)])
        ->fill();

    expect($schema->validate()['data']['value'])->toBe($expected)
        ->and($schema->getState()['value'])->toBe($state);
})->with([
    [123456, '123456'],
    [123456.0, '123456'],
    ['012345', '012345'],
]);

it('validates integer-backed enum state as text before digit validation', function (string $source): void {
    $field = OneTimeCodeInput::make('value');

    $schema = Schema::make(Livewire::make())
        ->statePath('data')
        ->components([
            ($source === 'repeater')
                ? Repeater::make('items')->schema([$field])->default([['value' => IntegerBackedEnum::Two]])
                : $field->default(($source === 'default') ? IntegerBackedEnum::Two : null),
        ])
        ->fill(($source === 'fill') ? ['value' => IntegerBackedEnum::Two] : null);

    $rules = [];

    try {
        $schema->validate();
    } catch (ValidationException $exception) {
        $rules = array_keys(Arr::first($exception->validator->failed()));
    }

    expect($rules)->toBe(['Digits']);
})->with(['default', 'fill', 'repeater']);

it('validates integer-backed enum state as text without changing the saved type', function (IntegerBackedEnum $state, string $expected): void {
    $schema = Schema::make(Livewire::make())
        ->statePath('data')
        ->components([OneTimeCodeInput::make('value')->length(1)])
        ->fill(['value' => $state]);

    expect($schema->validate()['data']['value'])->toBe($expected)
        ->and($schema->getState()['value'])->toBe($state);
})->with([
    [IntegerBackedEnum::Zero, '0'],
    [IntegerBackedEnum::Two, '2'],
]);

it('preserves integer-backed enum state passed to `mutateStateForValidationUsing()`', function (): void {
    $schema = Schema::make(Livewire::make())
        ->statePath('data')
        ->components([
            OneTimeCodeInput::make('value')
                ->length(1)
                ->mutateStateForValidationUsing(static fn (IntegerBackedEnum $state): string => (string) ($state->value + 1)),
        ])
        ->fill(['value' => IntegerBackedEnum::Two]);

    expect($schema->validate()['data']['value'])->toBe('3')
        ->and($schema->getState()['value'])->toBe(IntegerBackedEnum::Two);
});

it('retains numeric and digit validation after normalizing state', function (mixed $state): void {
    $schema = Schema::make(Livewire::make())
        ->statePath('data')
        ->components([OneTimeCodeInput::make('value')->default($state)])
        ->fill();

    expect(fn (): array => $schema->getState())->toThrow(ValidationException::class);
})->with([
    'fraction' => [1234.5],
    'fraction hidden by string conversion' => [123456.0000000001],
    'short integer' => [12345],
    'long integer' => [1234567],
    'not numeric' => ['abcdef'],
    'array' => [['123456']],
    'true' => [true],
    'false' => [false],
]);

describe('length', function (): void {
    it('defaults `getLength()` to `6`', function (): void {
        $input = OneTimeCodeInput::make('code');

        expect($input->getLength())->toBe(6);
    });

    it('can set `length()`', function (): void {
        $input = OneTimeCodeInput::make('code')->length(4);

        expect($input->getLength())->toBe(4);
    });

    it('can set `length()` with a `Closure`', function (): void {
        $input = OneTimeCodeInput::make('code')
            ->length(static fn (): int => 8);

        expect($input->getLength())->toBe(8);
    });
});

describe('custom length validation', function (): void {
    it('validates against custom `length()` of `4`', function (): void {
        livewire(TestComponentWithFourDigitCodeInput::class)
            ->fillForm(['code' => '1234'])
            ->call('save')
            ->assertHasNoFormErrors();
    });

    it('fails validation when code does not match custom `length()` of `4`', function (): void {
        livewire(TestComponentWithFourDigitCodeInput::class)
            ->fillForm(['code' => '123456'])
            ->call('save')
            ->assertHasFormErrors(['code']);
    });
});

describe('read only', function (): void {
    it('defaults `isReadOnly()` to `false`', function (): void {
        $input = OneTimeCodeInput::make('code');

        expect($input->isReadOnly())->toBeFalse();
    });

    it('can set `readOnly()`', function (): void {
        $input = OneTimeCodeInput::make('code')->readOnly();

        expect($input->isReadOnly())->toBeTrue();
    });

    it('can set `readOnly()` with a `Closure`', function (): void {
        $input = OneTimeCodeInput::make('code')
            ->readOnly(static fn (): bool => true);

        expect($input->isReadOnly())->toBeTrue();
    });
});

describe('placeholder', function (): void {
    it('returns `null` for `getPlaceholder()` by default', function (): void {
        $input = OneTimeCodeInput::make('code');

        expect($input->getPlaceholder())->toBeNull();
    });

    it('can set `placeholder()`', function (): void {
        $input = OneTimeCodeInput::make('code')
            ->placeholder('0');

        expect($input->getPlaceholder())->toBe('0');
    });

    it('can set `placeholder()` with a `Closure`', function (): void {
        $input = OneTimeCodeInput::make('code')
            ->placeholder(static fn (): string => '•');

        expect($input->getPlaceholder())->toBe('•');
    });
});

describe('submit on completion', function (): void {
    it('defaults `shouldSubmitOnCompletion()` to `false`', function (): void {
        $input = OneTimeCodeInput::make('code');

        expect($input->shouldSubmitOnCompletion())->toBeFalse();
    });

    it('can set `submitOnCompletion()`', function (): void {
        $input = OneTimeCodeInput::make('code')->submitOnCompletion();

        expect($input->shouldSubmitOnCompletion())->toBeTrue();
    });

    it('can set `submitOnCompletion()` with a `Closure`', function (): void {
        $input = OneTimeCodeInput::make('code')
            ->submitOnCompletion(static fn (): bool => true);

        expect($input->shouldSubmitOnCompletion())->toBeTrue();
    });

    it('can render with `submitOnCompletion()`', function (): void {
        livewire(RenderOneTimeCodeInputWithSubmitOnCompletion::class)
            ->assertSuccessful()
            ->assertSeeHtml('shouldSubmitOnCompletion: true');
    });

    it('does not enable submitting on completion when rendered by default', function (): void {
        livewire(TestComponentWithOneTimeCodeInput::class)
            ->assertSeeHtml('shouldSubmitOnCompletion: false');
    });
});

describe('rendering', function (): void {
    it('can render with `length()` set via `Closure`', function (): void {
        livewire(RenderOneTimeCodeInputWithClosureLength::class)
            ->assertSuccessful();
    });

    it('can render with `readOnly()`', function (): void {
        livewire(RenderOneTimeCodeInputWithReadOnly::class)
            ->assertSuccessful();
    });

    it('can render with `readOnly()` set via `Closure`', function (): void {
        livewire(RenderOneTimeCodeInputWithClosureReadOnly::class)
            ->assertSuccessful();
    });

    it('can render with `placeholder()`', function (): void {
        livewire(RenderOneTimeCodeInputWithPlaceholder::class)
            ->assertSuccessful();
    });

    it('can render with `placeholder()` set via `Closure`', function (): void {
        livewire(RenderOneTimeCodeInputWithClosurePlaceholder::class)
            ->assertSuccessful();
    });
});

it('handles code entry in left-to-right and right-to-left layouts and commits the code to the Livewire state', function (bool $isRightToLeft): void {
    $this->actingAs(User::factory()->create());

    $page = visit('/one-time-code-input-browser-test?rtl=' . (int) $isRightToLeft);

    $page
        ->type('[role="group"] input[type="text"]:nth-child(1)', '1234567')
        ->assertValue('[role="group"] input[type="text"]:nth-child(1)', '1')
        ->assertValue('[role="group"] input[type="text"]:nth-child(2)', '2')
        ->assertValue('[role="group"] input[type="text"]:nth-child(5)', '5')
        ->fill('[role="group"] input[type="text"]:nth-child(1)', 'a6b5c4d3e2f1')
        ->assertValue('[role="group"] input[type="text"]:nth-child(1)', '6')
        ->assertValue('[role="group"] input[type="text"]:nth-child(2)', '5')
        ->assertValue('[role="group"] input[type="text"]:nth-child(3)', '4')
        ->assertValue('[role="group"] input[type="text"]:nth-child(4)', '3')
        ->assertValue('[role="group"] input[type="text"]:nth-child(5)', '2')
        ->assertValue('[role="group"] input[type="text"]:nth-child(6)', '1')
        ->fill('[role="group"] input[type="text"]:nth-child(1)', '123456')
        ->assertValue('[role="group"] input[type="text"]:nth-child(1)', '1')
        ->assertValue('[role="group"] input[type="text"]:nth-child(2)', '2')
        ->assertValue('[role="group"] input[type="text"]:nth-child(3)', '3')
        ->assertValue('[role="group"] input[type="text"]:nth-child(4)', '4')
        ->assertValue('[role="group"] input[type="text"]:nth-child(5)', '5')
        ->assertValue('[role="group"] input[type="text"]:nth-child(6)', '6')
        ->assertSeeIn('[data-testid="submission-attempt-count"]', '0')
        ->press('Save')
        ->assertSeeIn('[data-testid="submitted-code"]', '123456')
        ->assertSeeIn('[data-testid="submission-attempt-count"]', '1');

    $page
        ->assertScript('document.querySelector(\'[role="group"] input[type="text"]:nth-child(1)\').getBoundingClientRect().left < document.querySelector(\'[role="group"] input[type="text"]:nth-child(2)\').getBoundingClientRect().left')
        ->assertNoSmoke()
        ->assertNoAccessibilityIssues();

    $page->inDarkMode()->assertNoAccessibilityIssues();
})->with([false, true]);

it('submits completed codes after correcting native validation errors with `submitOnCompletion()`', function (): void {
    $this->actingAs(User::factory()->create());

    $page = visit('/one-time-code-input-submit-on-completion-browser-test');

    $page->fill('[data-testid="required-sibling"]', '')
        ->type('[data-testid="code-input"] input:nth-child(1)', '12345')
        ->assertSeeIn('[data-testid="submission-attempt-count"]', '0')
        ->fill('[data-testid="code-input"] input:nth-child(6)', '6')
        ->assertPresent('[data-testid="required-sibling"]:invalid')
        ->assertSeeIn('[data-testid="submission-attempt-count"]', '0')
        ->assertNoAccessibilityIssues()
        ->fill('[data-testid="required-sibling"]', 'Ada Lovelace')
        ->fill('[data-testid="code-input"] input:nth-child(6)', '6')
        ->assertSeeIn('[data-testid="submitted-code"]', '123456')
        ->assertSeeIn('[data-testid="submission-attempt-count"]', '1')
        ->click('[data-testid="reset-code"]')
        ->assertValue('[data-testid="code-input"] input:nth-child(1)', '')
        ->fill('[data-testid="code-input"] input:nth-child(1)', '654321')
        ->assertSeeIn('[data-testid="submitted-code"]', '654321')
        ->assertSeeIn('[data-testid="submission-attempt-count"]', '2')
        ->assertNoSmoke();

    $page->inDarkMode()
        ->fill('[data-testid="required-sibling"]', '')
        ->fill('[data-testid="code-input"] input:nth-child(1)', '123456')
        ->assertPresent('[data-testid="required-sibling"]:invalid')
        ->assertNoAccessibilityIssues();
});

it('honors `novalidate` when using `submitOnCompletion()`', function (): void {
    $this->actingAs(User::factory()->create());

    $page = visit('/one-time-code-input-submit-on-completion-browser-test?novalidate=1');
    $page->fill('[data-testid="required-sibling"]', '')
        ->fill('[data-testid="code-input"] input:nth-child(1)', '654321')
        ->assertSeeIn('[data-testid="submission-attempt-count"]', '1')
        ->assertPresent('[data-validation-error]')
        ->type('[data-testid="code-input"] input:nth-child(6)', '1')
        ->assertSeeIn('[data-testid="submission-attempt-count"]', '1')
        ->assertNoSmoke()
        ->assertNoAccessibilityIssues();

    $page->inDarkMode()
        ->fill('[data-testid="required-sibling"]', '')
        ->fill('[data-testid="code-input"] input:nth-child(1)', '654321')
        ->assertPresent('[data-validation-error]')
        ->assertNoAccessibilityIssues();
});

class TestComponentWithFourDigitCodeInput extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                OneTimeCodeInput::make('code')->length(4),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }
}

class TestComponentWithOneTimeCodeInput extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                OneTimeCodeInput::make('code'),
            ])
            ->statePath('data');
    }
}

class TestComponentWithOneTimeCodeInputValidation extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                OneTimeCodeInput::make('code'),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->form->getState();
    }
}

class RenderOneTimeCodeInputWithClosureLength extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([OneTimeCodeInput::make('code')->length(static fn (): int => 8)])->statePath('data');
    }
}

class RenderOneTimeCodeInputWithReadOnly extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([OneTimeCodeInput::make('code')->readOnly()])->statePath('data');
    }
}

class RenderOneTimeCodeInputWithClosureReadOnly extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([OneTimeCodeInput::make('code')->readOnly(static fn (): bool => true)])->statePath('data');
    }
}

class RenderOneTimeCodeInputWithPlaceholder extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([OneTimeCodeInput::make('code')->placeholder('0')])->statePath('data');
    }
}

class RenderOneTimeCodeInputWithClosurePlaceholder extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([OneTimeCodeInput::make('code')->placeholder(static fn (): string => '•')])->statePath('data');
    }
}

class RenderOneTimeCodeInputWithSubmitOnCompletion extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([OneTimeCodeInput::make('code')->submitOnCompletion()])->statePath('data');
    }
}
