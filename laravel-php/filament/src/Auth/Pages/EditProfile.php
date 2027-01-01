<?php

namespace Filament\Auth\Pages;

use Closure;
use Filament\Actions\Action;
use Filament\Auth\EmailChange;
use Filament\Auth\UserPersistence;
use Filament\Context;
use Filament\Expression;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Localization;
use Filament\Notifications\Notification;
use Filament\Persistence\Operation;
use Filament\Schema;
use Filament\Schemas\Components\MultiFactorAuthentication;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\SimpleHeader;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use LogicException;
use SensitiveParameter;

class EditProfile extends AuthFormPage
{
    private const array EMAIL_RULES = ['required', 'string', 'email', 'max:255', 'not_regex:/[<>]/'];

    protected string | Closure | null $redirectUrl = null;

    private (Authenticatable & Model) | null $savedUser = null;

    public function redirectUrl(string | Closure | null $url): static
    {
        $this->redirectUrl = $url;

        return $this;
    }

    public function getRedirectUrl(): ?string
    {
        $url = app(Context::class)->evaluate($this->redirectUrl, parameters: ['user' => $this->getUser()]);

        return is_string($url) && filled($url) ? $url : null;
    }

    public function getSlug(): string
    {
        return 'profile';
    }

    public function isSimple(): bool
    {
        return $this->panel->isProfilePageSimple();
    }

    public function getHeaderComponent(): SimpleHeader
    {
        return parent::getHeaderComponent()->logo(false);
    }

    public function configureContent(Schema $schema): Schema
    {
        if ($this->content !== []) {
            return $schema;
        }

        $form = $this->getFormContentComponent();
        $after = $this->panel->hasMultiFactorAuthenticationPages() ? [$this->getMultiFactorAuthenticationContentComponent()] : [];

        return $schema->components($this->isSimple()
            ? [$this->getCardComponent($form, $after)]
            : [Section::make()->schema([$form]), ...$after]);
    }

    public function getMultiFactorAuthenticationContentComponent(): Section
    {
        return Section::make(static fn (): string => Localization::get('filament-panels::auth/pages/edit-profile.multi_factor_authentication.label'))
            ->compact()
            ->secondary()
            ->visible(fn (): bool => $this->panel->hasMultiFactorAuthentication($this->getUser()))
            ->schema([MultiFactorAuthentication::make()]);
    }

    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : Localization::get('filament-panels::auth/pages/edit-profile.label');
    }

    public function getSubmitActionLabel(): string
    {
        return Localization::get('filament-panels::auth/pages/edit-profile.form.actions.save.label');
    }

    public function getUser(): Authenticatable & Model
    {
        $user = $this->savedUser ?? Context::currentUser();

        if (! $user instanceof Model) {
            throw new LogicException('The authenticated user must be an Eloquent model to edit their profile.');
        }

        return $user;
    }

    protected function getDefaultSubheadingSchema(): Schema
    {
        $url = $this->panel->getHomeUrl();

        return $url === null ? Schema::make() : Schema::center(Action::make('back')
            ->label(static fn (): string => Localization::get('filament-panels::auth/pages/edit-profile.actions.back.label'))
            ->link()
            ->url($url));
    }

    protected function getDefaultFormComponents(): array
    {
        return [
            $this->getNameFormComponent(),
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
            $this->getCurrentPasswordFormComponent(),
        ];
    }

    public function getForm(): Schema
    {
        $schema = parent::getForm();

        return $schema->components([
            ...$schema->getComponents(),
            Hidden::make('original_email')
                ->label(static fn (): string => Localization::get('filament-panels::auth/pages/edit-profile.form.original_email.label'))
                ->default(fn (): mixed => $this->getUser()->getAttribute('email'))
                ->disabled()
                ->submitted(false),
        ]);
    }

    public function getFormContentComponent(): Form
    {
        $pendingEmail = null;
        $emailVersion = null;

        return parent::getFormContentComponent()
            ->subject($this->getUser(...))
            ->persistence(
                UserPersistence::make()
                    ->authorizeUsing(static function (Operation $operation, Model $subject): bool {
                        $user = Auth::user();

                        return in_array($operation, [Operation::Read, Operation::Update], true) && $user instanceof Model && $subject->is($user);
                    })
                    ->mutateDataBeforeFillUsing(static fn (#[SensitiveParameter] array $data): array => [...$data, 'password' => null])
                    ->mutateDataBeforeSaveUsing(function (#[SensitiveParameter] array $data, Model & Authenticatable $subject) use (&$pendingEmail): array {
                        $changingEmail = array_key_exists('email', $data) && $data['email'] !== $subject->getAttribute('email');
                        $changingPassword = array_key_exists('password', $data);
                        $account = $this->validateProfileUpdate($subject, $changingEmail, $changingPassword);

                        if ($changingEmail) {
                            $email = $this->submittedString($data, 'email');

                            if ($email !== request()->post('email')) {
                                throw ValidationException::withMessages(['email' => Localization::get('filament-panels::auth/validation.email_unchanged')]);
                            }

                            if ($this->panel->hasEmailChangeVerification($account)) {
                                // Sign the address the model will save, without changing the locked account.
                                $proposed = clone $account;
                                $proposed->setAttribute('email', $email);
                                $address = $this->submittedString(['email' => $proposed->getAttribute('email')], 'email');

                                if ($address !== $account->getAttribute('email')) {
                                    if ($address !== $email) {
                                        Validator::validate(['email' => $address], ['email' => self::EMAIL_RULES]);
                                    }

                                    $pendingEmail = $address;
                                }

                                unset($data['email']);
                            }
                        } else {
                            // An email mutator must not rewrite a legacy address on a name-only save.
                            unset($data['email']);
                        }

                        if ($changingPassword) {
                            $data['password'] = Hash::make($this->getNewPassword($data));
                        }

                        return $data;
                    })
                    ->afterUpdate(function (Model & Authenticatable $subject) use (&$pendingEmail, &$emailVersion): void {
                        $emailChanged = $subject->getAttribute('email') !== $this->getUser()->getAttribute('email');
                        // Redirects may run before an outer transaction commits and refreshes the guard.
                        $this->savedUser = $subject;

                        if ($emailChanged || $pendingEmail !== null) {
                            $emailVersion = app(EmailChange::class)->reserve($subject);
                        }

                        if ($emailChanged && $subject->hasAttribute('email_verified_at') && $subject->getAttribute('email_verified_at') !== null) {
                            $subject->setAttribute('email_verified_at', null);
                            abort_unless($subject->save(), 403);
                        }
                    })
                    ->afterSave(function (Model & Authenticatable $subject) use (&$pendingEmail, &$emailVersion): void {
                        $guard = Auth::guard();
                        $passwordChanged = $subject->getAuthPassword() !== $guard->user()?->getAuthPassword();
                        $guard->setUser($subject);

                        $key = 'password_hash_' . Auth::getDefaultDriver();

                        if ($guard instanceof SessionGuard && session()->has($key) && $passwordChanged) {
                            session()->put($key, $guard->hashPasswordForCookie($subject->getAuthPassword()));
                        }

                        if ($emailVersion !== null && ! app(EmailChange::class)->publish($this->panel, $subject, $pendingEmail, $emailVersion)) {
                            return;
                        }

                        if ($pendingEmail !== null) {
                            Notification::make()
                                ->title(Localization::get('filament-panels::auth/pages/edit-profile.notifications.email_change_verification_sent.title', ['email' => $pendingEmail]))
                                ->body(Localization::get('filament-panels::auth/pages/edit-profile.notifications.email_change_verification_sent.body', ['email' => $pendingEmail]))
                                ->success()
                                ->send();

                            return;
                        }

                        if ($emailVersion !== null && $this->panel->hasEmailVerification() && $subject instanceof MustVerifyEmail && ! $subject->hasVerifiedEmail()) {
                            $this->sendEmailVerificationNotification($subject);
                        }

                        Notification::make()->title(Localization::get('filament-panels::auth/pages/edit-profile.notifications.saved.title'))->success()->send();
                    }),
            )
            ->submitAction(static fn (Action $action): Action => $action->keyBindings(['mod+s'])->resetFormAfterSubmit());
    }

    private function validateProfileUpdate(Model & Authenticatable $subject, bool $changingEmail, bool $changingPassword): Model & Authenticatable
    {
        // A replacement schema may omit the default fields or their rules.
        if ($changingEmail || $changingPassword) {
            Validator::make(request()->request->all(), [
                'current_password' => ['bail', 'required', 'string', 'current_password'],
                ...($changingEmail ? ['email' => self::EMAIL_RULES] : []),
                ...($changingPassword ? ['password' => ['required', 'string', 'confirmed', Password::default()]] : []),
            ], ['current_password.current_password' => Localization::get('filament-panels::auth/validation.current_password')])->validate();
        }

        // @phpstan-ignore filament.directQuery (Profile edits lock the authenticated account on its own connection before tenant selection.)
        $query = $subject->newQuery()->whereKey($subject->getKey());
        $query->lockForUpdate();
        $account = $query->first();

        if (! $account instanceof Authenticatable || ! $this->panel->allowsAccess($account)
            || $account->getAuthPassword() !== $subject->getAuthPassword()
            || $account->getRawOriginal('email') !== $subject->getRawOriginal('email')
            || ($account->getRawOriginal('email_verified_at') === null) !== ($subject->getRawOriginal('email_verified_at') === null)) {
            abort(403);
        }

        return $account;
    }

    protected function getNameFormComponent(): TextInput
    {
        return parent::getNameFormComponent()->label(static fn (): string => Localization::get('filament-panels::auth/pages/edit-profile.form.name.label'));
    }

    protected function getEmailFormComponent(): TextInput
    {
        return parent::getEmailFormComponent()
            ->label(static fn (): string => Localization::get('filament-panels::auth/pages/edit-profile.form.email.label'))
            ->notRegex('/[<>]/')
            ->maxLength(255)
            ->unique(ignoreRecord: true);
    }

    protected function getPasswordFormComponent(): TextInput
    {
        return parent::getPasswordFormComponent()
            ->attribute(app($this->getUserModel())->getAuthPasswordName())
            // Missing controls are loaded independently of `mutateDataBeforeFillUsing()` on submission.
            ->fillUsing(static fn (): null => null)
            ->label(static fn (): string => Localization::get('filament-panels::auth/pages/edit-profile.form.password.label'))
            ->required(false)
            ->showAllValidationMessages()
            ->submitted(Expression::state('password')->isFilled());
    }

    protected function getPasswordConfirmationFormComponent(): TextInput
    {
        return parent::getPasswordConfirmationFormComponent()
            ->label(static fn (): string => Localization::get('filament-panels::auth/pages/edit-profile.form.password_confirmation.label'))
            ->visible(Expression::state('password')->isFilled());
    }

    protected function getCurrentPasswordFormComponent(): TextInput
    {
        return $this->getPasswordInput('current_password')
            ->label(static fn (): string => Localization::get('filament-panels::auth/pages/edit-profile.form.current_password.label'))
            ->autocomplete('current-password')
            ->currentPassword()
            ->validationMessages(static fn (): array => ['current_password' => Localization::get('filament-panels::auth/validation.current_password')])
            ->visible(Expression::state('password')->isFilled()->or(Expression::state('email')->isNot(Expression::state('original_email'))))
            ->submitted(false);
    }
}
