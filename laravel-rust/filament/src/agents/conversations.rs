use std::collections::{BTreeSet, HashMap, HashSet};
use std::sync::Arc;

use laravel::OrAbort;
use laravel::http::{IntoResponse, Json, Response};
use laravel::str::{Str, Uuid, uuid7};
use laravel::stream::TryStreamExt;
use laravel_core::crypt::hmac;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

use super::Source;
use super::prompt::{Coverage, Prompt, Read};
use super::source::Choice;
use super::store::{Conversation, Store};
use super::task::Task;
use super::view::ViewRequest;
use crate::collaboration::audience::Participant;
use crate::collaboration::directory::directory;
use crate::panel::MethodRequest;
use crate::panel::auth::digest;
use crate::panel::origin::{PageLocation, accessible};
use crate::panel::tenancy::Verified;
use crate::{Context, Page};

const PAGE_SIZE: usize = 25;

#[derive(Deserialize)]
struct ViewReference {
    id: Uuid,
    message: usize,
    view: usize,
}

#[derive(Deserialize)]
struct Input {
    id: Option<Uuid>,
    revision: Option<i32>,
    question: Option<String>,
    source: Option<String>,
    audience: Option<String>,
    #[serde(default)]
    choices: Vec<String>,
    #[serde(default)]
    draft: Map<String, Value>,
    #[serde(default)]
    tables: HashMap<String, HashMap<String, String>>,
}

impl Input {
    fn parse(arguments: Map<String, Value>, open: bool) -> laravel::Result<Self> {
        if ["id", "revision", "question", "source", "audience"]
            .iter()
            .any(|key| arguments.get(*key).is_some_and(Value::is_null))
        {
            return Err(laravel::abort(422));
        }
        let input: Self =
            serde_json::from_value(Value::Object(arguments)).map_err(|_| laravel::abort(422))?;
        if (open && input.id.is_none())
            || (input.id.is_some() && input.audience.is_some())
            || input.revision.is_some_and(|revision| revision < 1)
            || input
                .question
                .as_ref()
                .is_none_or(|question| question.trim().is_empty())
                && !open
            || input
                .question
                .as_ref()
                .is_some_and(|question| question.chars().count() > 8000)
            || input.choices.len() > 50
            || input.choices.iter().collect::<HashSet<_>>().len() != input.choices.len()
            || input.tables.keys().any(|key| !input.choices.contains(key))
            || input
                .tables
                .values()
                .flat_map(HashMap::values)
                .any(|value| value.chars().count() > 8000)
        {
            return Err(laravel::abort(422));
        }
        Ok(input)
    }

    fn snapshot(&self, choice: &Choice, current: bool) -> laravel::Result<Option<Value>> {
        if let Some(controls) = self.tables.get(&choice.key) {
            if !current
                || choice.kind != "table"
                || !controls
                    .keys()
                    .all(|name| choice.targets.contains_key(name))
            {
                return Err(laravel::abort(422));
            }
            return Ok(Some(serde_json::to_value(controls)?));
        }
        if choice.kind != "draft" {
            return Ok(None);
        }
        let draft = self
            .draft
            .get(&choice.key)
            .filter(|value| current && !value.is_array() && !value.is_object())
            .or_abort(422)?;
        Ok(Some(draft.clone()))
    }
}

#[derive(Clone, Serialize, Deserialize)]
pub(super) struct Location {
    pub key: String,
    pub page: PageLocation,
    pub used: BTreeSet<String>,
}

impl Location {
    fn new(source: &Source) -> Self {
        Self {
            key: source.key.clone(),
            page: source.location.clone(),
            used: BTreeSet::new(),
        }
    }

    pub(super) async fn resolve(
        &self,
        context: &Context,
        task: bool,
    ) -> laravel::Result<Option<Source>> {
        // Each location rebinds under its own parents, which may differ from the request's.
        crate::resources::with_origin_parents(async {
            let Some((page, context)) = self.page.bind(context).await? else {
                return Ok(None);
            };
            Ok(
                accessible(Source::resolve(&context, page, task).await)?.filter(|source| {
                    source.key == self.key
                        && self.used.iter().all(|key| source.choice(key).is_some())
                }),
            )
        })
        .await
    }
}

#[derive(Serialize, Deserialize)]
struct Message {
    question: String,
    answer: String,
    coverage: Vec<Coverage>,
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    suggestions: Vec<Value>,
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    views: Vec<ViewRequest>,
}

#[derive(Serialize, Deserialize)]
pub(super) struct Thread {
    pub id: Uuid,
    pub owner: String,
    pub readers: Vec<String>,
    pub sdk: Option<String>,
    // The first location always owns the agent, title and suggestion targets.
    locations: Vec<Location>,
    choices: Vec<String>,
    targets: BTreeSet<String>,
    messages: Vec<Message>,
}

impl Thread {
    async fn sources(&self, context: &Context) -> laravel::Result<Option<Vec<Arc<Source>>>> {
        let mut sources = Vec::new();
        for location in &self.locations {
            let Some(source) = location.resolve(context, false).await? else {
                return Ok(None);
            };
            sources.push(Arc::new(source));
        }
        let origin = &sources[0];
        if (!self.readers.is_empty() && !origin.participants.keys().eq(self.readers.iter()))
            || !self.targets.iter().all(|key| {
                origin
                    .choices
                    .iter()
                    .any(|choice| choice.targets.contains_key(key))
            })
            || !Store::owns(self.sdk.as_deref().or_abort(404)?, &self.owner).await?
        {
            return Ok(None);
        }
        Ok(Some(sources))
    }

    fn prepare(
        &mut self,
        input: &Input,
        sources: &[Arc<Source>],
        conversations: &Conversations<'_>,
    ) -> laravel::Result<Prompt> {
        if !self.readers.is_empty() && !input.choices.is_empty() {
            return Err(laravel::abort(422));
        }
        let current = conversations.current.as_ref().map(|source| &source.key);
        let origin = &sources[0];
        let views = self.readers.is_empty().then_some(&origin.views);
        self.choices.clone_from(&input.choices);
        let mut reads = Vec::new();
        let mut coverage = Vec::new();
        let mut targets = Map::new();
        let mut editable = Map::new();
        for (index, key) in self.choices.iter().enumerate() {
            let (source, choice) = sources
                .iter()
                .find_map(|source| source.choice(key).map(|choice| (source, choice)))
                .or_abort(422)?;
            let original = source.key == origin.key;
            if !original && matches!(choice.kind, "tool" | "table") {
                return Err(laravel::abort(422));
            }
            let snapshot = input.snapshot(choice, current == Some(&source.key))?;
            if let Some(controls) = input.tables.get(key) {
                self.targets.extend(controls.keys().cloned());
            }
            if original {
                for (name, target) in &choice.targets {
                    let mut target = target.clone();
                    if choice.kind == "draft" {
                        let value = snapshot.as_ref().or_abort(422)?;
                        if !value.is_string() && !value.is_null() {
                            continue;
                        }
                        target["original"] = value.clone();
                        if choice.editable {
                            editable.insert(name.clone(), target.clone());
                        }
                    }
                    targets.insert(name.clone(), target);
                }
            }
            let location = if let Some(location) = self
                .locations
                .iter_mut()
                .find(|location| location.key == source.key)
            {
                location
            } else {
                self.locations.push(Location::new(source));
                self.locations.last_mut().expect("added source")
            };
            location.used.insert(key.clone());
            if choice.kind == "table" && snapshot.is_none() {
                continue;
            }
            let name = if choice.kind == "tool" {
                choice.field.clone()
            } else {
                let scope = if original { "original" } else { "additional" };
                let prefix = format!("{}:{scope}:{}", index + 1, choice.kind);
                let item = match choice.kind {
                    "selection" => prefix,
                    "draft" => format!(
                        "{prefix}:{}:{}",
                        choice.component.as_ref().or_abort(422)?,
                        choice.field
                    ),
                    _ => format!("{prefix}:{}", choice.field),
                };
                reads.push(Read {
                    item: item.clone(),
                    location: Location::new(source),
                    key: key.clone(),
                    snapshot,
                });
                item
            };
            coverage.push((
                name,
                Coverage {
                    title: source.title.clone(),
                    kind: choice.kind.to_owned(),
                    label: choice.label.clone(),
                    component: choice.component.clone().filter(|_| choice.kind == "draft"),
                    ran: (choice.kind == "tool").then_some(false),
                },
            ));
        }
        Ok(Prompt {
            task: None,
            context: conversations.context.clone(),
            origin: self.locations[0].clone(),
            owner: self.owner.clone(),
            conversation: self.sdk.clone(),
            text: input.question.clone().or_abort(422)?,
            targets,
            editable,
            views: views.cloned().unwrap_or_default(),
            reads,
            coverage,
        })
    }
}

pub(crate) struct Conversations<'a> {
    context: &'a Context,
    pub(super) store: Store,
    scope: String,
    current: Option<Arc<Source>>,
    audience: Option<String>,
}

impl<'a> Conversations<'a> {
    pub(crate) async fn respond(
        context: &'a Context,
        page: &Page,
        input: MethodRequest,
    ) -> laravel::Result<Response> {
        let conversations = Self::current(context, page).await?.or_abort(404)?;
        let result = Box::pin(conversations.handle(input)).await?;
        Ok(Json(json!({ "result": result })).into_response())
    }

    pub(super) fn store(context: &Context, page: &Page) -> laravel::Result<Option<Store>> {
        let request = context.request();
        let Some(user) = request.extension::<Participant>() else {
            return Ok(None);
        };
        if page.is_simple
            || PageLocation::for_agent(context).is_none()
            || (context.panel.has_tenancy() && request.extension::<Verified>().is_none())
            || !context
                .panel
                .pages
                .iter()
                .any(|candidate| Source::agent(context, candidate).is_some())
        {
            return Ok(None);
        }
        Ok(Some(Store {
            directory: directory(context)?,
            viewer: digest(&user.0),
        }))
    }

    pub(crate) async fn current(
        context: &'a Context,
        page: &Page,
    ) -> laravel::Result<Option<Self>> {
        let Some(store) = Self::store(context, page)? else {
            return Ok(None);
        };
        let key = context.request().encrypter()?.key();
        let scope = hmac::sign(key, [&store.directory, &store.viewer]);
        let current = Source::resolve(context, page, false).await?.map(Arc::new);
        let audience = current
            .as_ref()
            .filter(|source| {
                source.participants.len() > 1 && source.participants.contains_key(&store.viewer)
            })
            .map(|source| hmac::sign(key, source.participants.keys()));
        Ok(Some(Self {
            context,
            store,
            scope,
            current,
            audience,
        }))
    }

    pub(crate) fn props(&self) -> Value {
        let mut props = json!({"scope":self.scope});
        if let Some(source) = &self.current {
            props["source"] =
                json!({"key":source.key, "title":source.title, "choices":source.choices});
            let defaults: Vec<_> = source
                .choices
                .iter()
                .filter(|choice| choice.is_default)
                .map(|choice| &choice.key)
                .collect();
            if !defaults.is_empty() {
                props["source"]["defaults"] = json!(defaults);
            }
            if let Some(key) = &self.audience {
                props["source"]["audience"] =
                    json!({"key":key, "names":source.names(&self.store.viewer)});
            }
            if let Some(options) = &source.tasks {
                props["source"]["tasks"] = options.props(&self.store.viewer);
            }
        }
        props
    }

    async fn list(&self, arguments: &Map<String, Value>) -> laravel::Result<Value> {
        let page = match arguments.get("page") {
            Some(page) => page
                .as_u64()
                .filter(|page| (1..=1_000_000).contains(page))
                .or_abort(422)?,
            None => 1,
        };
        let mut skip = (page - 1) * PAGE_SIZE as u64;
        let mut items = Vec::new();
        let mut rows = self.store.list(PAGE_SIZE as u64 + 1);
        while let Some(rows) = rows.try_next().await? {
            for row in rows {
                let mut summary = match row.parse()? {
                    Conversation::Task { task } => {
                        let Some(source) = task.source(self.context).await? else {
                            continue;
                        };
                        json!({"title":source.title,"preview":task.request.limit(100),"shared":!task.readers.is_empty(),"taskStatus":task.status})
                    }
                    Conversation::Thread(thread) => {
                        let Some(sources) = thread.sources(self.context).await? else {
                            continue;
                        };
                        let first = &thread.messages[0];
                        let shared = !thread.readers.is_empty();
                        let preview = if shared {
                            &first.answer
                        } else {
                            &first.question
                        };
                        json!({"title":sources[0].title,"preview":preview.limit(100),"shared":shared})
                    }
                };
                if skip > 0 {
                    skip -= 1;
                    continue;
                }
                if items.len() == PAGE_SIZE {
                    return Ok(json!({"items":items, "hasMore":true}));
                }
                summary["id"] = json!(row.id);
                summary["updatedAt"] = json!(format!("{:.6}", row.updated_at));
                items.push(summary);
            }
        }
        Ok(json!({"items":items, "hasMore":false}))
    }

    async fn view(&self, arguments: Map<String, Value>) -> laravel::Result<Value> {
        let reference: ViewReference =
            serde_json::from_value(Value::Object(arguments)).map_err(|_| laravel::abort(422))?;
        let Conversation::Thread(thread) = self.store.find(reference.id, false).await?.parse()?
        else {
            return Err(laravel::abort(404));
        };
        let sources = thread.sources(self.context).await?.or_abort(404)?;
        let view = thread
            .messages
            .get(reference.message)
            .and_then(|message| message.views.get(reference.view))
            .or_abort(404)?;
        if !thread.readers.is_empty() || view.result || !view.available(&sources[0].views) {
            return Err(laravel::abort(404));
        }
        Ok(json!({"available":true}))
    }

    async fn handle(self, request: MethodRequest) -> laravel::Result<Value> {
        let arguments = request.arguments.or_abort(404)?;
        if arguments.get("scope").and_then(Value::as_str) != Some(&self.scope) {
            return Err(laravel::abort(404));
        }
        let open = match request.method.as_str() {
            "list" => return self.list(&arguments).await,
            "view" => return self.view(arguments).await,
            "delegate" => {
                let source = self.current.as_ref().or_abort(404)?;
                return Box::pin(Task::delegate(source, &self.store, arguments)).await;
            }
            method @ ("assign" | "answer" | "confirm" | "decline" | "resume" | "cancel") => {
                let id = arguments
                    .get("id")
                    .and_then(Value::as_str)
                    .and_then(|id| id.parse().ok())
                    .or_abort(404)?;
                let mut task = self.store.find(id, true).await?.task()?;
                return Box::pin(task.respond(self.context, &self.store, method, &arguments)).await;
            }
            "open" => true,
            "send" => false,
            _ => return Err(laravel::abort(404)),
        };
        let input = Input::parse(arguments, open)?;
        let (mut thread, mut sources, revision) = if let Some(id) = input.id {
            let row = self.store.find(id, open).await?;
            let revision = row.revision;
            let thread = match row.parse()? {
                Conversation::Thread(thread) => thread,
                Conversation::Task { task } if open => {
                    return task.open(self.context, &self.store).await;
                }
                Conversation::Task { .. } => return Err(laravel::abort(409)),
            };
            let sources = thread.sources(self.context).await?.or_abort(404)?;
            if open {
                return Ok(self.present(&thread, &sources, revision));
            }
            // The directory still holds the last verified turns while the SDK may be ahead.
            if input.revision != Some(revision) {
                return Err(laravel::abort(409));
            }
            (thread, sources, revision)
        } else {
            let current = self.current.as_ref().or_abort(404)?;
            if input.source.as_ref() != Some(&current.key)
                || (input.audience.is_some() && input.audience != self.audience)
            {
                return Err(laravel::abort(409));
            }
            let thread = Thread {
                id: uuid7(),
                owner: self.store.viewer.clone(),
                sdk: None,
                readers: if input.audience.is_some() {
                    current.participants.keys().cloned().collect()
                } else {
                    Vec::new()
                },
                locations: vec![Location::new(current)],
                choices: Vec::new(),
                messages: Vec::new(),
                targets: BTreeSet::new(),
            };
            (thread, vec![Arc::clone(current)], 0)
        };
        if let Some(current) = &self.current
            && input.source.as_ref() == Some(&current.key)
            && !sources.iter().any(|source| source.key == current.key)
        {
            sources.push(Arc::clone(current));
        }
        let prompt = thread.prepare(&input, &sources, &self)?;
        if revision > 0 {
            self.store.claim(thread.id, revision).await?;
        }
        let answer = sources[0].scope((sources[0].prompt)(prompt)).await?;
        thread.sdk = Some(answer.conversation);
        thread.targets.extend(answer.suggestions.keys().cloned());
        let sources = thread.sources(self.context).await?.or_abort(404)?;
        thread.messages.push(Message {
            question: input.question.or_abort(422)?,
            answer: answer.text,
            coverage: answer.coverage,
            suggestions: answer.suggestions.into_values().collect(),
            views: answer.views,
        });
        self.store.save(&thread, revision + 1).await?;

        // Only this response can apply edits, and the origin must still allow them.
        let mut result = self.present(&thread, &sources, revision + 1);
        let mut edits = answer.edits;
        edits.retain(|key| sources[0].choice(key).is_some_and(|choice| choice.editable));
        if !edits.is_empty() {
            result["edits"] = json!(edits);
        }
        Ok(result)
    }

    fn present(&self, thread: &Thread, sources: &[Arc<Source>], revision: i32) -> Value {
        let mut attached = Vec::new();
        for source in sources {
            for choice in &source.choices {
                if thread.choices.contains(&choice.key)
                    && (choice.kind != "draft"
                        || self
                            .current
                            .as_ref()
                            .is_some_and(|current| current.key == source.key))
                {
                    let mut item = json!(choice);
                    item["title"] = json!(source.title);
                    attached.push(item);
                }
            }
        }
        let read_only = thread.owner != self.store.viewer;
        let origin = &sources[0];
        let messages: Vec<_> = thread
            .messages
            .iter()
            .map(|message| {
                if read_only {
                    return json!({"answer":message.answer,"coverage":[]});
                }
                let mut presented = json!(message);
                for (index, view) in message.views.iter().enumerate() {
                    if !view.available(&origin.views) {
                        presented["views"][index] = Value::Null;
                    }
                }
                presented
            })
            .collect();
        let mut result = json!({"id":thread.id,"revision":revision,"origin":origin.key,"title":origin.title,"attached":attached,"messages":messages});
        if !thread.readers.is_empty() {
            result["readOnly"] = json!(read_only);
            result["audience"] = json!(origin.names(&self.store.viewer));
        }
        result
    }
}
