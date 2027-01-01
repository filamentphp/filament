//! Helpers that components share.

pub(crate) mod date;
pub(crate) mod format;
pub(crate) mod images;
pub mod state;
pub(crate) mod text;

use std::future::Future;
use std::pin::Pin;

/// Builds a future in its own short-lived stack frame and moves it to the heap. Debug builds give
/// every future awaited inline its own slot in the caller's frame, so the request handlers and
/// renderers that nested actions re-enter outgrew a worker thread's stack.
pub(crate) fn boxed<F: Future>(future: impl FnOnce() -> F) -> Pin<Box<F>> {
    Box::pin(future())
}
