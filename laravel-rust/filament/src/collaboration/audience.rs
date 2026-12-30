use std::any::{TypeId, type_name};
use std::sync::Arc;

use laravel::auth::{Access, Authenticatable};
use laravel::config::database::Source;
use laravel::db::{Connection, Value as DatabaseValue};
use laravel::model::Model;
use serde_json::{Value, json};
use url::Url;

use crate::Context;
use crate::forms::CallbackFuture;
use crate::panel::auth::{allows_participant, digest};
use crate::panel::tenancy::Verified;
use crate::schemas::presence::Participants;

#[derive(Clone)]
pub(crate) struct PageSlug(pub(crate) String);

#[derive(Clone)]
pub(crate) struct Participant(pub(crate) String);

pub(crate) type Policy<User> = Arc<dyn Fn(Context, User) -> CallbackFuture<Access> + Send + Sync>;
pub(crate) type Target = fn(&Context, &str) -> laravel::Result<Option<Value>>;

pub(crate) const PAGE_TARGET: Target = |_, slug| Ok(Some(json!(["page", slug])));

pub(crate) fn resource_participants<'a>(
    context: &'a Context,
    name: Option<&str>,
) -> Option<&'a Arc<dyn Participants>> {
    let model = context.subject_type()?;
    let name = name.map(str::to_owned);
    context
        .panel
        .resources
        .iter()
        .filter(|resource| resource.model == model)
        .find_map(|resource| resource.participants.get(&name))
}

pub(crate) fn record_target<M: Model>(
    context: &Context,
    _: &str,
) -> laravel::Result<Option<Value>> {
    if context.subject_type() != Some(TypeId::of::<M>()) {
        return Ok(None);
    }
    let Some(record) = context.subject::<M>()? else {
        return Ok(None);
    };
    let Some((connection, _)) = crate::realtime::model_binding(record.as_ref())? else {
        return Ok(None);
    };
    record_identity(&connection, record.as_ref())
}

/// Identifies a saved record on the logical database behind `connection`, for any data shared
/// across pages that follows the record.
pub(crate) fn record_identity<M: Model>(
    connection: &Connection,
    record: &M,
) -> laravel::Result<Option<Value>> {
    let key = serde_json::to_value(M::META.key.get(record))?;
    if key.is_null() || key == "" {
        return Ok(None);
    }
    Ok(Some(json!([
        "model",
        M::META.morph,
        connection.name(),
        logical_database(connection)?,
        M::META.table,
        key,
    ])))
}

pub(crate) fn logical_database(connection: &Connection) -> laravel::Result<Value> {
    // The logical database survives moving servers, so hosts, ports and credentials stay out.
    // Typed options exist only for the drivers the application enables, so they leave the
    // connection name to identify the database.
    match &connection.configuration().source {
        Source::Url(url) => database_identity(url),
        #[allow(
            unreachable_patterns,
            reason = "an application without database drivers has only URL sources"
        )]
        _ => Ok(Value::Null),
    }
}

fn database_identity(source: &str) -> laravel::Result<Value> {
    // SQLite names the database by its literal filename, including relative paths and :memory:.
    if let Some(path) = source.strip_prefix("sqlite:") {
        return Ok(json!([path.split('?').next()]));
    }
    let url = Url::parse(source).map_err(|_| laravel::Error::msg("invalid database URL"))?;
    let schema = url
        .query_pairs()
        .find(|(key, _)| key == "search_path")
        .map(|(_, value)| value.into_owned());
    Ok(json!([url.path().trim_start_matches('/'), schema]))
}

#[derive(Clone)]
pub(crate) struct Audience<User> {
    pub(crate) context: Context,
    pub(crate) key: String,
    policy: Policy<User>,
}

impl<User: Model + Authenticatable<Id = <User as Model>::Key>> Audience<User> {
    pub(crate) fn resolve(
        context: &Context,
        record: Option<Target>,
        policy: Option<&Policy<User>>,
        name: Option<&str>,
    ) -> laravel::Result<Option<Self>> {
        if record.is_none() && policy.is_none() {
            return Err(laravel::Error::msg(
                "a page audience requires authorize_using()",
            ));
        }
        let request = context.request();
        let Some(page) = request.extension::<PageSlug>() else {
            return Ok(None);
        };
        let Some(target) = record.unwrap_or(PAGE_TARGET)(context, &page.0)? else {
            return Ok(None);
        };
        let shared = record.and_then(|_| resource_participants(context, name));
        let policy = match (shared, policy) {
            (Some(_), Some(_)) => {
                return Err(laravel::Error::msg(
                    "this record audience already has a participant check; remove authorize_using() or use a separate name()",
                ));
            }
            (Some(shared), None) => {
                shared
                    .policy()
                    .downcast_ref::<Policy<User>>()
                    .ok_or_else(|| {
                        laravel::Error::msg(
                            "the registered record audience requires a different user type",
                        )
                    })?
            }
            (None, Some(policy)) => policy,
            (None, None) => return Ok(None),
        };
        let tenant = request.extension::<Verified>();
        if context.panel.has_tenancy() && tenant.is_none() {
            return Ok(None);
        }
        let key = digest(serde_json::to_vec(&(
            &context.panel.id,
            tenant.map(|tenant| &tenant.identity),
            target,
            name,
        ))?);
        Ok(Some(Self {
            context: context.clone(),
            key,
            policy: Arc::clone(policy),
        }))
    }

    pub(super) async fn user(&self, identity: &str) -> laravel::Result<Option<User>> {
        let Ok((kind, id)) = serde_json::from_str::<(String, User::Key)>(identity) else {
            return Ok(None);
        };
        if kind != type_name::<User>() {
            return Ok(None);
        }
        let Some(user) = self.context.new_query::<User>()?.find(id).await? else {
            return Ok(None);
        };
        if identify(&user)? != identity || !allows_participant(self.context.request(), &user) {
            return Ok(None);
        }
        Ok(Some(user))
    }

    pub(crate) async fn participant(&self, identity: &str) -> laravel::Result<Option<User>> {
        let Some(user) = self.user(identity).await? else {
            return Ok(None);
        };
        if let Some(tenant) = self.context.request().extension::<Verified>()
            && !(tenant.allows)(&user, tenant.model.as_ref()).await?
        {
            return Ok(None);
        }
        Ok((self.policy)(self.context.clone(), user.clone())
            .await?
            .allowed()
            .then_some(user))
    }
}

pub(crate) fn identify<User: Authenticatable>(user: &User) -> laravel::Result<String> {
    Ok(serde_json::to_string(&(
        type_name::<User>(),
        user.auth_id(),
    ))?)
}

pub(crate) fn display_name<User: Model>(user: &User) -> String {
    if let Some(field) = User::META
        .columns
        .iter()
        .find(|field| field.field == "name")
        && let DatabaseValue::Text(Some(name)) = (field.value)(user)
        && !name.trim().is_empty()
    {
        return name.into_owned();
    }
    crate::localization::get("filament-panels::collaboration.participant")
}

#[test]
fn discussion_database_identity_follows_the_logical_database_across_servers() -> laravel::Result<()>
{
    let original = database_identity("postgres://app:old@primary:5432/projects?sslmode=require")?;
    assert_eq!(
        original,
        database_identity("postgres://worker:new@secondary:5433/projects?connect_timeout=5")?
    );
    for other in [
        "postgres://primary:5432/archive",
        "postgres://primary:5432/projects?search_path=north",
    ] {
        assert_ne!(original, database_identity(other)?);
    }
    assert_ne!(
        database_identity("sqlite:///data/projects.sqlite")?,
        database_identity("sqlite:///data/archive.sqlite")?
    );
    Ok(())
}
