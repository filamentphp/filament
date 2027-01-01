use std::collections::HashMap;
use std::mem;
use std::sync::{Arc, Mutex, OnceLock};

use serde_json::{Map, Value};

use super::filters::PageFilters;
use crate::schemas::ChartFilterState;
use crate::tree::lock;

/// The page state the browser sends with each method request, such as `pageFilters` or
/// `chartFilters`, and which rendered components read it so the browser can refresh them when
/// it changes.
#[derive(Debug, Default)]
pub(crate) struct PageState {
    /// The outermost method request's body. Nested surface requests don't replace it.
    body: OnceLock<Map<String, Value>>,
    reads: Mutex<Reads>,
    /// The filters of the page handling the request, and its slug.
    pub(crate) page: OnceLock<(Arc<PageFilters>, String)>,
    pub(crate) applied_filters: Mutex<Option<Map<String, Value>>>,
    /// Each chart's resolved filters, by the chart's absolute key.
    pub(crate) charts: Mutex<HashMap<String, Arc<ChartFilterState>>>,
}

#[derive(Debug, Default)]
struct Reads {
    unclaimed: Vec<String>,
    frames: Vec<Vec<String>>,
}

impl PageState {
    pub(crate) fn remember_body(&self, body: Map<String, Value>) {
        let _ = self.body.set(body);
    }

    /// One field of the body, such as `pageFilters`, or one key inside it, such as
    /// `chartFilters.orders::chart`, recording the read on the component being rendered unless
    /// `track` is false.
    pub(crate) fn read(&self, path: &str, track: bool) -> Option<Value> {
        if track {
            self.record(path.to_owned());
        }

        let (field, key) = path
            .split_once('.')
            .map_or((path, None), |(field, key)| (field, Some(key)));
        let mut value = self.body.get()?.get(field)?;
        if let Some(key) = key {
            value = value.as_object()?.get(key)?;
        }
        (!value.is_null()).then(|| value.clone())
    }

    fn record(&self, path: String) {
        let mut reads = lock(&self.reads);
        let paths = match reads.frames.last_mut() {
            Some(frame) => frame,
            None => &mut reads.unclaimed,
        };
        if !paths.contains(&path) {
            paths.push(path);
        }
    }

    /// Starts collecting the reads of the component about to render.
    pub(crate) fn enter(&self) -> Frame<'_> {
        let mut reads = lock(&self.reads);
        let depth = reads.frames.len();
        reads.frames.push(Vec::new());
        Frame { state: self, depth }
    }

    /// Records reads that the component that made them couldn't claim on the component around it.
    pub(crate) fn propagate(&self, paths: Vec<String>) {
        for path in paths {
            self.record(path);
        }
    }

    /// Reads that no keyed, read-only component claimed.
    pub(crate) fn take_unclaimed(&self) -> Vec<String> {
        mem::take(&mut lock(&self.reads).unclaimed)
    }
}

/// The reads of one rendering component. Dropping it without [`Frame::leave`], such as after a
/// panic, discards them.
pub(crate) struct Frame<'a> {
    state: &'a PageState,
    depth: usize,
}

impl Frame<'_> {
    pub(crate) fn leave(self) -> Vec<String> {
        lock(&self.state.reads)
            .frames
            .drain(self.depth..)
            .next()
            .unwrap_or_default()
    }
}

impl Drop for Frame<'_> {
    fn drop(&mut self) {
        lock(&self.state.reads).frames.truncate(self.depth);
    }
}
