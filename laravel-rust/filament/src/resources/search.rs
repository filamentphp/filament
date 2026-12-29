#[cfg(feature = "database")]
use std::any::Any;
use std::collections::BTreeMap;
#[cfg(feature = "database")]
use std::fmt;
use std::sync::Arc;

#[cfg(feature = "database")]
use laravel::db::{self, Builder, Condition};
#[cfg(feature = "database")]
use laravel::model::Model;
#[cfg(feature = "database")]
use laravel_database::db::BuilderInternals;
use serde_json::Value;

use super::{Rule, invalid_selection};
#[cfg(feature = "database")]
use super::{SelectedField, matches_keys};
#[cfg(feature = "database")]
use crate::tables::PaginationMode;

pub(crate) const MAX_SEARCH_LENGTH: usize = 1000;

#[cfg(feature = "database")]
type Match<A> =
    dyn Fn(&A, &dyn Any, &str, PaginationMode) -> laravel::Result<Option<Condition>> + Send + Sync;

#[cfg(feature = "database")]
pub(crate) struct SearchQuery<A>(Box<Match<A>>);

#[cfg(feature = "database")]
impl<A> SearchQuery<A> {
    pub fn new<M: Model>(
        modify: impl Fn(&A, Builder<M>, &str) -> Builder<M> + Send + Sync + 'static,
    ) -> Arc<Self> {
        Arc::new(Self(Box::new(move |access, scope, search, mode| {
            let scope = scope
                .downcast_ref::<Builder<M>>()
                .ok_or_else(|| laravel::Error::msg("search query belongs to a different model"))?;
            // Match keys inside the outer scope even when the callback replaces its builder.
            let matching = modify(access, scope.clone(), search);
            // An unchanged alternative would match every key. A replacement builder or a
            // join can still narrow the query without changing its number of filters.
            if matching.filters().len() == scope.filters().len() {
                let before = scope.to_sql()?;
                let after = matching.clone().unordered().to_sql()?;
                if before.text() == after.text() && before.bindings() == after.bindings() {
                    return Ok(None);
                }
            }
            matches_keys(matching, mode, None).map(Some)
        })))
    }
}

#[cfg(feature = "database")]
impl<A> fmt::Debug for SearchQuery<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("SearchQuery")
            .finish_non_exhaustive()
    }
}

/// Alternative matches for each word in one input.
pub(crate) struct Targets<A> {
    pub columns: Vec<&'static str>,
    #[cfg(feature = "database")]
    pub queries: Vec<(Option<&'static str>, Arc<SearchQuery<A>>)>,
    pub split: Option<Arc<Rule<A, bool>>>,
}

impl<A> Targets<A> {
    pub fn new(split: Option<Arc<Rule<A, bool>>>) -> Self {
        Self {
            columns: Vec::new(),
            #[cfg(feature = "database")]
            queries: Vec::new(),
            split,
        }
    }

    pub fn is_empty(&self) -> bool {
        #[cfg(feature = "database")]
        if !self.queries.is_empty() {
            return false;
        }
        self.columns.is_empty()
    }

    #[cfg(feature = "database")]
    fn apply<M: Model>(
        &self,
        mut query: Builder<M>,
        scope: &Builder<M>,
        access: &A,
        mode: PaginationMode,
        words: &[String],
        required: &mut Vec<&'static str>,
    ) -> laravel::Result<Builder<M>> {
        if words.is_empty() {
            return Ok(query);
        }
        let mut columns = Vec::new();
        for &name in &self.columns {
            let field = SelectedField::<M>::new(name.into())?.column;
            required.push(field.field);
            columns.push(db::col(format!("{}.{}", M::META.table, field.name)));
        }
        for word in words {
            let mut alternatives: Vec<_> = columns
                .iter()
                .map(|column| column.clone().contains(word))
                .collect();
            for (_, callback) in &self.queries {
                alternatives.extend((callback.0)(access, scope, word, mode)?);
            }
            query = query.filter(db::any_present(alternatives));
        }
        Ok(query)
    }
}

pub(crate) struct ListSearch<A> {
    pub enabled: bool,
    pub global: Targets<A>,
    pub individual: BTreeMap<&'static str, Targets<A>>,
    #[cfg(feature = "database")]
    pub using: Option<Arc<SearchQuery<A>>>,
    pub search: Option<String>,
    pub search_words: Vec<String>,
    pub column_searches: BTreeMap<String, String>,
    pub column_search_words: BTreeMap<String, Vec<String>>,
}

impl<A> ListSearch<A> {
    pub fn new(split: Option<Arc<Rule<A, bool>>>) -> Self {
        Self {
            enabled: false,
            global: Targets::new(split),
            individual: BTreeMap::new(),
            #[cfg(feature = "database")]
            using: None,
            search: None,
            search_words: Vec::new(),
            column_searches: BTreeMap::new(),
            column_search_words: BTreeMap::new(),
        }
    }

    pub fn resolve(
        &mut self,
        access: &A,
        search: Option<&str>,
        columns: &BTreeMap<String, String>,
    ) -> laravel::Result<()> {
        let split = self
            .global
            .split
            .as_ref()
            .is_none_or(|rule| (rule.0)(access));
        if let Some(value) = search {
            if !self.enabled {
                return Err(invalid_selection("search"));
            }
            if let Some(value) = term(value, "search")? {
                self.search_words = search_words(value, split);
                self.search = Some(value.to_owned());
            }
        }
        for (name, value) in columns {
            let field = format!("columnSearches.{name}");
            let targets = self
                .individual
                .get(name.as_str())
                .ok_or_else(|| invalid_selection(&field))?;
            if let Some(value) = term(value, &field)? {
                let split = targets
                    .split
                    .as_ref()
                    .map_or(split, |rule| (rule.0)(access));
                self.column_searches.insert(name.clone(), value.to_owned());
                self.column_search_words
                    .insert(name.clone(), search_words(value, split));
            }
        }
        Ok(())
    }

    #[cfg(feature = "database")]
    pub fn apply<M: Model>(
        &self,
        mut query: Builder<M>,
        access: &A,
        mode: PaginationMode,
        required: &mut Vec<&'static str>,
    ) -> laravel::Result<Builder<M>> {
        if self.search.is_none() && self.column_search_words.is_empty() {
            return Ok(query);
        }
        // Each alternative starts from the same authorized, filtered list.
        let scope = query.clone().unordered();
        for (name, words) in &self.column_search_words {
            query = self.individual[name.as_str()]
                .apply(query, &scope, access, mode, words, required)?;
        }
        if let (Some(callback), Some(search)) = (&self.using, &self.search) {
            return Ok(query.filter((callback.0)(access, &scope, search, mode)?));
        }
        self.global
            .apply(query, &scope, access, mode, &self.search_words, required)
    }
}

pub(crate) fn column_searches(value: Option<&Value>) -> laravel::Result<BTreeMap<String, String>> {
    let Some(value) = value else {
        return Ok(BTreeMap::new());
    };
    let values = value
        .as_object()
        .ok_or_else(|| invalid_selection("columnSearches"))?;
    values
        .iter()
        .map(|(name, value)| {
            let term = value
                .as_str()
                .ok_or_else(|| invalid_selection(format!("columnSearches.{name}")))?;
            Ok((name.clone(), term.to_owned()))
        })
        .collect()
}

fn separator(character: char) -> bool {
    character.is_whitespace() || matches!(character, '\u{3164}' | '\u{1160}')
}

fn term<'a>(value: &'a str, field: &str) -> laravel::Result<Option<&'a str>> {
    if value.contains('\0') || value.chars().count() > MAX_SEARCH_LENGTH {
        return Err(invalid_selection(field));
    }
    let value = value.trim_matches(separator);
    Ok((!value.is_empty()).then_some(value))
}

fn search_words(term: &str, split: bool) -> Vec<String> {
    if !split {
        return vec![term.to_owned()];
    }
    let mut words = Vec::new();
    let mut parts = term.split(separator).filter(|part| !part.is_empty());
    while let Some(part) = parts.next() {
        let word = if let Some(start) = part.strip_prefix('"') {
            let mut word = start.to_owned();
            while !word.ends_with('"') {
                let Some(next) = parts.next() else { break };
                word.push(' ');
                word.push_str(next);
            }
            if word.ends_with('"') {
                word.pop();
            }
            word.replace("\"\"", "\"")
        } else {
            part.to_owned()
        };
        if !word.trim().is_empty() {
            words.push(word);
            if words.len() > 50 {
                return vec![term.to_owned()];
            }
        }
    }
    words
}
