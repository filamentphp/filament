//! Spreadsheet formats, columns and resource exporters.

mod export_column;
mod spreadsheet;

use laravel::db::Builder;
use laravel::model::Model;
use serde::{Deserialize, Serialize};

use crate::localization;
use crate::schemas::Component;
pub use export_column::ExportColumn;
pub(super) use spreadsheet::Spreadsheet;

/// The file type chosen before the job starts.
#[derive(Clone, Copy, Debug, Deserialize, Eq, PartialEq, Serialize)]
#[serde(rename_all = "lowercase")]
pub enum ExportFormat {
    /// Delimited text, protected against spreadsheet formulas by default.
    Csv,
    /// An Excel workbook with explicit string cells.
    Xlsx,
}

impl ExportFormat {
    pub(super) fn extension(self) -> &'static str {
        match self {
            Self::Csv => "csv",
            Self::Xlsx => "xlsx",
        }
    }
}

/// Defines the values, file defaults and completion message for an export.
pub trait Exporter<M: Model>: Send + Sync + 'static {
    /// Columns in spreadsheet order.
    fn columns(&self) -> Vec<ExportColumn>;

    /// Additional validated fields made available through `Context::arguments()`.
    fn options_form_components(&self) -> Vec<Component> {
        Vec::new()
    }

    /// Available file types, default first.
    fn formats(&self) -> Vec<ExportFormat> {
        vec![ExportFormat::Csv, ExportFormat::Xlsx]
    }

    /// Separates cells in a CSV file.
    fn csv_delimiter(&self) -> char {
        ','
    }

    /// A private Laravel disk.
    fn file_disk_name(&self) -> String {
        let config = laravel::config();
        match config.filesystems.default.as_str() {
            "public" => "local".to_owned(),
            name => name.to_owned(),
        }
    }

    /// Download name without the extension.
    fn file_name(&self) -> String {
        let table = M::META.table;
        table
            .rsplit_once('.')
            .map_or(table, |(_, name)| name)
            .replace('_', "-")
    }

    /// Title of the requester's database notification.
    fn completed_notification_title(&self) -> String {
        localization::get("filament-actions::export.notifications.completed.title")
    }

    /// Text displayed before the download link.
    fn completed_notification_body(&self, rows: usize) -> String {
        localization::replace(
            "filament-actions::export.notifications.completed.body",
            &[("count", rows.to_string())],
        )
    }

    /// Narrows the table query without broadening its scope.
    fn modify_query(&self, query: Builder<M>) -> Builder<M> {
        query
    }
}
