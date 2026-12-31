use std::any::Any;
use std::collections::BTreeSet;

use laravel::db::Builder;
use laravel::model::Model;
use serde::Serialize;
use serde_json::{Map, Value, json};

use super::{
    Arguments, Controls, Display, ListOptions, Load, Pagination, PaginationMode, RecordActions,
    Records, SelectedRecords, Selection, Table, invalid_selection_input, selection_error,
};
use crate::Context;
use crate::forms::{BoxFuture, CallbackFuture};
use crate::persistence::model::uses_model_connection;
use crate::resources::{Resource, Selectable, Targets, invalid_selection, matches_keys};

type Labels = Box<dyn Fn(Vec<String>) -> CallbackFuture<Map<String, Value>> + Send + Sync>;

pub(crate) struct Picker {
    pub(crate) maximum: Option<usize>,
    pub(crate) initial: Vec<String>,
    pub(crate) source: Option<PickerSource>,
    pub(crate) labels: Labels,
}

impl Picker {
    // The provider's page boundaries and cursors include denied records. Scan its original
    // pages until the eligible window is full, then protect the new position as usual.
    #[expect(
        clippy::too_many_lines,
        reason = "the scan filters each provider page and paginates the eligible records"
    )]
    pub(super) async fn provider_page(
        &self,
        context: &Context,
        load: &Load,
        mut options: ListOptions,
        selectable: Option<&Selectable>,
        denied_columns: &BTreeSet<&str>,
        mut wanted: Option<BTreeSet<String>>,
    ) -> laravel::Result<Records> {
        let size = options.per_page;
        let pagination_mode = options.pagination_mode;
        let offset = match options.cursor.take() {
            Some(value) => value
                .parse::<u64>()
                .map_err(|_| invalid_selection("cursor"))?,
            None => options.page.saturating_sub(1).saturating_mul(size),
        };
        options.page = 1;
        let mut cursors = BTreeSet::new();
        let mut total = 0u64;
        let mut rows = Vec::new();
        'pages: loop {
            let records = load(context.clone(), options.clone()).await?;
            if records
                .returned_page
                .is_some_and(|page| page != (options.page, size))
            {
                return Err(invalid_selection("page"));
            }
            let more = match (&records.pagination, pagination_mode, options.is_paginated) {
                (None, _, false) => false,
                (Some(Pagination::Counted(count)), PaginationMode::Default, true) => {
                    options.page.saturating_mul(size) < *count
                }
                (Some(Pagination::Simple(more)), PaginationMode::Simple, true) => *more,
                (Some(Pagination::Cursor { next, .. }), PaginationMode::Cursor, true) => {
                    if let Some(next) = next
                        && !cursors.insert(next.clone())
                    {
                        return Err(invalid_selection("cursor"));
                    }
                    options.cursor.clone_from(next);
                    next.is_some()
                }
                _ => {
                    return Err(laravel::Error::msg(
                        "return records matching the pagination mode",
                    ));
                }
            };
            let keys = records
                .rows
                .iter()
                .map(|record| record.key.clone())
                .collect();
            let labels = (self.labels)(keys).await?;
            for mut record in records.rows {
                if wanted
                    .as_ref()
                    .is_some_and(|keys| !keys.contains(&record.key))
                {
                    continue;
                }
                if !labels.contains_key(&record.key) {
                    continue;
                }
                if let Some(check) = selectable {
                    for name in denied_columns {
                        record.attributes.remove(*name);
                    }
                    if !check(context.clone(), record.clone()).await? {
                        continue;
                    }
                }
                if let Some(keys) = &mut wanted {
                    keys.remove(&record.key);
                    rows.push(record);
                    if keys.is_empty() {
                        break 'pages;
                    }
                    continue;
                }
                total += 1;
                if !options.is_paginated || (total > offset && (rows.len() as u64) < size) {
                    rows.push(record);
                } else if pagination_mode != PaginationMode::Default && total > offset {
                    break 'pages;
                }
            }
            if !more {
                break;
            }
            if pagination_mode != PaginationMode::Cursor {
                options.page += 1;
            }
        }
        let more = total > offset.saturating_add(size);
        let pagination = options.is_paginated.then(|| match pagination_mode {
            PaginationMode::Default => Pagination::Counted(total),
            PaginationMode::Simple => Pagination::Simple(more),
            PaginationMode::Cursor => Pagination::Cursor {
                previous: offset.checked_sub(size).map(|value| value.to_string()),
                next: more.then(|| (offset + size).to_string()),
            },
        });
        Ok(Records {
            rows,
            pagination,
            returned_page: None,
        })
    }
}

/// The relationship supplies the model for a table without a query, or restricts a table's own query.
pub(crate) struct PickerSource {
    query: Box<dyn Any + Send + Sync>,
    read: for<'a> fn(&'a Table, &'a Context, Arguments) -> BoxFuture<'a, Value>,
}

impl PickerSource {
    pub(crate) fn new<M: Model + Serialize>(query: Builder<M>) -> Self {
        Self {
            query: Box::new(query),
            read: |table, context, mut arguments| {
                Box::pin(async move {
                    let mode = table.layers(None).pagination_mode(context);
                    let selection = table
                        .load(
                            context,
                            context.new_query::<M>()?,
                            &mut arguments,
                            context,
                            None,
                            mode,
                        )
                        .await?;
                    Box::pin(table.picker_result(context, context, arguments, selection)).await
                })
            },
        }
    }

    pub(super) fn restrict<M: Model>(
        &self,
        source: Builder<M>,
        mode: PaginationMode,
    ) -> laravel::Result<Builder<M>> {
        let choices = self.query.downcast_ref::<Builder<M>>().ok_or_else(|| {
            laravel::Error::msg("the table and relationship must use the same model")
        })?;
        Ok(source.filter(matches_keys(choices.clone(), mode, None)?))
    }
}

impl<A> Table<A> {
    pub(crate) fn selectable_check(&self) -> Option<&Selectable> {
        self.selection.check.as_ref()
    }
}

impl<A: Sync + 'static> Table<A> {
    pub(crate) fn for_picker(mut self) -> Self {
        self.tabs = None;
        self.record_actions = RecordActions::default();
        for column in &mut self.columns {
            // A picker row selects its record, so its cells have no click targets.
            column.cell.click = None;
            if let Some(edit) = &mut column.cell.editable {
                edit.disabled = true.into();
            }
        }
        self.without_record_url()
            .without_reordering()
            .without_header_actions()
            .without_toolbar_actions()
            .persist_columns_in_session(false)
            .select_current_page_only(false)
            .deselect_all_records_when_filtered(false)
    }

    pub(crate) async fn read_picker(
        &self,
        mut context: Context,
        input: Map<String, Value>,
        picker: Picker,
    ) -> laravel::Result<Value>
    where
        A: Send,
    {
        let confirm = input.get("confirm") == Some(&Value::Bool(true));
        let mut arguments: Arguments = serde_json::from_value(Value::Object(input))
            .map_err(|_| invalid_selection_input("arguments"))?;
        arguments.direction().map_err(selection_error)?;
        arguments.rendering = true;
        arguments.controls_only = confirm;
        arguments.reordering = false;
        arguments.key = None;
        let implicit = picker.source.as_ref().map(|source| source.read);
        arguments.picker = Some(picker);
        context.columns_layout = Some(self.has_columns_layout());
        if self.query.is_none() && self.records.is_none() {
            let read = implicit.ok_or_else(|| {
                laravel::Error::msg("a picker table needs a relationship, a query or records")
            })?;
            let table = (self as &dyn Any)
                .downcast_ref::<Table>()
                .ok_or_else(|| laravel::Error::msg("a resource table requires its query"))?;
            return read(table, &context, arguments)
                .await
                .map_err(selection_error);
        }
        let access = self.caller(&context).await?;
        let selection = self
            .select(&context, &access, &mut arguments)
            .await
            .map_err(selection_error)?;
        Box::pin(self.picker_result(&context, &access, arguments, selection))
            .await
            .map_err(selection_error)
    }

    pub(super) async fn model_picker_controls<M: Model + Serialize>(
        &self,
        context: &Context,
        arguments: &Arguments,
        picker: Picker,
        resource: Option<&Resource<M, A>>,
        access: &A,
        records: &mut SelectedRecords<M, A>,
    ) -> laravel::Result<Controls> {
        if picker.source.is_some() && !records.models.iter().all(uses_model_connection) {
            return Err(laravel::Error::msg(
                "the table and relationship must use the same connection",
            ));
        }
        // Preserve table and relationship restrictions, not the displayed search or filters.
        let query = &mut records.query;
        query.without_filters()?;
        let controls = self
            .picker_controls(
                context,
                arguments,
                &picker,
                Some(M::META.name),
                &query.list,
                &mut records.page.records,
                async |keys| {
                    let keys = keys
                        .into_iter()
                        .filter_map(|key| {
                            serde_json::from_value(Value::String(key.clone()))
                                .or_else(|_| serde_json::from_str(&key))
                                .ok()
                        })
                        .collect();
                    query
                        .collect_targets(
                            resource,
                            access,
                            &keys,
                            false,
                            self.selection.check.as_ref().map(|check| (context, check)),
                            None,
                        )
                        .await
                },
            )
            .await?;
        // A policy changed between pagination and the selection check. Never pair a
        // retained row with a different model or return a stale total.
        if records.models.len() != records.page.records.len() {
            return Err(invalid_selection("selection"));
        }
        Ok(controls)
    }

    async fn picker_result(
        &self,
        context: &Context,
        access: &A,
        mut arguments: Arguments,
        mut selection: Selection<A>,
    ) -> laravel::Result<Value>
    where
        A: Send,
    {
        arguments.selected(&selection)?;
        if let Some(picker) = arguments.picker.take() {
            // A provider has no key lookup. For prefilled and confirmed selections, scan
            // its unfiltered pages again, including the table's current selectable policy.
            let verify = arguments.controls_only || !picker.initial.is_empty();
            selection.controls = Some(
                self.picker_controls(
                    context,
                    &arguments,
                    &picker,
                    None,
                    &selection.list,
                    &mut selection.records.rows,
                    async |mut keys| {
                        if verify && !keys.is_empty() {
                            let mut unfiltered = Arguments {
                                filters: Some(Map::new()),
                                per_page: arguments.per_page,
                                ..Arguments::default()
                            };
                            let (_, options, _) = self
                                .standalone_options(context, access, &mut unfiltered)
                                .await?;
                            let records = picker
                                .provider_page(
                                    context,
                                    self.records.as_ref().expect("custom provider"),
                                    options,
                                    self.selectable_check(),
                                    &selection.list.denied_columns,
                                    Some(keys.into_iter().collect()),
                                )
                                .await?;
                            keys = records.rows.into_iter().map(|record| record.key).collect();
                        }
                        Ok(Targets {
                            connection: None,
                            keys: keys
                                .into_iter()
                                .map(|key| (key.clone(), (key, None)))
                                .collect(),
                        })
                    },
                )
                .await?,
            );
        }
        if arguments.controls_only {
            let controls = selection.controls.expect("picker controls");
            return Ok(json!({"selectedOptions":controls.options}));
        }
        Display::new(self, false)
            .render(context, access, arguments, selection)
            .await
    }
}
