use std::sync::LazyLock;

use serde_json::{Map, Value, json};

use laravel_core::html::escape;

use super::actions;
use crate::HtmlString;
use crate::forms::SelectOption;
use crate::props::Prop;

// Tailwind's 600 and 400 shades also work outside a panel.
pub(super) static DEFAULTS: LazyLock<Vec<(String, TextColor)>> = LazyLock::new(|| {
    [
        ("slate", "0.446 0.043 257.281", "0.704 0.04 256.788"),
        ("gray", "0.446 0.03 256.802", "0.707 0.022 261.325"),
        ("zinc", "0.442 0.017 285.786", "0.705 0.015 286.067"),
        ("neutral", "0.439 0 0", "0.708 0 0"),
        ("stone", "0.444 0.011 73.639", "0.709 0.01 56.259"),
        ("mauve", "0.435 0.029 321.78", "0.711 0.019 323.02"),
        ("olive", "0.466 0.025 107.3", "0.737 0.021 106.9"),
        ("mist", "0.45 0.017 213.2", "0.723 0.014 214.4"),
        ("taupe", "0.438 0.017 39.3", "0.714 0.014 41.2"),
        ("red", "0.577 0.245 27.325", "0.704 0.191 22.216"),
        ("orange", "0.646 0.222 41.116", "0.75 0.183 55.934"),
        ("amber", "0.666 0.179 58.318", "0.828 0.189 84.429"),
        ("yellow", "0.681 0.162 75.834", "0.852 0.199 91.936"),
        ("lime", "0.648 0.2 131.684", "0.841 0.238 128.85"),
        ("green", "0.627 0.194 149.214", "0.792 0.209 151.711"),
        ("emerald", "0.596 0.145 163.225", "0.765 0.177 163.223"),
        ("teal", "0.6 0.118 184.704", "0.777 0.152 181.912"),
        ("cyan", "0.609 0.126 221.723", "0.789 0.154 211.53"),
        ("sky", "0.588 0.158 241.966", "0.746 0.16 232.661"),
        ("blue", "0.546 0.245 262.881", "0.707 0.165 254.624"),
        ("indigo", "0.511 0.262 276.966", "0.673 0.182 276.935"),
        ("violet", "0.541 0.281 293.009", "0.702 0.183 293.541"),
        ("purple", "0.558 0.288 302.321", "0.714 0.203 305.504"),
        ("fuchsia", "0.591 0.293 322.896", "0.74 0.238 322.16"),
        ("pink", "0.592 0.249 0.584", "0.718 0.202 349.761"),
        ("rose", "0.586 0.253 17.585", "0.712 0.194 13.428"),
    ]
    .into_iter()
    .map(|(name, light, dark)| {
        (
            name.to_owned(),
            TextColor {
                label: Label::Preset(name),
                color: Some(format!("oklch({light})")),
                dark_color: Some(format!("oklch({dark})")),
            },
        )
    })
    .collect()
});

#[derive(Clone, Debug)]
enum Label {
    Preset(&'static str),
    Custom(String),
}

/// A named palette option with separate light and dark shades.
#[derive(Clone, Debug)]
pub struct TextColor {
    label: Label,
    color: Option<String>,
    dark_color: Option<String>,
}

impl TextColor {
    /// Uses the same color in both modes.
    #[must_use]
    pub fn new(label: impl Into<String>, color: impl Into<String>) -> Self {
        Self {
            label: Label::Custom(label.into()),
            color: Some(color.into()),
            dark_color: None,
        }
    }

    /// Sets the shade for dark mode.
    #[must_use]
    pub fn dark_color(mut self, color: impl Into<String>) -> Self {
        self.dark_color = Some(color.into());
        self
    }

    /// The default palette, in picker order.
    #[must_use]
    pub fn defaults() -> Vec<(String, Self)> {
        DEFAULTS.clone()
    }

    /// The option of the color dialog's select for the color `name`: a swatch of both shades
    /// beside its label.
    pub(super) fn into_option(self, name: &str) -> SelectOption {
        let color = self.color.clone().unwrap_or_default();
        let dark = self.dark_color.clone().unwrap_or_else(|| color.clone());
        let label = self.into_label();

        SelectOption::new(
            name,
            HtmlString::new(format!(
                r#"<span class="fi-fo-rich-editor-text-color-select-option"><span class="color" data-color="{}" style="--color: {}; --dark-color: {}"></span><span>{}</span></span>"#,
                escape(name),
                escape(&color),
                escape(&dark),
                escape(&label),
            )),
        )
    }

    pub(super) fn into_label(self) -> String {
        match self.label {
            Label::Preset(name) => {
                actions::form_text("text_color", &format!("color.options.{name}"))
            }
            Label::Custom(label) => label,
        }
    }

    pub(super) fn shades<'a>(&'a self, name: &'a str) -> (&'a str, &'a str) {
        let color = self.color.as_deref().unwrap_or(name);
        (color, self.dark_color.as_deref().unwrap_or(color))
    }
}

impl<T: Into<String>> From<T> for TextColor {
    fn from(label: T) -> Self {
        Self {
            label: Label::Custom(label.into()),
            color: None,
            dark_color: None,
        }
    }
}

impl<K: Into<String>, V: Into<TextColor>, const N: usize> From<[(K, V); N]>
    for Prop<Vec<(String, TextColor)>>
{
    fn from(colors: [(K, V); N]) -> Self {
        Self::fixed(
            colors
                .into_iter()
                .map(|(name, color)| (name.into(), color.into()))
                .collect(),
        )
    }
}

impl From<Vec<(String, TextColor)>> for Prop<Vec<(String, TextColor)>> {
    fn from(colors: Vec<(String, TextColor)>) -> Self {
        Self::fixed(colors)
    }
}

pub(super) fn props(colors: &[(String, TextColor)]) -> Map<String, Value> {
    colors
        .iter()
        .map(|(name, preset)| {
            let (color, dark) = preset.shades(name);
            (name.clone(), json!({"color":color,"darkColor":dark}))
        })
        .collect()
}

pub(super) fn valid(value: &str) -> bool {
    if value.is_empty() || value.len() > 128 {
        return false;
    }
    if let Some(hex) = value.strip_prefix('#') {
        return matches!(hex.len(), 3 | 4 | 6 | 8)
            && hex.bytes().all(|byte| byte.is_ascii_hexdigit());
    }
    if let Some((name, arguments)) = value
        .strip_suffix(')')
        .and_then(|text| text.split_once('('))
    {
        return matches!(
            name.to_ascii_lowercase().as_str(),
            "rgb" | "rgba" | "hsl" | "hsla" | "hwb" | "lab" | "lch" | "oklab" | "oklch" | "color"
        ) && !arguments.is_empty()
            && arguments
                .bytes()
                .all(|byte| byte.is_ascii_alphanumeric() || b".,% +/-".contains(&byte));
    }
    value.bytes().all(|byte| byte.is_ascii_alphabetic())
}
