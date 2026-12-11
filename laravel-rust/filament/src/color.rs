use serde::{Deserialize, Serialize};

use crate::props::Prop;

/// A semantic palette or registered stylesheet name.
///
/// Raw strings aren't color choices. Obtain a custom choice from [`ColorRegistration::color`]:
///
/// ```compile_fail
/// # use filament::schema::Text;
/// Text::new("Enterprise").color("navy");
/// ```
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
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
    /// A registered name, checked against the page's registry by the renderer.
    #[serde(untagged)]
    Registered(String),
}

impl From<Color> for Prop<Color> {
    fn from(color: Color) -> Self {
        Self::fixed(color)
    }
}

/// A stylesheet name and format, without color values.
#[derive(Clone, Debug, Serialize)]
pub struct ColorRegistration {
    name: String,
    #[serde(flatten)]
    format: ColorFormat,
}

impl ColorRegistration {
    /// Registers one exact shade for both modes, defined as `--{name}` in CSS.
    ///
    /// # Panics
    ///
    /// Panics when the name doesn't match `[a-z][a-z0-9-]*`.
    #[must_use]
    pub fn single(name: impl Into<String>) -> Self {
        Self::new(name, ColorFormat::Single)
    }

    /// Registers explicit light and dark shades, defined as `--{name}-light` and `--{name}-dark`.
    ///
    /// # Panics
    ///
    /// Panics when the name doesn't match `[a-z][a-z0-9-]*`.
    #[must_use]
    pub fn pair(name: impl Into<String>) -> Self {
        Self::new(name, ColorFormat::Pair)
    }

    /// Registers existing stylesheet shades, defined as `--{name}-{shade}`.
    ///
    /// # Panics
    ///
    /// Panics for an invalid name, an empty palette, or shades that repeat or exceed 1000.
    #[must_use]
    pub fn palette(name: impl Into<String>, shades: impl IntoIterator<Item = u16>) -> Self {
        let shades: Vec<_> = shades.into_iter().collect();

        assert!(!shades.is_empty(), "a palette needs shades");

        for (index, shade) in shades.iter().enumerate() {
            assert!(
                *shade <= 1000 && !shades[..index].contains(shade),
                "palette shades must be distinct integers from 0 to 1000"
            );
        }

        Self::new(name, ColorFormat::Palette { shades })
    }

    /// Returns the typed name accepted by Text settings, callbacks and expressions.
    #[must_use]
    pub fn color(&self) -> Color {
        Color::Registered(self.name.clone())
    }

    pub(crate) fn name(&self) -> &str {
        &self.name
    }

    fn new(name: impl Into<String>, format: ColorFormat) -> Self {
        let name = name.into();

        assert!(
            name.as_bytes().first().is_some_and(u8::is_ascii_lowercase)
                && name.bytes().all(|character| character.is_ascii_lowercase()
                    || character.is_ascii_digit()
                    || character == b'-'),
            "invalid color name {name:?}"
        );

        Self { name, format }
    }
}

#[derive(Clone, Debug, Serialize)]
#[serde(tag = "format", rename_all = "lowercase")]
enum ColorFormat {
    Single,
    Pair,
    Palette { shades: Vec<u16> },
}
