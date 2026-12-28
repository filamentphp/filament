<?php

use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Email\Contracts\EmailCodeProvider;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;
use Filament\Page;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\FortifyServiceProvider;
use Laravel\Fortify\TwoFactorAuthenticatable;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function (): void {
    Fortify::ignoreRoutes();
    app()->register(FortifyServiceProvider::class);
    config(['app.key' => random_bytes(32), 'auth.providers.users.model' => MultiFactorMember::class, 'fortify.features' => [Features::twoFactorAuthentication(['confirm' => true])]]);
    Schema::create('multi_factor_members', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->timestamp('email_verified_at')->nullable();
        $table->boolean('email_codes_enabled')->default(false);
        $table->string('password');
        $table->rememberToken();
        $table->text('two_factor_secret')->nullable();
        $table->text('two_factor_recovery_codes')->nullable();
        $table->timestamp('two_factor_confirmed_at')->nullable();
    });
    $this->credentials = ['email' => 'asha@example.com', 'password' => 'a password'];
    $this->user = MultiFactorMember::forceCreate(['name' => 'Asha', ...$this->credentials, 'password' => Hash::make('a password')]);
    $this->challenge = '/staff/multi-factor-authentication/challenge';
    $this->setup = '/staff/multi-factor-authentication/set-up';
    Panel::make('staff')->login()->profile()->canAccessPanel(static fn (MultiFactorMember $user): bool => $user->name === 'Asha')
        ->multiFactorAuthentication(AppAuthentication::make()->recoverable(), isRequired: static fn (MultiFactorMember $user): bool => $user->name === 'Asha')
        ->pages([Page::make('reports')])->register();
});

function multiFactorRequest(string $operation, string $provider, array $data = []): array
{
    return ['component' => 'multiFactorAuthentication', 'method' => 'authenticate', 'arguments' => ['operation' => $operation, 'provider' => $provider, ...$data]];
}

it('requires identity and confirmation before returning to the intended page', function (): void {
    $this->get('/staff/reports?year=2025')->assertRedirect('/staff/login');
    $this->get($this->setup)->assertRedirect('/staff/login');
    $this->post('/staff/login', $this->credentials)->assertRedirect($this->setup);
    $this->withCredentials()->withCookie(session()->getName(), session()->getId());
    $this->postJson('/staff/profile', multiFactorRequest('begin', 'app'))->assertForbidden();
    $this->get($this->setup, ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.schema.0.schema.1.props.mode', 'setup');
    $this->postJson($this->setup, multiFactorRequest('begin', 'app', ['password' => 'wrong']))->assertJsonValidationErrors('password');
    $result = $this->postJson($this->setup, multiFactorRequest('begin', 'app', ['password' => 'a password']))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('result');
    expect($result['qrCode'])->toStartWith('data:image/svg+xml;base64,');
    Auth::forgetGuards();
    $this->get($this->setup, ['X-Inertia' => 'true'])->assertOk()->assertDontSee($result['secret']);
    $this->postJson($this->setup, multiFactorRequest('confirm', 'app', ['code' => 'invalid']))->assertJsonValidationErrors('code');
    $code = app(Google2FA::class)->getCurrentOtp($result['secret']);
    $codes = $this->postJson($this->setup, multiFactorRequest('confirm', 'app', ['code' => $code]))->assertOk()
        ->assertJsonPath('result.redirectUrl', url('/staff/reports?year=2025'))->json('result.recoveryCodes');
    Auth::forgetGuards();
    $this->get('/staff/reports', ['X-Inertia' => 'true'])->assertOk();
    $profile = $this->get('/staff/profile', ['X-Inertia' => 'true'])->assertOk()->assertDontSee($codes[0])->assertDontSee($result['secret'])->json('props.page.methodsUrl');
    $this->postJson($profile, multiFactorRequest('disable', 'app', ['password' => 'a password']))->assertForbidden();
    $this->postJson($profile, multiFactorRequest('disable', 'app', ['proof' => 'recovery', 'code' => $codes[0]]))->assertOk()->assertJsonPath('result.redirectUrl', $this->setup);
    expect($this->user->refresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();
});

it('does not flash rejected second-factor credentials as old input', function (): void {
    $this->actingAs($this->user)->postJson($this->setup, multiFactorRequest('begin', 'app', ['password' => 'wrong']), ['Accept' => 'text/html'])
        ->assertSessionMissing('_old_input.arguments.password')->assertStatus(406);
});

it('checks email verification before pairing and expires unconfirmed setup', function (): void {
    Panel::make('verified')->login()->emailVerification()->canAccessPanel(true)
        ->multiFactorAuthentication(AppAuthentication::make(), isRequired: true)->register();
    $setup = '/verified/multi-factor-authentication/set-up';
    $begin = multiFactorRequest('begin', 'app', ['password' => 'a password']);
    $this->actingAs($this->user)->get($setup)->assertRedirect('/verified/email-verification/prompt');
    $this->postJson($setup, $begin)->assertForbidden();
    expect($this->user->refresh()->two_factor_secret)->toBeNull();

    $this->user->markEmailAsVerified();
    $secret = $this->postJson($setup, $begin)->assertOk()->json('result.secret');
    $this->travel(5)->minutes();
    $this->postJson($setup, multiFactorRequest('confirm', 'app', ['code' => app(Google2FA::class)->getCurrentOtp($secret)]))->assertForbidden();
    expect($this->user->refresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();
});

it('returns the usual login error when the user cannot satisfy panel MFA', function (bool $enrolled): void {
    $panel = Panel::make('account')->login()->canAccessPanel(true)->pages([Page::make('reports')]);

    if ($enrolled) {
        $this->user->enroll();
    } else {
        $panel->multiFactorAuthentication(static fn (): array => [], isRequired: true);
    }

    $panel->register();
    $errors = $this->postJson('/account/login', [...$this->credentials, 'password' => 'wrong'])->assertJsonValidationErrors('email')->json('errors');
    $this->postJson('/account/login', [...$this->credentials, 'remember' => true])
        ->assertUnprocessable()->assertJsonPath('errors', $errors)->assertCookieMissing(Auth::guard()->getRecallerName());
    $this->assertGuest();

    $this->actingAs($this->user)->get('/account/reports')->assertForbidden();
})->with(['no accepted enrolled method' => true, 'required setup unavailable' => false]);

it('delays login and remember until a single-use recovery code is accepted', function (): void {
    $code = $this->user->enroll();
    $this->user->forceFill(['password' => Hash::make('a password', ['rounds' => 5])])->save();
    expect(Hash::needsRehash($this->user->password))->toBeTrue();
    $this->post('/staff/login', [...$this->credentials, 'remember' => true])->assertRedirect($this->challenge)->assertCookieMissing(Auth::guard()->getRecallerName());
    $this->withCredentials()->withCookie(session()->getName(), session()->getId());
    $this->assertGuest();
    $this->get($this->challenge, ['X-Inertia' => 'true'])->assertOk()->assertDontSee($code);
    $this->postJson($this->challenge, multiFactorRequest('challenge', 'app', ['code' => 'wrong']))->assertJsonValidationErrors('code');
    $this->assertGuest();
    $this->postJson($this->challenge, multiFactorRequest('challenge', 'recovery', ['code' => $code]))->assertOk()->assertCookie(Auth::guard()->getRecallerName());
    $this->assertAuthenticatedAs($this->user);
    expect($this->user->refresh()->recoveryCodes())->not->toContain($code)
        ->and(Hash::needsRehash($this->user->password))->toBeFalse();
    $this->withCookie(session()->getName(), session()->getId());
    $this->get('/staff/reports', ['X-Inertia' => 'true'])->assertOk();
});

it('rechecks access and rejects changed credentials during a pending challenge', function (string $field, int $status): void {
    $code = $this->user->enroll();
    $this->post('/staff/login', $this->credentials)->assertRedirect($this->challenge);
    $this->withCredentials()->withCookie(session()->getName(), session()->getId());
    $this->user->forceFill([$field => 'changed'])->save();
    $this->postJson($this->challenge, multiFactorRequest('challenge', 'recovery', ['code' => $code]))->assertStatus($status);
    $this->assertGuest();
    expect($this->user->refresh()->recoveryCodes())->toContain($code);
})->with([['name', 403], ['password', 401]]);

it('gates existing sessions without a profile or login page and respects recovery restrictions', function (): void {
    $code = $this->user->enroll();
    Panel::make('private')->canAccessPanel(true)->revealablePasswords(false)->multiFactorAuthentication(AppAuthentication::make())->pages([Page::make('reports')])->register();
    app()->setLocale('ar');
    $this->actingAs($this->user)->get('/private/reports')->assertRedirect('/private/multi-factor-authentication/challenge');
    $this->get('/private/multi-factor-authentication/challenge', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.heading', 'تحقق من هويتك')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.props.revealablePasswords', false);
    $this->postJson('/private/multi-factor-authentication/challenge', multiFactorRequest('challenge', 'recovery', ['code' => $code]))->assertJsonValidationErrors(['code' => 'رمز الاسترداد الذي أدخلته غير صالح.']);
    $this->postJson($this->challenge, multiFactorRequest('challenge', 'recovery', ['code' => $code]))->assertOk();
    $this->get('/private/reports')->assertRedirect('/private/multi-factor-authentication/challenge');
});

it('only returns new recovery codes and honors the panel regeneration restriction', function (): void {
    $this->user->enroll();
    $codes = $this->user->recoveryCodes();
    Panel::make('limited')->canAccessPanel(true)->profile()->multiFactorAuthentication(AppAuthentication::make()->recoverable()->regenerableRecoveryCodes(false))->register();
    $this->actingAs($this->user)->withCredentials()->withCookie(session()->getName(), session()->getId());
    $this->postJson($this->challenge, multiFactorRequest('challenge', 'recovery', ['code' => $codes[0]]))->assertOk();
    $proof = ['proof' => 'recovery', 'code' => $codes[1]];
    $limited = $this->get('/limited/profile', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $profile = $this->get('/staff/profile', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($limited, multiFactorRequest('regenerate', 'app', $proof))->assertForbidden();
    $this->postJson($profile, multiFactorRequest('view', 'app', $proof))->assertForbidden();
    $new = $this->postJson($profile, multiFactorRequest('regenerate', 'app', $proof))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('result.recoveryCodes');
    expect($new)->toBe($this->user->refresh()->recoveryCodes())->not->toBeEmpty()
        ->and(array_intersect($codes, $new))->toBeEmpty();
    $this->postJson($profile, multiFactorRequest('disable', 'app', ['proof' => 'recovery', 'code' => $codes[2]]))->assertJsonValidationErrors('code');
});

it('uses the application email provider for setup and sign-in without falling back on other panels', function (): void {
    $email = new class implements EmailCodeProvider
    {
        public ?string $code = null;

        public bool $changeRole = false;

        public bool $revokeVerification = false;

        public function isEnabled(Authenticatable $user): bool
        {
            return (bool) $user->email_codes_enabled;
        }

        public function send(Authenticatable $user): void
        {
            $this->code = $this->code === null ? '012345' : '543210';
        }

        public function verify(Authenticatable $user, string $code): bool
        {
            if ($this->code !== $code) {
                return false;
            }

            $this->code = null;

            if ($this->changeRole) {
                MultiFactorMember::whereKey($user->getAuthIdentifier())->update(['name' => 'Other']);
            }

            if ($this->revokeVerification) {
                MultiFactorMember::whereKey($user->getAuthIdentifier())->update(['email_verified_at' => null]);
            }

            return true;
        }

        public function enable(Authenticatable $user): void
        {
            MultiFactorMember::whereKey($user->getAuthIdentifier())->update(['email_codes_enabled' => true]);
        }

        public function disable(Authenticatable $user): void
        {
            MultiFactorMember::whereKey($user->getAuthIdentifier())->update(['email_codes_enabled' => false]);
        }
    };
    app()->instance(EmailCodeProvider::class, $email);
    $this->user->markEmailAsVerified();
    Panel::make('account')->canAccessPanel(true)->login()->profile()->emailVerification()
        ->multiFactorAuthentication(static fn (MultiFactorMember $user): array => $user->name === 'Asha' ? [EmailAuthentication::make()] : [], isRequired: true)->register();
    $setup = '/account/multi-factor-authentication/set-up';
    $this->get('/account/profile')->assertRedirect('/account/login');
    $this->post('/account/login', $this->credentials)->assertRedirect($setup);
    $this->withCredentials()->withCookie(session()->getName(), session()->getId());
    $this->postJson($setup, multiFactorRequest('begin', 'email', ['password' => 'a password']))->assertOk()->assertJsonPath('notifications.0.title', 'Code sent');
    $this->postJson($setup, multiFactorRequest('resend', 'email'))->assertOk()->assertJsonPath('notifications.0.title', "We've sent you a new code by email");
    $this->postJson($setup, multiFactorRequest('confirm', 'email', ['code' => '012345']))->assertJsonValidationErrors('code');
    expect($email->isEnabled($this->user->refresh()))->toBeFalse();
    $email->revokeVerification = true;
    $this->postJson($setup, multiFactorRequest('confirm', 'email', ['code' => '543210']))->assertForbidden();
    expect($email->isEnabled($this->user->refresh()))->toBeFalse();
    $email->revokeVerification = false;
    $this->postJson($setup, multiFactorRequest('resend', 'email'))->assertOk();
    $this->postJson($setup, multiFactorRequest('confirm', 'email', ['code' => '012345']))->assertOk()->assertJsonPath('result.redirectUrl', url('/account/profile'));
    Auth::forgetGuards();
    $this->get('/account/profile', ['X-Inertia' => 'true'])->assertOk();
    $this->get('/staff/reports')->assertForbidden();
    $this->post('/account/logout')->assertRedirect();
    Auth::forgetGuards();
    $this->travel(1)->minute();
    $this->postJson('/account/login', [...$this->credentials, 'password' => 'wrong'])->assertJsonValidationErrors('email');
    expect($email->code)->toBeNull();
    $challenge = '/account/multi-factor-authentication/challenge';
    $this->post('/account/login', $this->credentials)->assertRedirect($challenge);
    $this->withCookie(session()->getName(), session()->getId());
    $this->postJson($challenge, multiFactorRequest('send', 'email'))->assertOk();
    $this->assertGuest();
    $email->changeRole = true;
    $this->postJson($challenge, multiFactorRequest('challenge', 'email', ['code' => '012345']))->assertForbidden();
    $this->assertGuest();

    $email->changeRole = false;
    $this->postJson($challenge, multiFactorRequest('send', 'email'))->assertOk();
    $this->postJson($challenge, multiFactorRequest('challenge', 'email', ['code' => '012345']))->assertOk();
    $this->assertAuthenticatedAs($this->user);

    $this->travel(1)->minute();
    $this->withCookie(session()->getName(), session()->getId());
    $profile = $this->get('/account/profile', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $email->changeRole = true;
    $this->postJson($profile, multiFactorRequest('send', 'email'))->assertOk();
    $this->postJson($profile, multiFactorRequest('disable', 'email', ['proof' => 'email', 'code' => '012345']))->assertForbidden();
    expect($email->isEnabled($this->user->refresh()))->toBeTrue();

    $email->changeRole = false;
    $recovery = $this->user->enroll();
    Auth::forgetGuards();
    $this->postJson($this->challenge, multiFactorRequest('challenge', 'recovery', ['code' => $recovery]))->assertOk();
    $profile = $this->get('/staff/profile', ['X-Inertia' => 'true'])->assertOk()->assertJsonFragment(['canDisable' => false])->json('props.page.methodsUrl');
    $unused = $this->user->refresh()->recoveryCodes()[0];
    $this->postJson($profile, multiFactorRequest('disable', 'app', ['proof' => 'recovery', 'code' => $unused]))->assertForbidden();
    expect($this->user->refresh()->hasEnabledTwoFactorAuthentication())->toBeTrue()
        ->and($this->user->recoveryCodes())->toContain($unused);
});

it('hides setup and profile management when the user has no available methods', function (): void {
    $panel = Panel::make('account')->canAccessPanel(true)->profile()
        ->multiFactorAuthentication(static fn (MultiFactorMember $user): array => $user->name === 'Asha' ? [] : [AppAuthentication::make()]);
    $panel->register();

    $this->actingAs($this->user);
    expect($panel->hasMultiFactorAuthentication())->toBeFalse()
        ->and($panel->getSetUpRequiredMultiFactorAuthenticationUrl())->toBeNull();
    $this->get('/account/profile', ['X-Inertia' => 'true'])->assertOk()->assertDontSee('multi-factor-authentication');
    $this->get('/account/multi-factor-authentication/set-up')->assertForbidden();
});

it('requires an application email provider and usable required configuration', function (): void {
    expect(static fn () => Panel::make('invalid')->canAccessPanel(true)->multiFactorAuthentication(EmailAuthentication::make())->register())->toThrow(LogicException::class, 'EmailCodeProvider');
    expect(static fn () => Panel::make('empty')->canAccessPanel(true)->requiresMultiFactorAuthentication()->register())->toThrow(LogicException::class, 'provider');
});

class MultiFactorMember extends User implements MustVerifyEmail
{
    use TwoFactorAuthenticatable;

    public $timestamps = false;

    protected $hidden = ['password', 'two_factor_secret', 'two_factor_recovery_codes'];

    public function enroll(): string
    {
        app(EnableTwoFactorAuthentication::class)($this);
        $this->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $this->recoveryCodes()[0];
    }
}
