use std::fmt;
use std::sync::Arc;

use serde::Serialize;

use super::FiltersLayout;
use crate::actions::Action;
use crate::schemas::{Component, CustomComponent, Responsive};

/// Displays a selection of the table's filter controls.
#[derive(Clone, Debug)]
pub struct Filters {
    component: CustomComponent,
    props: FilterProps,
}

crate::component_builders!(@leaf Filters);

impl Filters {
    /// Displays the filters not named by another placement, inline.
    #[must_use]
    pub fn new() -> Self {
        Self {
            component: CustomComponent::new("table-filters", ()),
            props: FilterProps::default(),
        }
    }

    /// Displays only the named filters.
    #[must_use]
    pub fn names(mut self, names: impl IntoIterator<Item = impl Into<String>>) -> Self {
        self.props.names = Some(names.into_iter().map(Into::into).collect());
        self
    }

    /// Opens these filters in a dropdown.
    #[must_use]
    pub fn dropdown(mut self) -> Self {
        self.props.layout = Some(FiltersLayout::Dropdown);
        self
    }

    /// Opens these filters in a modal.
    #[must_use]
    pub fn modal(mut self) -> Self {
        self.props.layout = Some(FiltersLayout::Modal);
        self
    }

    /// Restores inline controls.
    #[must_use]
    pub fn without_layout(mut self) -> Self {
        self.props.layout = None;
        self
    }

    /// Customizes this dropdown or modal's trigger after the table's customization.
    #[must_use]
    pub fn trigger_action(
        mut self,
        customize: impl Fn(Action) -> Action + Send + Sync + 'static,
    ) -> Self {
        self.component.filter_trigger = Some(Arc::new(FilterTrigger(Box::new(customize))));
        self
    }

    /// Uses the table's trigger without further customization.
    #[must_use]
    pub fn without_trigger_action(mut self) -> Self {
        self.component.filter_trigger = None;
        self
    }

    /// Sets the column count from `Lg` up or overrides specific breakpoints.
    ///
    /// # Panics
    /// Panics for a zero count or an empty array.
    #[must_use]
    pub fn columns(mut self, columns: impl Into<Responsive<usize>>) -> Self {
        self.props.columns.merge_columns(columns.into());
        self
    }

    /// Restores the table or layout's column counts.
    #[must_use]
    pub fn without_columns(mut self) -> Self {
        self.props.columns = Responsive::default();
        self
    }
}

impl Default for Filters {
    fn default() -> Self {
        Self::new()
    }
}

impl From<Filters> for Component {
    fn from(mut filters: Filters) -> Self {
        if filters.props.layout.is_none() {
            filters.component.filter_trigger = None;
        }
        filters.component.props(filters.props).into()
    }
}

pub(crate) struct FilterTrigger(pub(crate) Box<dyn Fn(Action) -> Action + Send + Sync>);

impl fmt::Debug for FilterTrigger {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("FilterTrigger")
            .finish_non_exhaustive()
    }
}

#[derive(Clone, Debug, Default, Serialize)]
struct FilterProps {
    #[serde(skip_serializing_if = "Option::is_none")]
    names: Option<Vec<String>>,
    #[serde(skip_serializing_if = "Option::is_none")]
    layout: Option<FiltersLayout>,
    #[serde(skip_serializing_if = "Responsive::is_default")]
    columns: Responsive<usize>,
}
