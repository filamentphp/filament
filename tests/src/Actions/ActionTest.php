<?php

use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Tests\Actions\Fixtures\Pages\Actions;
use Filament\Tests\Actions\TestCase;
use Filament\Tests\Models\Post;
use Filament\Tests\Models\Team;
use Filament\Tests\Models\User;
use Filament\Tests\Panels\Fixtures\Resources\PostResource\Pages\ViewPost;
use Illuminate\Support\Str;

use function Filament\Tests\livewire;

uses(TestCase::class);

it('can call an action', function () {
    livewire(Actions::class)
        ->callAction('simple')
        ->assertDispatched('simple-called');
});

it('does not save create action relationships to the existing page record', function (): void {
    $post = Post::factory()->create();
    $metadata = $post->metadata()->create(['seo_title' => 'Original metadata']);

    livewire(ViewPost::class, ['record' => $post->getRouteKey()])
        ->callAction('createWithMetadata', data: [
            'title' => $title = Str::random(),
            'author_id' => $post->author_id,
            'metadata' => ['seo_title' => 'New page metadata'],
        ])
        ->assertHasNoActionErrors();

    expect($metadata->refresh()->seo_title)->toBe('Original metadata')
        ->and(Post::query()->where('title', $title)->firstOrFail()->metadata?->seo_title)->toBe('New page metadata');
});

it('can call an action with data', function () {
    livewire(Actions::class)
        ->callAction('data', data: [
            'payload' => $payload = Str::random(),
        ])
        ->assertHasNoActionErrors()
        ->assertDispatched('data-called', data: [
            'payload' => $payload,
        ]);
});

it('does not save relationships when calling a `ViewAction` with a disabled form', function (): void {
    $user = User::factory()->create();
    $originalTeam = Team::factory()->create();
    $submittedTeam = Team::factory()->create();
    $user->teams()->attach($originalTeam);

    livewire(Actions::class)
        ->mountAction('viewTeams', ['user' => $user->getKey()])
        ->assertActionMounted('viewTeams')
        ->set('mountedActionsData.0.teams', [$submittedTeam->getKey()])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($user->fresh()->teams()->pluck('teams.id')->all())->toBe([$originalTeam->getKey()]);
});

it('can validate an action\'s data', function () {
    livewire(Actions::class)
        ->callAction('data', data: [
            'payload' => null,
        ])
        ->assertHasActionErrors(['payload' => ['required']])
        ->assertNotDispatched('data-called');
});

it('can access form data in before hook', function () {
    livewire(Actions::class)
        ->callAction('before-hook-data', data: [
            'payload' => $payload = Str::random(),
        ])
        ->assertHasNoActionErrors()
        ->assertDispatched('before-hook-called', data: [
            'payload' => $payload,
        ]);
});

it('can set default action data when mounted', function () {
    livewire(Actions::class)
        ->mountAction('data')
        ->assertActionDataSet([
            'foo' => 'bar',
        ]);
});

it('can mount an action with arguments', function () {
    livewire(Actions::class)
        ->mountAction('arguments', arguments: [
            'payload' => $payload = Str::random(),
        ])
        ->callMountedAction()
        ->assertDispatched('arguments-called', arguments: [
            'payload' => $payload,
        ]);
});

it('authorizes final call arguments before page action callbacks', function (bool $permitted): void {
    Action::configureUsing(
        static fn (Action $action) => $action->authorize(static fn (array $arguments): bool => $arguments['permitted'] ?? true),
        during: function () use ($permitted): void {
            $component = livewire(Actions::class)
                ->mountAction('arguments', arguments: ['context' => 'mounted', 'permitted' => true])
                ->call('callMountedAction', ['permitted' => $permitted, 'payload' => 'submitted']);

            if ($permitted) {
                $component->assertDispatched('arguments-called', arguments: ['context' => 'mounted', 'permitted' => true, 'payload' => 'submitted']);
            } else {
                $component->assertNotDispatched('arguments-called')
                    ->assertActionMounted('arguments')
                    ->call('callMountedAction', ['payload' => 'retry'])
                    ->assertDispatched('arguments-called', arguments: ['context' => 'mounted', 'permitted' => true, 'payload' => 'retry']);
            }
        },
    );
})->with([false, true]);

it('can mount a nested action with parent arguments', function () {
    livewire(Actions::class)
        ->mountAction('arguments.nested', arguments: [
            'arguments' => ['payload' => Str::random()],
        ])
        ->callMountedAction()
        ->assertDispatched('nested-called', arguments: []);
});

it('can mount a nested action with nested arguments', function () {
    livewire(Actions::class)
        ->mountAction('arguments.nested', arguments: [
            'nested' => ['payload' => $payload = Str::random()],
        ])
        ->callMountedAction()
        ->assertDispatched('nested-called', arguments: [
            'payload' => $payload,
        ]);
});

describe('mounted action restoration', function (): void {
    it('only restores available action chains and their forms', function (string $restriction, array $mountedActions): void {
        $component = livewire(RestoredPageActions::class, ['restriction' => $restriction])
            ->set('mountedActions', $mountedActions)
            ->call('$refresh');

        if ($restriction === '') {
            expect($component->instance()->getMountedAction())->not->toBeNull();

            if (count($mountedActions) > 1) {
                $component->call('callMountedAction')->assertDispatched('restored-child-called')
                    ->assertSet('mountedActions', []);
            }

            return;
        }

        $component->assertDontSee('Restoration secret')
            ->call('callMountedAction')
            ->assertNotDispatched('restored-child-called')
            ->assertSet('mountedActions', []);

        expect($component->instance()->getMountedAction())->toBeNull()
            ->and($component->instance()->getForm('mountedActionForm'))->toBeNull();
    })->with(['', 'hidden', 'invisible', 'disabled', 'unauthorized'])->with([
        'root' => [['restricted']],
        'nested' => [['restricted', 'child']],
        'sparse nested' => [[1 => 'restricted', 2 => 'child']],
    ]);

    it('preserves edited data and lifecycle counts, then rejects revoked parent access', function (): void {
        $component = livewire(RestoredPageActions::class)
            ->mountAction('restricted')
            ->setActionData(['value' => 'edited value'])
            ->call('$refresh')
            ->assertActionDataSet(['value' => 'edited value'])
            ->assertSet('fillCount', 1)
            ->assertSet('mountCount', 1)
            ->call('mountAction', 'child')
            ->set('restriction', 'disabled')
            ->call('callMountedAction')
            ->assertNotDispatched('restored-child-called')
            ->assertSet('mountedActions', []);

        expect($component->instance()->getMountedAction())->toBeNull()
            ->and($component->instance()->getForm('mountedActionForm'))->toBeNull();
    });

    it('preserves parent edits when mounting an unavailable child', function (string $actionName): void {
        livewire(RestoredPageActions::class)
            ->mountAction('restricted')
            ->setActionData(['value' => 'edited value'])
            ->call('mountAction', $actionName)
            ->call('$refresh')
            ->assertSet('mountedActions', ['restricted'])
            ->assertActionDataSet(['value' => 'edited value'])
            ->assertSet('mountCount', 1)
            ->assertSet('fillCount', 1);
    })->with(['missing', 'unavailable']);

});

it('can call an action with arguments', function () {
    livewire(Actions::class)
        ->callAction('arguments', arguments: [
            'payload' => $payload = Str::random(),
        ])
        ->assertDispatched('arguments-called', arguments: [
            'payload' => $payload,
        ]);
});

it('can call an action and halt', function () {
    livewire(Actions::class)
        ->callAction('halt')
        ->assertDispatched('halt-called')
        ->assertActionHalted('halt');
});

it('can hide an action', function () {
    livewire(Actions::class)
        ->assertActionVisible('visible')
        ->assertActionHidden('hidden');
});

it('can disable an action', function () {
    livewire(Actions::class)
        ->assertActionEnabled('enabled')
        ->assertActionDisabled('disabled');
});

it('can have an icon', function () {
    livewire(Actions::class)
        ->assertActionHasIcon('hasIcon', 'heroicon-m-pencil-square')
        ->assertActionDoesNotHaveIcon('hasIcon', 'heroicon-m-trash');
});

it('can have a label', function () {
    livewire(Actions::class)
        ->assertActionHasLabel('hasLabel', 'My Action')
        ->assertActionDoesNotHaveLabel('hasLabel', 'My Other Action');
});

it('can have a color', function () {
    livewire(Actions::class)
        ->assertActionHasColor('hasColor', 'primary')
        ->assertActionDoesNotHaveColor('hasColor', 'gray');
});

it('can have a URL', function () {
    livewire(Actions::class)
        ->assertActionHasUrl('url', 'https://filamentphp.com')
        ->assertActionDoesNotHaveUrl('url', 'https://google.com');
});

it('can open a URL in a new tab', function () {
    livewire(Actions::class)
        ->assertActionShouldOpenUrlInNewTab('urlInNewTab')
        ->assertActionShouldNotOpenUrlInNewTab('urlNotInNewTab');
});

it('can state whether a page action exists', function () {
    livewire(Actions::class)
        ->assertActionExists('exists')
        ->assertActionDoesNotExist('doesNotExist');
});

it('can show a notification', function () {
    livewire(Actions::class)
        ->callAction('shows-notification')
        ->assertNotified();

    livewire(Actions::class)
        ->callAction('shows-notification')
        ->assertNotified('A notification');

    livewire(Actions::class)
        ->callAction('shows-notification')
        ->assertNotified(
            Notification::make()
                ->title('A notification')
                ->success()
        );
});

it('will raise an exception if a notification was not sent checking notification object', function () {
    $this->expectException('PHPUnit\Framework\ExpectationFailedException');
    $this->expectExceptionMessage('A notification was not sent');

    livewire(Actions::class)
        ->callAction('does-not-show-notification')
        ->assertNotified(
            Notification::make()
                ->title('A notification')
                ->success()
        );
});

it('will raise an exception if a notification was not sent checking notification title', function () {
    $this->expectException('PHPUnit\Framework\ExpectationFailedException');
    $this->expectExceptionMessage('A notification was not sent');

    livewire(Actions::class)
        ->callAction('does-not-show-notification')
        ->assertNotified('A notification');
});

it('can assert that a notification without an ID was sent', function () {
    livewire(Actions::class)
        ->callAction('shows-notification')
        ->assertNotified();

    livewire(Actions::class)
        ->callAction('shows-notification')
        ->assertNotified('A notification');

    livewire(Actions::class)
        ->callAction('shows-notification')
        ->assertNotified(
            Notification::make()
                ->title('A notification')
                ->success()
        );
});

it('can assert that a notification with an ID was sent', function () {
    livewire(Actions::class)
        ->callAction('shows-notification-with-id')
        ->assertNotified();

    livewire(Actions::class)
        ->callAction('shows-notification-with-id')
        ->assertNotified('A notification');

    livewire(Actions::class)
        ->callAction('shows-notification-with-id')
        ->assertNotified(
            Notification::make('notification_with_id')
                ->title('A notification')
                ->success()
        );
});

it('will raise an exception if a notification was sent checking with a different notification title', function () {
    $this->expectException('PHPUnit\Framework\ExpectationFailedException');
    $this->expectExceptionMessage('Failed asserting that two arrays are identical.');

    livewire(Actions::class)
        ->callAction('shows-notification-with-id')
        ->assertNotified(
            Notification::make()
                ->title('A different title')
                ->success()
        );
});

it('will raise an exception if a notification is not sent but a previous notification was sent', function () {
    livewire(Actions::class)
        ->callAction('shows-notification-with-id')
        ->assertNotified(
            Notification::make()
                ->title('A notification')
                ->success()
        );

    $this->expectException('PHPUnit\Framework\ExpectationFailedException');
    $this->expectExceptionMessage('A notification was not sent');

    livewire(Actions::class)
        ->callAction('does-not-show-notification')
        ->assertNotified(
            Notification::make()
                ->title('A notification')
                ->success()
        );
});

test('can assert that notifications are sent in any order', function () {
    livewire(Actions::class)
        ->callAction('two-notifications')
        ->assertNotified('Second notification');

    livewire(Actions::class)
        ->callAction('two-notifications')
        ->assertNotified('First notification');

    $this->expectException('PHPUnit\Framework\ExpectationFailedException');
    $this->expectExceptionMessage('A notification was not sent');

    livewire(Actions::class)
        ->callAction('two-notifications')
        ->assertNotified('Third notification');
});

it('will assert that a notification was not sent', function () {

    livewire(Actions::class)
        ->callAction('does-not-show-notification')
        ->assertNotNotified();

    livewire(Actions::class)
        ->callAction('shows-notification-with-id')
        ->assertNotNotified(
            Notification::make()
                ->title('An incorrect notification')
                ->success()
        );

    livewire(Actions::class)
        ->callAction('shows-notification-with-id')
        ->assertNotNotified('An incorrect notification');
});

it('rejects `assertNotNotified()` when a matching notification object was sent', function () {
    $this->expectException('PHPUnit\Framework\ExpectationFailedException');
    $this->expectExceptionMessage('The notification with the given configuration was sent');

    livewire(Actions::class)
        ->callAction('shows-notification-with-id')
        ->assertNotNotified(
            Notification::make()
                ->title('A notification')
                ->success()
        );
});

it('rejects `assertNotNotified()` when a matching notification title was sent', function () {
    $this->expectException('PHPUnit\Framework\ExpectationFailedException');
    $this->expectExceptionMessage('The notification with the given title was sent');

    livewire(Actions::class)
        ->callAction('shows-notification-with-id')
        ->assertNotNotified('A notification');
});

class RestoredPageActions extends Actions
{
    public string $restriction = '';

    public int $mountCount = 0;

    public int $fillCount = 0;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('restricted')
                ->modalDescription('Restoration secret')
                ->hidden(fn (): bool => $this->restriction === 'hidden')
                ->visible(fn (): bool => $this->restriction !== 'invisible')
                ->disabled(fn (): bool => $this->restriction === 'disabled')
                ->authorize(fn (): bool => $this->restriction !== 'unauthorized')
                ->mountUsing(function (Form $form): void {
                    $this->mountCount++;
                    $form->fill();
                })
                ->afterFormFilled(function (): void {
                    $this->fillCount++;
                })
                ->form([TextInput::make('value')])
                ->extraModalFooterActions([
                    Action::make('unavailable')->disabled(),
                    Action::make('child')
                        ->requiresConfirmation()
                        ->disabled(fn (): bool => $this->restriction === 'completed')
                        ->cancelParentActions()
                        ->action(function (): void {
                            $this->restriction = 'completed';
                            $this->dispatch('restored-child-called');
                        }),
                ]),
        ];
    }
}
