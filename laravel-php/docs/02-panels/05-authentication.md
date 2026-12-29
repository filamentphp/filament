---
title: Authentication
---

## Introduction

Use `login()` to give a panel a login page and a sign-out button. You must also specify who may use the panel with `canAccessPanel()`:

```php
use App\Models\User;
use Filament\Panel;

Panel::make('admin')
    ->login()
    ->canAccessPanel(static fn (User $user): bool => $user->can('access-admin'))
    ->register();
```

The built-in login and registration forms check access before signing the user in. Filament checks the signed-in user again before redirecting and on each protected panel request. [Authorize the records](../security/authorizing-users) a user may see or change separately.

All panels use Laravel's default session guard. A user who signs in to one panel can open any other panel that allows them, and signing out ends the application session. Keep the `remember_token` column on your users table for the "Remember me" checkbox.

Serve the panel over HTTPS or localhost so Inertia can encrypt its browser history. If your application already has routes such as `/login` and `/logout`, give the panel its own path, such as `/admin`, to avoid route conflicts.

After sign-in, Filament returns the user to the requested page or redirects them to the panel's path. If you remove all panel pages, register a route at that path that returns an Inertia page or an Inertia location response for a full-page visit.

You may enable [multi-factor authentication](multi-factor-authentication) with the built-in login page or your own. The built-in page doesn't run your application's login controller. Keep your [application's middleware](overview#protecting-a-panel) for any additional sign-in requirements.

## Checking panel access without a login page

Use `canAccessPanel()` without `login()` to check users signed in through your application. Filament returns `401` for guests and `403` for users who don't have access:

```php
use App\Models\User;
use Filament\Panel;

Panel::make('projects')
    ->canAccessPanel(static fn (User $user): bool => $user->can('access-projects'))
    ->register();
```

## Enabling registration

Use `registration()` to let visitors create an account with their name, email address and password. Use `canAccessPanel(true)` only if every authenticated user may enter this panel:

```php
use Filament\Panel;

Panel::make('app')
    ->login()
    ->canAccessPanel(true)
    ->registration()
    ->register();
```

Filament creates a user with the guard's Eloquent model and signs them in after the transaction commits. Give the `email` column a unique index. If the panel denies access, Filament rolls back the registration.

If your middleware wraps registration in a database transaction, commit it before Laravel's `StartSession` middleware saves the session. Otherwise, the browser won't receive the signed-in session.

### Saving additional registration fields

The registration form uses [model persistence](../forms/persistence). To save the user's time zone, add a `timezone` column to your users table and pass this page to `registration(Register::class)`:

```php
namespace App\Filament\Pages;

use Filament\Auth\Pages\Register as BaseRegister;
use Filament\Forms\Components\TextInput;
use Filament\Schema;

class Register extends BaseRegister
{
    public function configureForm(Schema $schema): Schema
    {
        return $schema->components([
            ...$schema->getComponents(),
            TextInput::make('timezone')
                ->required()
                ->rule('timezone'),
        ]);
    }
}
```

Only add fields visitors may set on their own account. Use `submitted(false)` on fields you want to validate without saving, such as a terms checkbox.

To transform a value before saving it, use `submitUsing()` on the field.

## Enabling password resets

Use `passwordReset()` to add a link to the login page. Configure [Laravel's password broker](https://laravel.com/docs/passwords) for the same user provider as your session guard and set up mail delivery:

```php
use Filament\Panel;

Panel::make('app')
    ->login()
    ->canAccessPanel(true)
    ->passwordReset()
    ->register();
```

Use the `Notifiable` trait on an Eloquent model that implements `Illuminate\Contracts\Auth\CanResetPassword`, as Laravel's default user does. For the database broker, run the migration that creates the `password_reset_tokens` table.

The link in the email opens the panel that sent it. Changing a password changes it for the entire application.

## Requiring email verification

Implement [Laravel's `MustVerifyEmail` contract](https://laravel.com/docs/verification) on your user model, use the `Notifiable` trait and configure mail delivery. Use `emailVerification()` to require a verified email address before users may open the panel:

```php
use Filament\Panel;

Panel::make('app')
    ->login()
    ->canAccessPanel(true)
    ->registration()
    ->passwordReset()
    ->emailVerification()
    ->register();
```

Filament sends a verification link on registration and lets signed-in users request another. Listen for `Filament\Auth\Events\Registered` for registrations through the panel and `Illuminate\Auth\Events\Verified` for successful verification.

### Verifying email addresses without a login page

If your application signs users in, you may use `emailVerification()` with `canAccessPanel()` without enabling `login()`:

```php
use App\Models\User;
use Filament\Panel;

Panel::make('projects')
    ->canAccessPanel(static fn (User $user): bool => $user->can('access-projects'))
    ->emailVerification()
    ->register();
```

Users who haven't verified their address can request a link from the verification prompt. They must be signed in to the same account to open the link. Without `login()`, guests receive `401` instead of a redirect to a login page.

The built-in registration, password reset and sign-out features still require `login()`.

### Making email verification optional

Use `emailVerification(isRequired: false)` to send verification links without blocking access to the panel. To require verification for some users, pass a callback to `requiresEmailVerification()`:

```php
use App\Models\User;
use Filament\Panel;

Panel::make('projects')
    ->login()
    ->canAccessPanel(true)
    ->emailVerification()
    ->requiresEmailVerification(static fn (User $user): bool => $user->can('manage-projects'))
    ->register();
```

## Enabling a profile page

Use `profile()` to let users edit their name, email address and password. Configure an Eloquent user model for the default session guard. You may enable the profile without `login()` if your application signs users in:

```php
use Filament\Panel;

Panel::make('app')
    ->login()
    ->canAccessPanel(true)
    ->profile()
    ->register();
```

The profile belongs to the signed-in user. On tenant panels, it omits tenant navigation because no tenant is selected.

Changing the email address or password requires the current password. Leaving the new password blank keeps the existing one.

By default, Filament displays the profile on a simple page. To use the panel layout, call `profile(isSimple: false)`. Use `getProfileUrl()` to link to the page and `profile(false)` to remove it.

To redirect users after saving, pass `EditProfile::make()->redirectUrl('/app/dashboard')` to `profile()` or override `getRedirectUrl()` on your page. Required email verification takes precedence over the redirect.

<DynamicSetting language="php" methods="redirectUrl()" expressions="none" />

### Saving additional profile fields

Pass a page class to `profile(EditProfile::class)` to extend the default form. For example, if your users table has a `timezone` column, [model persistence](../forms/persistence) loads and saves it with the other fields:

```php
namespace App\Filament\Pages;

use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Forms\Components\TextInput;
use Filament\Schema;

class EditProfile extends BaseEditProfile
{
    public function configureForm(Schema $schema): Schema
    {
        return $schema->components([
            ...$schema->getComponents(),
            TextInput::make('timezone')
                ->required()
                ->rule('timezone'),
        ]);
    }
}
```

Only add fields users may edit on their own account. Submit the profile email address and password unchanged, without field transformations.

To [replace the layout](#customizing-the-page-layout), include `getFormContentComponent()` in your `configureContent()` schema.

### Verifying a new email address

By default, changing the email address clears `email_verified_at`. If you enabled `emailVerification()`, Filament sends a verification link to the new address.

Use `emailChangeVerification()` to keep the current address until the user verifies the new one. Give the `email` column a unique index, configure mail delivery and use a shared [cache store with atomic locks](https://laravel.com/docs/cache#atomic-locks):

```php
use Filament\Panel;

Panel::make('app')
    ->login()
    ->canAccessPanel(true)
    ->profile()
    ->emailChangeVerification()
    ->register();
```

<DynamicSetting language="php" methods="emailChangeVerification()" expressions="none" />

Filament sends a confirmation link to the new address and a link to block the change to the old one. If your model normalizes email addresses in a mutator, Filament sends the link to the normalized address and requires the model to save that same address on confirmation.

Other profile changes take effect immediately. Only the latest request for that account across all panels remains valid. Both links expire after 60 minutes by default, or after the number of minutes in `auth.verification.expire`.

Run a queue worker if you use an asynchronous queue. Use `emailChangeVerificationRoutePrefix()` and `emailChangeVerificationRouteSlug()` to customize the `email-change-verification/verify` path.

Listen for `Filament\Auth\Events\EmailChangeVerified` after the change commits. Use `$event->getUser()` for the updated user and `$event->getPreviousEmail()` for the old address.

### Customizing the profile action

Protected panel pages display the profile link alongside the sign-out action when `login()` is enabled. Use `profileAction()` to customize the link, keeping it a URL action without a modal:

```php
use Filament\Actions\Action;
use Filament\Panel;

Panel::make('app')
    ->canAccessPanel(true)
    ->profile()
    ->profileAction(static fn (Action $action): Action => $action->label('My account'))
    ->register();
```

## Disabling password reveal buttons

Use `revealablePasswords(false)` to hide the reveal buttons on the panel's built-in password fields. You may override this setting on an individual field with `revealable()`:

```php
use Filament\Panel;

Panel::make('projects')
    ->login()
    ->canAccessPanel(true)
    ->revealablePasswords(false)
    ->register();
```

<DynamicSetting language="php" methods="revealablePasswords()" expressions="none" />

## Customizing the logout action

Use `logoutAction()` to customize the sign-out button on protected pages and the email verification prompt:

```php
use Filament\Actions\Action;
use Filament\Panel;

Panel::make('projects')
    ->login()
    ->canAccessPanel(true)
    ->logoutAction(static fn (Action $action): Action => $action->label('Leave projects'))
    ->register();
```

Keep the logout action as a URL action without a modal. To sign out through the panel, keep its default URL and POST method.

## Customizing the authentication pages

Pass a configured page to the panel to change the heading or add instructions without creating a class:

```php
use Filament\Auth\Pages\Login;
use Filament\Panel;

Panel::make('projects')
    ->login(
        Login::make()
            ->heading('Welcome back')
            ->subheading('Sign in with your work email address.'),
    )
    ->canAccessPanel(true)
    ->register();
```

You may also pass a schema to `subheading()` to include components such as links. Pass `[]` to remove the subheading or `null` to restore the default.

### Extending an authentication page

To reuse the built-in fields, extend the page and pass its class to the panel:

```php
use App\Filament\Pages\Login;
use Filament\Panel;

Panel::make('projects')
    ->login(Login::class)
    ->canAccessPanel(true)
    ->register();
```

To change one field, override its method. This example hides the password reveal button on the login page and keeps the password reset link:

```php
namespace App\Filament\Pages;

use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Forms\Components\TextInput;

class Login extends BaseLogin
{
    protected function getPasswordFormComponent(): TextInput
    {
        return parent::getPasswordFormComponent()
            ->revealable(false);
    }
}
```

### Choosing the form fields

Override `configureForm()` to change the supplied schema. This example requires a work email address, disables the password reveal button and omits the "Remember me" checkbox:

```php
namespace App\Filament\Pages;

use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Schema;

class Login extends BaseLogin
{
    public function configureForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getEmailFormComponent()
                    ->label('Work email')
                    ->endsWith(['@example.com'])
                    ->helperText('Use your company address.'),
                $this->getPasswordFormComponent()
                    ->revealable(false),
            ]);
    }
}
```

To keep the existing fields, include `...$schema->getComponents()` in the array. By default, these are the built-in fields.

If you pass `->form([...])` on the page instance, `configureForm()` receives those fields instead. Use `->form(null)` to restore the defaults.

Authentication pages [submit the form directly](pages#submitting-a-form-directly). Keep the field names the built-in operation expects.

Registration and password reset use Laravel's default password rule and `confirmed()` on the password field. The confirmation field uses `submitted(false)`, so the handler receives only the password.

If you replace a field, provide its validation rules on the replacement. Leave passwords unchanged when using the built-in operations.

The default registration password field uses the column returned by your model's `getAuthPasswordName()`. If you replace that field, keep the password type and validation rules. For a custom password column, also set `attribute()` on the replacement, for example `->attribute('login_password')`.

The email rule applies only to the login form. Use `canAccessPanel()` to restrict access for users who signed in elsewhere.

### Extending the built-in operation

The login form uses `submitUsing($this->authenticate(...))`. Override `authenticate()` to run code after a successful sign-in. Call `parent::authenticate($data)` to keep Laravel's sign-in and the panel access check:

```php
namespace App\Filament\Pages;

use Filament\Auth\Pages\Login as BaseLogin;

class Login extends BaseLogin
{
    public function authenticate(array $data): void
    {
        parent::authenticate($data);

        session()->put('show_project_tour', true);
    }
}
```

If the user needs a [second factor](multi-factor-authentication), `parent::authenticate()` redirects to the challenge before the next line runs. Listen for Laravel's `Login` event to run code after either sign-in flow succeeds.

### Restricting access to an account page

Use [`authorizeAccess()`](navigation#authorizing-access-to-a-page) to restrict an account page. Filament checks access on every visit and submission, and hides the profile action when the user can't open the profile.

```php
use App\Models\User;
use Filament\Auth\Pages\EditProfile;
use Filament\Panel;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

Panel::make('app')
    ->canAccessPanel(true)
    ->profile(EditProfile::make()
        ->authorizeAccess(static fn (User $user): Response => Gate::forUser($user)->inspect('edit-profile')))
    ->register();
```

On pages that guests visit, such as login, use `?User $user` if your callback needs the current user. Pass `null` to `authorizeAccess()` to remove the page restriction.

<DynamicSetting language="php" methods="authorizeAccess()" expressions="none" />

### Customizing the submit action

Override `getFormContentComponent()` and [customize its submit action](../forms/overview#customizing-the-submit-action) to change the button while keeping the login fields, validation and authentication handler:

```php
namespace App\Filament\Pages;

use Filament\Actions\Action;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Forms\Components\Form;
use Filament\Heroicon;

class Login extends BaseLogin
{
    public function getFormContentComponent(): Form
    {
        return parent::getFormContentComponent()
            ->submitAction(static fn (Action $action): Action => $action
                ->label('Continue')
                ->icon(Heroicon::ArrowRight)
                ->color('success'));
    }
}
```

### Replacing the submission handler

Use `submitUsing()` on the form to replace the built-in operation. On the registration and profile forms, call `persistence(null)` first. Your handler then takes responsibility for saving the user, hashing passwords and handling email changes or sign-in.

On a profile form, also use `fillUsing()` to load the editable values without the password hash. Keep the current password check for sensitive changes.

If you return a new form instead of customizing the existing one, call `submitDirectly()` and give it its own handler.

For example, pass this page to `passwordReset(requestAction: RequestPasswordReset::class)` to send reset links through your application's `PasswordRecovery` service:

```php
namespace App\Filament\Pages;

use Filament\Auth\Pages\PasswordReset\RequestPasswordReset as BaseRequestPasswordReset;
use Filament\Forms\Components\Form;

interface PasswordRecovery
{
    public function sendLink(string $email): void;
}

class RequestPasswordReset extends BaseRequestPasswordReset
{
    public function getFormContentComponent(): Form
    {
        return parent::getFormContentComponent()
            ->submitUsing(static function (PasswordRecovery $recovery, array $data): void {
                $recovery->sendLink($data['email']);
            });
    }
}
```

Bind `PasswordRecovery` to your implementation in Laravel's service container. Your handler receives validated form data and takes responsibility for the operation, including checking panel access before sending a link or signing a user in.

Filament keeps the panel's routes and redirects and skips the built-in success notification. Throw a `ValidationException` to display errors. Returning a response from the handler doesn't change the redirect.

### Customizing the page layout

Authentication pages use the [simple page](pages#using-a-simple-page) layout. By default, a [centered schema](../schemas/layouts#centering-a-schema) limits the card to `Width::Medium`. You may [change the width across the panel](../../../ui/docs/08-themes.md#changing-the-width-of-authentication-cards) in your theme.

Override `configureContent()` to arrange the [header](../schemas/layouts#adding-a-simple-header), [section](../schemas/sections) and form. This example puts the header above the card and leaves half the screen for a photo on larger screens:

```php
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Schema;
use Filament\Schemas\Components\Center;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Width;

class Login extends BaseLogin
{
    public function configureContent(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->gap(false)
            ->components([
                Center::make()
                    ->maxWidth(Width::Medium)
                    ->extraAttributes(['class' => 'project-login'])
                    ->schema([
                        $this->getHeaderComponent()
                            ->heading('Welcome back'),
                        Section::make()
                            ->schema([
                                Text::make('Sign in to view your projects.'),
                                $this->getFormContentComponent()
                                    ->submitActionLabel('Continue'),
                            ]),
                    ]),
            ]);
    }
}
```

Add the decorative photo to the second column in your [theme](themes):

```css
@media (width >= 64rem) {
    .fi-simple-page-content:has(.project-login)::after {
        content: '';
        background: url('/images/lake.jpg') center / cover;
    }
}
```

To remove the card, place `getFormContentComponent()` directly in `Center`. Messages such as a successful password reset appear as [notifications](../notifications/overview), whatever the layout.

Use `title()` or override `getTitle()` to set the browser title. The heading defaults to the title, as does the submit label on login and registration pages. Override `getHeading()` or `getSubmitActionLabel()` to change either separately.

To change only the links or text below the heading, override `configureSubheadingSchema(Schema $schema): Schema`.

### Choosing a page to extend

Each panel method accepts a page class or a configured instance. The verification prompt's `resendNotificationAction()` returns the resend action. On the other pages, `getFormContentComponent()` returns a form whose fields you can change with `configureForm()`.

When changing the password reset form, keep the hidden `token` field in the supplied schema. Laravel checks the token against the email address before changing the password.

| Panel method | Page class | Submission handler |
| --- | --- | --- |
| `login()` | `Filament\Auth\Pages\Login` | `authenticate()` |
| `registration()` | `Filament\Auth\Pages\Register` | [Model persistence](../forms/persistence) |
| `profile()` | `Filament\Auth\Pages\EditProfile` | [Model persistence](../forms/persistence) |
| `passwordReset(requestAction: ...)` | `Filament\Auth\Pages\PasswordReset\RequestPasswordReset` | `request()` |
| `passwordReset(resetAction: ...)` | `Filament\Auth\Pages\PasswordReset\ResetPassword` | `resetPassword()` |
| `emailVerification()` | `Filament\Auth\Pages\EmailVerification\EmailVerificationPrompt` | `resendNotification()` |
