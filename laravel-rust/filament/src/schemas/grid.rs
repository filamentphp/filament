use super::{Component, CustomComponent};

/// An unstyled grid for a child schema.
#[derive(Clone, Debug)]
pub struct Grid {
    component: CustomComponent,
}

crate::component_builders!(Grid);

impl Grid {
    /// Creates a grid with two columns from `Lg` unless it or its schema sets `columns()`.
    #[must_use]
    pub fn new() -> Self {
        let mut component = CustomComponent::new("grid", ());
        component.layout.default_columns = Some(2);
        component.supports_local_items = true;
        Self { component }
    }
}

impl Default for Grid {
    fn default() -> Self {
        Self::new()
    }
}

impl From<Grid> for Component {
    fn from(grid: Grid) -> Self {
        grid.component.into()
    }
}
