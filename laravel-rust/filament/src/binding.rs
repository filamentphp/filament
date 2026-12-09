use std::any::{Any, TypeId};
use std::collections::HashMap;
use std::fmt;
use std::future::Future;
use std::sync::{Arc, Mutex};

use serde_json::{Map, Value};

use crate::Context;
use crate::forms::CallbackFuture;
use crate::tree::lock;

type Record = Arc<dyn Any + Send + Sync>;
type Resolver = Arc<dyn Fn(Context) -> CallbackFuture<Option<Record>> + Send + Sync>;

/// Trusted model context shared by forms, layout components and custom fields.
/// Binding neither fills fields nor persists their state.
#[derive(Clone)]
pub struct Binding(Arc<Configuration>);

impl Binding {
    /// Identifies a host model type without constructing a record.
    #[must_use]
    pub fn model<M: Send + Sync + 'static>() -> Self {
        Self(Arc::new(Configuration {
            model: Some(TypeId::of::<M>()),
            resolver_model: None,
            resolve: None,
        }))
    }

    /// Explicitly stops inheritance of both model and record.
    #[must_use]
    pub fn data_only() -> Self {
        Self(Arc::new(Configuration {
            model: None,
            resolver_model: None,
            resolve: None,
        }))
    }

    /// Resolves an existing record on the server. Perform a scoped lookup and
    /// explicitly authorize the action before returning it. Host errors are
    /// preserved; a failed lookup never turns into a creation form.
    #[must_use]
    pub fn record_using<M, F, Fut>(mut self, resolve: F) -> Self
    where
        M: Send + Sync + 'static,
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<M>> + Send + 'static,
    {
        let configuration = Arc::make_mut(&mut self.0);
        configuration.resolver_model = Some(TypeId::of::<M>());
        configuration.resolve = Some(Arc::new(move |context| {
            let future = resolve(context);
            Box::pin(async move { Ok(Some(Arc::new(future.await?) as Record)) })
        }));
        self
    }

    #[cfg(feature = "database")]
    pub(crate) fn optional_record_using<M, F, Fut>(mut self, resolve: F) -> Self
    where
        M: Send + Sync + 'static,
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Option<M>>> + Send + 'static,
    {
        let configuration = Arc::make_mut(&mut self.0);
        configuration.resolver_model = Some(TypeId::of::<M>());
        configuration.resolve = Some(Arc::new(move |context| {
            let future = resolve(context);
            Box::pin(async move { Ok(future.await?.map(|record| Arc::new(record) as Record)) })
        }));
        self
    }

    pub(crate) async fn context(&self, context: &Context, address: &str) -> laravel::Result<Context> {
        if self.0.resolve.is_some() && self.0.model != self.0.resolver_model {
            return Err(laravel::Error::msg(
                "the record resolver's model does not match the binding",
            ));
        }
        let Some(model) = self.0.model else {
            return Ok(context.with_binding(None));
        };
        let (parent_version, parent_resolution) = context.binding.as_ref().map_or((0, 0), |scope| {
            let record = lock(&scope.record);
            (record.revision, record.resolution)
        });
        let mut scope = None;
        let kept = lock(&context.memo().bindings).get(address).cloned();
        if let Some(kept) = kept {
            let same = Arc::ptr_eq(&kept.configuration.0, &self.0)
                || kept.configuration.0.model == self.0.model
                    && kept.configuration.0.resolve.is_none()
                    && self.0.resolve.is_none();
            let parent_same = match (&kept.parent, &context.binding) {
                (Some(kept), Some(parent)) => Arc::ptr_eq(kept, parent),
                (None, None) => true,
                _ => false,
            };
            // An explicit replacement remains authoritative for this request.
            let input_same = lock(&kept.scope.record).revision > 0
                || kept.parent_resolution == parent_resolution && kept.state == context.state().snapshot();
            if same
                && (self.0.resolve.is_none()
                    || parent_same && kept.parent_version == parent_version && kept.container == context.container())
            {
                if self.0.resolve.is_none() || input_same {
                    return Ok(context.with_binding(Some(kept.scope)));
                }
                scope = Some(kept.scope);
            }
        }

        let record = match &self.0.resolve {
            Some(resolve) => resolve(context.clone()).await?,
            None => None,
        };
        let scope = scope.unwrap_or_else(|| {
            Arc::new(Scope {
                model,
                record: Mutex::default(),
                parent: context.binding.clone(),
            })
        });
        {
            let mut current = lock(&scope.record);
            current.value = record;
            current.resolution += 1;
        }
        lock(&context.memo().bindings).insert(
            address.to_owned(),
            Resolved {
                configuration: self.clone(),
                parent: context.binding.clone(),
                parent_version,
                parent_resolution,
                scope: Arc::clone(&scope),
                container: context.container(),
                state: context.state().snapshot(),
            },
        );
        Ok(context.with_binding(Some(scope)))
    }
}

impl fmt::Debug for Binding {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Binding")
            .field("model", &self.0.model)
            .finish_non_exhaustive()
    }
}

#[derive(Clone)]
struct Configuration {
    model: Option<TypeId>,
    resolver_model: Option<TypeId>,
    resolve: Option<Resolver>,
}

pub(crate) struct Scope {
    model: TypeId,
    record: Mutex<RecordState>,
    parent: Option<Arc<Scope>>,
}

impl fmt::Debug for Scope {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Scope")
            .field("model", &self.model)
            .finish_non_exhaustive()
    }
}

#[derive(Clone, Default)]
struct RecordState {
    value: Option<Record>,
    // Resolver refreshes keep the scope; only explicit rebinding changes its revision.
    revision: u64,
    resolution: u64,
}

#[derive(Clone)]
pub(crate) struct Resolved {
    configuration: Binding,
    parent: Option<Arc<Scope>>,
    parent_version: u64,
    parent_resolution: u64,
    scope: Arc<Scope>,
    container: String,
    state: Arc<Map<String, Value>>,
}

pub(crate) type Bindings = Mutex<HashMap<String, Resolved>>;
#[derive(Default)]
pub(crate) struct Pending(Mutex<Option<Record>>);

impl fmt::Debug for Pending {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Pending").finish_non_exhaustive()
    }
}

pub(crate) type Replacement = Arc<Pending>;

impl Context {
    #[cfg(feature = "database")]
    pub(crate) fn for_record<M: Send + Sync + 'static>(&self, record: Option<M>) -> Self {
        self.with_binding(Some(Arc::new(Scope {
            model: TypeId::of::<M>(),
            record: Mutex::new(RecordState {
                value: record.map(|record| Arc::new(record) as Record),
                ..RecordState::default()
            }),
            parent: self.binding.clone(),
        })))
    }

    /// The immediate parent's record, such as the post owning a comment in a
    /// persistence callback. Every form starts a new ancestry boundary.
    ///
    /// # Errors
    /// Returns an error when `M` differs from the parent's model type.
    pub fn parent_record<M: Send + Sync + 'static>(&self) -> laravel::Result<Option<Arc<M>>> {
        let parent = self.binding.as_ref().and_then(|scope| scope.parent.clone());
        self.with_binding(parent).record::<M>()
    }

    /// The host model's Rust type, or `None` in a data-only scope.
    #[must_use]
    pub fn model(&self) -> Option<TypeId> {
        self.binding.as_ref().map(|scope| scope.model)
    }

    /// The nearest authorized record, or `None` when none is bound. Asking
    /// for another model type is a developer error. Shared ownership keeps
    /// the record available across asynchronous callbacks without copying it.
    ///
    /// # Errors
    /// Returns an error when `M` differs from the bound model type.
    pub fn record<M: Send + Sync + 'static>(&self) -> laravel::Result<Option<Arc<M>>> {
        let Some(scope) = &self.binding else { return Ok(None) };
        if scope.model != TypeId::of::<M>() {
            return Err(laravel::Error::msg(
                "the requested record type does not match the bound model",
            ));
        }
        let replacement = self
            .replacement
            .as_ref()
            .and_then(|replacement| lock(&replacement.0).clone());
        replacement
            .or_else(|| lock(&scope.record).value.clone())
            .map(|record| {
                record
                    .downcast::<M>()
                    .map_err(|_| laravel::Error::msg("the bound record has an invalid type"))
            })
            .transpose()
    }

    /// Replaces this scope's record after application code writes it. Only
    /// submit handlers and writing methods may publish replacements, and
    /// only on success. Rebinding neither persists nor clears form state.
    ///
    /// # Errors
    /// Returns an error outside a writing callback, or when the record's
    /// type differs from the bound model.
    pub fn rebind<M: Send + Sync + 'static>(&self, record: M) -> laravel::Result<()> {
        let Some(replacement) = &self.replacement else {
            return Err(laravel::Error::msg(
                "records can only be rebound by a submit handler or writing method",
            ));
        };
        if self.model() != Some(TypeId::of::<M>()) {
            return Err(laravel::Error::msg("a replacement record must match the bound model"));
        }
        *lock(&replacement.0) = Some(Arc::new(record));
        Ok(())
    }

    pub(crate) fn publish_binding(&self) -> Option<impl FnOnce()> {
        if let Some(scope) = &self.binding
            && let Some(replacement) = &self.replacement
            && let Some(record) = lock(&replacement.0).take()
        {
            let mut current = lock(&scope.record);
            let previous = current.clone();
            current.value = Some(record);
            current.revision += 1;
            drop(current);
            self.memo().forget();
            let scope = Arc::clone(scope);
            let context = self.clone();
            return Some(move || {
                *lock(&scope.record) = previous;
                context.memo().forget();
            });
        }
        None
    }
}
