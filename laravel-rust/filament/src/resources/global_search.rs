use std::collections::btree_map::Entry;
use std::collections::{BTreeMap, HashSet};
use std::sync::Arc;
use std::{fmt, mem};

use laravel::auth::Authenticatable;
use laravel::model::Model;
use laravel::url::RouteParam;
use percent_encoding::percent_decode_str;
use serde::Serialize;
use serde_json::{Value, json};
use url::{Url, form_urlencoded};

use super::data_source::title_label;
use super::record_list::scoped_models;
use super::search::ListSearch;
use super::{
    AttributeName, Attributes, DisplayPlan, IntoRequirements, Record, Resource, Rule,
    SelectedField, project,
};
use crate::forms::BoxFuture;
use crate::has_label::option_for;
use crate::panel::origin::PageLocation;
use crate::props::Prop;
use crate::tables::PaginationMode;
use crate::{Context, Page};

/// Without a term, check availability without querying for records.
pub(crate) type Search =
    for<'a> fn(&'a Context, &'a str, Option<&'a str>) -> BoxFuture<'a, Option<Group>>;

#[derive(Serialize)]
pub(crate) struct Group {
    resource: String,
    label: String,
    #[serde(skip)]
    pub(crate) sort: i32,
    pub(crate) results: Vec<Value>,
}

type Resolve<A, K, T> = dyn Fn(&A, &Record<K>) -> T + Send + Sync;

pub struct ResultSetting<A, K, T>(Box<Resolve<A, K, T>>);

impl<A, K, T> fmt::Debug for ResultSetting<A, K, T> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ResultSetting")
            .finish_non_exhaustive()
    }
}

impl<A, K, T, F: Fn(&A, &Record<K>) -> T + Send + Sync + 'static> From<F>
    for ResultSetting<A, K, T>
{
    fn from(callback: F) -> Self {
        Self(Box::new(callback))
    }
}

impl<A, K, T: From<String>> From<String> for ResultSetting<A, K, T> {
    fn from(value: String) -> Self {
        Self(Box::new(move |_, _| value.clone().into()))
    }
}

impl<A, K, T: From<String>> From<&str> for ResultSetting<A, K, T> {
    fn from(value: &str) -> Self {
        value.to_owned().into()
    }
}

type Cases = BTreeMap<&'static str, Arc<crate::Attribute>>;
type Details<A, K> = Box<dyn Fn(&A, &Record<K>, &Cases) -> Vec<(String, Value)> + Send + Sync>;

pub trait IntoDetails<A, K, Kind> {
    fn into_details<M: Model>(self) -> Details<A, K>;
}

impl<A, K, L: Into<String>, N: Into<AttributeName>, I: IntoIterator<Item = (L, N)>>
    IntoDetails<A, K, ()> for I
{
    fn into_details<M: Model>(self) -> Details<A, K> {
        let fields: Vec<(String, AttributeName)> = self
            .into_iter()
            .map(|(label, name)| {
                let field = name.into();
                field
                    .resolve::<M>()
                    .expect("global search detail must belong to the resource model");
                (label.into(), field)
            })
            .collect();
        Box::new(move |_, record, cases| {
            fields
                .iter()
                .filter_map(|(label, field)| {
                    let value = record.attributes.get(field.name)?;
                    let option = cases
                        .get(field.name)
                        .and_then(|case| case.enum_options())
                        .and_then(|options| option_for(options, value));
                    let text = option.map_or_else(
                        || value.clone(),
                        |option| Value::String(option.label().into_owned()),
                    );
                    Some((label.clone(), text))
                })
                .collect()
        })
    }
}

impl<A, K, L, V, I, F> IntoDetails<A, K, (I,)> for F
where
    L: Into<String>,
    V: Into<Value>,
    I: IntoIterator<Item = (L, V)>,
    F: Fn(&A, &Record<K>) -> I + Send + Sync + 'static,
{
    fn into_details<M: Model>(self) -> Details<A, K> {
        Box::new(move |access, record, _| {
            self(access, record)
                .into_iter()
                .map(|(label, value)| (label.into(), value.into()))
                .collect()
        })
    }
}

pub(super) struct Settings<A, K> {
    pub(super) search: Option<Search>,
    attributes: Option<Prop<Vec<AttributeName>>>,
    limit: u64,
    sort: i32,
    split: Option<Arc<Rule<A, bool>>>,
    title: Option<ResultSetting<A, K, String>>,
    details: Option<Details<A, K>>,
    url: Option<ResultSetting<A, K, Option<String>>>,
}

impl<A, K> Default for Settings<A, K> {
    fn default() -> Self {
        Self {
            search: None,
            attributes: None,
            limit: 50,
            sort: 0,
            split: None,
            title: None,
            details: None,
            url: None,
        }
    }
}

impl<M: Model + Serialize + RouteParam, A: Authenticatable> Resource<M, A> {
    /// Includes this resource in global search for authorized, signed-in users.
    #[must_use]
    pub fn globally_searchable(mut self, condition: bool) -> Self {
        self.global_search.search = condition.then_some(|context, slug, term| {
            Box::pin(async move {
                let Some(user) = context.request().user::<A>().await? else {
                    return Ok(None);
                };
                context
                    .resource::<M, A>(slug)?
                    .search_group(context, &user, term)
                    .await
            })
        });
        self
    }

    /// Replaces the default set of searchable attributes with these readable fields.
    #[must_use]
    pub fn globally_searchable_attributes<Kind>(
        mut self,
        attributes: impl IntoRequirements<Kind>,
    ) -> Self {
        self.global_search.attributes = Some(attributes.requirements());
        self
    }

    /// Restores the searchable settings of the resource's attributes.
    #[must_use]
    pub fn without_globally_searchable_attributes(mut self) -> Self {
        self.global_search.attributes = None;
        self
    }

    /// Limits records in the database before checking individual permissions.
    ///
    /// # Panics
    /// Panics if the limit is zero.
    #[must_use]
    pub fn global_search_results_limit(mut self, limit: u64) -> Self {
        assert!(limit > 0, "global search results limit must be positive");
        self.global_search.limit = limit;
        self
    }

    /// Orders this group before groups with higher numbers. Defaults to zero.
    #[must_use]
    pub fn global_search_sort(mut self, sort: i32) -> Self {
        self.global_search.sort = sort;
        self
    }

    /// Restores the default group order.
    #[must_use]
    pub fn without_global_search_sort(self) -> Self {
        self.global_search_sort(0)
    }

    /// Matches each word separately unless disabled.
    #[must_use]
    pub fn split_global_search_terms(mut self, condition: bool) -> Self {
        self.global_search.split = Some(Arc::new(condition.into()));
        self
    }

    /// Overrides the record title with plain text or a callback reading the visible record.
    #[must_use]
    pub fn global_search_result_title(
        mut self,
        title: impl Into<ResultSetting<A, M::Key, String>>,
    ) -> Self {
        self.global_search.title = Some(title.into());
        self
    }

    /// Restores the record title or key.
    #[must_use]
    pub fn without_global_search_result_title(mut self) -> Self {
        self.global_search.title = None;
        self
    }

    /// Shows ordered label and attribute pairs, or label and value pairs from a callback.
    ///
    /// # Panics
    /// Panics for a typed column from a different model.
    #[must_use]
    pub fn global_search_result_details<Kind>(
        mut self,
        details: impl IntoDetails<A, M::Key, Kind>,
    ) -> Self {
        self.global_search.details = Some(details.into_details::<M>());
        self
    }

    /// Overrides the view or edit link. Return `None` to omit the result.
    #[must_use]
    pub fn global_search_result_url(
        mut self,
        url: impl Into<ResultSetting<A, M::Key, Option<String>>>,
    ) -> Self {
        self.global_search.url = Some(url.into());
        self
    }

    /// Restores links to the authorized view or edit page.
    #[must_use]
    pub fn without_global_search_result_url(mut self) -> Self {
        self.global_search.url = None;
        self
    }

    async fn search_group(
        &self,
        context: &Context,
        access: &A,
        term: Option<&str>,
    ) -> laravel::Result<Option<Group>> {
        // A nested resource only searches the parent of the current page, never every parent's records.
        if !self.has_current_parent() || !self.can_view_any(access).await? {
            return Ok(None);
        }
        let settings = &self.global_search;
        let mut search = ListSearch::new(settings.split.clone());
        search.enabled = true;
        search.resolve(access, term, &BTreeMap::new())?;
        let targets = match &settings.attributes {
            Some(attributes) => Some(attributes.resolve(context).await?),
            None => None,
        };
        for target in targets.iter().flatten() {
            target.resolve::<M>()?;
        }
        let (attributes, table) = self.readable_attributes();
        let only = self.list.as_ref().and_then(|list| list.only.as_deref());
        let mut readable = Vec::new();
        Attributes::readable::<M>(attributes, access, only, |attribute| {
            if !table.is_some_and(|table| table.has_aggregate(attribute.field.name)) {
                readable.push((
                    attribute.field,
                    attribute.case.clone(),
                    attribute.searchable.clone(),
                ));
            }
            Ok(())
        })?;
        let mut fields = Vec::new();
        let mut paths = Vec::new();
        for (field, case, rule) in readable {
            if let Some(case) = &case
                && !case
                    .view_authorization_response(None::<&M>)
                    .await?
                    .allowed()
            {
                continue;
            }
            let enabled = match (&targets, rule, &case) {
                (Some(targets), _, _) => targets.iter().any(|target| target.name == field.name),
                (_, Some(rule), _) => (rule.0)(access),
                (_, _, Some(case)) => case.searchable.resolve(context).await?,
                _ => false,
            };
            if enabled {
                search.global.columns.push(field.name);
            }
            if field.name.contains('.') {
                paths.push((field.name, case));
            } else {
                fields.push(SelectedField::new(field)?.with_case(case));
            }
        }
        let mut display = DisplayPlan::global_search(context, self, access, paths.into_iter());
        search
            .global
            .columns
            .retain(|name| !name.contains('.') || display.can_query(name));
        if search.global.is_empty() {
            return Ok(None);
        }
        let mut group = Group {
            resource: self.slug.clone(),
            label: self.title_case_plural_label(),
            sort: settings.sort,
            results: Vec::new(),
        };
        if search.search_words.is_empty() {
            return Ok(Some(group));
        }

        if settings.details.is_some() {
            display.cases.extend(
                fields
                    .iter()
                    .filter_map(|field| Some((field.column.field, field.case.clone()?))),
            );
        }
        group.results = self
            .matching_results(context, access, search, &display, &fields)
            .await?;
        Ok(Some(group))
    }

    async fn matching_results(
        &self,
        context: &Context,
        access: &A,
        mut search: ListSearch<A>,
        display: &DisplayPlan<'_, M>,
        fields: &[SelectedField<M>],
    ) -> laravel::Result<Vec<Value>> {
        let mode = PaginationMode::Simple;
        let (scope, _) = self
            .list_query(access, (None, self.list.as_deref()), mode, context, None)
            .await?;
        let query = scoped_models(&scope, mode)?;
        display.prepare_related(&query, search.global.names().collect())?;
        let models = search
            .apply(query.clone(), access, mode, &mut Vec::new(), Some(display))?
            .order_by(M::META.key.expr().asc())
            .limit(self.global_search.limit)
            .get()
            .await?;
        let key = M::META.key;
        let candidates = models
            .iter()
            .map(|model| key.get(model).clone())
            .collect::<Vec<_>>();
        let columns = mem::take(&mut search.global.columns);
        let mut matches = BTreeMap::new();
        let mut visible = Vec::new();
        let mut records = Vec::new();
        for model in models {
            if !self.can_view(access, &model).await? {
                continue;
            }
            let mut record = project(&model, fields)?;
            SelectedField::hide_denied(fields, &model, &mut record.attributes).await?;
            let readable = columns
                .iter()
                .copied()
                .filter(|name| name.contains('.') || record.attributes.contains_key(*name))
                .collect::<Vec<_>>();
            if readable.is_empty() {
                continue;
            }
            if readable.len() != columns.len() {
                // Recheck every word in SQL once per readable set, never widening the candidate page.
                let keys = match matches.entry(readable) {
                    Entry::Occupied(entry) => entry.into_mut(),
                    Entry::Vacant(entry) => {
                        search.global.columns.clone_from(entry.key());
                        let bounded = query
                            .clone()
                            .filter(key.expr().is_in(candidates.iter().cloned()));
                        let keys = search
                            .apply(bounded, access, mode, &mut Vec::new(), Some(display))?
                            .pluck(key)
                            .await?;
                        entry.insert(keys.into_iter().collect::<HashSet<_>>())
                    }
                };
                if !keys.contains(&record.key) {
                    continue;
                }
            }
            visible.push(model);
            records.push(record);
        }
        display
            .project_related(&visible, &mut records, true, None)
            .await?;
        let mut results = Vec::new();
        for (model, record) in visible.iter().zip(records) {
            if let Some(url) = self.destination(context, access, model, &record).await? {
                results.push(self.search_result(access, &record, &url, &display.cases)?);
            }
        }
        Ok(results)
    }

    fn search_result(
        &self,
        access: &A,
        record: &Record<M::Key>,
        url: &str,
        cases: &Cases,
    ) -> laravel::Result<Value> {
        let title = match &self.global_search.title {
            Some(resolve) => (resolve.0)(access, record),
            None => title_label(
                &record.attributes,
                self.record_title_attribute
                    .as_ref()
                    .map(AttributeName::resolve::<M>)
                    .transpose()?,
                &record.key.to_string(),
            ),
        };
        let mut details = Vec::new();
        if let Some(resolve) = &self.global_search.details {
            for (label, value) in resolve(access, record, cases) {
                let value = match value {
                    Value::String(text) => text,
                    Value::Number(number) => number.to_string(),
                    Value::Bool(flag) => flag.to_string(),
                    _ => continue,
                };
                if !value.trim().is_empty() {
                    details.push(json!({"label": label, "value": value}));
                }
            }
        }
        Ok(json!({"title": title, "url": url, "details": details}))
    }

    fn search_page_key(&self, page: &Page, model: &M, record: &Record<M::Key>) -> Option<String> {
        if page.bind_record.is_none() {
            return Some(record.key.to_string());
        }
        // A default record link must not disclose a key hidden by the resource projection.
        if self.global_search.url.is_none()
            && M::META.route_key != M::META.key.name()
            && !M::META.columns.iter().any(|column| {
                column.name == M::META.route_key && record.attributes.contains_key(column.field)
            })
        {
            return None;
        }
        Some(model.to_route_param())
    }

    async fn destination(
        &self,
        context: &Context,
        access: &A,
        model: &M,
        record: &Record<M::Key>,
    ) -> laravel::Result<Option<String>> {
        let allowed = async |page: &Page, key: &str, query: Option<&str>| {
            if page.bind_record.is_none()
                && page
                    .resource
                    .as_ref()
                    .is_some_and(|resource| resource.name == "edit")
                && !self.can_edit(access, model).await?
            {
                return Ok::<_, laravel::Error>(false);
            }
            let Some((_, bound)) = PageLocation::destination(page, key, query)
                .bind(context)
                .await?
            else {
                return Ok(false);
            };
            Ok(page.bind_record.is_none() || bound.matches_page_record(model)?)
        };
        if let Some(resolve) = &self.global_search.url {
            let Some(url) = (resolve.0)(access, record).filter(|url| !url.trim().is_empty()) else {
                return Ok(None);
            };
            let origin = Url::parse(&context.request().url())?;
            let target = origin.join(&url)?;
            let prefix = context
                .panel
                .current_path(context.request())
                .trim_end_matches('/');
            if origin.origin() == target.origin()
                && let Some(slug) = target
                    .path()
                    .trim_end_matches('/')
                    .strip_prefix(prefix)
                    .and_then(|path| path.strip_prefix('/'))
            {
                let segments = slug
                    .split('/')
                    .map(|part| percent_decode_str(part).decode_utf8_lossy())
                    .collect::<Vec<_>>();
                // Laravel gives static pages priority over a matching record template.
                let page = context
                    .panel
                    .pages
                    .iter()
                    .filter(|page| {
                        page.slug().split('/').count() == segments.len()
                            && page
                                .slug()
                                .split('/')
                                .zip(&segments)
                                .all(|(part, value)| part.starts_with('{') || part == value)
                    })
                    .min_by_key(|page| {
                        page.slug()
                            .split('/')
                            .filter(|part| part.starts_with('{'))
                            .count()
                    });
                if let Some(page) = page {
                    if !stays_under_current_parents(page, &segments) {
                        return Ok(None);
                    }
                    let Some(key) = self.search_page_key(page, model, record) else {
                        return Ok(None);
                    };
                    if let Some(index) = page.slug().split('/').position(|part| part == "{record}")
                        && (segments[index] != key
                            || page
                                .resource
                                .as_ref()
                                .is_none_or(|resource| resource.slug != self.slug))
                    {
                        return Ok(None);
                    }
                    if !allowed(page, &key, target.query()).await? {
                        return Ok(None);
                    }
                }
            }
            return Ok(Some(url));
        }
        for name in ["view", "edit"] {
            if let Some(page) = context.panel.resource_page(&self.slug, name)
                && page.slug().contains("{record}")
                && let Some(key) = self.search_page_key(page, model, record)
                && allowed(page, &key, None).await?
            {
                return self
                    .url()
                    .context(context)
                    .page(name)
                    .record(key)
                    .absolute(false)
                    .build()
                    .map(Some);
            }
        }
        self.record_dialog_url(context, access, model, record).await
    }

    /// Without an accessible record page, the list URL that opens the record's `view`, then
    /// its `edit` dialog.
    async fn record_dialog_url(
        &self,
        context: &Context,
        access: &A,
        model: &M,
        record: &Record<M::Key>,
    ) -> laravel::Result<Option<String>> {
        let Some(index) = context.panel.resource_page(&self.slug, "index") else {
            return Ok(None);
        };
        let key = record.key.to_string();
        for name in ["view", "edit"] {
            if (name == "edit" && !self.can_edit(access, model).await?)
                || !self
                    .table
                    .as_ref()
                    .is_some_and(|(table, _)| table.has_record_dialog(name))
            {
                continue;
            }
            let query = form_urlencoded::Serializer::new(String::new())
                .append_pair("tableAction", name)
                .append_pair("tableActionRecord", &key)
                .finish();
            if PageLocation::destination(index, &key, Some(&query))
                .bind(context)
                .await?
                .is_some()
            {
                return self
                    .url()
                    .context(context)
                    .query("tableAction", name)
                    .query("tableActionRecord", &key)
                    .absolute(false)
                    .build()
                    .map(Some);
            }
        }
        Ok(None)
    }
}

/// Whether a link to `page` stays under the parents that the current page verified.
fn stays_under_current_parents(page: &Page, segments: &[impl AsRef<str>]) -> bool {
    let ancestors = page.resource.as_ref().map(|resource| &resource.ancestors);
    page.slug().split('/').zip(segments).all(|(part, value)| {
        let Some(parameter) = part
            .strip_prefix('{')
            .and_then(|part| part.strip_suffix('}'))
            .filter(|parameter| *parameter != "record")
        else {
            return true;
        };
        ancestors
            .and_then(|ancestors| super::parent::current_route_key(ancestors, parameter))
            .as_deref()
            == Some(value.as_ref())
    })
}
