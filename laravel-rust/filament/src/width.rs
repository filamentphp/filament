use serde::{Deserialize, Serialize};

use crate::props::Prop;

/// A maximum width on Tailwind's scale, such as a modal's or a dropdown's.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[non_exhaustive]
pub enum Width {
    /// The `3xs` width.
    #[serde(rename = "3xs")]
    ThreeExtraSmall,
    /// The `2xs` width.
    #[serde(rename = "2xs")]
    TwoExtraSmall,
    /// The `xs` width.
    #[serde(rename = "xs")]
    ExtraSmall,
    /// The `sm` width.
    #[serde(rename = "sm")]
    Small,
    /// The `md` width.
    #[serde(rename = "md")]
    Medium,
    /// The `lg` width.
    #[serde(rename = "lg")]
    Large,
    /// The `xl` width.
    #[serde(rename = "xl")]
    ExtraLarge,
    /// The `2xl` width.
    #[serde(rename = "2xl")]
    TwoExtraLarge,
    /// The `3xl` width.
    #[serde(rename = "3xl")]
    ThreeExtraLarge,
    /// The `4xl` width.
    #[serde(rename = "4xl")]
    FourExtraLarge,
    /// The `5xl` width.
    #[serde(rename = "5xl")]
    FiveExtraLarge,
    /// The `6xl` width.
    #[serde(rename = "6xl")]
    SixExtraLarge,
    /// The `7xl` width.
    #[serde(rename = "7xl")]
    SevenExtraLarge,
    /// The `none` width.
    #[serde(rename = "none")]
    None,
    /// The `full` width.
    #[serde(rename = "full")]
    Full,
    /// The `min` width.
    #[serde(rename = "min")]
    MinContent,
    /// The `max` width.
    #[serde(rename = "max")]
    MaxContent,
    /// The `fit` width.
    #[serde(rename = "fit")]
    FitContent,
    /// The `prose` width.
    #[serde(rename = "prose")]
    Prose,
    /// The `container` width.
    #[serde(rename = "container")]
    Container,
    /// The `screen-sm` width.
    #[serde(rename = "screen-sm")]
    ScreenSmall,
    /// The `screen-md` width.
    #[serde(rename = "screen-md")]
    ScreenMedium,
    /// The `screen-lg` width.
    #[serde(rename = "screen-lg")]
    ScreenLarge,
    /// The `screen-xl` width.
    #[serde(rename = "screen-xl")]
    ScreenExtraLarge,
    /// The `screen-2xl` width.
    #[serde(rename = "screen-2xl")]
    ScreenTwoExtraLarge,
    /// The `screen` width.
    #[serde(rename = "screen")]
    Screen,
}

impl From<Width> for Prop<Width> {
    fn from(value: Width) -> Self {
        Self::fixed(value)
    }
}
