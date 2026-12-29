use std::collections::BTreeMap;
use std::sync::Arc;

use serde::{Deserialize, Serialize, Serializer};

use crate::Alignment;
use crate::props::Prop;

/// The viewport width from which a column count or span applies.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord, Serialize, Deserialize)]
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

impl From<Breakpoint> for Prop<Breakpoint> {
    fn from(breakpoint: Breakpoint) -> Self {
        Self::fixed(breakpoint)
    }
}

/// The space between a schema's immediate children, from `gap()` and `dense()`. Each is
/// `None` until set, so a component's setting overrides only that one of its schema's.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub(crate) struct Spacing {
    pub(crate) gap: Option<bool>,
    pub(crate) dense: Option<bool>,
}

impl Spacing {
    fn over(self, schema: Self) -> Self {
        Self {
            gap: self.gap.or(schema.gap),
            dense: self.dense.or(schema.dense),
        }
    }

    fn wire(self) -> Option<&'static str> {
        if self.gap == Some(false) {
            Some("none")
        } else if self.dense == Some(true) {
            Some("compact")
        } else {
            None
        }
    }

    #[expect(
        clippy::trivially_copy_pass_by_ref,
        reason = "serde's `skip_serializing_if` passes a reference"
    )]
    pub(crate) fn is_default(&self) -> bool {
        self.wire().is_none()
    }
}

impl Serialize for Spacing {
    fn serialize<S: Serializer>(&self, serializer: S) -> Result<S::Ok, S::Error> {
        self.wire().serialize(serializer)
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
        Self(Some(Arc::new(BTreeMap::from(values))))
    }

    pub(crate) fn is_default(&self) -> bool {
        self.0.is_none()
    }

    #[doc(hidden)]
    pub fn merge(&mut self, values: Self)
    where
        T: Copy,
    {
        if let (Some(current), Some(next)) = (&mut self.0, &values.0) {
            Arc::make_mut(current).extend(next.iter());
        } else {
            *self = values;
        }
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

impl Responsive<usize> {
    pub(crate) fn remove(&mut self, breakpoint: Breakpoint) {
        if let Some(columns) = &mut self.0 {
            Arc::make_mut(columns).remove(&breakpoint);
            if columns.is_empty() {
                self.0 = None;
            }
        }
    }

    pub(crate) fn merge_columns(&mut self, columns: Self) {
        // A standalone grid omits a count of one, but it still overrides `Lg` here.
        self.merge(if columns.is_default() {
            [(Breakpoint::Lg, 1)].into()
        } else {
            columns.checked()
        });
    }

    /// Whether there's a breakpoint and every column count is positive.
    pub(crate) fn is_valid(&self) -> bool {
        self.0
            .as_deref()
            .is_none_or(|counts| !counts.is_empty() && counts.values().all(|count| *count > 0))
    }

    /// The column counts, checked when a setter takes them.
    pub(crate) fn checked(self) -> Self {
        assert!(
            self.0.as_deref().is_none_or(|counts| !counts.is_empty()),
            "a responsive layout needs at least one breakpoint"
        );
        assert!(self.is_valid(), "schema columns must be positive");
        self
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
        Self::new(values)
    }
}

impl From<Responsive<usize>> for Prop<Responsive<usize>> {
    fn from(columns: Responsive<usize>) -> Self {
        Self::fixed(columns.checked())
    }
}

impl From<usize> for Prop<Responsive<usize>> {
    fn from(count: usize) -> Self {
        Self::fixed(Responsive::from(count).checked())
    }
}

impl<const N: usize> From<[(Breakpoint, usize); N]> for Prop<Responsive<usize>> {
    fn from(values: [(Breakpoint, usize); N]) -> Self {
        Self::fixed(Responsive::from(values).checked())
    }
}

impl From<usize> for Responsive<Span> {
    fn from(count: usize) -> Self {
        [
            (Breakpoint::Default, Span::Count(1)),
            (Breakpoint::Lg, Span::Count(count)),
        ]
        .into()
    }
}

impl<const N: usize> From<[(Breakpoint, Span); N]> for Responsive<Span> {
    fn from(values: [(Breakpoint, Span); N]) -> Self {
        assert!(N > 0, "a responsive layout needs at least one breakpoint");
        assert!(
            values.iter().all(|(_, span)| *span != Span::Count(0)),
            "column spans must be positive"
        );
        Self::new(values)
    }
}

#[derive(Clone, Debug, Default, Serialize)]
pub(crate) struct SchemaLayout {
    #[serde(skip_serializing_if = "Option::is_none")]
    pub(super) alignment: Option<Alignment>,
    #[serde(skip_serializing_if = "Responsive::is_default")]
    pub(super) columns: Responsive<usize>,
    #[serde(rename = "gap", skip_serializing_if = "Spacing::is_default")]
    pub(super) spacing: Spacing,
}

impl SchemaLayout {
    pub(crate) fn with_overrides(
        &self,
        columns: Option<&Responsive<usize>>,
        spacing: Spacing,
    ) -> Self {
        Self {
            alignment: self.alignment,
            columns: columns.unwrap_or(&self.columns).clone(),
            spacing: spacing.over(self.spacing),
        }
    }

    pub(crate) fn is_default(&self) -> bool {
        self.alignment.is_none() && self.columns.is_default() && self.spacing.is_default()
    }
}
