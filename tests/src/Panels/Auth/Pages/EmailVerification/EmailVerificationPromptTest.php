<?php

use Filament\Auth\Notifications\VerifyEmail;
use Filament\Auth\Pages\EmailVerification\EmailVerificationPrompt;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Livewire\DatabaseNotifications;
use Filament\Livewire\SimpleUserMenu;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\Fixtures\Pages\Settings;
use Filament\Tests\TestCase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

use function Filament\Tests\livewire;

uses(TestCase::class);

it('can render page', function (): void {
    $userToVerify = User::factory()->create([
        'email_verified_at' => null,
    ]);

    $this->actingAs($userToVerify);

    expect(Filament::getEmailVerificationPromptUrl())->toEndWith('/email-verification/prompt');

    $this->get(Filament::getEmailVerificationPromptUrl())
        ->assertSuccessful();
});

it('can render page with a custom slug', function (): void {
    Filament::setCurrentPanel('slugs');

    expect(Filament::getEmailVerificationPromptUrl())->toEndWith('/email-verification-test/prompt-test');

    $userToVerify = User::factory()->create([
        'email_verified_at' => null,
    ]);

    $this->actingAs($userToVerify);

    $this->get(Filament::getEmailVerificationPromptUrl())
        ->assertSuccessful();
});

it('does not render database notifications', function (): void {
    Filament::getCurrentOrDefaultPanel()->databaseNotifications();

    $this->actingAs(User::factory()->create([
        'email_verified_at' => null,
    ]));

    $this->get(Filament::getEmailVerificationPromptUrl())
        ->assertSuccessful()
        ->assertSeeLivewire(SimpleUserMenu::class)
        ->assertDontSeeLivewire(DatabaseNotifications::class);
});

it('can resend notification', function (): void {
    Notification::fake();

    $userToVerify = User::factory()->create([
        'email_verified_at' => null,
    ]);

    $this->actingAs($userToVerify);

    livewire(EmailVerificationPrompt::class)
        ->callAction('resendNotification')
        ->assertNotified();

    Notification::assertSentTo($userToVerify, VerifyEmail::class);
});

it('does not send a queued notification after the mail recipient changes', function (): void {
    config()->set('mail.default', 'array');

    Queue::fake();

    $userToVerify = User::factory()->create([
        'email_verified_at' => null,
    ]);

    $this->actingAs($userToVerify);

    livewire(EmailVerificationPrompt::class)
        ->callAction('resendNotification')
        ->assertNotified();

    $queuedNotification = Queue::pushed(SendQueuedNotifications::class)->sole();
    $serializedNotification = serialize($queuedNotification);

    $userToVerify->updateQuietly([
        'email' => 'changed@example.com',
    ]);

    unserialize($serializedNotification)->handle(app(ChannelManager::class));

    expect(app('mailer')->getSymfonyTransport()->messages())->toHaveCount(0);
});

describe('rate limiting', function (): void {
    it('can throttle resend notification attempts', function (): void {
        Notification::fake();

        $userToVerify = User::factory()->create([
            'email_verified_at' => null,
        ]);

        $this->actingAs($userToVerify);

        foreach (range(1, 2) as $attempt) {
            livewire(EmailVerificationPrompt::class)
                ->callAction('resendNotification')
                ->assertNotified();
        }

        Notification::assertSentToTimes($userToVerify, VerifyEmail::class, times: 2);

        livewire(EmailVerificationPrompt::class)
            ->callAction('resendNotification')
            ->assertNotified();

        Notification::assertSentToTimes($userToVerify, VerifyEmail::class, times: 2);
    });

    it('can throttle resend notification attempts per user', function (): void {
        Notification::fake();

        $userToVerify = User::factory()->create([
            'email_verified_at' => null,
        ]);

        $this->actingAs($userToVerify);

        // Clear the IP-based rate limiter between attempts to isolate the
        // user-based rate limit (simulates an attacker rotating IPs).
        $clearIpRateLimiter = function (): void {
            RateLimiter::clear('livewire-rate-limiter:' . sha1(EmailVerificationPrompt::class . '|resendNotification|' . request()->ip()));
        };

        foreach (range(1, 2) as $attempt) {
            $clearIpRateLimiter();

            livewire(EmailVerificationPrompt::class)
                ->callAction('resendNotification')
                ->assertNotified();
        }

        Notification::assertSentToTimes($userToVerify, VerifyEmail::class, times: 2);

        $clearIpRateLimiter();

        // The 3rd attempt should be rate limited by user ID
        livewire(EmailVerificationPrompt::class)
            ->callAction('resendNotification')
            ->assertNotified();

        Notification::assertSentToTimes($userToVerify, VerifyEmail::class, times: 2);
    });

});

it('redirects guests to the panel when unauthenticated', function (): void {
    $this->withoutMiddleware(Authenticate::class);

    $panel = Filament::getCurrentOrDefaultPanel();

    expect($panel)->not()->toBeNull();
    expect($panel->hasLogin())->toBeTrue();
    expect(Filament::getEmailVerificationPromptUrl())->not()->toBeNull();

    $this->get(Filament::getEmailVerificationPromptUrl())
        ->assertRedirect($panel?->getUrl());
});

it('redirects Livewire requests to the prompt page once the user\'s email address is no longer verified', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user);

    $html = $this->get(Settings::getUrl())
        ->assertSuccessful()
        ->getContent();

    $snapshot = collect(Str::matchAll('/wire:snapshot="([^"]+)"/', $html))
        ->map(fn (string $snapshot): string => htmlspecialchars_decode($snapshot, ENT_QUOTES))
        ->first(fn (string $snapshot): bool => json_decode($snapshot, associative: true)['memo']['name'] === Livewire::new(Settings::class)->getName());

    $sendLivewireRequest = fn (): TestResponse => $this
        ->withHeaders(['X-Livewire' => 'true'])
        ->postJson(app('livewire')->getUpdateUri(), [
            'components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => []]],
        ], ['Accept' => 'text/html']);

    $sendLivewireRequest()->assertSuccessful();

    $user->forceFill(['email_verified_at' => null])->save();
    Livewire::flushState();

    $sendLivewireRequest()->assertRedirect(Filament::getEmailVerificationPromptUrl());
});
