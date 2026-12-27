use serde::{Deserialize, Serialize};

use crate::props::Prop;

/// Where a [`Repeater`](crate::forms::Repeater)'s add button or an
/// [`Entry`](crate::infolists::Entry)'s value sits.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
#[non_exhaustive]
pub enum Alignment {
    /// At the start of the line, as by default.
    #[default]
    Start,
    /// At the left, whatever the text direction.
    Left,
    /// In the middle.
    Center,
    /// At the end of the line.
    End,
    /// At the right, whatever the text direction.
    Right,
    /// Stretched to fill the line.
    Justify,
    /// Spread across the line, with the space between.
    Between,
}

impl From<Alignment> for Prop<Alignment> {
    fn from(alignment: Alignment) -> Self {
        Self::fixed(alignment)
    }
}
