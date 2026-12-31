use std::sync::Arc;

use laravel::db::{self, Builder, Direction, FromRow, Row};
use laravel::model::Model;
use laravel_database::db::BuilderInternals;

use super::{ListQuery, Pagination, PaginationMode};

pub(super) struct Link<M> {
    pub model: M,
    pub key: u64,
}

impl<M: Model> FromRow for Link<M> {
    fn from_row(row: &Row) -> laravel::Result<Self> {
        Ok(Self {
            model: M::from_row(row)?,
            key: row.try_get("filament_link_id")?,
        })
    }

    fn __read_from(&mut self, connection: &Arc<str>) {
        self.model.__read_from(connection);
    }
}

impl<M: Model, A> ListQuery<M, A> {
    // Join only after the normal list has normalized its scoped keys and applied the sort.
    pub(super) fn linked(&self, query: &Builder<M>, direction: Direction) -> Option<Builder> {
        let links = self.links.clone()?;
        let key = db::col("filament_links.link_key");
        Some(
            query
                .untyped()
                .join(
                    db::sub(links, "filament_links"),
                    db::col("filament_links.related_key").eq(M::META.key.expr()),
                )
                .select([db::col(format!("{}.*", M::META.table))])
                .add_select([key.clone().alias("filament_link_id")])
                .order_by(key.order(direction)),
        )
    }

    pub(super) async fn link_page(&mut self, page: u64) -> laravel::Result<(Vec<M>, Pagination)> {
        let query = self
            .linked(&self.query, self.list.direction)
            .expect("relationship links");
        let (links, pagination) = match self.mode {
            PaginationMode::Default => {
                let page = query.paginate::<Link<M>>(self.list.size).page(page).await?;
                let total = page.total();
                (page.into_items(), Pagination::Counted(total))
            }
            PaginationMode::Simple => {
                let page = query
                    .simple_paginate::<Link<M>>(self.list.size)
                    .page(page)
                    .await?;
                let more = page.has_more_pages();
                (page.into_items(), Pagination::Simple(more))
            }
            PaginationMode::Cursor => unreachable!("cursor links use keyset pagination"),
        };
        let (models, keys) = links.into_iter().map(|link| (link.model, link.key)).unzip();
        self.link_keys = keys;
        Ok((models, pagination))
    }
}
