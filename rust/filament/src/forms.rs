//! Forms: fields in a page's schema whose values the panel validates and submits.
//!
//! Callbacks receive the request as a [`Context`](crate::Context) argument and the form's
//! current values as a [`FormState`] argument instead of having values injected, so a select's
//! options can depend on the user and on another field.
//!
//! Only Filament's own fields, [`TextInput`] and [`Select`], submit values for now.

mod field;
mod form;
mod select;
mod state;
mod text_input;

use std::future::Future;
use std::pin::Pin;

pub(crate) use field::Field;
pub use form::Form;
pub use select::{Select, SelectOption};
pub use state::FormState;
pub use text_input::TextInput;

pub(crate) type CallbackFuture<T> = Pin<Box<dyn Future<Output = laravel::Result<T>> + Send>>;

/// `text`, or `None` when it's empty, so the frontend gets `null` as it does for an unset text.
pub(crate) fn non_empty(text: String) -> Option<String> {
    Some(text).filter(|text| !text.is_empty())
}

/// The label of a field without one, as Filament PHP's `Field::getDefaultLabel()` makes it: the
/// name after its last `.`, in kebab case, with `-` and `_` as spaces and the first letter
/// uppercased. So `owner_id` becomes "Owner id" and `siteName` becomes "Site name".
fn default_label(name: &str) -> String {
    let name = name.rsplit('.').next().unwrap_or(name);
    let label: String = kebab(name)
        .chars()
        .map(|character| {
            if character == '-' || character == '_' {
                ' '
            } else {
                character
            }
        })
        .collect();

    upper_first(&label)
}

/// `name` in kebab case, as Laravel PHP's `Str::kebab()` makes it.
fn kebab(name: &str) -> String {
    // `Str::snake()` first uppercases each word, as PHP's `ucwords()` does, and joins the words.
    let joined: String = name
        .split_whitespace()
        .map(|word| {
            let mut characters = word.chars();
            characters.next().map_or_else(String::new, |first| {
                first.to_ascii_uppercase().to_string() + characters.as_str()
            })
        })
        .collect();
    let mut kebab = String::with_capacity(joined.len() + 4);

    for (index, character) in joined.chars().enumerate() {
        if index > 0 && character.is_ascii_uppercase() {
            kebab.push('-');
        }
        kebab.extend(character.to_lowercase());
    }

    kebab
}

fn upper_first(text: &str) -> String {
    let mut characters = text.chars();

    characters
        .next()
        .map_or_else(String::new, |first| first.to_uppercase().chain(characters).collect())
}

/// A label as validation messages name it, with only its first letter lowercased, as Laravel
/// PHP's `Str::lcfirst()` does.
fn validation_attribute(label: &str) -> String {
    let mut characters = label.chars();

    characters
        .next()
        .map_or_else(String::new, |first| first.to_lowercase().chain(characters).collect())
}
