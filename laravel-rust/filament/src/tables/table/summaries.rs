use std::collections::BTreeMap;

#[cfg(feature = "database")]
use laravel::model::Model;
use serde_json::{Map, Value};

use super::{ListOptions, Record, Table};
use crate::props::Prop;
#[cfg(feature = "database")]
use crate::resources::{GroupValues, GroupWindow, ListSummaries, RecordPage};
use crate::resources::{Pagination, Rule};
use crate::tables::Group;
use crate::tables::summarizers::{Settings, SummaryScope};
use crate::{Context, localization};

/// A displayed summary's column and summarizer.
pub(super) type Column<'a, A> = (&'static str, &'a Settings<A>);

/// One group's summary row before its heading is resolved.
struct GroupRow {
    key: Option<String>,
    title: String,
    values: Vec<Value>,
}

impl<A> Table<A> {
    /// Chooses whether the table summarizes the current page. A standalone table's choice
    /// overrides its list. On a resource table, it applies when the list doesn't choose.
    #[must_use]
    pub fn summaries_page_condition(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        self.defaults = self.defaults.summaries_page_condition(condition);
        self
    }

    /// Chooses whether the table summarizes all matching records. A standalone table's choice
    /// overrides its list. On a resource table, it applies when the list doesn't choose.
    #[must_use]
    pub fn summaries_all_table_condition(mut self, condition: impl Into<Rule<A, bool>>) -> Self {
        self.defaults = self.defaults.summaries_all_table_condition(condition);
        self
    }

    /// Hides the records of a grouped table and shows one summary row per group. Pagination
    /// then counts groups.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn groups_only(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        assert!(
            !condition.is_expression(),
            "groups_only() does not support form expressions"
        );
        self.groups_only = condition;
        self
    }

    #[cfg(feature = "database")]
    pub(super) async fn is_groups_only(&self, context: &Context) -> laravel::Result<bool> {
        self.groups_only.resolve(context).await
    }

    /// Rejects groups-only tables whose records the database can't group, as group summaries
    /// replace their records.
    pub(super) async fn check_groups_only_records(&self, context: &Context) -> laravel::Result<()> {
        if self.groups_only.resolve(context).await? {
            return Err(laravel::Error::msg(
                "groups-only tables summarize groups in the database, so they need a query",
            ));
        }
        Ok(())
    }

    /// The summary props of a page of records.
    #[cfg(feature = "database")]
    pub(super) async fn summarize_page<M: Model>(
        &self,
        access: &A,
        summaries: &ListSummaries<'_, M, A>,
        (has_page, has_all): (bool, bool),
        page: &RecordPage<M::Key>,
        number: u64,
        ordered: &laravel::db::Builder<M>,
    ) -> laravel::Result<Map<String, Value>> {
        if page.records.is_empty() {
            return Ok(Map::new());
        }
        let which = summaries.ids();
        let size = page.per_page();
        let has_pages = has_summary_pages(Some(&page.pagination), number, size);
        let all = if has_all {
            Some(summaries.all(&which).await?)
        } else {
            None
        };
        let current = if has_page && (has_pages || all.is_none()) {
            let keys = page
                .records
                .iter()
                .map(|record| record.key.clone())
                .collect();
            Some(summaries.page(&which, keys).await?)
        } else {
            None
        };

        let mut groups = None;
        let mut in_header = false;
        if let Some(group) = summaries.group() {
            let keys = page
                .records
                .iter()
                .map(|record| record.key.clone())
                .collect();
            let (calculated, _) = summaries.groups(&which, GroupWindow::Page(keys)).await?;
            let records: Vec<_> = page
                .records
                .iter()
                .filter_map(|record| record.group.as_ref())
                .collect();
            let mut rows = page_groups(calculated, records.iter().copied());
            let is_last_page =
                (page.records.len() as u64) < size || !page.pagination.has_more(number, size);
            if let Some(last) = records.last()
                && !is_last_page
                && let Some(row) = rows.iter_mut().find(|row| row.0.key == last.key)
            {
                // A trailing summary follows the group's last record, so it waits for the
                // page that has it.
                let next = summaries
                    .key_at(ordered, number.saturating_mul(size))
                    .await?;
                row.1 = next.is_some_and(|key| key == last.key);
            }
            in_header = group.summaries_in_header;
            if !in_header {
                rows.retain(|(_, continues)| !continues);
            }
            groups = Some((group, rows.into_iter().map(|(row, _)| row).collect()));
        }

        let columns = summary_columns(summaries);
        let mut props = self.summary_props(
            access,
            &columns,
            current.as_deref(),
            all.as_deref(),
            groups,
            has_pages,
            false,
        )?;
        if in_header {
            props.insert("summariesInHeader".to_owned(), true.into());
        }
        Ok(props)
    }

    /// The summary props of a page of groups, in place of the records, with the number of
    /// groups as the total.
    #[cfg(feature = "database")]
    pub(super) fn summarize_groups<M: Model>(
        &self,
        access: &A,
        summaries: &ListSummaries<'_, M, A>,
        groups: Vec<(GroupValues, String)>,
        all: Option<&[Value]>,
        has_pages: bool,
    ) -> laravel::Result<Map<String, Value>> {
        let group = summaries.group().expect("a summarized grouping");
        let rows = groups
            .into_iter()
            .map(|(group, title)| GroupRow {
                key: group.key,
                title,
                values: group.values,
            })
            .collect();
        self.summary_props(
            access,
            &summary_columns(summaries),
            None,
            all,
            Some((group, rows)),
            has_pages,
            true,
        )
    }

    /// Summarizes records a [`records()`](Self::records) callback supplies. Only summaries with
    /// `using_records()` apply, as there is no query to calculate the others with.
    pub(super) async fn summarize_supplied(
        &self,
        context: &Context,
        access: &A,
        visible: &[&'static str],
        rows: &[Record<String>],
        pagination: Option<&Pagination>,
        options: &ListOptions,
    ) -> laravel::Result<Map<String, Value>> {
        let layers = self.layers(self.named.as_deref());
        let declared = layers.summarizers()?;
        let mut columns = Vec::new();
        for (_, attribute, summarizer) in &declared {
            if !visible.contains(&attribute.name)
                || !summarizer.has_using_records()
                || summarizer.is_hidden(access)
            {
                continue;
            }
            // A per-record view rule can't apply to a total.
            if let Some(column) = self
                .columns
                .iter()
                .find(|column| column.cell.name.name == attribute.name)
                && (column
                    .cell
                    .attribute_case
                    .as_ref()
                    .is_some_and(|case| case.restricts_view())
                    || !column.cell.can_view_column().await?)
            {
                continue;
            }
            columns.push((attribute.name, summarizer.as_ref()));
        }
        if columns.is_empty() || rows.is_empty() {
            return Ok(Map::new());
        }
        let has_pages = has_summary_pages(pagination, options.page, options.per_page);
        let has_all = layers.has_all_table_summary(access, options.pagination_mode);
        let has_page = layers.has_page_summary(access) && (has_pages || !has_all);
        let mut scopes = BTreeMap::new();
        for (name, enabled) in [("all", has_all), ("page", has_page)] {
            if !enabled {
                continue;
            }
            let mut values = Vec::with_capacity(columns.len());
            for (_, summarizer) in &columns {
                let scope = if name == "page" {
                    SummaryScope::Page(rows.to_vec())
                } else {
                    SummaryScope::All
                };
                values.push(
                    summarizer
                        .calculate_records(context.clone(), options.clone(), scope)
                        .await?,
                );
            }
            scopes.insert(name, values);
        }
        self.summary_props(
            access,
            &columns,
            scopes.get("page").map(Vec::as_slice),
            scopes.get("all").map(Vec::as_slice),
            None,
            has_pages,
            false,
        )
    }

    #[expect(
        clippy::too_many_arguments,
        reason = "the props combine the page, all records and groups"
    )]
    fn summary_props(
        &self,
        access: &A,
        columns: &[Column<'_, A>],
        page: Option<&[Value]>,
        all: Option<&[Value]>,
        groups: Option<(&Group<A>, Vec<GroupRow>)>,
        has_pages: bool,
        groups_only: bool,
    ) -> laravel::Result<Map<String, Value>> {
        let label = self.plural_model_label.clone().unwrap_or_else(|| {
            localization::get("filament-tables::table.default_plural_model_label")
        });
        let has_page_row = page.is_some() && (has_pages || all.is_none()) && !groups_only;
        let mut summaries = Map::new();
        if let Some(values) = page.filter(|_| has_page_row) {
            let heading = if has_pages {
                "filament-tables::table.summary.subheadings.page"
            } else {
                "filament-tables::table.summary.heading"
            };
            summaries.insert(
                "page".to_owned(),
                summary(localization::get(heading), render(access, columns, values)?),
            );
        }
        if let Some(values) = all {
            let heading = if has_page_row {
                localization::replace(
                    "filament-tables::table.summary.subheadings.all",
                    &[("label", label.clone())],
                )
            } else {
                localization::get("filament-tables::table.summary.heading")
            };
            summaries.insert(
                "all".to_owned(),
                summary(heading, render(access, columns, values)?),
            );
        }

        let mut props = Map::new();
        if !summaries.is_empty() {
            props.insert("summaries".to_owned(), Value::Object(summaries));
        }
        if let Some((group, rows)) = groups {
            let mut items = Vec::with_capacity(rows.len());
            for row in rows {
                let heading = if groups_only {
                    row.title
                } else {
                    localization::replace(
                        "filament-tables::table.summary.subheadings.group",
                        &[("group", row.title), ("label", label.clone())],
                    )
                };
                let mut item = Map::new();
                item.insert("id".to_owned(), group.identifier().into());
                item.insert("key".to_owned(), row.key.into());
                item.insert("heading".to_owned(), heading.into());
                item.insert("columns".to_owned(), render(access, columns, &row.values)?);
                items.push(Value::Object(item));
            }
            props.insert("groupSummaries".to_owned(), Value::Array(items));
        }
        if groups_only {
            props.insert("groupsOnly".to_owned(), true.into());
        }
        Ok(props)
    }
}

/// Whether the records span more than one page.
pub(super) fn has_summary_pages(pagination: Option<&Pagination>, page: u64, size: u64) -> bool {
    match pagination {
        None => false,
        Some(Pagination::Counted(total)) => page > 1 || *total > size,
        Some(Pagination::Simple(more)) => page > 1 || *more,
        Some(Pagination::Cursor { previous, next }) => previous.is_some() || next.is_some(),
    }
}

#[cfg(feature = "database")]
fn summary_columns<'a, M: Model, A>(summaries: &'a ListSummaries<'_, M, A>) -> Vec<Column<'a, A>> {
    summaries
        .summaries
        .iter()
        .map(|summary| (summary.attribute, summary.summarizer.as_ref()))
        .collect()
}

/// Gives each group on the page the title its records show, in the order the groups appear,
/// and whether the group continues after the page.
#[cfg(feature = "database")]
fn page_groups<'a>(
    calculated: Vec<GroupValues>,
    records: impl Iterator<Item = &'a crate::tables::RecordGroup>,
) -> Vec<(GroupRow, bool)> {
    let mut titles: Vec<(Option<String>, String)> = Vec::new();
    for group in records {
        if !titles.iter().any(|(key, _)| *key == group.key) {
            titles.push((group.key.clone(), group.title.clone()));
        }
    }
    let mut calculated = calculated;
    titles
        .into_iter()
        .filter_map(|(key, title)| {
            let index = calculated.iter().position(|group| group.key == key)?;
            let group = calculated.swap_remove(index);
            Some((
                GroupRow {
                    key,
                    title,
                    values: group.values,
                },
                false,
            ))
        })
        .collect()
}

fn summary(heading: String, columns: Value) -> Value {
    let mut summary = Map::new();
    summary.insert("heading".to_owned(), heading.into());
    summary.insert("columns".to_owned(), columns);
    Value::Object(summary)
}

/// The summary values keyed by column name, in display order.
fn render<A>(access: &A, columns: &[Column<'_, A>], values: &[Value]) -> laravel::Result<Value> {
    let mut rendered = Map::new();
    for ((attribute, summarizer), value) in columns.iter().zip(values) {
        let item = Value::Object(summarizer.render(access, value)?);
        match rendered
            .entry((*attribute).to_owned())
            .or_insert_with(|| Value::Array(Vec::new()))
        {
            Value::Array(items) => items.push(item),
            _ => unreachable!("summary columns hold arrays"),
        }
    }
    Ok(Value::Object(rendered))
}
