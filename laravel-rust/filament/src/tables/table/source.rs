use std::collections::{BTreeMap, BTreeSet};
use std::sync::Arc;

use serde_json::{Value, json};

use super::{ColumnManager, ListTabs, Record, Records, Row, Selection, Table, invalid_selection};
use crate::Context;
use crate::actions::ActionHost;
use crate::resources::Resource;

impl Table {
    #[expect(
        clippy::too_many_lines,
        reason = "the table resolves tabs, columns and records against a single authorized selection"
    )]
    pub(crate) fn read_source(
        mut self,
        resource: &Resource<Record<String>, Context>,
        name: Option<&str>,
        tabs: Option<&ListTabs>,
    ) -> Self {
        assert!(
            self.records.is_none()
                && self.query.is_none()
                && self.standalone_defaults.is_none()
                && !self.has_editable_columns(),
            "a source resource supplies its own table records and list"
        );
        let identity = Arc::clone(&resource.identity);
        let name = name.map(str::to_owned);
        self.tabs = tabs.cloned();
        self.component.resource_reads = match tabs {
            None => Arc::new([(resource.slug.clone(), name.clone())]),
            Some(tabs) => tabs
                .items
                .iter()
                .map(|(_, tab)| (resource.slug.clone(), tab.list.clone()))
                .collect(),
        };
        let host = ActionHost::source(resource, false);
        self.query = Some(super::Query {
            action_host: Box::new(move |_| host.clone()),
            model: None,
            load: Box::new(move |table, context, _, arguments| {
                let resource = context.resource_by_identity::<Record<String>, Context>(&identity);
                let name = name.clone();
                Box::pin(async move {
                    let resource = resource?;
                    arguments.changes.reject_selection()?;
                    if table.reordering.column.is_some() || context.table_has_bulk_actions {
                        return Err(laravel::Error::msg(
                            "bulk actions and reordering require a model-backed resource table",
                        ));
                    }
                    if arguments.reorder.is_some() || arguments.reordering {
                        return Err(invalid_selection("reordering"));
                    }
                    let name = if let Some(tabs) = &table.tabs {
                        for (_, tab) in tabs.items.iter() {
                            if tab.condition.is_some() || tab.has_badge(context).await? {
                                return Err(laravel::Error::msg(
                                    "tab queries and badges require a model-backed resource table",
                                ));
                            }
                        }
                        let (key, tab) = arguments.active_tab(context, tabs)?;
                        arguments.tab = Some(Value::String(key.clone()));
                        tab.list.clone()
                    } else {
                        name
                    };
                    // A dialog link can name a record on any page of the filtered list.
                    let linked = arguments.linked_key().map(str::to_owned);
                    let mut query = arguments
                        .apply(resource.paginate(context))?
                        .page(if linked.is_some() { 1 } else { arguments.page });
                    if let Some(name) = name {
                        query = query.list(name);
                    }
                    if let Some(size) = arguments.per_page {
                        query = query.per_page(size);
                    }
                    if let Some(cursor) = arguments.cursor.as_ref().filter(|_| linked.is_none()) {
                        query = query.cursor(cursor);
                    }
                    table.check_groups_only_records(context).await?;
                    let mut selection = query.source_selection(None, Some(table)).await?;
                    selection.keys = linked.map(|key| vec![key]);
                    let manager =
                        ColumnManager::resolve(context, table, &selection.list, arguments).await?;
                    let mut inputs = BTreeMap::new();
                    let mut visible = BTreeSet::new();
                    for &index in &manager.visible {
                        let cell = &table.columns[index].cell;
                        if cell.bound() {
                            visible.insert(cell.name.name);
                        }
                        if let Some(requirements) = &cell.requirements {
                            let fields = requirements.resolve(context).await?;
                            for field in &fields {
                                field.resolve::<Record<String>>()?;
                                if !selection.fields.declared.contains(field.name) {
                                    return Err(laravel::Error::msg("unknown source column input"));
                                }
                            }
                            inputs.insert(cell.name.name, fields);
                        }
                    }
                    selection.list.fields = Some(visible);
                    selection
                        .fields
                        .offered
                        .retain(|field| !selection.list.denied_columns.contains(field.field.name));
                    // Only actions need the full subject. Cells and browser props use projected rows.
                    let mut subjects = (!table.record_actions.is_empty()
                        || table.has_cell_actions())
                    .then(Vec::new);
                    let records = if arguments.controls_only {
                        Vec::new().into()
                    } else {
                        let page = selection
                            .load(
                                &resource,
                                context,
                                json!(["table", resource.slug, arguments.tab]),
                                false,
                                subjects.as_mut(),
                            )
                            .await?;
                        Records {
                            rows: page.records,
                            pagination: Some(page.pagination),
                            returned_page: None,
                        }
                    };
                    Ok(Selection {
                        inputs,
                        models: subjects.map(|rows| {
                            rows.into_iter()
                                .map(|record| {
                                    let mut row = Row::custom(record);
                                    row.subject = row.subject.for_resource(&resource.identity);
                                    Some(row)
                                })
                                .collect()
                        }),
                        ..Selection::new(records, selection.list, manager)
                    })
                })
            }),
        });
        self
    }
}
