use super::{Component, ComponentSchema, CustomComponent};

/// Groups components without a heading, border or default column count.
#[derive(Clone, Debug)]
pub struct Group {
    component: CustomComponent,
}

crate::component_builders!(Group);

impl Group {
    /// Creates a group from fixed components or a schema callback.
    #[must_use]
    pub fn new<Kind>(schema: impl Into<ComponentSchema<Kind>>) -> Self {
        let mut component = CustomComponent::new("group", ()).schema(schema);
        component.supports_local_items = true;
        Self { component }
    }
}

impl From<Group> for Component {
    fn from(group: Group) -> Self {
        group.component.into()
    }
}
