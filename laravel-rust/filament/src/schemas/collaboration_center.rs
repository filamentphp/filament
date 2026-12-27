use serde::Deserialize;

use super::{Component, CustomComponent};
use crate::Context;
use crate::collaboration::directory::{self, Tab};

/// Discussions and messages available to the signed-in participant across the panel.
#[derive(Clone, Debug)]
pub struct CollaborationCenter {
    component: CustomComponent,
}

crate::component_builders!(CollaborationCenter);

impl CollaborationCenter {
    /// Creates a collaboration center keyed `collaborationCenter`, initially showing Joined.
    #[must_use]
    pub fn new() -> Self {
        Self {
            component: CustomComponent::new("collaboration-center", |context: Context| {
                directory::page(context, Tab::Joined, 1)
            })
            .key("collaborationCenter")
            .method("getDiscussions", |context, arguments: Arguments| {
                directory::page(context, arguments.tab, arguments.page)
            }),
        }
    }
}

impl Default for CollaborationCenter {
    fn default() -> Self {
        Self::new()
    }
}

impl From<CollaborationCenter> for Component {
    fn from(center: CollaborationCenter) -> Self {
        center.component.assert_leaf(&[]);
        center.component.into()
    }
}

#[derive(Deserialize)]
struct Arguments {
    tab: Tab,
    page: usize,
}
