<?php

use Filament\Actions\Action;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Panel;
use Filament\Schemas\Components\Section;
use Filament\Testing\TestPage;
use Illuminate\Http\Request;
use PHPUnit\Framework\AssertionFailedError;

use function Filament\Testing\page;

it('tests a live field, a keyed entry and a sibling form in the same request context', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        TextEntry::make('status')->key('status')->state('Draft'),
        Form::make('profile')->schema([
            TextInput::make('name')->default('Ada')->live()
                ->afterStateUpdated(static fn (Set $set, $old, $state, Request $request) => $set('log', "{$old} to {$state} in " . $request->query('team'))),
            TextInput::make('log')->readOnly(),
            TextInput::make('secret')->hidden(),
            TextInput::make('code')->disabled(),
        ]),
        Form::make('billing')->schema([TextInput::make('name')->default('Asha')]),
    ])])->register();

    page($this, '/admin/settings?team=North')
        ->assertOk()
        ->assertSchemaComponentStateSet('status', 'Draft')
        ->assertFormFieldExists('name', 'profile', static fn (array $props): bool => $props['label'] === 'Name')
        ->assertFormFieldHidden('secret', 'profile')
        ->assertFormFieldDisabled('code', 'profile')
        ->assertFormFieldReadOnly('log', 'profile')
        ->fillForm(static fn (array $state): array => ['name' => $state['name'] . ' Lee'], 'profile')
        ->assertSchemaStateSet(['log' => 'Ada to Ada Lee in North'], 'profile')
        ->assertSchemaStateSet(['name' => 'Asha'], 'billing');
});

it('checks expressions against unsent edits and respects hidden ancestors', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('name'),
            Section::make('Details')->key('details')->hidden(Expression::state('name')->isBlank())
                ->schema([TextInput::make('email')->disabled(Expression::state('name')->is('Ada')), TextInput::make('secret')->hidden()]),
            Section::make('Brief')->statePath('brief')->schema([TextInput::make('summary')->hidden()]),
        ]),
    ])])->register();

    $page = page($this, '/admin/settings')->assertSchemaComponentHidden('details')->assertFormFieldDoesNotExist('details')->assertFormFieldHidden('email')->assertFormFieldHidden('secret')->assertFormFieldHidden('brief.summary')->assertFormFieldDoesNotExist('notes.summary');
    expect(fn (): TestPage => $page->fillForm(['email' => 'hidden']))->toThrow(AssertionFailedError::class);
    $page->fillForm(['name' => 'Ada'])->assertSchemaComponentVisible('details')->assertFormFieldDisabled('email');
    expect(fn (): TestPage => $page->fillForm(['email' => 'disabled']))->toThrow(AssertionFailedError::class);
    $page->fillForm(['name' => 'Asha', 'email' => 'asha@example.com'])->assertSchemaStateSet(['email' => 'asha@example.com']);
});

it('excludes server-hidden values from browser expressions after live updates', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            TextInput::make('mode')->live(),
            TextInput::make('code')->default('A')->hidden(static fn (Get $get): bool => $get('mode') === 'hide'),
            TextInput::make('note')->hidden(Expression::state('code')->isBlank()),
        ]),
    ])])->register();

    page($this, '/admin/settings')->assertFormFieldVisible('note')
        ->fillForm(['mode' => 'hide'])->assertFormFieldHidden('code')->assertFormFieldHidden('note');
});

it('fills direct forms without sending intermediate live requests', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->submitDirectly()->schema([TextInput::make('name')->live(), TextInput::make('email')]),
    ])])->register();

    page($this, '/admin/settings')->fillForm(['name' => 'Ada', 'email' => 'ada@example.com'])
        ->assertOk()->assertSchemaStateSet(['email' => 'ada@example.com']);
});

it('stops after a failed request but keeps its response readable', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([TextInput::make('name'), TextInput::make('code')->live()]),
    ])])->register();

    page($this, '/admin/settings')->fillForm(['name' => str_repeat('a', 525000)])->submitForm()->response->assertStatus(413);

    $page = page($this, '/admin/settings')->fillForm(['code' => str_repeat('a', 525000), 'name' => 'Ada']);
    $page->response->assertStatus(413);
    expect(fn (): TestPage => $page->assertSchemaStateSet(['name' => 'Ada']))->toThrow(AssertionFailedError::class, 'HTTP 413');
});

it('fails at a server error with its exception message', function (bool $submitsDirectly): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->submitDirectly($submitsDirectly)->schema([TextInput::make('name')])
            ->submitUsing(static fn (): never => throw new RuntimeException('The mail server is offline.')),
    ])])->register();

    $page = page($this, '/admin/settings')->fillForm(['name' => 'Ada']);
    expect(fn (): TestPage => $page->submitForm())->toThrow(AssertionFailedError::class, 'The request failed with HTTP 500: RuntimeException: The mail server is offline.');
})->with(['method' => false, 'direct' => true]);

it('finds repeater items after the repeater slots and checks whether each can be deleted', function (): void {
    Panel::make('admin')->pages([Page::make('settings')->content([
        Form::make('profile')->schema([
            Repeater::make('tasks')->default([['name' => 'Locked'], ['name' => 'Open']])
                ->addAction(static fn (Action $action): Action => $action->label('New task'))
                ->deletable(Expression::state('name')->is('Open'))
                ->schema([TextInput::make('name')]),
        ]),
    ])])->register();

    $page = page($this, '/admin/settings');
    expect(fn (): TestPage => $page->removeRepeaterItem('tasks', 0))->toThrow(AssertionFailedError::class, 'cannot be deleted');
    $page->removeRepeaterItem('tasks', 1)->assertSchemaStateSet(['tasks.0.name' => 'Locked'])->assertFormFieldDoesNotExist('tasks.1.name');
});
