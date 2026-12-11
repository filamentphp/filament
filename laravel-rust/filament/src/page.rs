use serde::Serialize;
use serde_json::{Value, json};

use crate::forms::FormState;
use crate::panel::MethodRequest;
use crate::schema::Node;
use crate::tree::{self, Mode};
use crate::{ColorRegistration, Context, Schema};

/// A page of a panel, served at the panel's path followed by its slug, such as `/admin/settings`.
#[derive(Clone, Debug)]
pub struct Page {
    slug: String,
    title: String,
    schema: Schema,
    colors: Vec<ColorRegistration>,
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
            colors: Vec::new(),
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

    /// Registers stylesheet names and formats for this page, replacing previous registrations.
    ///
    /// ```compile_fail
    /// # use filament::Page;
    /// Page::new("colors").colors(["navy"]);
    /// ```
    ///
    /// # Panics
    ///
    /// Panics when two registrations have the same name.
    #[must_use]
    pub fn colors(mut self, colors: impl IntoIterator<Item = ColorRegistration>) -> Self {
        let colors: Vec<_> = colors.into_iter().collect();

        for (index, color) in colors.iter().enumerate() {
            assert!(
                !colors[..index]
                    .iter()
                    .any(|previous| previous.name() == color.name()),
                "duplicate color registration {:?}",
                color.name()
            );
        }

        self.colors = colors;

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
            schema_columns: self.schema.wire_columns(),
            colors: self.colors.clone(),
        })
    }

    /// What's wrong with the setup of the page's components, each after the page's location,
    /// such as `, form "settings", field "owner": ...`, or `: ...` for the page's keys: a
    /// component with methods without a key, and two components with the same absolute key,
    /// which a request or a partial render couldn't tell apart. Components that only a
    /// `schema()` callback returns aren't checked.
    pub(crate) async fn problems(&self) -> laravel::Result<Vec<String>> {
        let tree = tree::resolve(&self.schema.components, &[], &[], Mode::Static).await?;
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
    /// describes. Outside a form, it has no values, and only returns its `result`.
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

        // The form holding the component is the one whose key is the longest `.`-prefix of
        // the component's, or the form itself. One pass over the forms keeps a long key cheap.
        let component = request.component.as_str();
        let holding = tree
            .entries
            .iter()
            .enumerate()
            .filter(|(_, entry)| entry.form().is_some())
            .filter_map(|(index, entry)| Some((index, entry.key.as_deref()?)))
            .filter(|(_, key)| {
                component
                    .strip_prefix(key)
                    .is_some_and(|rest| rest.is_empty() || rest.starts_with('.'))
            })
            .max_by_key(|(_, key)| key.len());

        if let Some((index, key)) = holding
            && let Some(form) = tree.entries[index].form()
        {
            // A form inside a hidden component can't be used, and one inside a disabled
            // component is disabled.
            let (hidden, disabled) = tree.hidden_disabled(index, &context, &empty).await?;

            if hidden {
                return Ok(None);
            }

            let key = key.to_owned();

            return form
                .call(&context.disabled_around(disabled), &key, request)
                .await;
        }

        let Some(index) = tree.index_of(&request.component) else {
            return Ok(None);
        };
        let Some(method) = tree.entries[index].methods().remove(&request.method) else {
            return Ok(None);
        };

        if !tree.usable(index, &context, &empty, method.writes).await? {
            return Ok(None);
        }

        let mut called = tree.at(&context, index);
        if method.writes {
            called = called.writing();
        }
        let result = method
            .call(called.clone(), request.arguments.unwrap_or_default())
            .await?;
        let _ = called.publish_subject();

        Ok(Some(json!({ "result": result })))
    }
}

/// The `page` prop of a panel page.
#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct PageProps {
    title: String,
    methods_url: String,
    schema: Vec<Node>,
    #[serde(skip_serializing_if = "Option::is_none")]
    schema_columns: Option<usize>,
    #[serde(skip_serializing_if = "Vec::is_empty")]
    colors: Vec<ColorRegistration>,
}
