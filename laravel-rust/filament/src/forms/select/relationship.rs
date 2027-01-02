mod record_select;

use std::any::{Any, TypeId};
use std::collections::HashSet;
use std::fmt;
use std::future::Future;
use std::sync::Arc;

use laravel::auth::Access;
use laravel::db::{self, Builder, col};
use laravel::model::{AnyRelation, Column, ManyToMany, Model, Relation};
use laravel::stream::TryStreamExt;
use laravel::validation::InvalidInput;
use laravel_core::lang;
use serde_json::{Map, Value};

use super::{
    CallbackFuture, Context, MAX_LABELS, OptionDisabling, Prop, SearchFn, Select, SelectOption,
    SelectOptionLabel, SelectOptionPage, SelectSearch,
};
use crate::actions::pivot_attributes::{pivot_values, valid_pivot_column};
use crate::context::PersistenceMode;
use crate::models::PivotKeys;
use crate::persistence::{ModelPersistence, model::ActionForm};
use crate::props::default_label;
use crate::resources::{AttributeName, attribute_value};
use crate::tree::lock;
pub(crate) use record_select::RecordSelect;

impl From<&str> for Prop<AttributeName<String>> {
    fn from(name: &str) -> Self {
        Self::fixed(name.into())
    }
}

impl From<String> for Prop<AttributeName<String>> {
    fn from(name: String) -> Self {
        Self::fixed(name.into())
    }
}

impl<M: Model, T: 'static> From<Column<M, T>> for Prop<AttributeName<String>> {
    fn from(column: Column<M, T>) -> Self {
        Self::fixed(column.into())
    }
}

impl<T: Into<AttributeName<String>>, const N: usize> From<[T; N]> for SelectSearch {
    fn from(columns: [T; N]) -> Self {
        Self::from(Vec::from(columns))
    }
}

impl<T: Into<AttributeName<String>>> From<Vec<T>> for SelectSearch {
    fn from(columns: Vec<T>) -> Self {
        Self {
            enabled: true.into(),
            columns: columns.into_iter().map(Into::into).collect(),
        }
    }
}

type Callback = Arc<dyn Any + Send + Sync>;
type Authorize<N> = Arc<dyn Fn(Context, N) -> CallbackFuture<Access> + Send + Sync>;
type Label<N> = Arc<dyn Fn(Context, N) -> CallbackFuture<SelectOptionLabel> + Send + Sync>;
type Modify<N> =
    Arc<dyn Fn(Context, Builder<N>, Option<String>) -> CallbackFuture<Builder<N>> + Send + Sync>;
type Fetch =
    Arc<dyn Fn(Association, Context, Request) -> CallbackFuture<Vec<SelectOption>> + Send + Sync>;
type SyncPivot =
    Arc<dyn Fn(Context, Vec<Value>, Vec<Value>, Value) -> CallbackFuture<()> + Send + Sync>;
type Manage = fn(
    Arc<Select>,
    Context,
    Arc<ActionForm>,
    Option<String>,
    Option<Map<String, Value>>,
) -> CallbackFuture<Value>;

#[derive(Clone, Default)]
pub(in crate::forms) struct Settings {
    binding: Option<Binding>,
    change: Option<record_select::Change>,
    authorize: Option<Callback>,
    label: Option<Callback>,
    description: Option<Callback>,
    modify: Option<Callback>,
    ignore: bool,
    preload: Option<Prop<bool>>,
    insensitive: Option<Prop<bool>>,
    pivot: Option<Prop<Value>>,
    pub(super) columns: Vec<AttributeName<String>>,
    pub(in crate::forms) custom_options: bool,
    filter: Option<FilterChoices>,
}

/// The key of a select filter's option for records without a related record.
pub(crate) const EMPTY_RELATIONSHIP_OPTION_KEY: &str = "__empty";

/// A table filter's choices. They only read the relationship, so the filtered model needn't be
/// the form's subject, and a single or multiple choice may use either kind of relationship.
#[derive(Clone)]
struct FilterChoices {
    empty_option: Option<Prop<String>>,
}

#[derive(Clone)]
struct Binding {
    name: &'static str,
    title: Option<Prop<AttributeName<String>>>,
    same_connection: bool,
    foreign: Option<&'static str>,
    owner_key: fn(&Context) -> laravel::Result<Value>,
    fetch: Fetch,
    manage: Manage,
    sync: Option<SyncPivot>,
    check: fn(&Settings) -> bool,
}

/// Which field owns an association, for its messages and limits.
#[derive(Clone, Copy)]
enum Kind {
    Select,
    /// A checkbox list, which lists every authorized option at once unless other options
    /// replace them.
    CheckboxList {
        lists_options: bool,
    },
}

enum Request {
    Page {
        search: Option<String>,
        skip: u64,
        limit: u64,
    },
    Selected(Vec<String>),
    Linked,
}

impl Select {
    /// Uses the related key for ordering and searching. Requires `get_option_label_from_record_using()`.
    #[must_use]
    pub fn relationship_without_title<M: Model, N: Model, R>(self, relation: R) -> Self
    where
        R: Relation<M, Related = N>,
    {
        self.bind_relationship(relation, None)
    }

    /// Uses an existing belongs-to or belongs-to-many relationship for this field's choices.
    #[must_use]
    pub fn relationship<M: Model, N: Model, R>(
        self,
        relation: R,
        title: impl Into<Prop<AttributeName<String>>>,
    ) -> Self
    where
        R: Relation<M, Related = N>,
    {
        self.bind_relationship(relation, Some(title.into()))
    }

    fn bind_relationship<M: Model, N: Model, R>(
        mut self,
        relation: R,
        title: Option<Prop<AttributeName<String>>>,
    ) -> Self
    where
        R: Relation<M, Related = N>,
    {
        let many = self.relationship.bind(relation, title);
        if !self.explicit_multiple {
            self.multiple = Prop::fixed(many);
        }
        self.relationship.ignore = false;
        self.boolean_labels = None;
        self.options = Prop::fixed(Vec::new());
        self.search = None;
        self.get_option_labels = None;
        self
    }

    /// Decides whether the related record may be shown, selected or detached.
    #[must_use]
    pub fn authorize_option_using<N: Model, F, Fut, A>(mut self, authorize: F) -> Self
    where
        F: Fn(Context, N) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<A>> + Send + 'static,
        A: Into<Access>,
    {
        self.relationship.authorize(authorize);
        self
    }

    /// Removes the `authorize_option_using()` restriction.
    #[must_use]
    pub fn without_authorize_option_using(mut self) -> Self {
        self.relationship.without_authorize();
        self
    }

    /// Whether `authorize_option_using()` restricts the related records.
    pub(crate) fn restricts_options(&self) -> bool {
        self.relationship.authorize.is_some()
    }

    /// Builds the label from a related record instead of the title column.
    #[must_use]
    pub fn get_option_label_from_record_using<N: Model, F, Fut, L>(mut self, label: F) -> Self
    where
        F: Fn(Context, N) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<L>> + Send + 'static,
        L: Into<SelectOptionLabel>,
    {
        self.relationship.label(label);
        self
    }

    /// Restores the relationship's title column as the label.
    #[must_use]
    pub fn without_get_option_label_from_record_using(mut self) -> Self {
        self.relationship.without_label();
        self
    }

    /// Changes the scoped query for choices, selected labels and persistence.
    #[must_use]
    pub fn relationship_modify_query_using<N: Model, F, Fut>(mut self, modify: F) -> Self
    where
        F: Fn(Context, Builder<N>, Option<String>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Builder<N>>> + Send + 'static,
    {
        self.relationship.modify(modify);
        self
    }

    /// Excludes the current record from a self-referencing relationship.
    #[must_use]
    pub fn relationship_ignore_record(mut self, ignore: bool) -> Self {
        self.relationship.ignore = ignore;
        self
    }

    /// Loads the first page of searchable options before the user types.
    #[must_use]
    pub fn preload(mut self, preload: impl Into<Prop<bool>>) -> Self {
        self.relationship.preload = Some(preload.into());
        self
    }

    /// Uses case-insensitive matching by default. Pass `false` for the database's `LIKE` behavior.
    #[must_use]
    pub fn force_search_case_insensitive(mut self, insensitive: impl Into<Prop<bool>>) -> Self {
        self.relationship.insensitive = Some(insensitive.into());
        self
    }

    /// Sets extra pivot columns on new and retained links.
    #[must_use]
    pub fn pivot_data(mut self, data: impl Into<Prop<Value>>) -> Self {
        self.relationship.pivot(data.into());
        self
    }

    /// Reads the relationship's choices for a table filter, leading with an option labelled
    /// `empty_option` for records without a related record.
    pub(crate) fn filter_relationship(mut self, empty_option: Option<Prop<String>>) -> Self {
        self.relationship.filter = Some(FilterChoices { empty_option });
        self
    }

    /// The association a custom field can assign to its `FieldBase`.
    #[must_use]
    pub fn association(&self) -> Option<Association> {
        let binding = self.relationship.binding.clone()?;
        Some(Association(Arc::new(Options {
            binding,
            settings: (*self.relationship).clone(),
            kind: Kind::Select,
            multiple: self.multiple.clone(),
            searchable: if self.explicit_searchable {
                self.searchable.clone()
            } else {
                self.multiple.clone()
            },
            limit: self.options_limit.clone(),
            disabling: self.disabling.clone(),
            name: self.field.name.clone(),
        })))
    }

    pub(super) fn configure_relationship(&mut self) {
        let Some(association) = self.association() else {
            return;
        };
        self.searchable = association.0.searchable.clone();
        if !self.field.has_explicit_label {
            self.field.label = default_label(association.0.binding.name).into();
        }
        if !self.relationship.custom_options {
            let source = association.clone();
            self.options = Prop::fixed(Vec::new());
            self.search = Some(SearchFn::Paginated(Arc::new(
                move |context, search, page, per_page| {
                    let source = source.clone();
                    Box::pin(async move { source.page(&context, search, page, per_page).await })
                },
            )));
        }
        // A local list labels and validates its own options; saving still authorizes each
        // related record.
        if self.search.is_some() {
            self.get_option_labels.get_or_insert_with(|| {
                let source = association.clone();
                Arc::new(move |context, values| source.fetch(&context, Request::Selected(values)))
            });
        }
        // A filter's choices don't persist.
        if self.relationship.change.is_none() && self.relationship.filter.is_none() {
            self.field.association = Some(association);
        }
    }
}

/// A field's link to related records. Assign [`Select::association()`] to a custom field's base.
#[derive(Clone)]
pub struct Association(Arc<Options>);

#[derive(Eq, Hash, PartialEq)]
pub(crate) struct SelectionKey {
    form: Option<Arc<str>>,
    owner: TypeId,
    key: Value,
    relationship: &'static str,
    field: String,
}

struct Options {
    binding: Binding,
    settings: Settings,
    kind: Kind,
    name: String,
    multiple: Prop<bool>,
    searchable: Prop<bool>,
    limit: Prop<u32>,
    disabling: OptionDisabling,
}

impl fmt::Debug for Association {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_tuple("Association")
            .field(&self.0.binding.name)
            .finish()
    }
}

impl Association {
    pub(super) fn manage(&self) -> Manage {
        self.0.binding.manage
    }

    pub(super) async fn eligible_key(
        &self,
        context: &Context,
        value: &str,
    ) -> laravel::Result<Option<Value>> {
        Ok(self
            .option_labels(context, &[value])
            .await?
            .into_iter()
            .find(|option| !option.disabled && option.value == value)
            .map(|option| option.key))
    }

    /// Returns a page of authorized choices, starting at 1, sized by `options_limit()`. Without a
    /// search, a searchable select returns no choices unless it preloads them.
    ///
    /// # Errors
    /// Returns an error for an invalid binding or if a query or callback fails.
    pub async fn options_page(
        &self,
        context: &Context,
        search: Option<String>,
        page: u64,
    ) -> laravel::Result<SelectOptionPage> {
        let per_page = u64::from(self.0.limit.resolve(context).await?);
        let mut results = self.page(context, search, page, per_page).await?;
        results.options = self
            .0
            .disabling
            .apply(context, &self.0.name, results.options)
            .await?;
        Ok(results)
    }

    async fn page(
        &self,
        context: &Context,
        search: Option<String>,
        page: u64,
        per_page: u64,
    ) -> laravel::Result<SelectOptionPage> {
        let search = search.filter(|term| !term.is_empty());
        if search.is_none()
            && self.0.searchable.resolve(context).await?
            && !match &self.0.settings.preload {
                Some(setting) => setting.resolve(context).await?,
                None => false,
            }
        {
            return Ok(SelectOptionPage::new(Vec::<SelectOption>::new(), false));
        }
        if per_page == 0 || page == 0 {
            return Err(laravel::Error::msg(
                "options_limit() and the page must be positive",
            ));
        }
        // A filter's empty option leads the first page when it matches the search.
        let empty = match self.empty_option(context).await? {
            Some(label)
                if search
                    .as_ref()
                    .is_none_or(|search| label.to_lowercase().contains(&search.to_lowercase())) =>
            {
                Some(label)
            }
            _ => None,
        };
        let skip = (page - 1).saturating_mul(per_page);
        let (skip, per_page) = match (&empty, page) {
            (None, _) => (skip, per_page),
            (Some(_), 1) => (0, per_page - 1),
            (Some(_), _) => (skip - 1, per_page),
        };
        // Pages count only authorized options, so a later page rechecks the records before it.
        let mut options = self
            .fetch(
                context,
                Request::Page {
                    search,
                    skip,
                    limit: per_page + 1,
                },
            )
            .await?;
        let has_more = options.len() as u64 > per_page;
        options.truncate(usize::try_from(per_page).unwrap_or(usize::MAX));
        if let Some(label) = empty
            && page == 1
        {
            options.insert(0, SelectOption::new(EMPTY_RELATIONSHIP_OPTION_KEY, label));
        }
        Ok(SelectOptionPage::new(options, has_more))
    }

    async fn empty_option(&self, context: &Context) -> laravel::Result<Option<String>> {
        match self
            .0
            .settings
            .filter
            .as_ref()
            .and_then(|filter| filter.empty_option.as_ref())
        {
            Some(label) => Ok(Some(label.resolve(context).await?)),
            None => Ok(None),
        }
    }

    /// Looks up authorized choices for up to 100 distinct selected values in one query.
    ///
    /// # Errors
    /// Returns an error for an invalid binding or if a query or callback fails.
    pub async fn option_labels(
        &self,
        context: &Context,
        values: &[&str],
    ) -> laravel::Result<Vec<SelectOption>> {
        let values = super::first_unique_values(values.to_vec())
            .into_iter()
            .map(str::to_owned)
            .collect();
        self.choices(context, Request::Selected(values)).await
    }

    async fn choices(
        &self,
        context: &Context,
        request: Request,
    ) -> laravel::Result<Vec<SelectOption>> {
        let options = self.fetch(context, request).await?;
        self.0.disabling.apply(context, &self.0.name, options).await
    }

    pub(crate) fn problems(&self) -> Vec<String> {
        let options = &self.0;
        let binding = &options.binding;
        let checkbox_list = matches!(options.kind, Kind::CheckboxList { .. });
        let mut problems = Vec::new();
        if binding.title.is_none() && options.settings.label.is_none() {
            problems.push(
                "relationship_without_title() requires get_option_label_from_record_using()"
                    .to_owned(),
            );
        }
        if !(binding.check)(&options.settings) {
            problems.push("relationship callbacks must use the related model".to_owned());
        }
        if options.settings.change.is_some() {
            return problems;
        }
        if options.settings.filter.is_some() {
            if binding.foreign.is_none() && binding.sync.is_none() {
                problems.push(
                    "a select filter requires a belongs_to or belongs_to_many relationship"
                        .to_owned(),
                );
            }
            return problems;
        }
        if checkbox_list {
            if binding.sync.is_none() {
                problems.push("a checkbox list requires a belongs_to_many relationship".to_owned());
            }
            return problems;
        }
        if binding.foreign.is_none() && binding.sync.is_none()
            || options
                .multiple
                .value()
                .is_some_and(|multiple| *multiple != binding.sync.is_some())
        {
            problems.push(
                "a select requires belongs_to or, with multiple(true), belongs_to_many".to_owned(),
            );
        }
        problems
    }

    fn fetch(&self, context: &Context, request: Request) -> CallbackFuture<Vec<SelectOption>> {
        let isolated = context.with_state(context.state().snapshot());
        // Only a filter offers the empty option. A form select treats the key as a missing record.
        if let Request::Selected(values) = &request
            && self.0.settings.filter.is_some()
            && values
                .iter()
                .any(|value| value == EMPTY_RELATIONSHIP_OPTION_KEY)
        {
            let source = self.clone();
            let values: Vec<_> = values
                .iter()
                .filter(|value| *value != EMPTY_RELATIONSHIP_OPTION_KEY)
                .cloned()
                .collect();
            return Box::pin(async move {
                let mut options = if values.is_empty() {
                    Vec::new()
                } else {
                    (source.0.binding.fetch)(
                        source.clone(),
                        isolated.clone(),
                        Request::Selected(values),
                    )
                    .await?
                };
                if let Some(label) = source.empty_option(&isolated).await? {
                    options.insert(0, SelectOption::new(EMPTY_RELATIONSHIP_OPTION_KEY, label));
                }
                Ok(options)
            });
        }
        (self.0.binding.fetch)(self.clone(), isolated, request)
    }

    pub(crate) fn foreign(&self) -> Option<&'static str> {
        self.0.binding.foreign
    }

    pub(crate) fn check_connection(&self) -> laravel::Result<()> {
        if !self.0.binding.same_connection {
            return Err(laravel::Error::msg(
                "associations must use the parent connection",
            ));
        }
        Ok(())
    }

    /// The translation key of the helper text that explains a null selection.
    pub(crate) fn limit_message(&self) -> &'static str {
        if self.lists_options() {
            "filament-forms::components.checkbox_list.relationship_limit_message"
        } else {
            "filament-forms::components.select.relationship_limit_message"
        }
    }

    /// Whether the field lists every authorized option at once.
    pub(in crate::forms) fn lists_options(&self) -> bool {
        matches!(
            self.0.kind,
            Kind::CheckboxList {
                lists_options: true
            }
        )
    }

    /// Every authorized choice, in order and loaded at once, or `None` when more match than a
    /// field can list.
    pub(in crate::forms) async fn listed_options(
        &self,
        context: &Context,
    ) -> laravel::Result<Option<Vec<SelectOption>>> {
        let subject = context
            .subject_instance()
            .map_or(0, |instance| Arc::as_ptr(&instance).cast::<()>() as usize);
        let key = (
            Arc::as_ptr(&self.0) as usize,
            [
                context.container().as_str(),
                &self.0.name,
                &subject.to_string(),
            ]
            .join("\0"),
        );
        context
            .memo()
            .remember(key, context.state(), || async {
                let request = Request::Page {
                    search: None,
                    skip: 0,
                    limit: MAX_LABELS as u64 + 1,
                };
                let options = self.fetch(context, request).await?;
                Ok((options.len() <= MAX_LABELS).then_some(options))
            })
            .await
    }

    /// A missing selection isn't an existing pivot. A null selection exceeds the editable
    /// limit and must never be treated as a partial list of links. Above the limit, a checkbox
    /// list can't show every option it would save, so it edits none of them.
    pub(crate) async fn persisted_selection(
        &self,
        context: &Context,
    ) -> laravel::Result<Option<Arc<Value>>> {
        if self.lists_options() && self.listed_options(context).await?.is_none() {
            return Ok(Some(Arc::new(Value::Null)));
        }
        if self.0.binding.sync.is_none()
            || context.persistence == PersistenceMode::None
            || !context.has_subject()
        {
            return Ok(None);
        }
        let key = SelectionKey {
            form: context.form_key.clone(),
            owner: context.subject_type().expect("existing pivot owner"),
            key: (self.0.binding.owner_key)(context)?,
            relationship: self.0.binding.name,
            field: self.0.name.clone(),
        };
        let selections = &context.memo().selections;
        if let Some(value) = lock(selections).get(&key) {
            return Ok(Some(Arc::clone(value)));
        }

        let value = Arc::new(self.linked_value(context).await?);
        lock(selections).insert(key, Arc::clone(&value));
        Ok(Some(value))
    }

    pub(crate) async fn read(&self, context: &Context) -> laravel::Result<Option<Value>> {
        if context.subject_instance().is_none() {
            return Ok(None);
        }
        if let Some(selection) = self.persisted_selection(context).await? {
            return Ok(Some((*selection).clone()));
        }
        self.linked_value(context).await.map(Some)
    }

    /// Preserve the null marker for conflict detection, but pass a list to fill callbacks.
    pub(crate) fn fill_value(&self, value: Value) -> Value {
        if self.foreign().is_none() && value.is_null() {
            Value::Array(Vec::new())
        } else {
            value
        }
    }

    pub(crate) async fn linked_value(&self, context: &Context) -> laravel::Result<Value> {
        let options = self.fetch(context, Request::Linked).await?;
        let mut keys = options.into_iter().map(|option| option.key);
        Ok(if self.foreign().is_some() {
            keys.next().unwrap_or_default()
        } else if keys.len() > MAX_LABELS {
            Value::Null
        } else {
            Value::Array(keys.collect())
        })
    }

    pub(crate) async fn authorized(
        &self,
        context: &Context,
        path: &str,
        value: &Value,
    ) -> laravel::Result<Vec<Value>> {
        let invalid = || {
            InvalidInput::new().with(
                path,
                lang::replace(
                    &lang::translate("The selected :attribute is invalid."),
                    &[("attribute", lang::translate("option").into_owned())],
                ),
            )
        };
        let values = match value {
            Value::Null => return Ok(Vec::new()),
            Value::Array(items) if self.foreign().is_none() && items.len() <= MAX_LABELS => {
                items.as_slice()
            }
            _ if self.foreign().is_some() => std::slice::from_ref(value),
            _ => return Err(invalid().into()),
        };
        let mut requested = Vec::new();
        for item in values {
            let key = match item {
                Value::String(text) if !text.is_empty() => text.clone(),
                Value::Number(number) if number.is_i64() || number.is_u64() => number.to_string(),
                _ => return Err(invalid().into()),
            };
            if requested.contains(&key) {
                return Err(invalid().into());
            }
            requested.push(key);
        }
        if requested.is_empty() {
            return Ok(Vec::new());
        }
        let options = self
            .choices(context, Request::Selected(requested.clone()))
            .await?;
        requested
            .iter()
            .map(|key| {
                options
                    .iter()
                    .find(|option| !option.disabled && &option.value == key)
                    .map(|option| option.key.clone())
                    .ok_or_else(|| invalid().into())
            })
            .collect()
    }

    pub(crate) async fn sync(
        &self,
        context: &Context,
        path: &str,
        value: &Value,
    ) -> laravel::Result<()> {
        // The parent save can add links. Never reuse the draft's selection for this write.
        let Value::Array(linked) = self.linked_value(context).await? else {
            return Ok(());
        };
        let selected = self.authorized(context, path, value).await?;
        let data = match &self.0.settings.pivot {
            Some(data) => data.resolve(context).await?,
            None => Value::Object(Map::new()),
        };
        self.0.binding.sync.as_ref().expect("pivot relationship")(
            context.clone(),
            linked,
            selected,
            data,
        )
        .await
    }
}

fn is_blank(label: &SelectOptionLabel) -> bool {
    match label {
        SelectOptionLabel::Text(text) => text.trim().is_empty(),
        SelectOptionLabel::Html(html) => html.as_str().trim().is_empty(),
    }
}

fn record_label<N: Model, F, Fut, L>(label: F) -> Callback
where
    F: Fn(Context, N) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<L>> + Send + 'static,
    L: Into<SelectOptionLabel>,
{
    let callback: Label<N> = Arc::new(move |context, record| {
        let result = label(context, record);
        Box::pin(async move { result.await.map(Into::into) })
    });
    Arc::new(callback)
}

fn column<N: Model>(name: &AttributeName<String>) -> laravel::Result<&'static str> {
    let name = name.resolve::<N>()?;
    N::META
        .columns
        .iter()
        .find(|field| field.field == name)
        .map(|field| field.name)
        .ok_or_else(|| laravel::Error::msg("unknown relationship option column"))
}

impl Settings {
    /// Binds the relationship, replacing an earlier one with its query modifier, and returns
    /// whether it's many-to-many.
    pub(in crate::forms) fn bind<M: Model, N: Model, R>(
        &mut self,
        relation: R,
        title: Option<Prop<AttributeName<String>>>,
    ) -> bool
    where
        R: Relation<M, Related = N>,
    {
        let native = relation.__relation();
        let name = native.name().rsplit("::").next().unwrap_or_default();
        let foreign = native.parent_setter().and_then(|_| {
            M::META
                .columns
                .iter()
                .find(|column| column.relations.contains(&name))
                .map(|column| column.name)
        });
        let sync = native
            .join_table()
            .filter(|table| table.morph.is_none())
            .map(|_| {
                Arc::new(
                    move |context, linked, selected, data| -> CallbackFuture<()> {
                        Box::pin(sync_pivot(context, native, linked, selected, data))
                    },
                ) as SyncPivot
            });
        let many = sync.is_some();
        self.binding = Some(Binding {
            name,
            title,
            foreign,
            sync,
            same_connection: M::META.connection == N::META.connection,
            owner_key: |context| {
                let record = context.subject::<M>()?.expect("existing pivot owner");
                Ok(serde_json::to_value(M::META.key.get(&record))?)
            },
            fetch: Arc::new(move |options, context, request| {
                Box::pin(fetch::<M, N, R>(options, context, relation, request))
            }),
            manage: |select, context, schema, value, data| {
                Box::pin(manage::<N>(select, context, schema, value, data))
            },
            check: |settings| {
                settings
                    .authorize
                    .as_ref()
                    .is_none_or(|f| f.is::<Authorize<N>>())
                    && settings.label.as_ref().is_none_or(|f| f.is::<Label<N>>())
                    && settings
                        .description
                        .as_ref()
                        .is_none_or(|f| f.is::<Label<N>>())
                    && settings.modify.as_ref().is_none_or(|f| f.is::<Modify<N>>())
            },
        });
        self.custom_options = false;
        self.modify = None;
        many
    }

    pub(in crate::forms) fn has_binding(&self) -> bool {
        self.binding.is_some()
    }

    /// The relationship's name, such as `roles`, for the field's default label.
    pub(in crate::forms) fn name(&self) -> Option<&'static str> {
        self.binding.as_ref().map(|binding| binding.name)
    }

    pub(in crate::forms) fn authorize<N: Model, F, Fut, A>(&mut self, authorize: F)
    where
        F: Fn(Context, N) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<A>> + Send + 'static,
        A: Into<Access>,
    {
        let callback: Authorize<N> = Arc::new(move |context, record| {
            let result = authorize(context, record);
            Box::pin(async move { result.await.map(Into::into) })
        });
        self.authorize = Some(Arc::new(callback));
    }

    pub(in crate::forms) fn without_authorize(&mut self) {
        self.authorize = None;
    }

    pub(in crate::forms) fn label<N: Model, F, Fut, L>(&mut self, label: F)
    where
        F: Fn(Context, N) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<L>> + Send + 'static,
        L: Into<SelectOptionLabel>,
    {
        self.label = Some(record_label(label));
    }

    pub(in crate::forms) fn without_label(&mut self) {
        self.label = None;
    }

    pub(in crate::forms) fn description<N: Model, F, Fut, L>(&mut self, description: F)
    where
        F: Fn(Context, N) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<L>> + Send + 'static,
        L: Into<SelectOptionLabel>,
    {
        self.description = Some(record_label(description));
    }

    pub(in crate::forms) fn without_description(&mut self) {
        self.description = None;
    }

    pub(in crate::forms) fn modify<N: Model, F, Fut>(&mut self, modify: F)
    where
        F: Fn(Context, Builder<N>, Option<String>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Builder<N>>> + Send + 'static,
    {
        let callback: Modify<N> =
            Arc::new(move |context, query, search| Box::pin(modify(context, query, search)));
        self.modify = Some(Arc::new(callback));
    }

    pub(in crate::forms) fn pivot(&mut self, data: Prop<Value>) {
        self.pivot = Some(data);
    }

    /// The association of a checkbox list, which lists every authorized option at once unless
    /// other options replace them.
    pub(in crate::forms) fn checkbox_list_association(
        &self,
        name: &str,
        disabling: &OptionDisabling,
    ) -> Option<Association> {
        Some(Association(Arc::new(Options {
            binding: self.binding.clone()?,
            settings: self.clone(),
            kind: Kind::CheckboxList {
                lists_options: !self.custom_options,
            },
            multiple: Prop::fixed(true),
            searchable: Prop::fixed(false),
            limit: Prop::fixed(u32::try_from(MAX_LABELS).unwrap_or(u32::MAX)),
            disabling: disabling.clone(),
            name: name.to_owned(),
        })))
    }

    pub(in crate::forms) fn requires_relationship(&self) -> bool {
        let enabled = |setting: &Option<Prop<bool>>| {
            setting
                .as_ref()
                .is_some_and(|value| value.value() != Some(&false))
        };
        self.binding.is_none()
            && (self.authorize.is_some()
                || self.label.is_some()
                || self.description.is_some()
                || self.modify.is_some()
                || self.ignore
                || enabled(&self.preload)
                || enabled(&self.insensitive)
                || self.pivot.is_some()
                || !self.columns.is_empty())
    }

    async fn search<N: Model>(
        &self,
        context: &Context,
        query: Builder<N>,
        title: &'static str,
        search: &str,
    ) -> laravel::Result<Builder<N>> {
        let insensitive = match &self.insensitive {
            Some(setting) => setting.resolve(context).await?,
            None => true,
        };
        let postgres_like = !insensitive
            && N::META
                .connection
                .map_or_else(db::default_connection, db::connection)?
                .driver()
                == db::Driver::Postgres;
        let mut columns = self
            .columns
            .iter()
            .map(column::<N>)
            .collect::<laravel::Result<Vec<_>>>()?;
        if columns.is_empty() {
            columns.push(title);
        }
        let condition = columns
            .into_iter()
            .map(|name| {
                let expression = col(format!("{}.{name}", N::META.table));
                let pattern = format!("%{search}%");
                if postgres_like {
                    expression.like_case_sensitive(pattern)
                } else {
                    expression.like(pattern)
                }
            })
            .reduce(|left, right| left | right)
            .expect("search columns");
        Ok(query.filter(condition))
    }
}

// Apply a modifier's offset and limit before narrowing the choices to requested or linked
// keys. MySQL requires a derived table around a limited query used in `IN`.
fn within_choices<N: Model>(query: Builder<N>) -> Builder<N> {
    let key = N::META.key;
    #[expect(
        clippy::disallowed_methods,
        reason = "the derived table contains only keys of the scoped choices"
    )]
    let choices =
        db::table(db::sub(query.clone().select_column(key), "choices")).select([key.name()]);
    query
        .without_offset()
        .without_limit()
        .filter(key.expr().is_in(choices))
}

fn selected_keys<N: Model>(values: Vec<String>) -> Vec<N::Key> {
    values
        .into_iter()
        .filter_map(|text| {
            serde_json::from_value(Value::String(text.clone()))
                .or_else(|_| serde_json::from_str(&text))
                .ok()
        })
        .collect()
}

pub(super) async fn choices_query<M: Model, N: Model>(
    association: &Association,
    context: &Context,
    native: &'static dyn AnyRelation<M, N>,
    search: Option<String>,
) -> laravel::Result<(Builder<N>, &'static str)> {
    let options = &association.0;
    let settings = &options.settings;
    if settings.filter.is_none()
        && (context.subject_type() != Some(TypeId::of::<M>())
            || options.multiple.resolve(context).await? != options.binding.sync.is_some())
    {
        return Err(laravel::Error::msg(
            "the relationship does not match the model subject or multiple setting",
        ));
    }
    let title = match &options.binding.title {
        Some(title) => column::<N>(&title.resolve(context).await?)?,
        None => N::META.key.name(),
    };
    let key = N::META.key;
    let mut query = context.new_query::<N>()?;
    if let Some(condition) = native.condition() {
        query = query.filter(condition);
    }
    if let Some(modify) = &settings.modify {
        let modify = modify
            .downcast_ref::<Modify<N>>()
            .expect("checked callback");
        let connection = N::META
            .connection
            .map_or_else(|| db::manager().default_connection_name(), str::to_owned);
        query = context.scope_query(
            modify(context.clone(), query, search)
                .await?
                .connection(connection),
        )?;
        if let Some(condition) = native.condition() {
            query = query.filter(condition);
        }
    }
    if settings.ignore
        && TypeId::of::<M>() == TypeId::of::<N>()
        && let Some(record) = context.subject::<M>()?
    {
        query = query.filter(key.expr().ne(M::META.key.get(&record).clone()));
    }
    query = query
        .order_by(col(format!("{}.{title}", N::META.table)).asc())
        .order_by(key.expr().asc());
    Ok((query, title))
}

async fn fetch<M: Model, N: Model, R>(
    association: Association,
    context: Context,
    relation: R,
    request: Request,
) -> laravel::Result<Vec<SelectOption>>
where
    R: Relation<M, Related = N>,
{
    let settings = &association.0.settings;
    if let Some(problem) = association.problems().first() {
        return Err(laravel::Error::msg(problem.clone()));
    }
    if let Some(change) = &settings.change {
        return change
            .options(&association, &context, relation.__relation(), request)
            .await;
    }
    let (search, skip, limit) = match &request {
        Request::Page {
            search,
            skip,
            limit,
        } => (search.clone(), *skip, Some(*limit)),
        Request::Linked if association.0.binding.sync.is_some() => {
            (None, 0, Some(MAX_LABELS as u64 + 1))
        }
        _ => (None, 0, None),
    };
    let native = relation.__relation();
    let key = N::META.key;
    let (mut query, title) = choices_query(&association, &context, native, search.clone()).await?;
    if settings.modify.is_some() && !matches!(request, Request::Page { search: None, .. }) {
        query = within_choices(query);
    }
    let linked = matches!(request, Request::Linked);
    match request {
        Request::Selected(values) => {
            let keys = selected_keys::<N>(values);
            if keys.is_empty() {
                return Ok(Vec::new());
            }
            query = query.filter(key.expr().is_in(keys));
        }
        Request::Linked => {
            let Some(parent) = context.subject::<M>()? else {
                return Ok(Vec::new());
            };
            #[expect(
                clippy::disallowed_methods,
                reason = "apply the tenant scope to the native parent-constrained membership query immediately"
            )]
            let membership = context
                .scope_query(native.query(&parent))?
                .select_column(key);
            query = query
                .filter(key.expr().is_in(membership))
                .unordered()
                .order_by(key.expr().asc());
        }
        Request::Page { .. } => {
            if let Some(search) = search {
                query = settings.search(&context, query, title, &search).await?;
            }
        }
    }
    collect_options(query, &context, settings, title, linked, skip, limit).await
}

async fn collect_options<N: Model>(
    query: Builder<N>,
    context: &Context,
    settings: &Settings,
    title: &str,
    linked: bool,
    mut skip: u64,
    limit: Option<u64>,
) -> laravel::Result<Vec<SelectOption>> {
    let field = N::META
        .columns
        .iter()
        .find(|field| field.name == title)
        .expect("title column");
    let filter = if let Some(display) = context.view_display()
        && let Some(binding) = &settings.binding
        && binding.sync.is_some()
    {
        let key = AttributeName::<&str>::from(N::META.key);
        let Some(filter) = display
            .0
            .option_filter(context, binding.name, key.name, field.field)
            .await?
        else {
            return Ok(Vec::new());
        };
        Some(filter)
    } else {
        None
    };
    let authorize = settings.authorize.as_ref().map(|f| {
        f.downcast_ref::<Authorize<N>>()
            .expect("checked authorization")
    });
    let mut results = Vec::new();
    let mut seen = HashSet::new();
    let mut pages = query.chunk(limit.unwrap_or(500));
    while let Some(records) = pages.try_next().await? {
        for record in records {
            // A joined or unioned modifier can return a record more than once.
            if !seen.insert(N::META.key.get(&record).clone()) {
                continue;
            }
            if let Some(authorize) = authorize
                && !authorize(context.clone(), record.clone()).await?.allowed()
            {
                continue;
            }
            if let Some(filter) = &filter
                && !filter(&record)?
            {
                continue;
            }
            if skip > 0 {
                skip -= 1;
                continue;
            }
            let value = N::META.key.get(&record).clone();
            let description = match &settings.description {
                Some(description) if !linked => Some(
                    description
                        .downcast_ref::<Label<N>>()
                        .expect("checked callback")(
                        context.clone(), record.clone()
                    )
                    .await?,
                ),
                _ => None,
            };
            let label = if linked {
                String::new().into()
            } else if let Some(label) = &settings.label {
                label.downcast_ref::<Label<N>>().expect("checked callback")(context.clone(), record)
                    .await?
            } else {
                match attribute_value((field.value)(&record))? {
                    Value::String(text) => text,
                    Value::Null => String::new(),
                    other => other.to_string(),
                }
                .into()
            };
            results.push(SelectOption {
                description: description.filter(|description| !is_blank(description)),
                ..SelectOption::new(value, label)
            });
            if limit == Some(results.len() as u64) {
                return Ok(results);
            }
        }
    }
    Ok(results)
}

async fn manage<N: Model>(
    select: Arc<Select>,
    context: Context,
    form: Arc<ActionForm>,
    value: Option<String>,
    data: Option<Map<String, Value>>,
) -> laravel::Result<Value> {
    let association = select
        .field
        .association
        .as_ref()
        .expect("relationship action");
    let filling = data.is_none();
    let persist = async || {
        let record = if let Some(value) = &value {
            let key = association
                .eligible_key(&context, value)
                .await?
                .ok_or_else(|| laravel::abort(404))?;
            let mut query = context.new_query::<N>()?;
            if data.is_some() {
                query = query.lock_for_update();
            }
            let record = query
                .find_or_fail(serde_json::from_value::<N::Key>(key.clone())?)
                .await?;
            if serde_json::to_value(N::META.key.get(&record))? != key
                || association.eligible_key(&context, value).await?.as_ref() != Some(&key)
            {
                return Err(laravel::abort(404));
            }
            Some(record)
        } else {
            None
        };
        ModelPersistence::<N>::persist_action_form(&context, &form, record, data).await
    };
    if value.is_some() && select.multiple.resolve(&context).await? {
        return Err(laravel::abort(404));
    }
    let connection = N::META
        .connection
        .map_or_else(db::default_connection, db::connection)?;
    connection
        .transaction(async |_| {
            let result = persist().await?;
            if filling {
                return Ok(result);
            }
            let key = result
                .as_str()
                .map_or_else(|| result.to_string(), str::to_owned);
            if value.as_ref().is_some_and(|original| *original != key)
                || association.eligible_key(&context, &key).await?.as_ref() != Some(&result)
                || !super::enabled_labels(&select.selected_options(&context, &[&key]).await?)
                    .contains_key(key.as_str())
            {
                return Err(laravel::abort(403));
            }
            Ok(result)
        })
        .await
}

async fn sync_pivot<M: Model, N: Model>(
    context: Context,
    native: &'static dyn AnyRelation<M, N>,
    linked: Vec<Value>,
    selected: Vec<Value>,
    data: Value,
) -> laravel::Result<()> {
    let table = native.join_table().expect("pivot relationship");
    let record = context
        .subject::<M>()?
        .ok_or_else(|| laravel::Error::msg("missing saved record"))?;
    let invalid = || {
        laravel::Error::msg(
            "pivot_data() requires native scalar columns other than the relationship keys",
        )
    };
    let data = data.as_object().ok_or_else(invalid)?;
    if !data.keys().all(|name| valid_pivot_column(table, name)) {
        return Err(invalid());
    }
    let values = pivot_values(data).map_err(|_| invalid())?;
    // A full sync would also remove links outside the field's scope or authorization.
    let relation = ManyToMany::<M, N>::__new(native, &record);
    let removed: Vec<N::Key> = linked
        .into_iter()
        .filter(|key| !selected.contains(key))
        .map(serde_json::from_value)
        .collect::<Result<_, _>>()?;
    for keys in removed.chunks(MAX_LABELS) {
        relation.detach(PivotKeys(keys)).await?;
    }
    if !selected.is_empty() {
        let keys: Vec<N::Key> = selected
            .into_iter()
            .map(serde_json::from_value)
            .collect::<Result<_, _>>()?;
        relation.attach_missing((PivotKeys(&keys), values)).await?;
    }
    Ok(())
}
