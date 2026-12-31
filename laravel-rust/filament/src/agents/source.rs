use std::collections::{BTreeMap, HashSet};
use std::mem;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::str::Str;
use serde::Serialize;
use serde_json::{Map, Value, json};

use super::task::Options;
use super::{Discuss, Member, Members, RegisteredAgent, Registration, SendPrompt, View};
use crate::collaboration::audience::Participant;
use crate::forms::{BoxFuture, Form};
use crate::panel::auth::{RequesterCheck, digest};
use crate::panel::origin::{EditViewer, PageLocation};
use crate::resources::OriginParents;
use crate::schemas::Inner;
use crate::{Context, Page};

#[derive(Clone, Copy, Debug)]
pub(crate) struct ResolveSource {
    pub(crate) uses_extension: bool,
    pub(crate) bind: for<'a> fn(&'a Context, &'a Page) -> BoxFuture<'a, (Context, Value)>,
    pub(crate) populate: for<'a> fn(&'a Context, &'a Page, &'a mut Source) -> BoxFuture<'a, ()>,
}

struct Authorized<'a> {
    agent: &'a RegisteredAgent,
    context: Context,
    location: PageLocation,
    key: String,
    viewer: Option<Member>,
}

pub(crate) struct DiscussionAgent {
    pub(crate) key: String,
    pub(crate) prompt: Discuss,
}

#[derive(Serialize)]
pub(super) struct Choice {
    pub key: String,
    pub kind: &'static str,
    pub field: String,
    pub label: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub component: Option<String>,
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    pub editable: bool,
    /// Whether the tool creates or updates records.
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    pub changes: bool,
    #[serde(skip)]
    pub is_default: bool,
    #[serde(skip)]
    pub value: Value,
    #[serde(skip)]
    pub targets: Map<String, Value>,
}

pub(crate) struct Source {
    pub(super) prompt: SendPrompt,
    pub(super) key: String,
    pub(super) title: String,
    pub(super) location: PageLocation,
    pub(super) choices: Vec<Choice>,
    pub(super) views: Arc<[View]>,
    pub(crate) participants: BTreeMap<String, Member>,
    pub(crate) tasks: Option<Options>,
    /// The parents a rebound origin verified, since later reads run after the rebinding.
    pub(super) parents: Option<OriginParents>,
}

impl Source {
    /// Runs a later read through this source, such as its prompt and the app tools it runs,
    /// under the parents its page verified.
    pub(super) async fn scope<F: Future>(&self, future: F) -> F::Output {
        OriginParents::scope(self.parents.as_ref(), future).await
    }

    pub(super) fn choice(&self, key: &str) -> Option<&Choice> {
        self.choices.iter().find(|choice| choice.key == key)
    }

    pub(super) fn agent<'a>(context: &'a Context, page: &'a Page) -> Option<&'a RegisteredAgent> {
        if page.is_simple {
            return None;
        }
        match &page.agent {
            Registration::Inherit => context.panel.agent.as_ref(),
            Registration::Disabled => None,
            Registration::Page(agent) | Registration::Resource(agent) => Some(agent),
        }
    }

    async fn registration<'a>(
        context: &'a Context,
        page: &'a Page,
    ) -> laravel::Result<Option<Authorized<'a>>> {
        let Some(agent) = Self::agent(context, page) else {
            return Ok(None);
        };
        let (context, target) = match &page.resource {
            Some(resource) => (resource.agent_source.bind)(context, page).await?,
            None => (context.clone(), Value::Null),
        };
        let viewer = &context
            .request()
            .extension::<Participant>()
            .or_abort(404)?
            .0;
        if agent.members.is_some() && agent.check.is_none() {
            return Err(laravel::Error::msg(
                "sharing answers requires authorize_using()",
            ));
        }
        let viewer = if let Some(check) = &agent.check {
            let Some(member) = check(context.clone(), viewer.clone()).await? else {
                return Ok(None);
            };
            Some(member)
        } else {
            None
        };
        let location = PageLocation::for_agent(&context).or_abort(404)?;
        // Falling back to the same SDK type at a broader level must not change a thread's policy.
        let level = match page.agent {
            Registration::Page(_) => "page",
            Registration::Resource(_) => "resource",
            Registration::Inherit => "panel",
            Registration::Disabled => return Ok(None),
        };
        let key = digest(serde_json::to_vec(&(&location, level, agent.name, target))?);
        Ok(Some(Authorized {
            agent,
            context,
            location,
            key,
            viewer,
        }))
    }

    pub(crate) async fn discussion(
        context: &Context,
        page: &Page,
        scope: &str,
        component: &str,
    ) -> laravel::Result<Option<DiscussionAgent>> {
        // Rebinding a page cannot rebuild access supplied by application middleware.
        if page
            .resource
            .as_ref()
            .is_some_and(|resource| resource.agent_source.uses_extension)
        {
            return Ok(None);
        }
        let Some(registration) = Self::registration(context, page).await? else {
            return Ok(None);
        };
        let Some(prompt) = (registration.agent.discuss)() else {
            return Ok(None);
        };
        Ok(Some(DiscussionAgent {
            key: digest(serde_json::to_vec(&(scope, registration.key, component))?),
            prompt,
        }))
    }

    async fn members(
        agent: &RegisteredAgent,
        context: &Context,
        members: Option<&Members>,
    ) -> laravel::Result<BTreeMap<String, Member>> {
        let mut participants = BTreeMap::new();
        if let Some(members) = members {
            let check = agent
                .check
                .as_ref()
                .ok_or_else(|| laravel::Error::msg("sharing requires authorize_using()"))?;
            for identity in members(context.clone()).await? {
                let Some(user) = check(context.clone(), identity.clone()).await? else {
                    participants.clear();
                    break;
                };
                participants.insert(digest(&identity), user);
            }
        }
        Ok(participants)
    }

    #[expect(
        clippy::too_many_lines,
        reason = "the source binds its tools, page fields, record and components in one pass"
    )]
    pub(super) async fn resolve(
        context: &Context,
        page: &Page,
        task: bool,
    ) -> laravel::Result<Option<Self>> {
        let Some(Authorized {
            agent,
            context,
            location,
            key,
            viewer,
        }) = Self::registration(context, page).await?
        else {
            return Ok(None);
        };
        let participants = if task {
            BTreeMap::new()
        } else {
            Self::members(agent, &context, agent.members.as_ref()).await?
        };
        let tasks = if !page
            .resource
            .as_ref()
            .is_some_and(|resource| resource.agent_source.uses_extension)
            && agent.tasks.resolve(&context).await?
        {
            Some(Options {
                context: context.clone(),
                agent: agent.name,
                // A contextual tool may capture the requester's role, which only a requester
                // check can compare before each call.
                allows_tools: !agent.contextual_tools
                    || viewer.is_some()
                    || context.request().extension::<RequesterCheck>().is_some(),
                viewer,
                participants: Self::members(agent, &context, agent.task_members.as_ref()).await?,
                actions: Vec::new(),
                record: None,
                operations: Vec::new(),
            })
        } else {
            None
        };
        let mut title = page.title_text();
        if page.resource.is_some()
            && let Some(record) = &location.record
        {
            title.push_str(" #");
            title.push_str(record);
        }
        let views = if task {
            Vec::new()
        } else {
            agent.views.resolve(&context).await?
        };
        let mut names = HashSet::new();
        if views.iter().any(|view| !names.insert(&view.name)) {
            return Err(laravel::Error::msg("each agent view needs a unique name"));
        }
        let (tools, prompt) = (agent.bind)(context.clone()).await?;
        let mut source = Self {
            prompt,
            key,
            title,
            location,
            choices: Vec::new(),
            views: views.into(),
            participants,
            tasks,
            parents: OriginParents::current(),
        };
        for tool in tools {
            let definition = json!(task.then_some(&tool.definition));
            let choice = source.add("tool", tool.definition.name(), definition, None)?;
            choice.label = tool.label.unwrap_or_else(|| mem::take(&mut choice.label));
            choice.changes = tool.changes;
        }
        if let Some(settings) = &page.agent_context {
            let defaults = settings.page.defaults.resolve(&context).await?;
            let mut optional = settings.page.optional.resolve(&context).await?;
            for (field, value) in defaults {
                optional.remove(&field);
                source.add("page", &field, value, None)?.is_default = true;
            }
            for (field, value) in optional {
                source.add("page", &field, value, None)?;
            }
        }
        if let Some(resource) = &page.resource {
            (resource.agent_source.populate)(&context, page, &mut source).await?;
        }
        if let Some(options) = &mut source.tasks
            && options.record.is_some()
        {
            options
                .offer(agent.task_actions.resolve(&context).await?)
                .await?;
        }
        if !task {
            let viewer = context
                .request()
                .extension::<EditViewer>()
                .map_or(&context, |viewer| viewer.0.as_ref());
            source.components(viewer, page).await?;
        }
        Ok(Some(source))
    }

    fn add(
        &mut self,
        kind: &'static str,
        field: &str,
        value: Value,
        component: Option<&str>,
    ) -> laravel::Result<&mut Choice> {
        let key = digest(serde_json::to_vec(&(&self.key, kind, component, field))?);
        self.choices.push(Choice {
            key,
            kind,
            field: field.to_owned(),
            label: field.headline(),
            component: component.map(str::to_owned),
            editable: false,
            changes: false,
            is_default: false,
            value,
            targets: Map::new(),
        });
        Ok(self.choices.last_mut().expect("inserted choice"))
    }

    pub(crate) fn attribute(
        &mut self,
        kind: &'static str,
        field: &str,
        value: Value,
        is_default: bool,
    ) -> laravel::Result<()> {
        self.add(kind, field, value, None)?.is_default = is_default;
        Ok(())
    }

    async fn components(&mut self, context: &Context, page: &Page) -> laravel::Result<()> {
        let Some(settings) = &page.agent_context else {
            return Ok(());
        };
        if settings.table.is_none() && settings.drafts.is_empty() {
            return Ok(());
        }
        let tree = page.tree(context).await?;
        let state = context.state();
        if let Some((key, is_default)) = &settings.table
            && let Some(index) = tree.index_of(key)
            && let Some(component) = &tree.entries[index].component
            && let Inner::Node(node) = &*component.0
            && let Some(controls) = &node.table_controls
            && tree.hidden_disabled(index, context, state).await? == (false, false)
        {
            let table = controls.resolve(&tree.at(context, index)).await?;
            let choice = self.add("table", key, Value::Null, Some(key))?;
            choice.is_default = *is_default;
            choice.targets = table_targets(key, &table);
        }
        for (key, fields) in &settings.drafts {
            let Some(index) = tree.index_of(key) else {
                continue;
            };
            let Some(form) = tree.entries[index].form() else {
                continue;
            };
            if tree.hidden_disabled(index, context, state).await? != (false, false) {
                continue;
            }
            let defaults = fields.defaults.resolve(context).await?;
            let optional = fields.optional.resolve(context).await?;
            let editable = fields.editable.resolve(context).await?;
            let bound = form.bound(&tree.at(context, index), key).await?;
            let Some(identity) = draft_identity(form, &bound).await? else {
                continue;
            };
            let state = form.initial_state(&bound, key).await?;
            let children = form.tree(&bound, key, &state).await?;
            let bound = bound.sharing(&state);
            for (index, field, path) in children.fields() {
                let is_default = defaults.iter().any(|name| name == path);
                let is_editable = editable.iter().any(|name| name == path);
                if (!is_default && !is_editable && !optional.iter().any(|name| name == path))
                    || field.item_schema().is_some()
                    || field.upload_policy().is_some()
                    || children.hidden_disabled(index, &bound, &state).await? != (false, false)
                {
                    continue;
                }
                let field_context = children.at(&bound, index);
                let Some(accepts_text) = field.agent_draft(&field_context).await? else {
                    continue;
                };
                let choice = self.add("draft", path, Value::Null, Some(key))?;
                choice.label = field
                    .base()
                    .label
                    .resolve_in(&field_context, &state)
                    .await?;
                choice.is_default = is_default;
                if !identity.is_null() {
                    choice.key = digest(serde_json::to_vec(&(&choice.key, &identity))?);
                }
                if accepts_text {
                    choice.editable = is_editable;
                    choice.targets.insert(
                        format!("draft:{key}:{path}"),
                        json!({
                            "kind":"draft", "choice":choice.key, "component":key,
                            "field":path, "label":choice.label,
                        }),
                    );
                }
            }
        }
        Ok(())
    }

    pub(super) fn names(&self, viewer: &str) -> Vec<&str> {
        self.participants
            .iter()
            .filter(|(key, _)| *key != viewer)
            .map(|(_, member)| member.name.as_str())
            .collect()
    }
}

async fn draft_identity(form: &Form, context: &Context) -> laravel::Result<Option<Value>> {
    let key = match &form.subject_key {
        Some(key) => {
            let key = key.resolve(context).await?;
            if key.trim().is_empty() {
                return Ok(None);
            }
            Some(key)
        }
        None => None,
    };
    if !context.has_subject() {
        return Ok(Some(json!(key)));
    }
    // A manual subject can be any Rust type. Only a known model or an explicit key
    // can establish that the same form still edits the same object.
    let target = form
        .persistence
        .as_ref()
        .map(|mapping| mapping.record_target)
        .or_else(|| {
            let model = context.subject_type()?;
            context
                .panel
                .resources
                .iter()
                .find(|resource| resource.model == model)
                .map(|resource| resource.record_target)
        });
    let record = match target {
        Some(target) => target(context, &form.key)?,
        None => None,
    };
    Ok((record.is_some() || key.is_some()).then(|| json!([record, key])))
}

fn table_targets(component: &str, table: &Value) -> Map<String, Value> {
    let mut targets = Map::new();
    let columns = table["columns"]
        .as_array()
        .into_iter()
        .flatten()
        .filter(|column| column["sortable"] == true);
    for sort in columns.chain(table["sorts"].as_array().into_iter().flatten()) {
        if let (Some(field), Some(label)) = (sort["name"].as_str(), sort["label"].as_str()) {
            targets.insert(
                format!("sort:{component}:{field}"),
                json!({"kind":"sort", "component":component, "field":field, "label":label}),
            );
        }
    }
    let forms = table["filterForms"]
        .as_object()
        .into_iter()
        .flatten()
        .map(|(key, fields)| (key.as_str(), fields));
    for (filter, fields) in std::iter::once(("", &table["filters"])).chain(forms) {
        for control in fields.as_array().into_iter().flatten() {
            let props = &control["props"];
            if control["hidden"] == true
                || control["lazyLoaded"] == true
                || props["disabled"] == true
                || props["readOnly"] == true
            {
                continue;
            }
            match control["type"].as_str() {
                Some("text-input")
                    if !matches!(
                        props["type"].as_str(),
                        Some("password" | "integer" | "numeric")
                    ) => {}
                Some("select")
                    if props["multiple"] != true
                        && props["searchesServer"] != true
                        && props["searchesPages"] != true => {}
                _ => continue,
            }
            let (Some(field), Some(label)) = (props["name"].as_str(), props["label"].as_str())
            else {
                continue;
            };
            let mut change =
                json!({"kind":"filter", "component":component, "field":field, "label":label});
            let key = if filter.is_empty() {
                format!("filter:{component}:{field}")
            } else {
                change["filter"] = json!(filter);
                format!("filter:{component}:{filter}:{field}")
            };
            targets.insert(key, change);
        }
    }
    targets
}
