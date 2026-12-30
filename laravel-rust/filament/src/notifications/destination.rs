use std::any::TypeId;
use std::slice;

use laravel::auth::Authenticatable;
use laravel::http::Request;
#[cfg(feature = "database")]
use laravel::model::Model;
use laravel_core::crypt::hmac;
use serde_json::Value;

use crate::Context;
#[cfg(feature = "database")]
use crate::panel::tenancy::Verified;
use crate::panel::{PanelIds, PanelTypes, auth};

/// The current panel context, a panel ID, or a `(panel_id, &tenant)` pair.
#[derive(Debug)]
pub struct Destination {
    panel: String,
    tenant: Option<(TypeId, String)>,
}

impl Destination {
    pub(crate) async fn validate<User: Authenticatable>(&self) -> laravel::Result<()> {
        let panels = laravel::container::resolve::<PanelIds>().await?;
        let types = PanelTypes {
            user: TypeId::of::<User>(),
            tenant: self.tenant.as_ref().map(|(model, _)| *model),
        };
        if panels.0.lock().expect("panel IDs lock").get(&self.panel) != Some(&types) {
            return Err(laravel::Error::msg(
                "specify a registered panel and its matching user and tenant types for notifications",
            ));
        }
        Ok(())
    }

    pub(crate) fn scope(&self, recipient: &Value) -> laravel::Result<String> {
        Ok(auth::digest(serde_json::to_vec(&(
            &self.panel,
            self.tenant.as_ref().map(|(_, key)| key),
            recipient,
        ))?))
    }
}

impl From<&Context> for Destination {
    fn from(context: &Context) -> Self {
        Self {
            panel: context.panel.id.clone(),
            #[cfg(feature = "database")]
            tenant: context
                .request()
                .extension::<Verified>()
                .map(|tenant| (tenant.model.as_ref().type_id(), tenant.key.clone())),
            #[cfg(not(feature = "database"))]
            tenant: None,
        }
    }
}

impl From<&str> for Destination {
    fn from(panel: &str) -> Self {
        Self {
            panel: panel.to_owned(),
            tenant: None,
        }
    }
}

#[cfg(feature = "database")]
impl<T: Model> From<(&str, &T)> for Destination {
    fn from((panel, tenant): (&str, &T)) -> Self {
        Self {
            panel: panel.to_owned(),
            tenant: Some((TypeId::of::<T>(), T::META.key.get(tenant).to_string())),
        }
    }
}

/// A user or a collection of users receiving the same notification.
pub trait Recipients<User: Authenticatable> {
    /// The individual recipients, in delivery order.
    fn recipients(&self) -> &[User];
}

impl<User: Authenticatable> Recipients<User> for User {
    fn recipients(&self) -> &[User] {
        slice::from_ref(self)
    }
}

impl<User: Authenticatable> Recipients<User> for [User] {
    fn recipients(&self) -> &[User] {
        self
    }
}

impl<User: Authenticatable> Recipients<User> for Vec<User> {
    fn recipients(&self) -> &[User] {
        self
    }
}

impl<User: Authenticatable, const N: usize> Recipients<User> for [User; N] {
    fn recipients(&self) -> &[User] {
        self
    }
}

#[derive(Clone)]
pub(crate) struct Recipient(pub(crate) Value);

pub(crate) fn identify(request: &mut Request, user: &impl Authenticatable) -> laravel::Result<()> {
    let id = serde_json::to_value(user.auth_id())?;
    if !id.is_null() {
        request.extensions_mut().insert(Recipient(id));
    }
    Ok(())
}

pub(crate) fn token(key: &[u8], scope: &str) -> String {
    hmac::sign(key, [scope.as_bytes()])
}
