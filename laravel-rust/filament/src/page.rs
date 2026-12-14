use std::sync::Arc;

use serde::Serialize;
use serde_json::{Value, json};

use crate::context::ActionStop;
use crate::forms::FormState;
use crate::panel::MethodRequest;
use crate::schema::{Dispatch, MethodMode, Node, SchemaLayout};
use crate::tree::{self, Mode, Tree};
use crate::{Context, Schema};

/// A page of a panel, served at the panel's path followed by its slug, such as `/admin/settings`.
#[derive(Clone, Debug)]
pub struct Page {
    slug: String,
    title: String,
    schema: Schema,
}

impl Page {
    /// Creates a page with this slug, which is also its title until [`Page::title`] sets one.
    #[must_use]
    pub fn new(slug: impl Into<String>) -> Self {
        let slug = slug.into();

        Self {
            title: slug.clone(),
            slug,
            schema: Schema::default(),
        }
    }

    /// Sets the title shown at the top of the page and in the panel's navigation.
    #[must_use]
    pub fn title(mut self, title: impl Into<String>) -> Self {
        self.title = title.into();
        self
    }

    /// Sets the components that make up the page's content. Components of different types need
    /// `.into()`.
    #[must_use]
    pub fn schema(mut self, schema: impl Into<Schema>) -> Self {
        self.schema = schema.into();
        self
    }

    pub(crate) fn slug(&self) -> &str {
        &self.slug
    }

    pub(crate) fn title_text(&self) -> &str {
        &self.title
    }

    pub(crate) async fn props(&self, url: &str, context: &Context) -> laravel::Result<PageProps> {
        let empty = FormState::default();
        let tree = tree::resolve(
            &self.schema.components,
            &[],
            &[],
            Mode::Live {
                context,
                state: &empty,
                discover_hidden_schemas: false,
                schemas_hidden: false,
            },
        )
        .await?;

        Ok(PageProps {
            title: self.title.clone(),
            methods_url: url.to_owned(),
            schema: tree.render_all(&tree.roots, context, &empty).await?,
            schema_layout: self.schema.layout.clone(),
        })
    }

    /// What's wrong with the setup of the page's components, each after the page's location,
    /// such as `, form "settings", field "owner": ...`, or `: ...` for the page's keys: a
    /// component with methods without a key, and two components with the same absolute key,
    /// which a request or a partial render couldn't tell apart. Components that only a
    /// `schema()` callback returns aren't checked.
    pub(crate) async fn problems(&self) -> laravel::Result<Vec<String>> {
        let tree = tree::resolve(&self.schema.components, &[], &[], Mode::Static).await?;
        Self::tree_problems(&tree).await
    }

    pub(crate) async fn tree_problems(tree: &Tree) -> laravel::Result<Vec<String>> {
        let mut problems = Vec::new();

        for entry in &tree.entries {
            if let Some(form) = entry.form() {
                let key = entry.key.as_deref().unwrap_or_default();

                // Its methods, which send the user's changes and submit it, need a key.
                if key.is_empty() {
                    problems.push(": a form needs a key".to_owned());
                }

                for problem in form.problems(key).await? {
                    problems.push(format!(", form \"{key}\", {problem}"));
                }
            }
        }

        for entry in &tree.entries {
            if entry.key.is_none() && !entry.methods().is_empty() {
                problems.push(format!(
                    ": a \"{}\" component has methods, so it needs key(), which addresses them",
                    entry.kind()
                ));
            }
        }

        for key in tree.duplicate_keys() {
            problems.push(format!(
                ": more than one component has the key \"{key}\", so give one of them another key()"
            ));
        }

        Ok(problems)
    }

    /// Runs a component's method for `request` and returns the response, or `None` when the
    /// page has no such component or method, or the component is hidden. A component in a
    /// form runs with the values the browser sent for it, as [`Form::call`](crate::forms::Form)
    /// describes. Outside a form, it has no values.
    pub(crate) async fn call(
        &self,
        context: Context,
        request: MethodRequest,
    ) -> laravel::Result<Option<Value>> {
        let empty = FormState::default();
        let tree = tree::resolve(
            &self.schema.components,
            &[],
            &[],
            Mode::Live {
                context: &context,
                state: &empty,
                discover_hidden_schemas: false,
                schemas_hidden: false,
            },
        )
        .await?;

        // Rendering an enclosing draft can fail after a mounted form has already saved.
        // Discard every draft delta and stop retries at the submitted form's depth.
        let saved = Arc::clone(&context.saved);
        match Self::dispatch(&tree, context, request, Dispatch::Page).await {
            Err(error) if let Some((key, depth)) = saved.get() => {
                if error.status().is_client_error() {
                    tracing::warn!(form = key, status = %error.status(), "The saved form could not reload.");
                }
                laravel::report(error);
                let mut response = json!({ "result": null, "savedWithoutReload": true });
                for _ in 0..*depth {
                    response = json!({ "result": response });
                }
                Ok(Some(response))
            }
            result => result,
        }
    }

    pub(crate) async fn dispatch(
        tree: &Tree,
        context: Context,
        request: MethodRequest,
        dispatch: Dispatch<'_>,
    ) -> laravel::Result<Option<Value>> {
        match Self::execute(tree, context, request, dispatch).await {
            Err(ref error) if let Some(stop) = error.downcast_ref::<ActionStop>() => {
                Ok(Some(json!({"result":null, "outcome":stop.0})))
            }
            result => result,
        }
    }

    async fn execute(
        tree: &Tree,
        context: Context,
        request: MethodRequest,
        dispatch: Dispatch<'_>,
    ) -> laravel::Result<Option<Value>> {
        let empty = context.state();
        // A dotted key can name a standalone component. Only look inside the form with
        // the longest matching prefix when there's no exact entry in this tree.
        let component = request.component.as_str();
        let Some(index) = tree.index_of(component).or_else(|| {
            tree.entries
                .iter()
                .enumerate()
                .filter(|(_, entry)| entry.form().is_some())
                .filter_map(|(index, entry)| Some((index, entry.key.as_deref()?)))
                .filter(|(_, key)| {
                    component
                        .strip_prefix(key)
                        .is_some_and(|rest| rest.starts_with('.'))
                })
                .max_by_key(|(_, key)| key.len())
                .map(|(index, _)| index)
        }) else {
            return Ok(None);
        };

        if let Some(form) = tree.entries[index].form()
            && let Some(key) = tree.entries[index].key.as_deref()
        {
            // A form inside a hidden component can't be used, and one inside a disabled
            // component is disabled.
            let (hidden, disabled) = tree.hidden_disabled(index, &context, empty).await?;

            if hidden {
                return Ok(None);
            }

            dispatch.target((component == key && request.method == "submit").then_some(key))?;

            return form
                .call(&context.disabled_around(disabled), key, request, dispatch)
                .await;
        }

        dispatch.target(None)?;
        let Some(method) = tree.entries[index].method(&request.method) else {
            return Ok(None);
        };

        if !tree
            .usable(index, &context, empty, method.mode != MethodMode::Read)
            .await?
        {
            return Ok(None);
        }

        dispatch.check(method.mode)?;
        let mut called = tree.at(&context, index);
        if method.mode.writes() {
            called = called.writing();
        }
        let response = method
            .call(called.clone(), request.arguments.unwrap_or_default())
            .await?;
        if method.mode != MethodMode::Apply || response.result.get("submitted").is_some() {
            let _ = called.publish_subject();
        }

        Ok(Some(response.into()))
    }
}

/// The `page` prop of a panel page.
#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct PageProps {
    title: String,
    methods_url: String,
    schema: Vec<Node>,
    #[serde(skip_serializing_if = "SchemaLayout::is_default")]
    schema_layout: SchemaLayout,
}
