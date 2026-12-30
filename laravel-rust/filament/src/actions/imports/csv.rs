use std::collections::HashSet;
use std::fs::File;
use std::io::{BufRead, BufReader, Write};

use csv::{ReaderBuilder, StringRecord, StringRecordsIntoIter};
use laravel::storage::ByteStream;
use laravel::stream::TryStreamExt;
use laravel::validation::InvalidInput;
use tempfile::NamedTempFile;

use crate::localization;

pub(in crate::actions) fn invalid() -> laravel::Error {
    InvalidInput::new()
        .with(
            "file",
            localization::get("filament-actions::import.validation.file"),
        )
        .into()
}

pub(in crate::actions) async fn spool(mut stream: ByteStream) -> laravel::Result<NamedTempFile> {
    let mut file = NamedTempFile::new()?;
    while let Some(bytes) = stream.try_next().await? {
        file.write_all(&bytes)?;
    }
    Ok(file)
}

pub(in crate::actions) struct Csv {
    pub(in crate::actions) headers: StringRecord,
    rows: StringRecordsIntoIter<File>,
}

impl Csv {
    pub(in crate::actions) fn open(
        file: &NamedTempFile,
        delimiter: Option<char>,
        offset: usize,
    ) -> laravel::Result<Self> {
        let delimiter = match delimiter {
            None => Self::detect(file, offset)?,
            Some(value) if value.is_ascii() && !matches!(value, '"' | '\n' | '\r' | '\0') => {
                value as u8
            }
            _ => return Err(invalid()),
        };
        Self::check_quotes(file, delimiter)?;
        let mut rows = ReaderBuilder::new()
            .delimiter(delimiter)
            .has_headers(false)
            .flexible(true)
            .from_reader(file.reopen()?)
            .into_records();
        for _ in 0..offset {
            rows.next().ok_or_else(invalid)?.map_err(|_| invalid())?;
        }
        let headers = rows.next().ok_or_else(invalid)?.map_err(|_| invalid())?;
        let mut names = HashSet::new();
        if headers
            .iter()
            .any(|name| name.trim().is_empty() || !names.insert(name.trim()))
        {
            return Err(invalid());
        }
        Ok(Self { headers, rows })
    }

    fn detect(file: &NamedTempFile, offset: usize) -> laravel::Result<u8> {
        let mut counts = [(b',', 0), (b';', 0), (b'|', 0), (b'\t', 0)];
        let mut quoted = false;
        let mut index = 0;
        for line in BufReader::new(file.reopen()?).lines() {
            let line = line.map_err(|_| invalid())?;
            if line.is_empty() {
                continue;
            }
            for byte in line.bytes() {
                if byte == b'"' {
                    quoted = !quoted;
                }
                if !quoted
                    && index == offset
                    && let Some((_, count)) =
                        counts.iter_mut().find(|(delimiter, _)| *delimiter == byte)
                {
                    *count += 1;
                }
            }
            if !quoted {
                if index == offset {
                    break;
                }
                index += 1;
            }
        }
        Ok(counts
            .into_iter()
            .rev()
            .max_by_key(|(_, count)| *count)
            .unwrap()
            .0)
    }

    // The CSV reader deliberately tolerates broken quotes. Check the raw delimiters
    // and closing quotes before letting it decode doubled quotes and embedded lines.
    fn check_quotes(file: &NamedTempFile, delimiter: u8) -> laravel::Result<()> {
        enum State {
            Start,
            Plain,
            Quoted,
            End,
        }
        let mut state = State::Start;
        let mut input = BufReader::new(file.reopen()?);
        if input.fill_buf()?.starts_with(b"\xef\xbb\xbf") {
            input.consume(3);
        }
        loop {
            let buffer = input.fill_buf()?;
            if buffer.is_empty() {
                break;
            }
            for &byte in buffer {
                state = match (state, byte) {
                    (_, 0) => return Err(invalid()),
                    (State::Quoted, b'"') => State::End,
                    (State::Quoted, _) | (State::Start | State::End, b'"') => State::Quoted,
                    (_, b'\n' | b'\r') => State::Start,
                    (_, value) if value == delimiter => State::Start,
                    (State::End, _) | (_, b'"') => return Err(invalid()),
                    _ => State::Plain,
                };
            }
            let length = buffer.len();
            input.consume(length);
        }
        if matches!(state, State::Quoted) {
            return Err(invalid());
        }
        Ok(())
    }
}

impl Iterator for Csv {
    type Item = laravel::Result<StringRecord>;
    fn next(&mut self) -> Option<Self::Item> {
        self.rows.next().map(|row| {
            row.ok()
                .filter(|row| row.len() == self.headers.len())
                .ok_or_else(invalid)
        })
    }
}
