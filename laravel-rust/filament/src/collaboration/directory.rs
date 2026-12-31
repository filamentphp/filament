use std::cmp::Reverse;
use std::collections::{BTreeMap, BTreeSet, HashMap};

use laravel::db::{self, col, values};
use laravel::prelude::Str;
use laravel::stream::TryStreamExt;
use serde::{Deserialize, Serialize};

use super::audience::Participant;
use crate::Context;
use crate::panel::auth::digest;
use crate::panel::origin::{Location, accessible};
use crate::panel::tenancy::Verified;

const PAGE_SIZE: usize = 25;

#[derive(Serialize, Deserialize)]
struct Origin {
    #[serde(flatten)]
    location: Location,
    source: String,
}

pub(crate) fn directory(context: &Context) -> laravel::Result<String> {
    let tenant = context.request().extension::<Verified>();
    Ok(digest(serde_json::to_vec(&(
        &context.panel.id,
        tenant.map(|tenant| &tenant.identity),
    ))?))
}

#[expect(
    clippy::disallowed_methods,
    reason = "only the authorized discussion and verified panel and tenant"
)]
pub(super) async fn save_origin(
    context: &Context,
    source: &str,
    scope: &str,
) -> laravel::Result<String> {
    let Some(location) = context
        .component_key
        .as_deref()
        .and_then(|key| Location::capture(context, key))
    else {
        // Only messages predating this migration may fall back to another origin.
        return Ok(String::new());
    };
    let location = serde_json::to_string(&Origin {
        location,
        source: source.to_owned(),
    })?;
    let id = digest(format!("{scope}{location}"));
    db::table("filament_discussion_origins")
        .insert_or_ignore(
            values! { id: &id, directory: directory(context)?, scope: scope, location: location },
        )
        .await?;
    Ok(id)
}

struct Destination {
    title: String,
    url: String,
}

type Destinations = HashMap<String, BTreeMap<String, Destination>>;

#[expect(
    clippy::disallowed_methods,
    reason = "recheck each origin in this panel and tenant before counting messages"
)]
async fn destinations(context: &Context) -> laravel::Result<Destinations> {
    let origins = db::table("filament_discussion_origins")
        .filter(col("directory").eq(directory(context)?))
        .select(["id", "scope", "location"])
        .get::<(String, String, String)>()
        .await?;
    let mut destinations = Destinations::new();
    for (id, scope, location) in origins {
        let origin: Origin = serde_json::from_str(&location)?;
        // Each origin rebinds under its own parents, which may differ from another origin's.
        let destination = crate::resources::with_origin_parents(async {
            let Some(binding) = origin.location.bind(context).await? else {
                return Ok(None);
            };
            let Some(source) = binding.source(&origin.source) else {
                return Ok(None);
            };
            let destination = source
                .discussion_destination(
                    &binding.context,
                    &scope,
                    &binding.title,
                    Box::pin(binding.heading()),
                )
                .await;
            accessible(destination)
        })
        .await?;
        if let Some((title, url)) = destination {
            destinations
                .entry(scope)
                .or_default()
                .insert(id, Destination { title, url });
        }
    }
    Ok(destinations)
}

#[derive(Clone, Copy, Deserialize, PartialEq, Eq)]
#[serde(rename_all = "lowercase")]
pub(crate) enum Tab {
    Joined,
    Following,
    Unread,
    Mentions,
}

#[derive(Default, Serialize)]
pub(crate) struct Page {
    counts: Counts,
    items: Vec<Item>,
}

#[derive(Default, Serialize)]
struct Counts {
    joined: usize,
    following: usize,
    unread: usize,
    mentions: usize,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct Item {
    title: String,
    url: String,
    preview: Option<String>,
    occurred_at: Option<String>,
    read: bool,
}

#[derive(db::FromRow)]
struct Message {
    id: i64,
    scope: String,
    origin: Option<String>,
    author: String,
    mentions: String,
    seen: Option<i64>,
}

#[derive(Clone, Copy)]
struct Entry<'a> {
    destination: &'a Destination,
    id: Option<i64>,
    read: bool,
}

#[expect(
    clippy::disallowed_methods,
    reason = "only reauthorized scopes and this participant's follows and receipts"
)]
pub(crate) async fn page(context: Context, tab: Tab, page: usize) -> laravel::Result<Page> {
    if !(1..=1_000_000).contains(&page) {
        return Err(laravel::abort(422));
    }
    let Some(Participant(identity)) = context.request().extension::<Participant>() else {
        return Ok(Page::default());
    };
    let destinations = destinations(&context).await?;
    if destinations.is_empty() {
        return Ok(Page::default());
    }

    let participant = digest(identity);
    let following: BTreeSet<_> = db::table("filament_discussion_followers")
        .filter(col("participant").eq(&participant) & col("scope").is_in(destinations.keys()))
        .pluck::<String>("scope")
        .await?
        .into_iter()
        .collect();
    let mut messages = db::table("filament_discussion_messages as messages")
        .left_join(
            "filament_discussion_reads as receipts",
            col("receipts.message_id").eq(col("messages.id"))
                & col("receipts.participant").eq(&participant),
        )
        .filter(col("messages.scope").is_in(destinations.keys()))
        .select([
            "messages.id",
            "messages.scope",
            "messages.origin",
            "messages.author",
            "messages.mentions",
            "receipts.message_id as seen",
        ])
        .order_by(col("messages.id").desc())
        .cursor::<Message>();

    let offset = (page - 1) * PAGE_SIZE;
    let mut counts = Counts::default();
    let mut joined = BTreeSet::new();
    let mut latest = HashMap::new();
    let mut window = Vec::new();
    while let Some(message) = messages.try_next().await? {
        let locations = &destinations[&message.scope];
        let destination = match message.origin {
            Some(origin) => locations.get(&origin),
            None => locations.values().next(),
        };
        let Some(destination) = destination else {
            continue;
        };
        let entry = Entry {
            destination,
            id: Some(message.id),
            read: message.seen.is_some(),
        };
        if message.author == *identity {
            joined.insert(message.scope.clone());
        }
        latest.entry(message.scope).or_insert(entry);
        let mentions: Vec<String> = serde_json::from_str(&message.mentions)?;
        let mentioned = mentions.contains(identity);
        counts.unread += usize::from(!entry.read);
        counts.mentions += usize::from(mentioned);
        if window.len() < PAGE_SIZE
            && ((tab == Tab::Unread && !entry.read && counts.unread > offset)
                || (tab == Tab::Mentions && mentioned && counts.mentions > offset))
        {
            window.push(entry);
        }
    }
    counts.following = following.len();
    counts.joined = joined.len();
    if matches!(tab, Tab::Joined | Tab::Following) {
        let selected = if tab == Tab::Joined {
            joined
        } else {
            following
        };
        for scope in selected {
            if let Some(entry) = latest.remove(&scope) {
                window.push(entry);
            } else if let Some(destination) = destinations[&scope].values().next() {
                window.push(Entry {
                    destination,
                    id: None,
                    read: true,
                });
            }
        }
        window.sort_by_key(|entry| Reverse(entry.id));
        window = window.into_iter().skip(offset).take(PAGE_SIZE).collect();
    }

    Ok(Page {
        counts,
        items: previews(window).await?,
    })
}

#[expect(
    clippy::disallowed_methods,
    reason = "message IDs are from the reauthorized page only"
)]
async fn previews(window: Vec<Entry<'_>>) -> laravel::Result<Vec<Item>> {
    let ids = window.iter().filter_map(|entry| entry.id);
    let previews = db::table("filament_discussion_messages")
        .filter(col("id").is_in(ids))
        .select(["id", "body", "created_at"])
        .get::<(i64, String, String)>()
        .await?;
    let mut items = Vec::new();
    for entry in window {
        let mut url = entry.destination.url.clone();
        let (preview, occurred_at) = if let Some(id) = entry.id {
            let Some((_, body, time)) = previews.iter().find(|row| row.0 == id) else {
                continue;
            };
            url = format!("{url}&entry={id}");
            (Some(body.limit_with(180, "…")), Some(time.clone()))
        } else {
            (None, None)
        };
        items.push(Item {
            title: entry.destination.title.clone(),
            url,
            preview,
            occurred_at,
            read: entry.read,
        });
    }
    Ok(items)
}
