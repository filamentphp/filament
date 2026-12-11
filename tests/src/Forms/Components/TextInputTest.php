<?php

use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TextInput\Actions\CopyAction;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\RawJs;
use Filament\Tests\Fixtures\Enums\IntegerBackedEnum;
use Filament\Tests\Fixtures\Livewire\Livewire;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

use function Filament\Tests\livewire;

uses(TestCase::class);

beforeEach(function (): void {
    Artisan::call('filament:assets');
});

describe('state type validation', function (): void {
    it('validates textual, numeric, and integer state', function (string $mode, mixed $state, bool $isValid): void {
        $input = TextInput::make('value');

        if ($mode !== 'text') {
            $input->{$mode}();
        }

        $validator = Validator::make(['value' => $state], ['value' => $input->getValidationRules()]);

        expect($validator->passes())->toBe($isValid);

        if (($mode === 'text') && (! $isValid)) {
            expect($validator->errors()->first('value'))->toBe('The value field must be a string.');
        }
    })->with([
        'text accepts strings' => ['text', 'hello', true],
        'text accepts numeric strings' => ['text', '012345', true],
        'text accepts empty strings' => ['text', '', true],
        'text accepts null' => ['text', null, true],
        'text accepts integers' => ['text', 123, true],
        'text accepts floats' => ['text', 123.45, true],
        'text accepts `Stringable` objects' => ['text', Str::of('hello'), true],
        'text rejects arrays' => ['text', ['hello'], false],
        'text rejects booleans' => ['text', false, false],
        'text rejects other objects' => ['text', new stdClass, false],
        'numeric accepts integers' => ['numeric', 123, true],
        'numeric accepts numeric strings' => ['numeric', '123.45', true],
        'numeric rejects text' => ['numeric', 'hello', false],
        'numeric rejects arrays' => ['numeric', [123], false],
        'numeric rejects exponents too large for a float' => ['numeric', '1e999', false],
        'numeric rejects digits too large for a float' => ['numeric', '-' . str_repeat('9', 400), false],
        'numeric accepts large finite numbers' => ['numeric', '1e300', true],
        'integer accepts integers' => ['integer', 123, true],
        'integer accepts integer strings' => ['integer', '123', true],
        'integer rejects decimals' => ['integer', '123.45', false],
        'integer rejects text' => ['integer', 'hello', false],
        'integer rejects arrays' => ['integer', [123], false],
    ]);

    it('validates integer and float state without changing the saved type', function (mixed $state, bool $isTrimmed): void {
        livewire(TestComponentWithTextInputProgrammaticState::class, ['isTrimmed' => $isTrimmed])
            ->set('data.name', $state)
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSetStrict('data.name', $state);
    })->with([
        'integer' => [25000],
        'float' => [25000.5],
        'string' => ['25000'],
        'leading zeroes' => ['0025000'],
    ])->with([true, false]);

    it('saves numeric negative zero as `0`', function (): void {
        $state = Schema::make(Livewire::make()->data(['value' => '-0']))
            ->statePath('data')
            ->components([
                TextInput::make('value')->numeric(),
            ])
            ->getState();

        expect(json_encode($state['value']))->toBe(json_encode(0.0));
    });

    it('validates integer state from `default()` without changing the saved type', function (): void {
        livewire(TestComponentWithTextInputDefaultInteger::class)
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSetStrict('data.name', 25000);
    });

    it('validates numeric state assigned by `$set()` or `formatStateUsing()`', function (string $path, int | float $state): void {
        $field = TextInput::make('amount')->trim(false);

        if ($path === 'formatStateUsing') {
            $field->formatStateUsing(static fn (): int | float => $state);
        }

        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $source = TextInput::make('source')
                    ->afterStateUpdated(static function (Set $set) use ($state): void {
                        $set('amount', $state);
                    }),
                $field,
            ])
            ->fill();

        if ($path === 'set') {
            $source->state('selected');
            $source->callAfterStateUpdated();
        }

        expect($schema->getState()['amount'])->toBe($state);
    })->with(['set', 'formatStateUsing'])->with([25000, 25000.5]);

    it('validates integer-backed enum state without changing the saved type', function (string $source): void {
        $field = TextInput::make('value');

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
                TextInput::make('value')
                    ->mutateStateForValidationUsing(static fn (IntegerBackedEnum $state): string => (string) ($state->value + 1)),
            ])
            ->fill(['value' => IntegerBackedEnum::Two]);

        expect($schema->validate()['data']['value'])->toBe('3')
            ->and($schema->getState()['value'])->toBe(IntegerBackedEnum::Two);
    });

    it('uses the custom `string` validation message for non-textual state', function (): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                Repeater::make('items')->schema([
                    TextInput::make('value')
                        ->label('Full name')
                        ->validationMessages(['string' => 'Bad :attribute']),
                ]),
            ])
            ->fill(['items' => [['value' => ['unexpected']]]]);

        try {
            $schema->getState();
        } catch (ValidationException $validationException) {
            expect(Arr::flatten($validationException->errors()))->toBe(['Bad full name']);

            return;
        }

        $this->fail('The state was not rejected.');
    });

    it('validates integer-backed enum state returned unchanged by `mutateStateForValidationUsing()`', function (): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                TextInput::make('value')
                    ->mutateStateForValidationUsing(static fn (mixed $state): mixed => $state),
            ])
            ->fill(['value' => IntegerBackedEnum::Two]);

        expect($schema->validate()['data']['value'])->toBe(2)
            ->and($schema->getState()['value'])->toBe(IntegerBackedEnum::Two);
    });

    it('rejects number state when `string()` is used', function (mixed $state): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([TextInput::make('value')->string()])
            ->fill(['value' => $state]);

        expect(fn (): array => $schema->getState())->toThrow(ValidationException::class);
    })->with([
        'integer' => [0],
        'float' => [25000.5],
        'integer-backed enum' => [IntegerBackedEnum::Two],
    ]);

    it('still rejects non-textual state after validation mutation', function (mixed $state): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([TextInput::make('value')->trim(false)])
            ->fill(['value' => $state]);

        expect(fn (): array => $schema->getState())->toThrow(ValidationException::class);
    })->with([
        'array' => [['unexpected']],
        'true' => [true],
        'false' => [false],
        'object' => [new stdClass],
    ]);

    it('applies `maxLength()` to the string length of integer state', function (int $state, bool $hasError): void {
        $component = livewire(TestComponentWithTextInputProgrammaticState::class, ['maxLength' => 5])
            ->set('data.name', $state)
            ->call('save');

        $hasError
            ? $component->assertHasFormErrors(['name' => 'max'])
            : $component->assertHasNoFormErrors();
    })->with([
        'within the limit' => [123, false],
        'over the limit' => [123456, true],
    ]);

    it('still validates numeric `TextInput` state as a number', function (): void {
        livewire(TestComponentWithNumericTextInput::class)
            ->set('data.name', 25000)
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSetStrict('data.name', 25000.0);
    });

    it('preserves numeric and integer validation through the schema', function (string $mode, mixed $state, bool $isValid, int | float | null $expected): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([TextInput::make('value')->{$mode}()])
            ->fill(['value' => $state], shouldApplyStateCasts: false);

        if (! $isValid) {
            expect(fn (): array => $schema->getState())->toThrow(ValidationException::class);

            return;
        }

        expect($schema->getState()['value'])->toBe($expected);
    })->with([
        'numeric integer' => ['numeric', 123, true, 123.0],
        'numeric decimal string' => ['numeric', '123.45', true, 123.45],
        'numeric non-number' => ['numeric', 'hello', false, null],
        'integer number' => ['integer', 123, true, 123],
        'integer string' => ['integer', '123', true, 123],
        'integer fraction' => ['integer', '123.45', false, null],
    ]);

    it('preserves large integers when filling an `integer()` field', function (string $value): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([TextInput::make('value')->integer()])
            ->fill(['value' => $value]);

        expect($schema->getRawState()['value'])->toBe('9007199254740993')
            ->and($schema->getState()['value'])->toBe(9007199254740993);
    })->with(['9007199254740993', '9007199254740993.0', '09007199254740993'])
        ->skip(PHP_INT_SIZE < 8, 'Requires 64-bit integers.');

    it('does not silently change invalid numbers when filling an `integer()` field', function (string $value): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([TextInput::make('value')->integer()])
            ->fill(['value' => $value]);

        expect(fn (): array => $schema->getState())->toThrow(ValidationException::class);
    })->with(['1.9', '1e2', '9.007199254740993e15', '9223372036854775808', '-9223372036854775809']);

    it('validates the result of custom validation mutations without changing saved state', function (bool $returnsText): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                TextInput::make('value')
                    ->mutateStateForValidationUsing(static function (mixed $state) use ($returnsText): string | array {
                        expect($state)->toBe(25000.5);

                        return $returnsText ? "{$state}-validated" : [$state];
                    }),
            ])
            ->fill(['value' => 25000.5]);

        if (! $returnsText) {
            expect(fn (): array => $schema->getState())->toThrow(ValidationException::class);

            return;
        }

        expect($schema->validate()['data']['value'])->toBe('25000.5-validated')
            ->and($schema->getState()['value'])->toBe(25000.5);
    })->with([true, false]);

    it('reevaluates dynamic numeric and integer conditions', function (string $mode, bool $usesClosure): void {
        $isNumeric = false;
        $input = TextInput::make('value');

        if ($usesClosure) {
            $input->{$mode}(static function () use (&$isNumeric): bool {
                return $isNumeric;
            });
        }

        foreach ([false, true, false] as $isNumeric) {
            if (! $usesClosure) {
                $input->{$mode}($isNumeric);
            }

            expect(Validator::make(['value' => 123], ['value' => $input->getValidationRules()])->passes())->toBeTrue()
                ->and(Validator::make(['value' => 'hello'], ['value' => $input->getValidationRules()])->passes())->toBe(! $isNumeric)
                ->and(Validator::make(['value' => '123.45'], ['value' => $input->getValidationRules()])->passes())->toBe(($mode === 'numeric') || (! $isNumeric));
        }
    })->with(['numeric', 'integer'])->with([true, false]);

    it('preserves explicit `numeric()` validation when toggling `integer()`', function (bool $usesClosure): void {
        $isInteger = false;
        $input = TextInput::make('value')->numeric();

        if ($usesClosure) {
            $input->integer(static function () use (&$isInteger): bool {
                return $isInteger;
            });
        }

        foreach ([false, true, false] as $isInteger) {
            if (! $usesClosure) {
                $input->integer($isInteger);
            }

            expect(Validator::make(['value' => 123], ['value' => $input->getValidationRules()])->passes())->toBeTrue()
                ->and(Validator::make(['value' => '123.45'], ['value' => $input->getValidationRules()])->passes())->toBe(! $isInteger)
                ->and(Validator::make(['value' => 'hello'], ['value' => $input->getValidationRules()])->passes())->toBeFalse();
        }
    })->with([true, false]);
});

describe('`email()`', function (): void {
    it('can set `email()`', function (): void {
        $input = TextInput::make('email');

        expect($input->isEmail())->toBeFalse();
        expect($input->getType())->toBe('text');

        $input->email();

        expect($input->isEmail())->toBeTrue();
        expect($input->getType())->toBe('email');
    });

    it('can undo `email()` with `false`', function (): void {
        $input = TextInput::make('email')
            ->email()
            ->email(false);

        expect($input->isEmail())->toBeFalse();
        expect($input->getType())->toBe('text');
    });
});

describe('`numeric()`', function (): void {
    it('can set `numeric()`', function (): void {
        $input = TextInput::make('amount');

        expect($input->isNumeric())->toBeFalse();

        $input->numeric();

        expect($input->isNumeric())->toBeTrue();
        expect($input->getType())->toBe('number');
    });

    it('derives `numeric()` input attributes from its boolean condition', function (bool $condition, ?string $expectedInputMode, ?string $expectedStep): void {
        $input = TextInput::make('amount')
            ->numeric($condition);

        expect($input)
            ->getInputMode()->toBe($expectedInputMode)
            ->getStep()->toBe($expectedStep);
    })->with([
        'true' => [true, 'decimal', 'any'],
        'false' => [false, null, null],
    ]);

    it('preserves input attribute configuration order around `numeric()` and `integer()`', function (): void {
        $numericConfiguredBefore = TextInput::make('numericConfiguredBefore')
            ->inputMode('tel')
            ->step(2)
            ->numeric();
        $numericConfiguredAfter = TextInput::make('numericConfiguredAfter')
            ->numeric()
            ->inputMode('tel')
            ->step(2);
        $integerConfiguredBefore = TextInput::make('integerConfiguredBefore')
            ->inputMode('tel')
            ->step(2)
            ->integer();
        $integerConfiguredAfter = TextInput::make('integerConfiguredAfter')
            ->integer()
            ->inputMode('tel')
            ->step(2);

        expect($numericConfiguredBefore)
            ->getInputMode()->toBe('decimal')
            ->getStep()->toBe('any')
            ->and($numericConfiguredAfter)
            ->getInputMode()->toBe('tel')
            ->getStep()->toBe(2)
            ->and($integerConfiguredBefore)
            ->getInputMode()->toBe('numeric')
            ->getStep()->toBe(1)
            ->and($integerConfiguredAfter)
            ->getInputMode()->toBe('tel')
            ->getStep()->toBe(2);
    });

    it('reevaluates dynamic `numeric()` input attribute defaults', function (): void {
        $isNumeric = false;
        $input = TextInput::make('amount')
            ->numeric(static function () use (&$isNumeric): bool {
                return $isNumeric;
            });

        expect($input)
            ->getInputMode()->toBeNull()
            ->getStep()->toBeNull();

        $isNumeric = true;

        expect($input)
            ->getInputMode()->toBe('decimal')
            ->getStep()->toBe('any');
    });

    it('defaults input attributes to `null` and can reset them after `numeric()` and `integer()`', function (): void {
        $defaultInput = TextInput::make('value');
        $numericInput = TextInput::make('amount')
            ->numeric()
            ->inputMode(null)
            ->step(null);
        $integerInput = TextInput::make('quantity')
            ->integer()
            ->inputMode(null)
            ->step(null);

        expect($defaultInput)
            ->getInputMode()->toBeNull()
            ->getStep()->toBeNull()
            ->and($numericInput)
            ->getInputMode()->toBeNull()
            ->getStep()->toBeNull()
            ->and($integerInput)
            ->getInputMode()->toBeNull()
            ->getStep()->toBeNull();
    });

    it('can undo `numeric()` with `false`', function (): void {
        $input = TextInput::make('value')
            ->numeric()
            ->numeric(false);

        expect($input->isNumeric())->toBeFalse();
        expect($input->getType())->toBe('text');
    });
});

describe('`password()`', function (): void {
    it('can set `password()`', function (): void {
        $input = TextInput::make('secret');

        expect($input->isPassword())->toBeFalse();

        $input->password();

        expect($input->isPassword())->toBeTrue();
        expect($input->getType())->toBe('password');
    });
});

describe('`tel()`', function (): void {
    it('can set `tel()`', function (): void {
        $input = TextInput::make('phone');

        expect($input->isTel())->toBeFalse();

        $input->tel();

        expect($input->isTel())->toBeTrue();
        expect($input->getType())->toBe('tel');
    });
});

describe('`url()`', function (): void {
    it('can set `url()`', function (): void {
        $input = TextInput::make('website');

        expect($input->isUrl())->toBeFalse();

        $input->url();

        expect($input->isUrl())->toBeTrue();
        expect($input->getType())->toBe('url');
    });
});

describe('`type()`', function (): void {
    it('defaults `getType()` to `text`', function (): void {
        $input = TextInput::make('name');

        expect($input->getType())->toBe('text');
    });

    it('can set custom `type()`', function (): void {
        $input = TextInput::make('name')
            ->type('search');

        expect($input->getType())->toBe('search');
    });

    it('custom `type()` takes precedence over `email()`', function (): void {
        $input = TextInput::make('email')
            ->email()
            ->type('search');

        expect($input->getType())->toBe('search');
    });

    it('can set `type()` with a `Closure`', function (): void {
        $input = TextInput::make('field')
            ->type(static fn (): string => 'search');

        expect($input->getType())->toBe('search');
    });
});

describe('`mask()`', function (): void {
    it('can set `mask()`', function (): void {
        $input = TextInput::make('phone');

        expect($input->getMask())->toBeNull();

        $input->mask('(999) 999-9999');

        expect($input->getMask())->toBe('(999) 999-9999');
    });

    it('can set `mask()` with `RawJs`', function (): void {
        $input = TextInput::make('phone')
            ->mask(RawJs::make('$money($input)'));

        expect($input->getMask())->toBeInstanceOf(RawJs::class);
    });

    it('can set `mask()` with a `Closure`', function (): void {
        $input = TextInput::make('phone')
            ->mask(static fn (): string => '999-999-9999');

        expect($input->getMask())->toBe('999-999-9999');
    });
});

describe('`maxValue()`', function (): void {
    it('can set `maxValue()`', function (): void {
        $input = TextInput::make('age');

        expect($input->getMaxValue())->toBeNull();

        $input->maxValue(100);

        expect($input->getMaxValue())->toBe(100);
    });

    it('can set `maxValue()` with a `Closure`', function (): void {
        $input = TextInput::make('score')
            ->maxValue(static fn (): int => 999);

        expect($input->getMaxValue())->toBe(999);
    });
});

describe('`minValue()`', function (): void {
    it('can set `minValue()`', function (): void {
        $input = TextInput::make('age');

        expect($input->getMinValue())->toBeNull();

        $input->minValue(0);

        expect($input->getMinValue())->toBe(0);
    });

    it('can set `minValue()` with a `Closure`', function (): void {
        $input = TextInput::make('score')
            ->minValue(static fn (): int => -10);

        expect($input->getMinValue())->toBe(-10);
    });
});

describe('`telRegex()`', function (): void {
    it('can set `telRegex()`', function (): void {
        $input = TextInput::make('phone')
            ->tel();

        expect($input->getTelRegex())->toBe('/^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\s\.\/0-9]*$/');

        $input->telRegex('/^\+?[0-9]{10,15}$/');

        expect($input->getTelRegex())->toBe('/^\+?[0-9]{10,15}$/');
    });

    it('can set `telRegex()` with a `Closure`', function (): void {
        $input = TextInput::make('phone')
            ->tel()
            ->telRegex(static fn (): string => '/^\d{10}$/');

        expect($input->getTelRegex())->toBe('/^\d{10}$/');
    });
});

describe('`copyable()`', function (): void {
    it('can set `copyable()`', function (): void {
        $input = TextInput::make('code');

        expect($input->isCopyable())->toBeFalse();

        $input->copyable();

        expect($input->isCopyable())->toBeTrue();
    });

    it('uses the cloned copy action’s message and duration', function (): void {
        $action = CopyAction::make()->getClone()->copyMessage('Copied code')->copyMessageDuration(3500);

        expect($action->getAlpineClickHandler())->toContain('Copied code', '3500');
    });
});

describe('`integer()`', function (): void {
    it('can set `integer()`', function (): void {
        $input = TextInput::make('quantity')
            ->integer();

        expect($input->isNumeric())->toBeTrue();
        expect($input->getType())->toBe('number');
    });

    it('derives `integer()` input attributes from its boolean condition', function (bool $condition, ?string $expectedInputMode, ?int $expectedStep): void {
        $input = TextInput::make('quantity')
            ->integer($condition);

        expect($input)
            ->getInputMode()->toBe($expectedInputMode)
            ->getStep()->toBe($expectedStep);
    })->with([
        'true' => [true, 'numeric', 1],
        'false' => [false, null, null],
    ]);

    it('reevaluates dynamic `integer()` input attribute defaults', function (): void {
        $isInteger = false;
        $input = TextInput::make('quantity')
            ->integer(static function () use (&$isInteger): bool {
                return $isInteger;
            });

        expect($input)
            ->getInputMode()->toBeNull()
            ->getStep()->toBeNull();

        $isInteger = true;

        expect($input)
            ->getInputMode()->toBe('numeric')
            ->getStep()->toBe(1);
    });
});

describe('`revealable()`', function (): void {
    it('can set `revealable()` on a `password()` input', function (): void {
        $input = TextInput::make('secret')
            ->password()
            ->revealable();

        expect($input->isPasswordRevealable())->toBeTrue();
    });
});

describe('`currentPassword()`', function (): void {
    it('returns fluent `$this` from `currentPassword()`', function (): void {
        $input = TextInput::make('password');

        $result = $input->currentPassword();

        expect($result)->toBe($input);
    });

    it('returns fluent `$this` from `currentPassword()` with guard', function (): void {
        $input = TextInput::make('password');

        $result = $input->currentPassword(guard: 'admin');

        expect($result)->toBe($input);
    });
});

describe('`isPasswordRevealable()` logic', function (): void {
    it('throws `LogicException` when `revealable()` is set without `password()`', function (): void {
        Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $input = TextInput::make('secret')->revealable(),
            ])
            ->fill();

        $input->isPasswordRevealable();
    })->throws(LogicException::class);

    it('returns `false` when `revealable()` is not set', function (): void {
        $input = TextInput::make('secret')->password();

        expect($input->isPasswordRevealable())->toBeFalse();
    });
});

describe('state', function (): void {
    it('uses trimmed logical state for dependent conditions without changing raw input', function (bool $usesRequiredIf): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $input = TextInput::make('name')->trim(),
                $dependent = TextInput::make('dependent'),
            ])
            ->fill(['name' => '  Alice  ', 'dependent' => null]);

        if ($usesRequiredIf) {
            $dependent->requiredIf('name', 'Alice');
        } else {
            $dependent->required(static fn (Get $get): bool => $get('name') === 'Alice');
        }

        expect(fn () => $schema->validate())->toThrow(ValidationException::class);

        expect($input->getState())->toBe('Alice')
            ->and($input->getGetCallback()('name'))->toBe('Alice')
            ->and($schema->getRawState()['name'])->toBe('  Alice  ');

        $dependent->state('present');

        expect($schema->getState())->toBe(['name' => 'Alice', 'dependent' => 'present'])
            ->and($schema->getRawState()['name'])->toBe('  Alice  ');
    })->with([false, true]);

    it('can require an alternative when trimmed recovery input is empty', function (): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                TextInput::make('recovery')->trim(),
                TextInput::make('alternative')->required(static fn (Get $get): bool => blank($get('recovery'))),
            ])
            ->fill(['recovery' => '　', 'alternative' => null]);

        expect(fn () => $schema->validate())->toThrow(ValidationException::class);

        $schema->fill(['recovery' => '　recovery-code　', 'alternative' => null]);

        expect($schema->getState()['recovery'])->toBe('recovery-code');
    });

    it('can `trim()` whitespace from `TextInput`', function (mixed $input, mixed $expected): void {
        livewire(TestComponentWithTextInputTrim::class)
            ->fillForm(['name' => $input])
            ->call('save')
            ->assertSet('data.name', $expected);
    })->with([
        ['  test value  ', 'test value'],
        ['test value', 'test value'],
        [null, null],
        ['', ''],
        [123, 123],
        ["\t test value \n", 'test value'],
        ['　test value　', 'test value'],
        [" \t　test value　\n ", 'test value'],
        ['   ', ''],
        ["\t\n　", ''],
    ]);

    it('trims after stripping and before converting raw numeric input', function (string $mode, string $input, string | array $stripCharacters, int | float | null $expected): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([$field = TextInput::make('amount')->{$mode}()->stripCharacters($stripCharacters)->trim()])
            ->fill(['amount' => $input], shouldApplyStateCasts: false);

        expect($field->getState())->toBe($expected)
            ->and($schema->getRawState()['amount'])->toBe($input)
            ->and($schema->getState()['amount'])->toBe($expected);
    })->with([
        ['numeric', '#　1,234.5　#', ['#', ','], 1234.5],
        ['integer', '#　1234　#', '#', 1234],
        ['numeric', '1122', '12', 12.0],
        ['numeric', '　', '#', null],
    ]);

    it('keeps validation mutations separate without re-trimming custom dehydration output', function (bool $usesDehydrationCallback): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                $field = TextInput::make('value')
                    ->trim()
                    ->stateCast(new class implements StateCast
                    {
                        public function get(mixed $state): mixed
                        {
                            return " [{$state}] ";
                        }

                        public function set(mixed $state): mixed
                        {
                            return $state;
                        }
                    })
                    ->mutateStateForValidationUsing(static fn (string $state): string => "{$state}-validation-only")
                    ->dehydrateStateUsing($usesDehydrationCallback ? static fn (string $state): string => "  <{$state}>  " : null)
                    ->mutateDehydratedStateUsing(static fn (string $state): string => "saved:{$state}"),
            ])
            ->fill(['value' => '  Alice  ']);

        $expectedSubmitted = $usesDehydrationCallback ? 'saved:  < [Alice] >  ' : 'saved: [Alice] ';

        expect($field->getState())->toBe(' [Alice] ')
            ->and($schema->validate()['data']['value'])->toBe('Alice-validation-only')
            ->and($schema->getState()['value'])->toBe($expectedSubmitted)
            ->and($schema->getStateSnapshot()['value'])->toBe($expectedSubmitted)
            ->and($schema->getRawState()['value'])->toBe('  Alice  ');
    })->with([false, true]);

    it('does not re-trim output from an ancestor dehydration callback', function (): void {
        $schema = Schema::make(Livewire::make())
            ->statePath('data')
            ->components([
                Section::make('Group')
                    ->statePath('group')
                    ->schema([$field = TextInput::make('name')->trim()])
                    ->dehydrateStateUsing(static fn (array $state): array => ['name' => "  {$state['name']}  "]),
            ])
            ->fill(['group' => ['name' => '  Alice  ']]);

        expect($schema->getState())->toBe(['group' => ['name' => '  Alice  ']])
            ->and($schema->getStateSnapshot())->toBe(['group' => ['name' => '  Alice  ']])
            ->and($field->getState())->toBe('Alice')
            ->and($schema->getRawState()['group']['name'])->toBe('  Alice  ');
    });

    it('exposes trimmed current and old state to lifecycle hooks without trimming display state', function (): void {
        livewire(TestComponentWithTrimmedStateHooks::class)
            ->assertSet('hydratedState', 'Alice')
            ->assertSet('hydratedRawState', '  Alice  ')
            ->set('data.name', '  Bob  ')
            ->assertSet('updatedState', ['Bob', 'Alice', '  Bob  ', '  Alice  '])
            ->assertSet('data.name', '  Bob  ');
    });

    it('can strip characters before applying `numeric()` state cast', function (mixed $input, mixed $expected): void {
        livewire(TestComponentWithNumericAndStripCharacters::class)
            ->fillForm(['price' => $input])
            ->call('save')
            ->assertSet('data.price', $expected);
    })->with([
        ['1,234.56', 1234.56],
        ['1,234,567.89', 1234567.89],
        ['999.99', 999.99],
        ['1,000', 1000.0],
        [null, null],
    ]);

    it('preserves `numeric()` state after `formatStateUsing()` adds stripped characters', function (): void {
        livewire(TestComponentWithFormattedNumericTextInput::class)
            ->call('save')
            ->assertSet('data.price', 1234.56);
    });

    it('casts state to an integer when using `integer()`', function (): void {
        $component = livewire(TestComponentWithIntegerTextInput::class)
            ->fillForm(['quantity' => '1234'])
            ->call('save');

        expect($component->get('data.quantity'))->toBe(1234);
    });
});

describe('validation', function (): void {
    it('rejects value exceeding `maxValue()` via rule closure', function (): void {
        livewire(TestComponentWithMaxValueTextInput::class)
            ->fillForm(['quantity' => 150])
            ->call('save')
            ->assertHasFormErrors(['quantity']);
    });

    it('accepts value within `maxValue()` via rule closure', function (): void {
        livewire(TestComponentWithMaxValueTextInput::class)
            ->fillForm(['quantity' => 50])
            ->call('save')
            ->assertHasNoFormErrors();
    });

    it('rejects value below `minValue()` via rule closure', function (): void {
        livewire(TestComponentWithMinValueTextInput::class)
            ->fillForm(['quantity' => 0])
            ->call('save')
            ->assertHasFormErrors(['quantity']);
    });

    it('accepts value meeting `minValue()` via rule closure', function (): void {
        livewire(TestComponentWithMinValueTextInput::class)
            ->fillForm(['quantity' => 10])
            ->call('save')
            ->assertHasNoFormErrors();
    });

    it('validates `email()` rejects invalid email', function (): void {
        livewire(TestComponentWithEmailTextInput::class)
            ->fillForm(['email' => 'not-an-email'])
            ->call('save')
            ->assertHasFormErrors(['email']);
    });

    it('validates `email()` accepts valid email', function (): void {
        livewire(TestComponentWithEmailTextInput::class)
            ->fillForm(['email' => 'test@example.com'])
            ->call('save')
            ->assertHasNoFormErrors();
    });

    it('validates `url()` rejects invalid URL', function (): void {
        livewire(TestComponentWithUrlTextInput::class)
            ->fillForm(['website' => 'not-a-url'])
            ->call('save')
            ->assertHasFormErrors(['website']);
    });

    it('validates `url()` accepts valid URL', function (): void {
        livewire(TestComponentWithUrlTextInput::class)
            ->fillForm(['website' => 'https://example.com'])
            ->call('save')
            ->assertHasNoFormErrors();
    });
});

describe('rendering', function (): void {
    it('renders input attribute defaults from changing dynamic `numeric()` and `integer()` conditions', function (): void {
        livewire(RenderTextInputWithDynamicNumericConditions::class)
            ->assertDontSeeHtml('inputmode="decimal"')
            ->assertDontSeeHtml('inputmode="numeric"')
            ->assertDontSeeHtml('step="any"')
            ->assertDontSeeHtml('step="1"')
            ->set('hasNumericInputs', true)
            ->assertSeeHtml('inputmode="decimal"')
            ->assertSeeHtml('inputmode="numeric"')
            ->assertSeeHtml('step="any"')
            ->assertSeeHtml('step="1"')
            ->set('hasNumericInputs', false)
            ->assertDontSeeHtml('inputmode="decimal"')
            ->assertDontSeeHtml('inputmode="numeric"')
            ->assertDontSeeHtml('step="any"')
            ->assertDontSeeHtml('step="1"');
    });

    it('can render with `password()`', function (): void {
        livewire(RenderTextInputWithPassword::class)->assertSuccessful();
    });

    it('can render with `tel()`', function (): void {
        livewire(RenderTextInputWithTel::class)->assertSuccessful();
    });

    it('can render with custom `type()`', function (): void {
        livewire(RenderTextInputWithCustomType::class)->assertSuccessful();
    });

    it('can render with `type()` set via `Closure`', function (): void {
        livewire(RenderTextInputWithClosureType::class)->assertSuccessful();
    });

    it('can render with `mask()`', function (): void {
        livewire(RenderTextInputWithMask::class)->assertSuccessful();
    });

    it('can render with `mask()` set via `Closure`', function (): void {
        livewire(RenderTextInputWithClosureMask::class)->assertSuccessful();
    });

    it('can render with `mask()` using `RawJs`', function (): void {
        livewire(RenderTextInputWithRawJsMask::class)->assertSuccessful();
    });

    it('can render with `maxValue()` set via `Closure`', function (): void {
        livewire(RenderTextInputWithClosureMaxValue::class)->assertSuccessful();
    });

    it('can render with `minValue()` set via `Closure`', function (): void {
        livewire(RenderTextInputWithClosureMinValue::class)->assertSuccessful();
    });

    it('can render with `password()` and `revealable()`', function (): void {
        livewire(RenderTextInputWithRevealable::class)
            ->assertSuccessful()
            ->assertSeeHtml('type="password"');
    });

    it('can render with `integer()`', function (): void {
        livewire(RenderTextInputWithInteger::class)->assertSuccessful();
    });

    it('can render with `email(false)` undone', function (): void {
        livewire(RenderTextInputWithEmailUndone::class)->assertSuccessful();
    });

    it('can render with `numeric(false)` undone', function (): void {
        livewire(RenderTextInputWithNumericUndone::class)->assertSuccessful();
    });

    it('can render with `placeholder()`', function (): void {
        livewire(RenderTextInputWithPlaceholder::class)
            ->assertSuccessful()
            ->assertSeeHtml('Enter name...');
    });
});

describe('browser interactions', function (): void {
    it('can render and type in `TextInput` in the browser', function (): void {
        $this->actingAs(User::factory()->create());

        $page = visit('/text-input-browser-test', [
            'permissions' => ['clipboard-read', 'clipboard-write'],
        ])
            ->type('[data-testid="text-input"] input', '  John Doe  ');

        $page
            ->click('[data-testid="text-input"] .fi-input-wrp-prefix')
            ->assertPresent('[data-testid="text-input"] input:focus')
            ->click('[data-testid="text-input"] .fi-input-wrp-suffix')
            ->assertPresent('[data-testid="text-input"] input:focus');

        $page
            ->type('[data-testid="copyable-input"] input', 'ABC123')
            ->assertSee('Logical name: [John Doe]')
            ->assertValue('[data-testid="text-input"] input', '  John Doe  ')
            ->click('[data-testid="copyable-input"] button')
            ->assertScript('navigator.clipboard.readText()', 'ABC123')
            ->assertNoSmoke()
            ->assertNoAccessibilityIssues();

        visit('/text-input-browser-test')
            ->inDarkMode()
            ->assertNoAccessibilityIssues();
    });

    it('updates dynamic `numeric()` and `integer()` attributes in the browser', function (): void {
        $this->actingAs(User::factory()->create());

        visit('/text-input-browser-test')
            ->assertAttributeMissing('[data-testid="dynamic-numeric-input"]', 'inputmode')
            ->assertAttributeMissing('[data-testid="dynamic-numeric-input"]', 'step')
            ->assertAttributeMissing('[data-testid="dynamic-integer-input"]', 'inputmode')
            ->assertAttributeMissing('[data-testid="dynamic-integer-input"]', 'step')
            ->click('[data-testid="numeric-defaults-toggle"]')
            ->assertAttribute('[data-testid="dynamic-numeric-input"]', 'inputmode', 'decimal')
            ->assertAttribute('[data-testid="dynamic-numeric-input"]', 'step', 'any')
            ->assertAttribute('[data-testid="dynamic-integer-input"]', 'inputmode', 'numeric')
            ->assertAttribute('[data-testid="dynamic-integer-input"]', 'step', '1')
            ->assertNoSmoke()
            ->assertNoAccessibilityIssues()
            ->click('[data-testid="numeric-defaults-toggle"]')
            ->assertAttributeMissing('[data-testid="dynamic-numeric-input"]', 'inputmode')
            ->assertAttributeMissing('[data-testid="dynamic-numeric-input"]', 'step')
            ->assertAttributeMissing('[data-testid="dynamic-integer-input"]', 'inputmode')
            ->assertAttributeMissing('[data-testid="dynamic-integer-input"]', 'step')
            ->assertNoAccessibilityIssues();

        visit('/text-input-browser-test')
            ->inDarkMode()
            ->click('[data-testid="numeric-defaults-toggle"]')
            ->assertAttribute('[data-testid="dynamic-numeric-input"]', 'inputmode', 'decimal')
            ->assertAttribute('[data-testid="dynamic-numeric-input"]', 'step', 'any')
            ->assertAttribute('[data-testid="dynamic-integer-input"]', 'inputmode', 'numeric')
            ->assertAttribute('[data-testid="dynamic-integer-input"]', 'step', '1')
            ->assertNoAccessibilityIssues();
    });

    it('preserves focus and selection when revealing a password in the browser', function (): void {
        $this->actingAs(User::factory()->create());

        $passwordInput = '[data-testid="password-input"]';
        $input = "{$passwordInput} input:not([type=hidden])";
        $showPasswordAction = '[data-testid="show-password"]';
        $hidePasswordAction = '[data-testid="hide-password"]';

        $page = visit('/text-input-browser-test')
            ->assertValue($input, 'secret-value');

        $page
            ->keys($input, ['Home', ...array_fill(0, 6, 'ArrowRight'), ...array_fill(0, 5, 'Shift+ArrowLeft')])
            ->assertScript("[document.querySelector('{$input}').selectionStart, document.querySelector('{$input}').selectionEnd, document.querySelector('{$input}').selectionDirection]", [1, 6, 'backward'])
            ->assertPresent($showPasswordAction . '[aria-label]:not([aria-label=""])')
            ->assertPresent($hidePasswordAction . '[aria-label]:not([aria-label=""])')
            ->assertScript("document.querySelector('{$showPasswordAction}').ariaLabel !== document.querySelector('{$hidePasswordAction}').ariaLabel", true)
            ->keys($input, 'Tab')
            ->assertPresent($showPasswordAction . ':focus-visible')
            ->keys($showPasswordAction, 'Enter')
            ->assertAttribute($input, 'type', 'text')
            ->assertPresent($hidePasswordAction . ':focus-visible')
            ->assertScript("[document.querySelector('{$input}').selectionStart, document.querySelector('{$input}').selectionEnd, document.querySelector('{$input}').selectionDirection]", [1, 6, 'backward'])
            ->keys($hidePasswordAction, 'Space')
            ->assertAttribute($input, 'type', 'password')
            ->assertPresent($showPasswordAction . ':focus-visible')
            ->keys($showPasswordAction, 'Enter')
            ->assertAttribute($input, 'type', 'text')
            ->assertPresent($hidePasswordAction . ':focus')
            ->click($hidePasswordAction)
            ->assertAttribute($input, 'type', 'password')
            ->assertPresent($showPasswordAction . ':focus')
            ->click($showPasswordAction)
            ->assertAttribute($input, 'type', 'text')
            ->assertPresent($hidePasswordAction . ':focus')
            ->assertValue($input, 'secret-value')
            ->assertScript("[document.querySelector('{$input}').selectionStart, document.querySelector('{$input}').selectionEnd, document.querySelector('{$input}').selectionDirection]", [1, 6, 'backward']);

        $page
            ->keys($hidePasswordAction, 'Enter')
            ->assertAttribute($input, 'type', 'password')
            ->assertPresent($showPasswordAction . ':focus')
            ->assertNoSmoke()
            ->assertNoAccessibilityIssues();

        $page
            ->assertDisabled('[data-testid="disabled-password-input"] input')
            ->assertPresent('[data-testid="read-only-password-input"] input[readonly]');

        foreach (['disabled', 'read-only'] as $fieldState) {
            $field = "[data-testid=\"{$fieldState}-password-input\"]";
            $fieldInput = "{$field} input";
            $fieldShowPasswordAction = "[data-testid=\"show-{$fieldState}-password\"]";
            $fieldHidePasswordAction = "[data-testid=\"hide-{$fieldState}-password\"]";

            $page
                ->click($fieldShowPasswordAction)
                ->assertAttribute($fieldInput, 'type', 'text')
                ->assertPresent($fieldHidePasswordAction . ':focus')
                ->click($fieldHidePasswordAction)
                ->assertAttribute($fieldInput, 'type', 'password')
                ->assertPresent($fieldShowPasswordAction . ':focus');
        }

        visit('/text-input-browser-test')
            ->inDarkMode()
            ->assertNoAccessibilityIssues();
    });

    it('preserves focus when revealing a password with responsive actions in the browser', function (int $width): void {
        $this->actingAs(User::factory()->create());

        $passwordInput = '[data-testid="responsive-password-input"] input:not([type=hidden])';
        $showPasswordAction = '[data-testid="show-responsive-password"]:visible';
        $hidePasswordAction = '[data-testid="hide-responsive-password"]:visible';

        $page = visit('/text-input-browser-test')
            ->resize($width, 812);

        $page
            ->keys($passwordInput, ['Home', ...array_fill(0, 6, 'ArrowRight'), ...array_fill(0, 5, 'Shift+ArrowLeft')])
            ->keys($passwordInput, 'Tab')
            ->assertPresent($showPasswordAction . ':focus')
            ->keys($showPasswordAction, 'Enter')
            ->assertAttribute($passwordInput, 'type', 'text')
            ->assertPresent($hidePasswordAction . ':focus-visible')
            ->assertScript("[document.querySelector('{$passwordInput}').selectionStart, document.querySelector('{$passwordInput}').selectionEnd, document.querySelector('{$passwordInput}').selectionDirection]", [1, 6, 'backward'])
            ->keys($hidePasswordAction, 'Space')
            ->assertAttribute($passwordInput, 'type', 'password')
            ->assertPresent($showPasswordAction . ':focus')
            ->assertNoSmoke()
            ->assertNoAccessibilityIssues();

        visit('/text-input-browser-test')
            ->inDarkMode()
            ->resize($width, 812)
            ->click($showPasswordAction)
            ->assertAttribute($passwordInput, 'type', 'text')
            ->assertPresent($hidePasswordAction . ':focus')
            ->assertNoAccessibilityIssues();
    })->with([
        'icon buttons below the `md` breakpoint' => [375],
        'buttons from the `md` breakpoint' => [1024],
    ]);
});

class TestComponentWithNumericAndStripCharacters extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('price')
                    ->numeric()
                    ->stripCharacters(','),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->data = $this->form->getState();
    }
}

class TestComponentWithFormattedNumericTextInput extends Livewire
{
    public $data = [];

    public function mount(): void
    {
        $this->form->fill(['price' => 1234.56]);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('price')
                    ->numeric()
                    ->stripCharacters(',')
                    ->formatStateUsing(static fn (mixed $state): string => number_format((float) $state, 2)),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->data = $this->form->getState();
    }
}

class TestComponentWithIntegerTextInput extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('quantity')
                    ->integer(),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->data = $this->form->getState();
    }
}

class TestComponentWithTextInputTrim extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('name')
                    ->trim(),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->data = $this->form->getState();
    }
}

class TestComponentWithMaxValueTextInput extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('quantity')
                    ->numeric()
                    ->maxValue(100),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->data = $this->form->getState();
    }
}

class TestComponentWithMinValueTextInput extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('quantity')
                    ->numeric()
                    ->minValue(5),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->data = $this->form->getState();
    }
}

class TestComponentWithEmailTextInput extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('email')->email(),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->data = $this->form->getState();
    }
}

class TestComponentWithUrlTextInput extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('website')->url(),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->data = $this->form->getState();
    }
}

class RenderTextInputWithPassword extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TextInput::make('secret')->password()])->statePath('data');
    }
}

class RenderTextInputWithTel extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TextInput::make('phone')->tel()])->statePath('data');
    }
}

class RenderTextInputWithCustomType extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TextInput::make('name')->type('search')])->statePath('data');
    }
}

class RenderTextInputWithClosureType extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TextInput::make('field')->type(static fn (): string => 'search')])->statePath('data');
    }
}

class RenderTextInputWithMask extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TextInput::make('phone')->mask('(999) 999-9999')])->statePath('data');
    }
}

class RenderTextInputWithClosureMask extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TextInput::make('phone')->mask(static fn (): string => '999-999-9999')])->statePath('data');
    }
}

class RenderTextInputWithRawJsMask extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TextInput::make('phone')->mask(RawJs::make('$money($input)'))])->statePath('data');
    }
}

class RenderTextInputWithClosureMaxValue extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TextInput::make('score')->numeric()->maxValue(static fn (): int => 999)])->statePath('data');
    }
}

class RenderTextInputWithClosureMinValue extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TextInput::make('score')->numeric()->minValue(static fn (): int => -10)])->statePath('data');
    }
}

class RenderTextInputWithRevealable extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TextInput::make('secret')->password()->revealable()])->statePath('data');
    }
}

class RenderTextInputWithInteger extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TextInput::make('quantity')->integer()])->statePath('data');
    }
}

class RenderTextInputWithEmailUndone extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TextInput::make('field')->email()->email(false)])->statePath('data');
    }
}

class RenderTextInputWithNumericUndone extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TextInput::make('field')->numeric()->numeric(false)])->statePath('data');
    }
}

class RenderTextInputWithDynamicNumericConditions extends Livewire
{
    public bool $hasNumericInputs = false;

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('amount')
                    ->numeric(fn (): bool => $this->hasNumericInputs),
                TextInput::make('quantity')
                    ->integer(fn (): bool => $this->hasNumericInputs),
            ])
            ->statePath('data');
    }
}

class RenderTextInputWithPlaceholder extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form->schema([TextInput::make('name')->placeholder('Enter name...')])->statePath('data');
    }
}

class TestComponentWithTrimmedStateHooks extends Livewire
{
    public mixed $hydratedState = null;

    public mixed $hydratedRawState = null;

    public array $updatedState = [];

    public function mount(): void
    {
        $this->form->fill(['name' => '  Alice  ']);
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('name')
                    ->trim()
                    ->afterStateHydrated(function ($state, $rawState): void {
                        $this->hydratedState = $state;
                        $this->hydratedRawState = $rawState;
                    })
                    ->afterStateUpdated(function ($state, $old, $rawState, $oldRaw): void {
                        $this->updatedState = [$state, $old, $rawState, $oldRaw];
                    }),
            ])
            ->statePath('data');
    }
}

class TestComponentWithTextInputProgrammaticState extends Livewire
{
    public $data = [];

    public ?int $maxLength = null;

    public bool $isTrimmed = true;

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('name')
                    ->maxLength($this->maxLength)
                    ->trim($this->isTrimmed),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->data = $this->form->getState();
    }
}

class TestComponentWithTextInputDefaultInteger extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('name')
                    ->default(25000),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->data = $this->form->getState();
    }
}

class TestComponentWithNumericTextInput extends Livewire
{
    public $data = [];

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                TextInput::make('name')
                    ->numeric(),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $this->data = $this->form->getState();
    }
}
