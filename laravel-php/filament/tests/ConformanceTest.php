<?php

use Filament\Laravel\Context;
use Filament\Laravel\Expression;
use Filament\Laravel\Forms\Form;
use Filament\Laravel\Forms\Repeater;
use Filament\Laravel\Forms\Select;
use Filament\Laravel\Forms\SelectOption;
use Filament\Laravel\Forms\TextInput;
use Filament\Laravel\Method;
use Filament\Laravel\Page;
use Filament\Laravel\Panel;
use Filament\Laravel\Schema\Component;
use Filament\Laravel\Schema\Section;
use Filament\Laravel\Schema\Text;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Opis\JsonSchema\Validator;

// Explicit capability manifest: expand this as the remaining field types land.
dataset('supported conformance cases', [
    'methods/address-too-long',
    'methods/body-must-be-json',
    'methods/body-of-the-wrong-shape',
    'methods/malformed-json',
    'form/submit-handler-errors',
    'form/lifecycle-callbacks',
    'form/protected-state-resolution',
    'expressions/huge-numbers',
    'expressions/text-field-protection',
    'expressions/declared-field-reads',
    'live/partial-renders',
    'state-paths/nested',
    'hooks/no-hook-runs',
    'select/search',
    'select/server-search-limit',
    'repeater/writing-methods',
    'repeater/nested-inner-methods',
    'repeater/nested-outer-methods',
    'repeater/nested-hooks-and-submit',
    'limits/max-items',
    'custom/methods',
    'limits/method-body-size',
    'limits/method-request-size',
]);

it('passes the shared HTTP contract for supported capabilities', function (string $name): void {
    ConformanceFixture::panel()->register();
    $contract = json_decode(file_get_contents(__DIR__ . '/../../../conformance/contract.schema.json'), flags: JSON_THROW_ON_ERROR);
    $validator = new Validator;

    $page = $this->get('/admin/conformance', ['X-Inertia' => 'true'])->assertOk()->getContent();
    $props = json_decode($page, flags: JSON_THROW_ON_ERROR)->props;
    foreach (['Panel' => $props->panel, 'Page' => $props->page] as $type => $value) {
        $schema = clone $contract;
        $schema->{'$ref'} = '#/definitions/' . $type;
        expect($validator->validate($value, $schema)->isValid())->toBeTrue("Invalid {$type} props");
    }

    $case = json_decode(file_get_contents(__DIR__ . '/../../../conformance/cases/' . $name . '.json'), flags: JSON_THROW_ON_ERROR);
    foreach ($case->steps as $step) {
        $request = $step->request;
        $headers = ['Accept' => 'application/json', 'Content-Type' => 'application/json', ...(array) ($request->headers ?? [])];
        $server = [];
        foreach ($headers as $header => $value) {
            $header = strtoupper(str_replace('-', '_', $header));
            $server[in_array($header, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $header : 'HTTP_' . $header] = $value;
        }
        $body = isset($request->json) ? json_encode($request->json, JSON_THROW_ON_ERROR) : ($request->body ?? '');
        $response = $this->call($request->method, $request->path, server: $server, content: $body);
        $response->assertStatus($step->response->status);

        if (isset($step->response->json)) {
            ConformanceFixture::match($step->response->json, json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR));
        }

        if ($response->status() === 200 && str_ends_with($request->path, '/methods')) {
            $schema = clone $contract;
            $schema->{'$ref'} = '#/definitions/MethodResponse';
            expect($validator->validate(json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR), $schema)->isValid())->toBeTrue('Invalid MethodResponse');
        }
    }
})->with('supported conformance cases');

class ConformanceFixture
{
    public static function panel(): Panel
    {
        $nested = static::recordingForm('nested', [
            TextInput::make('country'),
            Section::make('Address')->key('address')->statePath('address')->afterStateUpdated(static fn (Context $context) => $context->set('/summary', 'After ' . $context->get('/address.postcode')))->schema([
                TextInput::make('country'),
                TextInput::make('city')->required()->afterStateUpdated(static fn (Context $context) => $context->set('postcode', implode(' ', [$context->get('city'), $context->get('country'), $context->get('../country'), $context->get('/country')]))),
                TextInput::make('postcode'),
            ]),
            TextInput::make('summary'),
        ]);
        $touch = static fn (string $name): Closure => static fn (Context $context) => $context->set('touched', $name);
        $quiet = static::recordingForm('quiet', [
            TextInput::make('plain'),
            TextInput::make('locked')->disabled()->submittedWhenDisabled()->afterStateUpdated($touch('locked')),
            Section::make('Locked')->disabled()->schema([TextInput::make('inner')->submittedWhenDisabled()->afterStateUpdated($touch('inner'))]),
            TextInput::make('touched'),
        ])->fillUsing(static fn (): array => ['locked' => 'kept', 'inner' => 'kept']);

        $tool = static fn (string $key): Component => (new class extends Component
        {
            public function getType(): string
            {
                return 'tool';
            }
        })->key($key)->methods([
            'peek' => Method::make(static function (Context $context): mixed {
                $value = $context->get('name');
                $context->set('name', 'Dropped');

                return $value;
            }),
            'fill' => Method::write(static fn (Context $context) => $context->set('name', 'Filled')),
        ]);

        $lockResolution = static::recordingForm('lock_resolution', [
            TextInput::make('status')->default('draft')->disabled(static fn (Context $context): bool => $context->getString('status') === 'approved')
                ->afterStateUpdated(static fn (Context $context) => $context->set('status', 'approved')),
            TextInput::make('secret')->default('visible')->hidden(static fn (Context $context): bool => $context->getString('secret') === 'hidden'),
            TextInput::make('first')->default('off')->disabled(static fn (Context $context): bool => $context->getString('second') === 'on'),
            TextInput::make('second')->default('off')->disabled(static fn (Context $context): bool => $context->getString('first') === 'on'),
            TextInput::make('plan')->hidden(),
            TextInput::make('nickname')->disabled(static fn (Context $context): bool => $context->getString('plan') !== 'pro'),
            $tool('approver')->methods(['approve' => Method::write(static fn (Context $context) => $context->set('status', 'approved'))]),
        ])->fillUsing(static fn (): array => ['plan' => 'pro', 'nickname' => 'old']);

        return Panel::make('admin')->pages([Page::make('conformance')->schema([
            static::recordingForm('form', [
                Section::make('Profile')->description('Who you are')->schema([
                    TextInput::make('name')->required()->maxLength(10)->placeholder('Your name'),
                    TextInput::make('email')->email(),
                ]),
                Select::make('country')->required()->options([
                    SelectOption::make('fr', 'France'), SelectOption::make('us', 'United States'), SelectOption::make('de', 'Germany')->disabled(),
                ]),
                Select::make('tags')->multiple()->options(['a' => 'A', 'b' => 'B']),
                Select::make('owner')->searchUsing(static fn (Context $context, string $search): array => ['1' => $search . ' in ' . ($context->get('country') ?? '-')])
                    ->optionLabelUsing(static fn (string $value): string => 'User ' . $value),
                Select::make('reviewers')->multiple()->searchUsing(static fn (): array => [])
                    ->optionLabelUsing(static fn (string $value): string => 'User ' . $value),
                Select::make('secret')->hidden()->searchUsing(static fn (): array => ['1' => 'One'])
                    ->optionLabelUsing(static fn (string $value): string => $value),
                TextInput::make('city')->live()->afterStateUpdated(static fn (Context $context) => $context->set('summary', 'Lives in ' . $context->getString('city'))),
                TextInput::make('summary'),
                Repeater::make('members')->schema([TextInput::make('name')->required()]),
                Section::make('Locked')->key('locked')->disabled()->schema([Repeater::make('archived')->schema([TextInput::make('name')])]),
            ]),
            $nested, $quiet,
            Form::make('rejecting')->schema([TextInput::make('name')])->submitUsing(static fn (): never => throw ValidationException::withMessages(['name' => 'The name is taken.'])),
            Form::make('lifecycle')->fillUsing(static fn (): array => ['name' => '  Harbor  '])->schema([
                TextInput::make('name')->default('unused')->disabled()->submittedWhenDisabled()
                    ->fillUsing(static fn (string $value): string => 'filled:' . strtolower(trim($value)))
                    ->submitUsing(static fn (string $value): string => 'sent:' . $value),
                TextInput::make('fallback')->default('  Default  ')->disabled()->submittedWhenDisabled()
                    ->fillUsing(static fn (string $value): string => 'filled:' . strtolower(trim($value)))
                    ->submitUsing(static fn (string $value): string => 'sent:' . $value),
                TextInput::make('editable')->default('  Editable  ')
                    ->fillUsing(static fn (string $value): string => 'filled:' . strtolower(trim($value)))
                    ->afterStateUpdated(static function (Context $context): void {
                        $context->set('trace', 'old=' . $context->old() . ',value=' . $context->getString('editable'));
                    })
                    ->submitUsing(static fn (string $value): string => 'sent:' . $value),
                TextInput::make('trace')->default('  Trace  ')
                    ->fillUsing(static fn (string $value): string => 'filled:' . strtolower(trim($value)))
                    ->submitUsing(static fn (string $value): string => 'sent:' . $value),
            ])->submitUsing(static fn (array $data): never => throw ValidationException::withMessages($data)),
            Form::make('partial')->schema([
                TextInput::make('country')->live()->rendersOnly(['city']),
                TextInput::make('region')->live()->rendersOnlyItself(),
                TextInput::make('city'),
                TextInput::make('name')->live(),
            ]),
            Form::make('custom')->schema([TextInput::make('name'), $tool('tool'), $tool('locked_tool')->disabled(), $tool('hidden_tool')->hidden()]),
            Form::make('amounts')->schema([
                TextInput::make('amount'),
                Text::make(Expression::when(Expression::state('amount')->isGreaterThan(10000), then: 'over', otherwise: 'not over'))->key('over'),
                Text::make(Expression::when(Expression::state('amount')->isLessThan(-10000), then: 'under', otherwise: 'not under'))->key('under'),
            ]),
            static::recordingForm('teams', [Repeater::make('teams')->schema([
                TextInput::make('name')->required()->helperText(static fn (Context $context): string => 'Team ' . $context->getString('name')),
                Repeater::make('members')->schema([
                    TextInput::make('who')->required()->helperText(static fn (Context $context): string => 'Member ' . $context->getString('who'))
                        ->afterStateUpdated(static fn (Context $context) => $context->set('copy', $context->getString('who') . '@' . $context->getString('../../name'))),
                    TextInput::make('copy'),
                ]),
            ])])->fillUsing(static fn (): array => ['teams' => [
                ['name' => 'A', 'members' => [['who' => 'ada', 'copy' => ''], ['who' => 'bob', 'copy' => '']]],
                ['name' => 'B', 'members' => []],
            ]]),
            Form::make('limits')->maxItems(4)->schema([
                Repeater::make('members')->maxItems(2)->schema([TextInput::make('name')]),
                Repeater::make('notes')->schema([TextInput::make('text')]),
            ]),
        ]), Page::make('lock-resolution')->schema([$lockResolution]),
            Page::make('expression-basics')->schema([static::recordingForm('form', [
                TextInput::make('mode'),
                TextInput::make('secret')->default('server-only')->hidden(),
                TextInput::make('token')->required()->hidden(Expression::state('secret')->isFilled()),
                Section::make('Details')->key('details')->statePath('details')
                    ->visible(Expression::state('mode')->is('on'))
                    ->schema([TextInput::make('email')->email()->required()]),
            ])]),
            Page::make('expression-reads')->schema([Form::make('form')->schema([
                Section::make('Vault')->statePath('vault')->hidden()->schema([TextInput::make('pin')->default('4321')]),
                TextInput::make('email')->email()->required()->hidden(Expression::state('vault')->is(['pin' => '4321'])),
                Text::make(Expression::when(Expression::state('vault')->is(['pin' => '4321']), then: 'exposed', otherwise: 'withheld'))->key('audit'),
                Section::make('Address')->statePath('address')->schema([TextInput::make('city')->default('Paris')]),
                Text::make(Expression::when(Expression::state('address')->isFilled(), then: 'container', otherwise: 'not a field'))->key('container'),
                Text::make(Expression::when(Expression::state('address.city')->is('Paris'), then: 'Paris', otherwise: 'other'))->key('city-report'),
            ])]),
        ]);
    }

    /** @param list<Component> $components */
    protected static function recordingForm(string $key, array $components): Form
    {
        $received = null;

        return Form::make($key)->submitUsing(function (Context $context, array $data) use (&$received): void {
            $received = $data;
        })->schema([
            ...$components,
            Text::make(function () use (&$received): string {
                if ($received === null) {
                    return 'Nothing received';
                }
                $flat = Arr::dot($received);
                ksort($flat);
                $lines = [];
                foreach ($flat as $path => $value) {
                    $lines[] = $path . ': ' . json_encode($value, JSON_THROW_ON_ERROR);
                }

                return implode(', ', $lines);
            })->key('received'),
        ]);
    }

    public static function match(mixed $expected, mixed $actual, string $path = '$'): void
    {
        if ($expected === '$any') {
            return;
        }
        if ($expected instanceof stdClass) {
            expect($actual)->toBeInstanceOf(stdClass::class, $path);
            $keys = array_keys(get_object_vars($expected));
            if (! ($expected->{'$etc'} ?? false)) {
                $actualKeys = array_keys(get_object_vars($actual));
                sort($keys);
                sort($actualKeys);
                expect($actualKeys)->toBe($keys, $path);
            }
            foreach (get_object_vars($expected) as $key => $value) {
                if ($key === '$etc') {
                    continue;
                }
                expect(property_exists($actual, $key))->toBeTrue($path . '.' . $key);
                static::match($value, $actual->{$key}, $path . '.' . $key);
            }
        } elseif (is_array($expected)) {
            expect($actual)->toBeArray()->toHaveCount(count($expected));
            foreach ($expected as $index => $value) {
                static::match($value, $actual[$index], $path . '.' . $index);
            }
        } else {
            expect($actual)->toBe($expected, $path);
        }
    }
}
