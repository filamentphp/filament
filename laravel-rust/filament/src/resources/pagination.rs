use std::fmt::Write;

use laravel::crypt;
use serde::Serialize;
use serde::de::DeserializeOwned;
use serde_json::{Value, json};
use sha2::{Digest, Sha256};

#[cfg(feature = "database")]
use super::Record;
use super::invalid_selection;
use crate::Context;
use crate::tables::PaginationMode;

/// The records and navigation available for the list's resolved pagination mode.
#[cfg(feature = "database")]
#[derive(Debug)]
pub struct RecordPage<K> {
    pub(crate) records: Vec<Record<K>>,
    pub(super) page: u64,
    pub(super) size: u64,
    pub(crate) pagination: Pagination,
}

#[cfg(feature = "database")]
impl<K> RecordPage<K> {
    pub(crate) fn empty(page: u64, size: u64, pagination: Pagination) -> Self {
        Self {
            records: Vec::new(),
            page,
            size,
            pagination,
        }
    }

    /// The selected records, in display order.
    #[must_use]
    pub fn items(&self) -> &[Record<K>] {
        &self.records
    }

    /// Takes ownership of the selected records.
    #[must_use]
    pub fn into_items(self) -> Vec<Record<K>> {
        self.records
    }

    /// The requested page size.
    #[must_use]
    pub fn per_page(&self) -> u64 {
        self.size
    }

    /// The one-based page number, absent for cursor pagination.
    #[must_use]
    pub fn current_page(&self) -> Option<u64> {
        (!matches!(self.pagination, Pagination::Cursor { .. })).then_some(self.page)
    }

    /// The number of matching records, only for counted pagination.
    #[must_use]
    pub fn total(&self) -> Option<u64> {
        self.pagination.total()
    }

    /// Whether another page follows in display order.
    #[must_use]
    pub fn has_more_pages(&self) -> bool {
        self.pagination.has_more(self.page, self.size)
    }

    /// The position to pass to `cursor()` to read the previous page, if available.
    #[must_use]
    pub fn previous_cursor(&self) -> Option<&str> {
        match &self.pagination {
            Pagination::Cursor { previous, .. } => previous.as_deref(),
            _ => None,
        }
    }

    /// The position to pass to `cursor()` to read the next page, if available.
    #[must_use]
    pub fn next_cursor(&self) -> Option<&str> {
        match &self.pagination {
            Pagination::Cursor { next, .. } => next.as_deref(),
            _ => None,
        }
    }
}

#[derive(Debug)]
pub(crate) enum Pagination {
    Counted(u64),
    Simple(bool),
    Cursor {
        previous: Option<String>,
        next: Option<String>,
    },
}

impl Pagination {
    pub(crate) fn total(&self) -> Option<u64> {
        match self {
            Self::Counted(total) => Some(*total),
            _ => None,
        }
    }

    pub(crate) fn has_more(&self, page: u64, size: u64) -> bool {
        match self {
            Self::Counted(total) => page.saturating_mul(size) < *total,
            Self::Simple(more) => *more,
            Self::Cursor { next, .. } => next.is_some(),
        }
    }

    pub(crate) fn append_to(&self, response: &mut Value, page: u64, size: u64) {
        if !matches!(self, Self::Cursor { .. }) {
            response["page"] = page.into();
        }
        response["perPage"] = size.into();
        match self {
            Self::Counted(total) => response["total"] = (*total).into(),
            Self::Simple(more) => response["hasMore"] = (*more).into(),
            Self::Cursor { previous, next } => {
                response["previousCursor"] = json!(previous);
                response["nextCursor"] = json!(next);
            }
        }
    }

    pub(crate) fn custom(
        &mut self,
        mode: PaginationMode,
        scope: &CursorScope,
    ) -> laravel::Result<()> {
        match (self, mode) {
            (Self::Counted(_), PaginationMode::Default)
            | (Self::Simple(_), PaginationMode::Simple) => Ok(()),
            (Self::Cursor { previous, next }, PaginationMode::Cursor) => {
                *previous = previous
                    .as_ref()
                    .map(|value| scope.encode(value))
                    .transpose()?;
                *next = next.as_ref().map(|value| scope.encode(value)).transpose()?;
                Ok(())
            }
            _ => Err(laravel::Error::msg(
                "return a paginator matching the pagination mode",
            )),
        }
    }
}

/// Protect the provider's position and bind it to the validated selection, not the
/// projected attributes. Every read still applies the current access rules.
pub(crate) struct CursorScope(String);

impl CursorScope {
    pub(crate) async fn resolve<T: DeserializeOwned>(
        context: &Context,
        mode: PaginationMode,
        page: u64,
        cursor: Option<&str>,
        selection: impl FnOnce() -> Value,
    ) -> laravel::Result<(Self, Option<T>)> {
        let invalid = || invalid_selection("cursor");
        if mode != PaginationMode::Cursor {
            if cursor.is_some() {
                return Err(invalid());
            }
            return Ok((Self(String::new()), None));
        }
        if page != 1 {
            return Err(invalid_selection("page"));
        }
        let mut selection = selection();
        selection.sort_all_objects();
        let viewer = context.viewer_key().await?;
        // API and data routes verify the tenant without installing a page's tenant viewer.
        #[cfg(feature = "database")]
        let viewer = (
            viewer,
            super::Verified::current().map(|tenant| tenant.identity),
        );
        let bytes =
            serde_json::to_vec(&("filament.cursor", context.panel_id(), viewer, selection))?;
        let mut digest = String::with_capacity(64);
        for byte in Sha256::digest(bytes) {
            write!(digest, "{byte:02x}").expect("writing to a string");
        }
        let scope = Self(digest);
        let Some(cursor) = cursor else {
            return Ok((scope, None));
        };
        if !cursor
            .bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'-' | b'_' | b'='))
        {
            return Err(invalid());
        }
        let token = cursor.replace('-', "+").replace('_', "/");
        let (binding, position): (String, T) = crypt::decrypt(&token).map_err(|_| invalid())?;
        if binding != scope.0 {
            return Err(invalid());
        }
        Ok((scope, Some(position)))
    }

    pub(super) fn encode(&self, position: impl Serialize) -> laravel::Result<String> {
        Ok(crypt::encrypt((&self.0, position))?
            .replace('+', "-")
            .replace('/', "_"))
    }
}
