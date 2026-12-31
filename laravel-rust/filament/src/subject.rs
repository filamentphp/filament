use std::any::{Any, TypeId};
use std::collections::HashMap;
use std::fmt;
use std::future::Future;
use std::sync::{Arc, Mutex};

use serde_json::{Map, Value};

use crate::Context;
#[cfg(feature = "database")]
use crate::actions::PivotAttributes;
use crate::forms::CallbackFuture;
#[cfg(feature = "database")]
use crate::infolists::DisplaySubject;
#[cfg(feature = "database")]
use crate::persistence::model::LinkedSubject;
use crate::tree::lock;

pub(crate) type Instance = Arc<dyn Any + Send + Sync>;
type Resolver = Arc<dyn Fn(Context) -> CallbackFuture<Option<Instance>> + Send + Sync>;

/// A trusted type and optional object shared by schemas and components. Entries read
/// a [`Value`] subject by name. A subject neither fills fields nor persists their state.
#[derive(Clone)]
pub struct Subject(Arc<Configuration>);

impl Subject {
    /// Identifies a native type without constructing an instance.
    #[must_use]
    pub fn of<M: Send + Sync + 'static>() -> Self {
        Self(Arc::new(Configuration {
            subject_type: Some(TypeId::of::<M>()),
            resolver_type: None,
            resource: None,
            dynamic: false,
            resolve: None,
        }))
    }

    /// Stops inheritance of both type and instance, for `without_subject()`.
    #[doc(hidden)]
    #[must_use]
    pub fn none() -> Self {
        Self(Arc::new(Configuration {
            subject_type: None,
            resolver_type: None,
            resource: None,
            dynamic: false,
            resolve: None,
        }))
    }

    /// Resolves an existing instance on the server. Perform a scoped lookup and
    /// explicitly authorize the action before returning it. Host errors are
    /// preserved; a failed lookup never turns into a creation form.
    #[must_use]
    pub fn resolve_using<M, F, Fut>(mut self, resolve: F) -> Self
    where
        M: Send + Sync + 'static,
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<M>> + Send + 'static,
    {
        let configuration = Arc::make_mut(&mut self.0);
        configuration.resolver_type = Some(TypeId::of::<M>());
        configuration.dynamic = true;
        configuration.resolve = Some(Arc::new(move |context| {
            let future = resolve(context);
            Box::pin(async move { Ok(Some(Arc::new(future.await?) as Instance)) })
        }));
        self
    }

    pub(crate) fn resolves_instance(&self) -> bool {
        self.0.dynamic && self.0.subject_type == self.0.resolver_type
    }

    pub(crate) async fn refresh(&self, context: &Context) -> laravel::Result<()> {
        let scope = context.subject.as_ref().expect("bound edit subject");
        if lock(&scope.instance).revision > 0 {
            return Ok(());
        }
        let resolve = self.0.resolve.as_ref().expect("edit subject resolver");
        let value = resolve(context.with_subject(None)).await?;
        let mut current = lock(&scope.instance);
        current.value = value;
        current.resolution += 1;
        context.memo().forget();
        Ok(())
    }

    #[cfg(feature = "database")]
    pub(crate) fn optional_resolve_using<M, F, Fut>(mut self, resolve: F) -> Self
    where
        M: Send + Sync + 'static,
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Option<M>>> + Send + 'static,
    {
        let configuration = Arc::make_mut(&mut self.0);
        configuration.resolver_type = Some(TypeId::of::<M>());
        configuration.resolve = Some(Arc::new(move |context| {
            let future = resolve(context);
            Box::pin(
                async move { Ok(future.await?.map(|instance| Arc::new(instance) as Instance)) },
            )
        }));
        self
    }

    #[cfg(feature = "database")]
    pub(crate) fn for_resource(mut self, identity: &Arc<()>) -> Self {
        Arc::make_mut(&mut self.0).resource = Some(Arc::clone(identity));
        self
    }

    pub(crate) fn already_scoped(&self, scope: &Scope) -> bool {
        matches!((&self.0.resource, &scope.resource), (Some(resource), Some(source)) if Arc::ptr_eq(resource, source))
    }

    pub(crate) async fn context(
        &self,
        context: &Context,
        address: &str,
    ) -> laravel::Result<Context> {
        if self.0.resolve.is_some() && self.0.subject_type != self.0.resolver_type {
            return Err(laravel::Error::msg(
                "the instance resolver's type does not match the subject",
            ));
        }

        let Some(subject_type) = self.0.subject_type else {
            return Ok(context.with_subject(None));
        };

        let (parent_version, parent_resolution) =
            context.subject.as_ref().map_or((0, 0), |scope| {
                let instance = lock(&scope.instance);
                (instance.revision, instance.resolution)
            });
        let mut scope = None;
        let kept = lock(&context.memo().subjects).get(address).cloned();

        if let Some(kept) = kept
            && kept.matches(self, context, parent_version)
        {
            // Explicit replacements survive state changes. Resolvers can depend on item order.
            if self.0.resolve.is_none()
                || lock(&kept.scope.instance).revision > 0
                || kept.parent_resolution == parent_resolution && context.state().holds(&kept.state)
            {
                return Ok(context.with_subject(Some(kept.scope)));
            }

            scope = Some(kept.scope);
        }

        let instance = match &self.0.resolve {
            Some(resolve) => resolve(context.clone()).await?,
            None => None,
        };
        // A view uses its native model for callbacks, but fields and entries must load
        // their values through the display reader, never directly from that model.
        #[cfg(feature = "database")]
        let (subject_type, instance, display) = match instance {
            Some(ref instance) if let Some(linked) = instance.downcast_ref::<LinkedSubject>() => {
                // An empty morph still has a parent scope, but no concrete model until creation.
                (
                    linked.model.unwrap_or(subject_type),
                    linked.record.clone(),
                    None,
                )
            }
            Some(instance)
                if let Some(display) = instance.downcast_ref::<DisplaySubject>()
                    && let Some((kind, record)) = display.0.view_record() =>
            {
                (
                    kind,
                    Some(record),
                    instance.downcast::<DisplaySubject>().ok(),
                )
            }
            instance => (subject_type, instance, None),
        };
        let scope = scope
            .filter(|scope| scope.subject_type == subject_type)
            .unwrap_or_else(|| {
                Arc::new(Scope {
                    subject_type,
                    resource: self.0.resource.clone(),
                    instance: Mutex::default(),
                    parent: context.subject.clone(),
                    #[cfg(feature = "database")]
                    is_action_parent: false,
                    #[cfg(feature = "database")]
                    pivot_attributes: None,
                })
            });

        {
            let mut current = lock(&scope.instance);
            current.value = instance;
            #[cfg(feature = "database")]
            {
                current.display = display;
            }
            current.resolution += 1;
        }

        lock(&context.memo().subjects).insert(
            address.to_owned(),
            Resolved {
                configuration: self.clone(),
                parent: context.subject.clone(),
                parent_version,
                parent_resolution,
                scope: Arc::clone(&scope),
                container: context.container(),
                state: context.state().snapshot(),
            },
        );

        Ok(context.with_subject(Some(scope)))
    }

    pub(crate) fn instance<M: Send + Sync + 'static>(value: M) -> Self {
        let instance: Instance = Arc::new(value);
        Self(Arc::new(Configuration {
            subject_type: Some(TypeId::of::<M>()),
            resolver_type: Some(TypeId::of::<M>()),
            resource: None,
            dynamic: false,
            resolve: Some(Arc::new(move |_| {
                let instance = Arc::clone(&instance);
                Box::pin(async move { Ok(Some(instance)) })
            })),
        }))
    }
}

impl From<Value> for Subject {
    fn from(value: Value) -> Self {
        Self::instance(value)
    }
}

impl fmt::Debug for Subject {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Subject")
            .field("subject_type", &self.0.subject_type)
            .finish_non_exhaustive()
    }
}

#[derive(Clone)]
struct Configuration {
    subject_type: Option<TypeId>,
    resolver_type: Option<TypeId>,
    resource: Option<Arc<()>>,
    dynamic: bool,
    resolve: Option<Resolver>,
}

pub(crate) struct Scope {
    subject_type: TypeId,
    pub(crate) resource: Option<Arc<()>>,
    instance: Mutex<InstanceState>,
    parent: Option<Arc<Scope>>,
    #[cfg(feature = "database")]
    is_action_parent: bool,
    /// The pivot attributes the related record action allows, whose fields read access from
    /// this owner. `None` when the binding doesn't come from the action's form.
    #[cfg(feature = "database")]
    pivot_attributes: Option<PivotAttributes>,
}

impl fmt::Debug for Scope {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("Scope")
            .field("subject_type", &self.subject_type)
            .finish_non_exhaustive()
    }
}

#[derive(Clone, Default)]
struct InstanceState {
    value: Option<Instance>,
    #[cfg(feature = "database")]
    display: Option<Arc<DisplaySubject>>,
    #[cfg(feature = "database")]
    view_item: Option<Arc<Value>>,
    // Resolver refreshes keep the scope; only explicit subject replacement changes its revision.
    revision: u64,
    resolution: u64,
}

#[derive(Clone)]
pub(crate) struct Resolved {
    configuration: Subject,
    parent: Option<Arc<Scope>>,
    parent_version: u64,
    parent_resolution: u64,
    scope: Arc<Scope>,
    container: String,
    state: Arc<Map<String, Value>>,
}

impl Resolved {
    fn matches(&self, subject: &Subject, context: &Context, parent_version: u64) -> bool {
        let same = Arc::ptr_eq(&self.configuration.0, &subject.0)
            || self.configuration.0.subject_type == subject.0.subject_type
                && self.configuration.0.resolve.is_none()
                && subject.0.resolve.is_none();
        let parent_same = match (&self.parent, &context.subject) {
            (Some(kept), Some(parent)) => Arc::ptr_eq(kept, parent),
            (None, None) => true,
            _ => false,
        };
        same && parent_same
            && self.container == context.container()
            && (subject.0.resolve.is_none() || self.parent_version == parent_version)
    }
}

pub(crate) type Subjects = Mutex<HashMap<String, Resolved>>;
#[derive(Default)]
pub(crate) struct Pending(Mutex<Option<Instance>>);

impl fmt::Debug for Pending {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("Pending").finish_non_exhaustive()
    }
}

pub(crate) type Replacement = Arc<Pending>;

impl Context {
    #[cfg(feature = "database")]
    pub(crate) fn view_display(&self) -> Option<Arc<DisplaySubject>> {
        lock(&self.subject.as_ref()?.instance).display.clone()
    }

    #[cfg(feature = "database")]
    pub(crate) fn view_item_values(&self) -> Option<Arc<Value>> {
        lock(&self.subject.as_ref()?.instance).view_item.clone()
    }

    #[cfg(feature = "database")]
    pub(crate) fn view_item(&self, record: Instance, values: Arc<Value>) -> Arc<Scope> {
        Arc::new(Scope {
            subject_type: record.as_ref().type_id(),
            resource: None,
            instance: Mutex::new(InstanceState {
                value: Some(record),
                view_item: Some(values),
                ..InstanceState::default()
            }),
            parent: self.subject.clone(),
            is_action_parent: false,
            #[cfg(feature = "database")]
            pivot_attributes: None,
        })
    }

    #[cfg(feature = "database")]
    pub(crate) fn for_record<M: Send + Sync + 'static>(&self, instance: Option<M>) -> Self {
        self.for_instance(
            TypeId::of::<M>(),
            instance.map(|instance| Arc::new(instance) as Instance),
        )
    }

    // A scoped re-read refreshes the current subject, not a child. The owner still
    // publishes the same pending replacement only after the write succeeds.
    #[cfg(feature = "database")]
    pub(crate) fn with_fresh_record<M: Send + Sync + 'static>(mut self, model: M) -> Self {
        self.subject = Some(Arc::new(Scope {
            subject_type: TypeId::of::<M>(),
            resource: None,
            instance: Mutex::new(InstanceState {
                value: Some(Arc::new(model)),
                ..InstanceState::default()
            }),
            parent: self.subject.as_ref().and_then(|scope| scope.parent.clone()),
            is_action_parent: false,
            #[cfg(feature = "database")]
            pivot_attributes: None,
        }));
        self
    }

    #[cfg(feature = "database")]
    pub(crate) fn for_action_parent(&self, owner: Instance) -> Self {
        self.bind_action_parent(owner, None)
    }

    /// Binds the owner of a related record action, which decides access to the fields of the
    /// pivot attributes the action allows.
    #[cfg(feature = "database")]
    pub(crate) fn for_pivot_owner(
        &self,
        owner: Instance,
        pivot_attributes: PivotAttributes,
    ) -> Self {
        self.bind_action_parent(owner, Some(pivot_attributes))
    }

    #[cfg(feature = "database")]
    fn bind_action_parent(
        &self,
        owner: Instance,
        pivot_attributes: Option<PivotAttributes>,
    ) -> Self {
        self.with_subject(Some(Arc::new(Scope {
            subject_type: owner.as_ref().type_id(),
            resource: None,
            instance: Mutex::new(InstanceState {
                value: Some(owner),
                ..InstanceState::default()
            }),
            parent: None,
            is_action_parent: true,
            pivot_attributes,
        })))
    }

    /// The owner that decides access to the field of pivot attribute `name` on the record bound
    /// here, or `None` when the owner's binding doesn't say which attributes its action allows,
    /// so the field stays hidden.
    ///
    /// # Errors
    /// Fails outside a related record action, or when the action doesn't allow the attribute,
    /// since the field would otherwise stay hidden without saying why.
    #[cfg(feature = "database")]
    pub(crate) fn pivot_owner(&self, name: &str) -> laravel::Result<Option<Self>> {
        let subject = self.subject.as_ref();
        let owner = subject
            .filter(|scope| scope.is_action_parent)
            .cloned()
            .or_else(|| {
                subject
                    .and_then(|scope| scope.parent.clone())
                    .filter(|parent| parent.is_action_parent)
            });
        let allowed = owner.as_ref().map(|owner| {
            owner.pivot_attributes.as_ref().map(|attributes| {
                attributes
                    .iter()
                    .any(|attribute| attribute.name() == name)
            })
        });
        match allowed {
            Some(None) => Ok(None),
            Some(Some(true)) => Ok(Some(self.with_subject(owner))),
            _ => Err(laravel::Error::msg(format!(
                "allow pivot attribute [pivot.{name}] on the action using `allow_pivot_attributes()`"
            ))),
        }
    }

    #[cfg(feature = "database")]
    pub(crate) fn form_parent(&self) -> Self {
        self.with_subject(self.subject.as_ref().and_then(|scope| {
            scope
                .parent
                .clone()
                .filter(|parent| parent.is_action_parent)
        }))
    }

    pub(crate) fn for_instance(&self, subject_type: TypeId, value: Option<Instance>) -> Self {
        self.with_subject(Some(Arc::new(Scope {
            subject_type,
            resource: None,
            instance: Mutex::new(InstanceState {
                value,
                ..InstanceState::default()
            }),
            parent: self.subject.clone(),
            #[cfg(feature = "database")]
            is_action_parent: false,
            #[cfg(feature = "database")]
            pivot_attributes: None,
        })))
    }

    /// The immediate parent's instance, such as the post owning a comment in a
    /// persistence callback. Every form starts a new ancestry boundary.
    ///
    /// # Errors
    /// Returns an error when `M` differs from the parent's subject type.
    pub fn parent_subject<M: Send + Sync + 'static>(&self) -> laravel::Result<Option<Arc<M>>> {
        let parent = self.subject.as_ref().and_then(|scope| scope.parent.clone());
        self.with_subject(parent).subject::<M>()
    }

    /// The native Rust type, or `None` in a data-only scope.
    #[must_use]
    pub fn subject_type(&self) -> Option<TypeId> {
        let model = self.subject.as_ref()?.subject_type;
        #[cfg(feature = "database")]
        if model == TypeId::of::<LinkedSubject>() {
            return None;
        }
        Some(model)
    }

    pub(crate) fn has_subject(&self) -> bool {
        self.subject
            .as_ref()
            .is_some_and(|scope| lock(&scope.instance).value.is_some())
    }

    #[cfg(feature = "database")]
    pub(crate) fn allows_form_column(&self, column: &str) -> bool {
        // A relationship action's child is still the form root. Only its descendants are exempt.
        self.form_columns
            .as_ref()
            .is_none_or(|columns| columns.contains(column))
            || self
                .subject
                .as_ref()
                .and_then(|scope| scope.parent.as_ref())
                .is_some_and(|parent| !parent.is_action_parent)
    }

    /// The nearest resolved instance, or `None` when none is bound. Asking
    /// for another subject type is a developer error. Shared ownership keeps
    /// the instance available across asynchronous callbacks without copying it.
    ///
    /// # Errors
    /// Returns an error when `M` differs from the subject type.
    pub fn subject<M: Send + Sync + 'static>(&self) -> laravel::Result<Option<Arc<M>>> {
        let Some(subject_type) = self.subject_type() else {
            return Ok(None);
        };

        if subject_type != TypeId::of::<M>() {
            return Err(laravel::Error::msg(
                "the requested instance type does not match the subject type",
            ));
        }

        self.subject_instance()
            .map(|instance| {
                instance
                    .downcast::<M>()
                    .map_err(|_| laravel::Error::msg("the bound instance has an invalid type"))
            })
            .transpose()
    }

    pub(crate) fn subject_instance(&self) -> Option<Instance> {
        let scope = self.subject.as_ref()?;
        self.replacement
            .as_ref()
            .and_then(|replacement| lock(&replacement.0).clone())
            .or_else(|| lock(&scope.instance).value.clone())
    }

    /// Replaces this scope's instance after application code writes it. Only
    /// submit handlers and writing methods may publish replacements, and
    /// only on success. Replacing the subject neither persists nor clears form state.
    ///
    /// # Errors
    /// Returns an error outside a writing callback, or when the instance's
    /// type differs from the subject type.
    pub fn replace_subject<M: Send + Sync + 'static>(&self, instance: M) -> laravel::Result<()> {
        let Some(replacement) = &self.replacement else {
            return Err(laravel::Error::msg(
                "subjects can only be replaced by a submit handler or writing method",
            ));
        };

        if self.subject_type() != Some(TypeId::of::<M>()) {
            return Err(laravel::Error::msg(
                "a replacement instance must match the subject type",
            ));
        }

        *lock(&replacement.0) = Some(Arc::new(instance));
        Ok(())
    }

    pub(crate) fn publish_subject(&self) -> Option<impl FnOnce() + use<>> {
        if let Some(scope) = &self.subject
            && let Some(replacement) = &self.replacement
            && let Some(instance) = lock(&replacement.0).take()
        {
            let mut current = lock(&scope.instance);
            let previous = current.clone();
            current.value = Some(instance);
            current.revision += 1;
            drop(current);
            self.memo().forget();
            let scope = Arc::clone(scope);
            let context = self.clone();
            return Some(move || {
                *lock(&scope.instance) = previous;
                context.memo().forget();
            });
        }

        None
    }
}
