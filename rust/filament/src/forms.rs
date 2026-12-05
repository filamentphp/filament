//! Forms: fields in a page's schema whose values the panel validates and submits.
//!
//! Callbacks receive the request as a [`Context`](crate::Context) argument and the form's
//! current values as a [`FormState`] argument instead of having values injected, so a select's
//! options can depend on the user and on another field.

mod field;
mod form;
mod select;
mod state;
mod text_input;

use std::future::Future;
use std::pin::Pin;

pub(crate) use field::Field;
pub use form::Form;
pub use select::{Select, SelectOption};
pub use state::FormState;
pub use text_input::TextInput;

type BoxFuture<T> = Pin<Box<dyn Future<Output = laravel::Result<T>> + Send>>;

/// `text`, or `None` when it's empty, so the frontend gets `null` as it does for an unset text.
fn non_empty(text: String) -> Option<String> {
    Some(text).filter(|text| !text.is_empty())
}
