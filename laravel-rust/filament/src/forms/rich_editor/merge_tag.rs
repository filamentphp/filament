use std::collections::HashMap;
use std::fmt;
use std::sync::{Arc, OnceLock};

use serde::Serialize;
use serde_json::{Value, json};

use crate::props::Prop;
use crate::{Context, HtmlString};

#[derive(Clone, Debug, Serialize)]
pub(super) struct Label {
    pub id: String,
    pub label: String,
}

impl<K: ToString, V: Into<String>> From<(K, V)> for Label {
    fn from((id, label): (K, V)) -> Self {
        Self {
            id: id.to_string(),
            label: label.into(),
        }
    }
}

impl From<String> for Label {
    fn from(name: String) -> Self {
        Self {
            id: name.clone(),
            label: name,
        }
    }
}

impl From<&str> for Label {
    fn from(name: &str) -> Self {
        name.to_owned().into()
    }
}

/// Names or (ID, label) pairs for the editor, fixed or resolved from the request.
#[derive(Clone, Debug)]
pub struct MergeTags(pub(super) Prop<Option<Vec<Label>>>);

impl<T: Into<Label>, const N: usize> From<[T; N]> for MergeTags {
    fn from(labels: [T; N]) -> Self {
        Self(Prop::fixed(Some(
            labels.into_iter().map(Into::into).collect(),
        )))
    }
}

impl<T: Into<Label>> From<Vec<T>> for MergeTags {
    fn from(labels: Vec<T>) -> Self {
        Self(Prop::fixed(Some(
            labels.into_iter().map(Into::into).collect(),
        )))
    }
}

struct Selection(Option<Vec<Label>>);

impl<T: Into<Label>> From<Vec<T>> for Selection {
    fn from(labels: Vec<T>) -> Self {
        Some(labels).into()
    }
}

impl<T: Into<Label>> From<Option<Vec<T>>> for Selection {
    fn from(labels: Option<Vec<T>>) -> Self {
        Self(labels.map(|items| items.into_iter().map(Into::into).collect()))
    }
}

impl<F, Fut, T> From<F> for MergeTags
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<T>> + Send + 'static,
    T: Into<Selection>,
{
    fn from(callback: F) -> Self {
        Self(Prop::from(move |context| {
            let labels = callback(context);
            async move { Ok(labels.await?.into().0) }
        }))
    }
}

/// A fixed or lazy replacement. Use `HtmlString` only for trusted application markup.
#[derive(Clone)]
pub struct MergeTagValue(Arc<dyn Fn() -> Replacement + Send + Sync>);

impl fmt::Debug for MergeTagValue {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("MergeTagValue")
            .finish_non_exhaustive()
    }
}

impl From<&str> for MergeTagValue {
    fn from(text: &str) -> Self {
        text.to_owned().into()
    }
}

impl From<String> for MergeTagValue {
    fn from(text: String) -> Self {
        Self::from(move || text.clone())
    }
}

impl From<HtmlString> for MergeTagValue {
    fn from(html: HtmlString) -> Self {
        Self::from(move || html.clone())
    }
}

impl<F, T> From<F> for MergeTagValue
where
    F: Fn() -> T + Send + Sync + 'static,
    T: Into<Replacement>,
{
    fn from(value: F) -> Self {
        Self(Arc::new(move || value().into()))
    }
}

#[derive(Clone)]
enum Replacement {
    Text(String),
    Html(HtmlString),
}

impl From<String> for Replacement {
    fn from(text: String) -> Self {
        Self::Text(text)
    }
}

impl From<&str> for Replacement {
    fn from(text: &str) -> Self {
        Self::Text(text.to_owned())
    }
}

impl From<HtmlString> for Replacement {
    fn from(html: HtmlString) -> Self {
        Self::Html(html)
    }
}

impl<T: Into<Self>> From<Option<T>> for Replacement {
    fn from(value: Option<T>) -> Self {
        value.map_or_else(|| Self::Text(String::new()), Into::into)
    }
}

#[derive(Clone, Debug, Default)]
pub(super) struct Values(Arc<[(String, MergeTagValue)]>);

impl Values {
    pub(super) fn new(
        tags: impl IntoIterator<Item = (impl Into<String>, impl Into<MergeTagValue>)>,
    ) -> Self {
        Self(
            tags.into_iter()
                .map(|(id, value)| (id.into(), value.into()))
                .collect(),
        )
    }

    pub(super) fn is_empty(&self) -> bool {
        self.0.is_empty()
    }

    pub(super) fn labels(&self, overrides: &[Label]) -> Vec<Label> {
        let mut labels = Vec::<Label>::new();
        let mut positions = HashMap::new();
        for label in self
            .0
            .iter()
            .map(|(id, _)| Label::from(id.as_str()))
            .chain(overrides.iter().cloned())
        {
            let position = *positions.entry(label.id.clone()).or_insert(labels.len());
            if position == labels.len() {
                labels.push(label);
            } else {
                labels[position] = label;
            }
        }
        labels
    }
}

// Cache on the renderer, never on the shared settings that may serve other requests.
#[derive(Clone, Default)]
pub(super) struct Replacements(OnceLock<HashMap<String, (MergeTagValue, OnceLock<Replacement>)>>);

impl Replacements {
    pub(super) fn apply(&self, tags: &Values, document: &mut Value) {
        if tags.0.is_empty() {
            return;
        }
        let values = self.0.get_or_init(|| {
            tags.0
                .iter()
                .map(|(id, value)| (id.clone(), (value.clone(), OnceLock::new())))
                .collect()
        });
        replace(document, values);
    }
}

fn replace(node: &mut Value, values: &HashMap<String, (MergeTagValue, OnceLock<Replacement>)>) {
    if node["type"] == "mergeTag" {
        let id = node["attrs"]["id"].as_str().unwrap_or_default();
        match values
            .get(id)
            .map(|(value, cached)| cached.get_or_init(|| (value.0)()))
        {
            Some(Replacement::Html(html)) => {
                node["type"] = "rawHtmlMergeTag".into();
                node["html"] = html.as_str().into();
            }
            value => {
                let text = match value {
                    Some(Replacement::Text(text)) => text.as_str(),
                    _ => "",
                };
                node["content"] = json!([{"type":"text", "text":text}]);
            }
        }
    } else if let Some(children) = node.get_mut("content").and_then(Value::as_array_mut) {
        for child in children {
            replace(child, values);
        }
    }
}
