use serde::Serialize;
use serde_json::json;

use super::{Component, CustomComponent};
use crate::actions::Action;

/// A single outstanding item and the actions available on it.
#[derive(Clone, Debug)]
pub struct InboxItem {
    pub(super) component: CustomComponent,
    title: String,
    assignee: Option<Assignee>,
}

crate::component_builders!(InboxItem);

impl InboxItem {
    /// Creates an unassigned item using its key as the initial title.
    #[must_use]
    pub fn new(key: impl Into<String>) -> Self {
        let title = key.into();
        Self {
            component: CustomComponent::new("inbox-item", ()).key(title.clone()),
            title,
            assignee: None,
        }
    }

    /// Sets the item title.
    #[must_use]
    pub fn title(mut self, title: impl Into<String>) -> Self {
        self.title = title.into();
        self
    }

    /// Names the assignee and whether they are the current user.
    #[must_use]
    pub fn assigned_to(
        mut self,
        id: impl Into<String>,
        label: impl Into<String>,
        mine: bool,
    ) -> Self {
        self.assignee = Some(Assignee {
            kind: AssigneeKind::Person,
            id: id.into(),
            label: label.into(),
            mine,
        });
        self
    }

    /// Names the assigned group and whether the current user belongs to it.
    #[must_use]
    pub fn assigned_to_group(
        mut self,
        id: impl Into<String>,
        label: impl Into<String>,
        mine: bool,
    ) -> Self {
        self.assignee = Some(Assignee {
            kind: AssigneeKind::Group,
            id: id.into(),
            label: label.into(),
            mine,
        });
        self
    }

    /// Replaces the actions on this item.
    #[must_use]
    pub fn actions(mut self, actions: impl Into<Vec<Action>>) -> Self {
        self.component = self.component.schema(actions.into());
        self
    }
}

impl From<InboxItem> for Component {
    fn from(item: InboxItem) -> Self {
        item.component
            .props(json!({"title": item.title, "assignee": item.assignee}))
            .into()
    }
}

#[derive(Clone, Debug, Serialize)]
struct Assignee {
    #[serde(rename = "type")]
    kind: AssigneeKind,
    id: String,
    label: String,
    mine: bool,
}

#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "lowercase")]
enum AssigneeKind {
    Person,
    Group,
}
