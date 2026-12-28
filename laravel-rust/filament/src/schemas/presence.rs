use std::any::Any;
use std::collections::HashMap;
use std::fmt;
use std::sync::Arc;

use laravel::auth::{Access, Authenticatable};
use laravel::model::Model;
use laravel::time::ToSpan;
use laravel::{OrAbort, cache};
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use super::{Component, CustomComponent, Inner};
use crate::Context;
use crate::collaboration::audience::{
    Audience, PageSlug, Policy, Target, display_name, identify, record_target,
    resource_participants,
};
use crate::forms::BoxFuture;
use crate::panel::MethodRequest;
use crate::panel::auth::digest;
use crate::realtime::{self, Subscription};
use crate::tree::Tree;

/// Shows other authorized participants and their focused fields.
#[derive(Clone, Debug)]
pub struct Presence {
    component: CustomComponent,
    settings: Settings,
}

crate::component_builders!(Presence);

impl Presence {
    /// Shares presence on this panel page within the current tenant.
    #[must_use]
    pub fn for_page() -> Self {
        Self {
            component: CustomComponent::new("presence", ()).key("presence"),
            settings: Settings {
                record: None,
                name: None,
                check: None,
            },
        }
    }

    /// Shares presence across pages bound to the same record of `M`.
    #[must_use]
    pub fn for_record<M: Model>() -> Self {
        let mut presence = Self::for_page();
        presence.settings.record = Some(record_target::<M>);
        presence
    }

    /// Separates participants into a named audience.
    #[must_use]
    pub fn name(mut self, name: impl Into<String>) -> Self {
        self.settings.name = Some(name.into());
        self
    }

    /// Checks both the current account and each participant before showing them.
    #[must_use]
    pub fn authorize_using<User, F, Fut>(mut self, check: F) -> Self
    where
        User: Model + Authenticatable<Id = <User as Model>::Key>,
        F: Fn(Context, User) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Access>> + Send + 'static,
    {
        let policy: Policy<User> =
            Arc::new(move |context, participant| Box::pin(check(context, participant)));
        self.settings.check = Some(Arc::new(policy));
        self
    }
}

impl From<Presence> for Component {
    fn from(presence: Presence) -> Self {
        let mut component = presence.component;
        component.assert_leaf(&[]);
        component.presence = Some(Arc::new(presence.settings));
        component
            .validate_using(|component| {
                if component.get_key().is_none_or(|key| key.trim().is_empty())
                    || component.presence.as_ref().is_none_or(|settings| {
                        settings.record.is_none() && settings.check.is_none()
                    })
                {
                    return Err(vec![
                        "presence requires a key and an authorize_using() callback".to_owned(),
                    ]);
                }
                Ok(())
            })
            .into()
    }
}

#[derive(Clone)]
pub(crate) struct Settings {
    record: Option<Target>,
    name: Option<String>,
    check: Option<Arc<dyn Participants>>,
}

impl Settings {
    async fn viewer<'a>(&'a self, context: &'a Context) -> laravel::Result<Option<Viewer<'a>>> {
        let Some(check) = self.check.as_ref().or_else(|| {
            self.record
                .and_then(|_| resource_participants(context, self.name.as_deref()))
        }) else {
            return Ok(None);
        };
        check.viewer(self, context).await
    }

    pub(crate) async fn subscription(
        &self,
        context: &Context,
        key: &str,
    ) -> laravel::Result<Option<Subscription>> {
        let Some(viewer) = self.viewer(context).await? else {
            return Ok(None);
        };
        Ok(Some(viewer.subscription(key)?))
    }
}

impl fmt::Debug for Settings {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Settings")
            .field("name", &self.name)
            .finish_non_exhaustive()
    }
}

pub(crate) trait Participants: Send + Sync {
    fn policy(&self) -> &dyn Any;

    fn viewer<'a>(
        &'a self,
        settings: &'a Settings,
        context: &'a Context,
    ) -> BoxFuture<'a, Option<Viewer<'a>>>;
}

impl<User: Model + Authenticatable<Id = <User as Model>::Key>> Participants for Policy<User> {
    fn policy(&self) -> &dyn Any {
        self
    }

    fn viewer<'a>(
        &'a self,
        settings: &'a Settings,
        context: &'a Context,
    ) -> BoxFuture<'a, Option<Viewer<'a>>> {
        Box::pin(async move {
            let Some(audience) = Audience::resolve(
                context,
                settings.record,
                settings.check.as_ref().map(|_| self),
                settings.name.as_deref(),
            )?
            else {
                return Ok(None);
            };
            let Some(user) = context.request().user::<User>().await? else {
                return Ok(None);
            };
            let identity = identify(&user)?;
            if audience.participant(&identity).await?.is_none() {
                return Ok(None);
            }
            let page = context
                .request()
                .extension::<PageSlug>()
                .or_abort(404)?
                .0
                .as_str();
            let channel = format!("filament.presence.{}", realtime::signature(&audience.key)?);
            let audience = Arc::new(audience);
            Ok(Some(Viewer {
                page,
                surface: &context.surface_path,
                identity,
                channel,
                record: settings
                    .record
                    .map(|target| target(context, page))
                    .transpose()?
                    .flatten(),
                participant: Box::new(move |other| {
                    let audience = Arc::clone(&audience);
                    Box::pin(async move {
                        Ok(audience
                            .participant(&other)
                            .await?
                            .as_ref()
                            .map(display_name))
                    })
                }),
            }))
        })
    }
}

pub(crate) struct Viewer<'a> {
    page: &'a str,
    surface: &'a [(String, String)],
    identity: String,
    channel: String,
    record: Option<Value>,
    participant: Box<dyn Fn(String) -> BoxFuture<'a, Option<String>> + Send + Sync + 'a>,
}

impl Viewer<'_> {
    fn subscription(&self, key: &str) -> laravel::Result<Subscription> {
        let channel = format!("private-{}", self.channel);
        let scope = realtime::signature((&channel, self.page, self.surface, key, &self.identity))?;
        Ok(Subscription { channel, scope })
    }
}

impl fmt::Debug for dyn Participants {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Participants")
            .finish_non_exhaustive()
    }
}

pub(crate) async fn handle(
    tree: &Tree,
    context: &Context,
    request: MethodRequest,
) -> laravel::Result<Value> {
    let mut session = Session {
        tree,
        context,
        forms: HashMap::new(),
    };
    let (tree, context) = if let Some(form) = &request.form {
        let (context, tree) = session.form(form).await?.or_abort(404)?;
        (tree.as_ref(), context)
    } else {
        (tree, context)
    };
    let index = tree.index_of(&request.component).or_abort(404)?;
    let Inner::Node(node) = &*tree.entries[index].component.as_ref().or_abort(404)?.0 else {
        return Err(laravel::abort(404));
    };
    let settings = Arc::clone(node.presence.as_ref().or_abort(404)?);
    if tree
        .hidden_disabled(index, context, context.state())
        .await?
        .0
    {
        return Err(laravel::abort(404));
    }
    let here = tree.at(context, index);
    let viewer = settings.viewer(&here).await?.or_abort(403)?;
    let subscription = viewer.subscription(&tree.definition_key(index).or_abort(404)?)?;
    let arguments = request.arguments.unwrap_or_default();
    if arguments.get("scope").and_then(Value::as_str) != Some(&subscription.scope) {
        return Err(laravel::abort(403));
    }
    if let Some(socket) = arguments.get("socketId").filter(|value| !value.is_null()) {
        return subscription.authorize(Some(socket));
    }

    let tab = arguments
        .get("tab")
        .and_then(Value::as_str)
        .filter(|tab| {
            tab.len() == 36
                && tab
                    .bytes()
                    .all(|byte| matches!(byte, b'0'..=b'9' | b'a'..=b'f' | b'-'))
        })
        .or_abort(422)?;
    let id = digest(format!("{}{tab}", viewer.identity));
    let leave = arguments.get("leave") == Some(&Value::Bool(true));
    let focus = match arguments
        .get("focus")
        .and_then(|value| serde_json::from_value(value.clone()).ok())
    {
        Some(field) => session.focus(&viewer, &settings, &field).await?,
        None => None,
    };
    let (members, changed) =
        update(&subscription.channel, id, &viewer.identity, focus, leave).await?;
    if changed {
        realtime::send(viewer.channel.clone()).await?;
    }
    if leave {
        return Ok(json!([]));
    }
    session.people(&viewer, &settings, members).await
}

struct Session<'a> {
    tree: &'a Tree,
    context: &'a Context,
    forms: HashMap<String, (Context, Arc<Tree>)>,
}

impl Session<'_> {
    async fn people(
        &mut self,
        viewer: &Viewer<'_>,
        settings: &Settings,
        members: Vec<Member>,
    ) -> laravel::Result<Value> {
        let mut people = Vec::new();
        let mut indexes = HashMap::new();
        for member in members {
            if member.left || member.identity == viewer.identity {
                continue;
            }
            let index = if let Some(index) = indexes.get(&member.identity) {
                *index
            } else {
                let Some(name) = (viewer.participant)(member.identity.clone()).await? else {
                    continue;
                };
                let index = people.len();
                indexes.insert(member.identity, index);
                people.push(Person {
                    name,
                    fields: Vec::new(),
                });
                index
            };
            if let Some(focus) = member.focus
                && focus.page == viewer.page
                && focus.surface == viewer.surface
                && self.focus(viewer, settings, &focus.field).await?.as_ref() == Some(&focus)
            {
                people[index].fields.push(focus.field);
            }
        }
        Ok(serde_json::to_value(people)?)
    }

    async fn form(&mut self, key: &str) -> laravel::Result<Option<&(Context, Arc<Tree>)>> {
        if !self.forms.contains_key(key) {
            let Some(index) = self.tree.index_of(key) else {
                return Ok(None);
            };
            let Some(form) = self.tree.entries[index].form() else {
                return Ok(None);
            };
            if self
                .tree
                .hidden_disabled(index, self.context, self.context.state())
                .await?
                .0
            {
                return Ok(None);
            }
            let context = form.bound(self.context, key).await?;
            let state = form.initial_state(&context, key).await?;
            let tree = form.tree(&context, key, &state).await?;
            self.forms
                .insert(key.to_owned(), (context.sharing(&state), tree));
        }
        Ok(self.forms.get(key))
    }

    async fn focus(
        &mut self,
        viewer: &Viewer<'_>,
        settings: &Settings,
        field: &Field,
    ) -> laravel::Result<Option<Focus>> {
        let Some((context, tree)) = self.form(&field.form).await? else {
            return Ok(None);
        };
        if let Some(target) = settings.record {
            if target(context, viewer.page)? != viewer.record {
                return Ok(None);
            }
        } else if context.subject_type().is_some() {
            // Only a record subscription proves which subject the browser opened.
            return Ok(None);
        }
        for (index, _) in tree.fields_at(&field.path) {
            // A repeated item's position can refer to a different row in another session.
            if tree
                .ancestors(index)
                .iter()
                .any(|&parent| tree.entries[parent].item.is_some())
            {
                return Ok(None);
            }
            if tree.entries[index].kind() != "hidden"
                && !tree
                    .hidden_disabled(index, context, context.state())
                    .await?
                    .0
            {
                return Ok(Some(Focus {
                    page: viewer.page.to_owned(),
                    surface: viewer.surface.to_vec(),
                    field: field.clone(),
                }));
            }
        }
        Ok(None)
    }
}

#[derive(Serialize)]
struct Person {
    name: String,
    fields: Vec<Field>,
}

#[derive(Clone, Deserialize, PartialEq, Serialize)]
struct Field {
    form: String,
    path: String,
}

#[derive(Deserialize, PartialEq, Serialize)]
struct Focus {
    page: String,
    surface: Vec<(String, String)>,
    field: Field,
}

#[derive(Deserialize, Serialize)]
struct Member {
    id: String,
    identity: String,
    focus: Option<Focus>,
    expires: i64,
    left: bool,
}

async fn update(
    channel: &str,
    id: String,
    identity: &str,
    focus: Option<Focus>,
    leave: bool,
) -> laravel::Result<(Vec<Member>, bool)> {
    cache::lock(&format!("{channel}:lock"), 5.seconds())?
        .block(2.seconds())
        .get(async move || {
            let now = laravel::now().timestamp().as_second();
            let mut members = cache::get::<Vec<Member>>(channel)
                .await?
                .unwrap_or_default();
            let previous = members.len();
            members.retain(|member| member.expires > now);
            let mut changed = previous != members.len();
            let expires = now + 30;
            if let Some(member) = members.iter_mut().find(|member| member.id == id) {
                // Don't let a late heartbeat restore a departed tab.
                if !member.left {
                    changed |= leave || member.focus != focus;
                    member.focus = focus;
                    member.expires = expires;
                    member.left = leave;
                }
            } else {
                changed |= !leave;
                members.push(Member {
                    id,
                    identity: identity.to_owned(),
                    focus,
                    expires,
                    left: leave,
                });
            }
            cache::put(channel, &members, 30.seconds()).await?;
            Ok((members, changed))
        })
        .await
}
