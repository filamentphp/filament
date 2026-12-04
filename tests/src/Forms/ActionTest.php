<?php

namespace Filament\Tests\Forms;

use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tests\Fixtures\Livewire\Actions;
use Filament\Tests\Fixtures\Livewire\Livewire;
use Filament\Tests\TestCase;
use Illuminate\Support\Str;

use function Filament\Tests\livewire;

uses(TestCase::class);

describe('registering and calling actions', function (): void {
    it('can register actions', function (): void {
        $action = Action::make($actionName = Str::random());

        $component = TextInput::make('name')
            ->registerActions([$action]);

        expect($component->getAction($actionName))
            ->toBe($action);
    });

    it('can auto-register actions from affixes', function (): void {
        $component = TextInput::make('name')
            ->prefixAction(
                $prefixAction = Action::make($prefixActionName = Str::random()),
            )
            ->suffixAction(
                $suffixAction = Action::make($suffixActionName = Str::random()),
            );

        expect($component)
            ->getAction($prefixActionName)->toBe($prefixAction)
            ->getAction($suffixActionName)->toBe($suffixAction);
    });

    it('can call an action with data', function (): void {
        livewire(Actions::class)
            ->callAction(TestAction::make('setValue')->schemaComponent('textInput'), data: [
                'value' => $value = Str::random(),
            ])
            ->assertSchemaStateSet(['textInput' => $value]);

        livewire(Actions::class)
            ->callFormComponentAction('textInput', 'setValue', data: [
                'value' => $value = Str::random(),
            ])
            ->assertSchemaStateSet(['textInput' => $value]);
    });

    it('can call an action with arguments', function (): void {
        livewire(Actions::class)
            ->callAction(TestAction::make('setValueFromArguments')->schemaComponent('textInput')->arguments([
                'value' => $value = Str::random(),
            ]))
            ->assertSchemaStateSet(['textInput' => $value]);

        livewire(Actions::class)
            ->callFormComponentAction('textInput', 'setValueFromArguments', arguments: [
                'value' => $value = Str::random(),
            ])
            ->assertSchemaStateSet(['textInput' => $value]);
    });

    it('can set default action data when mounted', function (): void {
        livewire(Actions::class)
            ->mountAction(TestAction::make('setValue')->schemaComponent('textInput'))
            ->assertSchemaStateSet([
                'value' => 'foo',
            ]);

        livewire(Actions::class)
            ->mountFormComponentAction('textInput', 'setValue')
            ->assertSchemaStateSet([
                'value' => 'foo',
            ]);
    });

    it('can call an action and halt', function (): void {
        livewire(Actions::class)
            ->callAction(TestAction::make('halt')->schemaComponent('textInput'))
            ->assertActionHalted(TestAction::make('halt')->schemaComponent('textInput'));

        livewire(Actions::class)
            ->callFormComponentAction('textInput', 'halt')
            ->assertActionHalted(TestAction::make('halt')->schemaComponent('textInput', 'form'));
    });

    it('can validate an action\'s data', function (): void {
        livewire(Actions::class)
            ->callAction(TestAction::make('setValue')->schemaComponent('textInput'), data: [
                'value' => null,
            ])
            ->assertHasFormErrors(['value' => ['required']])
            ->assertSchemaStateSet(['textInput' => null]);

        livewire(Actions::class)
            ->callFormComponentAction('textInput', 'setValue', data: [
                'value' => null,
            ])
            ->assertHasFormErrors(['value' => ['required']])
            ->assertSchemaStateSet(['textInput' => null]);
    });
});

describe('visibility and state', function (): void {
    it('can hide an action', function (): void {
        livewire(Actions::class)
            ->assertActionHidden(TestAction::make('hidden')->schemaComponent('textInput'))
            ->assertActionVisible(TestAction::make('visible')->schemaComponent('textInput'))
            ->assertActionExists(TestAction::make('visible')->schemaComponent('textInput'), fn (Action $action): bool => $action->isVisible())
            ->assertActionExists(TestAction::make('hidden')->schemaComponent('textInput'), fn (Action $action): bool => $action->isHidden())
            ->assertActionDoesNotExist(TestAction::make('visible')->schemaComponent('textInput'), fn (Action $action): bool => $action->isHidden())
            ->assertActionDoesNotExist(TestAction::make('hidden')->schemaComponent('textInput'), fn (Action $action): bool => $action->isVisible());

        livewire(Actions::class)
            ->assertActionVisible(TestAction::make('visible')->schemaComponent('textInput', 'form'))
            ->assertActionHidden(TestAction::make('hidden')->schemaComponent('textInput', 'form'));
    });

    it('can disable an action', function (): void {
        livewire(Actions::class)
            ->assertActionDisabled(TestAction::make('disabled')->schemaComponent('textInput'))
            ->assertActionEnabled(TestAction::make('enabled')->schemaComponent('textInput'));

        livewire(Actions::class)
            ->assertActionEnabled(TestAction::make('enabled')->schemaComponent('textInput', 'form'))
            ->assertActionDisabled(TestAction::make('disabled')->schemaComponent('textInput', 'form'));
    });

    it('can state whether a form component action exists', function (): void {
        livewire(Actions::class)
            ->assertActionExists(TestAction::make('exists')->schemaComponent('textInput'))
            ->assertActionDoesNotExist(TestAction::make('doesNotExist')->schemaComponent('textInput'));

        livewire(Actions::class)
            ->assertActionExists(TestAction::make('exists')->schemaComponent('textInput', 'form'))
            ->assertActionDoesNotExist(TestAction::make('doesNotExist')->schemaComponent('textInput', 'form'));
    });
});

describe('properties', function (): void {
    it('can have an icon', function (): void {
        livewire(Actions::class)
            ->assertActionHasIcon(TestAction::make('hasIcon')->schemaComponent('textInput'), Heroicon::PencilSquare)
            ->assertActionDoesNotHaveIcon(TestAction::make('hasIcon')->schemaComponent('textInput'), Heroicon::Trash);

        livewire(Actions::class)
            ->assertActionHasIcon(TestAction::make('hasIcon')->schemaComponent('textInput', 'form'), Heroicon::PencilSquare)
            ->assertActionDoesNotHaveIcon(TestAction::make('hasIcon')->schemaComponent('textInput', 'form'), Heroicon::Trash);
    });

    it('can have a label', function (): void {
        livewire(Actions::class)
            ->assertActionHasLabel(TestAction::make('hasLabel')->schemaComponent('textInput'), 'My Action')
            ->assertActionDoesNotHaveLabel(TestAction::make('hasLabel')->schemaComponent('textInput'), 'My Other Action');

        livewire(Actions::class)
            ->assertActionHasLabel(TestAction::make('hasLabel')->schemaComponent('textInput', 'form'), 'My Action')
            ->assertActionDoesNotHaveLabel(TestAction::make('hasLabel')->schemaComponent('textInput', 'form'), 'My Other Action');
    });

    it('can have a color', function (): void {
        livewire(Actions::class)
            ->assertActionHasColor(TestAction::make('hasColor')->schemaComponent('textInput'), 'primary')
            ->assertActionDoesNotHaveColor(TestAction::make('hasColor')->schemaComponent('textInput'), 'gray');

        livewire(Actions::class)
            ->assertActionHasColor(TestAction::make('hasColor')->schemaComponent('textInput', 'form'), 'primary')
            ->assertActionDoesNotHaveColor(TestAction::make('hasColor')->schemaComponent('textInput', 'form'), 'gray');
    });

    it('can have a URL', function (): void {
        livewire(Actions::class)
            ->assertActionHasUrl(TestAction::make('url')->schemaComponent('textInput'), 'https://filamentphp.com')
            ->assertActionDoesNotHaveUrl(TestAction::make('url')->schemaComponent('textInput'), 'https://google.com');

        livewire(Actions::class)
            ->assertActionHasUrl(TestAction::make('url')->schemaComponent('textInput', 'form'), 'https://filamentphp.com')
            ->assertActionDoesNotHaveUrl(TestAction::make('url')->schemaComponent('textInput', 'form'), 'https://google.com');
    });

    it('can open a URL in a new tab', function (): void {
        livewire(Actions::class)
            ->assertActionShouldOpenUrlInNewTab(TestAction::make('urlInNewTab')->schemaComponent('textInput'))
            ->assertActionShouldNotOpenUrlInNewTab(TestAction::make('urlNotInNewTab')->schemaComponent('textInput'));

        livewire(Actions::class)
            ->assertActionShouldOpenUrlInNewTab(TestAction::make('urlInNewTab')->schemaComponent('textInput', 'form'))
            ->assertActionShouldNotOpenUrlInNewTab(TestAction::make('urlNotInNewTab')->schemaComponent('textInput', 'form'));
    });
});

describe('state access', function (): void {
    it('can get state from action registered on a component', function (): void {
        livewire(TestComponentWithActionState::class)
            ->callAction(TestAction::make('captureState')->schemaComponent('name'))
            ->assertDispatched('state-captured', state: 'John');
    });

    it('can get state from action in `belowContent` schema', function (): void {
        livewire(TestComponentWithActionState::class)
            ->callAction(TestAction::make('captureStateBelow')->schemaComponent('email'))
            ->assertDispatched('state-captured', state: 'john@example.com');
    });

    it('can get schema state from action directly in a schema with state path', function (): void {
        $undoRepeaterFake = Repeater::fake();

        livewire(TestComponentWithActionState::class)
            ->callAction(TestAction::make('captureSchemaState')->schemaComponent('items.0'))
            ->assertDispatched('state-captured', state: ['title' => 'Item 1'])
            ->callAction(TestAction::make('captureSchemaState')->schemaComponent('items.1'))
            ->assertDispatched('state-captured', state: ['title' => 'Item 2']);

        $undoRepeaterFake();
    });

    it('can get schema state from action in a `Group` without state path inside repeater', function (): void {
        $undoRepeaterFake = Repeater::fake();

        livewire(TestComponentWithActionState::class)
            ->callAction(TestAction::make('captureSchemaStateInGroup')->schemaComponent('items.0'))
            ->assertDispatched('state-captured', state: ['title' => 'Item 1']);

        $undoRepeaterFake();
    });

    it('can get schema state from action in builder block schema', function (): void {
        $undoBuilderFake = Builder::fake();

        livewire(TestComponentWithActionState::class)
            ->callAction(TestAction::make('captureSchemaState')->schemaComponent('blocks.0.data'))
            ->assertDispatched('state-captured', state: ['content' => 'Block 1'])
            ->callAction(TestAction::make('captureSchemaState')->schemaComponent('blocks.1.data'))
            ->assertDispatched('state-captured', state: ['content' => 'Block 2']);

        $undoBuilderFake();
    });

    it('can get state from action in `belowContent` schema inside a `Group` without state path', function (): void {
        livewire(TestComponentWithActionState::class)
            ->callAction(TestAction::make('captureStateBelowInGroup')->schemaComponent('phone'))
            ->assertDispatched('state-captured', state: '555-1234');
    });

    it('can get state from action directly in a `Group` with state path', function (): void {
        livewire(TestComponentWithActionState::class)
            ->callAction(TestAction::make('captureStateInGroupWithPath')->schemaComponent('address'))
            ->assertDispatched('state-captured', state: ['street' => '123 Main St', 'city' => 'Springfield']);
    });
});

describe('mounting the same action more than once', function (): void {
    it('keeps the open modal\'s arguments when mounting the action again is refused', function (): void {
        $component = livewire(TestComponentWithArgumentDependentAction::class)
            ->call('mountAction', 'preview', ['item' => 'published'], ['schemaComponent' => 'form.name'])
            ->assertMountedActionModalSee('Previewing published')
            ->call('mountAction', 'preview', ['item' => 'draft'], ['schemaComponent' => 'form.name']);

        $component
            ->assertCount('mountedActions', 1)
            ->assertMountedActionModalSee('Previewing published');

        expect(json_encode($component->effects))->not->toContain('Previewing draft');
    });

    it('keeps the arguments and parent of each mounted instance of an action', function (): void {
        livewire(TestComponentWithArgumentDependentAction::class)
            ->call('mountAction', 'preview', ['item' => 'published'], ['schemaComponent' => 'form.name'])
            ->call('mountAction', 'share')
            ->call('mountAction', 'preview', ['item' => 'featured'], ['schemaComponent' => 'form.name'])
            ->call('mountAction', 'share')
            ->assertCount('mountedActions', 4)
            ->assertMountedActionModalSee(['Previewing published', 'Sharing published', 'Previewing featured', 'Sharing featured']);
    });
});

class TestComponentWithArgumentDependentAction extends Livewire
{
    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                TextInput::make('name')
                    ->registerActions([
                        Action::make('preview')
                            ->visible(static fn (array $arguments): bool => ($arguments['item'] ?? null) !== 'draft')
                            ->modalDescription(static fn (array $arguments): string => 'Previewing ' . ($arguments['item'] ?? null))
                            ->modalSubmitAction(false)
                            ->extraModalFooterActions([
                                Action::make('share')
                                    ->requiresConfirmation()
                                    ->modalDescription(static fn (Action $parentAction): string => 'Sharing ' . ($parentAction->getArguments()['item'] ?? null)),
                            ]),
                    ]),
            ])
            ->statePath('data');
    }
}

class TestComponentWithActionState extends Livewire
{
    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $form): Schema
    {
        return $form
            ->components([
                TextInput::make('name')
                    ->default('John')
                    ->registerActions([
                        Action::make('captureState')
                            ->action(function (mixed $state): void {
                                $this->dispatch('state-captured', state: $state);
                            }),
                    ]),
                TextInput::make('email')
                    ->default('john@example.com')
                    ->belowContent([
                        Action::make('captureStateBelow')
                            ->action(function (mixed $state): void {
                                $this->dispatch('state-captured', state: $state);
                            }),
                    ]),
                Group::make([
                    TextInput::make('phone')
                        ->default('555-1234')
                        ->belowContent([
                            Action::make('captureStateBelowInGroup')
                                ->action(function (mixed $state): void {
                                    $this->dispatch('state-captured', state: $state);
                                }),
                        ]),
                ]),
                Group::make([
                    TextInput::make('street')
                        ->default('123 Main St'),
                    TextInput::make('city')
                        ->default('Springfield'),
                    Action::make('captureStateInGroupWithPath')
                        ->action(function (mixed $state): void {
                            $this->dispatch('state-captured', state: $state);
                        }),
                ])->statePath('address'),
                Repeater::make('items')
                    ->schema([
                        TextInput::make('title'),
                        Action::make('captureSchemaState')
                            ->action(function (mixed $schemaState): void {
                                $this->dispatch('state-captured', state: $schemaState);
                            }),
                        Group::make([
                            Action::make('captureSchemaStateInGroup')
                                ->action(function (mixed $schemaState): void {
                                    $this->dispatch('state-captured', state: $schemaState);
                                }),
                        ]),
                    ])
                    ->default([
                        ['title' => 'Item 1'],
                        ['title' => 'Item 2'],
                    ]),
                Builder::make('blocks')
                    ->blocks([
                        Builder\Block::make('paragraph')
                            ->schema([
                                TextInput::make('content'),
                                Action::make('captureSchemaState')
                                    ->action(function (mixed $schemaState): void {
                                        $this->dispatch('state-captured', state: $schemaState);
                                    }),
                            ]),
                    ])
                    ->default([
                        ['type' => 'paragraph', 'data' => ['content' => 'Block 1']],
                        ['type' => 'paragraph', 'data' => ['content' => 'Block 2']],
                    ]),
            ])
            ->statePath('data');
    }
}
