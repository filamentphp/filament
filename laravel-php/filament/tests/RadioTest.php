<?php

use Filament\Context;
use Filament\Contracts\HasDescription;
use Filament\Contracts\HasLabel;
use Filament\Expression;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\SelectOption;
use Filament\Forms\Set;
use Filament\GridDirection;
use Filament\Page;
use Filament\Panel;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;

enum RadioTestStatus: string implements HasDescription, HasLabel
{
    case Draft = 'draft';
    case Published = 'published';

    public function getLabel(): ?string
    {
        return $this === self::Draft ? 'Draft post' : null;
    }

    public function getDescription(): string | Htmlable | null
    {
        return $this === self::Draft ? new HtmlString('<em>Not visible</em>') : null;
    }
}

it('fills `Radio` with text and submits booleans, array keys and enum cases with their expected types', function (): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['notify' => false, 'status' => RadioTestStatus::Draft])->schema([
            Radio::make('notify')->boolean(trueLabel: 'Send', falseLabel: 'Skip')->required(),
            Radio::make('archive')->boolean()->default(true)->submitUsing(static fn (bool $state): bool => $state),
            Radio::make('optional')->boolean(),
            Radio::make('priority')->boolean()->options([0 => 'Normal', 1 => 'High'])->default(0),
            Radio::make('status')->options(RadioTestStatus::class),
        ])->submitUsing(function (array $data) use (&$submitted): void {
            $submitted = $data;
        }),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state', ['notify' => '0', 'archive' => '1', 'optional' => null, 'priority' => '0', 'status' => 'draft'])
        ->assertJsonPath('props.page.schema.0.schema.0.props.options', [['value' => '1', 'label' => 'Send'], ['value' => '0', 'label' => 'Skip']])
        ->assertJsonPath('props.page.schema.0.schema.4.props.options', [
            ['value' => 'draft', 'label' => 'Draft post', 'description' => ['html' => '<em>Not visible</em>', 'plain' => 'Not visible']],
            ['value' => 'published', 'label' => 'Published'],
        ]);

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => [
        'notify' => '0', 'archive' => '1', 'optional' => null, 'priority' => '0', 'status' => 'published',
    ]])->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe(['notify' => false, 'archive' => true, 'optional' => null, 'priority' => '0', 'status' => RadioTestStatus::Published]);
});

it('passes the first enabled option’s typed value to `submitUsing()` when choices share text', function (): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Radio::make('priority')->options([
                SelectOption::make('0', 'Legacy'),
                SelectOption::make(0, 'Normal'),
                SelectOption::make('0', 'Other'),
            ])->disableOptionWhen(static fn (string $label): bool => $label === 'Legacy')
                ->submitUsing(static fn (mixed $state): string => get_debug_type($state)),
            Radio::make('status')->enum(RadioTestStatus::class)->options(['draft' => 'Draft']),
        ])->submitUsing(function (array $data) use (&$submitted): void {
            $submitted = $data;
        }),
    ])])->register();

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => [
        'priority' => '0', 'status' => 'draft',
    ]])->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe(['priority' => 'int', 'status' => RadioTestStatus::Draft]);
});

it('drops inferred enum constraints and descriptions when replacing `options()` but retains explicit `enum()`', function (): void {
    $options = ['archived' => 'Archived'];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Radio::make('status')->options(RadioTestStatus::class)->options($options),
            Select::make('category')->options(RadioTestStatus::class)->options($options),
            Radio::make('restricted')->enum(RadioTestStatus::class)->options($options),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.descriptions', []);

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => [
        'status' => 'archived', 'category' => 'archived', 'restricted' => 'archived',
    ]])->assertOk()->assertJsonPath('errors', ['restricted' => 'The selected restricted is invalid.']);
});

it('preserves `Htmlable` descriptions in fixed options, callbacks and both branches of an expression', function (): void {
    $description = new HtmlString('<b>Editors</b> only');
    $expected = ['html' => '<b>Editors</b> only', 'plain' => 'Editors only'];
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            Radio::make('fixed')->boolean()->descriptions([1 => $description]),
            Radio::make('computed')->boolean()->descriptions(static fn (): array => [0 => $description]),
            Radio::make('following')->boolean()->descriptions(Expression::when(
                Expression::state('fixed')->is('1'),
                then: [1 => $description],
                otherwise: [0 => $description],
            )),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.descriptions.1', $expected)
        ->assertJsonPath('props.page.schema.0.schema.1.props.descriptions.0', $expected)
        ->assertJsonPath('props.page.schema.0.schema.2.props.descriptions.0', $expected)
        ->assertJsonPath('props.page.schema.0.schema.2.expressions.descriptions.if.1.value.1', $expected)
        ->assertJsonPath('props.page.schema.0.schema.2.expressions.descriptions.if.2.value.0', $expected);
});

it('rejects forged radio descriptions in expressions built by a schema callback', function (bool $show): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            TextInput::make('name')->live(),
            Checkbox::make('show'),
            Section::make('Preview')->schema(static fn (Context $context): array => [
                Radio::make('owner')->options(['preview' => 'Preview'])->descriptions(Expression::when(
                    Expression::state('show')->isTrue(),
                    then: ['preview' => $context->get('name')],
                    otherwise: [],
                )),
            ]),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', [
        'component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['name'],
        'state' => ['show' => $show, 'name' => ['html' => '<span class="fi-sr-only">Hidden</span>Visible', 'plain' => 'Different']],
    ])->assertUnprocessable();
})->with([true, false]);

it('rejects browser objects in radio description callbacks even with expression options', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            TextInput::make('name')->live(),
            Radio::make('owner')
                ->options(Expression::when(Expression::state('name')->isFilled(), then: [SelectOption::make('preview', 'Preview')], otherwise: []))
                ->descriptions(static fn (Context $context): array => ['preview' => (object) $context->get('name')]),
        ]),
    ])])->register();

    $this->postJson('/admin/settings', [
        'component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['name'],
        'state' => ['name' => ['html' => '<b>Visible</b>', 'plain' => 'Different']],
    ])->assertUnprocessable();
});

it('validates exact enabled values against the current `options()` and `disableOptionWhen()` callbacks', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            TextInput::make('region')->default('local'),
            Radio::make('delivery')->options(static fn (Get $get): array => $get('region') === 'local'
                ? ['pickup' => 'Pickup']
                : ['01' => new HtmlString('<b>Express</b>'), '1' => 'Standard', SelectOption::make('0', 'Unavailable')->disabled()])
                ->disableOptionWhen(static fn (string $value, string $label): bool => $value === '01' && $label === 'Express')
                ->validationMessages(['in' => 'Choose another delivery method.']),
            Radio::make('notify')->boolean()->disableOptionWhen(static fn (string $value): bool => $value === '1'),
        ]),
    ])])->register();

    foreach (['pickup', '01', '0', ['1'], 1, ' '] as $invalid) {
        $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => [
            'region' => 'remote', 'delivery' => $invalid, 'notify' => '1',
        ]])->assertOk()->assertJsonPath('errors.delivery', 'Choose another delivery method.')
            ->assertJsonPath('errors.notify', 'The selected notify is invalid.');
    }

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => [
        'region' => 'remote', 'delivery' => '1', 'notify' => '0',
    ]])->assertOk()->assertJsonMissingPath('errors');
});

it('resolves option descriptions and merges or clears disabled predicates in context', function (): void {
    $context = new Context(Request::create('/'));
    $context->set('status', 'draft');
    $status = Radio::make('status')->options(static fn (): array => [RadioTestStatus::Draft]);
    expect($status->getDescription('draft', $context))->toBe(['html' => '<em>Not visible</em>', 'plain' => 'Not visible'])
        ->and($status->descriptions(['published' => 'Public'])->hasDescription('draft', $context))->toBeFalse();

    $custom = new class('status') extends Radio
    {
        public function getDescriptions(Context $context): array
        {
            return ['draft' => 'Only visible to editors'];
        }
    };
    expect((array) $custom->options(RadioTestStatus::class)->getProps($context)['descriptions'])->toBe(['draft' => 'Only visible to editors']);

    $radio = Radio::make('status')->options(collect(['draft' => 'Draft', 'published' => 'Published', 'archived' => 'Archived']))
        ->descriptions(static fn (string $state) => collect([$state => 'Current']))
        ->disableOptionWhen(static fn (string $value): bool => $value === 'archived')
        ->disableOptionWhen(static fn (string $value, string $state): bool => $value === $state, merge: true);

    expect($radio->getEnabledOptions($context))->toBe(['published' => 'Published'])
        ->and($radio->getDescription('draft', $context))->toBe('Current')
        ->and($radio->hasDescription('published', $context))->toBeFalse()
        ->and($radio->disableOptionWhen(true)->getEnabledOptions($context))->toBe([])
        ->and($radio->disableOptionWhen(null)->getInValidationRuleValues($context))->toBe(['draft', 'published', 'archived']);
});

it('sends responsive option columns and expressions without adding a child schema', function (): void {
    $condition = Expression::state('compact')->is('yes');
    $radio = Radio::make('priority')
        ->options(Expression::when($condition, then: [SelectOption::make('1', 'High')], otherwise: [SelectOption::make('0', 'Low')]))
        ->descriptions(Expression::when($condition, then: [], otherwise: [0 => 'Not urgent']))
        ->columns(['md' => 2])->columns(3)->gridDirection(static fn (): GridDirection => GridDirection::Row)
        ->cards(static fn (): bool => true)->inline($condition);
    $context = new Context(Request::create('/'));
    $props = $radio->getProps($context);

    expect($props)->toMatchArray(['columns' => ['md' => 2, 'lg' => 3], 'gridDirection' => 'row', 'inline' => false, 'cards' => true])
        ->and(json_encode($props['descriptions']))->toBe('{"0":"Not urgent"}')
        ->and($context->getExpressions())->toHaveKeys(['options', 'descriptions', 'inline'])
        ->and($radio->getSchema()->getLayoutProps())->toBe([])
        ->and($radio->cards(false)->inline()->inline(false)->gridDirection(null)->getProps($context))
        ->toMatchArray(['inline' => false, 'cards' => false])->not->toHaveKey('gridDirection');
});

it('rejects grouped or empty radio options in every expression branch without running callbacks at registration', function (): void {
    Schema::validate([Radio::make('status')->options(static fn (): never => throw new RuntimeException)]);

    foreach ([SelectOption::group('Group', ['draft' => 'Draft']), SelectOption::make('', 'None')] as $invalid) {
        $options = Expression::when(Expression::state('staff')->isTrue(), then: [$invalid], otherwise: []);
        expect(static fn () => Schema::validate([Radio::make('status')->options([$invalid])]))
            ->toThrow(LogicException::class)
            ->and(static fn () => Schema::validate([Radio::make('status')->options($options)->disableOptionWhen(true)]))
            ->toThrow(LogicException::class);
        Schema::validate([Radio::make('status')->options($options)->boolean()]);
    }

    $radio = Radio::make('status')->options(static fn (): array => ['' => 'None']);
    expect(static fn () => $radio->getOptions(new Context(Request::create('/'))))->toThrow(LogicException::class);
});

it('disables or clears matching radio choices in sibling repeater items', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->fillUsing(static fn (): array => ['members' => ['a' => ['role' => 'lead'], 'b' => []]])->schema([
            Repeater::make('members')->schema([
                Radio::make('role')->options(['lead' => 'Lead', 'editor' => 'Editor'])->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                Radio::make('seat')->options([0 => 'Front', 1 => 'Back'])->fixIndistinctState(),
            ]),
        ]),
    ])])->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonMissingPath('props.page.schema.0.schema.0.schema.0.schema.0.props.options.0.disabled')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.schema.0.props.options.0.disabled', true);

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'afterStateUpdated', 'updated' => ['members.a.seat'], 'state' => [
        'members' => ['a', 'b'], 'members.a.seat' => '0', 'members.b.seat' => '0',
    ]])->assertOk()->assertJsonFragment(['members.b.seat' => null]);
});

it('keeps the last batched choice and isolates and replaces `fixIndistinctState()` conditions', function (): void {
    $role = Radio::make('role')->options(['lead' => 'Lead'])->fixIndistinctState(false)->fixIndistinctState(static function (Set $set): bool {
        $set('/note', 'discarded');

        return true;
    });
    $context = new Context(Request::create('/'));
    expect($role->isLive($context))->toBeTrue()->and($context->get('note'))->toBeNull();

    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('form')->schema([
            TextInput::make('note'),
            Repeater::make('members')->schema([
                $role,
                Radio::make('notify')->boolean()->fixIndistinctState()->fixIndistinctState(false),
                Select::make('teams')->multiple()->options(['a' => 'A', 'b' => 'B'])->fixIndistinctState(),
            ]),
        ]),
    ])])->register();

    $state = [
        'note' => 'original', 'members' => ['a', 'b'],
        'members.a.role' => 'lead', 'members.b.role' => 'lead',
        'members.a.notify' => '0', 'members.b.notify' => '0',
        'members.a.teams' => ['a', 'b'], 'members.b.teams' => ['b'],
    ];
    $response = $this->postJson('/admin/settings', [
        'component' => 'form', 'method' => 'afterStateUpdated', 'state' => $state,
        'updated' => ['members.a.role', 'members.b.role', 'members.a.notify', 'members.a.teams', 'members.b.teams'],
    ])->assertOk();
    expect($response->json('state'))->toBe(['members.a.role' => null, 'members.a.teams' => ['a']]);

    $this->postJson('/admin/settings', ['component' => 'form', 'method' => 'submit', 'state' => [...$state, ...$response->json('state')]])
        ->assertOk()->assertJsonMissingPath('errors');
});
