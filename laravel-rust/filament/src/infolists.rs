//! Infolists: read-only entries in ordinary [schemas](crate::Schema).
//!
//! Use [`TextEntry`] for plain text, [`RepeatableEntry`] for collections, or build a custom entry with [`Entry::custom`]
//! and [`entry_builders!`](crate::entry_builders).

mod entry;
mod repeatable_entry;
mod text_entry;

use std::any::TypeId;
use std::collections::BTreeMap;
use std::sync::Arc;

use serde_json::Value;

use crate::Context;
use crate::props::{Prop, Props, default_label, non_empty};

pub use entry::Entry;
pub use repeatable_entry::{RepeatableEntry, RepeatableState};
pub use text_entry::TextEntry;

#[derive(Clone, Debug, Default)]
pub(crate) struct EntryScope {
    pub(crate) from_state: bool,
    pub(crate) subject_path: Option<Arc<str>>,
    pub(crate) inline_label: bool,
    pub(crate) display_only: bool,
    /// Collection paths and limits only while rendering a form's item template.
    pub(crate) local_items: Option<Arc<BTreeMap<String, usize>>>,
}

#[derive(Clone, Debug)]
struct Presentation {
    path: String,
    label: Prop<String>,
    placeholder: Prop<String>,
    hidden_label: Prop<bool>,
    inline_label: Option<Prop<bool>>,
}

impl Presentation {
    fn new(path: String) -> Self {
        assert!(
            path.split('.').all(|segment| !segment.trim().is_empty()),
            "entry paths must not contain blank segments"
        );
        let label = default_label(&path);
        assert!(
            !label.trim().is_empty(),
            "the generated entry label must not be blank"
        );

        Self {
            path,
            label: label.into(),
            placeholder: String::new().into(),
            hidden_label: false.into(),
            inline_label: None,
        }
    }

    fn label(&mut self, label: Prop<String>) {
        self.label = label.or_if_blank(default_label(&self.path));
    }

    fn supports_local_items(&self) -> bool {
        self.label.is_local()
            && self.placeholder.is_local()
            && self.hidden_label.is_local()
            && self.inline_label.as_ref().is_none_or(Prop::is_local)
    }

    async fn props(&self, props: Props, context: &Context) -> laravel::Result<Props> {
        let props = match &self.inline_label {
            Some(inline) => props.prop("inlineLabel", inline, context).await?,
            None => props.insert("inlineLabel", context.entry_scope.inline_label),
        };
        props
            .prop("label", &self.label, context)
            .await?
            .prop_map("placeholder", &self.placeholder, context, non_empty)
            .await?
            .prop("hiddenLabel", &self.hidden_label, context)
            .await
    }
}

fn subject_value<T>(
    context: &Context,
    path: &str,
    read: impl FnOnce(&Value) -> laravel::Result<T>,
) -> laravel::Result<T> {
    if context.subject_type() == Some(TypeId::of::<Value>())
        && let Some(subject) = context.subject::<Value>()?
    {
        let branch = context
            .entry_scope
            .subject_path
            .as_deref()
            .map_or(subject.as_ref(), |path| lookup(&subject, path));
        return read(lookup(branch, path));
    }
    read(&Value::Null)
}

fn lookup<'a>(data: &'a Value, path: &str) -> &'a Value {
    path.split('.')
        .try_fold(data, |value, segment| match value {
            Value::Array(items) => {
                if segment.starts_with('+') || (segment.starts_with('0') && segment.len() > 1) {
                    return None;
                }
                items.get(segment.parse::<usize>().ok()?)
            }
            _ => value.get(segment),
        })
        .unwrap_or(&Value::Null)
}
