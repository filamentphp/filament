<?php

use Filament\Actions\Action;
use Filament\Auth\Notifications\VerifyEmail;
use Filament\Auth\Pages\EditProfile;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Page;
use Filament\Panel;
use Filament\Schema as FilamentSchema;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Schema::create('members', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->timestamp('email_verified_at')->nullable();
        $table->string('timezone');
        $table->string('secret');
        $table->boolean('is_admin')->default(false);
    });
    config(['auth.providers.users.model' => ProfileMember::class, 'app.key' => random_bytes(32)]);
    $this->member = ProfileMember::forceCreate(['name' => 'Asha', 'email' => 'asha@example.com', 'email_verified_at' => now(), 'timezone' => 'Europe/London', 'secret' => Hash::make('old password')]);
    $this->actingAs($this->member);

    Panel::make('staff')->login()->canAccessPanel(true)->profile(MemberProfile::class)->pages([Page::make('dashboard')])->register();
    $this->url = $this->get('/staff/profile', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->withHeader('X-Filament-Form', 'form');
});

it('rechecks profile page access before saving and hides the profile link', function (): void {
    Panel::make('account')->canAccessPanel(true)->profile(EditProfile::make()->authorizeAccess(
        static fn (ProfileMember $user): Response => $user->is_admin ? Response::denyAsNotFound() : Response::allow(),
    ))->register();
    $url = $this->get('/account/profile', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->member->is_admin = true;

    $this->get('/account/dashboard', ['X-Inertia' => 'true'])->assertJsonPath('props.panel.userMenu.before', []);
    $this->get('/account/profile')->assertNotFound();
    $this->postJson($url, ['name' => 'Jo'])->assertNotFound();
});

it('keeps the page query for a live form alongside the profile', function (): void {
    $settings = Form::make('settings')->subject(static fn (): ProfileMember => ProfileMember::sole())
        ->subjectKey('settings')->fillUsing(static fn (ProfileMember $subject): array => ['name' => $subject->name])
        ->protectAgainstConflicts()->realtime()->schema([TextInput::make('name')])->submitUsing(static fn () => null);
    Panel::make('account')->canAccessPanel(true)->profile(EditProfile::make()->content([$settings]))->register();
    $this->withoutHeader('X-Filament-Form');
    $path = '/account/profile?section=public&filter=one&filter=two';
    $page = $this->get($path, ['X-Inertia' => 'true'])->assertOk()->json('props.page');
    expect($page['methodsUrl'])->toStartWith($path . '&_filament=');
    $form = $page['schema'][0]['props'];
    $this->postJson($page['methodsUrl'], [
        'component' => 'settings', 'method' => 'filament:refreshForm', 'arguments' => ['scope' => $form['realtime']['scope']],
        'editBaseline' => $form['editBaseline'], 'state' => ['name' => 'Draft'],
    ])->assertOk()->assertJsonPath('state.name', 'Draft');
});

it('returns to the profile with its query after saving', function (): void {
    $path = '/staff/profile?tab=security&filter=one&filter=two';
    $url = $this->get($path, ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($url, ['name' => 'Jo', 'email' => 'asha@example.com', 'timezone' => 'Asia/Tokyo'])->assertRedirect($path);
    expect($this->member->refresh()->name)->toBe('Jo');
});

it('fills and saves an added profile field with the name without requiring a password change', function (): void {
    $hash = $this->member->getAuthPassword();
    $page = $this->get('/staff/profile', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.0.props.logo', false)
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.props.state.password', null)
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.props.state.name', 'Asha')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.props.state.original_email', 'asha@example.com')
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.props.state.timezone', 'Europe/London');
    expect(Arr::flatten($page->json()))->not->toContain($hash);

    $this->postJson($this->url, ['name' => 'Sam', 'email' => 'asha@example.com', 'timezone' => '', 'password' => ''])->assertOnlyJsonValidationErrors('timezone');
    expect($this->member->refresh()->name)->toBe('Asha');

    $this->postJson($this->url, ['name' => 'Sam', 'email' => 'asha@example.com', 'timezone' => 'Asia/Tokyo', 'password' => '', 'is_admin' => true])->assertRedirect('/staff/profile');
    $this->assertDatabaseHas('members', ['name' => 'Sam', 'timezone' => 'Asia/Tokyo', 'secret' => $hash, 'is_admin' => false]);

    $this->postJson($this->url, ['name' => 'Sam', 'email' => 'asha@example.com', 'timezone' => 'Europe/Paris'])->assertRedirect('/staff/profile');
    $this->assertDatabaseHas('members', ['timezone' => 'Europe/Paris', 'secret' => $hash]);
});

it('reports a conflict when the email mutator normalizes an address to another member’s email', function (): void {
    ProfileMember::forceCreate(['name' => 'Jo', 'email' => 'jo@example.com', 'timezone' => 'Europe/London', 'secret' => Hash::make('password')]);

    $this->postJson($this->url, ['name' => 'Sam', 'email' => 'Jo@example.com', 'timezone' => 'Asia/Tokyo', 'current_password' => 'old password'])
        ->assertOnlyJsonValidationErrors('email');

    expect($this->member->refresh()->name)->toBe('Asha');
});

it('checks the current password and confirmation before saving any profile changes', function (): void {
    $data = ['name' => 'Sam', 'email' => 'asha@example.com', 'timezone' => 'Asia/Tokyo', 'password' => 'new password', 'password_confirmation' => 'new password', 'current_password' => 'old password'];
    $this->postJson($this->url, Arr::except($data, ['current_password', 'password_confirmation']))->assertJsonValidationErrors(['current_password', 'password_confirmation']);
    $this->postJson($this->url, [...$data, 'current_password' => 'incorrect'])->assertOnlyJsonValidationErrors('current_password');
    $this->postJson($this->url, [...$data, 'current_password' => ['invalid']])->assertOnlyJsonValidationErrors('current_password');
    $this->postJson($this->url, [...$data, 'password_confirmation' => 'different'])->assertOnlyJsonValidationErrors('password');
    $this->postJson($this->url, [...$data, 'password' => 'short', 'password_confirmation' => 'short'])->assertOnlyJsonValidationErrors('password');
    $this->assertDatabaseHas('members', ['name' => 'Asha', 'timezone' => 'Europe/London', 'secret' => $this->member->getAuthPassword()]);
});

it('keeps the session signed in after a password change', function (): void {
    $data = ['name' => 'Sam', 'email' => 'asha@example.com', 'timezone' => 'Asia/Tokyo', 'password' => 'new password', 'password_confirmation' => 'new password', 'current_password' => 'old password'];
    $this->withSession(['password_hash_web' => Auth::guard()->hashPasswordForCookie($this->member->getAuthPassword())]);
    $response = $this->postJson($this->url, $data)->assertRedirect('/staff/profile');
    $member = ProfileMember::sole();
    $response->assertSessionHas('password_hash_web', Auth::guard()->hashPasswordForCookie($member->getAuthPassword()));
    expect(Hash::check('new password', $member->getAuthPassword()))->toBeTrue()
        ->and(Auth::user()->getAuthPassword())->toBe($member->getAuthPassword())
        ->and($member->name)->toBe('Sam')
        ->and($member->timezone)->toBe('Asia/Tokyo');
    $page = $this->get('/staff/profile', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.schema.1.props.state.password', null);
    expect(Arr::flatten($page->json()))->not->toContain($member->getAuthPassword());
});

it('limits profile saves to five per minute even across IP addresses', function (): void {
    $data = ['name' => 'Sam', 'email' => 'asha@example.com', 'timezone' => 'Asia/Tokyo'];

    foreach (range(1, 5) as $attempt) {
        $this->withServerVariables(['REMOTE_ADDR' => "192.0.2.{$attempt}"])->postJson($this->url, $data)->assertRedirect('/staff/profile');
    }

    $this->postJson($this->url, [...$data, 'name' => 'Jo'])->assertTooManyRequests();
    expect($this->member->refresh()->name)->toBe('Sam');
});

it('rejects a field transformation that changes the confirmed password', function (): void {
    $panel = Panel::make('members')->login()->canAccessPanel(true);
    $profile = new class extends EditProfile
    {
        protected function getPasswordFormComponent(): TextInput
        {
            return parent::getPasswordFormComponent()->submitUsing(static fn (string $state): string => strtoupper($state));
        }
    };
    $panel->profile($profile)->register();
    $url = $this->get('/members/profile', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');

    $this->postJson($url, ['name' => 'Sam', 'email' => 'asha@example.com', 'password' => 'new password', 'password_confirmation' => 'new password', 'current_password' => 'old password'])
        ->assertJsonValidationErrors(['password' => 'The password must be submitted unchanged.']);
    $this->assertDatabaseHas('members', ['name' => 'Asha', 'secret' => $this->member->getAuthPassword()]);
});

it('keeps the profile independent of tenant selection and respects the full layout', function (): void {
    Panel::make('team')->tenant(ProfileMember::class)->canAccessPanel(true)->profile(EditProfile::make()->title('My details')->heading(['Account details']), isSimple: false)->pages([Page::make('reports')])->register();
    $page = $this->get('/team/profile', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonMissingPath('props.page.simple')
        ->assertJsonPath('props.page.title', 'My details')
        ->assertJsonPath('props.page.headingSchema.0.props.content', 'Account details')
        ->assertJsonPath('props.panel.navigation', [])
        ->assertJsonPath('props.page.schema.0.schema.0.props.state.email', 'asha@example.com');

    $this->postJson($page->json('props.page.methodsUrl'), ['name' => 'Jo', 'email' => 'asha@example.com'])->assertRedirect('/team/profile');
    expect($this->member->refresh()->name)->toBe('Jo');
});

it('offers the profile link only on protected pages and rejects a different account on save', function (): void {
    Panel::make('app')->canAccessPanel(true)->profile()->userMenuItems(['profile' => static fn (Action $action): Action => $action->label('My details')])->pages([Page::make('dashboard')])->register();
    $this->get('/app/dashboard', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.panel.userMenu.before.0.props.label', 'My details')->assertJsonPath('props.panel.userMenu.before.0.props.url', '/app/profile');
    $this->get('/app/profile', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.panel.userMenu.before', []);

    $other = $this->member->replicate();
    $other->email = 'other@example.com';
    $other->save();
    $this->actingAs($other)->postJson($this->url, ['name' => 'Jo', 'email' => 'other@example.com', 'timezone' => 'Asia/Tokyo'])->assertForbidden();
    expect($other->refresh()->name)->toBe('Asha');
});

it('requires the current password for an email change and clears verification only on a change', function (): void {
    $data = ['name' => 'Jo', 'timezone' => 'Asia/Tokyo', 'email' => 'jo@example.com', 'original_email' => 'jo@example.com'];
    $this->postJson($this->url, $data)->assertOnlyJsonValidationErrors('current_password');
    expect($this->member->refresh()->email_verified_at)->not->toBeNull();
    $this->postJson($this->url, [...$data, 'current_password' => 'old password'])->assertRedirect('/staff/profile');
    $this->assertDatabaseHas('members', ['name' => 'Jo', 'email' => 'jo@example.com', 'email_verified_at' => null]);
});

it('checks sensitive changes even when a replacement form omits the default fields', function (): void {
    Panel::make('custom')->canAccessPanel(true)->profile(EditProfile::make()->form([TextInput::make('email')]))->register();
    $url = $this->get('/custom/profile', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    $this->postJson($url, ['email' => 'jo@example.com'])->assertOnlyJsonValidationErrors('current_password');
    $this->postJson($url, ['email' => 'not an email', 'current_password' => 'old password'])->assertOnlyJsonValidationErrors('email');
    expect($this->member->refresh()->email)->toBe('asha@example.com');
});

it('does not overwrite an account changed during form validation', function (): void {
    ProfileMember::query()->whereKey($this->member->getKey())->update(['email' => 'updated@example.com']);
    $this->postJson($this->url, ['email' => 'jo@example.com', 'name' => 'Jo', 'timezone' => 'Asia/Tokyo', 'current_password' => 'old password'])->assertForbidden();
    $this->assertDatabaseHas('members', ['name' => 'Asha', 'email' => 'updated@example.com']);
});

it('does not reapply email mutators to an untouched verified address', function (): void {
    ProfileMember::query()->whereKey($this->member->getKey())->update(['email' => 'Asha@example.com']);
    $this->member->refresh();
    $this->postJson($this->url, ['email' => 'Asha@example.com', 'name' => 'Jo', 'timezone' => 'Asia/Tokyo'])->assertRedirect('/staff/profile');
    expect($this->member->refresh()->email)->toBe('Asha@example.com')
        ->and($this->member->email_verified_at)->not->toBeNull();
});

it('removes an inherited profile, its link and verification routes', function (): void {
    $panel = Panel::make('private')->canAccessPanel(true)->profile()->userMenuItems(['profile' => static fn (Action $action): Action => $action->label('Me')])->emailChangeVerification()->profile(false);
    $panel->pages([Page::make('dashboard')])->register();
    $this->get('/private/profile')->assertNotFound();
    $this->get('/private/dashboard', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.panel.userMenu.before', []);
    expect($panel->getProfileUrl())->toBeNull()->and($panel->hasEmailChangeVerification())->toBeFalse();
});

it('gives required email verification priority over the profile redirect', function (): void {
    Notification::fake();
    $profile = EditProfile::make()->redirectUrl(static fn (ProfileMember $user): string => '/members/' . $user->name);
    Panel::make('verified')->login()->profile($profile)->canAccessPanel(true)->emailVerification()->register();
    $url = $this->get('/verified/profile', ['X-Inertia' => 'true'])->assertOk()->json('props.page.methodsUrl');
    DB::transaction(function () use ($url): void {
        $this->postJson($url, ['name' => 'Jo', 'email' => 'asha@example.com'])->assertRedirect('/members/Jo');
        $this->postJson($url, ['name' => 'Jo', 'email' => 'jo@example.com', 'current_password' => 'old password'])->assertRedirect('/verified/email-verification/prompt');
        Notification::assertNothingSent();
    });
    Notification::assertSentTo($this->member, VerifyEmail::class);
});

it('does not send ordinary verification to an address replaced before the commit callback', function (): void {
    Notification::fake();
    Panel::make('verified')->login()->profile()->canAccessPanel(true)->emailVerification()->register();
    $url = $this->get('/verified/profile', ['X-Inertia' => 'true'])->json('props.page.methodsUrl');
    DB::transaction(function () use ($url): void {
        $this->postJson($url, ['name' => 'Jo', 'email' => 'jo@example.com', 'current_password' => 'old password'])->assertRedirect('/verified/email-verification/prompt');
        ProfileMember::query()->whereKey($this->member->getKey())->update(['email' => 'later@example.com']);
    });
    Notification::assertNothingSent();
});

class ProfileMember extends User implements MustVerifyEmail
{
    use Notifiable;

    protected $table = 'members';

    public $timestamps = false;

    protected $authPasswordName = 'secret';

    public function setEmailAttribute(string $email): void
    {
        $this->attributes['email'] = strtolower($email);
    }
}

class MemberProfile extends EditProfile
{
    public function configureForm(FilamentSchema $schema): FilamentSchema
    {
        return $schema->components([
            $this->getNameFormComponent(),
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
            $this->getCurrentPasswordFormComponent(),
            TextInput::make('timezone')->required(),
        ]);
    }
}
