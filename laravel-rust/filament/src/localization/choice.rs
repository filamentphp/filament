use bigdecimal::BigDecimal;

// The browser uses Laravel's interval and positional rules (ui/core/choice.ts),
// not the host's named CLDR categories.
pub(crate) fn choose<'a>(line: &'a str, count: usize, locale: &str) -> &'a str {
    let language = locale.split(['-', '_']).next().unwrap();
    let index = plural_index(language, count);
    let mut selected = line;
    for (position, form) in line.split('|').enumerate() {
        let text = if let Some((condition, text)) = interval(form) {
            if matches_count(condition, count as u64) {
                return text.trim();
            }
            text
        } else {
            form
        };
        if position == 0 || position == index {
            selected = text;
        }
    }
    selected
}

fn interval(form: &str) -> Option<(&str, &str)> {
    let (condition, text) = form
        .trim_start()
        .strip_prefix(['{', '['])?
        .split_once(['}', ']'])?;
    let condition = condition.trim();
    (!condition.is_empty()
        && condition
            .bytes()
            .all(|byte| matches!(byte, b'0'..=b'9' | b'-' | b'?' | b'*' | b',' | b'.')))
    .then_some((condition, text))
}

fn matches_count(condition: &str, count: u64) -> bool {
    let mut bounds = condition.split(',');
    let from = bounds.next().unwrap();
    let Some(to) = bounds.next() else {
        return from.parse::<BigDecimal>().is_ok_and(|value| value == count);
    };
    let number = |bound: &str| if bound.is_empty() { "0" } else { bound }.parse::<BigDecimal>();
    (from == "*" || number(from).is_ok_and(|value| value <= count))
        && (to == "*" || number(to).is_ok_and(|value| value >= count))
}

// Laravel's plural rules derive from the Zend Framework (new BSD license,
// https://framework.zend.com/license), Copyright 2005–2010 Zend Technologies USA Inc.
fn plural_index(language: &str, count: usize) -> usize {
    let last = count % 10;
    let pair = count % 100;
    match language {
        "be" | "bs" | "hr" | "ru" | "sr" | "uk" | "lt" => match last {
            1 if pair != 11 => 0,
            2..=9 if (last <= 4 || language == "lt") && !(10..20).contains(&pair) => 1,
            _ => 2,
        },
        "cs" | "sk" => match count {
            1 => 0,
            2..=4 => 1,
            _ => 2,
        },
        "ga" => match count {
            1 => 0,
            2 => 1,
            _ => 2,
        },
        "sl" => match pair {
            1 | 2 => pair - 1,
            3 | 4 => 2,
            _ => 3,
        },
        "mk" => usize::from(last != 1),
        "mt" => match count {
            1 => 0,
            _ if count == 0 || (2..=10).contains(&pair) => 1,
            _ if (11..=19).contains(&pair) => 2,
            _ => 3,
        },
        "lv" => match count {
            0 => 0,
            _ if last == 1 && pair != 11 => 1,
            _ => 2,
        },
        "pl" => match count {
            1 => 0,
            _ if (2..=4).contains(&last) && !(12..=14).contains(&pair) => 1,
            _ => 2,
        },
        "cy" => match count {
            1 | 2 => count - 1,
            8 | 11 => 2,
            _ => 3,
        },
        "ro" => match count {
            1 => 0,
            _ if count == 0 || (1..=19).contains(&pair) => 1,
            _ => 2,
        },
        "ar" => match count {
            0..=2 => count,
            _ if (3..=10).contains(&pair) => 3,
            _ if pair >= 11 => 4,
            _ => 5,
        },
        "af" | "bn" | "bg" | "ca" | "da" | "de" | "el" | "en" | "eo" | "es" | "et" | "eu"
        | "fa" | "fi" | "fo" | "fur" | "fy" | "gl" | "gu" | "ha" | "he" | "hu" | "is" | "it"
        | "ku" | "lb" | "ml" | "mn" | "mr" | "nah" | "nb" | "ne" | "nl" | "nn" | "no" | "om"
        | "or" | "pa" | "pap" | "ps" | "pt" | "so" | "sq" | "sv" | "sw" | "ta" | "te" | "tk"
        | "ur" | "zu" => usize::from(count != 1),
        "am" | "bh" | "fil" | "fr" | "gun" | "hi" | "hy" | "ln" | "mg" | "nso" | "ti" | "wa"
        | "xbr" => usize::from(count > 1),
        _ => 0,
    }
}
