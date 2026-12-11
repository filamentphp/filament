<?php

namespace Filament\Auth\Pages;

use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Auth\MultiFactor\Contracts\MultiFactorAuthenticationProvider;
use Filament\Auth\Notifications\NoticeOfEmailChangeRequest;
use Filament\Auth\Notifications\VerifyEmail;
use Filament\Auth\Notifications\VerifyEmailChange;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Pages\Concerns;
use Filament\Pages\Page;
use Filament\Pages\PageConfiguration;
use Filament\Panel;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Enums\Alignment;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Facades\FilamentView;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Js;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use League\Uri\Components\Query;
use LogicException;
use SensitiveParameter;
use Throwable;

/**
 * @property-read Schema $form
 */
class EditProfile extends Page
{
    use Concerns\CanUseDatabaseTransactions;
    use Concerns\HasMaxWidth;
    use Concerns\HasTopbar;
    use WithRateLimiting;

    /**
     * @var array<string, mixed> | null
     */
    public ?array $data = [];

    protected static bool $isDiscovered = false;

    protected string $view;

    #[Unexposed]
    public function getLayout(): string
    {
        return static::$layout ?? (static::isSimple() ? 'filament-panels::components.layout.simple' : 'filament-panels::components.layout.index');
    }

    #[Unexposed]
    public static function isSimple(): bool
    {
        return Filament::isProfilePageSimple();
    }

    #[Unexposed]
    public function getView(): string
    {
        return $this->view ?? 'filament-panels::auth.pages.edit-profile';
    }

    #[Unexposed]
    public static function getLabel(): string
    {
        return static::$title ?? __('filament-panels::auth/pages/edit-profile.label');
    }

    #[Unexposed]
    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'profile';
    }

    #[Unexposed]
    public static function isTenantSubscriptionRequired(Panel $panel): bool
    {
        return false;
    }

    #[Unexposed]
    public function mount(): void
    {
        $this->fillForm();
    }

    #[Unexposed]
    public function getUser(): Authenticatable & Model
    {
        $user = Filament::auth()->user();

        if (! $user instanceof Model) {
            throw new LogicException('The authenticated user object must be an Eloquent model to allow the profile page to update it.');
        }

        return $user;
    }

    protected function fillForm(): void
    {
        $data = $this->getUser()->attributesToArray();

        $this->callHook('beforeFill');

        $data = $this->mutateFormDataBeforeFill($data);

        $this->form->fill($data);

        $this->callHook('afterFill');
    }

    #[Unexposed]
    public static function registerRoutes(Panel $panel, ?PageConfiguration $configuration = null): void
    {
        if (filled(static::getCluster())) {
            Route::name(static::prependClusterRouteBaseName($panel, ''))
                ->prefix(static::prependClusterSlug($panel, ''))
                ->group(fn () => static::routes($panel, $configuration));

            return;
        }

        static::routes($panel, $configuration);
    }

    #[Unexposed]
    public static function getRouteName(?Panel $panel = null): string
    {
        $panel ??= Filament::getCurrentOrDefaultPanel();

        return $panel->generateRouteName('auth.' . static::getRelativeRouteName($panel));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(#[SensitiveParameter] array $data): array
    {
        return $data;
    }

    #[Exposed]
    public function save(): void
    {
        try {
            $this->rateLimit(5);
        } catch (TooManyRequestsException $tooManyRequestsException) {
            $this->getRateLimitedNotification($tooManyRequestsException)?->send();

            return;
        }

        $rateLimitingKey = 'filament:auth:edit_profile:rate_limit:' . Filament::getUserScopedAuthIdentifier();

        if (RateLimiter::tooManyAttempts($rateLimitingKey, maxAttempts: 5)) {
            $this->getRateLimitedNotification(new TooManyRequestsException(
                static::class,
                'save',
                request()->ip(),
                RateLimiter::availableIn($rateLimitingKey),
            ))?->send();

            return;
        }

        RateLimiter::hit($rateLimitingKey);

        $user = $this->getUser();
        $emailForVerification = ($user instanceof MustVerifyEmail) ? $user->getEmailForVerification() : null;

        try {
            $this->beginDatabaseTransaction();

            $this->callHook('beforeValidate');

            $data = [];

            // Relationships are saved after this callback returns, so they are not saved when it halts.
            $this->form->getState(afterValidate: function (#[SensitiveParameter] array $state) use (&$data): void {
                $this->callHook('afterValidate');

                $data = $this->mutateFormDataBeforeSave($state);

                $this->callHook('beforeSave');
            });

            $this->handleRecordUpdate($user, $data);

            $this->callHook('afterSave');
        } catch (Halt $tooManyRequestsException) {
            $tooManyRequestsException->shouldRollbackDatabaseTransaction() ?
                $this->rollBackDatabaseTransaction() :
                $this->commitDatabaseTransaction();

            $this->discardUnsavedRecordChanges($user);

            return;
        } catch (Throwable $tooManyRequestsException) {
            $this->rollBackDatabaseTransaction();

            // Livewire runs the rest of the request's calls after a validation error, but not after other exceptions.
            if ($tooManyRequestsException instanceof ValidationException) {
                $this->discardUnsavedRecordChanges($user);
            }

            throw $tooManyRequestsException;
        }

        $this->commitDatabaseTransaction();

        $this->discardUnsavedRecordChanges($user, hasSucceeded: true);

        if (request()->hasSession() && array_key_exists('password', $data)) {
            request()->session()->put([
                'password_hash_' . Filament::getAuthGuard() => $data['password'],
            ]);
        }

        $this->data['password'] = null;
        $this->data['passwordConfirmation'] = null;

        if (($user instanceof MustVerifyEmail) && ($user->getEmailForVerification() !== $emailForVerification)) {
            $this->sendEmailVerificationNotification($user);
        }

        $this->getSavedNotification()?->send();

        $panel = Filament::getCurrentOrDefaultPanel();

        if (
            static::isEmailVerificationRequired($panel) &&
            ($user instanceof MustVerifyEmail) &&
            (! $user->hasVerifiedEmail()) &&
            filled($emailVerificationPromptUrl = $panel->getEmailVerificationPromptUrl())
        ) {
            $this->redirect($emailVerificationPromptUrl, navigate: FilamentView::hasSpaMode($emailVerificationPromptUrl));

            return;
        }

        if ($redirectUrl = $this->getRedirectUrl()) {
            $this->redirect($redirectUrl, navigate: FilamentView::hasSpaMode($redirectUrl));
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, #[SensitiveParameter] array $data): Model
    {
        if (Filament::hasEmailChangeVerification() && array_key_exists('email', $data)) {
            $this->sendEmailChangeVerification($record, $data['email']);

            unset($data['email']);
        }

        $record->fill($data);

        $shouldInvalidateEmailVerification = ($record instanceof MustVerifyEmail) && $record->isDirty('email');
        $originalEmailVerifiedAt = $record->getOriginal('email_verified_at');

        if ($shouldInvalidateEmailVerification) {
            $record->setAttribute('email_verified_at', null);
        }

        if (! $record->save()) {
            $record->refresh();

            throw (new Halt)->rollBackDatabaseTransaction();
        }

        if (
            $shouldInvalidateEmailVerification &&
            $record->wasChanged('email') &&
            ($record->getAttributeValue('email_verified_at') === null)
        ) {
            // The record was loaded when the request started, so if another request has verified the previous email
            // address since then, `email_verified_at` was not dirty, was not saved, and needs to be cleared now.
            $record->newModelQuery()
                ->whereKey($record->getKey())
                ->where('email', $record->getRawOriginal('email'))
                ->whereNotNull('email_verified_at')
                ->update(['email_verified_at' => null]);
        }

        if (
            $shouldInvalidateEmailVerification &&
            (! $record->wasChanged('email')) &&
            ($originalEmailVerifiedAt !== null) &&
            ($record->getAttributeValue('email_verified_at') === null)
        ) {
            $record->newModelQuery()
                ->whereKey($record->getKey())
                ->where('email', $record->getAttributeValue('email'))
                ->whereNull('email_verified_at')
                ->update(['email_verified_at' => $originalEmailVerifiedAt]);

            $record->refresh();
        }

        return $record;
    }

    protected function sendEmailVerificationNotification(Model $record): void
    {
        if (! Filament::hasEmailVerification()) {
            return;
        }

        if (! $record instanceof MustVerifyEmail) {
            return;
        }

        if ($record->hasVerifiedEmail()) {
            return;
        }

        if (! method_exists($record, 'notify')) {
            $recordClass = $record::class;

            throw new LogicException("Model [{$recordClass}] does not have a [notify()] method.");
        }

        $notification = app(VerifyEmail::class);
        $notification->url = Filament::getVerifyEmailUrl($record);

        $record->notify($notification);
    }

    protected function sendEmailChangeVerification(Model $record, string $newEmail): void
    {
        if ($record->getAttributeValue('email') === $newEmail) {
            return;
        }

        $notification = app(VerifyEmailChange::class);
        $notification->url = Filament::getVerifyEmailChangeUrl($record, $newEmail);

        $verificationQuery = Query::fromUri($notification->url);
        $verificationSignature = $verificationQuery->get('signature');

        cache()->put(
            "filament:auth:email_change:verification:{$verificationSignature}",
            true,
            ttl: Carbon::createFromTimestamp((int) $verificationQuery->get('expires')),
        );

        $notice = app(NoticeOfEmailChangeRequest::class, [/** @phpstan-ignore-line */
            'blockVerificationUrl' => Filament::getBlockEmailChangeVerificationUrl($record, $newEmail, $verificationSignature),
            'newEmail' => $newEmail,
        ]);

        if ($record instanceof HasLocalePreference) {
            $notice->locale($record->preferredLocale());
        }

        Notification::route('mail', method_exists($record, 'routeNotificationFor') ? $record->routeNotificationFor('mail', $notice) : $record->getAttributeValue('email'))
            ->notify($notice);

        $newEmailRecipient = $this->getEmailChangeVerificationRecipientWithNewEmail($record, $notification, $newEmail);

        if ($record instanceof HasLocalePreference) {
            $notification->locale($record->preferredLocale());
        }

        Notification::route('mail', $newEmailRecipient)
            ->notify($notification);

        $this->getEmailChangeVerificationSentNotification($newEmail)?->send();

        $this->data['email'] = $record->getAttributeValue('email');
    }

    /**
     * @return string | array<string, string>
     */
    protected function getEmailChangeVerificationRecipientWithNewEmail(Model $record, VerifyEmailChange $notification, string $newEmail): string | array
    {
        if (! method_exists($record, 'routeNotificationForMail')) {
            return $newEmail;
        }

        $recipient = $record->routeNotificationForMail($notification);
        $currentEmail = $record->getAttributeValue('email');

        if (
            (! is_array($recipient))
            || (! array_key_exists($currentEmail ?? '', $recipient))
        ) {
            return $newEmail;
        }

        return [$newEmail => $recipient[$currentEmail]];
    }

    protected function getSavedNotification(): ?FilamentNotification
    {
        $title = $this->getSavedNotificationTitle();

        if (blank($title)) {
            return null;
        }

        return FilamentNotification::make()
            ->success()
            ->title($title);
    }

    protected function getEmailChangeVerificationSentNotification(string $newEmail): ?FilamentNotification
    {
        return FilamentNotification::make()
            ->success()
            ->title(__('filament-panels::auth/pages/edit-profile.notifications.email_change_verification_sent.title', ['email' => e($newEmail)]))
            ->body(__('filament-panels::auth/pages/edit-profile.notifications.email_change_verification_sent.body', ['email' => e($newEmail)]));
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return __('filament-panels::auth/pages/edit-profile.notifications.saved.title');
    }

    protected function getRateLimitedNotification(TooManyRequestsException $exception): ?FilamentNotification
    {
        return FilamentNotification::make()
            ->title(__('filament-panels::auth/pages/edit-profile.notifications.throttled.title', [
                'seconds' => $exception->secondsUntilAvailable,
                'minutes' => $exception->minutesUntilAvailable,
            ]))
            ->body(array_key_exists('body', __('filament-panels::auth/pages/edit-profile.notifications.throttled') ?: []) ? __('filament-panels::auth/pages/edit-profile.notifications.throttled.body', [
                'seconds' => $exception->secondsUntilAvailable,
                'minutes' => $exception->minutesUntilAvailable,
            ]) : null)
            ->danger();
    }

    protected function getRedirectUrl(): ?string
    {
        return null;
    }

    protected function getNameFormComponent(): Component
    {
        return TextInput::make('name')
            ->label(__('filament-panels::auth/pages/edit-profile.form.name.label'))
            ->required()
            ->maxLength(255)
            ->autofocus();
    }

    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('email')
            ->label(__('filament-panels::auth/pages/edit-profile.form.email.label'))
            ->email()
            ->notRegex('/[<>]/')
            ->required()
            ->maxLength(255)
            ->unique(ignoreRecord: true)
            ->live(debounce: 500);
    }

    protected function getPasswordFormComponent(): Component
    {
        return TextInput::make('password')
            ->label(__('filament-panels::auth/pages/edit-profile.form.password.label'))
            ->validationAttribute(__('filament-panels::auth/pages/edit-profile.form.password.validation_attribute'))
            ->password()
            ->revealable(filament()->arePasswordsRevealable())
            ->rule(Password::default())
            ->showAllValidationMessages()
            ->autocomplete('new-password')
            ->dehydrated(fn (TextInput $component, #[SensitiveParameter] $state): bool => filled($state) && $component->isSaved())
            ->dehydrateStateUsing(fn (#[SensitiveParameter] $state): string => Hash::make($state))
            ->live(debounce: 500)
            ->same('passwordConfirmation');
    }

    protected function getPasswordConfirmationFormComponent(): Component
    {
        return TextInput::make('passwordConfirmation')
            ->label(__('filament-panels::auth/pages/edit-profile.form.password_confirmation.label'))
            ->validationAttribute(__('filament-panels::auth/pages/edit-profile.form.password_confirmation.validation_attribute'))
            ->password()
            ->autocomplete('new-password')
            ->revealable(filament()->arePasswordsRevealable())
            ->required()
            ->visible(fn (Get $get): bool => filled($get('password')))
            ->dehydrated(false);
    }

    protected function getCurrentPasswordFormComponent(): Component
    {
        return TextInput::make('currentPassword')
            ->label(__('filament-panels::auth/pages/edit-profile.form.current_password.label'))
            ->validationAttribute(__('filament-panels::auth/pages/edit-profile.form.current_password.validation_attribute'))
            ->belowContent(__('filament-panels::auth/pages/edit-profile.form.current_password.below_content'))
            ->password()
            ->autocomplete('current-password')
            // Stop before `current_password` hashes state that failed type validation.
            ->rule('bail')
            ->string()
            ->currentPassword(guard: Filament::getAuthGuard())
            ->revealable(filament()->arePasswordsRevealable())
            ->required()
            ->visible(fn (Get $get): bool => filled($get('password')) || ($get('email') !== $this->getUser()->getAttributeValue('email')))
            ->dehydrated(false);
    }

    #[Unexposed]
    public function defaultForm(Schema $schema): Schema
    {
        return $schema
            ->inlineLabel(! static::isSimple())
            ->model($this->getUser())
            ->operation('edit')
            ->statePath('data');
    }

    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getNameFormComponent(),
                $this->getEmailFormComponent(),
                $this->getPasswordFormComponent(),
                $this->getPasswordConfirmationFormComponent(),
                $this->getCurrentPasswordFormComponent(),
            ]);
    }

    /**
     * @return array<Action | ActionGroup>
     */
    protected function getFormActions(): array
    {
        return [
            $this->getSaveFormAction(),
            $this->getCancelFormAction(),
        ];
    }

    protected function getCancelFormAction(): Action
    {
        return $this->backAction();
    }

    protected function getSaveFormAction(): Action
    {
        return Action::make('save')
            ->label(__('filament-panels::auth/pages/edit-profile.form.actions.save.label'))
            ->submit('save')
            ->keyBindings(['mod+s']);
    }

    protected function hasFullWidthFormActions(): bool
    {
        return false;
    }

    #[Unexposed]
    public function getFormActionsAlignment(): string | Alignment
    {
        return Alignment::Start;
    }

    #[Unexposed]
    public function getTitle(): string | Htmlable
    {
        return static::getLabel();
    }

    #[Unexposed]
    public static function getSlug(?Panel $panel = null): string
    {
        return static::$slug ?? 'profile';
    }

    #[Unexposed]
    public function hasLogo(): bool
    {
        return false;
    }

    /**
     * @deprecated Use `getCancelFormAction()` instead.
     */
    #[Unexposed]
    public function backAction(): Action
    {
        $url = filament()->getUrl();

        return Action::make('back')
            ->label(__('filament-panels::auth/pages/edit-profile.actions.cancel.label'))
            ->alpineClickHandler(
                FilamentView::hasSpaMode($url)
                    ? 'document.referrer ? window.history.back() : Livewire.navigate(' . Js::from($url) . ')'
                    : 'document.referrer ? window.history.back() : (window.location.href = ' . Js::from($url) . ')',
            )
            ->color('gray');
    }

    protected function getLayoutData(): array
    {
        return [
            'hasTopbar' => $this->hasTopbar(),
            'maxContentWidth' => $maxContentWidth = $this->getMaxWidth() ?? $this->getMaxContentWidth(),
            'maxWidth' => $maxContentWidth,
        ];
    }

    #[Unexposed]
    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getFormContentComponent(),
                ...Arr::wrap($this->getMultiFactorAuthenticationContentComponent()),
            ]);
    }

    #[Unexposed]
    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('save')
            ->footer([
                Actions::make($this->getFormActions())
                    ->alignment($this->getFormActionsAlignment())
                    ->fullWidth($this->hasFullWidthFormActions())
                    ->sticky((! static::isSimple()) && $this->areFormActionsSticky())
                    ->key('form-actions'),
            ]);
    }

    #[Unexposed]
    public function getMultiFactorAuthenticationContentComponent(): ?Component
    {
        if (! Filament::hasMultiFactorAuthentication()) {
            return null;
        }

        $user = Filament::auth()->user();

        return Section::make()
            ->label(__('filament-panels::auth/pages/edit-profile.multi_factor_authentication.label'))
            ->compact()
            ->divided()
            ->secondary()
            ->schema(collect(Filament::getMultiFactorAuthenticationProviders())
                ->sortBy(fn (MultiFactorAuthenticationProvider $multiFactorAuthenticationProvider): int => $multiFactorAuthenticationProvider->isEnabled($user) ? 0 : 1)
                ->map(fn (MultiFactorAuthenticationProvider $multiFactorAuthenticationProvider): Component => Group::make($multiFactorAuthenticationProvider->getManagementSchemaComponents())
                    ->statePath($multiFactorAuthenticationProvider->getId()))
                ->all());
    }
}
