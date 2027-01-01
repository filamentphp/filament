use std::collections::{BTreeMap, HashMap, HashSet};
use std::fmt;
use std::sync::Arc;

use laravel_core::html::escape;
use serde_json::{Value, json};

use super::merge_tag::{Label, MergeTags};
use super::{ResolvedField, RichContent, renderer, valid_id};
use crate::Context;
use crate::forms::CallbackFuture;
use crate::forms::select::MAX_LABELS;
use crate::props::Prop;
use crate::schemas::Method;

type Lookup<T> = Arc<dyn Fn(Context, T) -> CallbackFuture<Vec<Label>> + Send + Sync>;
type Url = Arc<dyn Fn(Context, String, String) -> CallbackFuture<Option<String>> + Send + Sync>;

/// Ordered (ID, label) pairs, fixed or loaded for the current request.
#[derive(Clone, Debug)]
pub struct MentionItems(Prop<Vec<Label>>);

impl<K: ToString, V: Into<String>, const N: usize> From<[(K, V); N]> for MentionItems {
    fn from(items: [(K, V); N]) -> Self {
        Self(Prop::fixed(items.into_iter().map(Label::from).collect()))
    }
}

impl<K: ToString, V: Into<String>> From<Vec<(K, V)>> for MentionItems {
    fn from(items: Vec<(K, V)>) -> Self {
        Self(Prop::fixed(items.into_iter().map(Label::from).collect()))
    }
}

impl<F, Fut, T, K, V> From<F> for MentionItems
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<T>> + Send + 'static,
    T: IntoIterator<Item = (K, V)>,
    K: ToString,
    V: Into<String>,
{
    fn from(callback: F) -> Self {
        Self(Prop::from(move |context| {
            let items = callback(context);
            async move { Ok(items.await?.into_iter().map(Label::from).collect()) }
        }))
    }
}

/// Options, label lookups and display links for one exact mention trigger.
#[derive(Clone)]
pub struct MentionProvider {
    trigger: String,
    items: MentionItems,
    search: Option<Lookup<String>>,
    labels: Option<Lookup<Vec<String>>>,
    url: Option<Url>,
    attributes: Prop<BTreeMap<String, Value>>,
    no_items: Prop<String>,
    no_results: Prop<String>,
    searching: Prop<String>,
    prompt: Prop<String>,
}

impl MentionProvider {
    /// Registers a trigger, for example `@` or `@@`.
    #[must_use]
    pub fn new(trigger: impl Into<String>) -> Self {
        Self {
            trigger: trigger.into(),
            items: MentionItems(Prop::fixed(Vec::new())),
            search: None,
            labels: None,
            url: None,
            attributes: Prop::fixed(BTreeMap::new()),
            no_items: message("no_options_message"),
            no_results: message("no_search_results_message"),
            searching: message("searching_message"),
            prompt: message("search_prompt"),
        }
    }

    /// Sends all of these options to the editor for local filtering.
    #[must_use]
    pub fn items(mut self, items: impl Into<MentionItems>) -> Self {
        self.items = items.into();
        self
    }

    /// Searches on the server. Return the allowed (ID, label) pairs in display order.
    #[must_use]
    pub fn get_search_results_using<F, Fut, T, K, V>(mut self, search: F) -> Self
    where
        F: Fn(Context, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<T>> + Send + 'static,
        T: IntoIterator<Item = (K, V)>,
        K: ToString,
        V: Into<String>,
    {
        self.search = Some(Arc::new(move |context, query| {
            let results = search(context, query);
            Box::pin(async move { Ok(results.await?.into_iter().map(Label::from).collect()) })
        }));
        self
    }

    /// Returns to filtering the local items.
    #[must_use]
    pub fn without_get_search_results_using(mut self) -> Self {
        self.search = None;
        self
    }

    /// Looks up only the IDs the reader may see, in batches of up to 100.
    #[must_use]
    pub fn get_labels_using<F, Fut, T, K, V>(mut self, labels: F) -> Self
    where
        F: Fn(Context, Vec<String>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<T>> + Send + 'static,
        T: IntoIterator<Item = (K, V)>,
        K: ToString,
        V: Into<String>,
    {
        self.labels = Some(Arc::new(move |context, ids| {
            let results = labels(context, ids);
            Box::pin(async move { Ok(results.await?.into_iter().map(Label::from).collect()) })
        }));
        self
    }

    /// Looks labels up in the local items again.
    #[must_use]
    pub fn without_get_labels_using(mut self) -> Self {
        self.labels = None;
        self
    }

    /// Links a resolved ID and label when displaying HTML in a request.
    #[must_use]
    pub fn url<F, Fut, T>(mut self, url: F) -> Self
    where
        F: Fn(Context, String, String) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<T>> + Send + 'static,
        T: Into<Option<String>>,
    {
        self.url = Some(Arc::new(move |context, id, label| {
            let result = url(context, id, label);
            Box::pin(async move { Ok(result.await?.into()) })
        }));
        self
    }

    /// Stops linking mentions.
    #[must_use]
    pub fn without_url(mut self) -> Self {
        self.url = None;
        self
    }

    /// Replaces the extra attributes on this provider's mentions in the editor.
    #[must_use]
    pub fn extra_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, Value>>>,
    ) -> Self {
        self.attributes = attributes.into();
        self
    }

    /// Sets the message for an empty local list.
    #[must_use]
    pub fn no_items_message(mut self, text: impl Into<String>) -> Self {
        self.no_items = Prop::fixed(text.into());
        self
    }

    /// Restores the translated empty-list message.
    #[must_use]
    pub fn without_no_items_message(mut self) -> Self {
        self.no_items = message("no_options_message");
        self
    }

    /// Sets the message when a search has no matches.
    #[must_use]
    pub fn no_search_results_message(mut self, text: impl Into<String>) -> Self {
        self.no_results = Prop::fixed(text.into());
        self
    }

    /// Restores the translated no-results message.
    #[must_use]
    pub fn without_no_search_results_message(mut self) -> Self {
        self.no_results = message("no_search_results_message");
        self
    }

    /// Sets the message shown while searching.
    #[must_use]
    pub fn searching_message(mut self, text: impl Into<String>) -> Self {
        self.searching = Prop::fixed(text.into());
        self
    }

    /// Restores the translated searching message.
    #[must_use]
    pub fn without_searching_message(mut self) -> Self {
        self.searching = message("searching_message");
        self
    }

    /// Sets the prompt before the user starts a search.
    #[must_use]
    pub fn search_prompt(mut self, text: impl Into<String>) -> Self {
        self.prompt = Prop::fixed(text.into());
        self
    }

    /// Restores the translated search prompt.
    #[must_use]
    pub fn without_search_prompt(mut self) -> Self {
        self.prompt = message("search_prompt");
        self
    }

    async fn props(&self, context: &Context) -> laravel::Result<Value> {
        let mut props = json!({
            "triggerCharacter":self.trigger,
            "items":self.items.0.resolve(context).await?,
            "isSearchable":self.search.is_some(),
            "noOptionsMessage":self.no_items.resolve(context).await?,
            "noSearchResultsMessage":self.no_results.resolve(context).await?,
            "searchPrompt":self.prompt.resolve(context).await?,
            "searchingMessage":self.searching.resolve(context).await?,
        });
        if self.labels.is_some() {
            props["hasDynamicLabels"] = true.into();
        }
        let mut extra = self.attributes.resolve(context).await?;
        extra.retain(|name, value| {
            if let Value::Number(number) = value {
                *value = Value::String(number.to_string());
            }
            safe_attribute(name) && matches!(value, Value::String(_) | Value::Bool(true))
        });
        if !extra.is_empty() {
            props["extraAttributes"] = json!(extra);
        }
        Ok(props)
    }

    async fn search(&self, context: &Context, query: &str) -> laravel::Result<Vec<Label>> {
        if let Some(search) = &self.search {
            return search(
                context.with_state(context.state().snapshot()),
                query.to_owned(),
            )
            .await;
        }
        let mut items = self.items.0.resolve(context).await?;
        if !query.trim().is_empty() {
            let query = query.to_lowercase();
            items.retain(|item| item.label.to_lowercase().contains(&query));
        }
        Ok(items)
    }
}

impl fmt::Debug for MentionProvider {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("MentionProvider")
            .field("trigger", &self.trigger)
            .finish_non_exhaustive()
    }
}

fn message(key: &str) -> Prop<String> {
    Prop::translated(format!(
        "filament-forms::components.rich_editor.mentions.{key}"
    ))
}

fn safe_attribute(name: &str) -> bool {
    match name {
        "class" | "title" | "role" | "lang" | "dir" => true,
        "data-type" | "data-id" | "data-char" | "data-label" => false,
        _ => name
            .strip_prefix("data-")
            .or_else(|| name.strip_prefix("aria-"))
            .is_some_and(|suffix| {
                !suffix.is_empty()
                    && suffix.bytes().all(|byte| {
                        byte.is_ascii_lowercase()
                            || byte.is_ascii_digit()
                            || matches!(byte, b'-' | b'_')
                    })
            }),
    }
}

/// A fixed or contextual list of mention providers for a rich editor.
#[derive(Clone, Debug)]
pub struct MentionProviders(Prop<Option<Providers>>);

impl<const N: usize> From<[MentionProvider; N]> for MentionProviders {
    fn from(providers: [MentionProvider; N]) -> Self {
        Self(Prop::fixed(Some(Providers(providers.into()))))
    }
}

impl From<Vec<MentionProvider>> for MentionProviders {
    fn from(providers: Vec<MentionProvider>) -> Self {
        Self(Prop::fixed(Some(Providers(providers.into()))))
    }
}

impl<F, Fut, T> From<F> for MentionProviders
where
    F: Fn(Context) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<T>> + Send + 'static,
    T: Into<Option<Vec<MentionProvider>>>,
{
    fn from(callback: F) -> Self {
        Self(Prop::from(move |context| {
            let providers = callback(context);
            async move { Ok(providers.await?.into().map(|items| Providers(items.into()))) }
        }))
    }
}

#[derive(Clone, Debug, Default)]
pub(super) struct Providers(Arc<[MentionProvider]>);

impl Providers {
    #[track_caller]
    pub(super) fn new(providers: impl IntoIterator<Item = MentionProvider>) -> Self {
        let providers = Self(providers.into_iter().collect());
        if let Err(error) = providers.validate() {
            panic!("{error}");
        }
        providers
    }

    fn validate(&self) -> Result<(), &'static str> {
        let mut seen = HashSet::new();
        for provider in self.0.iter() {
            if !valid_id(&provider.trigger) || !seen.insert(&provider.trigger) {
                return Err("each mention provider needs a unique, non-empty trigger character");
            }
        }
        Ok(())
    }

    pub(super) async fn props(&self, context: &Context) -> laravel::Result<Vec<Value>> {
        let mut props = Vec::new();
        for provider in self.0.iter() {
            props.push(provider.props(context).await?);
        }
        Ok(props)
    }

    fn get(&self, trigger: &str) -> Option<&MentionProvider> {
        self.0.iter().find(|provider| provider.trigger == trigger)
    }

    pub(super) fn fixed(&self) -> Resolved {
        let mut resolved = Resolved::default();
        for provider in self.0.iter() {
            if provider.labels.is_none()
                && let Some(items) = provider.items.0.value()
            {
                resolved.labels.insert(
                    provider.trigger.clone(),
                    items
                        .iter()
                        .map(|item| (item.id.clone(), item.label.clone()))
                        .collect(),
                );
            }
        }
        resolved
    }

    pub(super) async fn resolve<'a>(
        &self,
        context: &Context,
        mentions: impl Iterator<Item = (&'a str, &'a str)>,
        links: bool,
    ) -> laravel::Result<Resolved> {
        if self.0.is_empty() {
            return Ok(Resolved::default());
        }
        let mut groups = HashMap::<_, Vec<_>>::new();
        let mut seen = HashSet::new();
        for (trigger, id) in mentions {
            if seen.insert((trigger, id)) {
                groups.entry(trigger).or_default().push(id);
            }
        }
        let mut resolved = Resolved::default();
        for provider in self.0.iter() {
            let Some(ids) = groups.get(provider.trigger.as_str()) else {
                continue;
            };
            let labels = resolved.labels.entry(provider.trigger.clone()).or_default();
            if let Some(lookup) = &provider.labels {
                for batch in ids.chunks(MAX_LABELS) {
                    let requested = batch.iter().map(|id| (*id).to_owned()).collect();
                    let items =
                        lookup(context.with_state(context.state().snapshot()), requested).await?;
                    let requested: HashSet<_> = batch.iter().copied().collect();
                    labels.extend(
                        items
                            .into_iter()
                            .filter(|item| requested.contains(item.id.as_str()))
                            .map(|item| (item.id, item.label)),
                    );
                }
            } else {
                let items = provider.items.0.resolve(context).await?;
                labels.extend(
                    items
                        .into_iter()
                        .filter(|item| {
                            seen.contains(&(provider.trigger.as_str(), item.id.as_str()))
                        })
                        .map(|item| (item.id, item.label)),
                );
            }
            if links && let Some(url) = &provider.url {
                for &id in ids {
                    if let Some(label) = labels.get(id)
                        && let Some(link) = url(
                            context.with_state(context.state().snapshot()),
                            id.to_owned(),
                            label.clone(),
                        )
                        .await?
                    {
                        resolved
                            .urls
                            .entry(provider.trigger.clone())
                            .or_default()
                            .insert(id.to_owned(), link);
                    }
                }
            }
        }
        Ok(resolved)
    }
}

type Labels = HashMap<String, HashMap<String, String>>;

#[derive(Default)]
pub(super) struct Resolved {
    labels: Labels,
    urls: Labels,
}

impl Resolved {
    fn label(&self, trigger: &str, id: &str) -> Option<&String> {
        self.labels.get(trigger)?.get(id)
    }

    pub(super) fn text(&self, attrs: &Value) -> String {
        let trigger = attrs["char"].as_str().unwrap_or_default();
        let id = attrs["id"].as_str().unwrap_or_default();
        let label = self.label(trigger, id).map_or(id, String::as_str);
        format!("{trigger}{label}")
    }

    pub(super) fn html(&self, attrs: &Value, storage: bool, links: &RichContent) -> String {
        let trigger = attrs["char"].as_str().unwrap_or_default();
        let id = attrs["id"].as_str().unwrap_or_default();
        let attributes = format!(
            r#"data-type="mention" data-id="{}" data-char="{}""#,
            escape(id),
            escape(trigger)
        );
        let text = if storage {
            String::new()
        } else {
            escape(&self.text(attrs))
        };
        if let Some(url) = self
            .urls
            .get(trigger)
            .and_then(|urls| urls.get(id))
            .filter(|url| links.allows_link(url))
        {
            format!(r#"<a {attributes} href="{}">{text}</a>"#, escape(url))
        } else {
            format!(r"<span {attributes}>{text}</span>")
        }
    }
}

pub(super) fn pairs(document: &Value) -> impl Iterator<Item = (&str, &str)> {
    renderer::nodes(document)
        .filter(|node| node["type"] == "mention")
        .filter_map(|node| {
            Some((
                node["attrs"]["char"].as_str()?,
                node["attrs"]["id"].as_str()?,
            ))
        })
}

#[derive(Clone)]
pub(super) struct Registrations {
    pub shared: Providers,
    pub local: Option<MentionProviders>,
    pub shared_tags: bool,
    pub local_tags: Option<MergeTags>,
}

impl Registrations {
    const CONFLICT: &str = "the `{{` trigger is already used by merge tags";

    fn fixed(&self) -> Option<&Providers> {
        match &self.local {
            None => Some(&self.shared),
            Some(local) => Some(local.0.value()?.as_ref().unwrap_or(&self.shared)),
        }
    }

    pub(super) fn validate(&self) -> Result<(), Vec<String>> {
        if let Some(fixed) = self.fixed() {
            fixed.validate().map_err(|error| vec![error.to_owned()])?;
            let has_tags = match &self.local_tags {
                None => self.shared_tags,
                Some(tags) => tags.0.value().is_some_and(|labels| {
                    labels
                        .as_ref()
                        .map_or(self.shared_tags, |labels| !labels.is_empty())
                }),
            };
            if has_tags && fixed.get("{{").is_some() {
                return Err(vec![Self::CONFLICT.to_owned()]);
            }
        }
        Ok(())
    }

    pub(super) async fn resolve(
        &self,
        context: &Context,
        has_tags: Option<bool>,
    ) -> laravel::Result<Providers> {
        let providers = match &self.local {
            Some(local) => local.0.resolve(context).await?,
            None => None,
        }
        .unwrap_or_else(|| self.shared.clone());
        providers.validate().map_err(laravel::Error::msg)?;
        if providers.get("{{").is_some() {
            let has_tags = match (has_tags, &self.local_tags) {
                (Some(enabled), _) => enabled,
                (None, None) => self.shared_tags,
                (None, Some(tags)) => tags
                    .0
                    .resolve(context)
                    .await?
                    .map_or(self.shared_tags, |labels| !labels.is_empty()),
            };
            if has_tags {
                return Err(laravel::Error::msg(Self::CONFLICT));
            }
        }
        Ok(providers)
    }

    pub(super) fn methods(self) -> BTreeMap<String, Method> {
        if self.fixed().is_some_and(|providers| providers.0.is_empty()) {
            return BTreeMap::new();
        }
        let search = self.clone();
        let search = Method::new(move |context, arguments: Value| {
            let search = search.clone();
            async move {
                let trigger = identifier(&arguments["triggerCharacter"])?;
                let query = arguments["search"]
                    .as_str()
                    .ok_or_else(|| laravel::abort(422))?;
                match search.resolve(&context, None).await?.get(trigger) {
                    Some(provider) => provider.search(&context, query).await,
                    None => Ok(Vec::new()),
                }
            }
        });
        let labels = Method::new(move |context, arguments: Value| {
            let registrations = self.clone();
            async move {
                let mentions = arguments["mentions"]
                    .as_array()
                    .filter(|items| items.len() <= MAX_LABELS)
                    .ok_or_else(|| laravel::abort(422))?;
                let mut pairs = Vec::new();
                for mention in mentions {
                    pairs.push((
                        identifier(&mention["triggerCharacter"])?,
                        identifier(&mention["id"])?,
                    ));
                }
                let providers = registrations.resolve(&context, None).await?;
                Ok(providers
                    .resolve(&context, pairs.into_iter(), false)
                    .await?
                    .labels)
            }
        });
        BTreeMap::from([
            ("getMentionSearchResultsForJs".to_owned(), search),
            ("getMentionLabelsForJs".to_owned(), labels),
        ])
    }

    pub(super) async fn allows_submission(
        &self,
        context: &Context,
        field: &ResolvedField,
        rich_content: &RichContent,
        document: &Value,
    ) -> laravel::Result<bool> {
        if pairs(document).next().is_none() {
            return Ok(true);
        }
        let Some(initial) = field.initial_value() else {
            return Ok(true);
        };
        let resolved = self
            .resolve(context, None)
            .await?
            .resolve(context, pairs(document), false)
            .await?;
        let mut unavailable = HashMap::new();
        for (trigger, id) in pairs(document) {
            if resolved.label(trigger, id).is_none() {
                *unavailable.entry((trigger, id)).or_insert(0_usize) += 1;
            }
        }
        if unavailable.is_empty() {
            return Ok(true);
        }

        // A missing reference may move, but cannot occur more often than in the server fill.
        let original = rich_content.renderer(initial.await?).storage_array();
        for pair in pairs(&original) {
            if let Some(count) = unavailable.get_mut(&pair) {
                *count = count.saturating_sub(1);
            }
        }
        Ok(unavailable.values().all(|&count| count == 0))
    }
}

fn identifier(value: &Value) -> laravel::Result<&str> {
    value
        .as_str()
        .filter(|id| valid_id(id))
        .ok_or_else(|| laravel::abort(422))
}
