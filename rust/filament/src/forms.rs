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
            /// Sets the key that addresses the field on its page, instead of its name. Like a
            /// component's, it follows the keys of the components around it, such as
            /// `settings.billing_city`. Two fields with the same state path, such as one shown
            /// at a time, need different keys.
            #[must_use]
            pub fn key(mut self, key: impl Into<String>) -> Self {
                self.field.key = Some(key.into());
                self
            }

            /// Sets the label shown above the field.
            #[must_use]
            pub fn label(mut self, label: impl Into<String>) -> Self {
                self.field.label = $crate::forms::Prop::Value(label.into());
                self
            }

            /// Works out the label from the [`Context`]($crate::Context) each time the form
            /// renders, such as from another field's value. To show the change as the user edits
            /// that field, make it [`live()`](Self::live).
            #[must_use]
            pub fn label_using<F, Fut>(mut self, label: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = laravel::Result<String>> + Send + 'static,
            {
                self.field.label = $crate::forms::Prop::using(label);
                self
            }

            /// Sets the text shown under the field.
            #[must_use]
            pub fn helper_text(mut self, text: impl Into<String>) -> Self {
                self.field.helper_text = $crate::forms::Prop::Value($crate::forms::non_empty(text.into()));
                self
            }

            /// Works out the text shown under the field from the [`Context`]($crate::Context)
            /// each time the form renders. An empty text shows none.
            #[must_use]
            pub fn helper_text_using<F, Fut>(mut self, text: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = laravel::Result<String>> + Send + 'static,
            {
                self.field.helper_text = $crate::forms::Prop::using_map(text, $crate::forms::non_empty);
                self
            }

            /// Transforms the field's value before the submit handler receives it, such as to
            /// hash a password. `dehydrate` receives the [`Context`]($crate::Context) and the
            /// valid value, and returns the value to submit. It runs only when the form saves,
            /// after validation.
            #[must_use]
            pub fn dehydrate_state_using<F, Fut>(mut self, dehydrate: F) -> Self
            where
                F: Fn($crate::Context, serde_json::Value) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = laravel::Result<serde_json::Value>> + Send + 'static,
            {
                self.field.dehydrate = Some($crate::forms::field::Dehydrate(std::sync::Arc::new(
                    move |context, value| Box::pin(dehydrate(context, value)),
                )));
                self
            }

            /// Leaves the field out of the values the submit handler receives. It still
            /// validates, as Filament PHP's `saved(false)` does.
            #[must_use]
            pub fn not_saved(mut self) -> Self {
                self.field.saved = $crate::forms::Prop::Value(false);
                self
            }

            /// Leaves the field out of the values the submit handler receives unless `saved`
            /// returns `true`, from the [`Context`]($crate::Context) when the form saves, such as
            /// to keep an empty password from replacing the current one.
            #[must_use]
            pub fn saved_using<F, Fut>(mut self, saved: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = laravel::Result<bool>> + Send + 'static,
            {
                self.field.saved = $crate::forms::Prop::using(saved);
                self
            }

            /// Requires a value.
            #[must_use]
            pub fn required(mut self) -> Self {
                self.field.required = $crate::forms::Prop::Value(true);
                self
            }

            /// Requires a value when `required` returns `true`, from the
            /// [`Context`]($crate::Context) each time the form renders and validates.
            #[must_use]
            pub fn required_using<F, Fut>(mut self, required: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = laravel::Result<bool>> + Send + 'static,
            {
                self.field.required = $crate::forms::Prop::using(required);
                self
            }

            /// Stops the user changing the value. The form doesn't submit it, and a method can't
            /// change it.
            #[must_use]
            pub fn disabled(mut self) -> Self {
                self.field.disabled = $crate::forms::Prop::Value(true);
                self
            }

            /// Disables the field when `disabled` returns `true`, from the
            /// [`Context`]($crate::Context) each time the form renders, submits or runs a
            /// method. The form's values come from the browser, so decide from
            /// [`Context::request`]($crate::Context::request), such as the user's permissions,
            /// when a disabled field protects a value.
            #[must_use]
            pub fn disabled_using<F, Fut>(mut self, disabled: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = laravel::Result<bool>> + Send + 'static,
            {
                self.field.disabled = $crate::forms::Prop::using(disabled);
                self
            }

            /// Hides the field. The form doesn't validate or submit it.
            #[must_use]
            pub fn hidden(mut self) -> Self {
                self.field.hidden = $crate::forms::Prop::Value(true);
                self
            }

            /// Hides the field when `hidden` returns `true`, from the
            /// [`Context`]($crate::Context) each time the form renders and submits. A hidden
            /// field isn't validated or submitted.
            #[must_use]
            pub fn hidden_using<F, Fut>(mut self, hidden: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = laravel::Result<bool>> + Send + 'static,
            {
                self.field.hidden = $crate::forms::Prop::using(hidden);
                self
            }

            /// Shows the field only when `visible` returns `true`, the opposite of
            /// [`hidden_using()`](Self::hidden_using), such as
            /// `|context| async move { Ok(context.state().get_str("type").as_deref() == Some("company")) }`.
            #[must_use]
            pub fn visible_using<F, Fut>(mut self, visible: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = laravel::Result<bool>> + Send + 'static,
            {
                self.field.hidden = $crate::forms::Prop::using(move |context| {
                    let visible = visible(context);
                    async move { visible.await.map(|visible| !visible) }
                });
                self
            }

            /// Runs `hook` on the server after the user changes the field, such as to fill a
            /// slug from a title: at once when the field is [`live()`](Self::live), otherwise
            /// when a live field sends its change or before the form submits. Hooks of several
            /// changed fields run in the order of their last change, and a change the user
            /// undid before it was sent runs none. It reads and sets the form's values through
            /// [`Context::state`]($crate::Context::state), such as
            /// `context.state().set("slug", slug)`, and the field's value before the change
            /// through [`Context::old`]($crate::Context::old). The browser receives the enabled
            /// fields whose values changed, sets each one the user hasn't changed again while
            /// the hook ran, and renders the form again.
            ///
            /// The browser decides which changes it sends, so a hook may run again with the
            /// same values: keep it to reading and setting values, and leave side effects, such
            /// as sending email, to the submit. The state comes from the browser unvalidated, so
            /// authorize with [`Context::request`]($crate::Context::request) before querying
            /// with it.
            #[must_use]
            pub fn after_state_updated<F, Fut>(mut self, hook: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = laravel::Result<()>> + Send + 'static,
            {
                self.field.after_state_updated = Some($crate::forms::AfterStateUpdated::new(hook));
                self
            }

            /// Sends the field's changes to the server at once, runs its
            /// [`after_state_updated()`](Self::after_state_updated) hook and those of other
            /// changed fields, and renders the form again, so every setting
            /// that reads the form's values, such as [`label_using()`](Self::label_using) or a
            /// select's `options_using()`, follows it. Text is sent once the user stops typing
            /// for 300 milliseconds.
            #[must_use]
            pub fn live(mut self) -> Self {
                self.field.live.get_or_insert_with($crate::forms::Live::default);
                self
            }

            /// Makes the field [`live()`](Self::live), sending its changes when the user leaves
            /// it instead of as they type. A select sends its change when the user chooses a
            /// value.
            #[must_use]
            pub fn live_on_blur(mut self) -> Self {
                self.field
                    .live
                    .get_or_insert_with($crate::forms::Live::default)
                    .on_blur = true;
                self
            }

            /// Makes the field [`live()`](Self::live), sending its changes once the user stops
            /// typing for `debounce`.
            #[must_use]
            pub fn live_debounce(mut self, debounce: std::time::Duration) -> Self {
                self.field
                    .live
                    .get_or_insert_with($crate::forms::Live::default)
                    .debounce = Some(debounce);
                self
            }

            /// Renders only this field again when its change reaches the server, instead of the
            /// whole form, such as when only its own settings read its value. The form renders
            /// only the keys that every field changed in the request asks for, or all of it when
            /// one of them doesn't render partially. It combines with
            /// [`partially_render_components_after_state_updated()`](Self::partially_render_components_after_state_updated).
            #[must_use]
            pub fn partially_render_after_state_updated(mut self) -> Self {
                self.field.partial_render.itself = true;
                self
            }

            /// Renders only the components with these keys again when the field's change reaches
            /// the server, instead of the whole form, as with
            /// [`partially_render_after_state_updated()`](Self::partially_render_after_state_updated).
            /// Keys are relative to the components around the field, as its own key is, such as
            /// `["city"]` for a sibling, or `["address.city"]` for a field inside a sibling
            /// section with `key("address")`. Each leading `../` leaves one keyed component,
            /// such as a repeater item.
            #[must_use]
            pub fn partially_render_components_after_state_updated(
                mut self,
                keys: impl IntoIterator<Item = impl Into<String>>,
            ) -> Self {
                self.field.partial_render.components = keys.into_iter().map(Into::into).collect();
                self
            }
        }
    };
}

mod after_state_updated;
pub(crate) mod field;
mod form;
mod prop;
mod repeater;
mod select;
mod state;
mod text_input;

use std::future::Future;
use std::pin::Pin;

pub(crate) use after_state_updated::AfterStateUpdated;
pub(crate) use field::{Field, FieldBase, Live, Resolved};
pub use form::Form;
pub(crate) use form::{RESOLVE_LIMIT, keyed_items};
pub(crate) use prop::Prop;
pub use repeater::Repeater;
pub use select::{Select, SelectOption};
pub use state::FormState;
pub(crate) use state::{get_path, item_keys, join, relative, set_path};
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
