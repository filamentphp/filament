use super::{Group, IntoLayoutSetting, Layout, group_builders};
use crate::Context;
use crate::props::Prop;
use crate::resources::Record;
use crate::schemas::Breakpoint;
use crate::tables::{Column, IntoColumns};

/// Places table columns side by side within a record.
#[derive(Debug)]
pub struct Split<A = Context> {
    group: Group,
    children: Vec<Layout<Column<A>>>,
    from: Prop<Option<Breakpoint>>,
}

impl<A> Split<A> {
    /// Creates a split that shares a row at every width.
    #[must_use]
    pub fn new<Kind>(schema: impl IntoColumns<A, Kind>) -> Self {
        Self {
            group: Group::default(),
            children: schema.into_columns(),
            from: Prop::fixed(None),
        }
    }

    /// Stacks the children below this breakpoint.
    #[must_use]
    pub fn from<Kind>(
        mut self,
        breakpoint: impl IntoLayoutSetting<Option<Breakpoint>, Record<String>, Kind>,
    ) -> Self {
        self.from = breakpoint.into_layout_setting();
        self
    }

    /// Restores a shared row at every width.
    #[must_use]
    pub fn without_from(mut self) -> Self {
        self.from = Prop::fixed(None);
        self
    }
}

group_builders!(Split, from);
