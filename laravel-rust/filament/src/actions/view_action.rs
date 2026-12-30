use std::fmt;
use std::future::Future;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::Authenticatable;
use laravel::model::Model;
use laravel::str::Str;
use serde::Serialize;
use serde_json::{Map, Value};

use super::action::{Fill, HandlerKind, ResourceAbility};
use super::resource_action::{ActionAccess, ActionRecord, Prebuilt, Standalone};
use super::{Action, FormFill, Placement, RegisteredAction};
use crate::forms::CallbackFuture;
use crate::infolists::{DisplaySubject, ReadDisplay};
use crate::props::Prop;
use crate::resources::Resource;
use crate::resources::pages::{disabled_view_form, has_fields};
use crate::schemas::{ComponentSchema, ModalConfiguration};
use crate::tables::Caller;
use crate::tree;
use crate::{Color, Context, Heroicon, Schema, Subject};

type Data = Map<String, Value>;
type Transform = Arc<dyn Fn(Context, Data) -> CallbackFuture<Data> + Send + Sync>;

#[derive(Clone)]
pub(super) struct ViewForm {
    display: Arc<dyn Fn(Option<Fill>, Option<Transform>) -> Subject + Send + Sync>,
    mutate: Option<Transform>,
    schema: Schema,
    form: bool,
    record: Subject,
    pub(super) edit: Option<Box<Action>>,
}

impl ViewForm {
    pub(super) fn body(
        self,
        schema: Option<Prop<Schema>>,
        fill: Option<Fill>,
    ) -> Result<Prop<Schema>, &'static str> {
        let form = schema.is_none() && self.form;
        let schema = schema.unwrap_or_else(|| Prop::fixed(self.schema));
        let display = (self.display)(fill, self.mutate);
        let wrap = move |schema: Schema, fields: bool| {
            if !fields {
                return schema.subject(display.clone());
            }
            Schema::new([disabled_view_form(schema).subject(display.clone())])
                .subject(self.record.clone())
        };
        if let Some(fixed) = schema.value() {
            let fields =
                has_fields(fixed).map_err(|_| "a view action schema cannot contain a form")?;
            if form || fields.is_some() {
                return Ok(Prop::fixed(wrap(
                    fixed.clone(),
                    form || fields == Some(true),
                )));
            }
        }
        // Resolve dynamic layouts in their actual scopes without running the data hooks twice.
        let probe = (self.display)(None, None);
        Ok(Prop::from(move |context: Context| {
            let (wrap, schema, probe) = (wrap.clone(), schema.clone(), probe.clone());
            async move {
                let schema = schema.resolve(&context).await?;
                let fields =
                    if let Some(fields) = has_fields(&schema).map_err(laravel::Error::msg)? {
                        fields
                    } else {
                        let tree =
                            tree::root(&schema.clone().subject(probe), &context.mounted("modal"))
                                .await?;
                        if tree.entries.iter().any(|entry| entry.form().is_some()) {
                            return Err(laravel::Error::msg(
                                "a view action schema cannot contain a form",
                            ));
                        }
                        tree.fields().next().is_some()
                    };
                Ok(wrap(schema, fields))
            }
        }))
    }
}

impl fmt::Debug for ViewForm {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ViewForm")
            .field("schema", &self.schema)
            .finish_non_exhaustive()
    }
}

/// Displays a fresh record in a read-only modal.
#[derive(Clone)]
pub struct ViewAction {
    pub(super) action: Arc<Action>,
    pub(super) standalone: Option<Standalone>,
    mutate: Option<Transform>,
}

impl ViewAction {
    /// Creates the `view` action.
    #[must_use]
    pub fn new() -> Self {
        let action = Action::new("view")
            .label(Prop::translated("filament-actions::view.single.label"))
            .color(Color::Gray)
            .open_from_url(true)
            .icon(|context: Context| async move {
                Ok(if context.in_menu {
                    Heroicon::Eye.as_str().to_owned()
                } else {
                    String::new()
                })
            })
            .with_handler_kind(HandlerKind::BuiltIn(
                "filament::actions::ViewAction",
                ResourceAbility::View,
            ));
        Self {
            action: Arc::new(action),
            standalone: None,
            mutate: None,
        }
    }

    /// Displays this saved record instead of inheriting one from the host.
    #[must_use]
    pub fn record<M: Model + Serialize, Kind>(
        mut self,
        record: impl Into<ActionRecord<M, Kind>>,
    ) -> Self {
        self.action = Arc::new((*self.action).clone().with_record(record));
        self.standalone = Some(Standalone::form::<M>());
        self
    }

    /// Restricts this view in addition to the resource policy.
    #[must_use]
    pub fn authorize(mut self, authorized: impl Into<Prop<bool>>) -> Self {
        self.action = Arc::new((*self.action).clone().authorize(authorized));
        self
    }

    /// Navigates to this URL instead of opening a dialog.
    #[must_use]
    pub fn url(mut self, url: impl Into<Prop<String>>) -> Self {
        Arc::make_mut(&mut self.action).destination = Some(url.into());
        self
    }

    /// Changes the registered action name.
    #[must_use]
    pub fn key(mut self, key: impl Into<String>) -> Self {
        self.action = Arc::new((*self.action).clone().key(key));
        self
    }

    /// Replaces the trigger label.
    #[must_use]
    pub fn label(mut self, label: impl Into<Prop<String>>) -> Self {
        self.action = Arc::new((*self.action).clone().label(label));
        self
    }

    /// Configures the dialog or slide-over.
    #[must_use]
    pub fn modal(mut self, modal: impl ModalConfiguration) -> Self {
        self.action = Arc::new((*self.action).clone().modal(modal));
        self
    }

    /// Overrides the resource's infolist or form with a fixed schema or an opening callback.
    #[must_use]
    pub fn schema<Kind>(mut self, schema: impl Into<ComponentSchema<Kind>>) -> Self {
        Arc::make_mut(&mut self.action).schema = Some(schema.into().0);
        self
    }

    /// Restores the resource's infolist or form.
    #[must_use]
    pub fn without_schema(mut self) -> Self {
        Arc::make_mut(&mut self.action).schema = None;
        self
    }

    /// Supplies display values instead of mutating the record data.
    #[must_use]
    pub fn fill_form<Kind>(mut self, fill: impl Into<FormFill<Kind>>) -> Self {
        self.action = Arc::new((*self.action).clone().fill_form(fill));
        self
    }

    /// Restores the record data and any configured mutation.
    #[must_use]
    pub fn without_fill_form(mut self) -> Self {
        self.action = Arc::new((*self.action).clone().without_fill_form());
        self
    }

    /// Changes readable values before displaying them, without changing the record.
    #[must_use]
    pub fn mutate_record_data_using<F, Fut>(mut self, mutate: F) -> Self
    where
        F: Fn(Context, Data) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Data>> + Send + 'static,
    {
        Arc::make_mut(&mut self.action);
        self.mutate = Some(Arc::new(move |context, data| {
            Box::pin(mutate(context, data))
        }));
        self
    }

    /// Displays the original readable values again.
    #[must_use]
    pub fn without_mutate_record_data_using(mut self) -> Self {
        Arc::make_mut(&mut self.action);
        self.mutate = None;
        self
    }

    /// Binds the action to a saved subject or the resource page's `{record}`.
    ///
    /// # Errors
    /// Returns an error if this definition isn't registered on the resource.
    pub fn for_subject<M: Model + Serialize, A: Authenticatable>(
        &self,
        resource: &Resource<M, A>,
    ) -> laravel::Result<Action> {
        self.place(Some(resource))
    }

    pub(super) fn place<M: Model + Serialize, A: ActionAccess>(
        &self,
        resource: Option<&Resource<M, A>>,
    ) -> laravel::Result<Action> {
        let (mut action, mut defaults) = Prebuilt::bind_form(
            &self.action,
            resource,
            None,
            |owner, user, record| {
                Box::pin(async move {
                    owner
                        .view_authorization_response(user, record.or_abort(404)?)
                        .await
                })
            },
            "filament-actions::view.single.notifications.failed.title",
        )?;
        let resolve = Prebuilt::form_resolver(&self.action, resource);
        let heading = resolve.clone();
        defaults.heading = Some(Prop::from(move |context: Context| {
            let owner = heading(&context);
            async move {
                let user = A::caller(&context).await?.or_abort(404)?;
                let record = context.subject::<M>()?.or_abort(404)?;
                let label = match owner? {
                    Some(owner) => owner.get_record_title(&user, &record).await?,
                    None => M::META.name.headline(),
                };
                Ok(crate::localization::replace(
                    "filament-actions::view.single.modal.heading",
                    &[("label", label)],
                ))
            }
        }));

        let display = Arc::new(move |fill: Option<Fill>, mutate: Option<Transform>| {
            let resolve = resolve.clone();
            Subject::of::<DisplaySubject>().resolve_using(move |context| {
                let resolve = resolve.clone();
                let mutate = mutate.clone();
                let fill = fill.clone();
                async move {
                    let owner = context.mount_owner();
                    let record = owner.subject::<M>()?.or_abort(404)?;
                    let mut source =
                        Resource::view_subject(resolve(&owner)?.as_deref(), record, |context| {
                            Box::pin(async move {
                                Ok(Caller::Owned(A::caller(context).await?.or_abort(401)?))
                            })
                        });
                    if fill.is_some() || mutate.is_some() {
                        let Value::Object(data) = source.read(&owner, None).await? else {
                            return Err(laravel::Error::msg("expected record attributes"));
                        };
                        source.replaces_data = fill.is_some();
                        let mut changed = match (fill, mutate) {
                            (Some(fill), _) => fill.view_data(&context).await?,
                            (None, Some(mutate)) => mutate(owner.clone(), data.clone()).await?,
                            (None, None) => unreachable!(),
                        };
                        source
                            .retain_view_values(&owner, &mut changed, &data)
                            .await?;
                        source.values = Some(changed);
                    }
                    Ok(DisplaySubject(Box::new(source)))
                }
            })
        });
        let mut schema = resource.map_or_else(Schema::default, Resource::get_infolist);
        let form = schema.components.is_empty();
        if form {
            schema = resource.map_or_else(Schema::default, Resource::get_form);
        }
        // The footer receives the original model, never the transformed display data.
        let record = Subject::of::<M>().resolve_using(|context| async move {
            Ok((*context.mount_owner().subject::<M>()?.or_abort(404)?).clone())
        });
        let edit = if let Some(resource) = resource
            && resource
                .actions
                .definition("edit")
                .is_some_and(|action| action.is_edit())
        {
            Some(Box::new(resource.action("edit")?))
        } else {
            None
        };
        defaults.view = Some(ViewForm {
            display,
            mutate: self.mutate.clone(),
            schema,
            form,
            record,
            edit,
        });
        action.prebuilt = Some(Box::new(defaults));
        Ok(action)
    }
}

impl Default for ViewAction {
    fn default() -> Self {
        Self::new()
    }
}

impl<M: Model + Serialize, A: Authenticatable> RegisteredAction<Resource<M, A>> for ViewAction {
    fn definition(&self) -> Arc<Action> {
        Arc::clone(&self.action)
    }

    fn placement(&self) -> Option<Placement<Resource<M, A>>> {
        let view = self.clone();
        Some(Arc::new(move |resource| view.for_subject(resource)))
    }
}

impl fmt::Debug for ViewAction {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter
            .debug_struct("ViewAction")
            .field("action", &self.action)
            .finish_non_exhaustive()
    }
}
