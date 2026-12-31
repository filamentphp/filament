use std::collections::HashSet;
use std::sync::Arc;

use laravel::db::Builder;
use laravel::model::{Model, Relation};
use laravel::str::Str;
use serde_json::Value;

use crate::expression::blank;
use crate::forms::SelectOption;
use crate::props::{Prop, default_label};
use crate::resources::AttributeName;
use crate::tables::{Column, IntoNumericColumn, IntoOrderedColumn};
use crate::{Attribute, Attributes, Context};

/// A named, independently authorized export value.
#[derive(Debug)]
pub struct ExportColumn {
    pub(crate) column: Column,
    pub(crate) state: Option<Prop<Value>>,
    pub(crate) enabled: Prop<bool>,
    pub(super) prevent_formula_injection: Prop<bool>,
    hidden: Prop<bool>,
    visible: Prop<bool>,
    default: Prop<Value>,
    separator: Prop<Option<String>>,
    distinct: Prop<bool>,
    json: bool,
    limit: Prop<Option<usize>>,
    words: Prop<Option<usize>>,
    limit_end: Prop<String>,
    words_end: Prop<String>,
    prefix: Prop<Option<String>>,
    suffix: Prop<Option<String>>,
}

macro_rules! setting {
    ($method:ident, $field:ident, $type:ty, $description:literal $(, $end:ident)?) => {
        #[doc = $description]
        #[must_use]
        pub fn $method(mut self, value: impl Into<Prop<$type>>) -> Self {
            self.$field = value.into();
            $(self.$end = "...".into();)?
            self
        }
    };
}

macro_rules! reset {
    ($method:ident, $field:ident) => {
        #[doc = concat!("Removes the `", stringify!($field), "` setting.")]
        #[must_use]
        pub fn $method(mut self) -> Self {
            self.$field = Prop::fixed(None);
            self
        }
    };
}

macro_rules! aggregate {
    ($method:ident, $filtered:ident, $bound:ident) => {
        #[doc = concat!("Calculates the related `", stringify!($method), "`.")]
        #[must_use]
        pub fn $method<M: Model, N: Model>(
            mut self,
            relation: impl Relation<M, Related = N>,
            column: impl $bound<N>,
        ) -> Self {
            self.state = None;
            self.column = self.column.$method(relation, column);
            self
        }
        #[doc = concat!("Calculates the related `", stringify!($method), "` with additional filters.")]
        #[must_use]
        pub fn $filtered<M: Model, N: Model>(
            mut self,
            relation: impl Relation<M, Related = N>,
            column: impl $bound<N>,
            modify: impl Fn(&Context, Builder<N>) -> Builder<N> + Send + Sync + 'static,
        ) -> Self {
            self.state = None;
            self.column = self.column.$filtered(relation, column, modify);
            self
        }
    };
}

impl ExportColumn {
    /// Binds a model column or dotted relationship path.
    #[must_use]
    pub fn new(name: impl Into<AttributeName>) -> Self {
        Self {
            column: Column::custom(name, "export"),
            state: None,
            enabled: true.into(),
            prevent_formula_injection: true.into(),
            hidden: false.into(),
            visible: true.into(),
            default: Value::Null.into(),
            separator: Prop::fixed(None),
            distinct: false.into(),
            json: false,
            limit: Prop::fixed(None),
            words: Prop::fixed(None),
            limit_end: "...".into(),
            words_end: "...".into(),
            prefix: Prop::fixed(None),
            suffix: Prop::fixed(None),
        }
    }

    /// Uses the attribute's authorization, label and options.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        let column = Column::custom_from_attribute(case, "export");
        let mut result = Self::new(column.cell.name);
        result.column = column;
        result
    }

    /// The attribute the column was built from, if any.
    #[must_use]
    pub fn attribute_case(&self) -> Option<&Attribute> {
        self.column.attribute_case()
    }

    /// Sets the default heading.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.column = self.column.label(label);
        self
    }

    /// Uses the attribute's label or the inferred heading.
    #[must_use]
    pub fn without_label(self) -> Self {
        let label = self
            .attribute_case()
            .and_then(|attribute| attribute.label.clone())
            .unwrap_or_else(|| default_label(self.name().before_last(".")).into());
        self.label(label)
    }

    /// Calculates the value using the authorized record.
    #[must_use]
    pub fn state(mut self, value: impl Into<Prop<Value>>) -> Self {
        self.column = self.column.without_aggregate();
        self.state = Some(value.into());
        self
    }

    /// Reads the original column value.
    #[must_use]
    pub fn without_state(mut self) -> Self {
        self.state = None;
        self
    }

    /// Removes the related calculation.
    #[must_use]
    pub fn without_aggregate(mut self) -> Self {
        self.column = self.column.without_aggregate();
        self
    }

    /// Leaves blank values empty.
    #[must_use]
    pub fn without_default(self) -> Self {
        self.default(Value::Null)
    }

    reset!(without_separator, separator);
    reset!(without_limit, limit);
    reset!(without_words, words);
    reset!(without_prefix, prefix);
    reset!(without_suffix, suffix);

    /// Formats each item before adding prefixes and suffixes.
    #[must_use]
    pub fn format_state_using<Fut>(
        mut self,
        format: impl Fn(Context, Value) -> Fut + Send + Sync + 'static,
    ) -> Self
    where
        Fut: Future<Output = laravel::Result<Value>> + Send + 'static,
    {
        self.column = self.column.format_state_using(format);
        self
    }

    /// Restores the original value or attribute formatting.
    #[must_use]
    pub fn without_format_state_using(mut self) -> Self {
        self.column.cell.format = None;
        self
    }

    /// Serializes lists as JSON rather than comma-separated text.
    #[must_use]
    pub fn list_as_json(mut self, condition: bool) -> Self {
        self.json = condition;
        self
    }

    /// Prefixes formula-like CSV values with an apostrophe by default. Headings stay protected.
    ///
    /// # Panics
    /// Panics for a form expression. Use a fixed flag or a context callback.
    #[must_use]
    pub fn prevent_formula_injection(mut self, condition: impl Into<Prop<bool>>) -> Self {
        let condition = condition.into();
        assert!(
            !condition.is_expression(),
            "formula injection protection does not support form expressions"
        );
        self.prevent_formula_injection = condition;
        self
    }

    setting!(
        hidden,
        hidden,
        bool,
        "Removes the column from the available choices."
    );
    setting!(
        visible,
        visible,
        bool,
        "Offers the column only when the condition holds."
    );
    setting!(
        enabled_by_default,
        enabled,
        bool,
        "Selects the column initially."
    );
    setting!(
        default,
        default,
        Value,
        "Replaces blank values before formatting."
    );
    setting!(
        separator,
        separator,
        Option<String>,
        "Splits a string into separate items."
    );
    setting!(
        distinct_list,
        distinct,
        bool,
        "Removes duplicate items before formatting."
    );
    setting!(
        limit,
        limit,
        Option<usize>,
        "Limits the characters in each item.",
        limit_end
    );
    setting!(
        limit_end,
        limit_end,
        String,
        "Ends a character-limited item with this text."
    );
    setting!(
        words,
        words,
        Option<usize>,
        "Limits the words in each item.",
        words_end
    );
    setting!(
        words_end,
        words_end,
        String,
        "Ends a word-limited item with this text."
    );
    setting!(
        prefix,
        prefix,
        Option<String>,
        "Prepends text to each nonblank item."
    );
    setting!(
        suffix,
        suffix,
        Option<String>,
        "Appends text to each nonblank item."
    );

    /// Counts related records.
    #[must_use]
    pub fn counts<M: Model>(mut self, relation: impl Relation<M>) -> Self {
        self.state = None;
        self.column = self.column.counts(relation);
        self
    }

    /// Checks whether related records exist.
    #[must_use]
    pub fn exists<M: Model>(mut self, relation: impl Relation<M>) -> Self {
        self.state = None;
        self.column = self.column.exists(relation);
        self
    }

    /// Counts related records matching the additional filters.
    #[must_use]
    pub fn counts_where<M: Model, N: Model>(
        mut self,
        relation: impl Relation<M, Related = N>,
        modify: impl Fn(&Context, Builder<N>) -> Builder<N> + Send + Sync + 'static,
    ) -> Self {
        self.state = None;
        self.column = self.column.counts_where(relation, modify);
        self
    }

    /// Checks for related records matching the additional filters.
    #[must_use]
    pub fn exists_where<M: Model, N: Model>(
        mut self,
        relation: impl Relation<M, Related = N>,
        modify: impl Fn(&Context, Builder<N>) -> Builder<N> + Send + Sync + 'static,
    ) -> Self {
        self.state = None;
        self.column = self.column.exists_where(relation, modify);
        self
    }

    aggregate!(sum, sum_where, IntoNumericColumn);
    aggregate!(avg, avg_where, IntoNumericColumn);
    aggregate!(min, min_where, IntoOrderedColumn);
    aggregate!(max, max_where, IntoOrderedColumn);

    pub(crate) fn name(&self) -> &'static str {
        self.column.cell.name.name
    }

    pub(crate) async fn allowed<M: Model>(
        &self,
        context: &Context,
        model: Option<&M>,
    ) -> laravel::Result<bool> {
        if let Some(attribute) = self.attribute_case()
            && !attribute
                .view_authorization_response(model)
                .await?
                .allowed()
        {
            return Ok(false);
        }
        Ok(model.is_some()
            || !self.hidden.resolve(context).await? && self.visible.resolve(context).await?)
    }

    pub(in crate::actions) async fn formatted<M: Model>(
        &self,
        context: &Context,
        model: &M,
        value: Option<Value>,
    ) -> laravel::Result<Option<String>> {
        let calculated = self.state.is_some()
            && !M::META
                .columns
                .iter()
                .any(|field| field.field == self.name());
        if (value.is_none() && !calculated) || !self.allowed(context, Some(model)).await? {
            return Ok(None);
        }
        let mut value = match &self.state {
            Some(state) => state.resolve(context).await?,
            None => value.unwrap_or_default(),
        };
        if let Some(text) = value.as_str().filter(|text| !text.trim().is_empty())
            && let Some(separator) = self
                .separator
                .resolve(context)
                .await?
                .filter(|text| !text.is_empty())
        {
            value = Value::Array(text.split(&separator).map(Value::from).collect());
        }
        if blank(&value) {
            value = self.default.resolve(context).await?;
        }
        let options = match self
            .column
            .attribute_case()
            .and_then(Attribute::option_list)
        {
            Some(options) if !value.is_null() && self.column.cell.format.is_none() => {
                options.resolve(context).await?
            }
            _ => Vec::new(),
        };
        let Value::Array(mut items) = value else {
            let value = self.item(context, value, &options).await?;
            return (!value.is_null()).then(|| stringify(value)).transpose();
        };
        if self.distinct.resolve(context).await? {
            let mut unique = HashSet::new();
            items.retain(|value| unique.insert(value.clone()));
        }
        let mut formatted = Vec::with_capacity(items.len());
        for item in items {
            formatted.push(self.item(context, item, &options).await?);
        }
        if self.json {
            return Ok(Some(serde_json::to_string(&formatted)?));
        }
        Ok(Some(
            formatted
                .into_iter()
                .map(stringify)
                .collect::<laravel::Result<Vec<_>>>()?
                .join(", "),
        ))
    }

    async fn item(
        &self,
        context: &Context,
        mut value: Value,
        options: &[SelectOption],
    ) -> laravel::Result<Value> {
        let mut context = context.clone();
        context.column_state = Some(Arc::new(value.clone()));
        if let Some(format) = &self.column.cell.format {
            value = format(context.clone(), value).await?;
        } else if let Some(label) = option_label(options, &value) {
            value = label.into();
        }
        if blank(&value) || self.json && (value.is_array() || value.is_object()) {
            return Ok(value);
        }
        if let Some(limit) = self.limit.resolve(&context).await? {
            value = stringify(value)?
                .limit_with(limit, &self.limit_end.resolve(&context).await?)
                .into();
        }
        if let Some(words) = self.words.resolve(&context).await? {
            value = stringify(value)?
                .words_with(words, &self.words_end.resolve(&context).await?)
                .into();
        }
        if let Some(prefix) = self.prefix.resolve(&context).await? {
            value = format!("{prefix}{}", stringify(value)?).into();
        }
        if let Some(suffix) = self.suffix.resolve(&context).await? {
            value = format!("{}{suffix}", stringify(value)?).into();
        }
        Ok(value)
    }
}

fn option_label(options: &[SelectOption], value: &Value) -> Option<String> {
    options.iter().find_map(|option| match option.options() {
        Some(children) => option_label(children, value),
        None if option.key == *value => Some(option.label().into_owned()),
        None => None,
    })
}

fn stringify(value: Value) -> laravel::Result<String> {
    match value {
        Value::Null => Ok(String::new()),
        Value::Bool(false) => Ok("0".to_owned()),
        Value::Bool(true) => Ok("1".to_owned()),
        Value::String(text) => Ok(text),
        Value::Number(number) => Ok(number.to_string()),
        _ => Err(laravel::Error::msg("expected a scalar export value")),
    }
}
