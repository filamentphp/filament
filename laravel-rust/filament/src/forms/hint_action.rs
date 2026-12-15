use std::future::Future;

use crate::actions::ActionGroupItem;
use crate::props::Prop;
use crate::{Context, Schema};

/// What a field's [`hint_action()`](super::TextInput::hint_action) takes: an
/// [`Action`](crate::actions::Action) or an [`ActionGroup`](crate::actions::ActionGroup), or a
/// closure that works one out from the field's [`Context`] each time the form renders. `Kind`
/// is inferred.
pub trait IntoHintAction<Kind> {
    #[doc(hidden)]
    fn into_hint_action(self) -> Prop<Schema>;
}

impl<Item: Into<ActionGroupItem>> IntoHintAction<()> for Item {
    fn into_hint_action(self) -> Prop<Schema> {
        Prop::fixed(Schema::new([self.into().0]))
    }
}

impl<Callback, CallbackFuture, Item> IntoHintAction<(CallbackFuture, Item)> for Callback
where
    Callback: Fn(Context) -> CallbackFuture + Send + Sync + 'static,
    CallbackFuture: Future<Output = laravel::Result<Item>> + Send + 'static,
    Item: Into<ActionGroupItem>,
{
    fn into_hint_action(self) -> Prop<Schema> {
        Prop::from(move |context| {
            let future = self(context);
            async move { future.await.map(|item| Schema::new([item.into().0])) }
        })
    }
}
