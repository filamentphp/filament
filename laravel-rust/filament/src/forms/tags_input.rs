use laravel::validation::Rule;
use serde_json::{Value, json};

use super::{Affixes, BoxFuture, Field, FieldBase, FieldName, ResolvedField, to_text};
use crate::props::{Prop, Props, non_empty};
use crate::{Attributes, Color, Context, HtmlString};

const PLACEHOLDER: &str = "filament-forms::components.tags_input.placeholder";

/// A list of tags, which the user types and removes.
///
/// It submits a list of strings, or one string joined by [`TagsInput::separator`]. It fills
/// from a list, whose numbers become text, or from a string split by the separator.
///
/// ```no_run
/// use filament::forms::TagsInput;
///
/// TagsInput::new("tags")
///     .suggestions(["laravel", "rust"])
///     .reorderable(true);
/// ```
#[derive(Clone, Debug)]
pub struct TagsInput {
    field: FieldBase,
    default: Prop<Vec<String>>,
    /// The text given to `placeholder()`, or `None` for the translated default.
    placeholder: Option<Prop<String>>,
    affixes: Affixes,
    read_only: Prop<bool>,
    separator: Prop<String>,
    suggestions: Prop<Vec<String>>,
    split_keys: Prop<Vec<String>>,
    tag_prefix: Prop<String>,
    tag_suffix: Prop<String>,
    color: Prop<Color>,
    reorderable: Prop<bool>,
    loading_placeholder: Prop<Option<HtmlString>>,
    nested_recursive_rules: Vec<Prop<Vec<Rule>>>,
}

crate::field_builders!(@common TagsInput, attribute_only);
crate::affix_builders!(TagsInput, affixes);

impl TagsInput {
    /// Creates a tags input for the form value `name`, which starts with no tags.
    #[must_use]
    pub fn new(name: impl Into<FieldName>) -> Self {
        Self {
            field: FieldBase::new("tags-input", name),
            default: Prop::fixed(Vec::new()),
            placeholder: None,
            affixes: Affixes::default(),
            read_only: Prop::fixed(false),
            separator: Prop::fixed(String::new()),
            suggestions: Prop::fixed(Vec::new()),
            split_keys: Prop::fixed(Vec::new()),
            tag_prefix: Prop::fixed(String::new()),
            tag_suffix: Prop::fixed(String::new()),
            color: Prop::fixed(Color::Primary),
            reorderable: Prop::fixed(false),
            loading_placeholder: Prop::fixed(None),
            nested_recursive_rules: Vec::new(),
        }
    }

    /// Creates a tags input for the form value that `case` describes, with the attribute's label
    /// and rules. Settings you call afterwards replace the attribute's, and `rules()` adds to its
    /// rules.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        super::from_attribute(case, Self::new)
    }

    /// Sets the tags the field starts with when the form has none: a list, or a closure that
    /// works it out from the [`Context`].
    #[must_use]
    pub fn default(mut self, tags: impl Into<Prop<Vec<String>>>) -> Self {
        self.default = tags.into();
        self
    }

    /// Sets the text shown in the input for a new tag: text, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. An empty text
    /// shows none. Until it's set, it's "New tag", or none while the field is disabled or
    /// read-only.
    #[must_use]
    pub fn placeholder(mut self, placeholder: impl Into<Prop<String>>) -> Self {
        self.placeholder = Some(placeholder.into());
        self
    }

    /// Shows the tags without letting the user add, remove or reorder them, as
    /// [`reorderable()`](Self::reorderable) takes it. The tags still validate and submit.
    #[must_use]
    pub fn read_only(mut self, read_only: impl Into<Prop<bool>>) -> Self {
        self.read_only = read_only.into();
        self
    }

    /// Saves the tags as one string joined by `separator`, such as `","`, and splits a string
    /// filled into the field by it, leaving out blank tags: text, or a closure that works it
    /// out from the [`Context`]. The tags join after validation. An empty text submits the
    /// list.
    ///
    /// # Panics
    /// Panics for a form expression. Use fixed text or a context callback.
    #[must_use]
    pub fn separator(mut self, separator: impl Into<Prop<String>>) -> Self {
        let separator = separator.into();
        assert!(
            !separator.is_expression(),
            "tags input separators do not support form expressions"
        );
        self.separator = separator;
        self
    }

    /// Sets the tags suggested while the user types, leaving out those already added: a list,
    /// a closure, or an [`Expression`](crate::expression::Expression) that the browser follows.
    /// The user can still add other tags.
    #[must_use]
    pub fn suggestions(mut self, suggestions: impl Into<Prop<Vec<String>>>) -> Self {
        self.suggestions = suggestions.into();
        self
    }

    /// Sets the keys that add the typed tag besides Enter, such as `","` or `"Tab"`, named as
    /// `KeyboardEvent.key` names them, as [`suggestions()`](Self::suggestions) takes them.
    #[must_use]
    pub fn split_keys(mut self, keys: impl Into<Prop<Vec<String>>>) -> Self {
        self.split_keys = keys.into();
        self
    }

    /// Shows text before each tag without adding it to the value: text, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows. An empty text
    /// shows none.
    #[must_use]
    pub fn tag_prefix(mut self, prefix: impl Into<Prop<String>>) -> Self {
        self.tag_prefix = prefix.into();
        self
    }

    /// Shows text after each tag, as [`tag_prefix()`](Self::tag_prefix) takes it.
    #[must_use]
    pub fn tag_suffix(mut self, suffix: impl Into<Prop<String>>) -> Self {
        self.tag_suffix = suffix.into();
        self
    }

    /// Sets the tags' color, [`Color::Primary`] until it's set: a color, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows.
    #[must_use]
    pub fn color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.color = color.into();
        self
    }

    /// Sets whether the user can drag the tags into a new order, or move them with the
    /// keyboard, `false` until it's set: a `bool`, a closure, or an
    /// [`Expression`](crate::expression::Expression) that the browser follows.
    #[must_use]
    pub fn reorderable(mut self, reorderable: impl Into<Prop<bool>>) -> Self {
        self.reorderable = reorderable.into();
        self
    }

    /// Shows trusted HTML while the tags input loads, instead of its tags and placeholder: an
    /// [`HtmlString`], or a closure that works it out from the [`Context`].
    #[must_use]
    pub fn loading_placeholder(mut self, html: impl Into<Prop<Option<HtmlString>>>) -> Self {
        self.loading_placeholder = html.into();
        self
    }

    /// Adds Laravel validation rules each tag must pass, after the field's `rules()`, such as
    /// `[Rule::min_length(3)]`: a list of rules, or a closure that works them out from the
    /// [`Context`] when the form validates, such as rules that depend on another field. They
    /// check each tag after `strip_characters()` and `trim()`, and the field shows the first
    /// failing tag's message. Calling it again adds to the earlier rules.
    #[must_use]
    pub fn nested_recursive_rules(mut self, rules: impl Into<Prop<Vec<Rule>>>) -> Self {
        self.nested_recursive_rules.push(rules.into());
        self
    }

    /// Adds one rule to the field's
    /// [`nested_recursive_rules()`](Self::nested_recursive_rules).
    #[must_use]
    pub fn nested_recursive_rule(self, rule: Rule) -> Self {
        self.nested_recursive_rules([rule])
    }

    async fn separator_text(&self, context: &Context) -> laravel::Result<Option<String>> {
        Ok(non_empty(self.separator.resolve(context).await?))
    }
}

impl Field for TagsInput {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn supports_local_items(&self) -> bool {
        self.placeholder.as_ref().is_none_or(Prop::is_local)
            && self.affixes.is_local()
            && self.read_only.is_local()
            && self.separator.is_local()
            && self.suggestions.is_local()
            && self.split_keys.is_local()
            && self.tag_prefix.is_local()
            && self.tag_suffix.is_local()
            && self.color.is_local()
            && self.reorderable.is_local()
            && self.loading_placeholder.is_local()
    }

    fn has_fixed_default(&self) -> bool {
        self.default.value().is_some()
    }

    fn has_default(&self) -> bool {
        self.default.value().is_none_or(|tags| !tags.is_empty())
    }

    fn props<'a>(&'a self, context: &'a Context, field: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async move {
            let mut props = self.affixes.props(Props::new(), context).await?;
            props = match &self.placeholder {
                Some(placeholder) => {
                    props
                        .prop_map("placeholder", placeholder, context, non_empty)
                        .await?
                }
                // A tags input that can't take new tags has no default placeholder.
                None => props.insert(
                    "placeholder",
                    (!field.is_disabled() && !self.read_only.resolve(context).await?)
                        .then(|| crate::localization::get(PLACEHOLDER)),
                ),
            };
            let loading_placeholder = self.loading_placeholder.resolve(context).await?;

            props
                .prop("readOnly", &self.read_only, context)
                .await?
                .prop("suggestions", &self.suggestions, context)
                .await?
                .prop("splitKeys", &self.split_keys, context)
                .await?
                .prop_map("tagPrefix", &self.tag_prefix, context, non_empty)
                .await?
                .prop_map("tagSuffix", &self.tag_suffix, context, non_empty)
                .await?
                .prop("color", &self.color, context)
                .await?
                .prop("reorderable", &self.reorderable, context)
                .await
                .map(|props| {
                    props.insert(
                        "loadingPlaceholder",
                        loading_placeholder.as_ref().map(HtmlString::as_str),
                    )
                })
        })
    }

    fn default_state<'a>(&'a self, context: &'a Context) -> BoxFuture<'a, Value> {
        Box::pin(async move { Ok(json!(self.default.resolve(context).await?)) })
    }

    /// A list of tags, whose numbers become text and whose other items are left out, or a string
    /// split by the separator without its blank tags. Other values, and a string without a
    /// separator, start empty.
    fn browser_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let tags = match value {
                Value::String(text) => match self.separator_text(context).await? {
                    Some(separator) => text
                        .split(separator.as_str())
                        .filter(|tag| !tag.trim().is_empty())
                        .map(|tag| Value::String(tag.to_owned()))
                        .collect(),
                    None => Vec::new(),
                },
                Value::Array(tags) => tags.into_iter().filter_map(text_tag).collect(),
                _ => Vec::new(),
            };

            Ok(Value::Array(tags))
        })
    }

    /// Each tag cleaned as `strip_characters()` and `trim()` configure, without tags that clean
    /// to nothing, for the rules of the field and its tags. A missing list is empty.
    fn submitted_state<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            let Value::Array(mut tags) = value else {
                return Ok(if value.is_null() { json!([]) } else { value });
            };
            if self.field.has_state_cleanup() {
                for tag in &mut tags {
                    if let Value::String(text) = tag {
                        self.field.clean_state(context, text).await?;
                    }
                }
            }
            tags.retain(|tag| tag.as_str() != Some(""));

            Ok(Value::Array(tags))
        })
    }

    /// The tags joined by the separator, once they're valid.
    fn submit_value<'a>(&'a self, context: &'a Context, value: Value) -> BoxFuture<'a, Value> {
        Box::pin(async move {
            Ok(match (value, self.separator_text(context).await?) {
                (Value::Array(tags), Some(separator)) => Value::String(
                    tags.iter()
                        .filter_map(Value::as_str)
                        .collect::<Vec<_>>()
                        .join(&separator),
                ),
                (value, _) => value,
            })
        })
    }

    fn validate_state<'a>(
        &'a self,
        context: &'a Context,
        value: &'a Value,
        field: &'a ResolvedField,
    ) -> BoxFuture<'a, Option<String>> {
        Box::pin(async move {
            if !value.is_null() && !value.is_array() {
                return Ok(Some(field.validation_message(
                    "list",
                    "The :attribute field must be a list.",
                )));
            }
            // Tags that clean to nothing don't count towards `required()`.
            let Value::Array(tags) = self.submitted_state(context, value.clone()).await? else {
                return Ok(None);
            };
            if tags.is_empty() {
                return Ok(field.required_error(&Value::Null));
            }

            Ok((!tags.iter().all(Value::is_string)).then(|| {
                field.validation_message("string", "The :attribute field must be a string.")
            }))
        })
    }

    fn json_schema(&self, required: bool) -> Value {
        let mut schema = json!({"type": "array", "items": {"type": "string"}});
        if required {
            schema["minItems"] = json!(1);
        }
        schema
    }

    fn nested_recursive_validation_rules(&self) -> &[Prop<Vec<Rule>>] {
        &self.nested_recursive_rules
    }
}

/// A filled tag as the text the browser holds for it: text, or a number as text.
fn text_tag(tag: Value) -> Option<Value> {
    match tag {
        Value::String(_) => Some(tag),
        Value::Number(_) => Some(to_text(tag)),
        _ => None,
    }
}
