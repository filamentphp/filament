<?php

namespace Filament\Http;

use Filament\Auth\Events\Registered;
use Filament\Auth\Notifications\ResetPassword;
use Filament\Auth\Notifications\VerifyEmail;
use Filament\Panel;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AuthController
{
    public function show(Request $request, string $filamentPanel, string $screen): Response | RedirectResponse
    {
        $panel = $this->panel($filamentPanel);
        $user = Auth::user();

        if ($user && ($screen !== 'verifyEmail' || ($user instanceof MustVerifyEmail && $user->hasVerifiedEmail()))) {
            abort_unless($panel->allowsAccess($user), 403);

            return $panel->redirectAfterLogin($request);
        }

        return $panel->renderAuth($request, $screen);
    }

    public function login(Request $request, string $filamentPanel): RedirectResponse
    {
        abort_if(Auth::check(), 403);
        $panel = $this->panel($filamentPanel);
        $credentials = $request->validate(['email' => ['required', 'string', 'email'], 'password' => ['required', 'string']]);

        /** @var SessionGuard $guard */
        $guard = Auth::guard();

        if (! $guard->attemptWhen($credentials, $panel->allowsAccess(...), $request->boolean('remember'))) {
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        $verification = $request->session()->pull("filament.{$filamentPanel}.verification");

        if (is_string($verification)) {
            return redirect($verification);
        }

        return $panel->redirectAfterLogin($request);
    }

    public function logout(Request $request, string $filamentPanel): RedirectResponse
    {
        abort_if(Auth::guest(), 401);
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();

        return redirect($this->panel($filamentPanel)->authUrl('login'));
    }

    public function register(Request $request, string $filamentPanel): RedirectResponse
    {
        abort_if(Auth::check(), 403);
        $panel = $this->panel($filamentPanel);
        $provider = config()->string('auth.guards.' . Auth::getDefaultDriver() . '.provider');
        /** @var class-string<Model&Authenticatable> $model */
        $model = config()->string("auth.providers.{$provider}.model");
        /** @var array{name: string, email: string, password: string} $data */
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique($model)],
            'password' => ['required', 'string', 'confirmed', PasswordRule::defaults()],
        ]);

        $user = app($model);

        try {
            $user->getConnection()->transaction(static function () use ($user, $data, $panel): void {
                $user->forceFill([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    $user->getAuthPasswordName() => Hash::make($data['password']),
                ]);
                abort_unless($user->save(), 403);
                abort_unless($panel->allowsAccess($user->refresh()), 403);
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Another registration may have claimed the email since validation.
            $request->validate(['email' => [Rule::unique($model)]]);

            throw $exception;
        }

        event(app(Registered::class, ['user' => $user]));

        if ($panel->hasEmailVerification() && $user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            Notification::send($user, app(VerifyEmail::class, ['panel' => $filamentPanel]));
        }

        Auth::login($user);

        return $panel->redirectAfterLogin($request);
    }

    public function forgotPassword(Request $request, string $filamentPanel): RedirectResponse
    {
        abort_if(Auth::check(), 403);
        $panel = $this->panel($filamentPanel);
        $credentials = $request->validate(['email' => ['required', 'string', 'email']]);

        app(Timebox::class)->call(static function () use ($panel, $filamentPanel, $credentials): void {
            // A denied request must not replace a reset token issued by another panel.
            $user = Password::getUser($credentials);

            if (! $user instanceof Authenticatable || ! $panel->allowsAccess($user)) {
                return;
            }

            Password::sendResetLink($credentials, static function (Authenticatable & CanResetPassword $user, string $token) use ($panel, $filamentPanel): void {
                if ($panel->allowsAccess($user)) {
                    Notification::send($user, app(ResetPassword::class, ['token' => $token, 'panel' => $filamentPanel]));
                    event(new PasswordResetLinkSent($user));
                }
            });
        }, config()->integer('auth.timebox_duration', 200_000));

        return redirect($panel->authUrl('forgotPassword'))->with("filament.{$filamentPanel}.status", 'If your account exists, we’ve emailed you a password reset link.');
    }

    public function resetPassword(Request $request, string $filamentPanel): RedirectResponse
    {
        abort_if(Auth::check(), 403);
        $panel = $this->panel($filamentPanel);
        $credentials = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::defaults()],
        ]);

        $result = Password::reset($credentials, static function (Model & Authenticatable $user, string $password) use ($panel): void {
            abort_unless($panel->allowsAccess($user), 403);

            $user->forceFill([$user->getAuthPasswordName() => Hash::make($password)]);
            $user->setRememberToken(Str::random(60));
            abort_unless($user->save(), 403);
            event(new PasswordReset($user));
        });

        if ($result !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'This password reset link is invalid or has expired.']);
        }

        return redirect($panel->authUrl('login'))->with("filament.{$filamentPanel}.status", 'Your password has been reset.');
    }

    public function verifyEmail(Request $request, string $filamentPanel): RedirectResponse
    {
        $user = $request->user();
        $panel = $this->panel($filamentPanel);

        if ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            Notification::send($user, app(VerifyEmail::class, ['panel' => $filamentPanel]));

            return redirect($panel->authUrl('verifyEmail'))->with("filament.{$filamentPanel}.status", 'A new verification link has been sent.');
        }

        return $panel->redirectAfterLogin($request);
    }

    public function verify(EmailVerificationRequest $request, string $id, string $hash, string $filamentPanel): RedirectResponse
    {
        $request->fulfill();

        return $this->panel($filamentPanel)->redirectAfterLogin($request);
    }

    protected function panel(string $id): Panel
    {
        /** @var Panel $panel */
        $panel = app('filament.panels.' . $id);

        return $panel;
    }
}
