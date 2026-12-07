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
/// `disabled()`, `hidden()`, `visible()`, `submitted()`, `submitted_state_using()`,
/// `after_state_updated()`, `live()`, the partial renders and `max_items()`. Each setting takes a fixed value,
/// a closure or an [`Expr`](crate::expr::Expr).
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

            /// Sets the label shown above the field: text, a closure that works it out from the
            /// [`Context`]($crate::Context) each time the form renders, such as from another
            /// field's value, or an [`Expr`]($crate::expr::Expr) that the browser follows as the
            /// user changes the form. A closure follows the fields it reads once they're
            /// [`live()`](Self::live).
            #[must_use]
            pub fn label(mut self, label: impl Into<$crate::forms::Prop<String>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).label = label.into();
                self
            }

            /// Sets the text shown under the field, as [`label()`](Self::label) takes it. An empty
            /// text shows none.
            #[must_use]
            pub fn helper_text(mut self, helper_text: impl Into<$crate::forms::Prop<String>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).helper_text = helper_text.into();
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

            /// Sets whether the submit handler receives the field's value: a `bool`, a closure that
            /// works it out from the [`Context`]($crate::Context) when the form saves, such as
            /// `false` for an empty password so it doesn't replace the current one, or an
            /// [`Expr`]($crate::expr::Expr). A field that isn't submitted still validates.
            #[must_use]
            pub fn submitted(mut self, submitted: impl Into<$crate::forms::Prop<bool>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).submitted = submitted.into();
                self
            }

            /// Sets whether the field submits while it's hidden, by itself or with a component
            /// around it, which leaves it out otherwise, as [`submitted()`](Self::submitted)
            /// takes it. Its value comes from the browser, so it's validated; the user can't see
            /// its error, so keep it valid with hooks. Inside a field with items, such as a
            /// repeater, that opts in, every field opts in.
            #[must_use]
            pub fn submitted_when_hidden(
                mut self,
                submitted_when_hidden: impl Into<$crate::forms::Prop<bool>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self).submitted_when_hidden = submitted_when_hidden.into();
                self
            }

            /// Sets whether the field submits while it's disabled, by itself or with a component
            /// around it, which leaves it out otherwise, as [`submitted()`](Self::submitted)
            /// takes it. The user can't change it, so it submits the value the server holds for
            /// it, its filled value or its default, whatever the browser sends, without
            /// validation. Inside a field with items, such as a repeater, that opts in, every
            /// field opts in.
            #[must_use]
            pub fn submitted_when_disabled(
                mut self,
                submitted_when_disabled: impl Into<$crate::forms::Prop<bool>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self).submitted_when_disabled = submitted_when_disabled.into();
                self
            }

            /// Sets whether the field needs a value: a `bool`, a closure that works it out from the
            /// [`Context`]($crate::Context) each time the form renders and validates, or an
            /// [`Expr`]($crate::expr::Expr) that the browser follows, such as
            /// `state("contact_by").eq("email")` on an email field.
            #[must_use]
            pub fn required(mut self, required: impl Into<$crate::forms::Prop<bool>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).required = required.into();
                self
            }

            /// Sets whether the user can't change the value, as [`required()`](Self::required)
            /// takes it. The form doesn't submit a disabled field, and a method can't change it.
            /// The form's state comes from the browser, so decide from
            /// [`Context::request`]($crate::Context::request), such as the user's permissions,
            /// when a disabled field protects a value.
            #[must_use]
            pub fn disabled(mut self, disabled: impl Into<$crate::forms::Prop<bool>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).disabled = disabled.into();
                self
            }

            /// Sets whether the field is hidden, as [`required()`](Self::required) takes it. The
            /// form doesn't validate or submit a hidden field. A field hidden by an
            /// [`Expr`]($crate::expr::Expr) shows and hides in the browser as the user changes
            /// the form, so its props are still sent.
            #[must_use]
            pub fn hidden(mut self, hidden: impl Into<$crate::forms::Prop<bool>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).hidden = hidden.into();
                self
            }

            /// Sets whether the field shows, the opposite of [`hidden()`](Self::hidden).
            #[must_use]
            pub fn visible(mut self, visible: impl Into<$crate::forms::Prop<bool>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).hidden = !$crate::forms::Prop::<bool>::from(visible.into());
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
            /// changed fields, and renders the form again, so every setting whose closure
            /// reads the form's state, such as a [`label()`](Self::label) closure or a select's
            /// options closure, follows it. Settings given an [`Expr`]($crate::expr::Expr)
            /// follow the form in the browser without it.
            ///
            /// It takes `true`, which sends text once the user stops typing for 300
            /// milliseconds, `false` for a field that isn't live, a
            /// [`Live`]($crate::forms::Live) to choose how it sends its changes, or a closure
            /// that works it out from the [`Context`]($crate::Context) each time the form
            /// renders, returning `None` for a field that isn't live.
            /// [`live_on_blur()`](Self::live_on_blur) and
            /// [`live_debounce()`](Self::live_debounce) are shortcuts that combine.
            #[must_use]
            pub fn live(mut self, live: impl Into<$crate::forms::Prop<Option<$crate::forms::Live>>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).live = live.into();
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

            /// Renders only this field again when its change reaches the server, instead of the
            /// whole form, such as when only its own settings read its value. The form renders
            /// only the keys that every field changed in the request asks for, or all of it when
            /// one of them doesn't render partially. It combines with
            /// [`renders_only()`](Self::renders_only).
            #[must_use]
            pub fn renders_only_itself(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).renders_only_itself = true;
                self
            }

            /// Renders only the components with these keys again when the field's change reaches
            /// the server, instead of the whole form, as with
            /// [`renders_only_itself()`](Self::renders_only_itself).
            /// Keys are relative to the components around the field, as its own key is, such as
            /// `["city"]` for a sibling, or `["address.city"]` for a field inside a sibling
            /// section with `key("address")`. Each leading `../` leaves one keyed component,
            /// such as a repeater item.
            ///
            /// It takes the keys, or a closure or an [`Expr`]($crate::expr::Expr) that works
            /// them out after the fields' hooks ran. No keys render the whole form. The startup
            /// check can't check keys that a closure or an `Expr` returns, so one that isn't a
            /// component in the form renders the whole form.
            #[must_use]
            pub fn renders_only(mut self, keys: impl Into<$crate::forms::Prop<Vec<String>>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).renders_only = keys.into();
                self
            }

            /// Sets the most items a field with items, such as a repeater, holds,
            /// [`DEFAULT_MAX_ITEMS`]($crate::forms::DEFAULT_MAX_ITEMS) until it's set: a number,
            /// or a closure that works it out from the [`Context`]($crate::Context) each time
            /// it's needed. The user can't add or duplicate items past it, and a request with
            /// more fails with a `422`, since the browser decides how many it sends and each
            /// item's components resolve for every request. Keep it as low as the form needs.
            /// The panel's startup check reports it on a field without items.
            #[must_use]
            pub fn max_items(mut self, max: impl Into<$crate::forms::Prop<usize>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).max_items = Some(max.into());
                self
            }
        }
    };
}

mod after_state_updated;
mod field;
mod form;
mod prop;
mod props;
mod repeater;
mod select;
mod state;
mod text_input;

use std::future::Future;
use std::pin::Pin;

pub use after_state_updated::AfterStateUpdated;
#[doc(hidden)]
pub use field::SubmittedStateUsing;
pub(crate) use field::valid_item_key;
pub use field::{DEFAULT_MAX_ITEMS, Field, FieldBase, Live, ResolvedField};
pub(crate) use form::disabled_component;
pub use form::{DEFAULT_FORM_MAX_ITEMS, Form};
pub(crate) use form::{RESOLVE_LIMIT, keyed_items};
pub use prop::Prop;
pub use props::{IntoProps, Props};
pub use repeater::Repeater;
pub use select::{Select, SelectOption};
pub use state::FormState;
pub(crate) use state::{get_path, item_keys, join, relative, set_path, skeleton};
pub use text_input::{InputType, TextInput};

pub(crate) type CallbackFuture<T> = Pin<Box<dyn Future<Output = laravel::Result<T>> + Send>>;

/// The future a [`Field`] method returns, which borrows the field and its arguments.
pub type BoxFuture<'a, T> = Pin<Box<dyn Future<Output = laravel::Result<T>> + Send + 'a>>;

/// `text`, or `None` when it's empty, so the frontend gets `null` as it does for an unset text.
#[must_use]
pub(crate) fn non_empty(text: String) -> Option<String> {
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
