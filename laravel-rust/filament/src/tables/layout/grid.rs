use super::{Group, Layout, group_builders};
use crate::Context;
use crate::schemas::{Breakpoint, Responsive};
use crate::tables::Column;

/// Arranges a record's columns in a responsive grid.
#[derive(Debug)]
pub struct Grid<A = Context> {
    group: Group,
    children: Vec<Layout<Column<A>>>,
    columns: Responsive<usize>,
}

impl<A> Grid<A> {
    /// Creates a grid with the given counts. A number sets the count at `Lg`.
    #[must_use]
    pub fn new(columns: impl Into<Responsive<usize>>) -> Self {
        Self {
            group: Group::default(),
            children: Vec::new(),
            columns: Responsive::default(),
        }
        .columns(columns)
    }

    /// Merges column counts by breakpoint.
    #[must_use]
    pub fn columns(mut self, columns: impl Into<Responsive<usize>>) -> Self {
        self.columns.merge_columns(columns.into());
        self
    }

    /// Removes the count at this breakpoint, retaining the others.
    #[must_use]
    pub fn without_columns(mut self, breakpoint: Breakpoint) -> Self {
        self.columns.remove(breakpoint);
        self
    }
}

impl<A> Default for Grid<A> {
    fn default() -> Self {
        Self::new(2)
    }
}

group_builders!(Grid, columns);
