<?php

use Filament\Forms\ComponentContainer;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Form;
use Filament\Tests\Forms\Fixtures\Livewire;
use Filament\Tests\TestCase;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

use function Filament\Tests\livewire;

uses(TestCase::class);

test('multiple option fields reject non-array state', function (string $componentClass, mixed $state) {
    $component = $componentClass::make('options')->options(['one' => 'One', 'two' => 'Two']);

    if (! $component instanceof CheckboxList) {
        $component->multiple();
    }

    $form = ComponentContainer::make(Livewire::make()->data(['options' => $state]))
        ->statePath('data')
        ->components([$component]);

    try {
        $form->validate();
    } catch (ValidationException $exception) {
        expect($exception->validator->failed()['data.options'])->toHaveKey('Array');

        return;
    }

    $this->fail('Non-array multiple option state passed validation.');
})->with([Select::class, CheckboxList::class, ToggleButtons::class])
    ->with(['one', '["one"]', 7, true, false]);

test('multiple option fields accept arrays and optional empty state', function (string $componentClass, mixed $state) {
    $component = $componentClass::make('options')->options(['one' => 'One', 'two' => 'Two']);

    if (! $component instanceof CheckboxList) {
        $component->multiple();
    }

    $form = ComponentContainer::make(Livewire::make()->data(['options' => $state]))
        ->statePath('data')
        ->components([$component]);

    expect($form->validate())->toBe(['data' => ['options' => $state]]);
})->with([Select::class, CheckboxList::class, ToggleButtons::class])
    ->with([[['one', 'two']], [[]], [null], ['']]);

test('single option fields still accept scalar state after `multiple()` is disabled', function (string $componentClass) {
    $form = ComponentContainer::make(Livewire::make()->data(['option' => 'one']))
        ->statePath('data')
        ->components([
            $componentClass::make('option')
                ->options(['one' => 'One'])
                ->multiple()
                ->multiple(false),
        ]);

    expect($form->validate())->toBe(['data' => ['option' => 'one']]);
})->with([[Select::class], [ToggleButtons::class]]);

test('fields can be required', function () {
    $rules = [];

    try {
        ComponentContainer::make(Livewire::make())
            ->statePath('data')
            ->components([
                $field = (new Field(Str::random()))
                    ->required(),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $rules = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    expect($rules)
        ->toContain('Required');
});

test('fields use custom validation rules', function () {
    $rules = [];

    try {
        ComponentContainer::make(Livewire::make())
            ->statePath('data')
            ->components([
                $field = (new Field(Str::random()))
                    ->rule('email')
                    ->default(Str::random()),
            ])
            ->fill()
            ->validate();
    } catch (ValidationException $exception) {
        $rules = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    expect($rules)
        ->toContain('Email');
});

test('fields can be conditionally validated', function () {
    $rules = [];

    try {
        ComponentContainer::make(Livewire::make())
            ->statePath('data')
            ->components([
                $field = (new Field(Str::random()))
                    ->required($isRequired = rand(0, 1)),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $rules = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    if ($isRequired) {
        expect($rules)
            ->toContain('Required');
    } else {
        expect($rules)
            ->not->toContain('Required');
    }
});

test('fields can be required if', function () {
    $rules = [];
    $errors = [];

    try {
        ComponentContainer::make(Livewire::make())
            ->statePath('data')
            ->components([
                $field1 = (new Field('one'))
                    ->default('foo'),
                $field2 = (new Field('two'))
                    ->requiredIf('one', 'foo'),
            ])
            ->fill()
            ->validate();
    } catch (ValidationException $exception) {
        $rules = array_keys($exception->validator->failed()[$field2->getStatePath()]);
        $errors = $exception->validator->errors()->get($field2->getStatePath());
    }

    expect($rules)
        ->toContain('RequiredIf');

    expect($errors)
        ->toContain('The two field is required when one is foo.');
});

test('fields can be required unless', function () {
    $rules = [];
    $errors = [];

    try {
        ComponentContainer::make(Livewire::make())
            ->statePath('data')
            ->components([
                $field1 = (new Field('one'))
                    ->default('bar'),
                $field2 = (new Field('two'))
                    ->requiredUnless('one', 'foo'),
            ])
            ->fill()
            ->validate();
    } catch (ValidationException $exception) {
        $rules = array_keys($exception->validator->failed()[$field2->getStatePath()]);
        $errors = $exception->validator->errors()->get($field2->getStatePath());
    }

    expect($rules)
        ->toContain('RequiredUnless');

    expect($errors)
        ->toContain('The two field is required unless one is in foo.');
});

test('the `in()` rule behaves the same as Laravel\'s', function (?string $input, array | Arrayable | string | Closure $allowed) {
    $filamentFails = [];

    $laravelFails = [];

    $fieldName = Str::random();

    $component = Livewire::make()->data([$fieldName => $input]);

    try {
        ComponentContainer::make($component)
            ->statePath('data')
            ->components([
                $field = (new Field($fieldName))
                    ->in($allowed),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $filamentFails = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    try {
        ComponentContainer::make($component)
            ->statePath('data')
            ->components([
                $field = (new Field($fieldName))
                    ->rule(Rule::in($allowed instanceof Closure
                        ? $allowed()
                        : $allowed)),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $laravelFails = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    expect($filamentFails)
        ->toBe($laravelFails);
})->with([
    [
        'input' => 'foo',
        'allowed' => ['bar'],
    ],
    [
        'input' => 'foo',
        'allowed' => collect(['bar']),
    ],
    [
        'input' => 'foo',
        'allowed' => 'bar',
    ],
    fn () => [
        'input' => 'foo',
        'allowed' => fn () => 'bar',
    ],
    [
        'input' => 'foo',
        'allowed' => [],
    ],
    [
        'input' => 'foo',
        'allowed' => collect([]),
    ],
    [
        'input' => 'foo',
        'allowed' => '',
    ],
    fn () => [
        'input' => 'foo',
        'allowed' => fn () => null,
    ],
    [
        'input' => null,
        'allowed' => [],
    ],
    [
        'input' => null,
        'allowed' => collect([]),
    ],
    [
        'input' => null,
        'allowed' => '',
    ],
    fn () => [
        'input' => null,
        'allowed' => fn () => null,
    ],
    [
        'input' => '',
        'allowed' => [],
    ],
    [
        'input' => '',
        'allowed' => collect([]),
    ],
    [
        'input' => '',
        'allowed' => '',
    ],
    fn () => [
        'input' => '',
        'allowed' => fn () => null,
    ],
]);

test('the `in()` rule can be conditionally validated', function () {
    $fails = [];

    $fieldName = Str::random();

    try {
        ComponentContainer::make(Livewire::make()->data([$fieldName => 'foo']))
            ->statePath('data')
            ->components([
                $field = (new Field($fieldName))
                    ->in(['bar'], false),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $fails = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    expect($fails)
        ->toBeEmpty();
});

test('the `notIn()` rule behaves the same as Laravel\'s', function (?string $input, array | Arrayable | string | Closure $allowed) {
    $filamentFails = [];

    $laravelFails = [];

    $fieldName = Str::random();

    $component = Livewire::make()->data([$fieldName => $input]);

    try {
        ComponentContainer::make($component)
            ->statePath('data')
            ->components([
                $field = (new Field($fieldName))
                    ->notIn($allowed),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $filamentFails = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    try {
        ComponentContainer::make($component)
            ->statePath('data')
            ->components([
                $field = (new Field($fieldName))
                    ->rule(Rule::notIn($allowed instanceof Closure
                        ? $allowed()
                        : $allowed)),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $laravelFails = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    expect($filamentFails)
        ->toBe($laravelFails);
})->with([
    [
        'input' => 'foo',
        'allowed' => ['bar'],
    ],
    [
        'input' => 'foo',
        'allowed' => collect(['bar']),
    ],
    [
        'input' => 'foo',
        'allowed' => 'bar',
    ],
    fn () => [
        'input' => 'foo',
        'allowed' => fn () => 'bar',
    ],
    [
        'input' => 'foo',
        'allowed' => [],
    ],
    [
        'input' => 'foo',
        'allowed' => collect([]),
    ],
    [
        'input' => 'foo',
        'allowed' => '',
    ],
    fn () => [
        'input' => 'foo',
        'allowed' => fn () => null,
    ],
    [
        'input' => null,
        'allowed' => [],
    ],
    [
        'input' => null,
        'allowed' => collect([]),
    ],
    [
        'input' => null,
        'allowed' => '',
    ],
    fn () => [
        'input' => null,
        'allowed' => fn () => null,
    ],
    [
        'input' => '',
        'allowed' => [],
    ],
    [
        'input' => '',
        'allowed' => collect([]),
    ],
    [
        'input' => '',
        'allowed' => '',
    ],
    fn () => [
        'input' => '',
        'allowed' => fn () => null,
    ],
]);

test('the `notIn()` rule can be conditionally validated', function () {
    $fails = [];

    $fieldName = Str::random();

    try {
        ComponentContainer::make(Livewire::make()->data([$fieldName => 'foo']))
            ->statePath('data')
            ->components([
                $field = (new Field($fieldName))
                    ->notIn(['bar'], false),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $fails = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    expect($fails)
        ->toBeEmpty();
});

test('the `startsWith()` rule behaves the same as Laravel\'s', function (?string $input, array | Arrayable | string | Closure $allowed) {
    $filamentFails = [];

    $laravelFails = [];

    $fieldName = Str::random();

    $component = Livewire::make()->data([$fieldName => $input]);

    try {
        ComponentContainer::make($component)
            ->statePath('data')
            ->components([
                $field = (new Field($fieldName))
                    ->startsWith($allowed),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $filamentFails = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    $field = (new Field($fieldName));

    $allowed = $field->evaluate($allowed);

    if ($allowed instanceof Arrayable) {
        $allowed = $allowed->toArray();
    }

    if (is_array($allowed)) {
        $allowed = implode(',', $allowed);
    }

    try {
        ComponentContainer::make($component)
            ->statePath('data')
            ->components([
                $field->rule('starts_with:' . $allowed),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $laravelFails = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    expect($filamentFails)
        ->toBe($laravelFails);
})->with([
    [
        'input' => 'foo',
        'allowed' => ['bar'],
    ],
    [
        'input' => 'foo',
        'allowed' => collect(['bar']),
    ],
    [
        'input' => 'foo',
        'allowed' => 'bar',
    ],
    fn () => [
        'input' => 'foo',
        'allowed' => fn () => 'bar',
    ],
    [
        'input' => 'foo',
        'allowed' => [],
    ],
    [
        'input' => 'foo',
        'allowed' => collect([]),
    ],
    [
        'input' => 'foo',
        'allowed' => '',
    ],
    fn () => [
        'input' => 'foo',
        'allowed' => fn () => null,
    ],
    [
        'input' => null,
        'allowed' => [],
    ],
    [
        'input' => null,
        'allowed' => collect([]),
    ],
    [
        'input' => null,
        'allowed' => '',
    ],
    fn () => [
        'input' => null,
        'allowed' => fn () => null,
    ],
    [
        'input' => '',
        'allowed' => [],
    ],
    [
        'input' => '',
        'allowed' => collect([]),
    ],
    [
        'input' => '',
        'allowed' => '',
    ],
    fn () => [
        'input' => '',
        'allowed' => fn () => null,
    ],
]);

test('the `startsWith()` rule can be conditionally validated', function () {
    $fails = [];

    $fieldName = Str::random();

    try {
        ComponentContainer::make(Livewire::make()->data([$fieldName => 'foo']))
            ->statePath('data')
            ->components([
                $field = (new Field($fieldName))
                    ->startsWith(['bar'], false),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $fails = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    expect($fails)
        ->toBeEmpty();
});

test('the `doesntStartWith()` rule behaves the same as Laravel\'s', function (?string $input, array | Arrayable | string | Closure $allowed) {
    $filamentFails = [];

    $laravelFails = [];

    $fieldName = Str::random();

    $component = Livewire::make()->data([$fieldName => $input]);

    try {
        ComponentContainer::make($component)
            ->statePath('data')
            ->components([
                $field = (new Field($fieldName))
                    ->doesntStartWith($allowed),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $filamentFails = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    $field = (new Field($fieldName));

    $allowed = $field->evaluate($allowed);

    if ($allowed instanceof Arrayable) {
        $allowed = $allowed->toArray();
    }

    if (is_array($allowed)) {
        $allowed = implode(',', $allowed);
    }

    try {
        ComponentContainer::make($component)
            ->statePath('data')
            ->components([
                $field->rule('doesnt_start_with:' . $allowed),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $laravelFails = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    expect($filamentFails)
        ->toBe($laravelFails);
})->with([
    [
        'input' => 'foo',
        'allowed' => ['bar'],
    ],
    [
        'input' => 'foo',
        'allowed' => collect(['bar']),
    ],
    [
        'input' => 'foo',
        'allowed' => 'bar',
    ],
    fn () => [
        'input' => 'foo',
        'allowed' => fn () => 'bar',
    ],
    [
        'input' => 'foo',
        'allowed' => [],
    ],
    [
        'input' => 'foo',
        'allowed' => collect([]),
    ],
    [
        'input' => 'foo',
        'allowed' => '',
    ],
    fn () => [
        'input' => 'foo',
        'allowed' => fn () => null,
    ],
    [
        'input' => null,
        'allowed' => [],
    ],
    [
        'input' => null,
        'allowed' => collect([]),
    ],
    [
        'input' => null,
        'allowed' => '',
    ],
    fn () => [
        'input' => null,
        'allowed' => fn () => null,
    ],
    [
        'input' => '',
        'allowed' => [],
    ],
    [
        'input' => '',
        'allowed' => collect([]),
    ],
    [
        'input' => '',
        'allowed' => '',
    ],
    fn () => [
        'input' => '',
        'allowed' => fn () => null,
    ],
]);

test('the `doesntStartWith()` rule can be conditionally validated', function () {
    $fails = [];

    $fieldName = Str::random();

    try {
        ComponentContainer::make(Livewire::make()->data([$fieldName => 'foo']))
            ->statePath('data')
            ->components([
                $field = (new Field($fieldName))
                    ->doesntStartWith(['bar'], false),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $fails = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    expect($fails)
        ->toBeEmpty();
});

test('the `endsWith()` rule behaves the same as Laravel\'s', function (?string $input, array | Arrayable | string | Closure $allowed) {
    $filamentFails = [];

    $laravelFails = [];

    $fieldName = Str::random();

    $component = Livewire::make()->data([$fieldName => $input]);

    try {
        ComponentContainer::make($component)
            ->statePath('data')
            ->components([
                $field = (new Field($fieldName))
                    ->endsWith($allowed),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $filamentFails = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    $field = (new Field($fieldName));

    $allowed = $field->evaluate($allowed);

    if ($allowed instanceof Arrayable) {
        $allowed = $allowed->toArray();
    }

    if (is_array($allowed)) {
        $allowed = implode(',', $allowed);
    }

    try {
        ComponentContainer::make($component)
            ->statePath('data')
            ->components([
                $field->rule('ends_with:' . $allowed),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $laravelFails = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    expect($filamentFails)
        ->toBe($laravelFails);
})->with([
    [
        'input' => 'foo',
        'allowed' => ['bar'],
    ],
    [
        'input' => 'foo',
        'allowed' => collect(['bar']),
    ],
    [
        'input' => 'foo',
        'allowed' => 'bar',
    ],
    fn () => [
        'input' => 'foo',
        'allowed' => fn () => 'bar',
    ],
    [
        'input' => 'foo',
        'allowed' => [],
    ],
    [
        'input' => 'foo',
        'allowed' => collect([]),
    ],
    [
        'input' => 'foo',
        'allowed' => '',
    ],
    fn () => [
        'input' => 'foo',
        'allowed' => fn () => null,
    ],
    [
        'input' => null,
        'allowed' => [],
    ],
    [
        'input' => null,
        'allowed' => collect([]),
    ],
    [
        'input' => null,
        'allowed' => '',
    ],
    fn () => [
        'input' => null,
        'allowed' => fn () => null,
    ],
    [
        'input' => '',
        'allowed' => [],
    ],
    [
        'input' => '',
        'allowed' => collect([]),
    ],
    [
        'input' => '',
        'allowed' => '',
    ],
    fn () => [
        'input' => '',
        'allowed' => fn () => null,
    ],
]);

test('the `endsWith()` rule can be conditionally validated', function () {
    $fails = [];

    $fieldName = Str::random();

    try {
        ComponentContainer::make(Livewire::make()->data([$fieldName => 'foo']))
            ->statePath('data')
            ->components([
                $field = (new Field($fieldName))
                    ->endsWith(['bar'], false),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $fails = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    expect($fails)
        ->toBeEmpty();
});

test('the `doesntEndWith()` rule behaves the same as Laravel\'s', function (?string $input, array | Arrayable | string | Closure $allowed) {
    $filamentFails = [];

    $laravelFails = [];

    $fieldName = Str::random();

    $component = Livewire::make()->data([$fieldName => $input]);

    try {
        ComponentContainer::make($component)
            ->statePath('data')
            ->components([
                $field = (new Field($fieldName))
                    ->doesntEndWith($allowed),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $filamentFails = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    $field = (new Field($fieldName));

    $allowed = $field->evaluate($allowed);

    if ($allowed instanceof Arrayable) {
        $allowed = $allowed->toArray();
    }

    if (is_array($allowed)) {
        $allowed = implode(',', $allowed);
    }

    try {
        ComponentContainer::make($component)
            ->statePath('data')
            ->components([
                $field->rule('doesnt_end_with:' . $allowed),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $laravelFails = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    expect($filamentFails)
        ->toBe($laravelFails);
})->with([
    [
        'input' => 'foo',
        'allowed' => ['bar'],
    ],
    [
        'input' => 'foo',
        'allowed' => collect(['bar']),
    ],
    [
        'input' => 'foo',
        'allowed' => 'bar',
    ],
    fn () => [
        'input' => 'foo',
        'allowed' => fn () => 'bar',
    ],
    [
        'input' => 'foo',
        'allowed' => [],
    ],
    [
        'input' => 'foo',
        'allowed' => collect([]),
    ],
    [
        'input' => 'foo',
        'allowed' => '',
    ],
    fn () => [
        'input' => 'foo',
        'allowed' => fn () => null,
    ],
    [
        'input' => null,
        'allowed' => [],
    ],
    [
        'input' => null,
        'allowed' => collect([]),
    ],
    [
        'input' => null,
        'allowed' => '',
    ],
    fn () => [
        'input' => null,
        'allowed' => fn () => null,
    ],
    [
        'input' => '',
        'allowed' => [],
    ],
    [
        'input' => '',
        'allowed' => collect([]),
    ],
    [
        'input' => '',
        'allowed' => '',
    ],
    fn () => [
        'input' => '',
        'allowed' => fn () => null,
    ],
]);

test('the `doesntEndWith()` rule can be conditionally validated', function () {
    $fails = [];

    $fieldName = Str::random();

    try {
        ComponentContainer::make(Livewire::make()->data([$fieldName => 'foo']))
            ->statePath('data')
            ->components([
                $field = (new Field($fieldName))
                    ->doesntEndWith(['bar'], false),
            ])
            ->validate();
    } catch (ValidationException $exception) {
        $fails = array_keys($exception->validator->failed()[$field->getStatePath()]);
    }

    expect($fails)
        ->toBeEmpty();
});

test('a form cannot be validated from a client-side call', function (string $method) {
    livewire(TestComponentWithValidatedForm::class)
        ->fillForm(['title' => ''])
        ->call($method, ...(($method === 'validateOnly') ? ['data.title'] : []))
        ->assertForbidden();
})->with(['validate', 'validateOnly']);

test('a form cannot be validated from a client-side call alongside another method', function () {
    $livewire = livewire(TestComponentWithValidatedForm::class)
        ->fillForm(['title' => 'Title']);

    $lastState = (new ReflectionProperty($livewire, 'lastState'))->getValue($livewire);

    // Both calls are sent in one request, so that only guarding the first call would fail.
    $this->withHeaders(['X-Livewire' => true])
        ->post(app('livewire')->getUpdateUri(), [
            'components' => [
                [
                    'snapshot' => json_encode($lastState->getSnapshot()),
                    'updates' => [],
                    'calls' => [
                        ['method' => 'submit', 'params' => [], 'path' => ''],
                        ['method' => 'validateOnly', 'params' => ['data.title'], 'path' => ''],
                    ],
                ],
            ],
        ])
        ->assertForbidden();
});

test('a form can still be validated by the component itself', function () {
    livewire(TestComponentWithValidatedForm::class)
        ->fillForm(['title' => ''])
        ->call('submit')
        ->assertHasFormErrors(['title' => ['required']]);

    livewire(TestComponentWithValidatedForm::class)
        ->fillForm(['title' => 'Title'])
        ->call('submit')
        ->assertHasNoFormErrors();
});

class TestComponentWithValidatedForm extends Livewire
{
    public function form(Form $form): Form
    {
        return $form
            ->schema([
                TextInput::make('title')
                    ->required(),
            ])
            ->statePath('data');
    }

    public function submit(): void
    {
        $this->form->validate();
    }

    public function render(): View
    {
        return view('forms.fixtures.form');
    }
}
