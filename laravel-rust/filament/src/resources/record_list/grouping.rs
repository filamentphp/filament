#[cfg(feature = "database")]
use std::collections::BTreeSet;
use std::fmt;
use std::sync::Arc;

use serde_json::Value;

use super::{
    Direction, IntoAttributeNames, ListLayers, PaginationMode, RecordList, Rule, invalid_selection,
};
use crate::resources::{Record, RecordGroup};
use crate::tables::Group;

type Choices<A> = Box<dyn Fn(&A, Vec<Group<A>>) -> Vec<Group<A>> + Send + Sync>;

/// Fixed groupings or a callback receiving the caller and inherited choices.
#[doc(hidden)]
pub enum Groups<A> {
    Fixed(Vec<Group<A>>),
    Using(Choices<A>),
}

impl<A> fmt::Debug for Groups<A> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Fixed(groups) => groups.fmt(formatter),
            Self::Using(_) => formatter.write_str("Groups(..)"),
        }
    }
}

/// Names, model columns, configured groups or a callback for [`RecordList::groups`].
pub trait IntoGroups<A, Kind> {
    #[doc(hidden)]
    fn into_groups(self) -> Groups<A>;
}

impl<A, Kind, I: IntoAttributeNames<'static, Kind>> IntoGroups<A, (Kind,)> for I {
    fn into_groups(self) -> Groups<A> {
        Groups::Fixed(
            self.into_attribute_names()
                .into_iter()
                .map(Group::new)
                .collect(),
        )
    }
}

impl<A> IntoGroups<A, Group<A>> for Vec<Group<A>> {
    fn into_groups(self) -> Groups<A> {
        Groups::Fixed(self)
    }
}

// Leave `groups([])` unambiguous, as for `sorts([])`.
macro_rules! group_arrays {
    ($($length:literal),+) => {
        $(impl<A> IntoGroups<A, Group<A>> for [Group<A>; $length] {
            fn into_groups(self) -> Groups<A> { Groups::Fixed(self.into()) }
        })+
    };
}

group_arrays!(1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12);

impl<A, I, F> IntoGroups<A, fn() -> I> for F
where
    F: Fn(&A, Vec<Group<A>>) -> I + Send + Sync + 'static,
    I: IntoIterator<Item: Into<Group<A>>>,
{
    fn into_groups(self) -> Groups<A> {
        Groups::Using(Box::new(move |access, inherited| {
            self(access, inherited)
                .into_iter()
                .map(Into::into)
                .collect()
        }))
    }
}

/// A name, model column, configured group or callback returning one or `None`.
pub trait IntoDefaultGroup<A, Kind> {
    #[doc(hidden)]
    fn into_default_group(self) -> Rule<A, Option<Group<A>>>;
}

impl<A: 'static, G: Into<Group<A>>> IntoDefaultGroup<A, ()> for G {
    fn into_default_group(self) -> Rule<A, Option<Group<A>>> {
        let group = self.into();
        Rule(Box::new(move |_| Some(group.clone())), None)
    }
}

impl<A, G: Into<Group<A>>, F: Fn(&A) -> G + Send + Sync + 'static> IntoDefaultGroup<A, (G,)> for F {
    fn into_default_group(self) -> Rule<A, Option<Group<A>>> {
        Rule(Box::new(move |access| Some(self(access).into())), None)
    }
}

impl<A, G: Into<Group<A>>, F: Fn(&A) -> Option<G> + Send + Sync + 'static>
    IntoDefaultGroup<A, Option<G>> for F
{
    fn into_default_group(self) -> Rule<A, Option<Group<A>>> {
        Rule(Box::new(move |access| self(access).map(Into::into)), None)
    }
}

pub(super) type DefaultGroup<A> = (Rule<A, Option<Group<A>>>, Rule<A, Direction>);

impl<A> RecordList<A> {
    /// Replaces the selectable groupings, or customizes inherited choices for each caller.
    #[must_use]
    pub fn groups<Kind>(mut self, groups: impl IntoGroups<A, Kind>) -> Self {
        self.groups = Some(groups.into_groups());
        self
    }

    /// Groups by this choice unless the request selects another group or clears grouping.
    #[must_use]
    pub fn default_group<Kind>(mut self, group: impl IntoDefaultGroup<A, Kind>) -> Self {
        self.default_group = Some((group.into_default_group(), Direction::Asc.into()));
        self
    }

    /// Changes the direction of this list's default grouping.
    #[must_use]
    pub fn default_group_direction(mut self, direction: impl Into<Rule<A, Direction>>) -> Self {
        let group = self
            .default_group
            .map_or_else(|| Rule(Box::new(|_| None), None), |(group, _)| group);
        self.default_group = Some((group, direction.into()));
        self
    }

    /// Clears the default, including one inherited from another list.
    #[must_use]
    pub fn without_default_group(mut self) -> Self {
        self.default_group = Some((Rule(Box::new(|_| None), None), Direction::Asc.into()));
        self
    }
}

#[derive(Debug, Default)]
pub(crate) struct GroupingRequest {
    pub id: Option<String>,
    pub direction: Option<Direction>,
}

impl GroupingRequest {
    pub(crate) fn parse(id: Option<&Value>, direction: Option<&Value>) -> laravel::Result<Self> {
        let id = id
            .map(|value| {
                value
                    .as_str()
                    .map(str::to_owned)
                    .ok_or_else(|| invalid_selection("grouping"))
            })
            .transpose()?;
        let direction = match direction.map(Value::as_str) {
            None => None,
            Some(Some("asc")) => Some(Direction::Asc),
            Some(Some("desc")) => Some(Direction::Desc),
            _ => return Err(invalid_selection("groupingDirection")),
        };
        Ok(Self { id, direction })
    }
}

pub(crate) struct Grouping<A> {
    pub groups: Vec<Group<A>>,
    pub id: Option<&'static str>,
    pub direction: Direction,
    pub fixed: bool,
    pub case: Option<Arc<crate::Attribute>>,
    /// The groupings whose values a per-record view rule may hide, which therefore can't
    /// summarize their groups by key.
    #[cfg(feature = "database")]
    pub restricted: BTreeSet<&'static str>,
}

impl<A> Default for Grouping<A> {
    fn default() -> Self {
        Self {
            groups: Vec::new(),
            id: None,
            direction: Direction::Asc,
            fixed: false,
            case: None,
            #[cfg(feature = "database")]
            restricted: BTreeSet::new(),
        }
    }
}

impl<A> Grouping<A> {
    pub(crate) fn append_to(&self, result: &mut Value) {
        result["grouping"] = self.id.unwrap_or_default().into();
        result["groupingDirection"] = if matches!(self.direction, Direction::Desc) {
            "desc"
        } else {
            "asc"
        }
        .into();
    }

    pub(crate) fn active(&self) -> Option<&Group<A>> {
        let id = self.id?;
        self.groups.iter().find(|group| group.identifier() == id)
    }

    pub(crate) fn describe(
        &self,
        access: &A,
        record: &Record<String>,
    ) -> laravel::Result<Option<RecordGroup>> {
        self.active()
            .map(|group| group.describe(access, record, self.case.as_deref()))
            .transpose()
    }

    // Apply the request only after removing choices the caller cannot read.
    pub(crate) fn select(
        &mut self,
        id: Option<&str>,
        direction: Option<Direction>,
    ) -> laravel::Result<()> {
        if direction.is_some() && id.is_none_or(|name| name.trim().is_empty()) {
            return Err(invalid_selection("groupingDirection"));
        }
        if self.active().is_none() {
            self.id = None;
            self.fixed = false;
            self.direction = Direction::Asc;
        }
        if let Some(id) = id {
            self.id = if id.is_empty() {
                None
            } else {
                Some(
                    self.groups
                        .iter()
                        .find(|group| group.identifier() == id)
                        .ok_or_else(|| invalid_selection("grouping"))?
                        .identifier(),
                )
            };
            self.direction = direction.unwrap_or(Direction::Asc);
        }
        Ok(())
    }
}

impl<A> ListLayers<'_, A> {
    pub(crate) fn grouping(
        &self,
        access: &A,
        mode: PaginationMode,
        requested: Option<&str>,
    ) -> laravel::Result<Grouping<A>> {
        let mut choices = Vec::new();
        let mut declarations = self
            .page
            .into_iter()
            .chain(self.explicit())
            .chain(self.table)
            .filter_map(|list| list.groups.as_ref());
        let mut callbacks = Vec::new();
        for declaration in &mut declarations {
            match declaration {
                Groups::Fixed(groups) => {
                    choices.clone_from(groups);
                    break;
                }
                Groups::Using(callback) => callbacks.push(callback),
            }
        }
        for callback in callbacks.into_iter().rev() {
            choices = callback(access, choices);
        }
        let mut grouping = Grouping::default();
        for group in choices {
            if let Some(previous) = grouping
                .groups
                .iter_mut()
                .find(|other| other.identifier() == group.identifier())
            {
                *previous = group;
            } else {
                grouping.groups.push(group);
            }
        }
        if let Some((group, direction)) = self
            .page
            .into_iter()
            .chain(self.explicit())
            .chain(self.table)
            .find_map(|list| list.default_group.as_ref())
            && let Some(group) = (group.0)(access)
        {
            grouping.id = Some(group.identifier());
            grouping.direction = (direction.0)(access);
            if grouping.active().is_none() {
                grouping.fixed = true;
                grouping.groups.push(group);
            }
        }
        // An interface can choose IDs, never replace the source's bindings or callbacks.
        if let Some(override_groups) = self
            .narrowed
            .as_ref()
            .and_then(|route| route.groups.as_ref())
        {
            let selected = match override_groups {
                Groups::Fixed(groups) => groups.clone(),
                Groups::Using(callback) => callback(access, grouping.groups.clone()),
            };
            grouping.groups.retain(|group| {
                selected
                    .iter()
                    .any(|choice| choice.identifier() == group.identifier())
            });
        }
        if let Some((group, direction)) = self
            .narrowed
            .as_ref()
            .and_then(|route| route.default_group.as_ref())
        {
            grouping.id = (group.0)(access).map(|choice| choice.identifier());
            grouping.direction = (direction.0)(access);
        }
        for group in &grouping.groups {
            let id = group.identifier();
            if id.trim().is_empty() || id.starts_with('-') || id.trim().parse::<f64>().is_ok() {
                return Err(laravel::Error::msg("expected a group identifier"));
            }
        }
        if mode == PaginationMode::Cursor {
            if requested.is_none() && grouping.active().is_some() {
                return Err(laravel::Error::msg(
                    "cursor pagination does not support grouping",
                ));
            }
            return Ok(Grouping::default());
        }
        Ok(grouping)
    }
}
