//! Forms: fields in a page's schema whose values the panel validates and submits.
//!
//! Callbacks receive a [`Context`](crate::Context) instead of having values injected: the
//! request, and the form's current values as a [`FormState`], so a select's options can depend
//! on the user and on another field.
//!
//! Custom fields implement [`Field`] and get the shared builders from
//! [`field_builders!`](crate::field_builders), as Filament's own fields do.

/// Adds the builder methods that every field has to the [`Field`] type `$field`, which keeps
/// what they set in its [`FieldBase`]: `key()`, `label()`, `helper_text()`, `required()`,
/// `disabled()`, `hidden()`, `visible_using()`, `not_submitted()`, `submitted_state_using()`,
/// `after_state_updated()`, `live()` and the partial renders, with their `_using` twins.
/// They're inherent methods, so apps call them without importing a trait. Filament's own fields
/// use it, and so do custom ones.
#[macro_export]
macro_rules! field_builders {
    ($field:ty) => {
        impl $field {
            /// Sets the key that addresses the field on its page, instead of its name. Like a
            /// component's, it follows the keys of the components around it, such as
            /// `settings.billing_city`. Two fields with the same state path, such as one shown
            /// at a time, need different keys.
            #[must_use]
            pub fn key(mut self, key: impl Into<String>) -> Self {
                $crate::forms::Field::base_mut(&mut self).key = Some(key.into());
                self
            }

            /// Sets the label shown above the field.
            #[must_use]
            pub fn label(mut self, label: impl Into<String>) -> Self {
                $crate::forms::Field::base_mut(&mut self).label = $crate::forms::Prop::fixed(label.into());
                self
            }

            /// Works out the label from the [`Context`]($crate::Context) each time the form
            /// renders, such as from another field's value. To show the change as the user edits
            /// that field, make it [`live()`](Self::live).
            #[must_use]
            pub fn label_using<F, Fut>(mut self, label: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = $crate::__private::laravel::Result<String>> + Send + 'static,
            {
                $crate::forms::Field::base_mut(&mut self).label = $crate::forms::Prop::using(label);
                self
            }

            /// Sets the text shown under the field.
            #[must_use]
            pub fn helper_text(mut self, text: impl Into<String>) -> Self {
                $crate::forms::Field::base_mut(&mut self).helper_text =
                    $crate::forms::Prop::fixed($crate::__private::non_empty(text.into()));
                self
            }

            /// Works out the text shown under the field from the [`Context`]($crate::Context)
            /// each time the form renders. An empty text shows none.
            #[must_use]
            pub fn helper_text_using<F, Fut>(mut self, text: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = $crate::__private::laravel::Result<String>> + Send + 'static,
            {
                $crate::forms::Field::base_mut(&mut self).helper_text = $crate::forms::Prop::using(move |context| {
                    let text = text(context);
                    async move { text.await.map($crate::__private::non_empty) }
                });
                self
            }

            /// Transforms the field's value before the submit handler receives it, such as to
            /// hash a password. `submitted_state` receives the [`Context`]($crate::Context) and the
            /// valid value, and returns the value to submit. It runs only when the form saves,
            /// after validation.
            #[must_use]
            pub fn submitted_state_using<F, Fut>(mut self, submitted_state: F) -> Self
            where
                F: Fn($crate::Context, $crate::__private::serde_json::Value) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<
                        Output = $crate::__private::laravel::Result<$crate::__private::serde_json::Value>,
                    > + Send
                    + 'static,
            {
                $crate::forms::Field::base_mut(&mut self).submitted_state_using =
                    Some($crate::__private::SubmittedStateUsing::new(submitted_state));
                self
            }

            /// Leaves the field out of the values the submit handler receives. It still validates.
            #[must_use]
            pub fn not_submitted(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).submitted = $crate::forms::Prop::fixed(false);
                self
            }

            /// Leaves the field out of the values the submit handler receives unless `submitted`
            /// returns `true`, from the [`Context`]($crate::Context) when the form saves, such as
            /// to keep an empty password from replacing the current one.
            #[must_use]
            pub fn submitted_using<F, Fut>(mut self, submitted: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = $crate::__private::laravel::Result<bool>> + Send + 'static,
            {
                $crate::forms::Field::base_mut(&mut self).submitted = $crate::forms::Prop::using(submitted);
                self
            }

            /// Submits the field while it's hidden, by itself or with a component around it,
            /// which leaves it out otherwise. Its value comes from the browser, so it's
            /// validated; the user can't see its error, so keep it valid with hooks. Inside a
            /// field with items, such as a repeater, that opts in, every field opts in.
            #[must_use]
            pub fn submitted_when_hidden(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).submitted_when_hidden = $crate::forms::Prop::fixed(true);
                self
            }

            /// Submits the field while it's hidden when `submitted` returns `true`, from the
            /// [`Context`]($crate::Context) when the form saves, as
            /// [`submitted_when_hidden()`](Self::submitted_when_hidden) does.
            #[must_use]
            pub fn submitted_when_hidden_using<F, Fut>(mut self, submitted: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = $crate::__private::laravel::Result<bool>> + Send + 'static,
            {
                $crate::forms::Field::base_mut(&mut self).submitted_when_hidden = $crate::forms::Prop::using(submitted);
                self
            }

            /// Submits the field while it's disabled, by itself or with a component around it,
            /// which leaves it out otherwise. The user can't change it, so it submits the
            /// value the server holds for it, its filled value or its default, whatever the
            /// browser sends, without validation. Inside a field with items, such as a
            /// repeater, that opts in, every field opts in.
            #[must_use]
            pub fn submitted_when_disabled(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).submitted_when_disabled = $crate::forms::Prop::fixed(true);
                self
            }

            /// Submits the field while it's disabled when `submitted` returns `true`, from the
            /// [`Context`]($crate::Context) when the form saves, as
            /// [`submitted_when_disabled()`](Self::submitted_when_disabled) does.
            #[must_use]
            pub fn submitted_when_disabled_using<F, Fut>(mut self, submitted: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = $crate::__private::laravel::Result<bool>> + Send + 'static,
            {
                $crate::forms::Field::base_mut(&mut self).submitted_when_disabled =
                    $crate::forms::Prop::using(submitted);
                self
            }

            /// Requires a value.
            #[must_use]
            pub fn required(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).required = $crate::forms::Prop::fixed(true);
                self
            }

            /// Requires a value when `required` returns `true`, from the
            /// [`Context`]($crate::Context) each time the form renders and validates.
            #[must_use]
            pub fn required_using<F, Fut>(mut self, required: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = $crate::__private::laravel::Result<bool>> + Send + 'static,
            {
                $crate::forms::Field::base_mut(&mut self).required = $crate::forms::Prop::using(required);
                self
            }

            /// Stops the user changing the value. The form doesn't submit it, and a method can't
            /// change it.
            #[must_use]
            pub fn disabled(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).disabled = $crate::forms::Prop::fixed(true);
                self
            }

            /// Disables the field when `disabled` returns `true`, from the
            /// [`Context`]($crate::Context) each time the form renders, submits or runs a
            /// method. The form's state comes from the browser, so decide from
            /// [`Context::request`]($crate::Context::request), such as the user's permissions,
            /// when a disabled field protects a value.
            #[must_use]
            pub fn disabled_using<F, Fut>(mut self, disabled: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = $crate::__private::laravel::Result<bool>> + Send + 'static,
            {
                $crate::forms::Field::base_mut(&mut self).disabled = $crate::forms::Prop::using(disabled);
                self
            }

            /// Hides the field. The form doesn't validate or submit it.
            #[must_use]
            pub fn hidden(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).hidden = $crate::forms::Prop::fixed(true);
                self
            }

            /// Hides the field when `hidden` returns `true`, from the
            /// [`Context`]($crate::Context) each time the form renders and submits. A hidden
            /// field isn't validated or submitted.
            #[must_use]
            pub fn hidden_using<F, Fut>(mut self, hidden: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = $crate::__private::laravel::Result<bool>> + Send + 'static,
            {
                $crate::forms::Field::base_mut(&mut self).hidden = $crate::forms::Prop::using(hidden);
                self
            }

            /// Shows the field only when `visible` returns `true`, the opposite of
            /// [`hidden_using()`](Self::hidden_using), such as
            /// `|context| async move { Ok(context.state().get_string("type").as_deref() == Some("company")) }`.
            #[must_use]
            pub fn visible_using<F, Fut>(mut self, visible: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = $crate::__private::laravel::Result<bool>> + Send + 'static,
            {
                $crate::forms::Field::base_mut(&mut self).hidden = $crate::forms::Prop::using(move |context| {
                    let visible = visible(context);
                    async move { visible.await.map(|visible| !visible) }
                });
                self
            }

            /// Runs `hook` on the server after the user changes the field, such as to fill a
            /// slug from a title: at once when the field is [`live()`](Self::live), otherwise
            /// when a live field sends its change or before the form submits. Hooks of several
            /// changed fields run in the order of their last change, and a change the user
            /// undid before it was sent runs none. It reads and sets the form's state through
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
                Fut: std::future::Future<Output = $crate::__private::laravel::Result<()>> + Send + 'static,
            {
                $crate::forms::Field::base_mut(&mut self).after_state_updated =
                    Some($crate::__private::AfterStateUpdated::new(hook));
                self
            }

            /// Sends the field's changes to the server at once, runs its
            /// [`after_state_updated()`](Self::after_state_updated) hook and those of other
            /// changed fields, and renders the form again, so every setting
            /// that reads the form's state, such as [`label_using()`](Self::label_using) or a
            /// select's `options_using()`, follows it. Text is sent once the user stops typing
            /// for 300 milliseconds.
            #[must_use]
            pub fn live(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).make_live(false, None);
                self
            }

            /// Makes the field [`live()`](Self::live), sending its changes when the user leaves
            /// it instead of as they type. A select sends its change when the user chooses a
            /// value.
            #[must_use]
            pub fn live_on_blur(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).make_live(true, None);
                self
            }

            /// Makes the field [`live()`](Self::live), sending its changes once the user stops
            /// typing for `debounce`.
            #[must_use]
            pub fn live_debounce(mut self, debounce: std::time::Duration) -> Self {
                $crate::forms::Field::base_mut(&mut self).make_live(false, Some(debounce));
                self
            }

            /// Works out whether the field is [`live()`](Self::live), and how it sends its
            /// changes, from the [`Context`]($crate::Context) each time the form renders:
            /// `Some(Live::default())` as `live()` does, changed by
            /// [`Live::on_blur`]($crate::forms::Live::on_blur) and
            /// [`Live::debounce`]($crate::forms::Live::debounce), or `None` for a field that
            /// isn't live.
            #[must_use]
            pub fn live_using<F, Fut>(mut self, live: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = $crate::__private::laravel::Result<Option<$crate::forms::Live>>>
                    + Send
                    + 'static,
            {
                $crate::forms::Field::base_mut(&mut self).live = $crate::forms::Prop::using(live);
                self
            }

            /// Renders only this field again when its change reaches the server, instead of the
            /// whole form, such as when only its own settings read its value. The form renders
            /// only the keys that every field changed in the request asks for, or all of it when
            /// one of them doesn't render partially. It combines with
            /// [`renders_only()`](Self::renders_only).
            #[must_use]
            pub fn renders_only_itself(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self)
                    .renders_only_mut()
                    .itself();
                self
            }

            /// Renders only the components with these keys again when the field's change reaches
            /// the server, instead of the whole form, as with
            /// [`renders_only_itself()`](Self::renders_only_itself).
            /// Keys are relative to the components around the field, as its own key is, such as
            /// `["city"]` for a sibling, or `["address.city"]` for a field inside a sibling
            /// section with `key("address")`. Each leading `../` leaves one keyed component,
            /// such as a repeater item.
            #[must_use]
            pub fn renders_only(mut self, keys: impl IntoIterator<Item = impl Into<String>>) -> Self {
                $crate::forms::Field::base_mut(&mut self)
                    .renders_only_mut()
                    .components(keys.into_iter().map(Into::into).collect());
                self
            }

            /// Works out the keys of the components to render again when the field's change
            /// reaches the server, from the [`Context`]($crate::Context) after the fields' hooks
            /// ran, as [`renders_only()`](Self::renders_only) takes them. The field's own key
            /// renders it, and an empty list renders the whole form. The startup check can't
            /// check them, so a key that isn't a component in the form renders the whole form.
            #[must_use]
            pub fn renders_only_using<F, Fut>(mut self, keys: F) -> Self
            where
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = $crate::__private::laravel::Result<Vec<String>>> + Send + 'static,
            {
                $crate::forms::Field::base_mut(&mut self).renders_only_using(keys);
                self
            }
        }
    };
}

mod after_state_updated;
mod field;
mod form;
mod prop;
mod repeater;
mod select;
mod state;
mod text_input;

use std::future::Future;
use std::pin::Pin;

pub use after_state_updated::AfterStateUpdated;
pub(crate) use field::valid_item_key;
pub use field::{DEFAULT_MAX_ITEMS, Field, FieldBase, Live, ResolvedField};
#[doc(hidden)]
pub use field::{RendersOnly, SubmittedStateUsing};
pub(crate) use form::disabled_component;
pub use form::{DEFAULT_FORM_MAX_ITEMS, Form};
pub(crate) use form::{RESOLVE_LIMIT, keyed_items};
pub use prop::Prop;
pub use repeater::Repeater;
pub use select::{Select, SelectOption};
pub use state::FormState;
pub(crate) use state::{get_path, item_keys, join, relative, set_path, skeleton};
pub use text_input::{InputType, TextInput};

pub(crate) type CallbackFuture<T> = Pin<Box<dyn Future<Output = laravel::Result<T>> + Send>>;

/// The future a [`Field`] method returns, which borrows the field and its arguments.
pub type BoxFuture<'a, T> = Pin<Box<dyn Future<Output = laravel::Result<T>> + Send + 'a>>;

/// `text`, or `None` when it's empty, so the frontend gets `null` as it does for an unset text.
#[doc(hidden)]
#[must_use]
pub fn non_empty(text: String) -> Option<String> {
    Some(text).filter(|text| !text.is_empty())
}

/// The label of a field without one: the name after its last `.`, in kebab case, with `-` and `_`
/// as spaces and the first letter uppercased. So `owner_id` becomes "Owner id" and `siteName`
/// becomes "Site name".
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

/// `name` in kebab case, as Laravel's `Str::kebab()` makes it.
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
fn validation_label(label: &str) -> String {
    let mut characters = label.chars();

    characters
        .next()
        .map_or_else(String::new, |first| first.to_lowercase().chain(characters).collect())
}
