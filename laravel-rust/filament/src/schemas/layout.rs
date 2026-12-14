use std::collections::BTreeMap;
use std::sync::Arc;

use serde::{Serialize, Serializer};

/// The viewport width from which a column count or span applies.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord, Serialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum Breakpoint {
    /// All widths, until another breakpoint overrides it.
    Default,
    /// At least 40rem.
    Sm,
    /// At least 48rem.
    Md,
    /// At least 64rem.
    Lg,
    /// At least 80rem.
    Xl,
    /// At least 96rem.
    #[serde(rename = "2xl")]
    TwoXl,
}

/// The space between a schema's immediate children.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum Gap {
    /// The usual spacing.
    #[default]
    Default,
    /// Half the usual spacing.
    Compact,
    /// No spacing.
    None,
}

impl Gap {
    pub(super) fn non_default(self) -> Option<Self> {
        (self != Self::Default).then_some(self)
    }
}

/// How many columns a component occupies in its parent schema at a breakpoint.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum Span {
    /// All the columns in the row.
    Full,
    /// A positive count, capped in the browser at the number of available columns.
    #[serde(untagged)]
    Count(usize),
}

/// A column count or span. Pass a number for [`Breakpoint::Lg`] or an array of
/// `(Breakpoint, value)` pairs. Each value applies until the next declared breakpoint.
#[derive(Clone, Debug)]
pub struct Responsive<T>(Option<Arc<BTreeMap<Breakpoint, T>>>);

impl<T> Responsive<T> {
    fn new<const N: usize>(values: [(Breakpoint, T); N]) -> Self {
        assert!(N > 0, "a responsive layout needs at least one breakpoint");
        Self(Some(Arc::new(BTreeMap::from(values))))
    }

    pub(super) fn is_default(&self) -> bool {
        self.0.is_none()
    }
}

impl<T> Default for Responsive<T> {
    fn default() -> Self {
        Self(None)
    }
}

impl<T: Serialize> Serialize for Responsive<T> {
    fn serialize<S: Serializer>(&self, serializer: S) -> Result<S::Ok, S::Error> {
        self.0.as_deref().serialize(serializer)
    }
}

impl From<usize> for Responsive<usize> {
    fn from(count: usize) -> Self {
        if count == 1 {
            return Self::default();
        }
        [(Breakpoint::Lg, count)].into()
    }
}

impl<const N: usize> From<[(Breakpoint, usize); N]> for Responsive<usize> {
    fn from(values: [(Breakpoint, usize); N]) -> Self {
        assert!(
            values.iter().all(|(_, count)| *count > 0),
            "schema columns must be positive"
        );
        Self::new(values)
    }
}

impl From<usize> for Responsive<Span> {
    fn from(count: usize) -> Self {
        if count == 1 {
            return Self::default();
        }
        [(Breakpoint::Lg, Span::Count(count))].into()
    }
}

impl<const N: usize> From<[(Breakpoint, Span); N]> for Responsive<Span> {
    fn from(values: [(Breakpoint, Span); N]) -> Self {
        assert!(
            values.iter().all(|(_, span)| *span != Span::Count(0)),
            "column spans must be positive"
        );
        Self::new(values)
    }
}

#[derive(Clone, Debug, Default, Serialize)]
pub(crate) struct SchemaLayout {
    #[serde(skip_serializing_if = "Responsive::is_default")]
    pub(super) columns: Responsive<usize>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub(super) gap: Option<Gap>,
}

impl SchemaLayout {
    pub(crate) fn with_overrides(
        &self,
        columns: Option<&Responsive<usize>>,
        gap: Option<Gap>,
    ) -> Self {
        Self {
            columns: columns.unwrap_or(&self.columns).clone(),
            gap: gap.map_or(self.gap, Gap::non_default),
        }
    }

    pub(crate) fn is_default(&self) -> bool {
        self.columns.is_default() && self.gap.is_none()
    }
}
