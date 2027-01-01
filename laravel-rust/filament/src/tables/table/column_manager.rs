use std::collections::BTreeMap;

use laravel::routing::CurrentRoute;
use serde_json::{Value, json};

use super::{Arguments, Table};
use crate::Context;
use crate::resources::{ResolvedList, invalid_selection};
use crate::support::state::sha256_hex;

#[derive(Default)]
pub(super) struct ColumnManager {
    pub visible: Vec<usize>,
    pub has_visible_editable_columns: bool,
    pub columns: Vec<Value>,
    pub hidden_sort: Option<Value>,
    pub props: Option<Value>,
    /// The headings of the groups that the shown columns and listed items reference.
    pub column_groups: Vec<Value>,
    session_key: Option<String>,
    preferences: Option<Value>,
}

impl ColumnManager {
    pub async fn resolve<A>(
        context: &Context,
        table: &Table<A>,
        list: &ResolvedList<A>,
        arguments: &Arguments,
    ) -> laravel::Result<Self> {
        let mut manager = Self::default();
        if !arguments.rendering {
            return Ok(manager);
        }
        let mut cells = available_cells(context, table, list).await?;
        let plain = !table.has_columns_layout();
        let reorderable = plain && table.reorderable_columns.resolve(context).await?;
        let enabled = plain
            && match &table.column_manager {
                Some(condition) => condition.resolve(context).await?,
                None => reorderable || cells.iter().any(|(_, toggleable)| *toggleable),
            };
        let stored;
        let state = if !enabled {
            None
        } else if table.persist_columns_in_session.resolve(context).await?
            && let Ok(session) = context.request().session()
        {
            let key = table.session_key(context, "columns").await?;
            stored = session.get::<Value>(&key);
            manager.session_key = Some(key);
            arguments.column_manager.as_ref().or(stored.as_ref())
        } else {
            arguments
                .column_manager
                .as_ref()
                .or(arguments.column_state.as_ref())
        };
        let persists = manager.session_key.is_some();
        let choices = Choices::parse(state)?;
        let reordered = reorderable && choices.reordered;
        if reordered {
            cells.sort_by_key(|(index, _)| {
                choices
                    .columns
                    .get(table.columns[*index].cell.name.name)
                    .map_or(usize::MAX, |item| item.0)
            });
            cells = keep_groups_together(table, &cells);
        }

        let applying = persists
            && arguments
                .column_manager
                .as_ref()
                .is_some_and(|state| !state.is_null());
        let mut preferences = Vec::new();
        let mut items = Vec::new();
        for (index, toggleable) in cells {
            let cell = &table.columns[index].cell;
            let name = cell.name.name;
            let label = cell.label(context).await?;
            let visible = if !toggleable {
                true
            } else if let Some((_, Some(visible))) = choices.columns.get(name) {
                *visible
            } else {
                !cell.toggled_hidden_by_default.resolve(context).await?
            };
            let sortable = list.sortable.contains(name);
            // An applied sort can outlive its visible column. Controls have no current sort.
            if visible || arguments.controls_only {
                let mut column = json!({"name": name, "label": label, "sortable": sortable});
                if list.search.individual.contains_key(name) {
                    column["individuallySearchable"] = true.into();
                }
                if plain {
                    cell.render_header(context, &mut column).await?;
                }
                manager.columns.push(column);
                manager.visible.push(index);
                manager.has_visible_editable_columns |= cell.is_editable();
            } else if sortable && arguments.sort.as_deref() == Some(name) {
                manager.hidden_sort = Some(json!({"name": name, "label": label}));
            }
            if enabled && !label.trim().is_empty() {
                let item = json!({"name": name, "label": label, "toggleable": toggleable, "visible": visible});
                items.push((index, item));
                if applying {
                    preferences
                        .push(json!({"name": name, "visible": toggleable.then_some(visible)}));
                }
            } else if enabled && reorderable {
                return Err(laravel::Error::msg(format!(
                    "reorderable column [{name}] needs a label"
                )));
            }
        }
        manager.number_groups(context, table, &mut items).await?;
        if !items.is_empty() {
            if applying {
                manager.preferences = Some(json!({"columns": preferences, "reordered": reordered}));
            }
            manager.props = Some(json!({
                "columns": items.into_iter().map(|(_, item)| item).collect::<Vec<_>>(),
                "reorderable": reorderable, "reordered": reordered,
                "deferred": table.defer_column_manager.resolve(context).await?, "persists": persists,
            }));
        }
        Ok(manager)
    }

    /// Numbers the groups of the listed `items` and shown columns in the order they appear,
    /// listed items first, and renders only those groups' headings.
    async fn number_groups<A>(
        &mut self,
        context: &Context,
        table: &Table<A>,
        items: &mut [(usize, Value)],
    ) -> laravel::Result<()> {
        let mut groups = Vec::new();
        let listed = items.iter_mut().map(|(index, item)| (*index, item));
        let shown = self.visible.iter().copied().zip(&mut self.columns);
        for (index, value) in listed.chain(shown) {
            if let Some(group) = table.column_group(index) {
                let number = groups
                    .iter()
                    .position(|&seen| seen == group)
                    .unwrap_or_else(|| {
                        groups.push(group);
                        groups.len() - 1
                    });
                value["group"] = number.into();
            }
        }
        for group in groups {
            let heading = table.column_groups[group].0.render(context).await?;
            self.column_groups.push(heading);
        }
        Ok(())
    }

    pub fn persist(&self, context: &Context) -> laravel::Result<()> {
        if let Some(key) = &self.session_key {
            let session = context.request().session()?;
            if let Some(preferences) = &self.preferences {
                session.put(key, preferences);
            } else {
                session.forget(key);
            }
        }
        Ok(())
    }
}

/// Moves each group's columns to where its first column is, keeping their order.
fn keep_groups_together<A>(table: &Table<A>, cells: &[(usize, bool)]) -> Vec<(usize, bool)> {
    let mut result: Vec<(usize, bool)> = Vec::with_capacity(cells.len());
    for &(index, toggleable) in cells {
        match table.column_group(index) {
            None => result.push((index, toggleable)),
            Some(group) if !result.iter().any(|(placed, _)| *placed == index) => result.extend(
                cells
                    .iter()
                    .filter(|(member, _)| table.column_group(*member) == Some(group)),
            ),
            Some(_) => {}
        }
    }
    result
}

async fn available_cells<A>(
    context: &Context,
    table: &Table<A>,
    list: &ResolvedList<A>,
) -> laravel::Result<Vec<(usize, bool)>> {
    let mut cells = Vec::new();
    let plain = !table.has_columns_layout();
    for (index, column) in table.columns.iter().enumerate() {
        let cell = &column.cell;
        if list.denied_columns.contains(cell.name.name)
            || (list.hidden_columns.contains(cell.name.name)
                && !list.row_only_columns.contains(cell.name.name))
            || (cell.bound()
                && list
                    .fields
                    .as_ref()
                    .is_some_and(|fields| !fields.contains(cell.name.name)))
        {
            continue;
        }
        cells.push((index, plain && cell.toggleable.resolve(context).await?));
    }
    Ok(cells)
}

#[derive(Default)]
struct Choices<'a> {
    reordered: bool,
    columns: BTreeMap<&'a str, (usize, Option<bool>)>,
}

impl<'a> Choices<'a> {
    fn parse(state: Option<&'a Value>) -> laravel::Result<Self> {
        let Some(state) = state.filter(|state| !state.is_null()) else {
            return Ok(Self::default());
        };
        let invalid = || invalid_selection("columnManager");
        let reordered = state["reordered"].as_bool().ok_or_else(invalid)?;
        let items = state["columns"].as_array().ok_or_else(invalid)?;
        let mut columns = BTreeMap::new();
        for (index, item) in items.iter().enumerate() {
            let name = item["name"].as_str().ok_or_else(invalid)?;
            let visible = match item.get("visible") {
                Some(Value::Bool(visible)) => Some(*visible),
                Some(Value::Null) | None => None,
                _ => return Err(invalid()),
            };
            columns.entry(name).or_insert((index, visible)).1 = visible;
        }
        Ok(Self { reordered, columns })
    }
}

impl<A> Table<A> {
    pub(super) async fn session_key(
        &self,
        context: &Context,
        setting: &str,
    ) -> laravel::Result<String> {
        let mut scope = serde_json::to_vec(&(
            context.panel_id(),
            context.viewer_key().await?,
            context.request().current_route().map(CurrentRoute::uri),
            context.surface_path.as_ref(),
            context.table_definition_key.as_deref(),
        ))?;
        if let Some(owner) = &self.owner_key {
            scope.extend_from_slice(owner.as_bytes());
        }
        Ok(format!("filament.tables.{}.{setting}", sha256_hex(scope)))
    }
}
