use crate::schemas::{Component, CustomComponent};

macro_rules! table_control {
    ($control:ident, $kind:literal, $description:literal) => {
        #[doc = $description]
        #[derive(Clone, Debug)]
        pub struct $control {
            component: CustomComponent,
        }

        crate::component_builders!(@leaf $control);

        impl $control {
            /// Places this control in a table header or footer.
            #[must_use]
            pub fn new() -> Self {
                Self {
                    component: CustomComponent::new($kind, ()),
                }
            }
        }

        impl Default for $control {
            fn default() -> Self {
                Self::new()
            }
        }

        impl From<$control> for Component {
            fn from(control: $control) -> Self {
                control.component.into()
            }
        }
    };
}

table_control!(
    Heading,
    "table-heading",
    "The table's heading and description."
);
table_control!(
    HeaderActions,
    "table-header-actions",
    "The table's header actions."
);
table_control!(Search, "table-search", "The table's global search input.");
table_control!(Sorting, "table-sorting", "The table's sorting controls.");
table_control!(Grouping, "table-grouping", "The table's grouping controls.");
table_control!(
    ColumnManager,
    "table-column-manager",
    "The table's column manager."
);
table_control!(
    FilterIndicators,
    "table-filter-indicators",
    "Indicators for the applied table filters."
);
table_control!(
    SelectionIndicator,
    "table-selection-indicator",
    "The table's record selection indicator."
);
table_control!(
    ReorderRecordsTrigger,
    "table-reorder-trigger",
    "The action that starts or finishes reordering."
);
table_control!(
    ReorderingIndicator,
    "table-reordering-indicator",
    "Instructions and save progress while reordering."
);
table_control!(
    ToolbarActions,
    "table-toolbar-actions",
    "The table's toolbar actions."
);
table_control!(
    Pagination,
    "table-pagination",
    "The table's pagination controls."
);
