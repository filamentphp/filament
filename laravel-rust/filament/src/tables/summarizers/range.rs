use serde_json::Value;

use super::Formatting;
use crate::resources::Rule;
use crate::support::date;
use crate::support::format as text;

const DATE: &str = "%b %-d, %Y";
const DATE_TIME: &str = "%b %-d, %Y %H:%M:%S";

#[derive(Clone, Copy, Debug, Default, Eq, PartialEq)]
pub(crate) enum RangeFormat {
    #[default]
    Endpoints,
    DateTime,
    Text,
}

/// The settings only a range has.
pub(crate) struct RangeSettings<A> {
    pub(crate) exclude_null: Option<Rule<A, bool>>,
    pub(crate) format: RangeFormat,
    pub(crate) timezone: Option<Rule<A, String>>,
}

impl<A> Default for RangeSettings<A> {
    fn default() -> Self {
        Self {
            exclude_null: None,
            format: RangeFormat::Endpoints,
            timezone: None,
        }
    }
}

impl<A> RangeSettings<A> {
    #[cfg(feature = "database")]
    pub(crate) fn excludes_null(&self, access: &A) -> bool {
        self.exclude_null
            .as_ref()
            .is_none_or(|rule| (rule.0)(access))
    }

    /// One or two formatted ends of the range. A range over a single value shows it once.
    pub(crate) fn format(
        &self,
        access: &A,
        formatting: &Formatting<A>,
        endpoints: &[Value; 2],
    ) -> laravel::Result<Vec<String>> {
        // Minimal differences add the prefix and suffix to each end.
        let affix = |ends: Vec<String>| -> Vec<String> {
            let fixed = |rule: &Option<Rule<A, String>>| {
                rule.as_ref()
                    .map(|rule| (rule.0)(access))
                    .unwrap_or_default()
            };
            let (prefix, suffix) = (fixed(&formatting.prefix), fixed(&formatting.suffix));
            ends.into_iter()
                .map(|end| format!("{prefix}{end}{suffix}"))
                .collect()
        };
        match self.format {
            RangeFormat::DateTime => Ok(affix(self.dates(access, endpoints)?)),
            RangeFormat::Text => Ok(affix(textual(endpoints)?)),
            RangeFormat::Endpoints => {
                let mut formatted = Vec::new();
                for endpoint in endpoints.iter().filter(|value| filled(value)) {
                    formatted.extend(formatting.plain(access, endpoint)?);
                }
                if formatted.len() == 2 && formatted[0] == formatted[1] {
                    formatted.pop();
                }
                Ok(formatted)
            }
        }
    }

    fn dates(&self, access: &A, endpoints: &[Value; 2]) -> laravel::Result<Vec<String>> {
        let filled: Vec<_> = endpoints.iter().filter(|value| filled(value)).collect();
        let locale = laravel::lang::locale();
        let mut dates = Vec::with_capacity(2);
        for value in &filled {
            let Value::String(text) = value else {
                return filled.into_iter().map(text::text).collect();
            };
            // A calendar date has no timezone, so it never moves to another day.
            let (moment, timezone) = if is_date(text) {
                (
                    date::moment(&format!("{text}T00:00:00").into()),
                    "UTC".to_owned(),
                )
            } else {
                let timezone = self
                    .timezone
                    .as_ref()
                    .map_or_else(|| "UTC".to_owned(), |rule| (rule.0)(access));
                (date::moment(value), timezone)
            };
            let Some(moment) = moment else {
                return filled.into_iter().map(text::text).collect();
            };
            let day = date::date(moment, &timezone, Some("%Y-%m-%d"), "en")?;
            let short = date::date(moment, &timezone, Some(DATE), &locale)?;
            let long = date::date(moment, &timezone, Some(DATE_TIME), &locale)?;
            dates.push((day, short, long));
        }
        Ok(match dates.as_slice() {
            [(from_day, from, _), (to_day, to, _)] if from_day != to_day => {
                vec![from.clone(), to.clone()]
            }
            [(_, _, from), (_, _, to)] if from == to => vec![from.clone()],
            dates => dates.iter().map(|(_, _, long)| long.clone()).collect(),
        })
    }
}

fn textual(endpoints: &[Value; 2]) -> laravel::Result<Vec<String>> {
    let from = text::text(&endpoints[0])?.trim().to_owned();
    let to = text::text(&endpoints[1])?.trim().to_owned();
    if from == to || from.is_empty() || to.is_empty() {
        let mut ends = vec![from.clone()];
        if from != to {
            ends.push(to);
        }
        ends.retain(|end| !end.is_empty());
        return Ok(ends);
    }

    let from: Vec<char> = from.chars().collect();
    let to: Vec<char> = to.chars().collect();
    let length = from.len().min(to.len());
    let index = (0..length)
        .find(|&index| from[index].to_lowercase().ne(to[index].to_lowercase()))
        .unwrap_or(length);
    // Keep the first differing character, or one more character of the longer text.
    let end = if index == length {
        length + 1
    } else {
        index.min(length - 1) + 1
    };
    Ok(vec![
        from.iter().take(end).collect(),
        to.iter().take(end).collect(),
    ])
}

fn filled(value: &Value) -> bool {
    match value {
        Value::Null => false,
        Value::String(text) => !text.trim().is_empty(),
        Value::Array(values) => !values.is_empty(),
        Value::Object(values) => !values.is_empty(),
        _ => true,
    }
}

fn is_date(text: &str) -> bool {
    let bytes = text.as_bytes();
    bytes.len() == 10
        && bytes.iter().enumerate().all(|(index, byte)| {
            if index == 4 || index == 7 {
                *byte == b'-'
            } else {
                byte.is_ascii_digit()
            }
        })
}
