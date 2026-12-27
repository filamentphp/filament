<?php

use Filament\Context;
use Filament\Forms\Components\TextInput;
use Filament\Forms\FormState;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Schemas\Components\Component;
use Illuminate\Container\Attributes\Config;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;

it('injects callback objects by type and inputs by name without positional arguments', function (): void {
    $request = Request::create('/settings');
    $context = new Context($request, new FormState(['address' => ['city' => 'York']]), 'address');
    $component = TextInput::make('city');

    $result = $component->evaluate(static fn (string $search, Request $http, Get $read, Context $current, Translator $translator, Component $owner, $old, $state, string $suffix = 'default'): array => [$search, $http->path(), $read('city'), $current, $translator, $owner, $old, $state, $suffix, func_num_args()], $context, ['search' => 'harbor', 'unused' => 'Never appended']);

    expect($result)->toBe(['harbor', 'settings', 'York', $context, app(Translator::class), $component, null, 'York', 'default', 9]);
});

it('resolves `self` and `parent` in callbacks declared by custom components', function (): void {
    $component = new class('city') extends TextInput
    {
        public function configureLabel(): static
        {
            return $this->label(static fn (self $input, parent $field): string => $input === $field ? $input->getName() : 'Different components');
        }
    };

    expect($component->configureLabel()->getLabel(new Context(Request::create('/'))))->toBe('city');
});

it('resolves native Laravel contextual attributes before service types and defaults', function (): void {
    $user = new User;
    $user->id = 7;
    $this->actingAs($user);
    config(['app.workspace' => 'Harbor']);
    $context = new Context(Request::create('/'));

    expect($context->evaluate(static fn (
        #[CurrentUser]
        User $authenticated,
        #[Config('app.workspace')]
        string $workspace = 'Default',
    ): array => [$authenticated, $workspace]))->toBe([$user, 'Harbor']);

    auth()->forgetGuards();

    expect($context->evaluate(static fn (#[CurrentUser] ?User $authenticated = null): ?User => $authenticated))->toBeNull();
});

it('shares scoped state between typed and named callback utilities', function (): void {
    $context = new Context(Request::create('/'), new FormState(['address' => ['city' => 'York'], 'name' => 'Studio']), 'address');

    $result = TextInput::make('city')->evaluate(static function ($get, Set $write, $request, $state, $formState, FormState $root): array {
        $write('city', 'Leeds');
        $write('../name', $get('/name') . ' North');

        return [$request->path(), $state, $get('city'), $formState === $root, $root->all()];
    }, $context);

    expect($result)->toBe(['/', 'York', 'Leeds', true, ['address' => ['city' => 'Leeds'], 'name' => 'Studio North']]);
});

it('preserves callback defaults and explicit nulls and rejects unresolved required inputs', function (): void {
    $context = new Context(Request::create('/'));

    expect($context->evaluate(static fn ($old = 'fallback', string $label = 'Default'): array => [$old, $label]))->toBe([null, 'Default']);
    expect(fn () => $context->evaluate(static fn (string $search): string => $search))
        ->toThrow(BindingResolutionException::class, 'Unable to resolve callback parameter [$search].');
});
