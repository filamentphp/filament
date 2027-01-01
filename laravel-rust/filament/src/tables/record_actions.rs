use std::fmt::Write;
use std::sync::Arc;

use laravel::OrAbort;
use serde::Serialize;
use serde_json::{Value, json};

use super::Table;
use crate::actions::{Action, ActionGroupItem};
use crate::panel::MethodRequest;
use crate::props::Prop;
use crate::schemas::{Component, Inner, Link, Node, TextContent, TextSetting};
use crate::tree::{self, Children, Mode, Tree};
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
        let (context, tree) = row_tree(context, key, subject, &self.schema).await?;
        let state = context.state();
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

/// Renders the actions that a row's cells run in the row's action tree, where they dispatch
/// with its record actions, by column name.
pub(super) async fn render_cell_actions(
    context: &Context,
    key: &str,
    subject: Subject,
    actions: Vec<(String, Component)>,
) -> laravel::Result<Vec<(String, Node)>> {
    let table = context.component_key.as_deref().expect("table key");
    let root = format!("{table}.{}", branch(key));
    let (names, components): (Vec<_>, Vec<_>) = actions.into_iter().unzip();
    let keys: Vec<_> = components
        .iter()
        .map(|component| match &*component.0 {
            Inner::Node(node) => format!("{root}.{}", node.key.as_deref().unwrap_or_default()),
            _ => String::new(),
        })
        .collect();
    let mut schema = Schema::default();
    schema.components = Arc::new(components);
    let (context, tree) = row_tree(context, key, subject, &schema).await?;
    let mut nodes = tree
        .render_all(&tree.roots, &context, context.state())
        .await?;
    // The tree leaves out actions that can't run here, such as writing actions in read-only
    // relationships, so match each node to its column by key.
    Ok(names
        .into_iter()
        .zip(keys)
        .filter_map(|(name, key)| {
            let position = nodes
                .iter()
                .position(|node| node.key.as_deref() == Some(&key))?;
            Some((name, nodes.swap_remove(position)))
        })
        .collect())
}

async fn row_tree(
    context: &Context,
    key: &str,
    subject: Subject,
    schema: &Schema,
) -> laravel::Result<(Context, Tree)> {
    let table = context.component_key.as_deref().expect("table key");
    let root = format!("{table}.{}", branch(key));
    let context = subject.context(context, &root).await?;
    let tree = tree::resolve(
        Children::record_actions(schema, &context.entry_scope),
        &[root],
        context.container_levels(),
        Mode::Live {
            context: &context,
            state: context.state(),
            discover_hidden_schemas: false,
            schemas_hidden: false,
        },
    )
    .await?;
    Ok((context, tree))
}

/// The record actions, then the cell actions, which share each row's action keys.
#[derive(Debug)]
pub(crate) struct RecordActionSchema {
    pub(crate) schema: Schema,
    /// The number of record actions at the start of the schema.
    pub(crate) record_actions: usize,
    /// The column of each cell action after the record actions.
    pub(crate) cell_columns: Vec<usize>,
    pub(crate) row: Prop<ActionRow>,
}

impl RecordActionSchema {
    /// The record actions with the cell actions that `row` dispatches.
    pub(crate) fn for_row(&self, row: &ActionRow) -> Schema {
        let mut schema = self.schema.clone();
        if !self.cell_columns.is_empty() {
            let (record_actions, cell_actions) =
                self.schema.components.split_at(self.record_actions);
            let mut components = record_actions.to_vec();
            components.extend(
                self.cell_columns
                    .iter()
                    .zip(cell_actions)
                    .filter(|(column, _)| row.cell_columns.contains(column))
                    .map(|(_, action)| action.clone()),
            );
            schema.components = Arc::new(components);
        }
        schema
    }
}

/// The subject of an action's row, or `None` when the row is gone, and the columns whose cell
/// actions it dispatches.
#[derive(Clone, Debug)]
pub(crate) struct ActionRow {
    pub(crate) subject: Option<Subject>,
    pub(crate) cell_columns: Vec<usize>,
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
