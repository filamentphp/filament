use serde::Serialize;

use crate::Context;
use crate::forms::Form;
use crate::schema::{Component, Node, Scope, render_all};

/// A page of a panel, served at the panel's path followed by its slug, such as `/admin/settings`.
#[derive(Clone, Debug)]
pub struct Page {
    slug: String,
    title: String,
    schema: Vec<Component>,
}

/// The `page` prop of a panel page.
#[derive(Serialize)]
pub(crate) struct PageProps {
    title: String,
    schema: Vec<Node>,
}

impl Page {
    /// Creates a page with this slug, which is also its title until [`Page::title`] sets one.
    #[must_use]
    pub fn make(slug: impl Into<String>) -> Self {
        let slug = slug.into();

        Self {
            title: slug.clone(),
            slug,
            schema: Vec::new(),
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
    pub fn schema(mut self, schema: impl IntoIterator<Item = impl Into<Component>>) -> Self {
        self.schema = schema.into_iter().map(Into::into).collect();
        self
    }

    pub(crate) fn slug(&self) -> &str {
        &self.slug
    }

    pub(crate) fn title_text(&self) -> &str {
        &self.title
    }

    pub(crate) fn forms(&self) -> Vec<&Form> {
        self.schema.iter().flat_map(Component::forms).collect()
    }

    pub(crate) async fn props(&self, url: &str, context: &Context) -> laravel::Result<PageProps> {
        let scope = Scope {
            context,
            url,
            state: None,
        };

        Ok(PageProps {
            title: self.title.clone(),
            schema: render_all(&self.schema, &scope).await?,
        })
    }
}
