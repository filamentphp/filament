use std::any::TypeId;
use std::sync::{Arc, LazyLock};

use laravel::Enum;
use laravel::auth::Access;
use laravel::numeric::Decimal;
use laravel::str::{Ulid, Uuid};
use laravel::time::civil::{Date, DateTime, Time};
use laravel::time::{Timestamp, ZonedDateTime};
use laravel::validation::Rule;
#[cfg(feature = "database")]
use laravel::{
    db::IntoExpr,
    model::{Column, Model},
    validation::{InvalidInput, Rules, ValidationError},
};
use serde::Serialize;
#[cfg(feature = "database")]
use serde::de::DeserializeOwned;
#[cfg(feature = "database")]
use serde_json::{Map, Value};

use crate::forms::{FieldName, SelectOption};
#[cfg(feature = "database")]
use crate::infolists::DisplaySubject;
use crate::props::Prop;
use crate::resources::filters::FilterAttribute;
use crate::resources::{AttributeName, IntoAttributeNames};
use crate::{Context, HasLabel};

/// An enumeration of independently defined record attributes, listed by `Self::VARIANTS`.
pub trait Attributes: Enum {
    /// Describes this variant's field without loading a record.
    fn attribute(self) -> Attribute;
}

/// Metadata inferred from a record field. Implement this for custom value types.
#[diagnostic::on_unimplemented(
    message = "`{Self}` has no attribute type",
    note = "implement `filament::HasLabel` for a Laravel enum, or add `impl filament::AttributeType for {Self} {{}}` for a custom type"
)]
pub trait AttributeType: 'static {
    /// The field's type without any surrounding `Option`.
    #[must_use]
    fn value_type() -> TypeId {
        TypeId::of::<Self>()
    }

    /// Whether the field can be null.
    const NULLABLE: bool = false;

    /// The field's default choices, if any.
    #[must_use]
    fn options() -> Option<Vec<SelectOption>> {
        None
    }
}

macro_rules! attribute_types {
    ($($value:ty),+) => { $(impl AttributeType for $value {})+ };
}

attribute_types!(
    bool,
    char,
    String,
    u8,
    u16,
    u32,
    u64,
    u128,
    usize,
    i8,
    i16,
    i32,
    i64,
    i128,
    isize,
    f32,
    f64,
    Decimal,
    Ulid,
    Uuid,
    Date,
    Time,
    DateTime,
    Timestamp,
    ZonedDateTime,
    serde_json::Value
);

#[cfg(feature = "database")]
impl<T: 'static> AttributeType for laravel::db::Json<T> {}

impl<T: 'static> AttributeType for Vec<T> {}

impl<T: AttributeType> AttributeType for Option<T> {
    const NULLABLE: bool = true;

    fn value_type() -> TypeId {
        T::value_type()
    }

    fn options() -> Option<Vec<SelectOption>> {
        T::options()
    }
}

impl<T: Enum + HasLabel + Serialize + Clone + Send + Sync> AttributeType for T {
    fn options() -> Option<Vec<SelectOption>> {
        Some(T::VARIANTS.iter().cloned().map(Into::into).collect())
    }
}

/// A record field's metadata. Defining it neither exposes the field nor enforces its rules.
#[derive(Debug)]
pub struct Attribute {
    field: FieldName,
    filter: FilterAttribute,
    value_type: Option<TypeId>,
    nullable: Option<bool>,
    /// The optional display label.
    pub label: Option<Prop<String>>,
    /// Rule lists and their conditions in declaration order.
    pub rules: Vec<(Prop<Vec<Rule>>, Prop<bool>)>,
    view: Prop<Access>,
    update: Prop<Access>,
    inferred_options: LazyLock<Option<Prop<Vec<SelectOption>>>>,
    options: Option<Prop<Vec<SelectOption>>>,
    /// Names of fields on which this field depends.
    pub dependencies: Vec<String>,
    /// Whether the field supports sorting.
    pub sortable: Prop<bool>,
    /// Whether the field supports searching.
    pub searchable: Prop<bool>,
    /// Optional explanatory text.
    pub description: Option<Prop<String>>,
    /// Whether the value belongs to the link to the owner, so the owner decides access.
    pub(crate) pivot: bool,
}

impl Attribute {
    /// Accepts a field name or a typed model column.
    ///
    /// # Panics
    /// Panics for an empty name or an ambiguous column.
    #[must_use]
    pub fn new(field: impl Into<Self>) -> Self {
        field.into()
    }

    /// Infers metadata from a settings or data object's field without reading a record.
    #[must_use]
    pub fn field<R, T: AttributeType>(name: &'static str, _field: fn(&R) -> &T) -> Self {
        Self::new(name).typed::<T>()
    }

    fn typed<T: AttributeType>(mut self) -> Self {
        self.value_type = Some(T::value_type());
        self.nullable = Some(T::NULLABLE);
        self.inferred_options = LazyLock::new(|| T::options().map(Prop::fixed));
        self
    }

    /// The Rust field name, not the database column name.
    #[must_use]
    pub fn name(&self) -> &str {
        &self.field.name
    }

    /// The field name together with any typed persistence binding.
    #[must_use]
    pub fn field_name(&self) -> FieldName {
        self.field.clone()
    }

    /// The field name together with any typed model column, for a table column.
    pub(crate) fn column_name(&self) -> AttributeName {
        self.filter.field
    }

    /// The field name together with any typed model column, for a filter.
    pub(crate) fn filter_attribute(&self) -> FilterAttribute {
        self.filter
    }

    /// The non-null field type, unknown for a name alone.
    #[must_use]
    pub fn value_type(&self) -> Option<TypeId> {
        self.value_type
    }

    /// Whether the field holds a list of strings, as a checkbox list's value is: a `Vec<String>` or,
    /// for a database column, a `Json<Vec<String>>`. A name alone holds a single value.
    pub(crate) fn holds_list(&self) -> bool {
        let Some(value_type) = self.value_type else {
            return false;
        };
        #[cfg(feature = "database")]
        if value_type == TypeId::of::<laravel::db::Json<Vec<String>>>() {
            return true;
        }
        value_type == TypeId::of::<Vec<String>>()
    }

    /// Whether the field accepts null, unknown for a name alone.
    #[must_use]
    pub fn is_nullable(&self) -> Option<bool> {
        self.nullable
    }

    /// Replaces the label.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.label = Some(label.into());
        self
    }

    /// Adds validation rule declarations.
    #[must_use]
    pub fn rules(self, rules: impl Into<Prop<Vec<Rule>>>) -> Self {
        self.rules_when(rules, true)
    }

    /// Adds validation rules that apply only when the condition holds.
    #[must_use]
    pub fn rules_when(
        mut self,
        rules: impl Into<Prop<Vec<Rule>>>,
        condition: impl Into<Prop<bool>>,
    ) -> Self {
        self.rules.push((rules.into(), condition.into()));
        self
    }

    /// Resolves the active validation rules in declaration order.
    ///
    /// # Errors
    /// Returns the first condition or rule callback error.
    pub async fn resolve_rules(&self, context: &Context) -> laravel::Result<Vec<Rule>> {
        let mut active = Vec::new();
        for (rules, condition) in &self.rules {
            if condition.resolve(context).await? {
                active.extend(rules.resolve(context).await?);
            }
        }
        Ok(active)
    }

    /// Sets the view decision, allowed by default. A callback reads the record from
    /// [`Context::subject()`], which is `None` without one. Components built with
    /// `from_attribute()` enforce it.
    #[must_use]
    pub fn authorize_view(mut self, decision: impl Into<Prop<Access>>) -> Self {
        self.view = decision.into();
        self
    }

    /// Sets the update decision independently of viewing, allowed by default, as
    /// [`Attribute::authorize_view()`] does.
    #[must_use]
    pub fn authorize_update(mut self, decision: impl Into<Prop<Access>>) -> Self {
        self.update = decision.into();
        self
    }

    /// Resolves the view decision for `record`, or without a record, without enforcing it.
    /// The callback gets the request and panel of the current panel request, if any.
    ///
    /// # Errors
    /// Returns the callback's error if it cannot decide.
    pub async fn view_authorization_response<M: Clone + Send + Sync + 'static>(
        &self,
        record: Option<&M>,
    ) -> laravel::Result<Access> {
        decide(&self.view, record).await
    }

    /// Resolves the update decision for `record`, or without a record, as
    /// [`Attribute::view_authorization_response()`] does.
    ///
    /// # Errors
    /// Returns the callback's error if it cannot decide.
    pub async fn update_authorization_response<M: Clone + Send + Sync + 'static>(
        &self,
        record: Option<&M>,
    ) -> laravel::Result<Access> {
        decide(&self.update, record).await
    }

    /// Whether the view decision may deny anyone.
    pub(crate) fn restricts_view(&self) -> bool {
        self.pivot || self.view.value().is_none_or(|decision| !decision.allowed())
    }

    /// Whether the view or update decision may deny anyone.
    pub(crate) fn restricts_access(&self) -> bool {
        self.restricts_view()
            || self
                .update
                .value()
                .is_none_or(|decision| !decision.allowed())
    }

    /// The view decision for `record`, which the decisions of one record share: it's cloned into
    /// `shared` the first time a callback needs it.
    pub(crate) async fn view_access_for<M: Clone + Send + Sync + 'static>(
        &self,
        record: &M,
        shared: &mut Option<crate::subject::Instance>,
    ) -> laravel::Result<Access> {
        if let Some(fixed) = self.view.value() {
            return Ok(fixed.clone());
        }
        let record = Arc::clone(shared.get_or_insert_with(|| Arc::new(record.clone())));
        self.view
            .resolve(&Context::current().for_instance(TypeId::of::<M>(), Some(record)))
            .await
    }

    /// The view decision for the record a component's `context` binds as its subject.
    pub(crate) async fn view_access(&self, context: &Context) -> laravel::Result<Access> {
        self.access_in(&self.view, context).await
    }

    /// The update decision for the record a component's `context` binds as its subject.
    pub(crate) async fn update_access(&self, context: &Context) -> laravel::Result<Access> {
        self.access_in(&self.update, context).await
    }

    async fn access_in(
        &self,
        decision: &Prop<Access>,
        context: &Context,
    ) -> laravel::Result<Access> {
        if !self.pivot {
            return decide_in(decision, context).await;
        }
        // The related record alone never grants access to its link's values.
        #[cfg(feature = "database")]
        if let Some(owner) = context.pivot_owner(self.name())? {
            return decision.resolve(&owner).await;
        }
        Ok(Access::from(false))
    }

    /// The view decision with `owner` as the subject, ignoring where a component is.
    #[cfg(feature = "database")]
    pub(crate) async fn owner_view_access(&self, owner: &Context) -> laravel::Result<Access> {
        self.view.resolve(owner).await
    }

    /// Replaces inferred choices, even with an empty list.
    #[must_use]
    pub fn options(mut self, options: impl Into<Prop<Vec<SelectOption>>>) -> Self {
        self.options = Some(options.into());
        self
    }

    /// Returns to the field type's choices.
    #[must_use]
    pub fn without_options(mut self) -> Self {
        self.options = None;
        self
    }

    /// The explicit or inferred choices, still unevaluated.
    #[must_use]
    pub fn option_list(&self) -> Option<&Prop<Vec<SelectOption>>> {
        self.options
            .as_ref()
            .or_else(|| self.inferred_options.as_ref())
    }

    // Only fixed variants identify an enum. A display must not run a form's options loader.
    pub(crate) fn enum_options(&self) -> Option<&[SelectOption]> {
        self.option_list()?
            .value()
            .filter(|options| options.iter().any(|option| option.variant().is_some()))
            .map(Vec::as_slice)
    }

    /// Replaces the dependencies with field names or model columns.
    #[must_use]
    pub fn depends_on<'a, Kind>(mut self, fields: impl IntoAttributeNames<'a, Kind>) -> Self {
        self.dependencies = fields
            .into_attribute_names()
            .into_iter()
            .map(|field| field.name.to_owned())
            .collect();
        self
    }

    /// Sets whether the field supports sorting.
    ///
    /// # Panics
    /// Panics for an expression.
    #[must_use]
    pub fn sortable(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.sortable = condition.into();
        assert!(
            !self.sortable.is_expression(),
            "sortable() doesn't take an expression"
        );
        self
    }

    /// Sets whether the field supports searching.
    ///
    /// # Panics
    /// Panics for an expression.
    #[must_use]
    pub fn searchable(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.searchable = condition.into();
        assert!(
            !self.searchable.is_expression(),
            "searchable() doesn't take an expression"
        );
        self
    }

    /// Replaces the description.
    ///
    /// # Panics
    /// Panics for an expression.
    #[must_use]
    pub fn description(mut self, description: impl Into<Prop<String>>) -> Self {
        let description = description.into();
        assert!(
            !description.is_expression(),
            "description() doesn't take an expression"
        );
        self.description = Some(description);
        self
    }
}

/// Resolves `decision` in the current panel request with `record` as the subject, or none.
async fn decide<M: Clone + Send + Sync + 'static>(
    decision: &Prop<Access>,
    record: Option<&M>,
) -> laravel::Result<Access> {
    if let Some(fixed) = decision.value() {
        return Ok(fixed.clone());
    }
    let context = Context::current();
    let context = match record {
        Some(record) => context.for_instance(TypeId::of::<M>(), Some(Arc::new(record.clone()))),
        None => context,
    };
    decision.resolve(&context).await
}

/// Resolves `decision` with a component's `context`, binding the record of a resource's display
/// subject instead of the subject itself.
async fn decide_in(decision: &Prop<Access>, context: &Context) -> laravel::Result<Access> {
    if let Some(fixed) = decision.value() {
        return Ok(fixed.clone());
    }
    #[cfg(feature = "database")]
    if let Some(display) = context
        .subject_instance()
        .and_then(|subject| subject.downcast::<DisplaySubject>().ok())
    {
        let (record_type, record) = display.0.record(context).await?;
        return decision
            .resolve(&context.for_instance(record_type, Some(record)))
            .await;
    }
    decision.resolve(context).await
}

impl From<&'static str> for Attribute {
    fn from(name: &'static str) -> Self {
        assert!(!name.is_empty(), "an attribute needs a non-empty name");
        Self {
            field: name.into(),
            filter: name.into(),
            value_type: None,
            nullable: None,
            label: None,
            rules: Vec::new(),
            view: Access::allow().into(),
            update: Access::allow().into(),
            options: None,
            inferred_options: LazyLock::new(|| None),
            dependencies: Vec::new(),
            sortable: false.into(),
            searchable: false.into(),
            description: None,
            pivot: false,
        }
    }
}

#[cfg(feature = "database")]
impl<M: Model, T> From<Column<M, T>> for Attribute
where
    T: AttributeType + Serialize + DeserializeOwned + IntoExpr + Clone + Send + Sync,
{
    fn from(column: Column<M, T>) -> Self {
        let name: AttributeName = column.into();
        let mut attribute = Self::new(name.name).typed::<T>();
        attribute.field.attribute = FieldName::from(column).attribute;
        attribute.filter = column.into();
        attribute
    }
}

impl From<Access> for Prop<Access> {
    fn from(decision: Access) -> Self {
        Self::fixed(decision)
    }
}

pub(crate) fn denial_message(access: Access) -> Option<String> {
    if access == Access::from(false) {
        return Some(crate::localization::get(
            "filament-forms::validation.form.unauthorized",
        ));
    }
    access.authorize().err().map(|denial| denial.to_string())
}

#[cfg(feature = "database")]
pub(crate) async fn validate_input(
    context: &Context,
    attributes: &[&Attribute],
    input: &Map<String, Value>,
) -> laravel::Result<()> {
    let mut rules = Rules::new();
    for attribute in attributes {
        let name = attribute.name();
        if let Some(value) = input.get(name).filter(|value| !value.is_null())
            && let Some(options) = attribute.option_list()
        {
            let options = options.resolve(context).await?;
            let is_enabled = |value: &Value| {
                options
                    .iter()
                    .filter(|option| !option.is_disabled())
                    .flat_map(|option| {
                        option
                            .options()
                            .unwrap_or_else(|| std::slice::from_ref(option))
                    })
                    .any(|option| !option.is_disabled() && option.key() == value)
            };
            // Only a field that holds a list accepts one, and each item must be an enabled option.
            let valid = match value {
                Value::Array(items) if attribute.holds_list() => items.iter().all(is_enabled),
                value => is_enabled(value),
            };
            if !valid {
                return Err(InvalidInput::new()
                    .with(
                        name,
                        crate::localization::get(
                            "filament-forms::validation.select.invalid_option",
                        ),
                    )
                    .into());
            }
        }
        rules = rules
            .field(name, attribute.resolve_rules(context).await?)
            .nullable(name);
    }
    match rules.validate(input).await {
        Ok(()) => Ok(()),
        Err(ValidationError::Invalid(errors)) => Err(errors.into()),
        Err(ValidationError::Failed(error)) => Err(error),
    }
}
