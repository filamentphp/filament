use std::collections::BTreeMap;
use std::fmt;
use std::sync::Arc;

use super::{AttributeName, RecordList};

type ListModifier<A> = Arc<dyn Fn(&A, RecordList<A>) -> RecordList<A> + Send + Sync>;

/// The record and list reads that an [`Api`](super::Api) or a
/// [`DataSource`](super::DataSource) narrows.
#[derive(Clone)]
pub(crate) struct Reads<A> {
    pub(super) enabled: bool,
    pub(super) record: bool,
    pub(super) record_only: Option<Vec<AttributeName>>,
    pub(super) default_list: DefaultList<A>,
    pub(super) lists: Vec<&'static str>,
    pub(super) list_modifiers: BTreeMap<&'static str, ListModifier<A>>,
    pub(super) only: Option<Vec<AttributeName>>,
}

impl<A> Reads<A> {
    pub(super) fn new() -> Self {
        Self {
            enabled: true,
            record: true,
            record_only: None,
            default_list: DefaultList::Enabled(true),
            lists: Vec::new(),
            list_modifiers: BTreeMap::new(),
            only: None,
        }
    }

    /// The attributes a lookup by key may return, intersecting `only()` and `record_only()`.
    pub(super) fn record_fields(&self) -> Option<Vec<AttributeName>> {
        let (Some(only), Some(record)) = (&self.only, &self.record_only) else {
            return self.record_only.as_ref().or(self.only.as_ref()).cloned();
        };
        Some(
            only.iter()
                .copied()
                .filter(|field| record.iter().any(|requested| requested.name == field.name))
                .collect(),
        )
    }

    /// Whether the default list is published.
    pub(super) fn has_default_list(&self) -> bool {
        !matches!(self.default_list, DefaultList::Enabled(false))
    }

    /// Whether a callback adjusts the named list, or the default list for `None`.
    pub(super) fn has_list_modifier(&self, name: Option<&str>) -> bool {
        match name {
            Some(name) => self.list_modifiers.contains_key(name),
            None => matches!(self.default_list, DefaultList::Using(_)),
        }
    }

    /// The fields that a list's fixed settings narrow its response to, if any.
    pub(super) fn route_only(&self, name: Option<&str>) -> Option<&[AttributeName]> {
        match (name, &self.default_list) {
            (None, DefaultList::Custom(list)) => list.only.as_deref(),
            _ => None,
        }
    }

    pub(super) fn list_settings(
        &self,
        access: &A,
        name: Option<&str>,
    ) -> Option<Arc<RecordList<A>>> {
        let modify = match name {
            Some(name) => self.list_modifiers.get(name)?,
            None => match &self.default_list {
                DefaultList::Enabled(_) => return None,
                DefaultList::Custom(list) => return Some(Arc::clone(list)),
                DefaultList::Using(modify) => modify,
            },
        };
        Some(Arc::new(modify(access, RecordList::new())))
    }
}

impl<A> fmt::Debug for Reads<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Reads")
            .field("enabled", &self.enabled)
            .field("record", &self.record)
            .field("lists", &self.lists)
            .finish_non_exhaustive()
    }
}

/// Generates the narrowing setters shared by [`Api`](super::Api) and
/// [`DataSource`](super::DataSource), which keep their settings in a `reads` field.
macro_rules! read_builders {
    ($type:ident) => {
        impl<A> $type<A> {
            /// Enables or disables every read without changing its settings.
            #[must_use]
            pub fn enabled(mut self, condition: bool) -> Self {
                self.reads.enabled = condition;
                self
            }

            /// Enables or disables lookup by primary key.
            #[must_use]
            pub fn record(mut self, condition: bool) -> Self {
                self.reads.record = condition;
                self
            }

            /// Further limits lookups by primary key without affecting lists.
            #[must_use]
            pub fn record_only<Kind>(
                mut self,
                names: impl $crate::resources::IntoAttributeNames<'static, Kind>,
            ) -> Self {
                self.reads.record_only = Some(names.into_attribute_names());
                self
            }

            /// Restores the attributes `only()` allows for lookups.
            #[must_use]
            pub fn without_record_only(mut self) -> Self {
                self.reads.record_only = None;
                self
            }

            /// Customizes the default list with fixed settings or a callback receiving the
            /// caller and a fresh list. A boolean clears the override and enables or disables
            /// the default list.
            #[must_use]
            pub fn default_list(
                mut self,
                list: impl Into<$crate::resources::DefaultList<A>>,
            ) -> Self {
                self.reads.default_list = list.into();
                self
            }

            /// Replaces the published named lists.
            #[must_use]
            pub fn lists(mut self, lists: impl IntoIterator<Item = &'static str>) -> Self {
                self.reads.lists = lists.into_iter().collect();
                self
            }

            /// Configures a named list each time it's read, without publishing it.
            #[must_use]
            pub fn modify_list_using(
                mut self,
                name: &'static str,
                modify: impl Fn(
                    &A,
                    $crate::resources::RecordList<A>,
                ) -> $crate::resources::RecordList<A>
                + Send
                + Sync
                + 'static,
            ) -> Self {
                self.reads
                    .list_modifiers
                    .insert(name, ::std::sync::Arc::new(modify));
                self
            }

            /// Restores a named list's settings without unpublishing it.
            #[must_use]
            pub fn without_modify_list_using(mut self, name: &str) -> Self {
                self.reads.list_modifiers.remove(name);
                self
            }

            /// Limits both lookups and lists to these readable fields or model columns.
            #[must_use]
            pub fn only<Kind>(
                mut self,
                names: impl $crate::resources::IntoAttributeNames<'static, Kind>,
            ) -> Self {
                self.reads.only = Some(names.into_attribute_names());
                self
            }

            /// Restores the attributes allowed by the resource and list.
            #[must_use]
            pub fn without_only(mut self) -> Self {
                self.reads.only = None;
                self
            }
        }
    };
}

pub(super) use read_builders;

#[derive(Clone)]
pub enum DefaultList<A> {
    Enabled(bool),
    Custom(Arc<RecordList<A>>),
    Using(ListModifier<A>),
}

impl<A: fmt::Debug> fmt::Debug for DefaultList<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Enabled(enabled) => formatter.debug_tuple("Enabled").field(enabled).finish(),
            Self::Custom(list) => formatter.debug_tuple("Custom").field(list).finish(),
            Self::Using(_) => formatter.write_str("Using(..)"),
        }
    }
}

impl<A> From<bool> for DefaultList<A> {
    fn from(enabled: bool) -> Self {
        Self::Enabled(enabled)
    }
}

impl<A> From<RecordList<A>> for DefaultList<A> {
    fn from(list: RecordList<A>) -> Self {
        Self::Custom(Arc::new(list))
    }
}

impl<A, F: Fn(&A, RecordList<A>) -> RecordList<A> + Send + Sync + 'static> From<F>
    for DefaultList<A>
{
    fn from(modify: F) -> Self {
        Self::Using(Arc::new(modify))
    }
}
