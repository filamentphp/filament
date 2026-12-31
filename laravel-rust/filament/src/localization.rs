mod choice;

use std::sync::OnceLock;

use laravel::lang;
use laravel_core::context::{Context, Internals};
use laravel_core::lang::replace as replace_placeholders;
use serde_json::{Map, Value, json};

pub(crate) use self::choice::choose;

/// Registers Filament's translations for applications using schemas without a panel.
pub fn register_translations(app: &mut laravel::container::Registrar) {
    app.translations(laravel::embed!("src/lang"));
}

pub(crate) fn english(key: &str) -> String {
    static ENGLISH: OnceLock<Map<String, Value>> = OnceLock::new();
    ENGLISH
        .get_or_init(|| {
            serde_json::from_str(include_str!("lang/en.json")).expect("English translations")
        })
        .get(key)
        .and_then(Value::as_str)
        .unwrap_or(key)
        .to_owned()
}

pub(crate) fn get(key: &str) -> String {
    if laravel::context::Context::current().is_none() {
        return english(key);
    }
    let translated = lang::get!(key);
    if translated == key {
        // A configured fallback can itself be unsupported; never expose a built-in ID.
        english(key)
    } else {
        translated
    }
}

pub(crate) fn replace(key: &str, replacements: &[(&str, String)]) -> String {
    replace_placeholders(&get(key), replacements)
}

/// Chooses the form of a `trans_choice()` line for `count` and fills in `:count`.
pub(crate) fn choice(key: &str, count: usize, replacements: &[(&str, String)]) -> String {
    let line = get(key);
    // An English fallback follows English plural rules.
    let locale = if line == english(key) {
        "en".to_owned()
    } else {
        lang::locale()
    };
    let mut replacements = replacements.to_vec();
    replacements.push(("count", count.to_string()));
    replace_placeholders(choose(&line, count, &locale), &replacements)
}

pub(crate) fn props() -> Value {
    static BROWSER: OnceLock<Vec<String>> = OnceLock::new();
    let locale = lang::locale();
    let context = Context::expect("Filament translations");
    let fallback = context.config().app.fallback_locale.clone();
    let fallback_context = context.with_locale(Some(fallback.clone()));
    let mut plural_locales = Map::new();
    let mut translations = Map::new();
    for key in BROWSER.get_or_init(|| {
        serde_json::from_str(include_str!("browser.json")).expect("browser translation IDs")
    }) {
        let line = lang::get!(key);
        if line != *key && line != english(key) {
            // Laravel returns the resolved text without the locale that supplied it.
            if locale != fallback
                && line.contains('|')
                && line == fallback_context.clone().sync_scope(|| lang::get!(key))
            {
                plural_locales.insert(key.clone(), Value::String(fallback.clone()));
            }
            translations.insert(key.clone(), Value::String(line));
        }
    }
    let mut props = json!({
        "locale": locale,
        "direction": if get("filament-panels::layout.direction") == "rtl" { "rtl" } else { "ltr" },
        "translations": translations,
    });
    if !plural_locales.is_empty() {
        props["pluralLocales"] = Value::Object(plural_locales);
    }
    props
}
