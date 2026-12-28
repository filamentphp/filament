use std::collections::{BTreeSet, HashMap, HashSet};

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::db;
use laravel::model::Model;
use laravel_core::crypt::hmac;
use laravel_core::html::escape;
use serde::Deserialize;
use serde_json::{Map, Value, json};
use url::form_urlencoded;

use super::Discussion;
use super::audience::{Audience, PAGE_TARGET, display_name, identify};
use super::store::Store;
use crate::database_notifications;
use crate::forms::BoxFuture;
use crate::notifications::Notification;
use crate::schemas::{TimelineEntry, TimelinePage, TimelineSource};
use crate::{Context, HtmlString};

pub(super) struct Conversation<'a, User> {
    source: &'a Discussion<User>,
    audience: Audience<User>,
    current: User,
    scope: String,
    store: Store,
    read_only: bool,
    replyable: bool,
    resolvable: bool,
}

impl<'a, User: Model + Authenticatable<Id = <User as Model>::Key>> Conversation<'a, User> {
    pub async fn open(
        source: &'a Discussion<User>,
        context: &'a Context,
    ) -> laravel::Result<Option<Self>> {
        let policy = source
            .policy
            .as_ref()
            .ok_or_else(|| laravel::Error::msg("a discussion requires authorize_using()"))?;
        let request = context.request();
        let Some(audience) = Audience::resolve(
            context,
            source.record.unwrap_or(PAGE_TARGET),
            policy,
            source.name.as_deref(),
        )?
        else {
            return Ok(None);
        };
        let Some(viewer) = request.user::<User>().await? else {
            return Ok(None);
        };
        let identity = identify(&viewer)?;
        let Some(current) = audience.participant(&identity).await? else {
            return Ok(None);
        };

        let key = audience.key.clone();
        let scope = hmac::sign(request.encrypter()?.key(), [&key, &identity]);
        let read_only = source
            .read_only
            .evaluate(context.clone(), current.clone())
            .await?;
        let replyable = !read_only
            && source
                .replyable
                .evaluate(context.clone(), current.clone())
                .await?;
        let resolvable = !read_only
            && source
                .resolvable
                .evaluate(context.clone(), current.clone())
                .await?;
        Ok(Some(Self {
            source,
            audience,
            current,
            scope,
            store: Store::new(key, identity),
            read_only,
            replyable,
            resolvable,
        }))
    }

    pub async fn page(
        &self,
        cursor: Option<&str>,
        focus: Option<&str>,
    ) -> laravel::Result<TimelinePage> {
        let (mut messages, reads) = self
            .store
            .page(cursor.and_then(valid_id), focus.and_then(valid_id))
            .await?;
        let next_cursor = if messages.len() > 25 {
            messages.pop();
            messages.last().map(|message| message.id.to_string())
        } else {
            None
        };
        let mut entries = Vec::new();
        let mut names = HashMap::new();
        for message in messages {
            let identities: Vec<String> = serde_json::from_str(&message.mentions)?;
            for identity in std::iter::once(&message.author).chain(&identities) {
                if !names.contains_key(identity) {
                    let participant = self.audience.participant(identity).await?;
                    names.insert(identity.clone(), participant.as_ref().map(display_name));
                }
            }
            let mentions = identities
                .iter()
                .filter_map(|identity| names[identity].as_ref())
                .collect::<Vec<_>>();
            entries.push(TimelineEntry {
                id: message.id.to_string(),
                occurred_at: message.created_at,
                data: Map::from_iter([
                    ("author".to_owned(), json!(names[&message.author])),
                    ("body".to_owned(), message.body.into()),
                    ("mentions".to_owned(), json!(mentions)),
                    ("read".to_owned(), reads.contains(&message.id).into()),
                    (
                        "replyTo".to_owned(),
                        json!(message.reply_to.map(|id| id.to_string())),
                    ),
                ]),
            });
        }
        Ok(TimelinePage {
            entries,
            next_cursor,
            props: Map::from_iter([
                ("scope".to_owned(), self.scope.clone().into()),
                ("readOnly".to_owned(), self.read_only.into()),
                ("replyable".to_owned(), self.replyable.into()),
                ("resolvable".to_owned(), self.resolvable.into()),
                (
                    "mentionable".to_owned(),
                    (!self.read_only && self.source.search.is_some()).into(),
                ),
                ("following".to_owned(), self.store.following().await?.into()),
                ("resolved".to_owned(), self.store.resolved().await?.into()),
            ]),
        })
    }

    pub async fn call(self, method: &str, arguments: &Value) -> laravel::Result<Value> {
        if arguments["scope"] != self.scope {
            return Err(laravel::abort(404));
        }
        match method {
            "searchMentions" => {
                if self.read_only || self.store.resolved().await? {
                    return Err(laravel::abort(403));
                }
                let term = arguments["search"].as_str().or_abort(422)?;
                let options = self
                    .candidates(term)
                    .await?
                    .into_iter()
                    .map(|(key, user)| json!({"key": key, "name": display_name(&user)}))
                    .collect();
                return Ok(Value::Array(options));
            }
            "post" => return self.post(arguments).await.map(Value::String),
            "follow" => {
                self.store
                    .follow(
                        &self.audience.context,
                        self.source.key(),
                        arguments["following"].as_bool().or_abort(422)?,
                    )
                    .await?;
            }
            "resolve" => {
                if !self.resolvable {
                    return Err(laravel::abort(403));
                }
                self.store
                    .resolve(arguments["resolved"].as_bool().or_abort(422)?)
                    .await?;
            }
            "markRead" => {
                let ids = arguments["ids"]
                    .as_array()
                    .filter(|ids| ids.len() <= 100)
                    .or_abort(422)?;
                let ids = ids
                    .iter()
                    .map(|id| id.as_str().and_then(valid_id))
                    .collect::<Option<Vec<_>>>()
                    .or_abort(422)?;
                self.store.mark_read(ids).await?;
            }
            _ => return Err(laravel::abort(404)),
        }
        Ok(Value::Null)
    }

    async fn candidates(&self, term: &str) -> laravel::Result<Vec<(String, User)>> {
        if term.chars().count() > 100 {
            return Err(laravel::abort(422));
        }
        let search = self.source.search.as_ref().or_abort(403)?;
        let context = &self.audience.context;
        let users = search(context.clone(), self.current.clone(), term.to_owned()).await?;
        let mut candidates = Vec::new();
        let mut seen = HashSet::new();
        for user in users {
            if user.auth_id() == self.current.auth_id() || !seen.insert(user.auth_id()) {
                continue;
            }
            let identity = identify(&user)?;
            if let Some(candidate) = self.audience.participant(&identity).await? {
                let key = hmac::sign(
                    context.request().encrypter()?.key(),
                    [&self.scope, &identity],
                );
                candidates.push((key, candidate));
                if candidates.len() == 20 {
                    break;
                }
            }
        }
        Ok(candidates)
    }

    async fn post(self, arguments: &Value) -> laravel::Result<String> {
        if self.read_only {
            return Err(laravel::abort(403));
        }
        let body = arguments["body"]
            .as_str()
            .filter(|body| !body.trim().is_empty() && body.chars().count() <= 5000)
            .or_abort(422)?;
        let reply = match &arguments["replyTo"] {
            Value::Null => None,
            _ if !self.replyable => return Err(laravel::abort(403)),
            id => Some(id.as_str().and_then(valid_id).or_abort(404)?),
        };
        let mut mentions = Vec::new();
        if let Some(selected) = arguments.get("mentions") {
            let selected = selected
                .as_array()
                .filter(|items| items.len() <= 10)
                .or_abort(422)?;
            let mut seen = HashSet::new();
            for item in selected {
                let mention = Mention::deserialize(item).map_err(|_| laravel::abort(422))?;
                if mention.key.len() != 64 || !seen.insert(mention.key) {
                    return Err(laravel::abort(422));
                }
                let (_, user) = self
                    .candidates(mention.search)
                    .await?
                    .into_iter()
                    .find(|(key, _)| key == mention.key)
                    .or_abort(422)?;
                mentions.push(identify(&user)?);
            }
        }
        let id = self
            .store
            .post(
                &self.audience.context,
                self.source.key(),
                body.trim(),
                reply,
                &mentions,
            )
            .await?;
        if self.audience.context.panel.database_notifications.is_some()
            && let Some(component_key) = self.audience.context.component_key.clone()
        {
            let source_key = self.source.key().to_owned();
            let reference = json!({"scope": self.audience.key, "id": id});
            let audience = self.audience;
            let store = self.store;
            db::after_commit(move || async move {
                let mut recipients: BTreeSet<_> = mentions.into_iter().collect();
                match store.follower_identities().await {
                    Ok(followers) => recipients.extend(followers),
                    Err(error) => laravel::report(error),
                }
                recipients.remove(&store.identity);
                for identity in recipients {
                    let result = match audience.participant(&identity).await {
                        Ok(Some(user)) => {
                            database_notifications::store_reference(
                                &audience.context,
                                &user,
                                &component_key,
                                &source_key,
                                reference.clone(),
                            )
                            .await
                        }
                        Ok(None) => continue,
                        Err(error) => Err(error),
                    };
                    if let Err(error) = result {
                        laravel::report(error);
                    }
                }
                Ok(())
            })
            .await?;
        }
        Ok(id)
    }

    fn url(&self) -> Option<String> {
        let context = &self.audience.context;
        let fragment = form_urlencoded::Serializer::new(String::new())
            .append_pair("timeline", context.component_key.as_deref()?)
            .append_pair("source", self.source.key())
            .finish();
        Some(format!("{}#{fragment}", context.request().path()))
    }

    pub async fn destination(
        &self,
        scope: &str,
        page_title: &str,
        heading: BoxFuture<'_, Option<String>>,
    ) -> laravel::Result<Option<(String, String)>> {
        if self.audience.key != scope {
            return Ok(None);
        }
        let mut title = page_title.to_owned();
        if self.source.record.is_some() {
            if let Some(record) = self.audience.context.request().route("record") {
                title.push_str(" #");
                title.push_str(record);
            } else {
                title.push_str(" · ");
                title.push_str(&heading.await?.unwrap_or_else(|| {
                    crate::localization::get("filament-panels::collaboration.record_discussion")
                }));
            }
        }
        if let Some(name) = &self.source.name {
            title.push_str(" · ");
            title.push_str(name);
        }
        Ok(self.url().map(|url| (title, url)))
    }

    pub async fn notification(&self, reference: &Value) -> laravel::Result<Option<Notification>> {
        let Some(url) = self.url() else {
            return Ok(None);
        };
        let Some(id) = reference["id"].as_str().and_then(valid_id) else {
            return Ok(None);
        };
        if reference["scope"] != self.audience.key || !self.store.has_message(id).await? {
            return Ok(None);
        }

        let url = format!("{url}&entry={id}");
        Ok(Some(
            Notification::new()
                .title(crate::localization::get(
                    "filament-panels::collaboration.notifications.message.title",
                ))
                .body(HtmlString::new(format!(
                    "<a href=\"{}\">{}</a>",
                    escape(&url),
                    escape(&crate::localization::get(
                        "filament-panels::collaboration.notifications.message.actions.view.label"
                    ))
                ))),
        ))
    }
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Mention<'a> {
    key: &'a str,
    search: &'a str,
}

fn valid_id(value: &str) -> Option<i64> {
    value
        .parse::<i64>()
        .ok()
        .filter(|id| *id > 0 && id.to_string() == value)
}
