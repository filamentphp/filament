//! Opt-in form persistence. Enable the `database` feature and a Laravel database
//! driver to use native model mappings. Data-only forms need neither.

#[cfg(feature = "database")]
mod model;

use std::sync::Arc;

use serde_json::Value;

use crate::forms::CallbackFuture;
use crate::{Binding, Context};

#[cfg(feature = "database")]
pub use model::{Operation, Persistence};

#[derive(Clone)]
pub(crate) struct PersistentForm {
    pub binding: Binding,
    pub check: Arc<dyn Fn() -> laravel::Result<()> + Send + Sync>,
    pub load: Arc<dyn Fn(Context) -> CallbackFuture<Value> + Send + Sync>,
    pub save: Arc<dyn Fn(Context) -> CallbackFuture<()> + Send + Sync>,
}
