//! Forms: fields in a page's schema whose values the panel validates and submits.
//!
//! Callbacks receive a [`Context`](crate::Context) instead of having values injected: the
//! request, and the form's current values as a [`FormState`], so a select's options can depend
//! on the user and on another field.
//!
//! Custom fields implement [`Field`] and get the shared builders from
//! [`field_builders!`](crate::field_builders), as Filament's own fields do.

/// Adds the builder methods that every field has to the [`Field`] type `$field`, which keeps
/// what they set in its [`FieldBase`]: `key()`, `id()`, `without_id()`, `default()`, `column_span()`, `column_span_full()`,
/// `column_start()`, `column_order()`, `grid_container()`, `label()`, `helper_text()`, `required()`,
/// `disabled()`, `hidden()`, `visible()`, `submitted()`, `fill_using()`, `derive_using()`, `submit_using()`,
/// `after_state_updated()`, `live()`, the partial renders, `max_items_for_processing()`, `validated()`, `rules()`,
/// `validation_attribute()`, `validation_messages()`, the hint, label and attribute settings, and
/// the content slots, `above_label()` to `below_error_message()`. Value settings take a fixed value,
/// a closure or an [`Expression`](crate::expression::Expression), except `max_items_for_processing()`, which takes a [`Limit`],
/// and `rules()`, `strip_characters()` and `trim()`, which don't take expressions.
/// Lifecycle callbacks take closures.
/// They're inherent methods, so apps call them without importing a trait. Filament's own fields
/// use it, and so do custom ones.
#[macro_export]
macro_rules! field_builders {
    ($field:ty) => {
        $crate::field_builders!($field, own_default);
        $crate::field_builders!(@default $field);
    };
    // A field can use `json()` for its storage format instead of the text validation shortcut.
    ($field:ty, own_json) => {
        $crate::field_builders!(@common $field);
        $crate::field_builders!(@default $field);
    };
    (@default $field:ty) => {
        impl $field {
            /// Sets the value the field starts with when the form has none: a value, or a
            /// closure that works it out from the [`Context`]($crate::Context), such as from the
            /// user's settings. The field converts it as it converts a loaded value.
            #[must_use]
            pub fn default(mut self, value: impl Into<$crate::props::Prop<$crate::__private::serde_json::Value>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).default = Some(Box::new(value.into()));
                self
            }
        }
    };
    // For a field with its own typed `default()`, such as a text input's.
    ($field:ty, own_default $(, $binding:ident)?) => {
        $crate::field_builders!(@common $field $(, $binding)?);
        $crate::__rule_shortcut_builders!(@fixed $field;
            /// Requires text that holds valid JSON, with Laravel's `json` rule.
            json,
        );
    };
    (@common $field:ty $(, $binding:ident)?) => {
        $crate::__persistence_field_builders!($field $(, $binding)?);
        $crate::__rule_shortcut_builders!($field);
        impl $field {
            /// Replaces a named modal owned by the field.
            #[must_use]
            pub fn surface(mut self, name: impl Into<String>, modal: $crate::schemas::Modal) -> Self {
                $crate::forms::Field::base_mut(&mut self).surface(name.into(), Some(modal));
                self
            }

            /// Removes a named modal owned by the field.
            #[must_use]
            pub fn without_surface(mut self, name: impl Into<String>) -> Self {
                $crate::forms::Field::base_mut(&mut self).surface(name.into(), None);
                self
            }

            /// Replaces the inherited subject for this field and its item schema.
            #[must_use]
            pub fn subject(mut self, subject: impl Into<$crate::Subject>) -> Self {
                $crate::forms::Field::base_mut(&mut self).subject = Some(subject.into());
                self
            }

            /// Clears the inherited subject for this field and its item schema.
            #[must_use]
            pub fn without_subject(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).subject =
                    Some($crate::Subject::none());
                self
            }

            /// Sets the key that addresses the field on its page, instead of its name. Like a
            /// component's, it follows the keys of the components around it, such as
            /// `settings.billing_city`. Two fields with the same state path, such as one shown
            /// at a time, need different keys.
            #[must_use]
            pub fn key(mut self, key: impl Into<String>) -> Self {
                $crate::forms::Field::base_mut(&mut self).key = Some(key.into());
                self
            }

            /// Sets the input's HTML ID to text or a closure's result, without changing the key or name.
            #[must_use]
            pub fn id(mut self, id: impl Into<$crate::props::Prop<String>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).wrapper.id = Some(id.into());
                self
            }

            /// Clears the HTML ID set by `id()`.
            #[must_use]
            pub fn without_id(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).wrapper.id = None;
                self
            }

            $crate::component_builders!(@grid self, $crate::forms::Field::base_mut(&mut self).placement);

            /// Sets the label shown above the field: text, a closure that works it out from the
            /// [`Context`]($crate::Context) each time the form renders, such as from another
            /// field's value, or an [`Expression`]($crate::expression::Expression) that the browser follows as the
            /// user changes the form. A closure follows the fields it reads once they're
            /// [`live()`](Self::live).
            #[must_use]
            pub fn label(mut self, label: impl Into<$crate::props::Prop<String>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).set_label(label.into());
                self
            }

            /// Sets the text shown under the field, as [`label()`](Self::label) takes it. An empty
            /// text shows none.
            #[must_use]
            pub fn helper_text(mut self, helper_text: impl Into<$crate::props::Prop<String>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).helper_text = helper_text.into();
                self
            }

            /// Removes exact strings in order before trimming and validating a string value.
            /// Takes a string, a list, or a closure returning `Vec<String>` from the
            /// [`Context`]($crate::Context). Each call replaces the previous setting.
            #[must_use]
            pub fn strip_characters(mut self, characters: impl Into<$crate::props::Prop<Vec<String>>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).strip_characters = Some(Box::new(characters.into()));
                self
            }

            /// Removes the setting made by `strip_characters()`.
            #[must_use]
            pub fn without_strip_characters(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).strip_characters = None;
                self
            }

            /// Removes whitespace from both ends of a string before validation and submission:
            /// a flag or a closure that works it out from the [`Context`]($crate::Context).
            #[must_use]
            pub fn trim(mut self, trim: impl Into<$crate::props::Prop<bool>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).trim = trim.into();
                self
            }

            /// Transforms the field's value before the submit handler receives it, such as to
            /// hash a password. `submit` receives the [`Context`]($crate::Context) and the
            /// valid value, and returns the value to submit. It runs only when the form saves,
            /// after validation.
            #[must_use]
            pub fn submit_using<F, Fut>(mut self, submit: F) -> Self
            where
                F: Fn($crate::Context, $crate::__private::serde_json::Value) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<
                        Output = $crate::__private::laravel::Result<$crate::__private::serde_json::Value>,
                    > + Send
                    + 'static,
            {
                $crate::forms::Field::base_mut(&mut self).submit_using =
                    Some($crate::__private::FieldTransform::new(submit));
                self
            }

            /// Transforms a loaded value or default before the field normalizes it for the
            /// browser. Receives an isolated, scoped [`Context`]($crate::Context) and the raw
            /// value, including a field's whole list of items. Does not run on browser input,
            /// hook-written values or old values. The last call replaces the callback.
            #[must_use]
            pub fn fill_using<F, Fut>(mut self, fill: F) -> Self
            where
                F: Fn($crate::Context, $crate::__private::serde_json::Value) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<
                        Output = $crate::__private::laravel::Result<$crate::__private::serde_json::Value>,
                    > + Send
                    + 'static,
            {
                $crate::forms::Field::base_mut(&mut self).fill_using =
                    Some($crate::__private::FieldTransform::new(fill));
                self
            }

            /// Calculates a disabled field's value on fill and before validation when it opts
            /// into `submitted_when_disabled()`. The callback may run more than once and reads
            /// an isolated, scoped [`Context`]($crate::Context). The last call replaces it.
            #[must_use]
            pub fn derive_using<T, F, Fut>(mut self, derive: F) -> Self
            where
                T: Into<$crate::__private::serde_json::Value>,
                F: Fn($crate::Context) -> Fut + Send + Sync + 'static,
                Fut: std::future::Future<Output = $crate::__private::laravel::Result<T>> + Send + 'static,
            {
                $crate::forms::Field::base_mut(&mut self).derive_using =
                    Some(Box::new($crate::props::Prop::from(move |context| {
                        let value = derive(context);
                        async move { Ok(value.await?.into()) }
                    })));
                self
            }

            /// Restores the field's usual filled value or default while disabled.
            #[must_use]
            pub fn without_derive_using(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).derive_using = None;
                self
            }

            /// Sets whether the submit handler receives the field's value: a `bool`, a closure that
            /// works it out from the [`Context`]($crate::Context) when the form saves, such as
            /// `false` for an empty password so it doesn't replace the current one, or an
            /// [`Expression`]($crate::expression::Expression). A field that isn't submitted still validates.
            #[must_use]
            pub fn submitted(mut self, submitted: impl Into<$crate::props::Prop<bool>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).submitted = submitted.into();
                self
            }

            /// Sets whether the field validates while [`submitted()`](Self::submitted) leaves it
            /// out of the submission: a `bool`, `true` until it's set, a closure or an
            /// [`Expression`]($crate::expression::Expression). With `false`, such a field skips
            /// its built-in validation and its [`rules()`](Self::rules), and so do the fields
            /// inside its items. A submitted field always validates, and a hidden or disabled
            /// field that doesn't opt in to submitting never does.
            #[must_use]
            pub fn validated(mut self, validated: impl Into<$crate::props::Prop<bool>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).validated = validated.into();
                self
            }

            /// Sets the Laravel validation rules the field's value must also pass, after its
            /// built-in validation, such as `[Rule::alpha_dash()]`: a list of rules, or a
            /// closure that works them out from the [`Context`]($crate::Context) when the form
            /// validates, such as rules that depend on another field. They run only on the
            /// server, against the object holding the field, so a rule naming another field,
            /// such as `Rule::same("email")`, reads it as [`Context::get`]($crate::Context::get)
            /// does. The field's message is its first failure, and blank or `null` values skip
            /// all but implicit rules, such as `Rule::required()`. Calling it again adds to
            /// the earlier rules.
            #[must_use]
            pub fn rules(
                mut self,
                rules: impl Into<$crate::props::Prop<Vec<$crate::__private::laravel::validation::Rule>>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self).add_rules(rules.into());
                self
            }

            /// Adds one rule to the field's [`rules()`](Self::rules).
            #[must_use]
            pub fn rule(self, rule: $crate::__private::laravel::validation::Rule) -> Self {
                self.rules([rule])
            }

            /// Sets HTML attributes for the field's input element, such as
            /// `[("data-kind", "title")]`, replacing those set before: pairs, a map, a
            /// `json!` object, or a closure that works them out from the
            /// [`Context`]($crate::Context). A value is
            /// text, a number, `true`, which adds the attribute without a value, or `false` or
            /// `null`, which leave it out. The element's own attributes win, except
            /// `class`, which joins them, and the browser ignores event handler attributes.
            #[must_use]
            pub fn extra_input_attributes(
                mut self,
                attributes: impl Into<$crate::props::Prop<std::collections::BTreeMap<String, $crate::__private::serde_json::Value>>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self).extra_input_attributes = vec![attributes.into()];
                self
            }

            /// Adds HTML attributes for the field's input element to those set before, as
            /// [`extra_input_attributes()`](Self::extra_input_attributes) takes them. A later `class` joins an earlier
            /// one, other names replace earlier values, and `false` or `null` removes one.
            #[must_use]
            pub fn merge_extra_input_attributes(
                mut self,
                attributes: impl Into<$crate::props::Prop<std::collections::BTreeMap<String, $crate::__private::serde_json::Value>>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self).extra_input_attributes.push(attributes.into());
                self
            }

            /// Sets HTML attributes for the field's outer element, such as a text input's wrapper around its input, such as
            /// `[("data-kind", "title")]`, replacing those set before: pairs, a map, a
            /// `json!` object, or a closure that works them out from the
            /// [`Context`]($crate::Context). A value is
            /// text, a number, `true`, which adds the attribute without a value, or `false` or
            /// `null`, which leave it out. The element's own attributes win, except
            /// `class`, which joins them, and the browser ignores event handler attributes.
            #[must_use]
            pub fn extra_attributes(
                mut self,
                attributes: impl Into<$crate::props::Prop<std::collections::BTreeMap<String, $crate::__private::serde_json::Value>>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self).wrapper.extra_attributes = vec![attributes.into()];
                self
            }

            /// Adds HTML attributes for the field's outer element, such as a text input's wrapper around its input to those set before, as
            /// [`extra_attributes()`](Self::extra_attributes) takes them. A later `class` joins an earlier
            /// one, other names replace earlier values, and `false` or `null` removes one.
            #[must_use]
            pub fn merge_extra_attributes(
                mut self,
                attributes: impl Into<$crate::props::Prop<std::collections::BTreeMap<String, $crate::__private::serde_json::Value>>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self).wrapper.extra_attributes.push(attributes.into());
                self
            }

            /// Sets HTML attributes for the wrapper around the field's label and content, such as
            /// `[("data-kind", "title")]`, replacing those set before: pairs, a map, a
            /// `json!` object, or a closure that works them out from the
            /// [`Context`]($crate::Context). A value is
            /// text, a number, `true`, which adds the attribute without a value, or `false` or
            /// `null`, which leave it out.
            #[must_use]
            pub fn extra_field_wrapper_attributes(
                mut self,
                attributes: impl Into<$crate::props::Prop<std::collections::BTreeMap<String, $crate::__private::serde_json::Value>>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self).wrapper.extra_field_wrapper_attributes = vec![attributes.into()];
                self
            }

            /// Adds HTML attributes for the wrapper around the field's label and content to those set before, as
            /// [`extra_field_wrapper_attributes()`](Self::extra_field_wrapper_attributes) takes them. A later `class` joins an earlier
            /// one, other names replace earlier values, and `false` or `null` removes one.
            #[must_use]
            pub fn merge_extra_field_wrapper_attributes(
                mut self,
                attributes: impl Into<$crate::props::Prop<std::collections::BTreeMap<String, $crate::__private::serde_json::Value>>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self).wrapper.extra_field_wrapper_attributes.push(attributes.into());
                self
            }

            /// Shows content above the label: text, components or a closure, as
            /// [`ContentSlot`]($crate::forms::ContentSlot) takes them.
            #[must_use]
            pub fn above_label<Kind>(mut self, content: impl Into<$crate::forms::ContentSlot<Kind>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).content_slot("aboveLabel", content.into());
                self
            }

            /// Removes the content set by [`above_label()`](Self::above_label).
            #[must_use]
            pub fn without_above_label(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).without_content_slot("aboveLabel");
                self
            }

            /// Shows content below the label: text, components or a closure, as
            /// [`ContentSlot`]($crate::forms::ContentSlot) takes them.
            #[must_use]
            pub fn below_label<Kind>(mut self, content: impl Into<$crate::forms::ContentSlot<Kind>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).content_slot("belowLabel", content.into());
                self
            }

            /// Removes the content set by [`below_label()`](Self::below_label).
            #[must_use]
            pub fn without_below_label(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).without_content_slot("belowLabel");
                self
            }

            /// Shows content before the label: text, components or a closure, as
            /// [`ContentSlot`]($crate::forms::ContentSlot) takes them.
            #[must_use]
            pub fn before_label<Kind>(mut self, content: impl Into<$crate::forms::ContentSlot<Kind>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).content_slot("beforeLabel", content.into());
                self
            }

            /// Removes the content set by [`before_label()`](Self::before_label).
            #[must_use]
            pub fn without_before_label(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).without_content_slot("beforeLabel");
                self
            }

            /// Shows content after the label: text, components or a closure, as
            /// [`ContentSlot`]($crate::forms::ContentSlot) takes them.
            #[must_use]
            pub fn after_label<Kind>(mut self, content: impl Into<$crate::forms::ContentSlot<Kind>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).content_slot("afterLabel", content.into());
                self
            }

            /// Removes the content set by [`after_label()`](Self::after_label).
            #[must_use]
            pub fn without_after_label(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).without_content_slot("afterLabel");
                self
            }

            /// Shows content above the field's content: text, components or a closure, as
            /// [`ContentSlot`]($crate::forms::ContentSlot) takes them.
            #[must_use]
            pub fn above_content<Kind>(mut self, content: impl Into<$crate::forms::ContentSlot<Kind>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).content_slot("aboveContent", content.into());
                self
            }

            /// Removes the content set by [`above_content()`](Self::above_content).
            #[must_use]
            pub fn without_above_content(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).without_content_slot("aboveContent");
                self
            }

            /// Shows content below the field's content: text, components or a closure, as
            /// [`ContentSlot`]($crate::forms::ContentSlot) takes them.
            #[must_use]
            pub fn below_content<Kind>(mut self, content: impl Into<$crate::forms::ContentSlot<Kind>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).content_slot("belowContent", content.into());
                self
            }

            /// Removes the content set by [`below_content()`](Self::below_content).
            #[must_use]
            pub fn without_below_content(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).without_content_slot("belowContent");
                self
            }

            /// Shows content before the field's content: text, components or a closure, as
            /// [`ContentSlot`]($crate::forms::ContentSlot) takes them.
            #[must_use]
            pub fn before_content<Kind>(mut self, content: impl Into<$crate::forms::ContentSlot<Kind>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).content_slot("beforeContent", content.into());
                self
            }

            /// Removes the content set by [`before_content()`](Self::before_content).
            #[must_use]
            pub fn without_before_content(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).without_content_slot("beforeContent");
                self
            }

            /// Shows content after the field's content: text, components or a closure, as
            /// [`ContentSlot`]($crate::forms::ContentSlot) takes them.
            #[must_use]
            pub fn after_content<Kind>(mut self, content: impl Into<$crate::forms::ContentSlot<Kind>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).content_slot("afterContent", content.into());
                self
            }

            /// Removes the content set by [`after_content()`](Self::after_content).
            #[must_use]
            pub fn without_after_content(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).without_content_slot("afterContent");
                self
            }

            /// Shows content above the validation error, while there is one: text, components or a closure, as
            /// [`ContentSlot`]($crate::forms::ContentSlot) takes them.
            #[must_use]
            pub fn above_error_message<Kind>(mut self, content: impl Into<$crate::forms::ContentSlot<Kind>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).content_slot("aboveErrorMessage", content.into());
                self
            }

            /// Removes the content set by [`above_error_message()`](Self::above_error_message).
            #[must_use]
            pub fn without_above_error_message(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).without_content_slot("aboveErrorMessage");
                self
            }

            /// Shows content below the validation error, while there is one: text, components or a closure, as
            /// [`ContentSlot`]($crate::forms::ContentSlot) takes them.
            #[must_use]
            pub fn below_error_message<Kind>(mut self, content: impl Into<$crate::forms::ContentSlot<Kind>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).content_slot("belowErrorMessage", content.into());
                self
            }

            /// Removes the content set by [`below_error_message()`](Self::below_error_message).
            #[must_use]
            pub fn without_below_error_message(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).without_content_slot("belowErrorMessage");
                self
            }

            /// Sets the hint shown beside the label: text, a closure that works it out from the
            /// [`Context`]($crate::Context), or an [`Expression`]($crate::expression::Expression)
            /// that the browser follows. An empty text shows none.
            #[must_use]
            pub fn hint(mut self, hint: impl Into<$crate::props::Prop<String>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).wrapper.hint.text = Some(hint.into());
                self
            }

            /// Sets the icon shown beside the hint, such as `Heroicon::OutlinedInformationCircle`,
            /// as [`hint()`](Self::hint) takes it.
            #[must_use]
            pub fn hint_icon(mut self, icon: impl Into<$crate::props::Prop<String>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).wrapper.hint.set_icon(icon.into());
                self
            }

            /// Sets the tooltip of the hint's icon, as [`hint()`](Self::hint) takes it.
            #[must_use]
            pub fn hint_icon_tooltip(mut self, tooltip: impl Into<$crate::props::Prop<String>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).wrapper.hint.icon_tooltip = Some(tooltip.into());
                self
            }

            /// Sets the color of the hint and its icon, as [`hint()`](Self::hint) takes it.
            #[must_use]
            pub fn hint_color(mut self, color: impl Into<$crate::props::Prop<$crate::Color>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).wrapper.hint.color = Some(color.into());
                self
            }

            /// Adds an action beside the hint, or a closure that works it out from the field's
            /// [`Context`]($crate::Context). Each call adds another.
            #[must_use]
            pub fn hint_action<Kind>(mut self, action: impl $crate::schemas::IntoHintAction<Kind>) -> Self {
                $crate::forms::Field::base_mut(&mut self).wrapper.hint.add_actions(action.into_hint_action());
                self
            }

            /// Adds actions beside the hint: an array or a vector, or a closure that works them
            /// out from the field's [`Context`]($crate::Context), as
            /// [`hint_action()`](Self::hint_action) adds one.
            #[must_use]
            pub fn hint_actions<Kind>(
                mut self,
                actions: impl Into<$crate::schemas::ComponentSchema<Kind>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self).wrapper.hint.add_schema(actions.into());
                self
            }

            /// Sets whether the label is hidden, keeping it for screen readers: a `bool`, a
            /// closure or an [`Expression`]($crate::expression::Expression).
            #[must_use]
            pub fn hidden_label(mut self, hidden: impl Into<$crate::props::Prop<bool>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).wrapper.hidden_label = hidden.into();
                self
            }

            /// Sets whether the label shows beside the field's content instead of above it, as
            /// [`hidden_label()`](Self::hidden_label) takes it. Until it's set, it follows the
            /// schema's [`inline_label()`]($crate::Schema::inline_label).
            #[must_use]
            pub fn inline_label(mut self, inline: impl Into<$crate::props::Prop<bool>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).wrapper.inline_label = Some(inline.into());
                self
            }

            /// Sets whether the field's control is focused when the page loads: a `bool` or a
            /// closure that works it out from the [`Context`]($crate::Context).
            #[must_use]
            pub fn autofocus(mut self, autofocus: impl Into<$crate::props::Prop<bool>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).wrapper.autofocus = autofocus.into();
                self
            }

            /// Sets whether the label shows the required mark, which follows
            /// [`required()`](Self::required) until it's set, as `required()` takes it. It doesn't
            /// change validation.
            #[must_use]
            pub fn mark_as_required(mut self, marked: impl Into<$crate::props::Prop<bool>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).wrapper.marked_as_required = Some(marked.into());
                self
            }

            /// Sets how validation messages name the field, instead of its label, without
            /// changing the label it shows, as [`label()`](Self::label) takes it. It names the
            /// field in the messages of its built-in validation and of its
            /// [`rules()`](Self::rules). Blank text uses the label.
            #[must_use]
            pub fn validation_attribute(mut self, attribute: impl Into<$crate::props::Prop<String>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).validation_attribute = attribute.into();
                self
            }

            /// Replaces the messages of the field's built-in validation and its rule shortcuts,
            /// keyed by the Laravel rule that fails, such as `required`, `max`, `in` or `same`,
            /// as [`ResolvedField::validation_message`]($crate::forms::ResolvedField::validation_message)
            /// looks them up: pairs or a map, or a closure that works them out from the
            /// [`Context`]($crate::Context). `:attribute` in a message names the field. The
            /// messages of [`rules()`](Self::rules) come from each rule's own `message()`.
            #[must_use]
            pub fn validation_messages(
                mut self,
                messages: impl Into<$crate::props::Prop<std::collections::BTreeMap<String, String>>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self).validation_messages = messages.into();
                self
            }

            /// Sets whether the field shows the message of each of its [`rules()`](Self::rules)
            /// that fails, instead of only the first, as [`submitted()`](Self::submitted) takes
            /// it. Its built-in validation, such as [`required()`](Self::required), runs first,
            /// and when it fails, its message is the only one.
            #[must_use]
            pub fn show_all_validation_messages(
                mut self,
                condition: impl Into<$crate::props::Prop<bool>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self).show_all_validation_messages = condition.into();
                self
            }

            /// Sets whether the field's validation messages render as HTML, as
            /// [`submitted()`](Self::submitted) takes it. The browser sanitizes the HTML, but
            /// never put the user's input in a message that renders as HTML.
            #[must_use]
            pub fn allow_html_validation_messages(
                mut self,
                condition: impl Into<$crate::props::Prop<bool>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self).allow_html_validation_messages = condition.into();
                self
            }

            /// Sets whether the field submits while it's hidden, by itself or with a component
            /// around it, which leaves it out otherwise, as [`submitted()`](Self::submitted)
            /// takes it. While an [`Expression`]($crate::expression::Expression) hides it, it submits the
            /// browser's value, which is validated; the user can't see its error, so keep it
            /// valid with hooks. While a fixed value or a closure hides it, the user can't
            /// change it, so it submits the value the server holds for it, its filled value or
            /// its default, whatever the browser sends. Only fields that opt into validating
            /// protected state, such as file uploads, validate it. Inside a field with items,
            /// such as a repeater, that opts in, every field opts in.
            #[must_use]
            pub fn submitted_when_hidden(
                mut self,
                submitted_when_hidden: impl Into<$crate::props::Prop<bool>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self).submitted_when_hidden = submitted_when_hidden.into();
                self
            }

            /// Sets whether the field submits while it's disabled, by itself or with a component
            /// around it, which leaves it out otherwise, as [`submitted()`](Self::submitted)
            /// takes it. The user can't change it, so it submits the value the server holds for
            /// it, whatever the browser sends. Derived fields and fields that opt into
            /// validating protected state, such as file uploads, validate it. Inside a
            /// field with items, such as a repeater, that opts in, every field opts in.
            #[must_use]
            pub fn submitted_when_disabled(
                mut self,
                submitted_when_disabled: impl Into<$crate::props::Prop<bool>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self).submitted_when_disabled = submitted_when_disabled.into();
                self
            }

            /// Sets whether the field needs a value: a `bool`, a closure that works it out from the
            /// [`Context`]($crate::Context) each time the form renders and validates, or an
            /// [`Expression`]($crate::expression::Expression) that the browser follows, such as
            /// `state("contact_by").is("email")` on an email field.
            #[must_use]
            pub fn required(mut self, required: impl Into<$crate::props::Prop<bool>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).required = required.into();
                self
            }

            /// Sets whether the user can't change the value, as [`required()`](Self::required)
            /// takes it. The form doesn't submit a disabled field, and a method can't change it.
            /// The form's state comes from the browser, so decide from
            /// [`Context::request`]($crate::Context::request), such as the user's permissions,
            /// when a disabled field protects a value.
            #[must_use]
            pub fn disabled(mut self, disabled: impl Into<$crate::props::Prop<bool>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).disabled = disabled.into();
                self
            }

            /// Sets whether the field is hidden, as [`required()`](Self::required) takes it. The
            /// form doesn't validate or submit a hidden field. A field hidden by a fixed value or
            /// a closure, by itself or with a component around it, holds the value the server
            /// holds for it, its filled value or its default, whatever the browser sends, as a
            /// disabled field does, so the form's callbacks and expressions read that. A field
            /// hidden by an [`Expression`]($crate::expression::Expression) shows and hides in the browser as the
            /// user changes the form, so its props are still sent and it holds the browser's
            /// value.
            #[must_use]
            pub fn hidden(mut self, hidden: impl Into<$crate::props::Prop<bool>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).hidden = hidden.into();
                self
            }

            /// Sets whether this child grows inside a flex layout.
            #[must_use]
            pub fn grow(mut self, condition: impl Into<$crate::props::Prop<bool>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).grow = Some(condition.into());
                self
            }

            /// Restores the parent layout's default growth.
            #[must_use]
            pub fn without_grow(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).grow = None;
                self
            }

            /// Sets whether the field shows, the opposite of [`hidden()`](Self::hidden).
            #[must_use]
            pub fn visible(mut self, visible: impl Into<$crate::props::Prop<bool>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).hidden = !$crate::props::Prop::<bool>::from(visible.into());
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
            /// the hook ran, and renders the form again. Calling it again adds another hook,
            /// which runs after the earlier ones.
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
                let base = $crate::forms::Field::base_mut(&mut self);
                base.after_state_updated = $crate::__private::AfterStateUpdated::add(
                    base.after_state_updated.take(),
                    $crate::__private::AfterStateUpdated::new(hook),
                );
                self
            }

            /// Removes all hooks added to this field with `after_state_updated()`.
            #[must_use]
            pub fn clear_after_state_updated_hooks(mut self) -> Self {
                $crate::forms::Field::base_mut(&mut self).after_state_updated = None;
                self
            }

            /// Sends the field's changes to the server at once, runs its
            /// [`after_state_updated()`](Self::after_state_updated) hook and those of other
            /// changed fields, and renders the form again, so every setting whose closure
            /// reads the form's state, such as a [`label()`](Self::label) closure or a select's
            /// options closure, follows it. Settings given an [`Expression`]($crate::expression::Expression)
            /// follow the form in the browser without it.
            ///
            /// It takes `true`, which sends text once the user stops typing for 300
            /// milliseconds and chosen values at once, `false` for a field that isn't live, or
            /// a closure that works it out from the [`Context`]($crate::Context) each time the
            /// form renders. It resets [`live_on_blur()`](Self::live_on_blur) and
            /// [`live_debounce()`](Self::live_debounce), and replaces an earlier closure
            /// without running it.
            #[must_use]
            pub fn live(mut self, condition: impl Into<$crate::props::Prop<bool>>) -> Self {
                let base = $crate::forms::Field::base_mut(&mut self);
                base.live = condition.into();
                base.live_on_blur = None;
                base.live_debounce = None;
                self
            }

            /// Sets whether the [`live()`](Self::live) field sends its text when the user
            /// leaves it instead of as they type: a `bool`, or a closure that works it out from
            /// the [`Context`]($crate::Context). A field that isn't live becomes live. A select
            /// sends its change when the user chooses a value either way.
            #[must_use]
            pub fn live_on_blur(mut self, condition: impl Into<$crate::props::Prop<bool>>) -> Self {
                let base = $crate::forms::Field::base_mut(&mut self);
                base.live_on_blur = Some(Box::new(condition.into()));
                base.make_live();
                self
            }

            /// Sets how long the [`live()`](Self::live) field waits after the user stops
            /// typing before it sends its changes, which also delays chosen values: a
            /// [`Duration`](std::time::Duration), or a closure that works it out from the
            /// [`Context`]($crate::Context). Zero uses the field's default, and a field that
            /// isn't live becomes live. Text sends on blur without waiting when
            /// [`live_on_blur()`](Self::live_on_blur) is set too.
            #[must_use]
            pub fn live_debounce(mut self, debounce: impl Into<$crate::props::Prop<std::time::Duration>>) -> Self {
                let base = $crate::forms::Field::base_mut(&mut self);
                base.live_debounce = Some(Box::new(debounce.into()));
                base.make_live();
                self
            }

            /// Sets whether only this field renders again when its change reaches the server,
            /// instead of the whole form, such as when only its own settings read its value: a
            /// `bool`, or a closure or an [`Expression`]($crate::expression::Expression) that works it out after
            /// the fields' hooks ran. The form renders only the keys that every field changed in
            /// the request asks for, or all of it when one of them doesn't render partially. It
            /// combines with [`partially_render_components_after_state_updated()`](Self::partially_render_components_after_state_updated).
            #[must_use]
            pub fn partially_render_after_state_updated(mut self, itself: impl Into<$crate::props::Prop<bool>>) -> Self {
                $crate::forms::Field::base_mut(&mut self).partially_render_after_state_updated = itself.into();
                self
            }

            /// Renders only the components with these keys again when the field's change reaches
            /// the server, instead of the whole form, as with
            /// [`partially_render_after_state_updated()`](Self::partially_render_after_state_updated).
            /// Keys are relative to the components around the field, as its own key is, such as
            /// `["city"]` for a sibling, or `["address.city"]` for a field inside a sibling
            /// section with `key("address")`. Each leading `../` leaves one keyed component,
            /// such as a repeater item.
            ///
            /// It takes the keys, or a closure or an [`Expression`]($crate::expression::Expression) that works
            /// them out after the fields' hooks ran. No keys render the whole form. The startup
            /// check can't check keys that a closure or an `Expression` returns, so one that isn't a
            /// component in the form renders the whole form.
            #[must_use]
            pub fn partially_render_components_after_state_updated(
                mut self,
                keys: impl Into<$crate::props::Prop<Vec<String>>>,
            ) -> Self {
                $crate::forms::Field::base_mut(&mut self).partially_render_components_after_state_updated = keys.into();
                self
            }

            /// Sets the most items a field with items, such as a repeater, holds,
            /// [`DEFAULT_MAX_ITEMS_FOR_PROCESSING`]($crate::forms::DEFAULT_MAX_ITEMS_FOR_PROCESSING) until it's set: a number,
            /// or a closure that works it out from the [`Context`]($crate::Context) each time
            /// it's needed, which gets the request but no form state, as a
            /// [`Limit`]($crate::forms::Limit) says. The user can't add or clone items past it, and a request with
            /// more fails with a `422`, since the browser decides how many it sends and each
            /// item's components resolve for every request. Keep it as low as the form needs.
            /// The panel's startup check reports it on a field without items.
            #[must_use]
            pub fn max_items_for_processing(mut self, count: impl Into<$crate::forms::Limit>) -> Self {
                $crate::forms::Field::base_mut(&mut self).max_items_for_processing = Some(count.into());
                self
            }
        }
    };
}

mod affixes;
mod after_state_updated;
pub mod builder;
mod checkbox;
mod checkbox_list;
mod color_picker;
mod content_slot;
mod date_picker;
mod date_range_picker;
mod date_time_picker;
mod date_time_state;
mod field;
mod field_name;
mod file_upload;
mod form;
mod hidden;
mod item_actions;
mod item_count;
mod key_value;
mod limit;
mod mask;
mod option_builders;
mod option_disabling;
mod radio;
mod repeater;
mod rich_editor;
mod rule_shortcut;
mod select;
mod state;
mod tags_input;
mod text_input;
mod text_lengths;
mod textarea;
mod time_picker;
mod toggle;
mod toggle_buttons;

use std::future::Future;
use std::pin::Pin;

use serde_json::Value;

pub use affixes::Affixes;
pub use after_state_updated::AfterStateUpdated;
pub use builder::Builder;
pub use checkbox::Checkbox;
pub use checkbox_list::CheckboxList;
pub use color_picker::{ColorFormat, ColorPicker, ColorPickerPreset};
pub use content_slot::ContentSlot;
pub use date_picker::DatePicker;
pub use date_range_picker::{DateRangePicker, DateRangePreset};
pub use date_time_picker::{DateTimePicker, PickerSetting};
#[doc(hidden)]
pub use field::FieldTransform;
#[doc(hidden)]
pub use field::FieldWrapper;
pub use field::from_attribute;
#[cfg(feature = "database")]
pub use field::from_pivot_attribute;
pub use field::{DEFAULT_MAX_ITEMS_FOR_PROCESSING, Field, FieldBase, ResolvedField};
pub(crate) use field::{InputDescription, describe_input, fills, valid_item_key, validate_field};
pub use field_name::FieldName;
pub use file_upload::{Dimensions, FileUpload, FileUploadPanelLayout, FileUploadResizeMode};
pub(crate) use form::disabled_component;
#[cfg(feature = "database")]
pub(crate) use form::submitted_anyway;
pub use form::{DEFAULT_FORM_MAX_ITEMS_FOR_PROCESSING, Form, MAX_HOOKED_CHANGES};
pub(crate) use form::{RESOLVE_LIMIT, WritingForm, within, written_items};
pub use hidden::Hidden;
#[cfg(feature = "database")]
pub(crate) use item_actions::ItemPermissions;
pub use item_actions::RepeaterActionCustomizer;
pub(crate) use item_actions::new_key as new_item_key;
pub use key_value::KeyValue;
pub use limit::Limit;
pub use mask::{IntoMask, Mask};
pub use option_disabling::DisableOptionWhen;
pub use radio::Radio;
pub use repeater::{IntoRepeaterLabel, Repeater};
pub use rich_editor::{
    CustomBlock, CustomBlockData, MentionItems, MentionProvider, MentionProviders, MergeTagValue,
    MergeTags, RichContent, RichContentCustomBlock, RichContentCustomBlocks, RichContentPlugin,
    RichContentPlugins, RichContentRenderer, RichEditor, RichEditorTool, TextColor,
    TipTapExtension, ToolbarButton, ToolbarButtonGroup,
};
pub use rule_shortcut::DateComparison;
#[doc(hidden)]
pub use rule_shortcut::RuleShortcut;
#[cfg(feature = "database")]
#[doc(hidden)]
pub use rule_shortcut::{DatabaseRuleSettings, ModifyQuery, ModifyRule};
pub(crate) use select::ResolveFn;
#[cfg(feature = "database")]
pub use select::{Association, ModalTableSelect, TableConfiguration};
#[cfg(feature = "database")]
pub(crate) use select::{EMPTY_RELATIONSHIP_OPTION_KEY, RecordSelect, SelectionKey};
pub use select::{
    Select, SelectActionCustomizer, SelectDefault, SelectOption, SelectOptionLabel,
    SelectOptionPage, SelectOptions, SelectSearch,
};
pub use state::FormState;
pub(crate) use state::{get_path, item_keys, join, relative, set_path, skeleton};
pub use tags_input::TagsInput;
pub use text_input::{InputType, IntoNumericBound, TextInput};
pub use textarea::Textarea;
pub use time_picker::TimePicker;
pub use toggle::Toggle;
pub use toggle_buttons::ToggleButtons;

pub(crate) type CallbackFuture<T> = Pin<Box<dyn Future<Output = laravel::Result<T>> + Send>>;

/// The future a [`Field`] method returns, which borrows the field and its arguments.
pub type BoxFuture<'a, T> = Pin<Box<dyn Future<Output = laravel::Result<T>> + Send + 'a>>;

/// A filled number or boolean as the text the browser holds for it, as Go's `encoding/json`
/// writes it: a whole float without a fraction, such as `1000`, and a very large or small one
/// with an exponent, such as `1e+21`. Anything else is unchanged.
pub(crate) fn to_text(value: Value) -> Value {
    match value {
        Value::Number(number) => Value::String(match number.as_f64() {
            Some(float) if number.is_f64() => float_text(float),
            _ => number.to_string(),
        }),
        Value::Bool(boolean) => Value::String(boolean.to_string()),
        value => value,
    }
}

/// `float` as Go's `encoding/json` writes it: the shortest text that reads back as it, with an
/// exponent below `1e-6` and from `1e21`.
fn float_text(float: f64) -> String {
    let size = float.abs();

    if size != 0.0 && !(1e-6..1e21).contains(&size) {
        let text = format!("{float:e}");

        return match text.split_once('e') {
            Some((mantissa, exponent)) if !exponent.starts_with('-') => {
                format!("{mantissa}e+{exponent}")
            }
            _ => text,
        };
    }

    float.to_string()
}
