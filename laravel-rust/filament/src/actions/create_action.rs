use std::fmt;
use std::future::Future;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::{Ability, Authenticatable};
use laravel::model::{CreateBuilder, Model};
use serde::de::IgnoredAny;

use super::action::{Feedback, HandlerKind, ResourceAbility};
use super::receipts::{ResultContext, ResultGuard};
use super::resource_action::Prebuilt;
use super::save_record::{ActionForm, Data, PreservedData, hook, save_action_methods};
use super::{Action, CreateData, FormFill, Placement, RegisteredAction};
use crate::context::ActionStop;
use crate::forms::Form;
use crate::notifications::Notification;
use crate::persistence::{ModelPersistence, Operation};
use crate::props::Prop;
use crate::resources::{Resource, ResourceRecord};
use crate::schemas::{Method, ModalConfiguration, Wizard, WizardSteps};
use crate::tree::lock;
use crate::{Color, Context, Heroicon, Schema};

const BUILT_IN: HandlerKind =
    HandlerKind::BuiltIn("filament::actions::CreateAction", ResourceAbility::Create);

/// Creates a record through a registered resource's form and policies.
#[derive(Clone)]
pub struct CreateAction<M: ResourceRecord> {
    pub(super) action: Arc<Action>,
    pub(super) label: Option<Prop<String>>,
    pub(super) form: ActionForm,
    customize_another: Option<Arc<dyn Fn(Action) -> Action + Send + Sync>>,
    pub(super) mapping: M::Mapping,
}

impl<M: ResourceRecord> CreateAction<M> {
    super::save_record::save_schema!();
    save_action_methods!(@shared CreateData);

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
        Self {
            action: Arc::new(action.with_handler_kind(BUILT_IN)),
            label: None,
            form: ActionForm::new(
                "filament-actions::create.single.notifications.created.title",
                "filament-actions::create.single.failure",
                true,
            ),
            customize_another: None,
            mapping: M::Mapping::default(),
        }
    }
}

impl<M: Model> CreateAction<M> {
    save_action_methods!(CreateData);

    /// Requires a request ID and stores a receipt for API creates.
    #[must_use]
    pub fn retryable(mut self, enabled: bool) -> Self {
        Arc::make_mut(&mut self.action).retryable = enabled;
        self
    }

    /// Authorizes each retryable API create and result lookup.
    #[must_use]
    pub fn authorize_result_using<A: Model + Authenticatable, Marker: 'static>(
        mut self,
        authorize: impl for<'a> Ability<A, ResultContext<'a, ()>, Marker> + 'static,
    ) -> Self {
        Arc::make_mut(&mut self.action).result_guard =
            Some(Arc::new(ResultGuard::<A, ()>::new(authorize)));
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
            .label(Prop::translated(
                "filament-actions::create.single.modal.actions.create_another.label",
            ))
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
            .submit_action_label(Prop::translated(
                "filament-actions::create.single.modal.actions.create.label",
            ));
        self.action.fill_action_form(&mut form);
        Ok(ActionForm::inline(
            form,
            self.get_create_another_action(),
            None,
        ))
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
        self.action.fill_action_form(&mut form);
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
        let resolve = Prebuilt::resolver(&self.action, resource);
        let authorize = move |context: Context| {
            let owner = resolve(&context);
            async move {
                let owner = owner?;
                let user = context.request().user::<A>().await?.or_abort(401)?;
                owner.authorize_view_any(&user).await?;
                owner.authorize_create(&user).await?;
                owner.tenant_ownership()?;
                Ok(())
            }
        };
        let check = authorize.clone();
        let mapping = self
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
        Ok(self
            .form(key, resource.get_form(), mapping)
            .hidden(move |context| {
                let authorized = check(context);
                async move {
                    match authorized.await {
                        Ok(()) => Ok(false),
                        Err(error) if error.status().is_client_error() => Ok(true),
                        Err(error) => Err(error),
                    }
                }
            }))
    }

    fn place<A: Authenticatable>(&self, resource: &Resource<M, A>) -> laravel::Result<Action> {
        // The form owns the write. Its handoff must not write the submitted values again.
        let (mut action, mut defaults) = Prebuilt::bind(
            &self.action,
            resource,
            Method::write(|_, _: IgnoredAny| async { Ok(()) }),
            |owner, user, _| Box::pin(owner.create_authorization_response(user)),
            self.form.failure,
        )?;
        defaults.heading = Some(Prop::translated_with(
            "filament-actions::create.single.modal.heading",
            vec![("label", resource.title_case_label())],
        ));
        action.prebuilt = Some(Box::new(defaults));
        let label = self.label.clone().unwrap_or_else(|| {
            Prop::translated_with(
                "filament-actions::create.single.label",
                vec![("label", resource.get_model_label().to_owned())],
            )
        });
        Ok(action.label(label).with_submit_form(
            self.make_form(resource, "form")?,
            self.get_create_another_action(),
        ))
    }
}

impl<M: ResourceRecord> Default for CreateAction<M> {
    fn default() -> Self {
        Self::new()
    }
}

impl<M: Model, A: Authenticatable> RegisteredAction<Resource<M, A>> for CreateAction<M> {
    fn definition(&self) -> Arc<Action> {
        Arc::clone(&self.action)
    }

    fn register_write(&self, resource: &mut Resource<M, A>) {
        if self.action.name() == "create" {
            assert!(
                (!self.action.retryable && self.action.result_guard.is_none())
                    || self.action.guard::<A, ()>().is_ok(),
                "create receipts require authorize_result_using() for the resource's user type"
            );
            resource.create_write = Some(self.mapping.for_api(self.form.failure));
        }
    }

    fn placement(&self) -> Option<Placement<Resource<M, A>>> {
        let create = self.clone();
        Some(Arc::new(move |resource| create.place(resource)))
    }
}

impl<M: ResourceRecord> fmt::Debug for CreateAction<M> {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("CreateAction")
            .field("action", &self.action)
            .finish_non_exhaustive()
    }
}
