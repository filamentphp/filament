use super::{Group, Layout, group_builders};
use crate::Context;
use crate::tables::{Column, IntoColumns};

/// Groups related columns in a panel within a record.
#[derive(Debug)]
pub struct Panel<A = Context> {
    group: Group,
    children: Vec<Layout<Column<A>>>,
}

impl<A> Panel<A> {
    /// Creates a panel that displays its contents without a disclosure button.
    #[must_use]
    pub fn new<Kind>(schema: impl IntoColumns<A, Kind>) -> Self {
        Self {
            group: Group::default(),
            children: schema.into_columns(),
        }
    }
}

group_builders!(Panel);
