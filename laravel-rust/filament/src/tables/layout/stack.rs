use serde::Serialize;
use serde_json::{Value, json};

use super::{Group, IntoLayoutSetting, Layout, group_builders};
use crate::props::Prop;
use crate::resources::Record;
use crate::tables::{Column, IntoColumns};
use crate::{Alignment, Context};

/// Stacks a record's columns vertically.
#[derive(Debug)]
pub struct Stack<A = Context> {
    group: Group,
    children: Vec<Layout<Column<A>>>,
    props: Settings,
}

macro_rules! alignment {
    ($method:ident, $value:ident) => {
        #[doc = concat!("Sets the stack alignment to `Alignment::", stringify!($value), "`.")]
        #[must_use]
        pub fn $method(self) -> Self {
            self.alignment(Alignment::$value)
        }
    };
}

impl<A> Stack<A> {
    /// Creates a stack with no gap.
    #[must_use]
    pub fn new<Kind>(schema: impl IntoColumns<A, Kind>) -> Self {
        Self {
            group: Group::default(),
            children: schema.into_columns(),
            props: Settings::default(),
        }
    }

    /// Sets the gap to a size (1, 2 or 3) or a CSS class.
    #[must_use]
    pub fn space<Kind>(
        mut self,
        space: impl IntoLayoutSetting<StackValue<usize>, Record<String>, Kind>,
    ) -> Self {
        self.props.space = Some(space.into_layout_setting());
        self
    }

    /// Removes the gap.
    #[must_use]
    pub fn without_space(mut self) -> Self {
        self.props.space = None;
        self
    }

    /// Sets the alignment to a built-in value or CSS class.
    #[must_use]
    pub fn alignment<Kind>(
        mut self,
        alignment: impl IntoLayoutSetting<StackValue<Alignment>, Record<String>, Kind>,
    ) -> Self {
        self.props.alignment = Some(alignment.into_layout_setting());
        self
    }

    /// Restores the default start alignment.
    #[must_use]
    pub fn without_alignment(mut self) -> Self {
        self.props.alignment = None;
        self
    }

    alignment!(align_start, Start);
    alignment!(align_end, End);
    alignment!(align_left, Left);
    alignment!(align_right, Right);
    alignment!(align_center, Center);
    alignment!(align_between, Between);
    alignment!(align_justify, Justify);
}

group_builders!(Stack, props);

/// A built-in stack value or an application CSS class.
#[derive(Clone, Debug, Serialize)]
#[serde(untagged)]
pub enum StackValue<T> {
    /// A spacing size or alignment.
    BuiltIn(T),
    /// An application CSS class.
    Class(String),
}

impl From<usize> for StackValue<usize> {
    fn from(value: usize) -> Self {
        Self::BuiltIn(value)
    }
}

impl From<Alignment> for StackValue<Alignment> {
    fn from(value: Alignment) -> Self {
        Self::BuiltIn(value)
    }
}

impl<T> From<String> for StackValue<T> {
    fn from(value: String) -> Self {
        Self::Class(value)
    }
}

impl<T> From<&str> for StackValue<T> {
    fn from(value: &str) -> Self {
        Self::Class(value.to_owned())
    }
}

#[derive(Debug, Default)]
pub(super) struct Settings {
    space: Option<Prop<StackValue<usize>>>,
    alignment: Option<Prop<StackValue<Alignment>>>,
}

impl Settings {
    pub(super) async fn render(&self, context: &Context) -> laravel::Result<Value> {
        let mut result = json!({"type":"stack"});
        if let Some(space) = &self.space {
            result["space"] = json!(space.resolve(context).await?);
        }
        if let Some(alignment) = &self.alignment {
            result["alignment"] = json!(alignment.resolve(context).await?);
        }
        Ok(result)
    }
}
