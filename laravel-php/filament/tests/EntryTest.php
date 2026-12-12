<?php

use Filament\Context;
use Filament\Expression;
use Filament\Forms\Alignment;
use Filament\Forms\State;
use Filament\Page;
use Filament\Panel;
use Filament\Schema\Components\Entry;
use Filament\Schema\Components\Section;
use Filament\Schema\Components\Text;
use Filament\Schema\Method;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

it('resolves the value and its default once and injects the result into isolated presentation callbacks', function (): void {
    $context = new Context(Request::create('/'), new State(['currency' => 'USD']));
    $values = $defaults = 0;
    $entry = Entry::make('price')
        ->value(static function (Context $context) use (&$values): null {
            $values++;
            $context->set('currency', 'EUR');

            return null;
        })
        ->data(static fn (): never => throw new RuntimeException('Explicit value ignored'))
        ->default(static function (Context $context) use (&$defaults): float {
            $defaults++;
            expect($context->get('currency'))->toBe('USD');

            return 4.5;
        })
        ->label(static fn (float $value, Entry $component): string => $component->getName() . ': ' . $value)
        ->tooltip(static fn (Context $context, float $value): string => $value . ' ' . $context->getString('currency'))
        ->inlineLabel(static fn (float $value): bool => $value > 0)
        ->alignment(static fn (float $value): Alignment => $value > 0 ? Alignment::End : Alignment::Start);

    expect($entry->getProps($context))->toMatchArray([
        'label' => 'price: 4.5', 'value' => 4.5, 'tooltip' => '4.5 USD', 'inlineLabel' => true, 'alignment' => 'end',
    ])->and($values)->toBe(1)->and($defaults)->toBe(1);
});

it('replaces settings without running earlier callbacks and preserves an empty string value', function (): void {
    $replaced = static fn (): never => throw new RuntimeException('Replaced setting evaluated');
    $entry = Entry::make('contact.displayName')->data($replaced)->data(['contact' => ['displayName' => '']])
        ->default($replaced)->label($replaced)->label("\u{00A0}")
        ->placeholder($replaced)->placeholder('')->tooltip($replaced)->tooltip(null)->url($replaced)->url('')
        ->hiddenLabel($replaced)->hiddenLabel(false)->inlineLabel()->inlineLabel(false)
        ->alignment($replaced)->alignment(Alignment::Center)->openUrlInNewTab()->openUrlInNewTab(false);

    expect($entry->getProps(new Context(Request::create('/'))))->toBe([
        'label' => 'Display name', 'value' => '', 'placeholder' => null, 'hiddenLabel' => false,
        'inlineLabel' => false, 'alignment' => 'center', 'tooltip' => null, 'url' => null, 'openUrlInNewTab' => false,
    ]);
});

it('keeps value and default expressions on the server while sending scoped presentation expressions', function (): void {
    $context = new Context(Request::create('/'), new State(['address' => ['city' => 'York']]), 'address');
    $inYork = Expression::state('city')->is('York');
    $entry = Entry::make('local_plan')
        ->value(Expression::when($inYork, then: null, otherwise: 'Private'))
        ->default(Expression::when($inYork, then: 'Standard', otherwise: 'Other'))
        ->label(Expression::when($inYork, then: '', otherwise: 'Plan'))
        ->placeholder(Expression::when($inYork, then: '', otherwise: 'None'))
        ->hiddenLabel($inYork)->inlineLabel($inYork->not())
        ->alignment(Expression::when($inYork, then: Alignment::End, otherwise: Alignment::Start))
        ->tooltip(Expression::when($inYork, then: 'Local', otherwise: null))
        ->url(Expression::when($inYork, then: '/plans', otherwise: null))->openUrlInNewTab($inYork);

    expect($entry->getProps($context))->toBe([
        'label' => 'Local plan', 'value' => 'Standard', 'placeholder' => null, 'hiddenLabel' => true,
        'inlineLabel' => false, 'alignment' => 'end', 'tooltip' => 'Local', 'url' => '/plans', 'openUrlInNewTab' => true,
    ])->and($context->getExpressions())->toHaveKeys(['label', 'placeholder', 'hiddenLabel', 'inlineLabel', 'alignment', 'tooltip', 'url', 'openUrlInNewTab'])
        ->toHaveCount(8)
        ->and($context->getExpressions()['hiddenLabel'])->toBe(['eq' => [['state' => 'address.city'], ['value' => 'York']]]);
});

it('inherits a layout subject and keeps named children and methods on the entry', function (): void {
    Panel::make('admin')->pages([Page::make('account')->schema([
        Section::make('Account')->subject((object) ['profile' => ['name' => 'Ada'], 'secret' => 'Private'])->schema([
            Entry::make('profile.name')->key('contact')
                ->schema([Text::make('Verified')])
                ->slot('afterContent', static fn (Entry $component): array => [Text::make($component->getName())])
                ->methods(['preview' => Method::make(static fn (stdClass $subject): string => $subject->profile['name'])]),
            Entry::make('profile.name')->data(static fn (): array => [])->placeholder('No name')
                ->tooltip(static fn (?string $value): ?string => $value),
        ]),
    ])])->register();

    $this->get('/admin/account', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.props.value', 'Ada')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.schema.0.props.content', 'profile.name')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.props.content', 'Verified')
        ->assertJsonPath('props.page.schema.0.schema.1.props.value', null)
        ->assertJsonPath('props.page.schema.0.schema.1.props.tooltip', null)
        ->assertDontSee('Private');
    $this->postJson('/admin/account', ['component' => 'contact', 'method' => 'preview'])->assertOk()->assertJsonPath('result', 'Ada');
});

it('rejects containers, records and non-finite entry values', function (string $source): void {
    $entry = match ($source) {
        'data' => Entry::make('profile')->data(['profile' => ['secret' => 'Private']]),
        'model' => Entry::make('profile')->value(new class extends Model {}),
        'collection' => Entry::make('profile')->default(collect(['secret' => 'Private'])),
        'callback' => Entry::make('profile')->value(static fn (): object => (object) ['secret' => 'Private']),
        'default' => Entry::make('profile')->default(INF),
    };

    $entry->getProps(new Context(Request::create('/')));
})->with(['data', 'model', 'collection', 'callback', 'default'])->throws(LogicException::class, 'An entry value must be');

it('rejects an unsupported alignment expression result', function (): void {
    Entry::make('name')->alignment(Expression::when(Expression::all(), then: 'left', otherwise: 'end'))
        ->getProps(new Context(Request::create('/')));
})->throws(LogicException::class, 'An entry alignment');
