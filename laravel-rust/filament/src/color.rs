use serde::de::{Error, value};
use serde::{Deserialize, Deserializer, Serialize};

use crate::props::Prop;

/// A semantic color, a Tailwind CSS 4.1 palette, or a stylesheet name.
///
/// Use [`Color::named`] for custom names rather than passing strings directly:
///
/// ```compile_fail
/// # use filament::schemas::Text;
/// Text::new("Enterprise").color("navy");
/// ```
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "kebab-case")]
#[non_exhaustive]
pub enum Color {
    /// Neutral text, which is the default.
    #[default]
    Gray,
    /// The panel's primary color.
    Primary,
    /// A successful outcome.
    Success,
    /// Informational content.
    Info,
    /// A warning.
    Warning,
    /// An error or destructive outcome.
    Danger,
    /// Red.
    Red,
    /// Orange.
    Orange,
    /// Amber.
    Amber,
    /// Yellow.
    Yellow,
    /// Lime.
    Lime,
    /// Green.
    Green,
    /// Emerald.
    Emerald,
    /// Teal.
    Teal,
    /// Cyan.
    Cyan,
    /// Sky.
    Sky,
    /// Blue.
    Blue,
    /// Indigo.
    Indigo,
    /// Violet.
    Violet,
    /// Purple.
    Purple,
    /// Fuchsia.
    Fuchsia,
    /// Pink.
    Pink,
    /// Rose.
    Rose,
    /// Slate.
    Slate,
    /// Zinc.
    Zinc,
    /// Neutral.
    Neutral,
    /// Stone.
    Stone,
    /// A custom stylesheet name created with [`Color::named`].
    #[serde(untagged)]
    #[non_exhaustive]
    Named(#[serde(deserialize_with = "deserialize_name")] String),
}

impl Color {
    /// Returns the matching built-in color or a custom stylesheet name, without checking
    /// that its variables exist.
    ///
    /// # Panics
    ///
    /// Panics when the name doesn't match `[a-z][a-z0-9-]*`.
    #[must_use]
    pub fn named(name: impl Into<String>) -> Self {
        Self::deserialize(value::StringDeserializer::<value::Error>::new(name.into()))
            .expect("invalid color name")
    }
}

impl From<Color> for Prop<Color> {
    fn from(color: Color) -> Self {
        Self::fixed(color)
    }
}

impl From<Color> for Prop<Option<Color>> {
    fn from(color: Color) -> Self {
        Self::fixed(Some(color))
    }
}

impl From<Option<Color>> for Prop<Option<Color>> {
    fn from(color: Option<Color>) -> Self {
        Self::fixed(color)
    }
}

fn deserialize_name<'de, D: Deserializer<'de>>(deserializer: D) -> Result<String, D::Error> {
    let name = String::deserialize(deserializer)?;

    if name.as_bytes().first().is_some_and(u8::is_ascii_lowercase)
        && name.bytes().all(|character| {
            character.is_ascii_lowercase() || character.is_ascii_digit() || character == b'-'
        })
    {
        Ok(name)
    } else {
        Err(D::Error::custom("invalid color name"))
    }
}
