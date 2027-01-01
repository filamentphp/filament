use std::any::type_name;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::{Auth, Authenticatable, TwoFactorCredentials};
use laravel::axum::{RequestPartsExt, http::request::Parts};
use laravel::hash::{Password, PasswordHash};
use laravel::http::Request;
use laravel::rate_limit::Limit;
use laravel::validation::InvalidInput;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use super::providers::{EmailOperation, Operation};
use super::{
    CHALLENGE, Configuration, EmailService, MultiFactorProviders, PanelAuth, PendingLogin, SETUP,
    now,
};
use crate::Context;
use crate::localization;
use crate::notifications::Notification;
use crate::panel::auth::pages::{account_request, user_provider};
use crate::panel::auth::{Accounts, PROFILE, digest, throttle};

const PROOF: &str = "filament.multiFactorProof";

#[derive(Serialize, Deserialize)]
struct Proof {
    method: String,
    fingerprint: String,
}

#[derive(Serialize, Deserialize)]
struct PendingSetup {
    provider: String,
    fingerprint: String,
    secret_digest: Option<String>,
    expires: i64,
}

#[derive(Clone)]
pub(super) struct Authentication<User> {
    user: User,
    providers: MultiFactorProviders<User>,
    email_enabled: bool,
    address: Option<String>,
}

impl<User: Authenticatable> Authentication<User> {
    pub(super) async fn new(
        configuration: &Configuration<User>,
        user: &User,
    ) -> laravel::Result<Self> {
        let providers = configuration.providers.resolve(user);
        let (email_enabled, address) = if let Some(email) = EmailService::<User>::registered() {
            (
                (email.handle)(user, EmailOperation::Enabled).await?,
                Some((email.address)(user).email().to_owned()),
            )
        } else if providers.email.is_some() {
            return Err(laravel::abort(403));
        } else {
            (
                false,
                providers.account.map(|account| account(user).to_owned()),
            )
        };
        Ok(Self {
            user: user.clone(),
            providers,
            email_enabled,
            address,
        })
    }

    pub(super) async fn current(context: &Context) -> laravel::Result<Self> {
        let request = context.request();
        if let Some(state) = request.extension::<Self>() {
            return Ok(state.clone());
        }
        let accounts = request.extension::<Arc<Accounts<User>>>().or_abort(403)?;
        let user = request.user::<User>().await?.or_abort(401)?;
        Self::new(&accounts.multi_factor, &user).await
    }

    pub(super) fn fingerprint(&self, request: &Request) -> laravel::Result<String> {
        Ok(digest(serde_json::to_vec(&(
            request.session()?.id(),
            type_name::<User>(),
            self.user.auth_id(),
            self.user.auth_password().map(PasswordHash::as_str),
            &self.address,
            self.user.two_factor().map(TwoFactorCredentials::enabled_at),
            self.email_enabled,
        ))?))
    }

    fn accepts(&self, method: &str) -> bool {
        match method {
            "app" => self.providers.app.is_some() && self.user.two_factor().is_some(),
            "recovery" => {
                self.providers.app.is_some_and(|app| app.recoverable)
                    && self.user.two_factor().is_some()
            }
            "email" => self.providers.email.is_some() && self.email_enabled,
            _ => false,
        }
    }

    fn can_manage(&self, operation: &str, id: &str) -> bool {
        match (operation, id) {
            ("begin" | "confirm", "app") => {
                self.providers.app.is_some() && self.user.two_factor().is_none()
            }
            ("begin" | "confirm", "email") => self.providers.email.is_some() && !self.email_enabled,
            ("disable", "app") => {
                self.accepts("app") && (!self.email_enabled || self.accepts("email"))
            }
            ("disable", "email") => {
                self.accepts("email") && (self.user.two_factor().is_none() || self.accepts("app"))
            }
            ("regenerate", "app") => {
                self.accepts("recovery") && self.providers.app.is_some_and(|app| app.regenerable)
            }
            _ => false,
        }
    }

    pub(super) fn screen(
        &self,
        configuration: &Configuration<User>,
        request: &Request,
        signed_in: bool,
    ) -> laravel::Result<Option<String>> {
        if !self.email_enabled && self.user.two_factor().is_none() {
            if !configuration.required.allows(&self.user) {
                return Ok(None);
            }
            if configuration.setup.is_none() || self.providers.empty() {
                return Err(laravel::abort(403));
            }
            return Ok(Some(configuration.setup_slug()));
        }
        if !self.accepts("app") && !self.accepts("email") {
            return Err(laravel::abort(403));
        }
        if signed_in
            && let Some(proof) = request.session()?.get::<Proof>(PROOF)
            && proof.fingerprint == self.fingerprint(request)?
            && self.accepts(&proof.method)
        {
            return Ok(None);
        }
        Ok(Some(configuration.challenge_slug()))
    }

    fn remember(&self, request: &Request, method: &str) -> laravel::Result<()> {
        request.session()?.put(
            PROOF,
            Proof {
                method: method.to_owned(),
                fingerprint: self.fingerprint(request)?,
            },
        );
        Ok(())
    }

    pub(super) fn props(&self, mode: &str, revealable_passwords: bool) -> Value {
        let mut providers = Vec::new();
        for (id, configured) in [
            ("app", self.providers.app.is_some()),
            ("email", self.providers.email.is_some()),
        ] {
            let enabled = self.accepts(id);
            if !configured || (mode == CHALLENGE && !enabled) {
                continue;
            }
            let mut provider = json!({"id":id, "enabled":enabled});
            if mode == PROFILE && enabled && !self.can_manage("disable", id) {
                provider["canDisable"] = false.into();
            }
            providers.push(provider);
        }
        if self.providers.email_first {
            providers.reverse();
        }
        providers.sort_by_key(|provider| provider["enabled"] == false);
        json!({"mode":mode, "providers":providers,
            "revealablePasswords": revealable_passwords,
            "recoverable":self.providers.app.is_some_and(|app| app.recoverable),
            "regenerableRecoveryCodes":self.providers.app.is_some_and(|app| app.regenerable)})
    }

    pub(super) async fn authenticate(
        mut self,
        context: &Context,
        mode: &str,
        input: Value,
    ) -> laravel::Result<Value> {
        let (accounts, parts) = account_request::<User>(context);
        let handler = PanelAuth {
            panel: Arc::clone(&context.panel),
            accounts: Arc::clone(accounts),
            api: false,
        };
        let request = context.request();
        let account = digest(serde_json::to_vec(&(
            type_name::<User>(),
            self.user.auth_id(),
        ))?);
        throttle(
            request,
            &format!("filament:multi-factor:{account}"),
            Limit::per_minute(6),
        )
        .await?;
        let operation = input["operation"].as_str().or_abort(403)?;
        let id = input["provider"].as_str().or_abort(422)?;
        let session = request.session()?;
        let setup_key = handler.session_key("multiFactor.setup");
        let fingerprint = self.fingerprint(request)?;
        let pending = session.get::<PendingSetup>(&setup_key).filter(|setup| {
            setup.expires > now() && setup.provider == id && setup.fingerprint == fingerprint
        });
        if matches!(operation, "send" | "resend") {
            if id != "email"
                || !(self.email_enabled || (operation == "resend" && pending.is_some()))
            {
                return Err(laravel::abort(403));
            }
            self.send(request, operation == "resend").await?;
            return Ok(json!({}));
        }
        if mode == CHALLENGE {
            if operation != CHALLENGE {
                return Err(laravel::abort(403));
            }
            return self.challenge(request, parts, &handler, id, &input).await;
        }

        if !self.can_manage(operation, id) {
            return Err(laravel::abort(403));
        }
        if operation != "confirm" {
            let proof = self.verify_identity(request, &parts, &input).await?;
            self.reload(&parts, accounts).await?;
            if self.fingerprint(request)? != fingerprint
                || accounts.needs_verification(&self.user)
                || proof.is_some_and(|method| !self.accepts(method))
                || !self.can_manage(operation, id)
            {
                return Err(laravel::abort(403));
            }
        }
        match operation {
            "begin" => self.begin(request, &parts, id, &setup_key).await,
            "confirm" => {
                self.confirm(request, &parts, accounts, pending.or_abort(403)?, &input)
                    .await?;
                session.forget(&setup_key);
                self.reload(&parts, accounts).await?;
                if accounts.needs_verification(&self.user) || !self.accepts(id) {
                    return Err(laravel::abort(403));
                }
                self.remember(request, id)?;
                let mut result = if id == "app" && self.accepts("recovery") {
                    self.codes()?
                } else {
                    json!({})
                };
                if mode == SETUP {
                    result["redirectUrl"] = handler.destination(request, &self.user).await?.into();
                }
                Ok(result)
            }
            "disable" => {
                if id == "app" {
                    self.native(&parts, Operation::Disable).await?;
                } else {
                    self.email(EmailOperation::Disable).await?;
                }
                session.forget(&setup_key);
                session.forget(PROOF);
                self.reload(&parts, accounts).await?;
                Ok(match self.screen(&accounts.multi_factor, request, true)? {
                    Some(slug) => json!({"redirectUrl":context.panel.route(&slug)}),
                    None => json!({}),
                })
            }
            "regenerate" => {
                self.native(&parts, Operation::Regenerate).await?;
                self.codes()
            }
            _ => Err(laravel::abort(403)),
        }
    }

    async fn reload(&mut self, parts: &Parts, accounts: &Accounts<User>) -> laravel::Result<()> {
        let provider = user_provider::<User>(parts).await?;
        let user = provider.find(&self.user.auth_id()).await?.or_abort(403)?;
        accounts.authorize(&user)?;
        *self = Self::new(&accounts.multi_factor, &user).await?;
        Ok(())
    }

    async fn challenge(
        &mut self,
        request: &Request,
        mut parts: Parts,
        handler: &PanelAuth<User>,
        id: &str,
        input: &Value,
    ) -> laravel::Result<Value> {
        let fingerprint = self.fingerprint(request)?;
        self.verify(request, &parts, id, input).await?;

        // Laravel's `challenge()` signs in immediately. Recheck access after consuming the
        // code, before letting the guard start a session or issue a remember cookie.
        self.reload(&parts, &handler.accounts).await?;
        if self.fingerprint(request)? != fingerprint || !self.accepts(id) {
            return Err(laravel::abort(403));
        }
        if request.user::<User>().await?.is_none() {
            let login = request
                .session()?
                .pull::<PendingLogin<User::Id>>(&handler.session_key("multiFactor.login"))
                .or_abort(401)?;
            parts
                .extract::<Auth<User>>()
                .await?
                .login(&self.user)
                .remember(login.remember)
                .await?;
        }
        self.remember(request, id)?;
        Ok(json!({"redirectUrl":handler.destination(request, &self.user).await?}))
    }

    async fn verify_identity<'a>(
        &mut self,
        request: &Request,
        parts: &Parts,
        input: &'a Value,
    ) -> laravel::Result<Option<&'a str>> {
        if self.email_enabled || self.user.two_factor().is_some() {
            let proof = input["proof"].as_str().or_abort(403)?;
            self.verify(request, parts, proof, input).await?;
            return Ok(Some(proof));
        }

        let password = input["password"].as_str().unwrap_or_default();
        if password.trim().is_empty()
            || !parts
                .clone()
                .extract::<Auth<User>>()
                .await?
                .check_password(&Password::from(password))
                .await?
        {
            return Err(InvalidInput::new()
                .with(
                    "password",
                    localization::get("filament-panels::auth/validation.current_password"),
                )
                .into());
        }
        Ok(None)
    }

    fn codes(&self) -> laravel::Result<Value> {
        Ok(json!({"recoveryCodes":self.user.two_factor().or_abort(403)?.recovery_codes()}))
    }

    async fn begin(
        &mut self,
        request: &Request,
        parts: &Parts,
        id: &str,
        setup_key: &str,
    ) -> laravel::Result<Value> {
        let result = if id == "app" {
            self.native(parts, Operation::Begin).await?
        } else {
            self.send(request, false).await?;
            json!({})
        };
        request.session()?.put(
            setup_key,
            PendingSetup {
                provider: id.to_owned(),
                fingerprint: self.fingerprint(request)?,
                expires: now() + 300,
                secret_digest: result["secret"].as_str().map(digest),
            },
        );
        Ok(result)
    }

    async fn confirm(
        &mut self,
        request: &Request,
        parts: &Parts,
        accounts: &Accounts<User>,
        setup: PendingSetup,
        input: &Value,
    ) -> laravel::Result<()> {
        let code = code(input, false)?;
        if setup.provider == "app" {
            self.native(
                parts,
                Operation::Confirm(code.into(), setup.secret_digest.or_abort(403)?),
            )
            .await
            .map_err(|error| validation(error, false))?;
        } else {
            if !self.email(EmailOperation::Verify(request, code)).await? {
                return Err(invalid(false));
            }
            self.reload(parts, accounts).await?;
            if self.fingerprint(request)? != setup.fingerprint
                || accounts.needs_verification(&self.user)
                || !self.can_manage("confirm", "email")
            {
                return Err(laravel::abort(403));
            }
            self.email(EmailOperation::Enable).await?;
        }
        Ok(())
    }

    async fn verify(
        &mut self,
        request: &Request,
        parts: &Parts,
        method: &str,
        input: &Value,
    ) -> laravel::Result<()> {
        if !self.accepts(method) {
            return Err(laravel::abort(403));
        }
        let recovery = method == "recovery";
        let code = code(input, recovery)?;
        if method == "email" {
            if !self.email(EmailOperation::Verify(request, code)).await? {
                return Err(invalid(false));
            }
        } else {
            // Laravel accepts both kinds of code in `verify()`. Don't let recovery codes
            // through the authenticator option when the panel doesn't accept them.
            let authenticator = code.len() == 6 && code.bytes().all(|byte| byte.is_ascii_digit());
            if recovery == authenticator {
                return Err(invalid(recovery));
            }
            self.native(parts, Operation::Verify(code.into()))
                .await
                .map_err(|error| validation(error, recovery))?;
        }
        Ok(())
    }

    async fn native(&mut self, parts: &Parts, operation: Operation) -> laravel::Result<Value> {
        let native = self.providers.native.or_abort(403)?;
        let (user, result) = native(parts.clone(), self.user.clone(), operation).await?;
        self.user = user;
        Ok(result)
    }

    async fn email(&self, operation: EmailOperation<'_>) -> laravel::Result<bool> {
        self.providers.email.or_abort(403)?;
        let email = EmailService::<User>::registered().or_abort(403)?;
        (email.handle)(&self.user, operation).await
    }

    async fn send(&self, request: &Request, resend: bool) -> laravel::Result<()> {
        self.email(EmailOperation::Send(request)).await?;
        Notification::new()
            .title(localization::get(if resend {
                "filament-panels::auth/multi-factor/email/provider.login_form.code.actions.resend.notifications.resent.title"
            } else {
                "filament-panels::auth/multi-factor/email/provider.login_form.code.notifications.sent.title"
            }))
            .success()
            .send(request).await
    }
}

fn validation(error: laravel::Error, recovery: bool) -> laravel::Error {
    if error.status().as_u16() == 422 && error.downcast_ref::<InvalidInput>().is_some() {
        invalid(recovery)
    } else {
        error
    }
}

fn invalid(recovery: bool) -> laravel::Error {
    InvalidInput::new()
        .with(
            "code",
            localization::get(if recovery {
                "filament-panels::auth/multi-factor/app/provider.login_form.recovery_code.messages.invalid"
            } else {
                "filament-panels::auth/multi-factor/app/provider.login_form.code.messages.invalid"
            }),
        )
        .into()
}

fn code(input: &Value, recovery: bool) -> laravel::Result<&str> {
    input["code"]
        .as_str()
        .map(str::trim)
        .filter(|code| !code.is_empty())
        .ok_or_else(|| {
            InvalidInput::new()
                .with(
                    "code",
                    localization::get(if recovery {
                        "filament-panels::auth/multi-factor/app/provider.login_form.recovery_code.messages.required"
                    } else {
                        "filament-panels::auth/multi-factor/app/provider.login_form.code.messages.required"
                    }),
                )
                .into()
        })
}
