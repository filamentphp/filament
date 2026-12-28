<?php

namespace Filament\Panel\Concerns;

use Closure;
use Filament\Actions\Action;
use Filament\Auth\EmailChange;
use Filament\Auth\Pages\EditProfile;
use Filament\Context;
use Filament\Http\MethodController;
use Filament\Http\PageContinuation;
use Filament\Panel;
use Filament\Schema;
use Filament\Subject\SubjectScope;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Inertia\Response;
use LogicException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

trait HasProfile
{
    /** @var EditProfile | class-string<EditProfile> | null */
    protected EditProfile | string | null $profilePage = null;

    protected bool $isProfilePageSimple = true;

    protected ?Action $profileAction = null;

    /** @var (Closure(Action): (Action | null | void)) | null */
    protected ?Closure $modifyProfileActionUsing = null;

    protected bool | Closure $hasEmailChangeVerification = false;

    protected string $emailChangeVerificationRoutePrefix = 'email-change-verification';

    protected string $emailChangeVerificationRouteSlug = 'verify';

    /** @param EditProfile | class-string<EditProfile> | bool | null $page */
    public function profile(EditProfile | string | bool | null $page = EditProfile::class, bool $isSimple = true): static
    {
        $this->profilePage = is_bool($page) ? ($page ? EditProfile::class : null) : $page;

        if ($this->profilePage === null) {
            $this->modifyProfileActionUsing = null;
            $this->hasEmailChangeVerification = false;
        }

        return $this->simpleProfilePage($isSimple);
    }

    public function hasProfile(): bool
    {
        return $this->profilePage !== null;
    }

    public function getProfilePage(): ?EditProfile
    {
        $page = $this->profilePage;

        if (is_string($page)) {
            $page = app($page, ['panel' => $this]);
        }

        return $page?->forPanel($this);
    }

    public function simpleProfilePage(bool $condition = true): static
    {
        $this->isProfilePageSimple = $condition;

        return $this;
    }

    public function isProfilePageSimple(): bool
    {
        return $this->isProfilePageSimple;
    }

    /** @param array<string, mixed> $parameters */
    public function getProfileUrl(array $parameters = []): ?string
    {
        $page = $this->getProfilePage();

        if ($page === null) {
            return null;
        }

        return rtrim($this->path, '/') . '/' . $page->getSlug() . ($parameters === [] ? '' : '?' . Arr::query($parameters));
    }

    /** @param (Closure(Action): (Action | null | void)) | null $callback */
    public function profileAction(?Closure $callback): static
    {
        $this->modifyProfileActionUsing = $callback;

        return $this;
    }

    public function emailChangeVerification(bool | Closure $condition = true): static
    {
        $this->hasEmailChangeVerification = $condition;

        return $this;
    }

    public function hasEmailChangeVerification(?Authenticatable $user = null): bool
    {
        $context = app(Context::class);
        $user ??= Context::currentUser();

        if ($user instanceof Authenticatable) {
            $context = $context->withSubjectScope(new SubjectScope($user::class, $user));
        }

        return $context->evaluateBoolean($this->hasEmailChangeVerification, parameters: ['user' => $user]);
    }

    public function emailChangeVerificationRoutePrefix(string $prefix): static
    {
        $this->emailChangeVerificationRoutePrefix = trim($prefix, '/');

        return $this;
    }

    public function emailChangeVerificationRouteSlug(string $slug): static
    {
        $this->emailChangeVerificationRouteSlug = trim($slug, '/');

        return $this;
    }

    public function getEmailChangeVerificationRoutePrefix(): string
    {
        return '/' . $this->emailChangeVerificationRoutePrefix;
    }

    public function getEmailChangeVerificationRouteSlug(string $suffix): string
    {
        return '/' . $this->emailChangeVerificationRouteSlug . $suffix;
    }

    /** @param array<string, mixed> $parameters */
    public function getVerifyEmailChangeUrl(Model $user, string $newEmail, array $parameters = []): string
    {
        return URL::temporarySignedRoute(
            "filament.{$this->id}.auth.email-change-verification.verify",
            now()->addMinutes(config()->integer('auth.verification.expire', 60)),
            ['id' => $user->getKey(), 'email' => Crypt::encryptString($newEmail), ...$parameters],
        );
    }

    /** @param array<string, mixed> $parameters */
    public function getBlockEmailChangeVerificationUrl(Model $user, string $newEmail, string $verificationSignature, array $parameters = []): string
    {
        return URL::temporarySignedRoute(
            "filament.{$this->id}.auth.email-change-verification.block-verification",
            now()->addMinutes(config()->integer('auth.verification.expire', 60)),
            ['id' => $user->getKey(), 'email' => Crypt::encryptString($newEmail), 'verificationSignature' => $verificationSignature, ...$parameters],
        );
    }

    /** @param array<string, bool> $slugs */
    protected function validateProfile(array &$slugs): void
    {
        $page = $this->getProfilePage();

        if ($page === null) {
            if ($this->modifyProfileActionUsing !== null || $this->hasEmailChangeVerification !== false) {
                throw new LogicException("Panel [{$this->id}] needs `profile()` to configure its profile action or email change verification.");
            }

            return;
        }

        if ($this->canAccessPanel === null) {
            throw new LogicException("Panel [{$this->id}] needs an explicit `canAccessPanel()` decision when using `profile()`.");
        }

        if (isset($slugs[$page->getSlug()])) {
            throw new LogicException("Panel [{$this->id}] has more than one page with the slug [{$page->getSlug()}].");
        }

        $slugs[$page->getSlug()] = true;
        $page->validate();
        $action = Action::make('profile')->label($page->getTitle(...))->color('gray')->url($this->getProfileUrl());

        if ($this->modifyProfileActionUsing !== null) {
            $result = ($this->modifyProfileActionUsing)($action);

            if ($result instanceof Action) {
                $action = $result;
            }
        }

        $this->profileAction = $action;
        Schema::validate([$this->profileAction]);

        if (! $this->profileAction->isUrlAction()) {
            throw new LogicException("Panel [{$this->id}] needs a URL action without a modal for `profileAction()`.");
        }
    }

    protected function registerProfileRoutes(): void
    {
        $slug = $this->getProfilePage()?->getSlug() ?? throw new LogicException('A profile page is required.');
        Route::get($slug, static fn (Request $request): Response => Panel::fromRequest($request)->renderProfile($request))
            ->defaults('filamentPanel', $this->id)
            ->name('profile');
        Route::post($slug, static fn (Request $request): HttpResponse => Panel::fromRequest($request)->submitProfile($request))
            ->middleware('throttle:filament-auth')
            ->defaults('filamentPanel', $this->id)
            ->defaults('screen', 'profile')
            ->name('profile.submit');

        if ($this->hasEmailChangeVerification !== false) {
            foreach (['verify' => '', 'block-verification' => '/block'] as $name => $suffix) {
                Route::get($this->getEmailChangeVerificationRoutePrefix() . $this->getEmailChangeVerificationRouteSlug('/{id}/{email}' . $suffix), EmailChange::class)
                    ->middleware(['signed', 'throttle:filament-auth'])
                    ->defaults('filamentPanel', $this->id)
                    ->defaults('screen', $name)
                    ->name('email-change-verification.' . $name);
            }
        }
    }

    /** @internal */
    public function renderProfile(Request $request): Response
    {
        $page = $this->getProfilePage() ?? abort(404);
        $page->getAccessAuthorizationResponse()->authorize();

        return $this->renderPage(
            $request,
            $page,
            PageContinuation::url($request),
            $this->getProps($page->isSimple() || $this->hasTenancy() ? null : $page),
        );
    }

    /** @internal */
    public function submitProfile(Request $request): HttpResponse
    {
        $url = PageContinuation::url($request);
        $page = $this->getProfilePage() ?? abort(404);
        $page->getAccessAuthorizationResponse()->authorize();

        if ($response = app(MethodController::class)->handle($request, $page, 'form')) {
            return $response;
        }

        $user = $page->getUser();

        if ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail() && $this->isEmailVerificationRequired($user)) {
            return redirect($this->authUrl('verifyEmail'));
        }

        return redirect($page->getRedirectUrl() ?? $url);
    }
}
