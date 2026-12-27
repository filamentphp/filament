use std::collections::HashSet;
use std::sync::Arc;

use super::{Component, CustomComponent, InboxItem};
use crate::Context;
use crate::props::Prop;

/// Outstanding work supplied by the application for this request.
#[derive(Clone, Debug)]
pub struct Inbox {
    component: CustomComponent,
}

crate::component_builders!(Inbox);

impl Inbox {
    /// Creates an empty inbox keyed `inbox`.
    #[must_use]
    pub fn new() -> Self {
        Self {
            component: CustomComponent::new("inbox", ()).key("inbox"),
        }
    }

    /// Replaces the sources. Their items keep source order and need distinct,
    /// non-blank keys without dots across the whole inbox.
    #[must_use]
    pub fn sources(
        mut self,
        sources: impl IntoIterator<Item = impl Into<Prop<Vec<InboxItem>>>>,
    ) -> Self {
        let sources: Arc<[Prop<Vec<InboxItem>>]> = sources.into_iter().map(Into::into).collect();
        self.component = self.component.schema(move |context: Context| {
            let sources = Arc::clone(&sources);
            async move {
                let mut keys = HashSet::new();
                let mut items = Vec::new();
                for source in &*sources {
                    for item in source.resolve(&context).await? {
                        let key = item.component.get_key().unwrap_or_default();
                        if key.trim().is_empty()
                            || key.contains('.')
                            || !keys.insert(key.to_owned())
                        {
                            return Err(laravel::Error::msg(
                                "inbox items need distinct, non-empty keys without dots",
                            ));
                        }
                        items.push(item);
                    }
                }
                Ok(items)
            }
        });
        self
    }
}

impl Default for Inbox {
    fn default() -> Self {
        Self::new()
    }
}

impl From<Inbox> for Component {
    fn from(inbox: Inbox) -> Self {
        inbox.component.into()
    }
}
