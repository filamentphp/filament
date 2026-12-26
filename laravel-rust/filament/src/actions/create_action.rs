use std::fmt;
use std::future::Future;
use std::marker::PhantomData;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::model::{CreateBuilder, Model};
use laravel::rate_limit::{self, Limit};
use serde::de::IgnoredAny;
use serde_json::{Map, Value};

use super::action::{Feedback, HandlerKind, ResourceAbility};
use super::resource_action::Prebuilt;
use super::{Action, FormFill, Placement, RegisteredAction};
use crate::context::ActionStop;
use crate::forms::{CallbackFuture, FieldName, Form, FormState, get_path};
use crate::notifications::{Notification, Status};
pub use crate::persistence::model::CreateData;
use crate::persistence::{ModelPersistence, Operation};
use crate::props::{Prop, non_empty};
use crate::resources::Resource;
use crate::schemas::{Method, ModalConfiguration};
use crate::tree::{Tree, lock};
use crate::{Color, Context, Heroicon, Schema};

type Data = Map<String, Value>;
type Hook = Arc<dyn Fn(Context) -> CallbackFuture<()> + Send + Sync>;
type Transform = Arc<dyn Fn(Context, Data) -> CallbackFuture<Data> + Send + Sync>;

const BUILT_IN: HandlerKind =
    HandlerKind::BuiltIn("filament::actions::CreateAction", ResourceAbility::Create);

/// Field paths or a callback that returns the next draft's retained values.
pub struct PreservedData<Kind>(Preserve, PhantomData<fn() -> Kind>);

impl<Kind> fmt::Debug for PreservedData<Kind> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("PreservedData")
            .finish_non_exhaustive()
    }
}

impl<I, T> From<I> for PreservedData<(T,)>
where
    I: IntoIterator<Item = T>,
    T: Into<FieldName>,
{
    fn from(paths: I) -> Self {
        Self(
            Preserve::Paths(paths.into_iter().map(|path| path.into().name).collect()),
            PhantomData,
        )
    }
}

impl<F, Fut> From<F> for PreservedData<(F, Fut)>
where
    F: Fn(Context, Data) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Data>> + Send + 'static,
{
    fn from(callback: F) -> Self {
        Self(
            Preserve::Using(Arc::new(move |context, data| {
                Box::pin(callback(context, data))
            })),
            PhantomData,
        )
    }
}

#[derive(Clone)]
enum Preserve {
    Paths(Vec<String>),
    Using(Transform),
}

#[derive(Clone)]
pub(crate) struct ActionForm {
    pub(crate) before_fill: Option<Hook>,
    pub(crate) after_fill: Option<Hook>,
    pub(crate) before_validate: Option<Hook>,
    pub(crate) after_validate: Option<Hook>,
    pub(super) limit: Option<(Prop<String>, Limit)>,
    another: Prop<bool>,
    preserve: Preserve,
    pub(super) notification: Option<Feedback>,
    pub(super) redirect: Option<Prop<String>>,
}

impl ActionForm {
    pub(crate) async fn authorize_submit(&self, context: &Context) -> laravel::Result<()> {
        if context.arguments().get("another") == Some(&Value::Bool(true))
            && !self.another.resolve(context).await?
        {
            return Err(laravel::abort(403));
        }
        if let Some((key, limit)) = &self.limit {
            rate_limit::attempt(&key.resolve(context).await?, *limit).await??;
        }
        Ok(())
    }

    pub(crate) async fn success(
        &self,
        context: Context,
        source: &Context,
        tree: &Tree,
        state: &FormState,
    ) -> laravel::Result<Value> {
        let mut success = Data::new();
        let notification = match &self.notification {
            Some(Feedback::Title(title)) => non_empty(title.resolve(&context).await?)
                .map(|title| Notification::new().title(title)),
            Some(Feedback::Message(notification)) => Some(notification.resolve(&context).await?),
            None => None,
        };
        if context.arguments().get("another") == Some(&Value::Bool(true)) {
            // A listed field keeps its submitted value, and a listed repeater keeps its rows.
            let (values, listed) = match &self.preserve {
                Preserve::Paths(paths) if paths.is_empty() => (None, None),
                Preserve::Paths(paths) => (Some((*state.snapshot()).clone()), Some(paths)),
                Preserve::Using(preserve) => (
                    Some(preserve(context, (*state.snapshot()).clone()).await?),
                    None,
                ),
            };
            if let Some(values) = values {
                let mut retained = Data::new();
                let source = source.sharing(state);
                for (index, field, path) in tree.fields() {
                    if listed.is_some_and(|roots| {
                        !roots.iter().any(|root| {
                            path == root
                                || path
                                    .strip_prefix(root.as_str())
                                    .is_some_and(|rest| rest.starts_with('.'))
                        })
                    }) {
                        continue;
                    }
                    if let Some(value) = get_path(&values, path)
                        && !tree.hidden_disabled(index, &source, state).await?.0
                        && field.can_preserve_value(&tree.at(&source, index)).await?
                    {
                        retained.insert(path.to_owned(), field.flat(value.clone()));
                    }
                }
                success.insert("preserve".to_owned(), Value::Object(retained));
            }
        } else if let Some(url) = &self.redirect
            && let Some(url) = non_empty(url.resolve(&context).await?)
        {
            success.insert("redirectUrl".to_owned(), url.into());
        }
        if let Some(notification) = notification {
            notification
                .or_status(Status::Success)
                .send(source.request())?;
        }
        Ok(Value::Object(success))
    }
}

macro_rules! hook {
    ($name:ident, $field:ident, $doc:literal) => {
        #[doc = $doc]
        #[must_use]
        pub fn $name<F, Fut>(mut self, callback: F) -> Self
        where
            F: Fn(Context) -> Fut + Send + Sync + 'static,
            Fut: Future<Output = laravel::Result<()>> + Send + 'static,
        {
            Arc::make_mut(&mut self.action);
            self.form.$field = Some(Arc::new(move |context| Box::pin(callback(context))));
            self
        }
    };
}

/// Creates a record through a registered resource's form and policies.
#[derive(Clone)]
pub struct CreateAction<M: Model> {
    /// The registered definition. Every setter calls `Arc::make_mut()`, so a
    /// changed copy of a registered definition becomes a new definition.
    action: Arc<Action>,
    label: Option<Prop<String>>,
    schema: Option<Schema>,
    form: ActionForm,
    customize_another: Option<Arc<dyn Fn(Action) -> Action + Send + Sync>>,
    before: Option<Hook>,
    mapping: ModelPersistence<M>,
}

impl<M: Model> CreateAction<M> {
    /// Creates the `create` action.
    #[must_use]
    pub fn new() -> Self {
        let action = Action::new("create")
            .icon(|context: Context| async move {
                Ok(if context.in_menu {
                    Heroicon::Plus.as_str().to_owned()
                } else {
                    String::new()
                })
            })
            .resource_action(false);
        let action = action.with_handler_kind(BUILT_IN);
        Self {
            action: Arc::new(action),
            label: None,
            schema: None,
            form: ActionForm {
                before_fill: None,
                after_fill: None,
                before_validate: None,
                after_validate: None,
                limit: None,
                another: true.into(),
                preserve: Preserve::Paths(Vec::new()),
                notification: Some(Feedback::Title("Created".into())),
                redirect: None,
            },
            customize_another: None,
            before: None,
            mapping: ModelPersistence::new(),
        }
    }

    /// Changes the registered action name.
    #[must_use]
    pub fn key(mut self, key: impl Into<String>) -> Self {
        self.action = Arc::new((*self.action).clone().key(key));
        self
    }

    /// Replaces the inferred trigger label.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        Arc::make_mut(&mut self.action);
        self.label = Some(label.into());
        self
    }

    /// Configures the dialog or slide-over.
    #[must_use]
    pub fn modal(mut self, modal: impl ModalConfiguration) -> Self {
        self.action = Arc::new((*self.action).clone().modal(modal));
        self
    }

    /// Overrides the resource's schema for this action.
    #[must_use]
    pub fn schema(mut self, schema: impl Into<Schema>) -> Self {
        Arc::make_mut(&mut self.action);
        self.schema = Some(schema.into());
        self
    }

    /// Supplies the initial data before field defaults are applied.
    #[must_use]
    pub fn fill_form<Kind>(mut self, fill: impl Into<FormFill<Kind>>) -> Self {
        self.action = Arc::new((*self.action).clone().fill_form(fill));
        self
    }

    hook!(
        before_form_filled,
        before_fill,
        "Runs before filling the form."
    );
    hook!(
        after_form_filled,
        after_fill,
        "Runs after filling the form."
    );
    hook!(
        before_form_validated,
        before_validate,
        "Runs before validating the draft."
    );
    hook!(
        after_form_validated,
        after_validate,
        "Runs once validation succeeds."
    );

    /// Changes submitted data before the write.
    #[must_use]
    pub fn mutate_data_using<F, Fut>(mut self, mutate: F) -> Self
    where
        F: Fn(Context, CreateData<M>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<CreateData<M>>> + Send + 'static,
    {
        Arc::make_mut(&mut self.action);
        self.mapping.mutate_create = Some(Arc::new(move |context, data| {
            Box::pin(mutate(context, data))
        }));
        self
    }

    /// Runs after data mutation, before the write.
    #[must_use]
    pub fn before<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        Arc::make_mut(&mut self.action);
        self.before = Some(Arc::new(move |context| Box::pin(callback(context))));
        self
    }

    /// Replaces the insert with a callback receiving the populated native builder.
    #[must_use]
    pub fn using<F, Fut>(mut self, create: F) -> Self
    where
        F: Fn(Context, CreateBuilder<M>) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<M>> + Send + 'static,
    {
        Arc::make_mut(&mut self.action).handler_kind =
            Some(HandlerKind::Using(ResourceAbility::Create));
        self.mapping = self.mapping.create_using(create);
        self
    }

    /// Restores the default insert.
    #[must_use]
    pub fn without_using(mut self) -> Self {
        Arc::make_mut(&mut self.action).handler_kind = Some(BUILT_IN);
        self.mapping.create = None;
        self
    }

    /// Runs after saving the new model and its relationships, before commit.
    /// Reporting `context.failure()` rolls back the new record.
    #[must_use]
    pub fn after<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Context, M) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        Arc::make_mut(&mut self.action);
        self.mapping.after_write = Some(Arc::new(move |mut context: Context, model| {
            let state = Arc::clone(context.action.get_or_insert_with(Arc::default));
            let after = callback(context, model);
            Box::pin(async move {
                after.await?;
                // Like an error, reported feedback rolls back the new record.
                if let Some(stop) = lock(&state).feedback.take() {
                    return Err(ActionStop::Failure(stop.feedback().1.to_owned()).into());
                }
                Ok(())
            })
        }));
        self
    }

    /// Sends this popup after creation, evaluated with the saved model.
    #[must_use]
    pub fn success_notification(mut self, notification: impl Into<Prop<Notification>>) -> Self {
        Arc::make_mut(&mut self.action);
        self.form.notification = Some(Feedback::Message(notification.into()));
        self
    }

    /// Sets the notification title, evaluated with the saved model.
    #[must_use]
    pub fn success_notification_title(mut self, title: impl Into<Prop<String>>) -> Self {
        Arc::make_mut(&mut self.action);
        self.form.notification = Some(Feedback::Title(title.into()));
        self
    }

    /// Suppresses the success notification.
    #[must_use]
    pub fn without_success_notification_title(mut self) -> Self {
        Arc::make_mut(&mut self.action);
        self.form.notification = None;
        self
    }

    /// Redirects after a successful non-repeating submission.
    #[must_use]
    pub fn success_redirect_url(mut self, url: impl Into<Prop<String>>) -> Self {
        Arc::make_mut(&mut self.action);
        self.form.redirect = Some(url.into());
        self
    }

    /// Stays on the current page after creation.
    #[must_use]
    pub fn without_success_redirect_url(mut self) -> Self {
        Arc::make_mut(&mut self.action);
        self.form.redirect = None;
        self
    }

    /// Whether to offer and accept repeated creation.
    #[must_use]
    pub fn create_another(mut self, condition: impl Into<Prop<bool>>) -> Self {
        Arc::make_mut(&mut self.action);
        self.form.another = condition.into();
        self
    }

    /// Customizes the additional submit button.
    #[must_use]
    pub fn create_another_action(
        mut self,
        customize: impl Fn(Action) -> Action + Send + Sync + 'static,
    ) -> Self {
        Arc::make_mut(&mut self.action);
        self.customize_another = Some(Arc::new(customize));
        self
    }

    /// Retains field paths or a callback's selection from the original draft.
    #[must_use]
    pub fn preserve_form_data_when_creating_another<Kind>(
        mut self,
        data: impl Into<PreservedData<Kind>>,
    ) -> Self {
        Arc::make_mut(&mut self.action);
        self.form.preserve = data.into().0;
        self
    }

    /// Returns the additional submit button unless disabled.
    #[must_use]
    pub fn get_create_another_action(&self) -> Option<Action> {
        if self.form.another.value() == Some(&false) {
            return None;
        }
        let mut action = Action::new("createAnother")
            .label("Create & create another")
            .color(Color::Gray)
            .submit()
            .arguments([("another", true)])
            .reset_form_after_submit([])
            .visible(self.form.another.clone());
        if let Some(customize) = &self.customize_another {
            action = customize(action);
        }
        Some(action)
    }

    /// Returns the same form for a full page, including its submit buttons.
    ///
    /// # Errors
    /// Returns an error if this definition isn't registered on the resource.
    pub fn get_form<A: Authenticatable>(&self, resource: &Resource<M, A>) -> laravel::Result<Form> {
        let mut form = self
            .make_form(resource, self.action.name())?
            .submit_action_label("Create");
        self.action.fill_create_form(&mut form);
        if let Some(another) = self.get_create_another_action() {
            form = form.footer(Schema::start([another]));
        }
        Ok(form)
    }

    /// Validates and saves data in the current request without rendering a form.
    ///
    /// # Errors
    /// Returns registration, policy, validation, hook or persistence errors.
    pub async fn run<A: Authenticatable>(
        &self,
        resource: &Resource<M, A>,
        context: &Context,
        input: Data,
    ) -> laravel::Result<M> {
        let mut form = self.make_form(resource, self.action.name())?;
        self.action.fill_create_form(&mut form);
        let user = context.request().user::<A>().await?.or_abort(401)?;
        resource.authorize_view_any(&user).await?;
        resource.authorize_create(&user).await?;
        let saved = form.submit_once(context, &form.key, &input).await?;
        Ok((*saved.subject::<M>()?.or_abort(500)?).clone())
    }

    fn make_form<A: Authenticatable>(
        &self,
        resource: &Resource<M, A>,
        key: &str,
    ) -> laravel::Result<Form> {
        resource.actions.require(&self.action)?;
        let identity = Arc::clone(&resource.identity);
        let definition = Arc::clone(&self.action);
        let slug = resource.slug.clone();
        let authorize = move |context: Context| {
            let identity = Arc::clone(&identity);
            let definition = Arc::clone(&definition);
            let slug = slug.clone();
            async move {
                let owner = context.resource::<M, A>(&slug)?;
                if !Arc::ptr_eq(&identity, &owner.identity) || !owner.actions.contains(&definition)
                {
                    return Err(laravel::abort(404));
                }
                let user = context.request().user::<A>().await?.or_abort(401)?;
                owner.authorize_view_any(&user).await?;
                owner.authorize_create(&user).await?;
                owner.tenant_ownership()?;
                Ok(())
            }
        };
        let check = authorize.clone();
        let mut mapping = self
            .mapping
            .clone()
            .authorize_using(move |context, operation| {
                let authorized = authorize(context);
                async move {
                    if !matches!(operation, Operation::Create) {
                        return Err(laravel::abort(403));
                    }
                    authorized.await
                }
            });
        if let Some(before) = self.before.clone() {
            mapping = mapping.mutate_data_before_create_using(move |context, data| {
                let before = before.clone();
                async move {
                    before(context).await?;
                    Ok(data)
                }
            });
        }
        let mut form = Form::new(key)
            .schema(self.schema.clone().unwrap_or_else(|| resource.get_form()))
            .without_success_notification()
            .persistence(mapping)
            .hidden(move |context| {
                let authorized = check(context);
                async move {
                    match authorized.await {
                        Ok(()) => Ok(false),
                        Err(error) if error.status().is_client_error() => Ok(true),
                        Err(error) => Err(error),
                    }
                }
            });
        form.action = Some(Arc::new(self.form.clone()));
        Ok(form)
    }

    fn place<A: Authenticatable>(&self, resource: &Resource<M, A>) -> laravel::Result<Action> {
        // The form owns the write. Its handoff must not write the submitted values again.
        let (mut action, mut defaults) = Prebuilt::bind(
            &self.action,
            resource,
            Method::write(|_, _: IgnoredAny| async { Ok(()) }),
            |owner, user, _| Box::pin(owner.create_authorization_response(user)),
            "The record could not be created.",
        )?;
        defaults.heading = Some(format!("Create {}", resource.title_case_label()).into());
        action.prebuilt = Some(Box::new(defaults));
        let label = self
            .label
            .clone()
            .unwrap_or_else(|| format!("New {}", resource.get_model_label()).into());
        Ok(action.label(label).with_submit_form(
            self.make_form(resource, "form")?,
            self.get_create_another_action(),
        ))
    }
}

impl<M: Model> Default for CreateAction<M> {
    fn default() -> Self {
        Self::new()
    }
}

impl<M: Model, A: Authenticatable> RegisteredAction<Resource<M, A>> for CreateAction<M> {
    fn definition(&self) -> Arc<Action> {
        Arc::clone(&self.action)
    }

    fn placement(&self) -> Option<Placement<Resource<M, A>>> {
        let create = self.clone();
        Some(Arc::new(move |resource| create.place(resource)))
    }
}

impl<M: Model> fmt::Debug for CreateAction<M> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("CreateAction")
            .field("action", &self.action)
            .finish_non_exhaustive()
    }
}
