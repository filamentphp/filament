use super::Column;
use crate::has_label::TextStyle;
use crate::props::Prop;
use crate::resources::AttributeName;
use crate::{Attributes, Color, Context};

/// Displays an attribute or computed value as text or badges.
#[derive(Debug)]
pub struct TextColumn<A = Context> {
    column: Column<A>,
}

impl<A> TextColumn<A> {
    /// Accepts a field name or model column.
    ///
    /// # Panics
    /// Panics if the name gives a blank label.
    #[must_use]
    pub fn new(name: impl Into<AttributeName>) -> Self {
        Self {
            column: Column::custom(name, "text-column"),
        }
    }

    /// Binds the column to the attribute that `case` describes, with the attribute's label.
    /// It's sortable when the attribute's `sortable()` is fixed at `true`.
    #[must_use]
    pub fn from_attribute(case: impl Attributes) -> Self {
        Self {
            column: Column::custom_from_attribute(case, "text-column"),
        }
    }

    /// Shows the value of the attribute that `case` describes on the link to a relationship
    /// table's owner, such as a member's role on a team, with the attribute's label. It's shown
    /// only when the attribute's view decision allows it on the owner.
    #[cfg(feature = "database")]
    #[must_use]
    pub fn from_pivot_attribute(case: impl Attributes) -> Self {
        Self {
            column: Column::custom_from_pivot_attribute(case, "text-column"),
        }
    }

    fn text(&mut self) -> &mut TextSettings {
        self.column.cell.text.get_or_insert_default()
    }

    /// Displays each value as a badge. A callback runs once for the cell.
    #[must_use]
    pub fn badge(mut self, condition: impl Into<Prop<bool>>) -> Self {
        self.text().badge = Some(condition.into());
        self
    }

    /// Sets the color of each value. A callback reads the value with [`Context::column_state`].
    #[must_use]
    pub fn color(mut self, color: impl Into<Prop<Color>>) -> Self {
        self.text().style.color = Some(color.into().optional());
        self
    }

    /// Removes the text color, including one supplied by an enum.
    #[must_use]
    pub fn without_color(mut self) -> Self {
        self.text().style.color = Some(Prop::fixed(None));
        self
    }

    /// Sets the icon of each value. A callback reads the value with [`Context::column_state`].
    #[must_use]
    pub fn icon(mut self, icon: impl Into<Prop<String>>) -> Self {
        self.text().style.icon = Some(icon.into().optional());
        self
    }

    /// Removes the icon, including one supplied by an enum.
    #[must_use]
    pub fn without_icon(mut self) -> Self {
        self.text().style.icon = Some(Prop::fixed(None));
        self
    }
}

crate::column_builders!(TextColumn);

#[derive(Default)]
pub(super) struct TextSettings {
    pub badge: Option<Prop<bool>>,
    pub style: TextStyle,
}
