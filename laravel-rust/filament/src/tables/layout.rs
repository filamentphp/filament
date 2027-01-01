mod grid;
mod panel;
mod setting;
mod split;
mod stack;

use std::collections::BTreeMap;
use std::ops::Range;
use std::sync::Arc;

use serde_json::{Value, json};

use super::Column;
use super::column::Cell;
use super::column_group::ColumnGroupHeader;
use crate::Context;
use crate::props::{self, Prop};
use crate::resources::Record;
use crate::schemas::{Breakpoint, Responsive, Span};

pub use grid::Grid;
pub use panel::Panel;
pub use setting::IntoLayoutSetting;
pub use split::Split;
pub use stack::{Stack, StackValue};

/// The position of a top-level layout component, or of a record in the displayed page.
#[derive(Clone, Debug)]
pub struct RowLoop {
    /// Zero-based position.
    pub index: usize,
    /// Number of items at this level.
    pub count: usize,
    /// The record's position when this loop identifies a layout component.
    pub parent: Option<Arc<Self>>,
}

impl RowLoop {
    /// One-based position.
    #[must_use]
    pub fn iteration(&self) -> usize {
        self.index + 1
    }

    /// Number of items after this one.
    #[must_use]
    pub fn remaining(&self) -> usize {
        self.count - self.iteration()
    }

    /// Whether this is the first item.
    #[must_use]
    pub fn is_first(&self) -> bool {
        self.index == 0
    }

    /// Whether this is the last item.
    #[must_use]
    pub fn is_last(&self) -> bool {
        self.iteration() == self.count
    }

    /// Whether the iteration is even.
    #[must_use]
    pub fn is_even(&self) -> bool {
        self.iteration().is_multiple_of(2)
    }

    /// Whether the iteration is odd.
    #[must_use]
    pub fn is_odd(&self) -> bool {
        !self.is_even()
    }

    /// One for records and two for layout components.
    #[must_use]
    pub fn depth(&self) -> usize {
        if self.parent.is_some() { 2 } else { 1 }
    }
}

#[derive(Debug)]
pub(crate) struct LayoutRow {
    pub record: Arc<Record<String>>,
    pub position: Option<Arc<RowLoop>>,
}

impl LayoutRow {
    fn component(context: &Context, index: usize, count: usize) -> Option<Context> {
        let row = context.layout_row.as_ref()?;
        let parent = row.position.as_ref()?;
        if parent.parent.is_some() {
            return None;
        }
        let mut here = context.clone();
        here.layout_row = Some(Arc::new(Self {
            record: Arc::clone(&row.record),
            position: Some(Arc::new(RowLoop {
                index,
                count,
                parent: Some(Arc::clone(parent)),
            })),
        }));
        Some(here)
    }
}

#[doc(hidden)]
#[derive(Debug, Default)]
pub struct Placement {
    pub hidden: Option<Prop<bool>>,
    pub visible: Option<Prop<bool>>,
    pub visible_from: Option<Prop<Option<Breakpoint>>>,
    pub hidden_from: Option<Prop<Option<Breakpoint>>>,
    pub grow: Option<Prop<bool>>,
    pub column_span: Responsive<Span>,
}

impl Placement {
    fn always_hidden(&self) -> bool {
        self.hidden.as_ref().and_then(Prop::value) == Some(&true)
            || self.visible.as_ref().and_then(Prop::value) == Some(&false)
    }

    async fn is_hidden(&self, context: &Context) -> laravel::Result<bool> {
        if let Some(hidden) = &self.hidden
            && hidden.resolve(context).await?
        {
            return Ok(true);
        }
        match &self.visible {
            Some(visible) => Ok(!visible.resolve(context).await?),
            None => Ok(false),
        }
    }

    pub(super) fn has_dynamic_bounds(&self) -> bool {
        [&self.visible_from, &self.hidden_from]
            .into_iter()
            .flatten()
            .any(|bound| bound.value().is_none())
    }

    pub(super) async fn render_bounds(
        &self,
        context: &Context,
        result: &mut Value,
    ) -> laravel::Result<()> {
        for (name, bound) in [
            ("visibleFrom", &self.visible_from),
            ("hiddenFrom", &self.hidden_from),
        ] {
            if let Some(bound) = bound
                && let Some(from) = bound.resolve(context).await?
            {
                result[name] = viewport(from)?;
            }
        }
        Ok(())
    }

    async fn render(&self, context: &Context, result: &mut Value) -> laravel::Result<()> {
        self.render_bounds(context, result).await?;
        if let Some(grow) = &self.grow
            && !grow.resolve(context).await?
        {
            result["grow"] = false.into();
        }
        if !self.column_span.is_default() {
            result["columnSpan"] = json!(self.column_span);
        }
        Ok(())
    }
}

#[doc(hidden)]
#[macro_export]
macro_rules! column_layout_builders {
    ($($field:ident)*) => {
        /// Hides the column or group. Visibility callbacks receive `None` for table-wide controls.
        #[must_use]
        pub fn hidden<Kind>(mut self, condition: impl $crate::tables::IntoLayoutSetting<bool, Option<$crate::resources::Record<String>>, Kind>) -> Self {
            self.$($field.)*placement().hidden = Some(condition.into_layout_setting());
            self
        }

        /// Requires the condition in addition to any parent and `hidden()` checks.
        #[must_use]
        pub fn visible<Kind>(mut self, condition: impl $crate::tables::IntoLayoutSetting<bool, Option<$crate::resources::Record<String>>, Kind>) -> Self {
            self.$($field.)*placement().visible = Some(condition.into_layout_setting());
            self
        }

        /// Shows the content from this viewport width, without restricting data access.
        #[must_use]
        pub fn visible_from<Kind>(mut self, breakpoint: impl $crate::tables::IntoLayoutSetting<Option<$crate::schemas::Breakpoint>, Option<$crate::resources::Record<String>>, Kind>) -> Self {
            self.$($field.)*placement().visible_from = Some(breakpoint.into_layout_setting());
            self
        }

        /// Removes the minimum viewport width.
        #[must_use]
        pub fn without_visible_from(mut self) -> Self {
            self.$($field.)*placement().visible_from = None;
            self
        }

        /// Hides the content from this viewport width, without restricting data access.
        #[must_use]
        pub fn hidden_from<Kind>(mut self, breakpoint: impl $crate::tables::IntoLayoutSetting<Option<$crate::schemas::Breakpoint>, Option<$crate::resources::Record<String>>, Kind>) -> Self {
            self.$($field.)*placement().hidden_from = Some(breakpoint.into_layout_setting());
            self
        }

        /// Removes the maximum viewport width.
        #[must_use]
        pub fn without_hidden_from(mut self) -> Self {
            self.$($field.)*placement().hidden_from = None;
            self
        }

        /// Allows the content to fill spare space in a split, or a table column without a width
        /// to take the table's spare width. A table heading's callback receives no record.
        #[must_use]
        pub fn grow<Kind>(mut self, condition: impl $crate::tables::IntoLayoutSetting<bool, $crate::resources::Record<String>, Kind>) -> Self {
            self.$($field.)*placement().grow = Some(condition.into_layout_setting());
            self
        }

        /// Restores the split's default sizing.
        #[must_use]
        pub fn without_grow(mut self) -> Self {
            self.$($field.)*placement().grow = None;
            self
        }

        /// Merges spans by breakpoint in a parent grid.
        #[must_use]
        pub fn column_span(mut self, span: impl Into<$crate::schemas::Responsive<$crate::schemas::Span>>) -> Self {
            self.$($field.)*placement().column_span.merge_spans(span.into());
            self
        }

        /// Spans the whole grid by default.
        #[must_use]
        pub fn column_span_full(self) -> Self {
            self.column_span([($crate::schemas::Breakpoint::Default, $crate::schemas::Span::Full)])
        }
    };
}

#[derive(Debug, Default)]
struct Group {
    placement: Placement,
    collapsible: bool,
    collapsed: Option<Prop<bool>>,
    attributes: Vec<Prop<BTreeMap<String, Value>>>,
}

impl Group {
    fn placement(&mut self) -> &mut Placement {
        &mut self.placement
    }

    async fn render(&self, context: &Context, result: &mut Value) -> laravel::Result<()> {
        self.placement.render(context, result).await?;
        if self.collapsible {
            result["collapsed"] = match &self.collapsed {
                Some(collapsed) => collapsed.resolve(context).await?,
                None => true,
            }
            .into();
        }
        let attributes =
            props::attributes(&self.attributes, None, context, context.state()).await?;
        if !attributes.is_empty() {
            result["extraAttributes"] = Value::Object(attributes);
        }
        Ok(())
    }
}

macro_rules! group_builders {
    ($name:ident $(, $settings:ident)?) => {
        impl<A> $name<A> {
            crate::column_layout_builders!(group);

            /// Replaces the children in display order.
            #[must_use]
            pub fn schema<Kind>(mut self, schema: impl crate::tables::IntoColumns<A, Kind>) -> Self {
                self.children = schema.into_columns();
                self
            }

            /// Replaces the children, like `schema()`.
            #[must_use]
            pub fn components<Kind>(self, components: impl crate::tables::IntoColumns<A, Kind>) -> Self {
                self.schema(components)
            }

            /// Enables or disables disclosure of this group.
            #[must_use]
            pub fn collapsible(mut self, condition: bool) -> Self {
                self.group.collapsible = condition;
                self
            }

            /// Enables disclosure and sets whether the group starts closed for each record.
            #[must_use]
            pub fn collapsed<Kind>(mut self, condition: impl super::IntoLayoutSetting<bool, crate::resources::Record<String>, Kind>) -> Self {
                self.group.collapsed = Some(condition.into_layout_setting());
                self.collapsible(true)
            }

            /// Replaces the HTML attributes of the group.
            #[must_use]
            pub fn extra_attributes<Kind>(mut self, attributes: impl super::IntoLayoutSetting<super::Attributes, crate::resources::Record<String>, Kind>) -> Self {
                self.group.attributes.clear();
                self.merge_extra_attributes(attributes)
            }

            /// Merges HTML attributes, joining classes and replacing other values.
            #[must_use]
            pub fn merge_extra_attributes<Kind>(mut self, attributes: impl super::IntoLayoutSetting<super::Attributes, crate::resources::Record<String>, Kind>) -> Self {
                self.group.attributes.push(attributes.into_layout_setting());
                self
            }
        }

        impl<A> From<$name<A>> for super::Layout<crate::tables::Column<A>> {
            fn from(layout: $name<A>) -> Self {
                let kind = super::Kind::$name $((layout.$settings))?;
                Self(super::Item::Group(Box::new((layout.group, kind)), layout.children))
            }
        }
    };
}

use group_builders;

type Attributes = BTreeMap<String, Value>;

#[derive(Debug)]
enum Kind {
    Split(Prop<Option<Breakpoint>>),
    Panel,
    Grid(Responsive<usize>),
    Stack(stack::Settings),
}

impl Kind {
    async fn render(&self, context: &Context) -> laravel::Result<Value> {
        Ok(match self {
            Self::Split(from) => match from.resolve(context).await? {
                Some(from) => json!({"type":"split", "from":viewport(from)?}),
                None => json!({"type":"split"}),
            },
            Self::Panel => json!({"type":"panel"}),
            Self::Grid(columns) if columns.is_default() => json!({"type":"grid"}),
            Self::Grid(columns) => json!({"type":"grid", "columns":columns}),
            Self::Stack(settings) => settings.render(context).await?,
        })
    }
}

fn viewport(from: Breakpoint) -> laravel::Result<Value> {
    let value = json!(from);
    if !Breakpoint::is_viewport(&value) {
        return Err(laravel::Error::msg("expected a viewport breakpoint"));
    }
    Ok(value)
}

#[derive(Debug)]
enum Item<T> {
    Column(T),
    Group(Box<(Group, Kind)>, Vec<Layout<T>>),
    /// Registration replaces a column group with its columns.
    ColumnGroup(Box<ColumnGroupHeader>, Vec<T>),
}

/// A leaf, a column group or a nested layout component. Registration replaces each column with
/// its stable index.
#[derive(Debug)]
pub struct Layout<T>(Item<T>);

impl<A, C: Into<Column<A>>> From<C> for Layout<Column<A>> {
    fn from(column: C) -> Self {
        Self(Item::Column(column.into()))
    }
}

impl<T> Layout<T> {
    pub(super) fn is_group(&self) -> bool {
        matches!(self.0, Item::Group(..))
    }
}

impl<A> Layout<Column<A>> {
    pub(super) fn column_group(header: ColumnGroupHeader, columns: Vec<Column<A>>) -> Self {
        Self(Item::ColumnGroup(Box::new(header), columns))
    }

    pub(super) fn into_column(self) -> Option<Column<A>> {
        match self.0 {
            Item::Column(column) => Some(column),
            _ => None,
        }
    }

    /// Moves the columns into `columns` and their indexes into `layout`. A column group adds
    /// only its columns, and its heading and column indexes to `groups` when there is one.
    pub(super) fn register(
        self,
        columns: &mut Vec<Column<A>>,
        groups: Option<&mut Vec<(ColumnGroupHeader, Range<usize>)>>,
        layout: &mut Vec<Layout<usize>>,
    ) {
        match self.0 {
            Item::Column(column) => {
                columns.push(column);
                layout.push(Layout(Item::Column(columns.len() - 1)));
            }
            Item::Group(group, children) => {
                let mut registered = Vec::with_capacity(children.len());
                for child in children {
                    assert!(
                        !matches!(child.0, Item::ColumnGroup(..)),
                        "list a column group directly in the table's columns"
                    );
                    child.register(columns, None, &mut registered);
                }
                layout.push(Layout(Item::Group(group, registered)));
            }
            Item::ColumnGroup(header, children) => {
                let start = columns.len();
                for column in children {
                    columns.push(column);
                    layout.push(Layout(Item::Column(columns.len() - 1)));
                }
                if let Some(groups) = groups {
                    groups.push((*header, start..columns.len()));
                }
            }
        }
    }
}

impl Layout<usize> {
    pub(super) async fn hidden_columns(
        layout: &[Self],
        cells: &[&Cell],
        context: &Context,
    ) -> laravel::Result<BTreeMap<usize, Hidden>> {
        let mut hidden = BTreeMap::new();
        let explicit = layout.iter().any(Self::is_group);
        for (index, node) in layout.iter().enumerate() {
            let here = if explicit {
                LayoutRow::component(context, index, layout.len())
            } else {
                None
            };
            node.collect_hidden(here.as_ref().unwrap_or(context), cells, None, &mut hidden)
                .await?;
        }
        Ok(hidden)
    }

    async fn collect_hidden(
        &self,
        context: &Context,
        cells: &[&Cell],
        parent: Option<Hidden>,
        hidden: &mut BTreeMap<usize, Hidden>,
    ) -> laravel::Result<()> {
        let placement = match &self.0 {
            Item::Column(index) => cells[*index].placement.as_deref(),
            Item::Group(group, _) => Some(&group.0.placement),
            Item::ColumnGroup(..) => unreachable!("registration replaces column groups"),
        };
        let visibility = match placement {
            Some(placement) if placement.always_hidden() => Some(Hidden::Always),
            Some(placement) if parent.is_none() && placement.is_hidden(context).await? => {
                Some(Hidden::Conditional)
            }
            _ => parent,
        };
        match &self.0 {
            Item::Column(index) => {
                if let Some(visibility) = visibility {
                    hidden.insert(*index, visibility);
                }
            }
            Item::Group(_, children) => {
                for child in children {
                    Box::pin(child.collect_hidden(context, cells, visibility, hidden)).await?;
                }
            }
            Item::ColumnGroup(..) => unreachable!("registration replaces column groups"),
        }
        Ok(())
    }

    pub(super) async fn render(
        layout: &[Self],
        context: &Context,
        shown: &BTreeMap<usize, &Cell>,
    ) -> laravel::Result<Vec<Value>> {
        let mut result = Vec::new();
        for (index, node) in layout.iter().enumerate() {
            let here = LayoutRow::component(context, index, layout.len());
            let context = here.as_ref().unwrap_or(context);
            match &node.0 {
                Item::Column(index) => {
                    if let Some(cell) = shown.get(index) {
                        let mut leaf = json!({"name":cell.name.name});
                        if let Some(placement) = &cell.placement {
                            placement.render(context, &mut leaf).await?;
                        }
                        result.push(leaf);
                    }
                }
                Item::Group(group, children) => {
                    let children = Box::pin(Self::render(children, context, shown)).await?;
                    if !children.is_empty() {
                        let mut props = group.1.render(context).await?;
                        group.0.render(context, &mut props).await?;
                        props["children"] = Value::Array(children);
                        result.push(props);
                    }
                }
                Item::ColumnGroup(..) => unreachable!("registration replaces column groups"),
            }
        }
        Ok(result)
    }
}

#[derive(Clone, Copy)]
pub(super) enum Hidden {
    Always,
    Conditional,
}
