<?php

use Filament\Auth\Events\EmailChangeVerified;
use Filament\Auth\Notifications\NoticeOfEmailChangeRequest;
use Filament\Auth\Notifications\VerifyEmailChange;
use Filament\Panel;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Schema::create('accounts', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->timestamp('email_verified_at')->nullable();
        $table->string('password');
        $table->boolean('active')->default(true);
        $table->boolean('requires_confirmation')->default(true);
    });
    config(['auth.providers.users.model' => EmailChangeAccount::class, 'app.key' => random_bytes(32)]);
    $this->account = EmailChangeAccount::forceCreate(['name' => 'Asha', 'email' => 'old@example.com', 'password' => Hash::make('password')])->refresh();
    $this->actingAs($this->account);

    Panel::make('staff')
        ->profile()
        ->canAccessPanel(static fn (EmailChangeAccount $user): bool => $user->active)
        ->emailChangeVerification(static fn (EmailChangeAccount $user): bool => $user->requires_confirmation)
        ->emailChangeVerificationRoutePrefix('address')
        ->emailChangeVerificationRouteSlug('confirm')
        ->register();

    Event::fake([EmailChangeVerified::class]);
});

function submitProfileEmailChange(string $panel, string $email): void
{
    $url = test()->get("/{$panel}/profile", ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    test()->postJson($url, ['name' => 'Sam', 'email' => $email, 'current_password' => 'password'], ['X-Filament-Form' => 'form'])
        ->assertRedirect("/{$panel}/profile")
        ->assertNotified('Email address change request sent', 'success');
}

/** @return array{string, string} */
function pendingProfileEmailChange(string $panel = 'staff', string $email = 'new@example.com'): array
{
    Notification::fake();
    submitProfileEmailChange($panel, $email);
    Notification::assertCount(2);
    $recipient = new AnonymousNotifiable;

    return [
        Notification::sent($recipient, VerifyEmailChange::class)->sole()->toMail($recipient)->actionUrl,
        Notification::sent($recipient, NoticeOfEmailChangeRequest::class)->sole()->toMail($recipient)->actionUrl,
    ];
}

it('keeps the original email until verification and dispatches `EmailChangeVerified` once after commit', function (): void {
    config(['auth.verification.expire' => 120]);
    [$verify, $block] = pendingProfileEmailChange();
    expect($verify)->toContain('/staff/address/confirm/')->not->toContain('new@example.com');
    $this->assertDatabaseHas('accounts', ['name' => 'Sam', 'email' => 'old@example.com', 'email_verified_at' => null]);
    $this->travel(61)->minutes();

    DB::transaction(function () use ($verify): void {
        $this->get($verify)->assertRedirect('/staff/profile')->assertNotified('Email address changed', 'success');
        Event::assertNotDispatched(EmailChangeVerified::class);
    });

    $this->get($verify)->assertNotified('This email change is no longer pending.', 'danger');
    $this->get($block)->assertNotified('This email change is no longer pending.', 'danger');
    expect($this->account->refresh()->email)->toBe('new@example.com')
        ->and($this->account->hasVerifiedEmail())->toBeTrue();
    Event::assertDispatchedTimes(EmailChangeVerified::class, 1);
    Event::assertDispatched(EmailChangeVerified::class, fn (EmailChangeVerified $event): bool => $event->getPreviousEmail() === 'old@example.com'
        && $event->getUser()->is($this->account)
        && $event->getUser()->email === 'new@example.com'
        && $event->getUser()->hasVerifiedEmail());
});

it('sends and confirms the address normalized by the email mutator', function (): void {
    [$verify] = pendingProfileEmailChange(email: 'Jo@example.com');

    Notification::assertSentOnDemand(VerifyEmailChange::class, static fn (VerifyEmailChange $notification, array $channels, AnonymousNotifiable $recipient): bool => $recipient->routeNotificationFor('mail') === ['jo@example.com' => 'Sam']);
    Notification::assertSentOnDemand(NoticeOfEmailChangeRequest::class, static fn (NoticeOfEmailChangeRequest $notice): bool => $notice->newEmail === 'jo@example.com');
    expect($this->account->refresh()->email)->toBe('old@example.com');

    $this->get($verify)->assertRedirect('/staff/profile');
    $this->get('/staff/profile', ['X-Inertia' => 'true'])->assertJsonPath('flash.filamentNotifications', static fn (array $notifications): bool => array_map(static fn (array $notification): array => Arr::except($notification, 'id'), $notifications) === [
        ['title' => 'Email address changed', 'body' => 'Your email address has been successfully changed to jo@example.com.', 'status' => 'success'],
    ]);
    expect($this->account->refresh()->email)->toBe('jo@example.com')
        ->and($this->account->hasVerifiedEmail())->toBeTrue();
});

it('keeps the pending request when the email mutator restores the current address', function (): void {
    [$verify] = pendingProfileEmailChange();
    $url = $this->get('/staff/profile', ['X-Inertia' => 'true'])->json('props.page.methodsUrl');
    $this->postJson($url, ['name' => 'Jo', 'email' => 'Old@example.com', 'current_password' => 'password'])
        ->assertNotified('Saved', 'success');

    Notification::assertCount(2);
    $this->get($verify)->assertNotified('Email address changed', 'success');
    $this->assertDatabaseHas('accounts', ['name' => 'Jo', 'email' => 'new@example.com']);
});

it('evaluates email change verification against the locked account', function (): void {
    $this->account->forceFill(['requires_confirmation' => false])->save();
    EmailChangeAccount::query()->whereKey($this->account->getKey())->update(['requires_confirmation' => true]);
    pendingProfileEmailChange();
    expect($this->account->refresh()->email)->toBe('old@example.com');
});

it('keeps both queued recipients and their names even after the account changes', function (): void {
    Queue::fake();
    submitProfileEmailChange('staff', 'new@example.com');
    $this->account->forceFill(['email' => 'later@example.com', 'name' => 'Jo'])->save();

    Queue::assertPushed(SendQueuedNotifications::class, 2);

    foreach ([NoticeOfEmailChangeRequest::class => 'old@example.com', VerifyEmailChange::class => 'new@example.com'] as $notification => $email) {
        $job = Queue::pushed(SendQueuedNotifications::class)->sole(static fn (SendQueuedNotifications $job): bool => $job->notification instanceof $notification);
        $restored = unserialize(serialize($job));
        expect($restored->notifiables->sole()->routeNotificationFor('mail'))->toBe([$email => 'Sam'])
            ->and($restored->notification->locale)->toBe('fr');
    }
});

it('renders the proposed address literally in the notice sent to the old address', function (): void {
    config(['mail.default' => 'array', 'queue.default' => 'sync']);
    submitProfileEmailChange('staff', '*sam*@example.com');
    $messages = app('mailer')->getSymfonyTransport()->messages();
    $notice = $messages->sole(static fn ($message): bool => $message->getOriginalMessage()->getTo()[0]->getAddress() === 'old@example.com')->getOriginalMessage();

    expect($notice->getHtmlBody())->toContain('*sam*@example.com')
        ->and($notice->getTextBody())->toContain('*sam*@example.com');
});

it('blocks a pending change once without verifying the address', function (): void {
    [$verify, $block] = pendingProfileEmailChange();
    $this->get($block)->assertRedirect('/staff/profile');
    $this->get('/staff/profile', ['X-Inertia' => 'true'])->assertJsonPath('flash.filamentNotifications', static fn (array $notifications): bool => array_map(static fn (array $notification): array => Arr::except($notification, 'id'), $notifications) === [
        ['title' => 'Email address change blocked', 'body' => 'You have successfully blocked an email address change attempt to new@example.com. If you did not make the original request, please contact us immediately.', 'status' => 'success', 'persistent' => true],
    ]);
    $this->get($block)->assertNotified('This email change is no longer pending.', 'danger');
    $this->get($verify)->assertNotified('This email change is no longer pending.', 'danger');
    $this->assertDatabaseHas('accounts', ['email' => 'old@example.com', 'email_verified_at' => null]);
    Event::assertNotDispatched(EmailChangeVerified::class);
});

it('cannot block a change while confirmation is consuming it', function (): void {
    [$verify, $block] = pendingProfileEmailChange();
    $overlapped = false;

    Event::listen(CacheHit::class, function (CacheHit $event) use ($block, &$overlapped): void {
        if ($overlapped || ! str_starts_with($event->key, 'filament:auth:email_change:')) {
            return;
        }

        $overlapped = true;
        $this->get($block)->assertNotified('This email change is no longer pending.', 'danger');
    });

    $this->get($verify)->assertNotified('Email address changed', 'success');
    expect($overlapped)->toBeTrue();
    Event::assertDispatchedTimes(EmailChangeVerified::class, 1);
});

it('only honors the latest pending change for the account across panels', function (): void {
    Panel::make('members')->canAccessPanel(true)->profile()->emailChangeVerification()->register();
    [$verify, $block] = pendingProfileEmailChange();
    [$latest] = pendingProfileEmailChange('members', 'latest@example.com');

    $this->get($verify)->assertNotified('This email change is no longer pending.', 'danger');
    $this->get($block)->assertNotified('This email change is no longer pending.', 'danger');
    $this->get($latest)->assertRedirect('/members/profile')->assertNotified('Email address changed', 'success');
    expect($this->account->refresh()->email)->toBe('latest@example.com');
    Event::assertDispatchedTimes(EmailChangeVerified::class, 1);
});

it('does not publish older links when another panel finishes its request first after commit', function (): void {
    Panel::make('members')->canAccessPanel(true)->profile()->emailChangeVerification()->register();
    Notification::fake();
    DB::transaction(function (): void {
        DB::transaction(static function (): void {
            DB::afterCommit(static function (): void {
                submitProfileEmailChange('members', 'latest@example.com');
            });
        });
        $url = $this->get('/staff/profile', ['X-Inertia' => 'true'])->json('props.page.methodsUrl');
        $this->postJson($url, ['name' => 'Sam', 'email' => 'earlier@example.com', 'current_password' => 'password'])->assertRedirect('/staff/profile');
        Notification::assertNothingSent();
    });

    Notification::assertCount(2);
    $recipient = new AnonymousNotifiable;
    $verify = Notification::sent($recipient, VerifyEmailChange::class)->sole()->toMail($recipient)->actionUrl;
    $this->get($verify)->assertNotified('Email address changed', 'success');
    expect($this->account->refresh()->email)->toBe('latest@example.com');
});

it('does not revive a pending change when another panel restores the old address', function (): void {
    Panel::make('members')->canAccessPanel(true)->profile()->register();
    [$verify] = pendingProfileEmailChange();

    foreach (['other@example.com', 'old@example.com'] as $email) {
        $url = $this->get('/members/profile', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
        $this->postJson($url, ['name' => 'Sam', 'email' => $email, 'current_password' => 'password'])->assertRedirect('/members/profile')->assertNotified('Saved', 'success');
        $this->assertDatabaseHas('accounts', ['email' => $email]);
    }

    $this->get($verify)->assertNotified('This email change is no longer pending.', 'danger');
    Event::assertNotDispatched(EmailChangeVerified::class);
});

it('does not consume either link for another account or a modified URL', function (): void {
    [$verify, $block] = pendingProfileEmailChange();
    $other = $this->account->replicate();
    $other->email = 'other@example.com';
    $other->save();

    $this->actingAs($other)->get($verify)->assertForbidden();
    $this->get($block)->assertForbidden();
    $this->actingAs($this->account)->get($verify . '&changed=1')->assertForbidden();
    $this->get($block . '&changed=1')->assertForbidden();
    $this->get($verify)->assertNotified('Email address changed', 'success');
    expect($other->refresh()->email)->toBe('other@example.com');
});

it('rejects both expired links', function (): void {
    [$verify, $block] = pendingProfileEmailChange();
    $this->travel(61)->minutes();
    $this->get($verify)->assertForbidden();
    $this->get($block)->assertForbidden();
    Event::assertNotDispatched(EmailChangeVerified::class);
});

it('rechecks access and the verification setting on the locked account', function (string $attribute): void {
    [$verify] = pendingProfileEmailChange();
    Auth::resolveUsersUsing(fn (): EmailChangeAccount => $this->account);
    EmailChangeAccount::query()->update([$attribute => false]);
    $this->get($verify)->assertForbidden();
    $this->assertDatabaseHas('accounts', ['email' => 'old@example.com', 'email_verified_at' => null]);
    Event::assertNotDispatched(EmailChangeVerified::class);
})->with(['active', 'requires_confirmation']);

it('does not overwrite or verify an address changed after the request', function (string $email): void {
    [$verify] = pendingProfileEmailChange();
    EmailChangeAccount::query()->update(['email' => $email]);
    $this->get($verify)->assertNotified('This email change is no longer pending.', 'danger');
    $this->assertDatabaseHas('accounts', ['email' => $email, 'email_verified_at' => null]);
    Event::assertNotDispatched(EmailChangeVerified::class);
})->with(['different@example.com', 'new@example.com']);

it('consumes a verification link if another account claimed the address', function (): void {
    [$verify] = pendingProfileEmailChange();
    $other = $this->account->replicate();
    $other->email = 'new@example.com';
    $other->save();
    $this->get($verify)->assertNotified('That email address is no longer available.', 'danger');
    $other->delete();
    $this->get($verify)->assertNotified('This email change is no longer pending.', 'danger');
    Event::assertNotDispatched(EmailChangeVerified::class);
});

it('rolls back the entire change when a model observer rejects a write', function (string $attribute): void {
    [$verify] = pendingProfileEmailChange();
    EmailChangeAccount::saving(static fn (EmailChangeAccount $account): bool => ! $account->isDirty($attribute));
    $this->get($verify)->assertNotified('Email address could not be changed', 'danger');
    $this->assertDatabaseHas('accounts', ['email' => 'old@example.com', 'email_verified_at' => null]);
    expect(auth()->user()->email)->toBe('old@example.com');
    Event::assertNotDispatched(EmailChangeVerified::class);
})->with(['email', 'email_verified_at']);

it('does not verify or announce an address that a model observer normalized back to the original', function (): void {
    [$verify] = pendingProfileEmailChange();
    EmailChangeAccount::saving(static function (EmailChangeAccount $account): void {
        $account->email = $account->getOriginal('email');
    });

    $this->get($verify)->assertNotified('Email address could not be changed', 'danger');
    $this->assertDatabaseHas('accounts', ['email' => 'old@example.com', 'email_verified_at' => null]);
    Event::assertNotDispatched(EmailChangeVerified::class);
});

class EmailChangeAccount extends User implements HasLocalePreference, MustVerifyEmail
{
    use Notifiable;

    public $timestamps = false;

    protected $table = 'accounts';

    public function setEmailAttribute(string $email): void
    {
        $this->attributes['email'] = strtolower($email);
    }

    public function preferredLocale(): string
    {
        return 'fr';
    }

    /** @return array<string, string> */
    public function routeNotificationForMail(): array
    {
        return [$this->email => $this->name];
    }
}
