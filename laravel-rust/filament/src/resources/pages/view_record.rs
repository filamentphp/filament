use std::fmt;
use std::future::Future;
use std::sync::Arc;

use laravel::OrAbort;
use laravel::auth::Access;
use laravel::db::IntoExpr;
use laravel::model::Model;
use laravel::routing::RouteModel;
use laravel::url::RouteParam;
use serde::Serialize;
use serde_json::{Map, Value};

use super::{Kind, Page, Resource};
use crate::actions::Action;
use crate::forms::{CallbackFuture, Form};
use crate::infolists::{DisplaySubject, ReadDisplay};
use crate::props::Prop;
use crate::schemas::Inner;
use crate::{Context, Schema, Subject};

type Data = Map<String, Value>;
type Transform = Arc<dyn Fn(Context, Data) -> CallbackFuture<Data> + Send + Sync>;
type Hook = Arc<dyn Fn(Context) -> CallbackFuture<()> + Send + Sync>;

/// A read-only resource page bound to the route's `{record}`.
#[derive(Debug)]
pub struct ViewRecord;

impl ViewRecord {
    /// Sets the path relative to the resource slug.
    #[must_use]
    pub fn route(path: impl Into<String>) -> Page {
        let mut page = Page::new(path);
        page.route_kind = Some(Kind::View(Arc::default()));
        page
    }
}

#[derive(Clone, Default)]
pub(crate) struct ViewPage {
    pub(crate) title: Option<Prop<String>>,
    pub(crate) dynamic_form: Option<Schema>,
    before: Option<Hook>,
    mutate: Option<Transform>,
    after: Option<Hook>,
}

impl fmt::Debug for ViewPage {
    fn fmt(&self, formatter: &mut fmt::Formatter<'_>) -> fmt::Result {
        formatter.debug_struct("ViewPage").finish_non_exhaustive()
    }
}

pub(crate) struct ViewFill {
    pub(crate) before: Option<Hook>,
    pub(crate) subject: Option<Subject>,
    pub(crate) after: Option<Hook>,
}

impl Page {
    fn view_page(&mut self) -> &mut ViewPage {
        let Some(Kind::View(view)) = &mut self.route_kind else {
            panic!("view form hooks require a view page");
        };
        Arc::make_mut(view)
    }

    /// Runs before filling the disabled form, not when displaying entries.
    ///
    /// # Panics
    /// Panics on another kind of page.
    #[must_use]
    pub fn before_fill<F, Fut>(mut self, hook: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.view_page().before = Some(Arc::new(move |context| Box::pin(hook(context))));
        self
    }

    /// Changes readable values before filling the disabled form.
    ///
    /// # Panics
    /// Panics on another kind of page.
    #[must_use]
    pub fn mutate_form_data_before_fill<F, Fut>(mut self, mutate: F) -> Self
    where
        F: Fn(Context, Data) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Data>> + Send + 'static,
    {
        self.view_page().mutate = Some(Arc::new(move |context, data| {
            Box::pin(mutate(context, data))
        }));
        self
    }

    /// Runs with the filled state of the disabled form, not when displaying entries.
    ///
    /// # Panics
    /// Panics on another kind of page.
    #[must_use]
    pub fn after_fill<F, Fut>(mut self, hook: F) -> Self
    where
        F: Fn(Context) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.view_page().after = Some(Arc::new(move |context| Box::pin(hook(context))));
        self
    }
}

impl<M: Model + Serialize + RouteModel<Key: IntoExpr> + RouteParam, A: Send + Sync + 'static>
    Resource<M, A>
{
    pub(super) fn configure_view_page(&self, page: &mut Page) {
        let caller = self.table_access.expect("resource page caller");
        page.bind_record = Some(|context| {
            Box::pin(async move {
                let resource = context.resource::<M, A>(context.resource_slug().or_abort(404)?)?;
                let caller = resource.table_access.expect("resource page caller");
                let access = caller(&context).await?;
                let Some(model) = resource
                    .resolve_page_record(&context, &access, false)
                    .await?
                else {
                    return Ok((context.clone(), Access::deny_as_not_found()));
                };
                let display = resource.view_subject(Arc::new(model), caller);
                let mut bound = Subject::instance(DisplaySubject(Box::new(display)))
                    .context(&context, "page/record")
                    .await?;
                bound.page_record = bound.subject_instance();
                Ok((bound, Access::allow()))
            })
        });
        if self.record_title_attribute.is_some() {
            page.view_page().title = Some(Prop::from(move |context: Context| async move {
                let access = caller(&context).await?;
                let record = context.subject::<M>()?.or_abort(404)?;
                context
                    .resource::<M, A>(context.resource_slug().or_abort(404)?)?
                    .get_record_title(&access, &record)
                    .await
            }));
        }

        let mut schema = if page.has_content {
            page.schema.clone()
        } else {
            self.get_infolist()
        };
        let fallback = !page.has_content && schema.components.is_empty();
        if fallback {
            schema = self.get_form();
        }
        schema.subject = None;
        let fields = has_fields(&schema).expect("invalid resource view schema");
        if !fallback && fields == Some(false) {
            page.schema = schema;
        } else {
            let view = page.view_page();
            let subject = view.mutate.clone().map(|mutate| {
                Subject::of::<DisplaySubject>().resolve_using(move |context| {
                    let mutate = Arc::clone(&mutate);
                    async move {
                        let resource =
                            context.resource::<M, A>(context.resource_slug().or_abort(404)?)?;
                        let record = context.subject::<M>()?.or_abort(404)?;
                        let mut source = resource.view_subject(record, caller);
                        let Value::Object(data) = source.read(&context, None).await? else {
                            return Err(laravel::Error::msg("expected record attributes"));
                        };
                        let mut changed = mutate(context.clone(), data.clone()).await?;
                        source
                            .retain_view_values(&context, &mut changed, &data)
                            .await?;
                        source.values = Some(changed);
                        Ok(DisplaySubject(Box::new(source)))
                    }
                })
            });
            let mut form = disabled_view_form(schema.clone());
            form.view = Some(Arc::new(ViewFill {
                before: view.before.clone(),
                subject,
                after: view.after.clone(),
            }));
            if fallback || fields == Some(true) {
                page.schema = Schema::new([form]);
            } else {
                view.dynamic_form = Some(Schema::new([form]));
                page.schema = schema;
            }
        }

        self.configure_view_header(page);
    }

    fn configure_view_header(&self, page: &mut Page) {
        if page.header_actions.is_some() || !self.has_page("edit") {
            return;
        }

        let caller = self.table_access.expect("resource page caller");
        let edit = Action::new("edit")
            .label(Prop::translated("filament-actions::edit.single.label"))
            .authorize(move |context: Context| async move {
                let slug = context.resource_slug().or_abort(404)?;
                let page = context.panel.resource_page(slug, "edit").or_abort(404)?;
                let record = context.subject::<M>()?.or_abort(404)?;
                let resource = context.resource::<M, A>(slug)?;
                let access = caller(&context).await?;
                Ok(resource.can_edit(&access, &record).await?
                    && resource
                        .authorized_record_page_key(&context, page, &access, &record)
                        .await?
                        .is_some())
            })
            .url(|context: Context| async move {
                let record = context.subject::<M>()?.or_abort(404)?;
                context
                    .resource::<M, A>(context.resource_slug().or_abort(404)?)?
                    .url()
                    .context(&context)
                    .page("edit")
                    .record(record.as_ref())
                    .build()
            });
        page.header_actions = Some(Box::new(Schema::new([edit])));
    }
}

pub(crate) fn disabled_view_form(mut schema: Schema) -> Form {
    // The form owns the authorized display subject. Nested schemas keep their own scopes.
    schema.subject = None;
    Form::new("form")
        .disabled(true)
        .without_success_notification()
        .schema(schema)
        .submit_action(false)
}

// A callback may be the only source of fields. Leave known form schemas alone so their
// callbacks run with the normal form state and relationship scopes.
pub(crate) fn has_fields(schema: &Schema) -> Result<Option<bool>, &'static str> {
    let mut dynamic = false;
    let mut fields = false;
    let mut components = schema.components.iter().collect::<Vec<_>>();
    while let Some(component) = components.pop() {
        match &*component.0 {
            Inner::Form(_) => return Err("a view schema cannot contain a form"),
            Inner::Field(_) => fields = true,
            Inner::Node(node) => {
                components.extend(&node.slots);
                if node.display_items.is_some() {
                    continue;
                }
                match node.schema.value() {
                    Some(schema) => components.extend(schema.components.iter()),
                    None => dynamic = true,
                }
            }
        }
    }
    Ok((fields || !dynamic).then_some(fields))
}
