//! Settings that decide how components work out their state.

use std::collections::BTreeMap;
use std::fmt::{self, Write};
use std::future::Future;
use std::sync::Arc;

use serde::Serialize;
use serde_json::{Map, Value};
use sha2::{Digest, Sha256};

use crate::Context;
use crate::forms::BoxFuture;
use crate::props::Prop;

type Loader =
    Arc<dyn Fn(Context, BTreeMap<String, Context>) -> BoxFuture<'static, Value> + Send + Sync>;

/// Works out the lazy-loaded state of several entries with one callback, which runs once for
/// the members on the page that load together. Pass a clone to each entry's
/// [`lazy_loaded_state_group()`](crate::infolists::Entry::lazy_loaded_state_group):
///
/// ```no_run
/// use filament::infolists::TextEntry;
/// use filament::support::state::LazyLoadedStateGroup;
/// use serde_json::json;
///
/// let metrics = LazyLoadedStateGroup::new("metrics")
///     .state(|_, _| async move {
///         Ok(json!({ "revenue": 1200, "orders": 18 }))
///     });
///
/// let revenue = TextEntry::new("revenue").lazy_loaded_state_group(metrics.clone());
/// let orders = TextEntry::new("orders").lazy_loaded_state_group(metrics);
/// ```
#[derive(Clone)]
pub struct LazyLoadedStateGroup {
    name: Prop<String>,
    state: Option<Loader>,
}

impl LazyLoadedStateGroup {
    /// Creates a group with a name, or a callback that works it out in each member's context.
    /// Members load together when their group names match.
    #[must_use]
    pub fn new(name: impl Into<Prop<String>>) -> Self {
        Self {
            name: name.into(),
            state: None,
        }
    }

    /// Sets the callback that works out the members' state. It receives the first member's
    /// context and each member's context by its
    /// [result key](crate::infolists::Entry::lazy_loaded_state_key), whose
    /// [`subject()`](Context::subject) is the member's record. It returns a value for every
    /// result key, such as a JSON object or a map. It must only read.
    #[must_use]
    pub fn state<F, Fut, T>(mut self, callback: F) -> Self
    where
        F: Fn(Context, BTreeMap<String, Context>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<T>> + Send + 'static,
        T: Serialize,
    {
        self.state = Some(Arc::new(move |context, records| {
            let future = callback(context, records);
            Box::pin(async move { Ok(serde_json::to_value(future.await?)?) })
        }));
        self
    }

    /// Whether the name is a callback.
    pub(crate) fn has_dynamic_name(&self) -> bool {
        !self.name.is_local()
    }

    /// The opaque identifier the browser groups members by.
    pub(crate) async fn identifier(&self, context: &Context) -> laravel::Result<String> {
        if self.name.is_expression() {
            return Err(laravel::Error::msg(
                "a lazy-loaded state group name does not accept an expression",
            ));
        }
        Ok(sha256_hex(self.name.resolve(context).await?))
    }

    /// Runs the callback for `records`, checking that it returns a value for each.
    pub(crate) async fn load(
        &self,
        context: Context,
        records: BTreeMap<String, Context>,
    ) -> laravel::Result<Map<String, Value>> {
        let Some(state) = &self.state else {
            return Err(laravel::Error::msg(
                "a lazy-loaded state group needs a `state()` callback",
            ));
        };
        let keys: Vec<String> = records.keys().cloned().collect();
        let Value::Object(values) = state(context, records).await? else {
            return Err(laravel::Error::msg(
                "a lazy-loaded state group must return its values by result key",
            ));
        };
        if let Some(key) = keys.iter().find(|key| !values.contains_key(*key)) {
            return Err(laravel::Error::msg(format!(
                "the lazy-loaded state group did not return the key `{key}`"
            )));
        }
        Ok(values)
    }
}

/// The lowercase hexadecimal SHA-256 digest of `value`.
pub(crate) fn sha256_hex(value: impl AsRef<[u8]>) -> String {
    let mut digest = String::with_capacity(64);
    for byte in Sha256::digest(value) {
        write!(digest, "{byte:02x}").expect("writing to a string");
    }
    digest
}

impl fmt::Debug for LazyLoadedStateGroup {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("LazyLoadedStateGroup")
            .field("name", &self.name)
            .finish_non_exhaustive()
    }
}
