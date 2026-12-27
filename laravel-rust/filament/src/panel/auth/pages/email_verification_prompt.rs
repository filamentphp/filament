use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use serde_json::{Map, Value};

use super::{Accounts, AuthPage, account_request};
use crate::actions::Action;
use crate::panel::auth::PROMPT;
use crate::schemas::Method;
use crate::{Context, Page, Schema};

impl Default for AuthPage<Schema, Action> {
    fn default() -> Self {
        Self::new("Verify your email address")
    }
}

pub(super) fn page<User: Authenticatable>(accounts: &Accounts<User>) -> Arc<Page> {
    let subheading =
        Schema::center("Follow the link we sent to your email address to verify your account.");
    let resend = Action::new("resend")
        .label("Resend verification email")
        .extra_attributes([("class", "fi-simple-page-action")])
        .action(Method::write(resend_verification::<User>))
        .success_notification_title("A new verification link has been sent.");
    accounts
        .pages
        .email_verification_prompt
        .page(PROMPT, subheading, |_| resend)
}

async fn resend_verification<User: Authenticatable>(
    context: Context,
    _: Map<String, Value>,
) -> laravel::Result<()> {
    let (accounts, mut parts) = account_request::<User>(&context);
    let user = context.request().user::<User>().await?.or_abort(401)?;
    let verification = accounts.verification.as_ref().expect("verification route");
    (verification.send)(&mut parts, &user, &context.panel.id).await
}
