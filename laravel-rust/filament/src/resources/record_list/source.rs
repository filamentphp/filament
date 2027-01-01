use std::collections::{BTreeMap, BTreeSet};
use std::pin::Pin;

use laravel::OrAbort;
use serde_json::{Value, json};

use super::grouping::Groups;
use super::{
    ListLayers, ListSource, Paginate, PaginationMode, Record, RecordList, RecordPage, ResolvedList,
    Sort, invalid_selection,
};
use crate::Context;
use crate::resources::data_source::DataRequest;
use crate::resources::source::{SourceFields, SourceResource};
use crate::resources::{AttributeName, DataSource, DataSourceOptions};
use crate::tables::{ListOptions, Table};

pub(crate) struct SourceSelection {
    pub fields: SourceFields,
    pub list: ResolvedList<Context>,
    pub mode: PaginationMode,
    name: Option<String>,
    page: u64,
    cursor: Option<String>,
    option_search: Option<String>,
    /// Limits the read to these record keys, such as a dialog link's record.
    pub keys: Option<Vec<String>>,
}

fn unsupported() -> laravel::Error {
    laravel::Error::msg("a resource list may only narrow its data source's capabilities")
}

/// A data source's records provider has no way to calculate summaries.
pub(crate) fn check_no_summaries<'a>(
    mut lists: impl Iterator<Item = &'a RecordList<Context>>,
) -> laravel::Result<()> {
    if lists.any(|list| !list.summarizers.is_empty()) {
        return Err(laravel::Error::msg(
            "a data source does not support summaries",
        ));
    }
    Ok(())
}

// Validate the provider's override against its declarations, not this caller's projection.
// Dynamic attribute flags are evaluated once when resolving the visible choices.
fn validate_provider_choices(
    source: &DataSource,
    layer: &RecordList<Context>,
    declared: &BTreeSet<&str>,
) -> laravel::Result<()> {
    let base = source.list.as_ref();
    let contains =
        |fields: &[AttributeName], name: &str| fields.iter().any(|field| field.name == name);
    let available = |name: &str| {
        declared.contains(name)
            && [
                source.reads.only.as_deref(),
                base.and_then(|list| list.only.as_deref()),
                layer.only.as_deref(),
            ]
            .into_iter()
            .flatten()
            .all(|fields| contains(fields, name))
    };
    let case = |name: &str| {
        source.attributes.as_ref().and_then(|attributes| {
            attributes
                .cases()
                .find(|case| case.column_name().name == name)
        })
    };
    for field in layer.sorts.iter().flatten() {
        let name = field.name;
        let named = base.is_some_and(|list| list.named_sorts.iter().any(|(key, _)| *key == name));
        if base
            .and_then(|list| list.sorts.as_deref())
            .is_some_and(|fields| !contains(fields, name))
            || !named
                && (!available(name)
                    || case(name).is_some_and(|case| case.sortable.value() == Some(&false)))
        {
            return Err(unsupported());
        }
    }
    for field in layer.searchable.iter().flatten() {
        let name = field.name;
        if !available(name)
            || !base
                .and_then(|list| list.searchable.as_deref())
                .map_or_else(
                    || case(name).is_none_or(|case| case.searchable.value() != Some(&false)),
                    |fields| contains(fields, name),
                )
        {
            return Err(unsupported());
        }
    }
    for field in layer.individually_searchable.iter().flatten() {
        if !available(field.name)
            || !base
                .and_then(|list| list.individually_searchable.as_deref())
                .is_some_and(|fields| contains(fields, field.name))
        {
            return Err(unsupported());
        }
    }
    Ok(())
}

impl SourceSelection {
    fn narrow(
        &mut self,
        context: &Context,
        layer: &RecordList<Context>,
        inherited: bool,
    ) -> laravel::Result<()> {
        check_no_summaries(std::iter::once(layer))?;
        if !layer.conditions.is_empty()
            || layer.search_using.is_some()
            || !layer.named_sorts.is_empty()
            || layer
                .mode
                .as_ref()
                .is_some_and(|mode| (mode.0)(context) != self.mode)
        {
            return Err(unsupported());
        }
        self.fields.restrict(layer.only.as_deref());
        let list = &mut self.list;
        if let Some(sizes) = &layer.page_sizes {
            let sizes = (sizes.0)(context)?;
            if sizes.is_empty() || sizes.iter().any(|size| !list.sizes.contains(size)) {
                return Err(unsupported());
            }
            if !sizes.contains(&list.size) {
                list.size = sizes[0];
            }
            list.sizes = sizes;
        }
        if let Some(size) = &layer.default_page_size {
            list.size = (size.0)(context);
            if !list.sizes.contains(&list.size) {
                return Err(unsupported());
            }
        }
        if let Some(filters) = &layer.filters {
            list.filters = filters.narrow_source(&mut list.filters, context)?;
        }
        if let Some(sorts) = &layer.sorts {
            if !inherited
                && sorts.iter().any(|field| {
                    !list.sortable.contains(field.name)
                        && (self.fields.names().any(|name| name == field.name)
                            || !self.fields.declared.contains(field.name))
                })
            {
                return Err(unsupported());
            }
            list.sortable
                .retain(|name| sorts.iter().any(|field| field.name == *name));
        }
        if let Some((sort, direction)) = &layer.default_sort {
            list.sort = (sort.0)(context);
            list.direction = (direction.0)(context);
        }
        list.narrow_source_groups(context, layer)?;
        if let Some(names) = &layer.searchable {
            if !inherited
                && names.iter().any(|name| {
                    !self.fields.declared.contains(name.name)
                        || layer
                            .only
                            .as_ref()
                            .is_some_and(|only| !only.iter().any(|field| field.name == name.name))
                        || !list.search.global.columns.contains(&name.name)
                            && self.fields.names().any(|field| field == name.name)
                })
            {
                return Err(unsupported());
            }
            list.search
                .global
                .columns
                .retain(|name| names.iter().any(|field| field.name == *name));
        }
        if let Some(names) = &layer.individually_searchable {
            if !inherited
                && names.iter().any(|name| {
                    !self.fields.declared.contains(name.name)
                        || layer
                            .only
                            .as_ref()
                            .is_some_and(|only| !only.iter().any(|field| field.name == name.name))
                        || !list.search.individual.contains_key(name.name)
                            && self.fields.names().any(|field| field == name.name)
                })
            {
                return Err(unsupported());
            }
            list.search
                .individual
                .retain(|name, _| names.iter().any(|field| field.name == *name));
        }
        Ok(())
    }

    // Inherited choices for omitted fields aren't requests to add them to this resource.
    fn retain_declared_choices(
        &mut self,
        provider_fields: Option<&BTreeSet<&str>>,
    ) -> laravel::Result<()> {
        let declared = &self.fields.declared;
        let list = &mut self.list;
        list.grouping
            .groups
            .retain(|group| declared.contains(group.field().name));
        list.grouping.select(None, None)?;
        list.filters.retain(|filter| {
            filter
                .comparison()
                .is_none_or(|comparison| declared.contains(comparison.attribute_name()))
        });
        let omitted = |name: &str| {
            provider_fields.is_some_and(|source| source.contains(name)) && !declared.contains(name)
        };
        list.sortable.retain(|name| !omitted(name));
        if list.sort.is_some_and(|sort| omitted(sort.name)) {
            list.sort = None;
        }
        Ok(())
    }

    pub async fn load(
        &self,
        resource: &SourceResource,
        context: &Context,
        scope: Value,
        options: bool,
        mut subjects: Option<&mut Vec<Record<String>>>,
    ) -> laravel::Result<RecordPage<String>> {
        let list = &self.list;
        let mode = if options {
            PaginationMode::Simple
        } else {
            self.mode
        };
        let mut input = ListOptions::new(
            &list.search,
            list.described_values(),
            list.sort.map(|field| field.name.to_owned()),
            list.direction,
            mode,
            self.page,
            list.size,
        );
        input.grouping = list.grouping.id.map(str::to_owned);
        input.grouping_direction = list.grouping.direction;
        let position = input
            .resolve_cursor(context, json!([scope, self.name]), self.cursor.as_deref())
            .await?;
        let (rows, mut pagination) = resource
            .get_source()
            .load(
                context,
                DataSourceOptions {
                    list_name: self.name.clone(),
                    list: input,
                    search: self.option_search.clone(),
                    keys: self.keys.clone(),
                },
                Some(resource),
            )
            .await?;
        if !options {
            pagination.custom(mode, &position)?;
        }
        let mut records = Vec::with_capacity(rows.len());
        for row in rows {
            if let Some(subjects) = &mut subjects {
                subjects.push(row.clone());
            }
            let mut record = resource.project_source(context, row, &self.fields).await?;
            record.group = list.grouping.describe(context, &record)?;
            records.push(record);
        }
        Ok(RecordPage {
            records,
            page: self.page,
            size: list.size,
            pagination,
        })
    }
}

impl ResolvedList<Context> {
    fn narrow_source_groups(
        &mut self,
        context: &Context,
        layer: &RecordList<Context>,
    ) -> laravel::Result<()> {
        if let Some(groups) = &layer.groups {
            let choices = match groups {
                Groups::Fixed(choices) => choices.clone(),
                Groups::Using(choose) => choose(context, self.grouping.groups.clone()),
            };
            if choices.iter().any(|choice| {
                choice.order.is_some()
                    || !self.grouping.groups.iter().any(|group| {
                        group.identifier() == choice.identifier()
                            && (choice.field().name == choice.identifier()
                                || group.field().name == choice.field().name)
                    })
            }) {
                return Err(unsupported());
            }
            self.grouping.groups.retain(|group| {
                choices
                    .iter()
                    .any(|choice| choice.identifier() == group.identifier())
            });
        }
        if let Some((group, direction)) = &layer.default_group {
            self.grouping.id = (group.0)(context).map(|group| group.identifier());
            self.grouping.direction = (direction.0)(context);
        }
        if self.grouping.id.is_some() && self.grouping.active().is_none() {
            return Err(unsupported());
        }
        Ok(())
    }
}

impl Paginate<'_, Record<String>, Context> {
    pub(crate) async fn source_selection(
        self,
        request: Option<&DataRequest>,
        table: Option<&Table>,
    ) -> laravel::Result<SourceSelection> {
        let ListSource::Resource(resource) = self.source else {
            return Err(unsupported());
        };
        resource.check_scope(self.access)?;
        resource.authorize_view_any(self.access).await?;
        self.source_description(request, table).await
    }

    // Describing declared choices must not require the parent that a later tool call names.
    // Execution enters through `source_selection()` and keeps its scope and access checks.
    pub(crate) async fn source_description(
        mut self,
        request: Option<&DataRequest>,
        table: Option<&Table>,
    ) -> laravel::Result<SourceSelection> {
        let ListSource::Resource(resource) = self.source else {
            return Err(unsupported());
        };
        let context = self.access;
        let source = resource.get_source();
        if !source.has_default_list() {
            return Err(laravel::abort(404));
        }
        let named_list = if let Some(name) = self.list.as_deref() {
            Some(resource.lists.get(name).or_abort(404)?.as_ref())
        } else {
            resource.list.as_ref().or_abort(404)?;
            None
        };
        if let Some(input) = request {
            self.page = input.page;
            self.per_page = input.per_page;
            self.cursor.clone_from(&input.cursor);
            self.direction = input.direction;
            self.sort = input.sort.clone().map(Into::into);
            self.grouping = input.grouping.id.clone().map(Into::into);
            self.grouping_direction = input.grouping.direction;
            self.search_term.clone_from(&input.search);
            for (name, value) in &input.filters {
                self = self.filter(name, value.clone());
            }
            for (name, term) in &input.column_searches {
                self = self.column_search(name, term);
            }
        }

        let mut selection = self.provider_selection(resource, request).await?;
        let route = self
            .reads
            .and_then(|reads| reads.list_settings(context, selection.name.as_deref()));
        for layer in [
            resource.list.as_deref(),
            named_list,
            table.map(|table| &table.defaults),
            route.as_deref(),
        ]
        .into_iter()
        .flatten()
        {
            selection.narrow(context, layer, false)?;
        }
        if let Some(size) = self.per_page {
            if !selection.list.sizes.contains(&size) {
                return Err(invalid_selection("perPage"));
            }
            selection.list.size = size;
        }
        self.resolve_source_request(selection, table).await
    }

    async fn provider_selection(
        &mut self,
        resource: &SourceResource,
        request: Option<&DataRequest>,
    ) -> laravel::Result<SourceSelection> {
        let context = self.access;
        let source = resource.get_source();
        let layers = ListLayers {
            default: source.list.as_ref(),
            named: None,
            page: None,
            table: None,
            narrowed: None,
        };
        check_no_summaries(layers.all())?;
        if layers
            .all()
            .any(|list| !list.conditions.is_empty() || list.search_using.is_some())
        {
            return Err(unsupported());
        }
        let mode = layers.pagination_mode(context);
        if mode == PaginationMode::Cursor && layers.all().any(|list| list.groups.is_some()) {
            return Err(unsupported());
        }
        let mut list = layers.resolve(context, self.page, None, &[5, 10, 25, 50], true)?;
        if list
            .custom_sorts
            .iter()
            .any(|(_, sort)| !matches!(**sort, Sort::Provider(_)))
        {
            return Err(unsupported());
        }
        let mut fields = resource.source_fields(context, false).await?;
        fields
            .offered
            .retain(|field| layers.selects(field.field.name));
        fields.restrict(self.reads.and_then(|reads| reads.only.as_deref()));
        let provider_fields = source.attributes.as_ref().map(|attributes| {
            attributes
                .cases()
                .map(|case| case.column_name().name)
                .collect::<BTreeSet<_>>()
        });
        let declared = provider_fields.as_ref().unwrap_or(&fields.declared);
        let provider = source.reads.list_settings(context, None);
        if let Some(layer) = &provider {
            validate_provider_choices(source, layer, declared)?;
        }
        let unknown = |name: &str| !declared.contains(name);
        list.grouping = layers.grouping(
            context,
            mode,
            self.grouping.as_ref().map(|field| field.name.as_str()),
        )?;
        if list
            .grouping
            .groups
            .iter()
            .any(|group| group.order.is_some() || unknown(group.field().name))
            || mode == PaginationMode::Cursor
                && (!list.grouping.groups.is_empty() || !list.custom_sorts.is_empty())
        {
            return Err(unsupported());
        }
        for filter in &list.filters {
            if filter
                .comparison()
                .is_some_and(|comparison| unknown(comparison.attribute_name()))
                || matches!(filter,super::BaseFilter::Filter(filter) if filter.query.is_some() || filter.base_query.is_some())
                || matches!(filter, super::BaseFilter::Ternary(filter) if filter.needs_model_query())
            {
                return Err(unsupported());
            }
        }
        self.resolve_source_columns(source, &layers, &fields, &mut list)
            .await?;
        let mut selection = SourceSelection {
            fields,
            list,
            mode,
            name: self.list.take(),
            page: self.page,
            cursor: self.cursor.take(),
            option_search: request.and_then(|input| input.option_search.clone()),
            keys: None,
        };
        if let Some(provider) = provider {
            selection.narrow(context, &provider, true)?;
        }
        selection.retain_declared_choices(provider_fields.as_ref())?;
        Ok(selection)
    }

    async fn resolve_source_columns(
        &self,
        source: &DataSource,
        layers: &ListLayers<'_, Context>,
        fields: &SourceFields,
        list: &mut ResolvedList<Context>,
    ) -> laravel::Result<()> {
        let context = self.access;
        let source_defines_search = source.attributes.is_some()
            || source
                .list
                .as_ref()
                .is_some_and(|list| list.searchable.is_some());
        let mut overrides = BTreeMap::new();
        if !source_defines_search {
            for field in &fields.offered {
                if let Some(rule) = &field.searchable {
                    overrides.insert(field.field.name, rule.clone());
                }
            }
        }
        list.search = layers
            .search(
                context,
                context,
                fields
                    .offered
                    .iter()
                    .map(|field| (field.field.name, field.case.as_deref())),
                &overrides,
            )
            .await?;
        list.sortable
            .extend(list.custom_sorts.iter().map(|(name, _)| *name));
        for field in &fields.offered {
            let name = field.field.name;
            if source_defines_search
                && field
                    .searchable
                    .as_ref()
                    .is_some_and(|rule| !(rule.0)(context))
            {
                list.search.global.columns.retain(|column| *column != name);
            }
            let local = field.sortable.as_ref().map(|rule| (rule.0)(context));
            if local == Some(false) {
                list.sortable.remove(name);
                continue;
            }
            let sortable = match &field.case {
                Some(case) if source.attributes.is_some() || local.is_none() => {
                    case.sortable.resolve(context).await?
                }
                _ => local.unwrap_or_default(),
            };
            if sortable {
                list.sortable.insert(name);
            }
        }
        for allowed in layers.sorts() {
            list.sortable
                .retain(|name| allowed.iter().any(|field| field.name == *name));
        }
        Ok(())
    }

    async fn resolve_source_request(
        self,
        mut selection: SourceSelection,
        table: Option<&Table>,
    ) -> laravel::Result<SourceSelection> {
        let context = self.access;
        let list = &mut selection.list;
        list.reject_relationship_filters()?;
        let fields = &selection.fields;
        let mut names: BTreeSet<_> = fields.names().collect();
        list.sortable
            .retain(|name| !fields.declared.contains(name) || names.contains(name));
        if let Some(sort) = list.sort
            && !list.sortable.contains(sort.name)
        {
            if names.contains(sort.name) || !fields.declared.contains(sort.name) {
                return Err(unsupported());
            }
            list.sort = None;
        }
        if let Some(table) = table {
            for column in &table.columns {
                let name = column.cell.name.name;
                if column.sort.is_some()
                    || column.cell.related()
                    || column.cell.bound() && !fields.declared.contains(name)
                {
                    return Err(unsupported());
                }
                if (fields.declared.contains(name) && !names.contains(name))
                    || !column.cell.can_view_column().await?
                {
                    names.remove(name);
                    list.deny_column(column);
                }
                if let Some(sortable) = &column.sortable {
                    if !(sortable.0)(context) {
                        list.sortable.remove(name);
                    } else if names.contains(name) && !list.sortable.contains(name) {
                        return Err(unsupported());
                    }
                }
            }
            table.restrict_columns(context, list).await?;
            table.narrow_source_search(context, list).await?;
        }
        list.custom_sorts
            .retain(|(name, _)| list.sortable.contains(name));
        if let Some(sort) = &self.sort {
            let name = *list
                .sortable
                .get(sort.name.as_str())
                .ok_or_else(|| invalid_selection("sort"))?;
            list.sort = Some(name.into());
            list.direction = self.direction;
        }
        list.search
            .global
            .columns
            .retain(|name| names.contains(name) && !list.hidden_columns.contains(name));
        list.search.enabled = !list.search.global.columns.is_empty();
        list.search
            .individual
            .retain(|name, _| names.contains(name) && !list.hidden_columns.contains(name));
        let searches = self
            .column_searches
            .into_iter()
            .map(|(field, value)| (field.name, value))
            .collect();
        list.search
            .resolve(context, self.search_term.as_deref(), &searches)?;
        list.grouping
            .groups
            .retain(|group| names.contains(group.field().name));
        list.grouping.select(
            self.grouping.as_ref().map(|field| field.name.as_str()),
            self.grouping_direction,
        )?;
        list.filters.retain(|filter| {
            filter
                .comparison()
                .is_none_or(|comparison| names.contains(comparison.attribute_name()))
        });
        list.retain_viewable_filters(context, |field| Ok(names.contains(field.name)), |_| None)
            .await?;
        let filters = self
            .filters
            .into_iter()
            .map(|(field, value)| (field.name, value))
            .collect();
        list.resolve_filters(
            context,
            filters,
            context,
            table.is_some(),
            &self.filter_defaults,
        )
        .await?;
        list.fields = Some(names);
        Ok(selection)
    }
}

impl<'a> IntoFuture for Paginate<'a, Record<String>, Context> {
    type Output = laravel::Result<RecordPage<String>>;
    type IntoFuture = Pin<Box<dyn Future<Output = Self::Output> + Send + 'a>>;
    fn into_future(self) -> Self::IntoFuture {
        Box::pin(async move {
            let ListSource::Resource(resource) = self.source else {
                return Err(unsupported());
            };
            let context = self.access;
            self.source_selection(None, None)
                .await?
                .load(
                    resource,
                    context,
                    json!(["resource", resource.slug]),
                    false,
                    None,
                )
                .await
        })
    }
}
