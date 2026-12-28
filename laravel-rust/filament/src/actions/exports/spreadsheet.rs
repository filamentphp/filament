use std::fs::File;
use std::io::Write;

use bigdecimal::BigDecimal;
use csv::{Writer, WriterBuilder};
use rust_xlsxwriter::Workbook;
use tempfile::NamedTempFile;

use super::ExportFormat;

pub(in crate::actions) enum Spreadsheet {
    Csv(Box<Writer<File>>),
    Xlsx(Box<Workbook>),
}

impl Spreadsheet {
    pub(in crate::actions) fn new(
        format: ExportFormat,
        delimiter: char,
        file: &NamedTempFile,
    ) -> laravel::Result<Self> {
        match format {
            ExportFormat::Csv => {
                if !delimiter.is_ascii() || matches!(delimiter, '"' | '\r' | '\n' | '\0') {
                    return Err(laravel::Error::msg("invalid CSV delimiter"));
                }
                let mut output = file.reopen()?;
                output.write_all(b"\xef\xbb\xbf")?;
                Ok(Self::Csv(Box::new(
                    WriterBuilder::new()
                        .delimiter(delimiter as u8)
                        .from_writer(output),
                )))
            }
            ExportFormat::Xlsx => {
                let mut workbook = Workbook::new();
                workbook.add_worksheet_with_constant_memory()?;
                Ok(Self::Xlsx(Box::new(workbook)))
            }
        }
    }

    pub(in crate::actions) fn write(
        &mut self,
        index: usize,
        row: Vec<String>,
    ) -> laravel::Result<()> {
        match self {
            Self::Csv(writer) => writer.write_record(row.into_iter().map(protect))?,
            Self::Xlsx(workbook) => {
                let sheet = workbook.worksheet_from_index(0)?;
                for (column, value) in row.into_iter().enumerate() {
                    sheet.write_string(index.try_into()?, column.try_into()?, value)?;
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

fn protect(mut value: String) -> String {
    if value.starts_with(['+', '-'])
        && !value.contains('_')
        && value.trim_end().parse::<BigDecimal>().is_ok()
    {
        return value;
    }
    if value
        .trim_start_matches(' ')
        .starts_with(|character: char| {
            character < ' ' || "=+-@＝＋－＠\u{FEFF}".contains(character)
        })
    {
        value.insert(0, '\'');
    }
    value
}
