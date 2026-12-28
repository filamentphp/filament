use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use serde_json::{Map, Value};

use super::{Accounts, AuthPage, account_request};
use crate::actions::Action;
use crate::panel::auth::PROMPT;
use crate::props::Prop;
use crate::schemas::{Method, Text};
use crate::{Context, Page, Schema};

impl Default for AuthPage<Schema, Action> {
    fn default() -> Self {
        Self::new("filament-panels::auth/pages/email-verification/email-verification-prompt.title")
    }
}

pub(super) fn page<User: Authenticatable>(accounts: &Accounts<User>) -> Arc<Page> {
    let subheading = Schema::center(Text::new(Prop::translated(
        "filament-panels::auth/pages/email-verification/email-verification-prompt.messages.notification_sent",
    )));
    let resend = Action::new("resend")
        .label(Prop::translated("filament-panels::auth/pages/email-verification/email-verification-prompt.actions.resend_notification.label"))
        .extra_attributes([("class", "fi-simple-page-action")])
        .action(Method::write(resend_verification::<User>))
        .success_notification_title(Prop::translated("filament-panels::auth/pages/email-verification/email-verification-prompt.notifications.notification_resent.title"));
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
