use std::fs::File;
use std::io::Write;

use bigdecimal::BigDecimal;
use csv::{Writer, WriterBuilder};
use rust_xlsxwriter::{Format, Workbook};
use tempfile::NamedTempFile;

use super::{ExportColumn, ExportFormat};
use crate::Context;

pub(in crate::actions) enum Spreadsheet {
    Csv(Box<Writer<File>>),
    Xlsx(Box<Workbook>),
}

impl Spreadsheet {
    pub(in crate::actions) fn csv(
        delimiter: char,
        file: &NamedTempFile,
        offset: usize,
    ) -> laravel::Result<Self> {
        if !delimiter.is_ascii() || matches!(delimiter, '"' | '\r' | '\n' | '\0') {
            return Err(laravel::Error::msg("invalid CSV delimiter"));
        }
        let mut output = file.reopen()?;
        output.write_all(b"\xef\xbb\xbf")?;
        for _ in 0..offset {
            output.write_all(b"-\n")?;
        }
        Ok(Self::Csv(Box::new(
            WriterBuilder::new()
                .delimiter(delimiter as u8)
                .from_writer(output),
        )))
    }

    pub(in crate::actions) fn new(
        format: ExportFormat,
        delimiter: char,
        file: &NamedTempFile,
    ) -> laravel::Result<Self> {
        match format {
            ExportFormat::Csv => Self::csv(delimiter, file, 0),
            ExportFormat::Xlsx => {
                let mut workbook = Workbook::new();
                workbook.add_worksheet_with_constant_memory()?;
                Ok(Self::Xlsx(Box::new(workbook)))
            }
        }
    }

    pub(in crate::actions) fn write_protected_csv(
        &mut self,
        mut row: Vec<String>,
    ) -> laravel::Result<()> {
        let Self::Csv(writer) = self else {
            return Err(laravel::Error::msg("expected a CSV writer"));
        };
        for value in &mut row {
            protect(value);
        }
        writer.write_record(row)?;
        Ok(())
    }

    pub(in crate::actions) async fn write(
        &mut self,
        context: &Context,
        index: usize,
        mut row: Vec<(&ExportColumn, Option<String>)>,
    ) -> laravel::Result<()> {
        match self {
            Self::Csv(writer) => {
                for (column, value) in &mut row {
                    if let Some(value) = value
                        && (index == 0 || column.prevent_formula_injection.resolve(context).await?)
                    {
                        protect(value);
                    }
                }
                writer.write_record(row.into_iter().map(|(_, value)| value.unwrap_or_default()))?;
            }
            Self::Xlsx(workbook) => {
                let sheet = workbook.worksheet_from_index(0)?;
                let index = index.try_into()?;
                // Empty strings are ignored, so explicitly preserve a fully blank record.
                if row
                    .iter()
                    .all(|(_, value)| value.as_ref().is_none_or(String::is_empty))
                {
                    sheet.write_blank(index, 0, &Format::new())?;
                }
                for (column, (_, value)) in row.into_iter().enumerate() {
                    if let Some(value) = value {
                        sheet.write_string(index, column.try_into()?, value)?;
                    }
                }
            }
        }
        Ok(())
    }

    pub(in crate::actions) fn finish(mut self, file: &NamedTempFile) -> laravel::Result<()> {
        match &mut self {
            Self::Csv(writer) => writer.flush()?,
            Self::Xlsx(workbook) => workbook.save_to_writer(file.reopen()?)?,
        }
        Ok(())
    }
}

fn protect(value: &mut String) {
    if value.starts_with(['+', '-'])
        && !value.contains('_')
        && value.trim_end().parse::<BigDecimal>().is_ok()
    {
        return;
    }
    if value
        .trim_start_matches(' ')
        .starts_with(|character: char| {
            character < ' ' || "=+-@＝＋－＠\u{FEFF}".contains(character)
        })
    {
        value.insert(0, '\'');
    }
}
