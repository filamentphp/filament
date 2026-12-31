use std::collections::{BTreeMap, HashSet};
use std::sync::Arc;

use laravel::ai::{Agent, Decision, Decisions, Tool, ToolCall, ToolOutput, Tools};
use laravel::queue::{Queueable, job};
use laravel::str::{Uuid, uuid7};
use laravel::{OrAbort, crypt, db};
use laravel_core::context::{Context as LaravelContext, Internals};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};

use super::Source;
use super::prompt::{Prompt, READ, Read};
use super::store::Store;
use super::task::{Operation, Options, Reply, Status, Task, valid_text};
use crate::actions::StaleRecord;
use crate::collaboration::audience::Participant;
use crate::forms::BoxFuture;
use crate::panel::CurrentPanel;
use crate::panel::auth::{RequesterCheck, digest};
use crate::panel::inspection::InspectedPanels;
use crate::{Context, localization};

pub(super) const ASK: &str = "askUser";
pub(super) const REQUEST: &str = "requestAction";

enum ActionStep {
    Pause(Status),
    Reply(String),
}

#[derive(Serialize, Deserialize)]
struct Ticket {
    id: Uuid,
    owner: String,
    directory: String,
    run: i32,
}

impl Ticket {
    fn new(task: &Task) -> Self {
        Self {
            id: task.id,
            owner: task.owner.clone(),
            directory: task.directory.clone(),
            run: task.run,
        }
    }

    async fn load(&self) -> laravel::Result<Box<Task>> {
        let store = Store {
            viewer: self.owner.clone(),
            directory: self.directory.clone(),
        };
        let task = store.find(self.id, false).await?.task()?;
        if self.run != task.run || self.directory != task.directory || self.owner != task.owner {
            return Err(laravel::abort(409));
        }
        Ok(task)
    }

    async fn finish(&self, failed: bool) -> laravel::Result<()> {
        let mut task = self.load().await?;
        match task.status {
            Status::Cancelling if !failed => task.save(Status::Stopped).await,
            Status::Running | Status::Queued | Status::Cancelling => {
                task.save(Status::Failed).await
            }
            _ => Ok(()),
        }
    }
}

#[derive(Queueable)]
pub(super) struct RunTask {
    ticket: String,
}

impl RunTask {
    pub async fn enqueue(task: &Task) -> laravel::Result<()> {
        Self {
            ticket: crypt::encrypt(Ticket::new(task))?,
        }
        .dispatch()
        .await?;
        Ok(())
    }
}

#[job(tries = 1)]
impl RunTask {
    async fn handle(self) -> laravel::Result<()> {
        let ticket: Ticket = crypt::decrypt(&self.ticket)?;
        let mut task = match ticket.load().await {
            Err(error) if error.status().as_u16() == 409 => return Ok(()),
            result => result?,
        };
        if task.status != Status::Queued || task.revision != ticket.run {
            return Ok(());
        }
        if let Err(error) = task.save(Status::Running).await {
            if error.status().as_u16() == 409 {
                return Ok(());
            }
            return Err(error);
        }
        // Even a synchronous queue can dispatch from another participant's request.
        if let Err(error) = fresh().run_work(Box::pin(task.work())).await {
            laravel::report(error);
            ticket.finish(false).await?;
        }
        Ok(())
    }

    async fn failed(self, _error: &laravel::Error) {
        if let Ok(ticket) = crypt::decrypt::<Ticket>(&self.ticket)
            && let Err(error) = ticket.finish(true).await
        {
            laravel::report(error);
        }
    }
}

fn fresh() -> LaravelContext {
    let current = LaravelContext::expect("agent task");
    // tenantquery:allow fresh: Rebuild the requester and verified tenant in a new work context.
    current.fresh().with_locale(current.locale())
}

impl Task {
    async fn requester(&self) -> laravel::Result<Context> {
        db::default_connection()?.use_write_connection_when_reading(true);
        // tenantquery:allow find: Only the original registered panel can authorize the task.
        let panel = InspectedPanels::find(&self.panel).await?.or_abort(404)?;
        CurrentPanel::restore(Arc::clone(&panel.settings))?;
        let request = panel
            .task_request(self.requester_id.clone(), &self.url, &self.host)
            .await?;
        if digest(&request.extension::<Participant>().or_abort(404)?.0) != self.owner {
            return Err(laravel::abort(403));
        }
        let page = panel
            .settings
            .pages
            .iter()
            .find(|page| page.slug() == self.page)
            .or_abort(404)?;
        Context::for_page(request, Arc::clone(&panel.settings), page).await
    }

    fn current(&self) -> BoxFuture<'_, Source> {
        Box::pin(fresh().run_work(async {
            let task = Ticket::new(self).load().await?;
            if task.status != Status::Running || task.revision != self.revision {
                return Err(laravel::abort(409));
            }
            self.source(&self.requester().await?).await?.or_abort(404)
        }))
    }

    async fn work(&mut self) -> laravel::Result<()> {
        self.requester().await?;
        let mut status = self.pause().await?;
        // A change during inference allows one fresh SDK continuation, not a retry loop.
        for _ in 0..2 {
            if status.is_some() {
                break;
            }
            let source = self.current().await?;
            self.prompt(&source).await?;
            status = if self.result.is_some() {
                Some(Status::Completed)
            } else {
                self.pause().await?
            };
        }
        self.current().await?;
        self.save(status.unwrap_or(Status::Failed)).await
    }

    fn snapshot(&self, source: &Source) -> laravel::Result<String> {
        let record = if self.actions.is_empty() {
            None
        } else {
            Some(
                &source
                    .tasks
                    .as_ref()
                    .or_abort(404)?
                    .record
                    .as_ref()
                    .or_abort(404)?
                    .0,
            )
        };
        let values = self
            .choices
            .iter()
            .filter_map(|key| source.choice(key).map(|choice| &choice.value))
            .collect::<Vec<_>>();
        Ok(digest(serde_json::to_vec(&(record, values))?))
    }

    async fn pause(&mut self) -> laravel::Result<Option<Status>> {
        while let Some(call) = self.pending.front() {
            let source = self.current().await?;
            let arguments = call.arguments.as_object().or_abort(409)?;
            if call.tool == ASK && arguments.len() == 1 {
                let question = arguments
                    .get("question")
                    .and_then(Value::as_str)
                    .filter(|value| valid_text(value))
                    .or_abort(409)?;
                self.questions.push(json!({"question":question}));
                self.assignee = Some(self.owner.clone());
                return Ok(Some(Status::Waiting));
            }
            if call.tool != REQUEST || arguments.len() != 2 {
                return Err(laravel::abort(409));
            }
            let name = arguments
                .get("action")
                .and_then(Value::as_str)
                .filter(|name| self.actions.iter().any(|action| action == name))
                .or_abort(409)?
                .to_owned();
            let input = arguments
                .get("input")
                .and_then(Value::as_str)
                .or_abort(409)?
                .to_owned();
            let outcome = match self.action(&source, &name, &input).await {
                Ok(ActionStep::Pause(status)) => return Ok(Some(status)),
                Ok(ActionStep::Reply(outcome)) => outcome,
                Err(error) if error.is::<StaleRecord>() => {
                    localization::get("filament-panels::agent.task.tools.stale")
                }
                Err(error) => return Err(error),
            };
            self.reply(json!({"outcome":outcome}))?;
            self.confirmation = None;
            self.decision = None;
            self.approval = None;
        }
        Ok(None)
    }

    async fn check_write(&self, name: &str) -> laravel::Result<Context> {
        let source = self.current().await?;
        Ok(self.writable(&source, name)?.context.clone())
    }

    /// A record change can hide or disable the action, so the agent reconsiders it.
    fn writable<'a>(&self, source: &'a Source, name: &str) -> laravel::Result<&'a Options> {
        let options = source.tasks.as_ref().or_abort(404)?;
        if !options.offers(name) || self.snapshot.as_ref() != Some(&self.snapshot(source)?) {
            return Err(laravel::Error::new(409, StaleRecord));
        }
        Ok(options)
    }

    async fn action(
        &mut self,
        source: &Source,
        name: &str,
        input: &str,
    ) -> laravel::Result<ActionStep> {
        if self.decision.as_deref() == Some("decline") {
            return Ok(ActionStep::Reply("declined".to_owned()));
        }
        // Resuming a proposal only reports the review. Applying it changes the record, so skip
        // the change check.
        if self.decision.as_deref() == Some("resume")
            && let Some((_, id)) = self
                .confirmation
                .as_ref()
                .filter(|change| change.proposal)
                .zip(self.approval.as_ref())
        {
            let options = source.tasks.as_ref().or_abort(404)?;
            let action = options
                .record
                .as_ref()
                .and_then(|(_, actions)| actions.definition(name))
                .ok_or_else(|| laravel::Error::new(409, StaleRecord))?
                .task_handler()?;
            return Ok(match action.review(&options.context, id).await? {
                None => ActionStep::Pause(Status::Review),
                Some(outcome) => ActionStep::Reply(outcome),
            });
        }
        let options = self.writable(source, name)?;
        let action = options.action(name)?.task_handler()?;
        let context = &options.context;
        let Some(change) = &self.confirmation else {
            self.confirmation = Some(
                action
                    .prepare(context, serde_json::from_str(input)?)
                    .await?,
            );
            return Ok(ActionStep::Pause(Status::Confirming));
        };
        match self.decision.as_deref() {
            Some("confirm") => {
                self.approval = action
                    .confirm(
                        context,
                        change,
                        options.agent,
                        Box::pin(self.check_write(name)),
                    )
                    .await?;
            }
            Some("resume") if self.approval.is_some() => (),
            _ => return Err(laravel::abort(409)),
        }
        if let Some(id) = &self.approval {
            match action.review(context, id).await?.as_deref() {
                None => return Ok(ActionStep::Pause(Status::Review)),
                Some("approved") => (),
                Some(decision) => return Ok(ActionStep::Reply(decision.to_owned())),
            }
        }
        let source = self.current().await?;
        let options = self.writable(&source, name)?;
        let handler = options.action(name)?.task_handler()?;
        handler
            .verify(&options.context, self.confirmation.as_ref().or_abort(409)?)
            .await?;
        // Reserve the request ID only once the attempt can start, so the task never lists
        // work that didn't run. A lost response is reconciled only through `result()`.
        let request_id = uuid7().to_string();
        self.operations.push(Operation {
            action: name.to_owned(),
            request_id: request_id.clone(),
            disclosed: false,
        });
        self.save(Status::Running).await?;
        let outcome = handler
            .attempt(
                &options.context,
                self.confirmation.as_ref().or_abort(409)?,
                self.approval.as_deref(),
                &request_id,
                Box::pin(self.check_write(name)),
            )
            .await?;
        // SDK callbacks load the persisted task, including its result-read requirements.
        self.operations.last_mut().or_abort(409)?.disclosed = true;
        self.save(Status::Running).await?;
        Ok(ActionStep::Reply(outcome))
    }

    async fn prompt(&mut self, source: &Source) -> laravel::Result<()> {
        let mut reads = Vec::new();
        let mut tools = Vec::new();
        for (index, key) in self.choices.iter().enumerate() {
            let choice = source.choice(key).or_abort(404)?;
            if choice.kind == "tool" {
                // The tool behind a choice can change after delegation, and a task never saves
                // records.
                if choice.changes {
                    return Err(laravel::abort(409));
                }
                tools.push(choice.field.clone());
                continue;
            }
            let prefix = format!("{}:original:{}", index + 1, choice.kind);
            reads.push(Read {
                item: if choice.kind == "selection" {
                    prefix
                } else {
                    format!("{prefix}:{}", choice.field)
                },
                location: self.origin.clone(),
                key: key.clone(),
                snapshot: None,
            });
        }
        let options = source.tasks.as_ref().or_abort(404)?;
        let mut inputs = Map::new();
        for action in self.actions.iter().filter(|name| options.offers(name)) {
            let (properties, required) =
                options.action(action)?.input_json_schema().or_abort(404)?;
            inputs.insert(action.clone(), json!({"type":"object","properties":properties,"required":required,"additionalProperties":false}));
        }
        let snapshot = self.snapshot(source)?;
        if self
            .snapshot
            .as_ref()
            .is_some_and(|previous| previous != &snapshot)
        {
            for reply in self
                .replies
                .values_mut()
                .filter(|reply| reply.call.tool == ASK)
            {
                reply.output["warning"] =
                    json!(localization::get("filament-panels::agent.task.tools.stale"));
            }
        }
        self.snapshot = Some(snapshot.clone());
        let task = Turn {
            ticket: Ticket::new(self),
            snapshot,
            replies: std::mem::take(&mut self.replies),
            inputs,
            tools,
        };
        let response = (source.prompt)(Prompt {
            task: Some(Arc::new(task)),
            context: options.context.clone(),
            origin: self.origin.clone(),
            owner: self.owner.clone(),
            conversation: self.sdk.clone(),
            text: self.request.clone(),
            reads,
            coverage: Vec::new(),
            targets: Map::new(),
            editable: Map::new(),
            views: Arc::default(),
        })
        .await?;
        self.sdk = Some(response.conversation);
        let mut ids = HashSet::new();
        for call in response.pending {
            if call.id.trim().is_empty()
                || call.id == "*"
                || !ids.insert(call.id.clone())
                || !matches!(call.tool.as_str(), ASK | REQUEST)
            {
                return Err(laravel::abort(409));
            }
            self.pending.push_back(call);
        }
        if self.pending.is_empty() {
            self.result = Some(response.text);
        }
        Ok(())
    }
}

pub(super) struct Turn {
    ticket: Ticket,
    snapshot: String,
    replies: BTreeMap<String, Reply>,
    pub inputs: Map<String, Value>,
    pub tools: Vec<String>,
}

impl Turn {
    pub async fn source(&self) -> laravel::Result<Source> {
        self.ticket.load().await?.current().await
    }

    pub async fn authorize(&self, call: &ToolCall, bound: Option<&Context>) -> laravel::Result<()> {
        if let Some(reply) = self.replies.get(&call.id)
            && (reply.call.tool != call.name || reply.call.arguments != call.arguments)
        {
            return Err(laravel::abort(409));
        }
        if call.name == READ {
            // The read handler resolves the source and returns its value in one operation.
            return Ok(());
        }
        let task = self.ticket.load().await?;
        let source = task.current().await?;
        if let Some(bound) = bound
            && self.tools.contains(&call.name)
        {
            // The SDK retains the callback, which may have captured the requester's former
            // role. Only a known user model can compare every account column, so fail closed.
            let options = source.tasks.as_ref().or_abort(404)?;
            let current = options.context.request();
            let check = options
                .viewer
                .as_ref()
                .map(|member| member.requester)
                .or_else(|| current.extension::<RequesterCheck>().copied())
                .or_abort(403)?;
            if bound.request().extension::<Participant>().or_abort(403)?.0
                != current.extension::<Participant>().or_abort(403)?.0
                || task.snapshot(&source)? != self.snapshot
                || !(check.0)(bound.request(), current)
            {
                return Err(laravel::abort(403));
            }
        }
        Ok(())
    }

    pub fn decisions(&self) -> Decisions {
        self.replies.keys().fold(Decisions::new(), |decisions, id| {
            decisions.with(id, Decision::Approve)
        })
    }

    pub fn add_tools<A: Agent>(self: &Arc<Self>, tools: &mut Tools<A>) {
        tools.push(self.gate(ASK, localization::get("filament-panels::agent.task.tools.ask_user"),
            json!({"type":"object","properties":{"question":{"type":"string"}},"required":["question"],"additionalProperties":false})));
        if !self.inputs.is_empty()
            || self
                .replies
                .values()
                .any(|reply| reply.call.tool == REQUEST)
        {
            tools.push(self.gate(REQUEST, localization::replace("filament-panels::agent.task.tools.request_action", &[("inputs",json!(self.inputs).to_string())]),
                json!({"type":"object","properties":{"action":{"type":"string","enum":self.inputs.keys().collect::<Vec<_>>()},"input":{"type":"string"}},"required":["action","input"],"additionalProperties":false})));
        }
    }

    fn gate<A: Agent>(
        self: &Arc<Self>,
        name: &'static str,
        description: String,
        schema: Value,
    ) -> Tool<A> {
        let turn = Arc::clone(self);
        Tool::dynamic(
            name,
            description.clone(),
            schema,
            move |context, arguments| {
                let turn = Arc::clone(&turn);
                async move {
                    // SDK approval only releases a previously authorized reply, never a handler.
                    let reply = turn
                        .replies
                        .get(&context.tool_call_id)
                        .filter(|reply| {
                            reply.call.tool == name && reply.call.arguments == arguments
                        })
                        .or_abort(409)?;
                    Ok(ToolOutput::json(reply.output.clone()))
                }
            },
        )
        .require_approval(description)
    }
}
