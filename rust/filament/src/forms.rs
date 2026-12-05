//! Forms: fields in a page's schema whose values the panel validates and submits.
//!
//! Callbacks receive a [`Context`](crate::Context) instead of having values injected: the
//! request, and the form's current values as a [`FormState`], so a select's options can depend
//! on the user and on another field.
//!
//! Only Filament's own fields, [`TextInput`] and [`Select`], submit values for now.

/// Adds the builder methods that every field has to the field type `$field`, which keeps what
/// they set in its `field: FieldBase`. They're inherent methods, so apps call them without
/// importing a trait.
macro_rules! field_builders {
    ($field:ty) => {
        impl $field {
            /// Sets the label shown above the field.
            #[must_use]
            pub fn label(mut self, label: impl Into<String>) -> Self {
                self.field.label = label.into();
                self
            }

            /// Sets the text shown under the field.
            #[must_use]
            pub fn helper_text(mut self, text: impl Into<String>) -> Self {
                self.field.helper_text = $crate::forms::non_empty(text.into());
                self
            }

            /// Requires a value.
            #[must_use]
            pub fn required(mut self) -> Self {
                self.field.required = true;
                self
            }

            /// Stops the user changing the value. The form doesn't submit it.
            #[must_use]
            pub fn disabled(mut self) -> Self {
                self.field.disabled = true;
                self
            }

            /// Runs `hook` on the server each time the user changes the field, such as to fill
            /// a slug from a title. It reads and sets the form's values through
            /// [`Context::state`]($crate::Context::state), such as
            /// `context.state().set("slug", slug)`. The browser receives the enabled fields
            /// whose values changed, and sets each one the user hasn't changed again while the
            /// hook ran. The form doesn't render again.
            ///
            /// The state comes from the browser unvalidated, so authorize with
            /// [`Context::request`]($crate::Context::request) before querying with it.
            #[must_use]
            pub fn after_state_updated<F, Fut>(mut self, hook: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = laravel::Result<()>> + Send + 'static,
            {
                self.field.after_state_updated = Some($crate::forms::AfterStateUpdated::new(hook));
                self
            }
        }
    };
}

mod after_state_updated;
mod field;
mod form;
mod select;
mod state;
mod text_input;

use std::future::Future;
use std::pin::Pin;

pub(crate) use after_state_updated::AfterStateUpdated;
pub(crate) use field::{Field, FieldBase};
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
