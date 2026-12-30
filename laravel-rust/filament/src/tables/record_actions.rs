use std::fmt::Write;
use std::sync::Arc;

use laravel::OrAbort;
use serde::Serialize;
use serde_json::{Value, json};

use super::Table;
use crate::actions::{Action, ActionGroupItem};
use crate::panel::MethodRequest;
use crate::props::Prop;
use crate::schemas::{Inner, Link, TextContent, TextSetting};
use crate::tree::{self, Children, Mode};
use crate::{Alignment, Context, Schema, Size, Subject};

/// The position of the actions in each table row.
#[derive(Clone, Copy, Debug, Default, Eq, PartialEq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum RecordActionsPosition {
    /// Before every cell.
    BeforeCells,
    /// Immediately before the data columns.
    BeforeColumns,
    /// Immediately after the data columns.
    #[default]
    AfterColumns,
    /// After every cell.
    AfterCells,
    /// After the record's content.
    AfterContent,
}

impl From<RecordActionsPosition> for Prop<RecordActionsPosition> {
    fn from(position: RecordActionsPosition) -> Self {
        Self::fixed(position)
    }
}

#[derive(Default)]
pub(super) struct RecordActions {
    pub(super) schema: Schema,
    modify: Option<Box<dyn Fn(Action) -> Action + Send + Sync>>,
    position: Option<Prop<RecordActionsPosition>>,
    alignment: Option<Prop<Alignment>>,
    label: Option<TextSetting>,
    /// The row click action, or `None` to use the default.
    pub(super) target: Option<Prop<Option<String>>>,
    /// Whether a row without a record URL or action opens its `view`, then its `edit` action.
    defaults_to_record_dialogs: bool,
    /// Whether `without_record_action()` turned off the default row action.
    without_default: bool,
}

impl RecordActions {
    pub(super) fn is_empty(&self) -> bool {
        self.schema.components.is_empty()
    }

    pub(super) async fn props(&self, context: &Context, result: &mut Value) -> laravel::Result<()> {
        if self.is_empty() {
            return Ok(());
        }
        let position = match &self.position {
            Some(position) => position.resolve(context).await?,
            None => RecordActionsPosition::default(),
        };
        result["recordActionsPosition"] = json!(position);
        if let Some(alignment) = &self.alignment {
            result["recordActionsAlignment"] = json!(alignment.resolve(context).await?);
        }
        if let Some(label) = &self.label {
            result["recordActionsColumnLabel"] = match label {
                TextSetting::Plain(text) => Value::String(text.resolve(context).await?),
                TextSetting::Html(html) => json!(html.resolve(context).await?),
            };
        }
        Ok(())
    }

    pub(super) async fn render(
        &self,
        context: &Context,
        key: &str,
        subject: Subject,
        resolve_target: bool,
        row: &mut Value,
    ) -> laravel::Result<()> {
        let table = context.component_key.as_deref().expect("table key");
        let root = format!("{table}.{}", branch(key));
        let context = subject.context(context, &root).await?;
        let state = context.state();
        let tree = tree::resolve(
            Children::record_actions(&self.schema, &context.entry_scope),
            &[root],
            context.container_levels(),
            Mode::Live {
                context: &context,
                state,
                discover_hidden_schemas: false,
                schemas_hidden: false,
            },
        )
        .await?;
        row["recordActions"] = json!(tree.render_all(&tree.roots, &context, state).await?);
        let names = match &self.target {
            Some(target) if resolve_target => target.resolve(&context).await?.into_iter().collect(),
            None if resolve_target && self.defaults_to_record_dialogs && !self.without_default => {
                vec!["view".to_owned(), "edit".to_owned()]
            }
            _ => Vec::new(),
        };
        for name in names.iter().filter(|name| !name.trim().is_empty()) {
            let Some((index, node)) = tree.entries.iter().enumerate().find_map(|(index, entry)| {
                match entry.component.as_ref().map(|component| &*component.0) {
                    Some(Inner::Node(node))
                        if node.is_action
                            && node.kind == "button"
                            && node.key.as_ref() == Some(name) =>
                    {
                        Some((index, node))
                    }
                    _ => None,
                }
            }) else {
                continue;
            };
            // A default never replaces a link the user can already see in the row.
            if self.target.is_none()
                && node
                    .action
                    .as_ref()
                    .is_some_and(|action| action.is_url_action)
            {
                continue;
            }
            // A browser expression may enable or reveal the target without reloading the row.
            let mut flags = tree.inherited(index, &context, state).await?;
            flags.include(tree.own(index, &context, state).await?);
            if !flags.renders_hidden && !flags.locked {
                row["recordAction"] = json!(tree.entries[index].key);
                break;
            }
        }
        Ok(())
    }
}

impl<A> Table<A> {
    /// Whether the record action with this key, at the top level or in a group with a fixed
    /// schema, opens its dialog from a URL.
    #[cfg(feature = "database")]
    pub(crate) fn has_record_dialog(&self, name: &str) -> bool {
        let mut components: Vec<_> = self.record_actions.schema.components.iter().collect();
        while let Some(component) = components.pop() {
            let Inner::Node(node) = &*component.0 else {
                continue;
            };
            if node.is_action_group() {
                if let Some(schema) = node.schema.value() {
                    components.extend(schema.components.iter());
                }
            } else if node.is_action && node.key.as_deref() == Some(name) {
                return node
                    .action
                    .as_ref()
                    .is_some_and(|action| action.opens_from_url);
            }
        }
        false
    }

    /// Replaces the actions and groups displayed for every record.
    #[must_use]
    pub fn record_actions(
        mut self,
        actions: impl IntoIterator<Item = impl Into<ActionGroupItem>>,
    ) -> Self {
        self.record_actions.schema = Schema::default();
        self.push_record_actions(actions)
    }

    /// Removes all record actions without changing their column or click settings.
    #[must_use]
    pub fn without_record_actions(mut self) -> Self {
        self.record_actions.schema = Schema::default();
        self
    }

    /// Appends actions and groups after the existing ones.
    #[must_use]
    pub fn push_record_actions(
        mut self,
        actions: impl IntoIterator<Item = impl Into<ActionGroupItem>>,
    ) -> Self {
        let settings = &mut self.record_actions;
        let components = Arc::make_mut(&mut settings.schema.components);
        for item in actions {
            components.push(item.into().into_component_with(|action| {
                let action = action.default_trigger(Link::new().size(Size::Small));
                match &settings.modify {
                    Some(modify) => modify(action),
                    None => action,
                }
            }));
        }
        self
    }

    /// Customizes each ungrouped action as it is added to the table.
    #[must_use]
    pub fn modify_ungrouped_record_actions_using(
        mut self,
        modify: impl Fn(Action) -> Action + Send + Sync + 'static,
    ) -> Self {
        self.record_actions.modify = Some(Box::new(modify));
        self
    }

    /// Stops customizing subsequently added actions.
    #[must_use]
    pub fn without_modify_ungrouped_record_actions_using(mut self) -> Self {
        self.record_actions.modify = None;
        self
    }

    /// Positions the actions in each row.
    #[must_use]
    pub fn record_actions_position(
        mut self,
        position: impl Into<Prop<RecordActionsPosition>>,
    ) -> Self {
        self.record_actions.position = Some(position.into());
        self
    }

    /// Restores the default position after the data columns.
    #[must_use]
    pub fn without_record_actions_position(mut self) -> Self {
        self.record_actions.position = None;
        self
    }

    /// Aligns the actions within their column.
    #[must_use]
    pub fn record_actions_alignment(mut self, alignment: impl Into<Prop<Alignment>>) -> Self {
        self.record_actions.alignment = Some(alignment.into());
        self
    }

    /// Restores the default alignment.
    #[must_use]
    pub fn without_record_actions_alignment(mut self) -> Self {
        self.record_actions.alignment = None;
        self
    }

    /// Labels the actions column with plain text or HTML.
    #[must_use]
    pub fn record_actions_column_label<Kind>(
        mut self,
        label: impl Into<TextContent<Kind>>,
    ) -> Self {
        self.record_actions.label = Some(label.into().0);
        self
    }

    /// Removes the actions column's label.
    #[must_use]
    pub fn without_record_actions_column_label(mut self) -> Self {
        self.record_actions.label = None;
        self
    }

    /// Names the action to open when a row without a configured record URL is clicked.
    #[must_use]
    pub fn record_action(mut self, action: impl Into<Prop<Option<String>>>) -> Self {
        self.record_actions.target = Some(action.into());
        self
    }

    /// Removes the row click action, including a resource list's default, without removing its
    /// trigger.
    #[must_use]
    pub fn without_record_action(mut self) -> Self {
        self.record_actions.target = None;
        self.record_actions.without_default = true;
        self
    }

    /// Opens a row's `view`, then its `edit` action when the row has no record URL or
    /// explicit record action.
    #[cfg(feature = "database")]
    pub(crate) fn default_to_record_dialogs(mut self) -> Self {
        self.record_actions.defaults_to_record_dialogs = true;
        self
    }
}

#[derive(Debug)]
pub(crate) struct RecordActionSchema {
    pub(crate) schema: Schema,
    pub(crate) subject: Prop<Option<Subject>>,
}

#[derive(Debug)]
pub(crate) struct RecordActionRequest {
    pub(crate) table: String,
    pub(crate) branch: String,
    #[cfg(feature = "database")]
    pub(crate) key: String,
    #[cfg(feature = "database")]
    pub(crate) result_for: Option<String>,
    pub(super) selection: Value,
}

impl MethodRequest {
    pub(crate) fn take_record_action(
        &mut self,
    ) -> laravel::Result<Option<Arc<RecordActionRequest>>> {
        let Some(selection) = self.table.take_if(|table| table.contains_key("key")) else {
            return Ok(None);
        };
        if selection.contains_key("selection") {
            return Err(laravel::abort(404));
        }
        let selection = Value::Object(selection);
        let table = selection["component"].as_str().or_abort(404)?.to_owned();
        let key = selection["key"].as_str().or_abort(404)?.to_owned();
        let branch = branch(&key);
        if !self.component.starts_with(&format!("{table}.{branch}.")) {
            return Err(laravel::abort(404));
        }
        Ok(Some(Arc::new(RecordActionRequest {
            table,
            branch,
            #[cfg(feature = "database")]
            key,
            #[cfg(feature = "database")]
            result_for: (self.method == "actionResult").then(|| self.component.clone()),
            selection,
        })))
    }
}

fn branch(key: &str) -> String {
    let mut branch = "recordActions-".to_owned();
    for byte in key.bytes() {
        write!(branch, "{byte:02x}").expect("writing to a string");
    }
    branch
}
