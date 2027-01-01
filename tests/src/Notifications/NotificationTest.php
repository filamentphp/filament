<?php

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Livewire\Notifications as PanelNotifications;
use Filament\Notifications\Collection;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Filament\Support\Enums\IconSize;
use Filament\Support\Icons\Heroicon;
use Filament\Tests\Fixtures\Notifications\CustomNotification;
use Filament\Tests\TestCase;
use Illuminate\Notifications\DatabaseNotification as DatabaseNotificationModel;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\AssertionFailedError;

use function Filament\Tests\livewire;

uses(TestCase::class);

describe('construction', function (): void {
    it('can create a notification with `make()` and verify `getId()`', function (): void {
        $notification = Notification::make('custom-id')->title('Test');

        expect($notification->getId())->toBe('custom-id');
    });
});

describe('inline configuration', function (): void {
    it('defaults `isInline()` to `false`', function (): void {
        expect(Notification::make('test')->isInline())->toBeFalse();
    });

    it('can mark a notification as inline using `inline()`', function (): void {
        $notification = Notification::make()->inline();

        expect($notification->isInline())->toBeTrue();
    });

    it('can unset inline using `inline(false)`', function (): void {
        $notification = Notification::make()->inline()->inline(false);

        expect($notification->isInline())->toBeFalse();
    });
});

describe('rendering', function (): void {
    it('can render', function (): void {
        livewire(Notifications::class)
            ->assertSeeHtml('notifications');
    });

    it('can render with a string enum `iconSize()`', function (): void {
        $html = Notification::make()
            ->icon(Heroicon::Check)
            ->iconSize('lg')
            ->toHtml();

        expect($html)->toContain('fi-size-lg');
    });
});

describe('delivery', function (): void {
    it('can send notifications', function (): void {
        Notification::assertNotNotified();

        $notification = Notification::make('saved')
            ->actions([
                Action::make('view')
                    ->label('View record')
                    ->url('/records/1', shouldOpenInNewTab: true)
                    ->close(),
            ])
            ->title('Saved')
            ->body('The record has been saved.')
            ->success()
            ->persistent()
            ->send();

        app(NotificationMailbox::class)->flush();

        $component = livewire(Notifications::class)
            ->dispatch('notificationsSent')
            ->assertCount('notifications', 1);

        expect($component->get('notifications')->first()->toArray())->toBe($notification->toArray());

        livewire(Notifications::class)->dispatch('notificationsSent')->assertCount('notifications', 0);
    });

    it('can pull notifications through the inherited panel component', function (): void {
        $mailbox = Mockery::mock(NotificationMailbox::class);
        $mailbox->shouldReceive('pull')->once()->with([])->andReturn([]);
        $mailbox->shouldReceive('initializeScope')->andReturnNull();
        $mailbox->shouldReceive('hasPendingNotifications')->andReturnFalse();
        $mailbox->shouldReceive('hasPublishedNotifications')->andReturnFalse();
        app()->instance(NotificationMailbox::class, $mailbox);

        livewire(PanelNotifications::class)
            ->call('pullNotifications', [])
            ->assertHasNoErrors();
    });

    it('rejects oversized batch lists before validation', function (string $method): void {
        $component = livewire(Notifications::class);

        $this->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => json_encode($component->snapshot),
                'updates' => [],
                'calls' => [[
                    'method' => $method,
                    'params' => [array_fill(0, 51, str_repeat('a', 40))],
                ]],
            ]],
        ], ['X-Livewire' => 'true'])->assertStatus(419);
    })->with(['pullNotifications', 'pullNotificationsFromSession']);

    it('rejects non-string batch identifiers before validation', function (string $method): void {
        $component = livewire(Notifications::class);

        $this->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => json_encode($component->snapshot),
                'updates' => [],
                'calls' => [[
                    'method' => $method,
                    'params' => [[str_repeat('a', 40), []]],
                ]],
            ]],
        ], ['X-Livewire' => 'true'])->assertStatus(419);
    })->with(['pullNotifications', 'pullNotificationsFromSession']);

    it('bounds repeated notification pulls across one request', function (string $method): void {
        // Let Filament's 50-pull budget reject the last call, not Livewire's transport limit.
        config()->set('livewire.payload.max_calls', 51);

        $component = livewire(Notifications::class);
        $mailbox = Mockery::mock(NotificationMailbox::class);
        $mailbox->shouldReceive('pull')->times(50)->andReturn([]);
        $mailbox->shouldReceive('initializeScope')->andReturnNull();
        $mailbox->shouldReceive('hasPendingNotifications')->andReturnFalse();
        $mailbox->shouldReceive('hasPublishedNotifications')->andReturnFalse();
        app()->instance(NotificationMailbox::class, $mailbox);

        $calls = array_map(
            static fn (int $index): array => [
                'method' => $method,
                'params' => [[str_pad(dechex($index), 40, '0', STR_PAD_LEFT)]],
            ],
            range(1, 51),
        );

        $this->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => json_encode($component->snapshot),
                'updates' => [],
                'calls' => $calls,
            ]],
        ], ['X-Livewire' => 'true'])->assertStatus(419);
    })->with(['pullNotifications', 'pullNotificationsFromSession']);

    it('shares the notification pull allowance across components in one request', function (string $method): void {
        $firstComponent = livewire(Notifications::class);
        $secondComponent = livewire(Notifications::class);
        $mailbox = Mockery::mock(NotificationMailbox::class);
        $mailbox->shouldReceive('pull')->once()->andReturn([]);
        $mailbox->shouldReceive('initializeScope')->andReturnNull();
        $mailbox->shouldReceive('hasPendingNotifications')->andReturnFalse();
        $mailbox->shouldReceive('hasPublishedNotifications')->andReturnFalse();
        app()->instance(NotificationMailbox::class, $mailbox);

        $this->postJson(Livewire::getUpdateUri(), [
            'components' => [
                [
                    'snapshot' => json_encode($firstComponent->snapshot),
                    'updates' => [],
                    'calls' => [[
                        'method' => $method,
                        'params' => [array_fill(0, 25, str_repeat('a', 40))],
                    ]],
                ],
                [
                    'snapshot' => json_encode($secondComponent->snapshot),
                    'updates' => [],
                    'calls' => [[
                        'method' => $method,
                        'params' => [array_fill(0, 26, str_repeat('b', 40))],
                    ]],
                ],
            ],
        ], ['X-Livewire' => 'true'])->assertStatus(419);
    })->with(['pullNotifications', 'pullNotificationsFromSession']);

    it('counts empty notification pulls against the request allowance', function (string $method): void {
        // Let Filament's 50-pull budget reject the last call, not Livewire's transport limit.
        config()->set('livewire.payload.max_calls', 51);

        $component = livewire(Notifications::class);
        $mailbox = Mockery::mock(NotificationMailbox::class);
        $mailbox->shouldReceive('pull')->times(50)->andReturn([]);
        $mailbox->shouldReceive('initializeScope')->andReturnNull();
        $mailbox->shouldReceive('hasPendingNotifications')->andReturnFalse();
        $mailbox->shouldReceive('hasPublishedNotifications')->andReturnFalse();
        app()->instance(NotificationMailbox::class, $mailbox);

        $this->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => json_encode($component->snapshot),
                'updates' => [],
                'calls' => array_fill(0, 51, [
                    'method' => $method,
                    'params' => [[]],
                ]),
            ]],
        ], ['X-Livewire' => 'true'])->assertStatus(419);
    })->with(['pullNotifications', 'pullNotificationsFromSession']);

    it('accepts the maximum notification pull allowance', function (string $method): void {
        $component = livewire(Notifications::class);
        $mailbox = Mockery::mock(NotificationMailbox::class);
        $mailbox->shouldReceive('pull')->once()->andReturn([]);
        $mailbox->shouldReceive('initializeScope')->andReturnNull();
        $mailbox->shouldReceive('hasPendingNotifications')->andReturnFalse();
        $mailbox->shouldReceive('hasPublishedNotifications')->andReturnFalse();
        app()->instance(NotificationMailbox::class, $mailbox);

        $this->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => json_encode($component->snapshot),
                'updates' => [],
                'calls' => [[
                    'method' => $method,
                    'params' => [array_map(
                        static fn (int $index): string => str_pad(dechex($index), 40, '0', STR_PAD_LEFT),
                        range(1, 50),
                    )],
                ]],
            ]],
        ], ['X-Livewire' => 'true'])->assertOk();
    })->with(['pullNotifications', 'pullNotificationsFromSession']);

    it('bounds notification restoration across mixed calls in one request', function (): void {
        $component = livewire(Notifications::class);
        $largePayload = Notification::make('large')
            ->actions(array_map(
                static fn (int $index): Action => Action::make("action-{$index}"),
                range(1, 49),
            ))
            ->toArray();
        $broadcastPayload = [
            ...$largePayload,
            'id' => 'broadcast',
            'format' => 'filament',
        ];

        $this->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => json_encode($component->snapshot),
                'updates' => [],
                'calls' => [
                    ['method' => 'pushNotificationFromEvent', 'params' => [$largePayload]],
                    ['method' => 'handleBroadcastNotification', 'params' => [$broadcastPayload]],
                    ['method' => 'pushNotificationFromEvent', 'params' => [Notification::make('over-limit')->toArray()]],
                ],
            ]],
        ], ['X-Livewire' => 'true'])->assertStatus(419);
    });

    it('renders notification restoration at the aggregate request limit', function (): void {
        $component = livewire(Notifications::class);
        $firstPayload = Notification::make('first')
            ->actions(array_map(
                static fn (int $index): Action => Action::make("first-action-{$index}"),
                range(1, 49),
            ))
            ->toArray();
        $secondPayload = Notification::make('second')
            ->actions(array_map(
                static fn (int $index): Action => Action::make("second-action-{$index}"),
                range(1, 49),
            ))
            ->toArray();

        $this->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => json_encode($component->snapshot),
                'updates' => [],
                'calls' => [
                    ['method' => 'pushNotificationFromEvent', 'params' => [$firstPayload]],
                    ['method' => 'pushNotificationFromEvent', 'params' => [$secondPayload]],
                ],
            ]],
        ], ['X-Livewire' => 'true'])->assertOk();
    });

    it('shares the notification restoration allowance across components in one request', function (): void {
        $firstComponent = livewire(Notifications::class);
        $secondComponent = livewire(Notifications::class);
        $payload = Notification::make('shared-budget')
            ->actions(array_map(
                static fn (int $index): Action => Action::make("action-{$index}"),
                range(1, 59),
            ))
            ->toArray();

        $this->postJson(Livewire::getUpdateUri(), [
            'components' => array_map(
                static fn (Testable $component): array => [
                    'snapshot' => json_encode($component->snapshot),
                    'updates' => [],
                    'calls' => [[
                        'method' => 'pushNotificationFromEvent',
                        'params' => [$payload],
                    ]],
                ],
                [$firstComponent, $secondComponent],
            ),
        ], ['X-Livewire' => 'true'])->assertStatus(419);
    });

    it('resets the notification restoration allowance between requests', function (): void {
        $payload = Notification::make('request-limit')
            ->actions(array_map(
                static fn (int $index): Action => Action::make("action-{$index}"),
                range(1, 99),
            ))
            ->toArray();

        for ($requestNumber = 1; $requestNumber <= 2; $requestNumber++) {
            $component = livewire(Notifications::class);

            $this->postJson(Livewire::getUpdateUri(), [
                'components' => [[
                    'snapshot' => json_encode($component->snapshot),
                    'updates' => [],
                    'calls' => [[
                        'method' => 'pushNotificationFromEvent',
                        'params' => [$payload],
                    ]],
                ]],
            ], ['X-Livewire' => 'true'])->assertOk();
        }
    });

    it('does not spend the restoration allowance on ignored broadcasts', function (): void {
        $component = livewire(Notifications::class);
        $ignoredPayload = Notification::make('ignored')
            ->actions(array_map(
                static fn (int $index): Action => Action::make("ignored-action-{$index}"),
                range(1, 100),
            ))
            ->toArray();
        $acceptedPayload = Notification::make('accepted')
            ->actions(array_map(
                static fn (int $index): Action => Action::make("accepted-action-{$index}"),
                range(1, 99),
            ))
            ->toArray();

        $this->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => json_encode($component->snapshot),
                'updates' => [],
                'calls' => [
                    ['method' => 'handleBroadcastNotification', 'params' => [$ignoredPayload]],
                    ['method' => 'pushNotificationFromEvent', 'params' => [$acceptedPayload]],
                ],
            ]],
        ], ['X-Livewire' => 'true'])->assertOk();
    });

    it('keeps trusted delivery within the next signed snapshot hydration limit', function (): void {
        $component = livewire(Notifications::class);
        $untrustedPayload = Notification::make('untrusted')
            ->actions(array_map(
                static fn (int $index): Action => Action::make("action-{$index}"),
                range(1, 99),
            ))
            ->toArray();

        Notification::make('trusted')->title('Trusted notification')->send();
        app(NotificationMailbox::class)->flush();

        $response = $this->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => json_encode($component->snapshot),
                'updates' => [],
                'calls' => [
                    ['method' => 'pushNotificationFromEvent', 'params' => [$untrustedPayload]],
                    ['method' => 'pullNotifications', 'params' => [[]]],
                ],
            ]],
        ], ['X-Livewire' => 'true'])->assertOk();

        $snapshot = json_decode($response->json('components.0.snapshot'), associative: true, flags: JSON_THROW_ON_ERROR);
        $notifications = $snapshot['data']['notifications'][0];

        expect(array_keys($notifications))->toBe(['trusted']);

        $this->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => json_encode($snapshot),
                'updates' => [],
                'calls' => [],
            ]],
        ], ['X-Livewire' => 'true'])->assertOk();
    });

    it('can replace and close notifications by ID after budget eviction', function (array $ids): void {
        $component = livewire(Notifications::class);

        foreach ($ids as $id) {
            Notification::make($id)
                ->title("Original {$id}")
                ->persistent()
                ->actions(array_map(
                    static fn (int $index): Action => Action::make("action-{$index}")->url('/jobs'),
                    range(1, 39),
                ))
                ->send();
        }

        app(NotificationMailbox::class)->flush();
        $component->dispatch('notificationsSent');

        expect($component->instance()->notifications->map->getId()->values()->all())
            ->toBe([$ids[1], $ids[2]]);

        Notification::make($ids[1])->title('Replacement')->persistent()->send();
        app(NotificationMailbox::class)->flush();
        $component->dispatch('notificationsSent');

        expect($component->instance()->notifications->map->getId()->values()->all())
            ->toBe([$ids[2], $ids[1]]);

        $component
            ->assertSee('Replacement')
            ->assertDontSee("Original {$ids[1]}")
            ->dispatch('notificationClosed', id: $ids[2]);

        expect($component->instance()->notifications->map->getId()->values()->all())
            ->toBe([$ids[1]]);

        $component->dispatch('notificationClosed', id: $ids[1]);

        expect($component->instance()->notifications)->toBeEmpty();
    })->with([
        'numeric IDs' => [['100', '200', '300']],
        'zero oldest ID' => [['0', '-1', '200']],
        'negative oldest ID' => [['-1', '0', '200']],
        'mixed IDs' => [['oldest', '200', 'newest']],
        'UUID IDs' => [[
            'ed5ec08d-136e-4ea6-8e8d-51eb9d3c5a01',
            'ed5ec08d-136e-4ea6-8e8d-51eb9d3c5a02',
            'ed5ec08d-136e-4ea6-8e8d-51eb9d3c5a03',
        ]],
    ]);

    it('discards individually oversized trusted notifications without invalidating the signed snapshot', function (): void {
        Notification::make('too-many-actions')
            ->actions(array_map(
                static fn (int $index): Action => Action::make("action-{$index}"),
                range(1, 100),
            ))
            ->send();

        $nestedActions = [Action::make('nested-leaf')];

        foreach (range(1, 11) as $depth) {
            $nestedActions = [ActionGroup::make($nestedActions)];
        }

        Notification::make('too-deep')
            ->actions($nestedActions)
            ->send();

        Notification::make('valid')->send();
        app(NotificationMailbox::class)->flush();

        $component = livewire(Notifications::class);
        $response = $this->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => json_encode($component->snapshot),
                'updates' => [],
                'calls' => [[
                    'method' => 'pullNotifications',
                    'params' => [[]],
                ]],
            ]],
        ], ['X-Livewire' => 'true'])->assertOk();

        $snapshot = json_decode($response->json('components.0.snapshot'), associative: true, flags: JSON_THROW_ON_ERROR);
        $notifications = $snapshot['data']['notifications'][0];

        expect(array_keys($notifications))->toBe(['valid']);

        $this->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => json_encode($snapshot),
                'updates' => [],
                'calls' => [],
            ]],
        ], ['X-Livewire' => 'true'])->assertOk();
    });

    it('keeps shared `Notification::fromArray()` deserialization unrestricted', function (): void {
        $payload = Notification::make('trusted-deserialization')
            ->actions(array_map(
                static fn (int $index): Action => Action::make("action-{$index}"),
                range(1, 100),
            ))
            ->toArray();

        expect(Notification::fromArray($payload)->getActions())->toHaveCount(100);
    });

    it('can close notifications', function (): void {
        ($notification = Notification::make())->send();

        app(NotificationMailbox::class)->flush();

        $component = livewire(Notifications::class);

        $component
            ->dispatch('notificationsSent')
            ->dispatch('notificationClosed', id: $notification->getId());

        expect($component->instance()->notifications)
            ->toBeInstanceOf(Collection::class)
            ->toHaveCount(0);
    });
});

it('does not add toast dismissal behavior to inline notifications', function (): void {
    $html = Notification::make()
        ->inline()
        ->actions([
            Action::make('dismiss')->close(),
        ])
        ->toEmbeddedHtml();

    expect($html)
        ->not->toContain('dismiss-notification')
        ->not->toContain('x-on:keydown.escape')
        ->toContain('x-on:click="close()"');
});

describe('notification assertions', function (): void {
    it('matches the correct notification with `assertNotified()` when multiple notifications are sent', function (): void {
        Notification::make()->title('First')->body('First body')->send();
        Notification::make()->title('Second')->body('Second body')->send();

        // The matching notification is NOT the first one sent.
        Notification::assertNotified(
            Notification::make()->title('Second')->body('Second body'),
        );
    });

    it('fails `assertNotified()` when no sent notification matches the given instance', function (): void {
        Notification::make()->title('First')->body('First body')->send();
        Notification::make()->title('Second')->body('Second body')->send();

        expect(fn () => Notification::assertNotified(
            Notification::make()->title('Third')->body('Third body'),
        ))->toThrow(AssertionFailedError::class);
    });

    it('fails `assertNotNotified()` when a matching notification was sent but was not first', function (): void {
        Notification::make()->title('First')->body('First body')->send();
        Notification::make()->title('Second')->body('Second body')->send();

        // `Second` WAS sent (just not first), so asserting it was not notified must fail.
        expect(fn () => Notification::assertNotNotified(
            Notification::make()->title('Second')->body('Second body'),
        ))->toThrow(AssertionFailedError::class);
    });

    it('passes `assertNotNotified()` when the given instance was genuinely not sent', function (): void {
        Notification::make()->title('First')->body('First body')->send();
        Notification::make()->title('Second')->body('Second body')->send();

        Notification::assertNotNotified(
            Notification::make()->title('Third')->body('Third body'),
        );
    });
});

describe('events', function (): void {
    $getLastNotificationAction = static function (): Action {
        app(NotificationMailbox::class)->flush();

        return livewire(Notifications::class)->dispatch('notificationsSent')->get('notifications')->first()->getActions()[0];
    };

    it('can dispatch an event using `dispatch()`', function () use ($getLastNotificationAction): void {
        $action = Action::make('action')->dispatch('an_event');
        expect($action->getLivewireClickHandler())->toBe("\$dispatch('an_event')");

        $notification = Notification::make()->actions([$action])->send();
        expect($getLastNotificationAction()->getLivewireClickHandler())->toBe("\$dispatch('an_event')");

        $action = Action::make('action')->dispatch('an_event', ['data']);
        expect($action->getLivewireClickHandler())->toBe("\$dispatch('an_event', JSON.parse('[\\u0022data\\u0022]'))");

        $notification = Notification::make()->actions([$action])->send();
        expect($getLastNotificationAction()->getLivewireClickHandler())->toBe("\$dispatch('an_event', JSON.parse('[\\u0022data\\u0022]'))");
    });

    it('can dispatch an event to itself using `dispatchSelf()`', function () use ($getLastNotificationAction): void {
        $action = Action::make('action')->dispatchSelf('an_event');
        expect($action->getLivewireClickHandler())->toBe("\$dispatchSelf('an_event')");

        $notification = Notification::make()->actions([$action])->send();
        expect($getLastNotificationAction()->getLivewireClickHandler())->toBe("\$dispatchSelf('an_event')");

        $action = Action::make('action')->dispatchSelf('an_event', ['data']);
        expect($action->getLivewireClickHandler())->toBe("\$dispatchSelf('an_event', JSON.parse('[\\u0022data\\u0022]'))");

        $notification = Notification::make()->actions([$action])->send();
        expect($getLastNotificationAction()->getLivewireClickHandler())->toBe("\$dispatchSelf('an_event', JSON.parse('[\\u0022data\\u0022]'))");
    });

    it('can dispatch an event to a component using `dispatchTo()`', function () use ($getLastNotificationAction): void {
        $action = Action::make('action')->dispatchTo('a_component', 'an_event');
        expect($action->getLivewireClickHandler())->toBe("\$dispatchTo('a_component', 'an_event')");

        $notification = Notification::make()->actions([$action])->send();
        expect($getLastNotificationAction()->getLivewireClickHandler())->toBe("\$dispatchTo('a_component', 'an_event')");

        $action = Action::make('action')->dispatchTo('a_component', 'an_event', ['data']);
        expect($action->getLivewireClickHandler())->toBe("\$dispatchTo('a_component', 'an_event', JSON.parse('[\\u0022data\\u0022]'))");

        $notification = Notification::make()->actions([$action])->send();
        expect($getLastNotificationAction()->getLivewireClickHandler())->toBe("\$dispatchTo('a_component', 'an_event', JSON.parse('[\\u0022data\\u0022]'))");
    });
});

it('can bind custom notification object', function (): void {
    app()->bind(Notification::class, CustomNotification::class);

    $notification = Notification::make();

    expect($notification)
        ->toBeInstanceOf(CustomNotification::class);
});

it('can resolve custom notification object from data', function (): void {
    app()->bind(Notification::class, CustomNotification::class);

    Notification::make()
        ->size($size = 'lg')
        ->body($body = Str::random())
        ->title($title = Str::random())
        ->send();

    app(NotificationMailbox::class)->flush();

    $component = livewire(Notifications::class);

    $component
        ->dispatch('notificationsSent');

    $notification = $component->instance()->notifications->first();

    expect($notification)
        ->toBeInstanceOf(CustomNotification::class)
        ->getSize()->toBe($size);
});

it('does not apply an unsafe view when restoring via `fromArray()`', function (): void {
    $notification = Notification::make();
    $array = $notification->toArray();

    // A view not in `safeViews` must not be applied
    $restored = Notification::fromArray([...$array, 'view' => 'notifications::not-safe']);

    expect($restored->hasView())->toBeFalse();
});

it('can accumulate safe views across multiple calls to `safeViews()`', function (): void {
    Notification::configureUsing(
        static fn (Notification $notification): Notification => $notification
            ->safeViews('notifications::first')
            ->safeViews(['notifications::second']),
        during: static function (): void {
            foreach (['notifications::first', 'notifications::second'] as $view) {
                expect(Notification::fromArray(['view' => $view])->getView())->toBe($view);
            }

            expect(Notification::fromArray(['view' => 'notifications::not-safe'])->hasView())->toBeFalse();
        },
    );
});

describe('serialization', function (): void {
    it('serializes default and configured scalable icon sizes via `toArray()`', function (): void {
        $defaultSizeNotification = Notification::make()
            ->icon(Heroicon::Bell);
        $smallNotification = Notification::make()
            ->icon(Heroicon::Bell)
            ->iconSize('sm');
        $customSizeNotification = Notification::make()
            ->icon(Heroicon::Bell)
            ->iconSize('custom');

        expect($defaultSizeNotification->toArray())
            ->icon->toBe('heroicon-s-bell')
            ->iconSize->toBeNull()
            ->and($smallNotification->toArray())
            ->icon->toBe('heroicon-c-bell')
            ->iconSize->toBe(IconSize::Small)
            ->and($customSizeNotification->toArray())
            ->icon->toBe('heroicon-s-bell')
            ->iconSize->toBe('custom');
    });

    it('does not serialize or render hidden actions', function (): void {
        $notification = Notification::make()
            ->title('Saved')
            ->actions([
                Action::make('hidden')->url('https://example.com/hidden')->hidden(),
                Action::make('invisible')->url('https://example.com/invisible')->visible(false),
                Action::make('unauthorized')->url('https://example.com/unauthorized')->authorize(false),
                ActionGroup::make([Action::make('hiddenGroup')->url('https://example.com/hidden-group')])->hidden(),
                ActionGroup::make([
                    Action::make('groupedHidden')->url('https://example.com/grouped-hidden')->hidden(),
                    Action::make('grouped')->url('https://example.com/grouped'),
                ]),
                Action::make('visible')->url('https://example.com/visible'),
            ]);

        $array = $notification->toArray();

        expect($array['actions'])->toHaveCount(2)
            ->and(array_keys($array['actions']))->toBe([0, 1])
            ->and($array['actions'][0]['actions'])->toHaveCount(1)
            ->and($array['actions'][0]['actions'][0]['name'])->toBe('grouped')
            ->and($array['actions'][1]['name'])->toBe('visible')
            ->and(json_encode($array))->not->toContain('hidden')
            ->not->toContain('invisible')
            ->not->toContain('unauthorized')
            ->and(json_encode($notification->toBroadcast()->data))->not->toContain('example.com/hidden')
            ->and($notification->toHtml())->toContain('example.com/visible')
            ->not->toContain('example.com/hidden')
            ->not->toContain('example.com/invisible')
            ->not->toContain('example.com/unauthorized');
    });

    it('restores notification icon sizes via `fromArray()`', function (): void {
        $notification = Notification::make()
            ->icon(Heroicon::Bell)
            ->iconSize(IconSize::Small);

        $restoredNotification = Notification::fromArray($notification->toArray());

        expect($restoredNotification)
            ->getIcon()->toBe('heroicon-c-bell')
            ->getIconSize()->toBe(IconSize::Small);
    });

    it('restores old notification payloads without an `iconSize` field', function (): void {
        $payload = Notification::make()
            ->icon(Heroicon::Bell)
            ->toArray();

        unset($payload['iconSize']);

        $restoredNotification = Notification::fromArray($payload);

        expect($restoredNotification)
            ->getIcon()->toBe('heroicon-s-bell')
            ->getIconSize()->toBeNull();
    });

    it('preserves a lazy default icon size when restoring old notification payloads', function (): void {
        $restoredNotification = NotificationWithLazyIconSize::fromArray([
            'title' => 'Important',
        ]);

        expect($restoredNotification->getIconSize())->toBe(IconSize::Large);
    });

    it('preserves notification icon sizes through delivery', function (): void {
        Notification::make()
            ->icon(Heroicon::Bell)
            ->iconSize(IconSize::Small)
            ->send();

        app(NotificationMailbox::class)->flush();

        $notificationsComponent = livewire(Notifications::class)->dispatch('notificationsSent');
        $restoredNotification = $notificationsComponent->instance()->notifications->first();

        expect($restoredNotification)
            ->getIcon()->toBe('heroicon-c-bell')
            ->getIconSize()->toBe(IconSize::Small);
    });

    it('preserves notification icon sizes through broadcast messages', function (): void {
        $broadcastNotification = Notification::make()
            ->icon(Heroicon::Bell)
            ->iconSize(IconSize::Small)
            ->toBroadcast();
        $payload = json_decode(
            json_encode($broadcastNotification->toBroadcast(null)->data, JSON_THROW_ON_ERROR),
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        );

        $notificationsComponent = livewire(Notifications::class)
            ->call('handleBroadcastNotification', $payload);
        $restoredNotification = $notificationsComponent->instance()->notifications->first();

        expect($restoredNotification)
            ->getIcon()->toBe('heroicon-c-bell')
            ->getIconSize()->toBe(IconSize::Small);
    });

    it('preserves notification icon sizes through database messages', function (): void {
        $payload = Notification::make()
            ->icon(Heroicon::Bell)
            ->iconSize(IconSize::Small)
            ->toDatabase()
            ->toDatabase(null);
        $databaseNotification = new DatabaseNotificationModel;
        $databaseNotification->setRawAttributes([
            'id' => 'notification-id',
            'data' => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);

        $restoredNotification = Notification::fromDatabase($databaseNotification);

        expect($restoredNotification)
            ->getId()->toBe('notification-id')
            ->getIcon()->toBe('heroicon-c-bell')
            ->getIconSize()->toBe(IconSize::Small);
    });

    it('serializes simple notification via `toArray()`', function (): void {
        $notification = Notification::make('test-id')
            ->title('Test Title')
            ->body('Test Body')
            ->icon('heroicon-o-bell')
            ->iconColor('success')
            ->color('primary')
            ->duration(5000);

        expect($notification->toArray())
            ->toMatchSnapshot();
    });

    it('serializes notification with string icon via `toArray()`', function (): void {
        $notification = Notification::make('test-id')
            ->title('Test Title')
            ->icon('heroicon-o-check-circle');

        expect($notification->toArray())
            ->toMatchSnapshot();
    });

    it('serializes notification with `Heroicon` enum via `toArray()`', function (): void {
        $notification = Notification::make('test-id')
            ->title('Test Title')
            ->icon(Heroicon::CheckCircle);

        expect($notification->toArray())
            ->toMatchSnapshot();
    });

    it('serializes notification with outlined `Heroicon` enum via `toArray()`', function (): void {
        $notification = Notification::make('test-id')
            ->title('Test Title')
            ->icon(Heroicon::OutlinedCheckCircle);

        expect($notification->toArray())
            ->toMatchSnapshot();
    });

    it('serializes notification with action containing `Heroicon` enum via `toArray()`', function (): void {
        $notification = Notification::make('test-id')
            ->title('Test Title')
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon(Heroicon::Eye)
                    ->color('primary'),
            ]);

        expect($notification->toArray())
            ->toMatchSnapshot();
    });

    it('serializes notification with action containing outlined `Heroicon` enum via `toArray()`', function (): void {
        $notification = Notification::make('test-id')
            ->title('Test Title')
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon(Heroicon::OutlinedEye)
                    ->color('primary'),
            ]);

        expect($notification->toArray())
            ->toMatchSnapshot();
    });

    it('serializes notification with action containing `Heroicon` enum and icon size via `toArray()`', function (): void {
        $notification = Notification::make('test-id')
            ->title('Test Title')
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon(Heroicon::Eye)
                    ->iconSize(IconSize::Small),
            ]);

        expect($notification->toArray())
            ->toMatchSnapshot();
    });

    it('serializes notification with multiple actions via `toArray()`', function (): void {
        $notification = Notification::make('test-id')
            ->title('Test Title')
            ->body('Test Body')
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon(Heroicon::Eye)
                    ->url('/view'),
                Action::make('edit')
                    ->label('Edit')
                    ->icon(Heroicon::Pencil)
                    ->url('/edit'),
                Action::make('delete')
                    ->label('Delete')
                    ->icon(Heroicon::Trash)
                    ->color('danger'),
            ]);

        expect($notification->toArray())
            ->toMatchSnapshot();
    });

    it('serializes notification via `getDatabaseMessage()`', function (): void {
        $notification = Notification::make('test-id')
            ->title('Test Title')
            ->body('Test Body')
            ->icon(Heroicon::Bell)
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon(Heroicon::Eye),
            ]);

        expect($notification->getDatabaseMessage())
            ->toMatchSnapshot();
    });

    it('roundtrips notification via `toArray()` and `fromArray()`', function (): void {
        $notification = Notification::make('test-id')
            ->title('Test Title')
            ->body('Test Body')
            ->icon('heroicon-o-bell')
            ->iconColor('success')
            ->color('primary')
            ->duration(5000);

        $array = $notification->toArray();
        $restored = Notification::fromArray($array);
        $restoredArray = $restored->toArray();

        expect($restoredArray)->toBe($array);
    });

    it('roundtrips notification with actions via `toArray()` and `fromArray()`', function (): void {
        $notification = Notification::make('test-id')
            ->title('Test Title')
            ->body('Test Body')
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon('heroicon-o-eye')
                    ->color('primary')
                    ->url('/view'),
                Action::make('delete')
                    ->label('Delete')
                    ->icon('heroicon-o-trash')
                    ->color('danger'),
            ]);

        $array = $notification->toArray();
        $restored = Notification::fromArray($array);
        $restoredArray = $restored->toArray();

        expect($restoredArray)->toBe($array);
    });

    it('keeps the badge and label visibility of actions via `toArray()` and `fromArray()`', function (): void {
        $notification = Notification::make('test-id')
            ->title('Test Title')
            ->actions([
                Action::make('view')
                    ->badge(static fn (): string => '5')
                    ->badgeColor(static fn (?string $badge): string => $badge === '5' ? 'danger' : 'gray')
                    ->hiddenLabel()
                    ->labeledFrom('md'),
                ActionGroup::make([Action::make('delete')])
                    ->badge('3')
                    ->badgeColor('warning')
                    ->hiddenLabel()
                    ->labeledFrom('lg'),
            ]);

        [$action, $actionGroup] = Notification::fromArray($notification->toArray())->getActions();

        expect($action)
            ->getBadge()->toBe('5')
            ->getBadgeColor()->toBe('danger')
            ->isLabelHidden()->toBeTrue()
            ->getLabeledFromBreakpoint()->toBe('md');

        expect($actionGroup)
            ->getBadge()->toBe('3')
            ->getBadgeColor()->toBe('warning')
            ->isLabelHidden()->toBeTrue()
            ->getLabeledFromBreakpoint()->toBe('lg');
    });

    it('does not resolve the badge color of actions without a badge via `toArray()`', function (): void {
        $notification = Notification::make('test-id')
            ->actions([
                Action::make('view')
                    ->badgeColor(static fn (string $badge): string => $badge),
                ActionGroup::make([Action::make('delete')])
                    ->badgeColor(static fn (string $badge): string => $badge),
            ]);

        [$action, $actionGroup] = $notification->toArray()['actions'];

        expect($action['badgeColor'])->toBeNull();
        expect($actionGroup['badgeColor'])->toBeNull();
    });

    it('restores actions stored without badge and label visibility data', function (): void {
        $payload = Notification::make('test-id')
            ->actions([Action::make('view')])
            ->toArray();

        unset(
            $payload['actions'][0]['badge'],
            $payload['actions'][0]['badgeColor'],
            $payload['actions'][0]['isLabelHidden'],
            $payload['actions'][0]['labeledFromBreakpoint'],
        );

        expect(Notification::fromArray($payload)->getActions()[0])
            ->hasBadge()->toBeFalse()
            ->getBadgeColor()->toBeNull()
            ->isLabelHidden()->toBeFalse()
            ->hasLabeledFromBreakpoint()->toBeFalse();
    });

    it('roundtrips notification with `Heroicon` enum via `toArray()` and `fromArray()`', function (): void {
        $notification = Notification::make('test-id')
            ->title('Test Title')
            ->icon(Heroicon::Bell);

        $array = $notification->toArray();
        $restored = Notification::fromArray($array);
        $restoredArray = $restored->toArray();

        expect($restoredArray)->toBe($array);
    });

    it('roundtrips notification with action containing `Heroicon` enum via `toArray()` and `fromArray()`', function (): void {
        $notification = Notification::make('test-id')
            ->title('Test Title')
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon(Heroicon::Eye),
            ]);

        $array = $notification->toArray();
        $restored = Notification::fromArray($array);
        $restoredArray = $restored->toArray();

        expect($restoredArray)->toBe($array);
    });

    it('roundtrips notification via `getDatabaseMessage()` and `fromArray()`', function (): void {
        $notification = Notification::make('test-id')
            ->title('Test Title')
            ->body('Test Body')
            ->icon(Heroicon::Bell)
            ->actions([
                Action::make('view')
                    ->label('View')
                    ->icon(Heroicon::Eye),
            ]);

        $databaseMessage = $notification->getDatabaseMessage();
        $restored = Notification::fromArray($databaseMessage);
        $restoredMessage = $restored->getDatabaseMessage();

        expect($restoredMessage)->toBe($databaseMessage);
    });
});

it('returns fluent `$this` from `send()`', function (): void {
    $notification = Notification::make('test')
        ->title('Test');

    $result = $notification->send();

    expect($result)->toBe($notification);
});

class NotificationWithLazyIconSize extends Notification
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->iconSize(fn (): IconSize => $this->getTitle() === 'Important' ? IconSize::Large : IconSize::Small);
    }
}
