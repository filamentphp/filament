use std::collections::BTreeMap;

use serde::{Deserialize, Serialize};
use serde_json::Value;

use super::trigger::check;
use crate::props::{Prop, Props};
use crate::{Context, Width};

/// Where a dropdown opens relative to its trigger.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "kebab-case")]
#[non_exhaustive]
pub enum DropdownPlacement {
    /// Above, centred.
    Top,
    /// Above, aligned with the trigger's start.
    TopStart,
    /// Above, aligned with the trigger's end.
    TopEnd,
    /// To the right, centred.
    Right,
    /// To the right, aligned with the trigger's top.
    RightStart,
    /// To the right, aligned with the trigger's bottom.
    RightEnd,
    /// Below, centred.
    Bottom,
    /// Below, aligned with the trigger's start.
    BottomStart,
    /// Below, aligned with the trigger's end.
    BottomEnd,
    /// To the left, centred.
    Left,
    /// To the left, aligned with the trigger's top.
    LeftStart,
    /// To the left, aligned with the trigger's bottom.
    LeftEnd,
    /// The side with more room when the dropdown opens, as [`Dropdown::auto_placement`] sets.
    Auto,
}

impl From<DropdownPlacement> for Prop<DropdownPlacement> {
    fn from(placement: DropdownPlacement) -> Self {
        Self::fixed(placement)
    }
}

/// How a dropdown opens from its trigger: where, how wide and how tall. An action group opens
/// its actions in one.
#[derive(Clone, Debug, Default)]
pub struct Dropdown {
    placement: Option<Prop<DropdownPlacement>>,
    width: Option<Prop<Width>>,
    offset: Option<Prop<i64>>,
    max_height: Option<Prop<String>>,
    extra_attributes: Vec<Prop<BTreeMap<String, String>>>,
}

impl Dropdown {
    /// Creates a dropdown that opens below its trigger.
    #[must_use]
    pub fn new() -> Self {
        Self::default()
    }

    /// Sets where the dropdown opens relative to the trigger.
    #[must_use]
    pub fn placement(mut self, placement: impl Into<Prop<DropdownPlacement>>) -> Self {
        self.placement = Some(placement.into());
        self
    }

    /// Opens the dropdown on the side with more room.
    #[must_use]
    pub fn auto_placement(self) -> Self {
        self.placement(DropdownPlacement::Auto)
    }

    /// Sets the dropdown's maximum width.
    #[must_use]
    pub fn width(mut self, width: impl Into<Prop<Width>>) -> Self {
        self.width = Some(width.into());
        self
    }

    /// Sets the distance between the trigger and the dropdown, in pixels, as a number or a
    /// closure. An expression fails the render.
    #[must_use]
    pub fn offset(mut self, offset: impl Into<Prop<i64>>) -> Self {
        self.offset = Some(offset.into());
        self
    }

    /// Sets the maximum height as a single CSS length, such as `"20rem"`, after which the
    /// content scrolls, or a closure that works it out. Any other text, or an expression, fails
    /// the render, since the height reaches a style property.
    #[must_use]
    pub fn max_height(mut self, height: impl Into<Prop<String>>) -> Self {
        self.max_height = Some(height.into());
        self
    }

    /// Sets HTML attributes for the dropdown panel, such as `[("data-menu", "tools")]`,
    /// replacing those set before: pairs or a map, or a closure that works them out from the
    /// [`Context`]. An empty value adds an attribute without a value.
    #[must_use]
    pub fn extra_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, String>>>,
    ) -> Self {
        self.extra_attributes = vec![attributes.into()];
        self
    }

    /// Adds HTML attributes for the dropdown panel to those set before, as
    /// [`extra_attributes()`](Self::extra_attributes) takes them. A later `class` joins an
    /// earlier one, and other names replace earlier values.
    #[must_use]
    pub fn merge_extra_attributes(
        mut self,
        attributes: impl Into<Prop<BTreeMap<String, String>>>,
    ) -> Self {
        self.extra_attributes.push(attributes.into());
        self
    }

    /// Adds the settings that are set, failing for one the UI can't draw, including any result
    /// an expression could send the browser. The offset and the maximum height take only fixed
    /// values and closures, as in Laravel PHP, and the maximum height must be a single CSS
    /// length, since it reaches a style property.
    pub(crate) async fn render(
        &self,
        mut props: Props,
        context: &Context,
    ) -> laravel::Result<Props> {
        for (name, expression) in [
            (
                "offset",
                self.offset.as_ref().is_some_and(Prop::is_expression),
            ),
            (
                "max height",
                self.max_height.as_ref().is_some_and(Prop::is_expression),
            ),
        ] {
            if expression {
                return Err(laravel::Error::msg(format!(
                    "a dropdown {name} can't be an expression"
                )));
            }
        }
        if let Some(placement) = &self.placement {
            props = props.prop("dropdownPlacement", placement, context).await?;
        }
        if let Some(width) = &self.width {
            props = props.prop("dropdownWidth", width, context).await?;
        }
        if let Some(offset) = &self.offset {
            props = props.prop("dropdownOffset", offset, context).await?;
        }
        if let Some(height) = &self.max_height {
            props = props.prop("dropdownMaxHeight", height, context).await?;
        }
        check(
            &props,
            "dropdownPlacement",
            self.placement.as_ref(),
            &|value| serde_json::from_value::<DropdownPlacement>(value.clone()).is_ok(),
            false,
        )?;
        check(
            &props,
            "dropdownWidth",
            self.width.as_ref(),
            &|value| serde_json::from_value::<Width>(value.clone()).is_ok(),
            false,
        )?;
        check(
            &props,
            "dropdownOffset",
            self.offset.as_ref(),
            &Value::is_i64,
            false,
        )?;
        check(
            &props,
            "dropdownMaxHeight",
            self.max_height.as_ref(),
            &|value| value.as_str().is_some_and(is_css_length),
            true,
        )?;

        let mut attributes = BTreeMap::<String, String>::new();
        for extra in &self.extra_attributes {
            for (name, value) in extra.resolve(context).await? {
                let value = match attributes.get(&name) {
                    Some(class) if name == "class" => format!("{class} {value}"),
                    _ => value,
                };
                attributes.insert(name, value);
            }
        }
        if !attributes.is_empty() {
            props = props.insert("extraDropdownAttributes", attributes);
        }
        Ok(props)
    }
}

/// A replacement or one-time customization passed to
/// [`ActionGroup::dropdown`](crate::actions::ActionGroup::dropdown).
pub trait DropdownConfiguration {
    /// Returns the new dropdown.
    fn configure(self, current: Dropdown) -> Dropdown;
}

impl DropdownConfiguration for Dropdown {
    fn configure(self, _: Dropdown) -> Dropdown {
        self
    }
}

impl<F: FnOnce(Dropdown) -> Dropdown> DropdownConfiguration for F {
    fn configure(self, current: Dropdown) -> Dropdown {
        self(current)
    }
}

/// Whether `text` is a single CSS length, as `^\d+(\.\d+)?(px|rem|em|vh|dvh|svh|lvh|%)$`
/// matches it.
fn is_css_length(text: &str) -> bool {
    let is_digits = |text: &str| !text.is_empty() && text.bytes().all(|byte| byte.is_ascii_digit());
    ["px", "rem", "em", "vh", "dvh", "svh", "lvh", "%"]
        .iter()
        .filter_map(|unit| text.strip_suffix(unit))
        .any(|number| match number.split_once('.') {
            Some((whole, fraction)) => is_digits(whole) && is_digits(fraction),
            None => is_digits(number),
        })
}
