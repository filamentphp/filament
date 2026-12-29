use serde_json::Value;

use crate::Color;
use crate::forms::SelectOption;
use crate::props::Prop;

/// Presentation shared by an enum's options, text columns, text entries and icon entries.
///
/// ```
/// use filament::HasLabel;
/// use filament::forms::Select;
/// use laravel::Enum;
///
/// #[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
/// #[serde(rename_all = "snake_case")]
/// enum OrderStatus {
///     Pending,
///     Shipped,
/// }
///
/// impl HasLabel for OrderStatus {
///     fn label(&self) -> String {
///         match self {
///             Self::Pending => "Pending",
///             Self::Shipped => "Shipped",
///         }
///         .to_owned()
///     }
/// }
///
/// Select::new("status").options(OrderStatus::VARIANTS);
/// ```
pub trait HasLabel {
    /// The text the user sees. A blank label uses the serialized value as a readable label.
    fn label(&self) -> String {
        String::new()
    }

    /// The text or badge color.
    fn color(&self) -> Option<Color> {
        None
    }

    /// The icon beside the text.
    fn icon(&self) -> Option<String> {
        None
    }

    /// Supporting text below the option label.
    fn description(&self) -> Option<String> {
        None
    }
}

/// An absent setting inherits the variant's style. An explicit `None` suppresses it.
#[derive(Clone, Debug, Default)]
pub(crate) struct TextStyle {
    pub color: Option<Prop<Option<Color>>>,
    pub icon: Option<Prop<Option<String>>>,
}

impl TextStyle {
    pub fn is_local(&self) -> bool {
        self.color.as_ref().is_none_or(Prop::is_local)
            && self.icon.as_ref().is_none_or(Prop::is_local)
    }

    pub fn color(&self, option: Option<&SelectOption>) -> Prop<Option<Color>> {
        self.color.clone().unwrap_or_else(|| {
            Prop::fixed(
                option
                    .and_then(SelectOption::variant)
                    .and_then(HasLabel::color),
            )
        })
    }

    pub fn icon(&self, option: Option<&SelectOption>) -> Prop<Option<String>> {
        self.icon.clone().unwrap_or_else(|| {
            Prop::fixed(
                option
                    .and_then(SelectOption::variant)
                    .and_then(HasLabel::icon),
            )
        })
    }
}

pub(crate) fn option_for<'a>(
    options: &'a [SelectOption],
    state: &Value,
) -> Option<&'a SelectOption> {
    if state.is_null() || state.is_array() {
        return None;
    }
    options.iter().find(|option| {
        option.variant().is_some() && (option.key() == state || state == option.value())
    })
}
