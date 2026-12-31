use std::collections::{BTreeMap, HashSet, VecDeque};
use std::sync::Arc;

use laravel::OrAbort;
use laravel::ai::PendingApproval;
use laravel::str::{Uuid, uuid7};
use laravel::stream::TryStreamExt;
use laravel_core::crypt::hmac;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

use super::conversations::Location;
use super::store::{Conversation, Store};
use super::worker::RunTask;
use super::{Conversations, Member, Source};
use crate::actions::{Action, Actions, Confirmation};
use crate::collaboration::audience::{PageSlug, Participant};
use crate::collaboration::directory::directory;
use crate::forms::{BoxFuture, Textarea};
use crate::infolists::TextEntry;
use crate::panel::auth::digest;
use crate::props::Prop;
use crate::resources::OriginParents;
use crate::schemas::{InboxItem, Method, Modal};
use crate::{Color, Context, localization};

pub(crate) struct Options {
    pub context: Context,
    /// The SDK agent's type name, which marks the approval requests a task makes.
    pub agent: &'static str,
    /// Whether a task may select application tools.
    pub allows_tools: bool,
    pub viewer: Option<Member>,
    pub participants: BTreeMap<String, Member>,
    /// Each offered action's registered name and label.
    pub actions: Vec<(String, String)>,
    pub record: Option<(String, Actions)>,
    pub operations: Vec<Value>,
}

impl Options {
    pub async fn offer(&mut self, names: Vec<String>) -> laravel::Result<()> {
        let (_, actions) = self.record.as_ref().or_abort(404)?;
        for name in names {
            if name.trim().is_empty() {
                return Err(laravel::Error::msg("a task action needs a nonblank name"));
            }
            if !self.offers(&name)
                && let Some(action) = actions.definition(&name)
                && action.task_available(&self.context).await?
            {
                let label = self.label(&name).await?;
                self.actions.push((name, label));
            }
        }
        Ok(())
    }

    pub fn offers(&self, name: &str) -> bool {
        self.actions.iter().any(|(action, _)| action == name)
    }

    pub fn action(&self, name: &str) -> laravel::Result<&Arc<Action>> {
        self.record
            .as_ref()
            .and_then(|(_, actions)| actions.definition(name))
            .filter(|_| self.offers(name))
            .or_abort(404)
    }

    /// The registered action's label for the current record, or its name when only the
    /// browser can evaluate the label or the action is no longer registered.
    pub async fn label(&self, name: &str) -> laravel::Result<String> {
        let Some(action) = self
            .record
            .as_ref()
            .and_then(|(_, actions)| actions.definition(name))
        else {
            return Ok(name.to_owned());
        };
        Ok(action
            .server_label(&self.context)
            .await?
            .unwrap_or_else(|| name.to_owned()))
    }

    fn names(&self, viewer: &str) -> Vec<&str> {
        self.participants
            .iter()
            .filter(|(key, _)| *key != viewer)
            .map(|(_, member)| member.name.as_str())
            .collect()
    }

    fn audience(&self, viewer: &str) -> Option<String> {
        if self.participants.len() < 2 || !self.participants.contains_key(viewer) {
            return None;
        }
        let key = self.context.request().encrypter().ok()?.key();
        Some(hmac::sign(
            key,
            std::iter::once("task:").chain(self.participants.keys().map(String::as_str)),
        ))
    }

    pub fn props(&self, viewer: &str) -> Value {
        let actions = self
            .actions
            .iter()
            .map(|(key, label)| json!({"key":key, "label":label}))
            .collect::<Vec<_>>();
        let mut props = json!({"actions":actions});
        if !self.allows_tools {
            props["excludesTools"] = json!(true);
        }
        if let Some(key) = self.audience(viewer) {
            props["audience"] = json!({"key":key,"names":self.names(viewer)});
        }
        props
    }

    fn name(&self, key: &str, shared: bool) -> String {
        let member = if shared {
            self.participants.get(key)
        } else {
            self.viewer.as_ref()
        };
        member
            .map(|member| member.name.clone())
            .or_else(|| {
                self.context
                    .request()
                    .extension::<crate::panel::auth::ProfileName>()
                    .map(|name| name.0.clone())
            })
            .unwrap_or_else(|| localization::get("filament-panels::collaboration.participant"))
    }
}

#[derive(Deserialize)]
struct Delegation {
    source: String,
    question: String,
    audience: Option<String>,
    #[serde(default)]
    choices: Vec<String>,
    #[serde(default)]
    actions: Vec<String>,
}

#[derive(Serialize, Deserialize, Clone, Copy, PartialEq, Eq)]
#[serde(rename_all = "lowercase")]
pub(super) enum Status {
    Queued,
    Running,
    Waiting,
    Confirming,
    Review,
    Cancelling,
    Stopped,
    Completed,
    Failed,
}

#[derive(Serialize, Deserialize)]
pub(super) struct Operation {
    pub action: String,
    pub request_id: String,
    pub disclosed: bool,
}

#[derive(Serialize, Deserialize)]
pub(super) struct Task {
    pub id: Uuid,
    pub directory: String,
    pub owner: String,
    pub requester_id: String,
    pub panel: String,
    pub page: String,
    pub url: String,
    pub host: String,
    pub origin: Location,
    pub readers: Vec<String>,
    pub request: String,
    pub choices: Vec<String>,
    pub actions: Vec<String>,
    pub revision: i32,
    pub run: i32,
    pub status: Status,
    pub sdk: Option<String>,
    pub pending: VecDeque<PendingApproval>,
    pub replies: BTreeMap<String, Reply>,
    pub questions: Vec<Value>,
    pub operations: Vec<Operation>,
    pub assignee: Option<String>,
    pub confirmation: Option<Confirmation>,
    pub decision: Option<String>,
    pub approval: Option<String>,
    pub snapshot: Option<String>,
    pub result: Option<String>,
}

impl Task {
    pub async fn delegate(
        source: &Source,
        store: &Store,
        arguments: Map<String, Value>,
    ) -> laravel::Result<Value> {
        let options = source.tasks.as_ref().or_abort(409)?;
        if ["id", "draft", "tables"]
            .iter()
            .any(|key| arguments.contains_key(*key))
            || arguments.get("audience").is_some_and(Value::is_null)
        {
            return Err(laravel::abort(422));
        }
        let input: Delegation =
            serde_json::from_value(Value::Object(arguments)).map_err(|_| laravel::abort(422))?;
        if input.source != source.key
            || (input.audience.is_some() && input.audience != options.audience(&store.viewer))
        {
            return Err(laravel::abort(409));
        }
        if !valid_text(&input.question)
            || (input.audience.is_some()
                && (!input.choices.is_empty() || !input.actions.is_empty()))
            || [&input.choices, &input.actions].iter().any(|keys| {
                keys.len() > 50 || keys.iter().collect::<HashSet<_>>().len() != keys.len()
            })
            || input.actions.iter().any(|name| !options.offers(name))
        {
            return Err(laravel::abort(422));
        }
        for key in &input.choices {
            let choice = source.choice(key).or_abort(422)?;
            // Tasks run without anyone to confirm a change, so tools that save records stay with
            // conversations.
            if matches!(choice.kind, "draft" | "table")
                || choice.changes
                || (choice.kind == "tool" && !options.allows_tools)
            {
                return Err(laravel::abort(422));
            }
        }
        let context = &options.context;
        let request = context.request();
        let (_, id): (String, Value) =
            serde_json::from_str(&request.extension::<Participant>().or_abort(404)?.0)?;
        let mut task = Self {
            id: uuid7(),
            directory: store.directory.clone(),
            owner: store.viewer.clone(),
            requester_id: id.to_string(),
            panel: context.panel.id.clone(),
            page: request.extension::<PageSlug>().or_abort(404)?.0.clone(),
            url: request
                .uri()
                .path_and_query()
                .or_abort(404)?
                .as_str()
                .to_owned(),
            host: request.host(),
            origin: Location {
                key: source.key.clone(),
                page: source.location.clone(),
                used: input.choices.iter().cloned().collect(),
            },
            readers: if input.audience.is_some() {
                options.participants.keys().cloned().collect()
            } else {
                Vec::new()
            },
            request: input.question,
            choices: input.choices,
            actions: input.actions,
            status: Status::Queued,
            revision: 0,
            run: 0,
            sdk: None,
            pending: VecDeque::new(),
            replies: BTreeMap::new(),
            questions: Vec::new(),
            operations: Vec::new(),
            assignee: None,
            confirmation: None,
            decision: None,
            approval: None,
            snapshot: None,
            result: None,
        };
        task.publish(context, store, Status::Queued).await
    }

    pub fn store(&self) -> Store {
        Store {
            directory: self.directory.clone(),
            viewer: self.owner.clone(),
        }
    }

    pub async fn save(&mut self, status: Status) -> laravel::Result<()> {
        self.status = status;
        self.revision += 1;
        if status == Status::Queued {
            self.run = self.revision;
        }
        self.store().save_task(self).await
    }

    async fn publish(
        &mut self,
        context: &Context,
        store: &Store,
        status: Status,
    ) -> laravel::Result<Value> {
        self.save(status).await?;
        if status == Status::Queued {
            if let Err(error) = RunTask::enqueue(self).await {
                laravel::report(error);
                self.save(Status::Failed).await?;
            }
            return store
                .find(self.id, true)
                .await?
                .task()?
                .open(context, store)
                .await;
        }
        self.open(context, store).await
    }

    pub fn source<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Option<Source>> {
        Box::pin(async move {
            let viewer = digest(
                &context
                    .request()
                    .extension::<Participant>()
                    .or_abort(404)?
                    .0,
            );
            if self.directory != directory(context)?
                || (viewer != self.owner && !self.readers.contains(&viewer))
            {
                return Ok(None);
            }
            let Some(mut source) = self.origin.resolve(context, true).await? else {
                return Ok(None);
            };
            let parents = source.parents.clone();
            let Some(options) = &mut source.tasks else {
                return Ok(None);
            };
            if (!self.readers.is_empty() && !options.participants.keys().eq(&self.readers))
                || (if let Some(id) = &self.sdk {
                    !Store::owns(id, &self.owner).await?
                } else {
                    false
                })
            {
                return Ok(None);
            }
            // The origin's actions read their records under the parents it verified.
            let available = OriginParents::scope(parents.as_ref(), async {
                for operation in &self.operations {
                    // A completed action may have disabled itself. Check result access, not write access.
                    let outcome = match options
                        .record
                        .as_ref()
                        .and_then(|(_, actions)| actions.definition(&operation.action))
                        .and_then(|action| action.task_handler().ok())
                    {
                        Some(handler) => handler
                            .outcome(&options.context, &operation.request_id)
                            .await
                            .ok(),
                        None => None,
                    };
                    // Once released to the SDK, the outcome may appear anywhere in its history.
                    // A reserved request ID alone must not prevent cancellation before the claim.
                    if operation.disclosed && outcome.is_none() {
                        return Ok(false);
                    }
                    let label = options.label(&operation.action).await?;
                    options.operations.push(
                        json!({"action":label, "outcome":outcome.as_deref().unwrap_or("unavailable")}),
                    );
                }
                Ok::<_, laravel::Error>(true)
            })
            .await?;
            if !available {
                return Ok(None);
            }
            Ok(Some(source))
        })
    }

    pub async fn open(&self, context: &Context, store: &Store) -> laravel::Result<Value> {
        let source = self.source(context).await?.or_abort(404)?;
        let options = source.tasks.as_ref().or_abort(404)?;
        let shared = !self.readers.is_empty();
        let mut task = json!({"request":self.request,"requester":options.name(&self.owner, shared),"status":self.status,"questions":self.questions,"operations":options.operations});
        if let Some(assignee) = &self.assignee
            && self.status == Status::Waiting
        {
            task["assignee"] = json!(options.name(assignee, shared));
            if assignee == &store.viewer {
                task["canAnswer"] = json!(true);
            }
            if shared && store.viewer == self.owner {
                task["assignees"] = json!(
                    options
                        .participants
                        .iter()
                        .filter(|(key, _)| *key != assignee)
                        .map(|(key, member)| json!({"key":key,"name":member.name}))
                        .collect::<Vec<_>>()
                );
            }
        }
        if let Some(change) = &self.confirmation
            && matches!(self.status, Status::Confirming | Status::Review)
        {
            let action = options
                .record
                .as_ref()
                .and_then(|(_, actions)| actions.definition(&change.action));
            let input = source
                .scope(change.display_input(&options.context, action.map(AsRef::as_ref)))
                .await?;
            let label = source.scope(options.label(&change.action)).await?;
            task["confirmation"] = json!({"action":label,"target":change.target,"input":input,"available":options.offers(&change.action)});
            if change.proposal {
                task["confirmation"]["proposal"] = json!(true);
            }
        }
        if let Some(result) = &self.result {
            task["result"] = json!(result);
        }
        let mut output = json!({"id":self.id,"revision":self.revision,"origin":source.key,"title":source.title,"task":task,"attached":[],"messages":[]});
        if shared {
            output["readOnly"] = json!(store.viewer != self.owner);
            output["audience"] = json!(options.names(&store.viewer));
        }
        Ok(output)
    }

    pub async fn respond(
        &mut self,
        context: &Context,
        store: &Store,
        method: &str,
        arguments: &Map<String, Value>,
    ) -> laravel::Result<Value> {
        let source = self.source(context).await?.or_abort(404)?;
        if arguments.get("revision") != Some(&json!(self.revision)) {
            return Err(laravel::abort(409));
        }
        let assigned = self.assignee.as_ref() == Some(&store.viewer);
        if self.owner != store.viewer && !(method == "answer" && assigned) {
            return Err(laravel::abort(403));
        }
        let status = match (method, self.status) {
            ("cancel", Status::Running) => Status::Cancelling,
            ("cancel", Status::Waiting | Status::Confirming | Status::Review | Status::Queued) => {
                Status::Stopped
            }
            ("assign", Status::Waiting) => {
                let id = arguments
                    .get("assignee")
                    .and_then(Value::as_str)
                    .or_abort(409)?;
                self.assignee = Some(
                    self.readers
                        .iter()
                        .find(|reader| *reader == id)
                        .or_abort(409)?
                        .clone(),
                );
                Status::Waiting
            }
            ("answer", Status::Waiting) if assigned => {
                let answer = arguments
                    .get("answer")
                    .and_then(Value::as_str)
                    .filter(|answer| valid_text(answer))
                    .or_abort(422)?;
                let question = self.questions.last_mut().or_abort(409)?;
                question["answer"] = json!(answer);
                question["answeredBy"] = json!(
                    source
                        .tasks
                        .as_ref()
                        .or_abort(404)?
                        .name(&store.viewer, !self.readers.is_empty())
                );
                self.reply(json!({"answer":answer}))?;
                self.assignee = None;
                Status::Queued
            }
            ("confirm" | "decline", Status::Confirming) | ("resume", Status::Review) => {
                self.decision = Some(method.to_owned());
                Status::Queued
            }
            _ => return Err(laravel::abort(409)),
        };
        self.publish(context, store, status).await
    }

    pub fn reply(&mut self, output: Value) -> laravel::Result<()> {
        let call = self.pending.pop_front().or_abort(409)?;
        self.replies.insert(call.id.clone(), Reply { call, output });
        Ok(())
    }
}

#[derive(Serialize, Deserialize, Clone)]
pub(super) struct Reply {
    pub call: PendingApproval,
    pub output: Value,
}

pub(super) fn valid_text(text: &str) -> bool {
    !text.trim().is_empty() && text.chars().count() <= 8000
}

/// Outstanding delegated work on the current panel and tenant.
#[derive(Debug)]
pub struct Tasks;

impl Tasks {
    /// Lists authorized questions, confirmations and reviews with links back to the task.
    #[must_use]
    pub fn inbox() -> Prop<Vec<InboxItem>> {
        Prop::from(|context: Context| async move {
            let mut items = Vec::new();
            let Some(slug) = context.request().extension::<PageSlug>() else {
                return Ok(items);
            };
            let page = context
                .panel
                .pages
                .iter()
                .find(|page| page.slug() == slug.0)
                .or_abort(404)?;
            let Some(store) = Conversations::store(&context, page)? else {
                return Ok(items);
            };
            let mut rows = store.list(50);
            while let Some(rows) = rows.try_next().await? {
                for row in rows {
                    let Conversation::Task { task } = row.parse()? else {
                        continue;
                    };
                    if !matches!(
                        task.status,
                        Status::Waiting | Status::Confirming | Status::Review
                    ) {
                        continue;
                    }
                    let Some(source) = task.source(&context).await? else {
                        continue;
                    };
                    if let Some(item) = inbox_item(&context, &store, &task, &source).await? {
                        items.push(item);
                    }
                }
            }
            Ok(items)
        })
    }
}

// The task's inbox item for the viewer, with the responses they may give from it.
async fn inbox_item(
    context: &Context,
    store: &Store,
    task: &Task,
    source: &Source,
) -> laravel::Result<Option<InboxItem>> {
    let options = source.tasks.as_ref().or_abort(404)?;
    let registered = task.confirmation.as_ref().and_then(|change| {
        options
            .record
            .as_ref()
            .and_then(|(_, actions)| actions.definition(&change.action))
    });
    // The reviewer sees the approval in their own inbox, so the requester
    // only needs the item once the round has a decision.
    let decision = if task.status == Status::Review
        && task.confirmation.is_some()
        && let Some(id) = &task.approval
    {
        match registered.and_then(|action| action.task_handler().ok()) {
            Some(handler) => match source.scope(handler.review(&options.context, id)).await {
                Ok(None) => return Ok(None),
                Ok(decision) => decision,
                // A round the requester can no longer read still lets them resume the task.
                Err(_) => None,
            },
            None => None,
        }
    } else {
        None
    };
    let assignee = task.assignee.as_ref().unwrap_or(&task.owner);
    let shared = !task.readers.is_empty();
    let id = if shared {
        options.participants.get(assignee).or_abort(404)?.id.clone()
    } else {
        let value: Value = serde_json::from_str(&task.requester_id)?;
        value.as_str().unwrap_or(&task.requester_id).to_owned()
    };
    let title = if let Some(change) = &task.confirmation {
        localization::replace(
            if task.status == Status::Review {
                "filament-panels::agent.task.inbox.review"
            } else {
                "filament-panels::agent.task.inbox.confirmation"
            },
            &[
                ("action", source.scope(options.label(&change.action)).await?),
                ("target", change.target.clone()),
            ],
        )
    } else {
        task.questions
            .last()
            .and_then(|question| question["question"].as_str())
            .or_abort(409)?
            .to_owned()
    };
    let mut actions = if task.status == Status::Waiting && *assignee == store.viewer {
        vec![answer_action(context, store, task, &title)]
    } else if let Some(change) = &task.confirmation
        && task.owner == store.viewer
    {
        let input = source
            .scope(change.display_input(&options.context, registered.map(AsRef::as_ref)))
            .await?;
        let heading = localization::replace(
            if task.status == Status::Review {
                "filament-panels::agent.task.review_action"
            } else {
                "filament-panels::agent.task.confirm_action"
            },
            &[
                ("action", source.scope(options.label(&change.action)).await?),
                ("target", change.target.clone()),
            ],
        );
        let available = options.offers(&change.action);
        confirmation_actions(
            context,
            store,
            task,
            &heading,
            &input,
            available,
            decision.as_deref(),
        )
    } else {
        Vec::new()
    };
    actions.push(
        Action::new("open")
            .label(localization::get("filament-panels::agent.task.inbox.open"))
            .color(Color::Gray)
            .url(format!("#filament-agent-task={}", task.id)),
    );
    // The revision identifies the question or confirmation the user saw, so an
    // item that changed since is refused.
    Ok(Some(
        InboxItem::new(format!("agent-task-{}-{}", task.id, task.revision))
            .title(title)
            .assigned_to(
                id,
                options.name(assignee, shared),
                *assignee == store.viewer,
            )
            .actions(actions),
    ))
}

// Answers the task's current question from the inbox.
fn answer_action(context: &Context, store: &Store, task: &Task, question: &str) -> Action {
    Action::new("answer")
        .label(localization::get(
            "filament-panels::agent.task.inbox.answer",
        ))
        .modal(
            Modal::new()
                .heading(question.to_owned())
                .submit_action_label(localization::get("filament-panels::agent.task.send_answer")),
        )
        .schema([Textarea::new("answer")
            .label(localization::get("filament-panels::agent.task.answer"))
            .required(true)
            .max_length(8000)])
        .action(respond(store, task, "answer"))
        .success_redirect_url(context.request().url())
}

// Confirms, declines or resumes the task's requested action from the inbox.
fn confirmation_actions(
    context: &Context,
    store: &Store,
    task: &Task,
    heading: &str,
    input: &[Value],
    available: bool,
    decision: Option<&str>,
) -> Vec<Action> {
    let entries: Vec<TextEntry> = input
        .iter()
        .enumerate()
        .map(|(index, field)| {
            TextEntry::new(format!("input{index}"))
                .label(field["label"].as_str().unwrap_or_default().to_owned())
                .state(field["value"].clone())
        })
        .collect();
    let description = match decision {
        Some(decision) => Some(localization::get(&format!(
            "filament-actions::approval.status.{}",
            if decision == "changesRequested" {
                "changes_requested"
            } else {
                decision
            }
        ))),
        None if available => None,
        None => Some(localization::get("filament-panels::agent.task.unavailable")),
    };
    let methods: &[(&'static str, Color)] = if task.status == Status::Review {
        &[("resume", Color::Primary)]
    } else if available {
        &[("confirm", Color::Primary), ("decline", Color::Gray)]
    } else {
        &[("decline", Color::Gray)]
    };
    methods
        .iter()
        .map(|(method, color)| {
            let label = localization::get(&format!("filament-panels::agent.task.{method}"));
            let mut modal = Modal::new()
                .heading(heading.to_owned())
                .submit_action_label(label.clone());
            if let Some(description) = &description {
                modal = modal.description(description.clone());
            }
            let mut action = Action::new(*method)
                .label(label)
                .color(color.clone())
                .modal(modal);
            if !entries.is_empty() {
                action = action.schema(entries.clone());
            }
            action
                .requires_confirmation(true)
                .action(respond(store, task, method))
                .success_redirect_url(context.request().url())
        })
        .collect()
}

// Responds to the task at the revision the inbox showed, through the assistant's own checks.
fn respond(store: &Store, task: &Task, method: &'static str) -> Method {
    let (store, id, revision) = (store.clone(), task.id, task.revision);
    Method::write(move |context: Context, data: Map<String, Value>| {
        let store = store.clone();
        async move {
            let mut arguments = Map::from_iter([("revision".to_owned(), json!(revision))]);
            if let Some(answer) = data.get("answer") {
                arguments.insert("answer".to_owned(), answer.clone());
            }
            let mut task = store.find(id, true).await?.task()?;
            Box::pin(task.respond(&context, &store, method, &arguments)).await?;
            Ok(())
        }
    })
}
