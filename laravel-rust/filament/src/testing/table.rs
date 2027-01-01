use std::collections::HashMap;
use std::fmt::Display;

use laravel::testing::MakesHttpRequests;
use serde_json::{Value, json};

use super::form::validation_errors;
use super::schema::{Component, components, field_names, table_components};
use super::{Form, Mode, Scope, TestPage};
use crate::resources::AttributeName;
use crate::tables::Direction;

/// Column and search pairs. Use a tuple for mixed column types, or a vector for more than 12 pairs.
pub trait IntoColumnSearches {
    #[doc(hidden)]
    fn into_column_searches(self) -> Vec<(String, String)>;
}

impl<K: Into<AttributeName<String>>, V: Into<String>> IntoColumnSearches for Vec<(K, V)> {
    fn into_column_searches(self) -> Vec<(String, String)> {
        self.into_iter()
            .map(|(name, value)| (name.into().name, value.into()))
            .collect()
    }
}

// Give `search_table_columns([])` a single inferred type.
impl IntoColumnSearches for [(&str, &str); 0] {
    fn into_column_searches(self) -> Vec<(String, String)> {
        Vec::new()
    }
}

macro_rules! column_searches {
    ($length:literal, $($key:ident $index:tt),+) => {
        impl<K: Into<AttributeName<String>>, V: Into<String>> IntoColumnSearches for [(K, V); $length] {
            fn into_column_searches(self) -> Vec<(String, String)> {
                self.into_iter().map(|(name, value)| (name.into().name, value.into())).collect()
            }
        }

        impl<V: Into<String>, $($key: Into<AttributeName<String>>),+> IntoColumnSearches for ($(($key, V),)+) {
            fn into_column_searches(self) -> Vec<(String, String)> {
                vec![$((self.$index.0.into().name, self.$index.1.into())),+]
            }
        }
    };
}

column_searches!(1, A 0);
column_searches!(2, A 0, B 1);
column_searches!(3, A 0, B 1, C 2);
column_searches!(4, A 0, B 1, C 2, D 3);
column_searches!(5, A 0, B 1, C 2, D 3, E 4);
column_searches!(6, A 0, B 1, C 2, D 3, E 4, F 5);
column_searches!(7, A 0, B 1, C 2, D 3, E 4, F 5, G 6);
column_searches!(8, A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7);
column_searches!(9, A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8);
column_searches!(10, A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9);
column_searches!(11, A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9, K 10);
column_searches!(12, A 0, B 1, C 2, D 3, E 4, F 5, G 6, H 7, I 8, J 9, K 10, L 11);

struct Table<'a> {
    key: &'a str,
    form: Option<&'a Form>,
    node: &'a Value,
    props: &'a Value,
}

impl<'a> Table<'a> {
    fn in_scope(scope: &'a Scope, selected: Option<&str>) -> Option<Self> {
        let nodes =
            components(&scope.schema, None).chain(scope.forms.iter().flat_map(Form::components));
        let mut tables = nodes.filter_map(|component| {
            let node = component.node;
            let key = node["key"].as_str()?;
            let props = &node["props"];
            (!component.hidden
                && node["type"] == "table"
                && props["records"].is_array()
                && selected.is_none_or(|selected| selected == key))
            .then_some(Self {
                key,
                form: component.form,
                node,
                props,
            })
        });
        let table = tables.next()?;
        assert!(
            tables.next().is_none(),
            "expected one visible table; select a table with table(key)"
        );
        Some(table)
    }

    fn actions(&self, record: Option<&str>) -> impl Iterator<Item = Component<'a>> + use<'a> {
        let nodes = match record {
            Some(key) => &self.record(key)["recordActions"],
            None => &self.node["schema"],
        };
        let row = record.is_some();
        let form = self.form;
        let nodes = nodes.as_array().map_or(&[][..], Vec::as_slice);
        let custom = !row && nodes.iter().any(|slot| slot["props"]["slot"] == "header");
        let placed = move |kind: &str| {
            !custom
                || nodes
                    .iter()
                    .filter(|slot| {
                        matches!(slot["props"]["slot"].as_str(), Some("header" | "footer"))
                    })
                    .flat_map(|slot| table_components(slot, form))
                    .any(|component| !component.hidden && component.node["type"] == kind)
        };
        nodes
            .iter()
            .filter(move |node| {
                row || match node["props"]["slot"].as_str() {
                    Some("header" | "footer") => true,
                    Some("headerActions") => placed("table-header-actions"),
                    Some("toolbarActions") => placed("table-toolbar-actions"),
                    _ => false,
                }
            })
            .flat_map(move |node| table_components(node, form))
    }

    fn records(&self) -> &'a [Value] {
        self.props["records"].as_array().expect("table records")
    }

    fn record(&self, key: &str) -> &'a Value {
        self.records()
            .iter()
            .find(|row| row["key"] == key)
            .unwrap_or_else(|| panic!("record [{key}] not found on the current table page"))
    }

    fn positions(&self) -> HashMap<&str, usize> {
        self.records()
            .iter()
            .enumerate()
            .map(|(index, row)| (row["key"].as_str().expect("record key"), index))
            .collect()
    }

    fn column(&self, name: &str) -> Option<(usize, &Value)> {
        self.props["columns"]
            .as_array()
            .expect("table columns")
            .iter()
            .enumerate()
            .find(|(_, column)| column["name"] == name)
    }

    fn column_state(&self, name: &str, key: &str) -> Value {
        let (index, _) = self
            .column(name)
            .unwrap_or_else(|| panic!("table column [{name}] not found"));
        let cell = &self.record(key)["cells"][index];
        let props = &cell["props"];
        let items = props["items"].as_array();
        // A color list keeps its blank swatches in place.
        if cell["type"] == "color-column"
            && let Some(items) = items
        {
            return items.iter().map(|item| item["state"].clone()).collect();
        }
        if cell["type"] == "text-column"
            && let Some(items) = items
        {
            return items
                .iter()
                .map(|item| &item["state"])
                .filter(|value| !value.is_null() && *value != "")
                .cloned()
                .collect();
        }
        props.get("state").expect("table cell state").clone()
    }

    fn last_page(&self) -> u64 {
        assert!(
            self.props["paginationPageOptions"][0].is_number(),
            "this table is not paginated"
        );
        let total = self.props["total"]
            .as_u64()
            .expect("use next_table_page() or previous_table_page() on this table");
        total
            .div_ceil(self.props["perPage"].as_u64().expect("table page size"))
            .max(1)
    }

    fn filter(&self, name: &str) -> (Value, bool) {
        if let Some(schema) = self.props["filterForms"].get(name) {
            return (json!({"name": name, "schema": schema}), false);
        }
        let filters = Form::filters(self.props);
        let key = format!("filters.{name}");
        let field = filters
            .components()
            .find(|field| {
                let rendered = &field.node["props"]["name"];
                rendered == name || (field.hidden && rendered.is_null() && field.node["key"] == key)
            })
            .unwrap_or_else(|| panic!("table filter [{name}] not found"));
        (field.props(), field.hidden)
    }

    fn indicators(&self) -> impl Iterator<Item = &Value> {
        self.props["filterIndicators"]
            .as_array()
            .into_iter()
            .flatten()
    }
}

#[derive(Clone, Debug)]
pub(super) struct TableAction {
    component: String,
    pub record: Option<String>,
    pub bulk: bool,
    selection: Value,
}

impl TableAction {
    pub fn is_current(&self, scope: &Scope) -> bool {
        let Some(table) = Table::in_scope(scope, Some(&self.component)) else {
            return false;
        };
        match &self.record {
            Some(key) => table
                .records()
                .iter()
                .any(|record| record["key"] == key.as_str()),
            None => !self.bulk || table.props["recordSelection"]["token"].as_str() == self.token(),
        }
    }

    pub fn token(&self) -> Option<&str> {
        self.selection["selection"].as_str().filter(|_| self.bulk)
    }

    pub fn request(&self) -> Value {
        let mut table = self.selection.clone();
        table["component"] = self.component.as_str().into();
        if !self.bulk {
            table.as_object_mut().unwrap().remove("selection");
        }
        if let Some(key) = &self.record {
            table["key"] = key.as_str().into();
        }
        table
    }

    pub fn refresh_selection(&self, method: &str, response: &Value) -> Option<(String, Value)> {
        let action = match method {
            "action" => response,
            "applySurface" => &response["result"],
            _ => return None,
        };
        if !self.bulk {
            // A form render already supplies the rows or queues a read with the applied settings.
            if response["schema"].is_array()
                || action.get("result").is_none()
                || !validation_errors(action).is_empty()
                || !action["conflict"].is_null()
                || !matches!(
                    action["outcome"].as_str(),
                    None | Some("success" | "partialSuccess")
                )
            {
                return None;
            }
        } else if !action["result"]["bulkResults"].is_array() {
            return None;
        }
        let mut arguments = self.selection.clone();
        if self.bulk && action["result"]["deselectRecordsAfterCompletion"] != false {
            arguments.as_object_mut().unwrap().remove("selection");
        }
        Some((self.component.clone(), arguments))
    }
}

#[expect(
    clippy::return_self_not_must_use,
    reason = "assertions can end a chain"
)]
#[expect(
    clippy::missing_panics_doc,
    reason = "TestPage documents the shared failure behavior of its assertions"
)]
impl<C: MakesHttpRequests> TestPage<'_, C> {
    /// Selects a table by its component key for subsequent assertions and requests.
    #[must_use]
    pub fn table(mut self, key: &str) -> Self {
        self.scope.table_key = Some(key.to_owned());
        self
    }

    fn current_table(&self) -> Table<'_> {
        if let Some(status) = self.failed_status {
            panic!("the last request failed with HTTP {status}");
        }
        Table::in_scope(&self.scope, self.scope.table_key.as_deref())
            .expect("no visible table found")
    }

    pub(super) fn table_action_source(
        &self,
        record: Option<&str>,
        bulk: bool,
    ) -> (impl Iterator<Item = Component<'_>>, TableAction) {
        let table = self.current_table();
        let context = TableAction {
            component: table.key.to_owned(),
            record: record.map(str::to_owned),
            bulk,
            selection: selection(table.props),
        };
        (table.actions(record), context)
    }

    /// Adds keys from the current page to the selection, or clears it for an empty list.
    pub async fn select_table_records(
        mut self,
        records: impl IntoIterator<Item = impl Display>,
    ) -> Self {
        let table = self.current_table();
        let mut arguments = selection(table.props);
        let keys: Vec<_> = records.into_iter().map(|key| key.to_string()).collect();
        if keys.is_empty() {
            arguments.as_object_mut().unwrap().remove("selection");
        } else {
            assert!(
                table.actions(None).any(|component| {
                    !component.hidden
                        && component.node["props"]["bulk"] == true
                        && component.node["props"]["hiddenTrigger"] != true
                }),
                "this table has no visible bulk actions"
            );
            arguments["select"] = keys.into();
        }
        let key = table.key.to_owned();
        let owner = table.form.map(|form| form.key.clone());
        self.load_table_records(
            self.mounted.len(),
            owner.as_deref(),
            &key,
            arguments,
            Mode::Read,
            true,
        )
        .await;
        self
    }

    /// Asserts the current page contains every given record key.
    pub fn assert_can_see_table_records(
        self,
        records: impl IntoIterator<Item = impl Display>,
    ) -> Self {
        self.check_table_records(records, false)
    }

    /// Asserts the given keys appear in this relative order on the current page.
    pub fn assert_can_see_table_records_in_order(
        self,
        records: impl IntoIterator<Item = impl Display>,
    ) -> Self {
        self.check_table_records(records, true)
    }

    fn check_table_records(
        self,
        records: impl IntoIterator<Item = impl Display>,
        ordered: bool,
    ) -> Self {
        let table = self.current_table();
        let positions = table.positions();
        let mut previous = None;
        for record in records {
            let key = record.to_string();
            let position = positions
                .get(key.as_str())
                .unwrap_or_else(|| panic!("record [{key}] not found on the current table page"));
            if ordered {
                assert!(
                    previous.is_none_or(|last| last < position),
                    "record [{key}] is out of order"
                );
                previous = Some(position);
            }
        }
        self
    }

    /// Asserts none of the given record keys appear on the current page.
    pub fn assert_can_not_see_table_records(
        self,
        records: impl IntoIterator<Item = impl Display>,
    ) -> Self {
        let table = self.current_table();
        let positions = table.positions();
        for record in records {
            let key = record.to_string();
            assert!(
                !positions.contains_key(key.as_str()),
                "unexpected record [{key}] on the current table page"
            );
        }
        self
    }

    /// Asserts the total number of matching records across all pages.
    pub fn assert_count_table_records(self, count: u64) -> Self {
        let total = self.current_table().props["total"]
            .as_u64()
            .expect("this table does not count its records");
        assert_eq!(total, count, "unexpected total number of table records");
        self
    }

    /// Asserts a column is present in the rendered table.
    pub fn assert_table_column_exists(self, name: impl Into<AttributeName<String>>) -> Self {
        self.assert_table_column_exists_using(name, |_| true)
    }

    /// Checks the rendered properties of a column.
    pub fn assert_table_column_exists_using(
        self,
        name: impl Into<AttributeName<String>>,
        check: impl FnOnce(&Value) -> bool,
    ) -> Self {
        let name = name.into().name;
        let table = self.current_table();
        let (_, column) = table
            .column(&name)
            .unwrap_or_else(|| panic!("table column [{name}] not found"));
        assert!(
            check(column),
            "unexpected properties for table column [{name}]"
        );
        self
    }

    /// Asserts a column is absent from the rendered table.
    pub fn assert_table_column_does_not_exist(
        self,
        name: impl Into<AttributeName<String>>,
    ) -> Self {
        let name = name.into().name;
        assert!(
            self.current_table().column(&name).is_none(),
            "unexpected table column [{name}]"
        );
        self
    }

    /// Asserts a column is visible. The table omits unreadable columns entirely.
    pub fn assert_table_column_visible(self, name: impl Into<AttributeName<String>>) -> Self {
        self.assert_table_column_exists(name)
    }

    /// Asserts the formatted cell value, or the displayed values in order for a list.
    pub fn assert_table_column_state_set(
        self,
        name: impl Into<AttributeName<String>>,
        state: impl Into<Value>,
        record: impl Display,
    ) -> Self {
        let name = name.into().name;
        let key = record.to_string();
        assert_eq!(
            self.current_table().column_state(&name, &key),
            state.into(),
            "unexpected state for table column [{name}] on record [{key}]"
        );
        self
    }

    /// Asserts the record and column exist and the displayed value differs.
    pub fn assert_table_column_state_not_set(
        self,
        name: impl Into<AttributeName<String>>,
        state: impl Into<Value>,
        record: impl Display,
    ) -> Self {
        let name = name.into().name;
        let key = record.to_string();
        assert_ne!(
            self.current_table().column_state(&name, &key),
            state.into(),
            "unexpected state for table column [{name}] on record [{key}]"
        );
        self
    }

    /// Opens a numbered page on a table with a total.
    pub async fn go_to_table_page(self, page: u64) -> Self {
        self.request_table_records(true, |table, arguments| {
            assert!(
                (1..=table.last_page()).contains(&page),
                "no table page [{page}]"
            );
            arguments["page"] = page.into();
        })
        .await
    }

    /// Opens the next page, including on a cursor-paginated table.
    pub async fn next_table_page(self) -> Self {
        self.move_table_page(true).await
    }

    /// Opens the previous page, including on a cursor-paginated table.
    pub async fn previous_table_page(self) -> Self {
        self.move_table_page(false).await
    }

    async fn move_table_page(self, forward: bool) -> Self {
        self.request_table_records(true, |table, arguments| {
            let props = table.props;
            if let Some(page) = props["page"].as_u64() {
                let available = if forward {
                    props["hasMore"]
                        .as_bool()
                        .unwrap_or_else(|| page < table.last_page())
                } else {
                    page > 1
                };
                assert!(available, "no further table page");
                arguments["page"] = if forward { page + 1 } else { page - 1 }.into();
            } else {
                let cursor = &props[if forward {
                    "nextCursor"
                } else {
                    "previousCursor"
                }];
                arguments["cursor"] = cursor.as_str().expect("no further table page").into();
            }
        })
        .await
    }

    /// Cycles a sortable column through ascending, descending and default order.
    pub async fn sort_table(self, name: impl Into<AttributeName<String>>) -> Self {
        self.change_table_sort(Some(name.into().name), None).await
    }

    /// Sorts by a column in the given direction.
    pub async fn sort_table_by_direction(
        self,
        name: impl Into<AttributeName<String>>,
        direction: Direction,
    ) -> Self {
        self.change_table_sort(Some(name.into().name), Some(direction))
            .await
    }

    /// Restores the table's default ordering.
    pub async fn reset_table_sort(self) -> Self {
        self.change_table_sort(None, None).await
    }

    async fn change_table_sort(
        self,
        mut name: Option<String>,
        mut direction: Option<Direction>,
    ) -> Self {
        self.request_table_records(true, |table, arguments| {
            if let Some(column) = &name {
                assert!(
                    table
                        .column(column)
                        .is_some_and(|(_, props)| props["sortable"] == true)
                        || table.props["sorts"]
                            .as_array()
                            .is_some_and(|sorts| sorts.iter().any(|sort| sort["name"] == *column)),
                    "cannot sort the table by [{column}]"
                );
                if direction.is_none() && table.props["sort"] == *column {
                    if table.props["direction"] == "asc" {
                        direction = Some(Direction::Desc);
                    } else {
                        name = None;
                    }
                }
            }
            arguments["sort"] = name.into();
            arguments["direction"] = if matches!(direction, Some(Direction::Desc)) {
                "desc"
            } else {
                "asc"
            }
            .into();
        })
        .await
    }

    /// Searches the table without changing column searches. An empty string clears the search.
    pub async fn search_table(self, search: impl AsRef<str>) -> Self {
        self.request_table_records(true, |table, arguments| {
            assert_eq!(
                table.props["searchable"], true,
                "this table is not searchable"
            );
            let search = search.as_ref();
            if search.is_empty() {
                arguments.as_object_mut().unwrap().remove("search");
            } else {
                arguments["search"] = search.into();
            }
        })
        .await
    }

    /// Replaces the individual column searches without changing the table search.
    pub async fn search_table_columns(self, searches: impl IntoColumnSearches) -> Self {
        self.request_table_records(true, |table, arguments| {
            let mut terms = serde_json::Map::new();
            for (name, search) in searches.into_column_searches() {
                assert!(
                    table
                        .column(&name)
                        .is_some_and(|(_, props)| props["individuallySearchable"] == true),
                    "cannot search table column [{name}]"
                );
                if search.is_empty() {
                    terms.remove(&name);
                } else {
                    terms.insert(name, search.into());
                }
            }
            if terms.is_empty() {
                arguments.as_object_mut().unwrap().remove("columnSearches");
            } else {
                arguments["columnSearches"] = Value::Object(terms);
            }
        })
        .await
    }

    /// Asserts a filter exists, including a hidden filter.
    pub fn assert_table_filter_exists(self, name: impl Into<AttributeName<String>>) -> Self {
        self.current_table().filter(&name.into().name);
        self
    }

    /// Checks a filter's rendered properties.
    pub fn assert_table_filter_exists_using(
        self,
        name: impl Into<AttributeName<String>>,
        check: impl FnOnce(&Value) -> bool,
    ) -> Self {
        let name = name.into().name;
        let (props, _) = self.current_table().filter(&name);
        assert!(
            check(&props),
            "unexpected properties for table filter [{name}]"
        );
        self
    }

    /// Asserts the table shows the filter.
    pub fn assert_table_filter_visible(self, name: impl Into<AttributeName<String>>) -> Self {
        let name = name.into().name;
        let (_, hidden) = self.current_table().filter(&name);
        assert!(!hidden, "table filter [{name}] is hidden");
        self
    }

    /// Asserts the filter exists but is hidden.
    pub fn assert_table_filter_hidden(self, name: impl Into<AttributeName<String>>) -> Self {
        let name = name.into().name;
        let (_, hidden) = self.current_table().filter(&name);
        assert!(hidden, "table filter [{name}] is visible");
        self
    }

    /// Applies a filter value or a JSON object of filter form fields.
    pub async fn filter_table(
        self,
        name: impl Into<AttributeName<String>>,
        data: impl Into<Value>,
    ) -> Self {
        let name = name.into().name;
        self.request_table_records(false, |table, arguments| {
            let (props, hidden) = table.filter(&name);
            assert!(!hidden, "table filter [{name}] is hidden");
            assert_ne!(props["disabled"], true, "table filter [{name}] is disabled");
            assert_ne!(
                props["readOnly"], true,
                "table filter [{name}] is read-only"
            );

            let names = field_names(table.props["filters"].as_array().expect("table filters"));
            let filters = arguments["filters"]
                .as_object_mut()
                .expect("applied filters");
            if let Some(drafts) = table.props["filterDrafts"].as_object() {
                for (key, draft) in drafts {
                    filters.entry(key).or_insert_with(|| draft.clone());
                }
            }
            filters.insert(name, data.into());
            filters.retain(|key, value| {
                if let Some(schema) = table.props["filterForms"][key].as_array() {
                    let fields = field_names(schema);
                    let data = value.as_object_mut().expect("table filter form fields");
                    data.retain(|field, _| fields.contains(field));
                    return data
                        .values()
                        .any(|value| !value.is_null() && value != "" && value != false);
                }
                names.contains(key) && !value.is_null() && value != ""
            });
        })
        .await
    }

    /// Restores the default filters.
    pub async fn reset_table_filters(self) -> Self {
        self.request_table_records(false, |_, arguments| {
            // Omitting filters restores defaults. An empty object clears them.
            arguments.as_object_mut().unwrap().remove("filters");
        })
        .await
    }

    /// Removes one applied filter.
    pub async fn remove_table_filter(self, name: impl Into<AttributeName<String>>) -> Self {
        self.remove_filter(name.into().name, None).await
    }

    /// Removes a field from an applied filter form, keeping its other fields.
    pub async fn remove_table_filter_field(
        self,
        name: impl Into<AttributeName<String>>,
        field: &str,
    ) -> Self {
        self.remove_filter(name.into().name, Some(field)).await
    }

    async fn remove_filter(self, name: String, field: Option<&str>) -> Self {
        self.request_table_records(true, |table, arguments| {
            let filters = arguments["filters"]
                .as_object_mut()
                .expect("applied filters");
            let data = filters
                .get_mut(&name)
                .unwrap_or_else(|| panic!("table filter [{name}] is not applied"));
            for indicator in table.indicators() {
                if indicator["filter"] == name
                    && field.is_none_or(|field| indicator["removeField"] == field)
                {
                    assert_eq!(
                        indicator["removable"], true,
                        "table filter [{name}] cannot be removed"
                    );
                }
            }
            if let Some(field) = field {
                assert!(
                    table.props["filterForms"][&name].is_array(),
                    "table filter [{name}] has no form"
                );
                let fields = data.as_object_mut().expect("filter form data");
                assert!(
                    fields.remove(field).is_some(),
                    "field [{field}] not found in table filter [{name}]"
                );
                if !fields.is_empty() {
                    return;
                }
            }
            filters.remove(&name);
        })
        .await
    }

    /// Clears both searches and all filters except those with non-removable indicators.
    pub async fn remove_table_filters(self) -> Self {
        self.request_table_records(false, |table, arguments| {
            let selection = arguments.as_object_mut().unwrap();
            selection.remove("search");
            selection.remove("columnSearches");
            arguments["filters"]
                .as_object_mut()
                .expect("applied filters")
                .retain(|name, _| {
                    table.indicators().any(|indicator| {
                        indicator["filter"] == *name && indicator["removable"] == false
                    })
                });
        })
        .await
    }

    async fn request_table_records(
        mut self,
        keep_drafts: bool,
        change: impl FnOnce(&Table<'_>, &mut Value),
    ) -> Self {
        let table = self.current_table();
        let props = table.props;
        let mut arguments = selection(props);
        arguments.as_object_mut().unwrap().remove("cursor");
        if props["page"].is_number() {
            arguments["page"] = 1.into();
        }
        change(&table, &mut arguments);

        let key = table.key.to_owned();
        let owner = table.form.map(|form| form.key.clone());
        self.load_table_records(
            self.mounted.len(),
            owner.as_deref(),
            &key,
            arguments,
            Mode::Read,
            keep_drafts,
        )
        .await;
        self
    }

    async fn load_table_records(
        &mut self,
        depth: usize,
        owner: Option<&str>,
        key: &str,
        arguments: Value,
        mode: Mode,
        keep_drafts: bool,
    ) {
        let Some(mut response) = self
            .send(depth, (owner, None), key, "getRecords", arguments, mode)
            .await
        else {
            return;
        };
        let mut result = response["result"].take();
        assert!(
            result["records"].is_array(),
            "the table request did not return records"
        );
        let scope = self
            .mounted
            .get_mut(depth)
            .map_or(&mut self.scope, |dialog| &mut dialog.owner);
        let schema = match owner {
            Some(owner) => {
                let index = scope.form_index(owner);
                let form = &mut scope.forms[index];
                form.table_selections
                    .insert(key.to_owned(), selection(&result));
                &mut form.schema
            }
            None => &mut scope.schema,
        };
        let node = table_node_mut(schema, key).expect("rendered table");
        if keep_drafts && let Some(drafts) = node["props"].get_mut("filterDrafts") {
            result["filterDrafts"] = drafts.take();
        }
        let mut slots = Vec::new();
        for name in ["emptyState", "layoutSlots"] {
            if let Some(Value::Array(children)) = result.as_object_mut().unwrap().remove(name) {
                slots.extend(children);
            }
        }
        node["schema"] = Value::Array(slots);
        node["props"] = result;
    }

    pub(super) async fn refresh_tables(
        &mut self,
        depth: usize,
        selections: serde_json::Map<String, Value>,
    ) {
        for (key, arguments) in selections {
            let scope = self
                .mounted
                .get(depth)
                .map_or(&self.scope, |dialog| &dialog.owner);
            let Some(table) = Table::in_scope(scope, Some(&key)) else {
                continue;
            };
            let owner = table.form.map(|form| form.key.clone());
            Box::pin(self.load_table_records(
                depth,
                owner.as_deref(),
                &key,
                arguments,
                Mode::Refresh,
                true,
            ))
            .await;
            if self.failed_status.is_some() {
                return;
            }
        }
    }
}

impl Form {
    pub(super) fn replaced_tables(&mut self, response: &Value) -> serde_json::Map<String, Value> {
        if self.table_selections.is_empty() {
            return serde_json::Map::new();
        }
        let visible: std::collections::HashSet<_> = self
            .components()
            .filter_map(|component| {
                let node = component.node;
                if component.hidden
                    || node["type"] != "table"
                    || !node["props"]["records"].is_array()
                {
                    return None;
                }
                Some(node["key"].as_str()?.to_owned())
            })
            .collect();
        self.table_selections.retain(|key, _| visible.contains(key));
        if !response["nodes"].is_object() {
            return std::mem::take(&mut self.table_selections);
        }
        let mut replaced = serde_json::Map::new();
        if let Some(nodes) = response["nodes"].as_object() {
            for node in nodes.values() {
                for component in components(std::slice::from_ref(node), None) {
                    if component.node["type"] == "table"
                        && let Some(key) = component.node["key"].as_str()
                        && let Some(selection) = self.table_selections.remove(key)
                    {
                        replaced.insert(key.to_owned(), selection);
                    }
                }
            }
        }
        replaced
    }
}

fn selection(props: &Value) -> Value {
    let mut arguments = json!({
        "sort": props["sort"], "direction": props["direction"], "perPage": props["perPage"],
        "filters": props["appliedFilters"]
    });
    if let Some(token) = props["recordSelection"].get("token") {
        arguments["selection"] = token.clone();
    }
    if let Some(tab) = props.get("activeTab") {
        arguments["tab"] = tab.clone();
    }
    for key in ["search", "columnSearches", "page", "cursor"] {
        if let Some(value) = props.get(key) {
            arguments[key] = value.clone();
        }
    }
    arguments
}

fn table_node_mut<'a>(schema: &'a mut [Value], key: &str) -> Option<&'a mut Value> {
    schema.iter_mut().find_map(|node| {
        if node["type"] == "table" && node["key"] == key {
            return Some(node);
        }
        table_node_mut(node.get_mut("schema")?.as_array_mut()?, key)
    })
}
