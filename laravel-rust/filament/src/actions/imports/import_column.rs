use std::any::TypeId;
use std::fmt;
use std::sync::{Arc, LazyLock};

use bigdecimal::{BigDecimal, RoundingMode, ToPrimitive};
use laravel::validation::Rule;
use regex::Regex;
use serde_json::{Value, json};

use super::relationship::{Lookup, Relationship};
use super::{Data, RowImportFailed};
use crate::forms::{CallbackFuture, FieldName, SelectOption};
use crate::props::{Prop, default_label};
use crate::{Attribute, Attributes, Context, localization};

type Cast = dyn Fn(Context, Value, String) -> CallbackFuture<Value> + Send + Sync;
type Fill = dyn Fn(Context, Value) -> CallbackFuture<Data> + Send + Sync;
type Save = dyn Fn(Context, Value) -> CallbackFuture<()> + Send + Sync;

/// How to map, cast, validate and store one CSV column.
#[derive(Clone)]
pub struct ImportColumn {
    pub(super) field: FieldName,
    pub(super) case: Option<Arc<Attribute>>,
    label: Option<Prop<String>>,
    pub(in crate::actions) helper: Prop<Option<String>>,
    pub(in crate::actions) required: Prop<bool>,
    pub(super) on_create: Prop<bool>,
    pub(in crate::actions) private: Prop<bool>,
    aliases: Prop<Vec<String>>,
    header: Option<Prop<String>>,
    examples: Option<Prop<Value>>,
    choices: Option<Prop<Vec<SelectOption>>>,
    separator: Prop<Option<String>>,
    boolean: Option<Prop<bool>>,
    numeric: Option<Prop<bool>>,
    integer: bool,
    precision: Prop<Option<usize>>,
    pub(super) ignore_blank: Prop<bool>,
    cast: Option<Arc<Cast>>,
    pub(super) rules: Prop<Vec<Rule>>,
    pub(super) nested: Prop<Vec<Rule>>,
    validation: Option<Prop<String>>,
    pub(super) relationship: Option<Relationship>,
    pub(super) lookup: Option<Arc<Lookup>>,
    pub(super) fill: Option<Arc<Fill>>,
    pub(super) save: Option<Arc<Save>>,
}

impl fmt::Debug for ImportColumn {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ImportColumn")
            .field("field", &self.field)
            .finish_non_exhaustive()
    }
}

macro_rules! setting {
    ($name:ident, $field:ident, $ty:ty, $docs:literal) => {
        #[doc = $docs]
        #[must_use]
        pub fn $name(mut self, value: impl Into<Prop<$ty>>) -> Self {
            self.$field = value.into();
            self
        }
    };
}
macro_rules! optional {
    ($name:ident, $field:ident, $ty:ty, $docs:literal) => {
        #[doc = $docs]
        #[must_use]
        pub fn $name(mut self, value: impl Into<Prop<$ty>>) -> Self {
            self.$field = Some(value.into());
            self
        }
    };
}

macro_rules! reset {
    ($method:ident, $field:ident, $value:expr, $docs:literal) => {
        #[doc = $docs]
        #[must_use]
        pub fn $method(mut self) -> Self {
            self.$field = $value;
            self
        }
    };
}

pub(in crate::actions) fn normalize(name: &str) -> String {
    name.to_lowercase().replace([' ', '-', '_'], "")
}

pub(in crate::actions) fn text(value: &Value) -> String {
    match value {
        Value::Null => String::new(),
        Value::String(value) => value.clone(),
        other => other.to_string(),
    }
}

impl ImportColumn {
    /// Accepts a field name or typed model column.
    #[must_use]
    pub fn new(field: impl Into<Attribute>) -> Self {
        Self::field(field.into().field_name())
    }

    fn field(field: FieldName) -> Self {
        Self {
            field,
            case: None,
            label: None,
            helper: Prop::fixed(None),
            required: false.into(),
            on_create: false.into(),
            private: false.into(),
            aliases: Prop::fixed(Vec::new()),
            header: None,
            examples: None,
            choices: None,
            separator: Prop::fixed(None),
            boolean: None,
            numeric: None,
            integer: false,
            precision: Prop::fixed(None),
            ignore_blank: false.into(),
            cast: None,
            rules: Prop::fixed(Vec::new()),
            nested: Prop::fixed(Vec::new()),
            validation: None,
            relationship: None,
            lookup: None,
            fill: None,
            save: None,
        }
    }

    /// Inherits the attribute's label, rules, type and access decision.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        let case = case.attribute();
        let mut column = Self::field(case.field_name());
        column.choices = case
            .enum_options()
            .map(|options| Prop::fixed(options.to_vec()));
        column.case = Some(Arc::new(case));
        column
    }

    /// Replaces the target field.
    #[must_use]
    pub fn name(mut self, field: impl Into<Attribute>) -> Self {
        self.field = field.into().field_name();
        self
    }

    /// The mapping key, also available in the row's data.
    #[must_use]
    pub fn get_name(&self) -> &str {
        &self.field.name
    }

    optional!(
        label,
        label,
        String,
        "The label shown above the mapping selector."
    );
    setting!(
        helper_text,
        helper,
        Option<String>,
        "Instructions below the mapping selector."
    );
    setting!(
        required_mapping,
        required,
        bool,
        "Requires the user to map this column before dispatch."
    );
    setting!(
        required_mapping_for_new_records_only,
        on_create,
        bool,
        "Requires the mapping when creating a record."
    );
    setting!(
        sensitive,
        private,
        bool,
        "Excludes this column and its aliases from failed rows."
    );
    setting!(
        guesses,
        aliases,
        Vec<String>,
        "Adds possible headers to the name and label."
    );
    optional!(
        example_header,
        header,
        String,
        "Overrides the example CSV header."
    );
    optional!(example, examples, Value, "Provides one example value.");
    optional!(
        examples,
        examples,
        Value,
        "Provides example values as a JSON array."
    );
    optional!(
        r#enum,
        choices,
        Vec<SelectOption>,
        "Accepts only these backed values, including zero."
    );
    setting!(
        multiple,
        separator,
        Option<String>,
        "Splits a cell into values using this separator."
    );
    setting!(array, separator, Option<String>, "Alias of `multiple()`.");
    optional!(boolean, boolean, bool, "Casts nonblank values to booleans.");
    setting!(
        ignore_blank_state,
        ignore_blank,
        bool,
        "Validates blanks but skips filling them."
    );
    setting!(
        rules,
        rules,
        Vec<Rule>,
        "Replaces the column rules, in addition to attribute rules."
    );
    setting!(
        nested_recursive_rules,
        nested,
        Vec<Rule>,
        "Validates individual list items."
    );
    optional!(
        validation_attribute,
        validation,
        String,
        "Changes the label used in validation errors."
    );

    reset!(without_label, label, None, "Restores the default label.");
    reset!(
        without_helper_text,
        helper,
        Prop::fixed(None),
        "Removes the helper text."
    );
    reset!(
        without_example_header,
        header,
        None,
        "Restores the default template header."
    );
    reset!(
        without_examples,
        examples,
        None,
        "Restores the default examples."
    );
    reset!(
        without_multiple,
        separator,
        Prop::fixed(None),
        "Treats each cell as one value."
    );
    reset!(
        without_validation_attribute,
        validation,
        None,
        "Restores the default validation label."
    );
    reset!(
        without_numeric_decimal_places,
        precision,
        Prop::fixed(None),
        "Disables rounding of numeric cells."
    );
    reset!(
        without_relationship_resolve_using,
        lookup,
        None,
        "Looks up related records by key again."
    );
    reset!(
        without_cast_state_using,
        cast,
        None,
        "Removes the custom cast."
    );
    reset!(
        without_fill_record_using,
        fill,
        None,
        "Restores the default assignments."
    );
    reset!(
        without_save_relationships_using,
        save,
        None,
        "Restores the default relationship write."
    );

    /// Restores any inferred enum options.
    #[must_use]
    pub fn without_enum(mut self) -> Self {
        self.choices = self
            .case
            .as_ref()
            .and_then(|case| case.enum_options())
            .map(|options| Prop::fixed(options.to_vec()));
        self
    }

    /// Casts to a finite number, optionally rounding to `numeric_decimal_places()`.
    #[must_use]
    pub fn numeric(mut self, enabled: impl Into<Prop<bool>>) -> Self {
        self.numeric = Some(enabled.into());
        self.integer = false;
        self.precision = Prop::fixed(None);
        self
    }
    /// Sets the precision for numeric values, including zero.
    #[must_use]
    pub fn numeric_decimal_places(mut self, places: impl Into<Prop<Option<usize>>>) -> Self {
        self.precision = places.into();
        self
    }
    /// Rounds exactly to a signed integer, rejecting overflow and scientific notation.
    #[must_use]
    pub fn integer(mut self, enabled: impl Into<Prop<bool>>) -> Self {
        self = self.numeric(enabled);
        self.integer = true;
        self
    }
    /// Receives the cast value and the original cell, before record resolution.
    #[must_use]
    pub fn cast_state_using<Fut>(
        mut self,
        callback: impl Fn(Context, Value, String) -> Fut + Send + Sync + 'static,
    ) -> Self
    where
        Fut: Future<Output = laravel::Result<Value>> + Send + 'static,
    {
        self.cast = Some(Arc::new(move |context, value, original| {
            Box::pin(callback(context, value, original))
        }));
        self
    }
    /// Returns field assignments instead of filling the field by name.
    #[must_use]
    pub fn fill_record_using<Fut>(
        mut self,
        callback: impl Fn(Context, Value) -> Fut + Send + Sync + 'static,
    ) -> Self
    where
        Fut: Future<Output = laravel::Result<Data>> + Send + 'static,
    {
        self.fill = Some(Arc::new(move |context, value| {
            Box::pin(callback(context, value))
        }));
        self
    }
    /// Saves related records after the record is saved, in the same row transaction.
    #[must_use]
    pub fn save_relationships_using<Fut>(
        mut self,
        callback: impl Fn(Context, Value) -> Fut + Send + Sync + 'static,
    ) -> Self
    where
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.save = Some(Arc::new(move |context, value| {
            Box::pin(callback(context, value))
        }));
        self
    }

    pub(in crate::actions) async fn resolved_label(
        &self,
        context: &Context,
    ) -> laravel::Result<String> {
        match self
            .label
            .as_ref()
            .or_else(|| self.case.as_ref()?.label.as_ref())
        {
            Some(label) => label.resolve(context).await,
            None => Ok(default_label(self.get_name())),
        }
    }
    pub(super) async fn ignores(&self, context: &Context, value: &Value) -> laravel::Result<bool> {
        Ok((value.is_null()
            || value.as_array().is_some_and(Vec::is_empty)
            || value.as_str().is_some_and(|value| value.trim().is_empty()))
            && self.ignore_blank.resolve(context).await?)
    }
    pub(super) async fn validation_label(&self, context: &Context) -> laravel::Result<String> {
        match &self.validation {
            Some(value) => value.resolve(context).await,
            None => self.resolved_label(context).await,
        }
    }
    pub(in crate::actions) async fn headers(
        &self,
        context: &Context,
    ) -> laravel::Result<Vec<String>> {
        let mut names = self.aliases.resolve(context).await?;
        names.extend([self.field.name.clone(), self.resolved_label(context).await?]);
        Ok(names
            .iter()
            .map(|name| normalize(name))
            .filter(|name| !name.is_empty())
            .collect())
    }
    pub(in crate::actions) async fn template(
        &self,
        context: &Context,
    ) -> laravel::Result<(String, Vec<String>)> {
        let header = match &self.header {
            Some(value) => value.resolve(context).await?,
            None => self.get_name().to_owned(),
        };
        let values = match &self.examples {
            Some(values) => match values.resolve(context).await? {
                Value::Array(values) => values.iter().map(text).collect(),
                value => vec![text(&value)],
            },
            None => self
                .choices
                .as_ref()
                .and_then(Prop::value)
                .into_iter()
                .flatten()
                .filter(|option| !option.is_disabled())
                .map(|option| text(option.key()))
                .collect(),
        };
        Ok((header, values))
    }
    pub(super) async fn convert(
        &self,
        context: &Context,
        original: &str,
    ) -> laravel::Result<Value> {
        let inferred = if self.cast.is_none() && self.boolean.is_none() && self.numeric.is_none() {
            self.case.as_ref().and_then(|case| case.value_type())
        } else {
            None
        };
        let boolean = match &self.boolean {
            Some(value) => value.resolve(context).await?,
            None => inferred == Some(TypeId::of::<bool>()),
        };
        let integer = self.integer
            || inferred.is_some_and(|kind| {
                [
                    TypeId::of::<i64>(),
                    TypeId::of::<i32>(),
                    TypeId::of::<u64>(),
                    TypeId::of::<u32>(),
                    TypeId::of::<i16>(),
                    TypeId::of::<u16>(),
                    TypeId::of::<i8>(),
                    TypeId::of::<u8>(),
                ]
                .contains(&kind)
            });
        let numeric = match &self.numeric {
            Some(value) => value.resolve(context).await?,
            None => {
                integer
                    || inferred.is_some_and(|kind| {
                        [
                            TypeId::of::<f64>(),
                            TypeId::of::<f32>(),
                            TypeId::of::<laravel::numeric::Decimal>(),
                        ]
                        .contains(&kind)
                    })
            }
        };
        let precision = if numeric && !integer && !boolean && !original.trim().is_empty() {
            self.precision.resolve(context).await?
        } else {
            None
        };
        let item = |raw: &str| -> Result<Value, ()> {
            let value = raw.trim();
            if value.is_empty() {
                return Ok(Value::Null);
            }
            if boolean {
                return Ok(json!(!matches!(
                    value.to_lowercase().as_str(),
                    "0" | "false" | "no" | "n" | "off"
                )));
            }
            if !numeric {
                return Ok(json!(value));
            }
            Self::number(value, integer, precision)
        };
        let value = match self
            .separator
            .resolve(context)
            .await?
            .filter(|separator| !separator.is_empty())
        {
            Some(separator) => original
                .split(&separator)
                .map(item)
                .filter(|value| !matches!(value, Ok(Value::Null)))
                .collect::<Result<_, _>>()
                .map(Value::Array),
            None => item(original),
        };
        let Ok(value) = value else {
            return Err(RowImportFailed::new(localization::replace(
                "filament-actions::import.failure_csv.invalid_value",
                &[("attribute", self.validation_label(context).await?)],
            ))
            .into());
        };
        match &self.cast {
            Some(cast) => cast(context.clone(), value, original.to_owned()).await,
            None => Ok(value),
        }
    }

    fn number(value: &str, integer: bool, precision: Option<usize>) -> Result<Value, ()> {
        // Only strip currency and grouping from a complete amount. Dropping arbitrary characters can change a record key.
        static AMOUNT: LazyLock<Regex> = LazyLock::new(|| {
            Regex::new(concat!(
                r"^(?:([+-]?)\p{Sc}\s*)?",
                r"([+-]?(?:(?:[0-9]{1,3}(?:,[0-9]{3})+|[0-9]+)(?:\.[0-9]*)?|\.[0-9]+))",
                r"(?:\s*(\p{Sc}))?$",
            ))
            .unwrap()
        });
        let amount;
        let value = if value
            .bytes()
            .all(|byte| byte.is_ascii_digit() || matches!(byte, b'+' | b'-' | b'.' | b'e' | b'E'))
        {
            value
        } else {
            let parts = AMOUNT.captures(value).ok_or(())?;
            if parts.get(1).is_some() && parts.get(3).is_some() {
                return Err(());
            }
            let sign = parts.get(1).map_or("", |part| part.as_str());
            amount = format!("{sign}{}", parts[2].replace(',', ""));
            amount.as_str()
        };
        if integer {
            let (whole, fraction) = value.split_once('.').unwrap_or((value, ""));
            let mut number = match whole {
                "" | "-" | "+" if !fraction.is_empty() => 0,
                _ => whole.parse::<i64>().map_err(|_| ())?,
            };
            if !fraction.bytes().all(|byte| byte.is_ascii_digit()) {
                return Err(());
            }
            if fraction
                .as_bytes()
                .first()
                .is_some_and(|digit| *digit >= b'5')
            {
                number = number
                    .checked_add(if value.starts_with('-') { -1 } else { 1 })
                    .ok_or(())?;
            }
            return Ok(json!(number));
        }
        let mut number = value.parse::<f64>().map_err(|_| ())?;
        if !number.is_finite() {
            return Err(());
        }
        if number != 0.0
            && let Some(places) = precision.and_then(|places| i64::try_from(places).ok())
        {
            let decimal = value.parse::<BigDecimal>().map_err(|_| ())?;
            if places < decimal.fractional_digit_count() {
                number = decimal
                    .with_scale_round(places, RoundingMode::HalfUp)
                    .to_f64()
                    .ok_or(())?;
            }
        }
        Ok(json!(number))
    }

    pub(super) async fn validate_enum(
        &self,
        context: &Context,
        value: &mut Value,
    ) -> laravel::Result<()> {
        let Some(options) = &self.choices else {
            return Ok(());
        };
        let options = options.resolve(context).await?;
        let items = match value {
            Value::Array(values) => values.as_mut_slice(),
            _ => std::slice::from_mut(value),
        };
        for item in items.iter_mut().filter(|item| !item.is_null()) {
            if let Some(option) = options
                .iter()
                .find(|option| !option.is_disabled() && option.value() == text(item))
            {
                *item = option.key().clone();
            } else {
                return Err(RowImportFailed::new(localization::replace(
                    "filament-actions::import.failure_csv.invalid_value",
                    &[("attribute", self.validation_label(context).await?)],
                ))
                .into());
            }
        }
        Ok(())
    }
}
